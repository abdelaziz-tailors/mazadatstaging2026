<?php

namespace App\Services;

use App\Exceptions\AgoraStartRejected;
use App\Exceptions\RecordingClaimLost;
use App\Models\AuctionRecording;
use App\Models\LiveVideo;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class AuctionRecordingService
{
    public function reconcile(int $auctionId): void
    {
        if (!config('recording.enabled')) {
            return;
        }
        // Use a shared atomic cache in multi-worker deployments; TTL exceeds job timeout.
        $lock = Cache::lock('auction-recording:' . $auctionId, 180);
        if (!$lock->get()) {
            return;
        }
        try {
            $video = LiveVideo::find($auctionId);
            $recording = AuctionRecording::where('live_video_id', $auctionId)->first();
            if (!$recording) {
                if (!AuctionRecording::allowsNewSessions()
                    || !$video || $video->status !== 'start' || $video->type !== 'live' || !$video->agora_channel_name) {
                    return;
                }
                $driver = config('recording.driver');
                // Readiness checks happen before acquire; mock never reaches Agora.
                if ($driver === 'agora' && !app(AgoraService::class)->recordingReady($video->agora_channel_name)) {
                    return;
                }
                if (!AuctionRecording::allowsNewSessions() || !$this->auctionIsEligible($auctionId, $video->agora_channel_name)) {
                    return;
                }
                $recording = AuctionRecording::firstOrCreate(['live_video_id' => $auctionId], [
                    'driver' => $driver, 'disk' => $driver === 'mock' ? 'local' : 's3',
                    'app_id' => $driver === 'agora' ? config('services.agora.app_id') : null,
                    'bucket' => $driver === 'agora' ? config('filesystems.disks.s3.bucket') : null,
                    'channel' => $video->agora_channel_name, 'uid' => (string) config('recording.uid'),
                    'prefix' => 'recordings/' . $driver . '/' . str_replace('-', '', (string) Str::uuid()),
                    'status' => 'pending',
                ]);
            }
            if ((!$video || $video->status === 'end') && !$recording->completed_at) {
                $completed = $video && $video->end_at ? \Carbon\Carbon::parse($video->end_at) : now();
                AuctionRecording::whereKey($recording->id)->whereNull('completed_at')->update([
                    'completed_at' => $completed, 'expires_at' => $completed->copy()->addHours(48),
                ]);
                $recording->refresh();
            }
            $firstStop = $recording->status === 'recording' && $recording->completed_at;
            if ($firstStop || !$recording->retry_at || !$recording->retry_at->isFuture()) {
                $this->advanceWithRetry($recording);
            }
            if ($recording->expires_at && !$recording->expires_at->isFuture()
                && (!$recording->deletion_retry_at || !$recording->deletion_retry_at->isFuture())) {
                $this->deleteExpiredMedia($recording);
            }
        } finally {
            $lock->release();
        }
    }

    private function advanceWithRetry(AuctionRecording $recording): void
    {
        try {
            if ($this->advance($recording)) {
                $this->operationClaim($recording)->update(['failures' => 0, 'retry_at' => null, 'last_error' => null]);
                $recording->refresh();
            }
        } catch (RecordingClaimLost $exception) {
            $recording->refresh();
        } catch (\Throwable $exception) {
            // Persist a safe error code, never upstream response text.
            $error = match ($recording->status) {
                'pending' => 'recording_acquire_failed',
                'acquired' => 'recording_start_failed',
                'recording' => 'recording_query_failed',
                'stopping' => 'recording_stop_failed',
                'processing' => 'recording_playback_check_failed',
                default => 'recording_operation_failed',
            };
            if ($exception instanceof AgoraStartRejected) {
                $error = 'recording_start_rejected';
                if (in_array($exception->getCode(), [400, 401, 403, 404, 429, 500], true)) {
                    $error .= '_http_' . $exception->getCode();
                }
            }
            $this->recordFailure($recording, $recording->status === 'start_unknown'
                ? 'operator_recovery_required' : $error);
        }
    }

    private function deleteExpiredMedia(AuctionRecording $recording): void
    {
        // A worker whose cache lock expired must not overwrite a newer Stop or cleanup result.
        $snapshot = AuctionRecording::whereKey($recording->id)
            ->where('status', $recording->status)->where('deletion_retry_at', $recording->deletion_retry_at);
        try {
            $prefix = $this->prefix($recording);
            $disk = $this->storageDisk($recording, $prefix);
            if ($disk->allFiles($prefix)) {
                if (!$disk->deleteDirectory($prefix)) {
                    throw new \RuntimeException('Recording deletion failed');
                }
                if ($disk->allFiles($prefix)) {
                    throw new \RuntimeException('Recording deletion verification failed');
                }
            }
            $snapshot->update([
                'status' => in_array($recording->status, ['processing', 'ready'], true) ? 'deleted' : $recording->status,
                'deletion_failures' => 0,
                // Revisit tombstones for late uploads without listing storage every scheduler tick.
                'deletion_retry_at' => now()->addHour(),
            ]);
        } catch (\Throwable $exception) {
            $snapshot->update(['deletion_failures' => $recording->deletion_failures + 1,
                'deletion_retry_at' => $this->retryAt($recording->deletion_failures)]);
        }
    }

    private function retryAt(int $failures): \Illuminate\Support\Carbon
    {
        return now()->addSeconds(min(3600, 60 * (2 ** min(6, $failures))));
    }

    private function advance(AuctionRecording $recording): bool
    {
        if ($recording->status === 'starting') {
            // Give the original request time to publish its SID before flagging a crashed worker.
            AuctionRecording::whereKey($recording->id)->where('status', 'starting')
                ->where('updated_at', '<=', now()->subMinutes(3))
                ->update(['status' => 'start_unknown', 'last_error' => 'operator_recovery_required']);
            $recording->refresh();
            return false;
        }
        if ($recording->completed_at && in_array($recording->status, ['pending', 'acquired'], true)) {
            $this->transitionBeforeStart($recording, ['status' => 'deleted']);
            return true;
        }
        if (in_array($recording->status, ['recording', 'stopping'], true)) {
            if (!$recording->completed_at) {
                $this->claimOperation($recording, ['retry_at' => now()->addMinutes(3)]);
                $result = $this->request($recording, 'query');
                if (!empty($result['workerAbsent'])) {
                    $this->recordFailure($recording, 'recording_query_worker_absent');
                    return false;
                }
                return true;
            }

            // A durable lease gives a crashed Stop worker time to finish at Agora.
            // The first Stop replaces Query's delay and starts with its own failure count.
            $firstStop = $recording->status === 'recording';
            $this->claimOperation($recording, [
                'status' => 'stopping',
                'failures' => $firstStop ? 0 : $recording->failures,
                'retry_at' => now()->addMinutes(3),
            ], $firstStop);
            $stopError = null;
            try {
                $result = $this->request($recording, 'stop');
            } catch (RecordingClaimLost $exception) {
                throw $exception;
            } catch (\Throwable $exception) {
                $stopError = $exception;
                $result = [];
            }
            $uploadStatus = data_get($result, 'serverResponse.uploadingStatus');
            $manifest = $this->completedUploadManifest($recording, $result);
            if ($recording->driver === 'agora' && (!$result || !empty($result['workerAbsent']))) {
                $recovered = $this->recoverCompletedUploadManifest($recording);
                if ($recovered) {
                    $manifest = $recovered;
                    $uploadStatus = 'uploaded';
                    $stopError = null;
                }
            }
            if ($stopError !== null) {
                throw $stopError;
            }
            // Composite backuped falls back for TS files. Require every final MP4 in private storage.
            if ($uploadStatus !== 'uploaded' && !($uploadStatus === 'backuped' && $manifest)) {
                $this->recordFailure($recording, !empty($result['workerAbsent'])
                    ? 'recording_stop_worker_absent' : 'recording_stop_upload_unconfirmed');
                return false;
            }
            $this->claimOperation($recording, ['status' => 'processing', 'playback_manifest' => $manifest,
                'retry_at' => null, 'failures' => 0,
                'last_error' => $manifest === [] ? 'recording_playback_manifest_unusable' : null]);
        }
        if ($recording->status === 'processing') {
            if (!$recording->expires_at || !$recording->expires_at->isFuture()) {
                return false;
            }
            if ($this->playbackFiles($recording)) {
                $this->claimOperation($recording, ['status' => 'ready']);
                return true;
            }
            if ($recording->driver === 'agora') {
                $this->recordFailure($recording, empty($recording->playback_manifest)
                    ? 'recording_playback_manifest_unusable' : 'recording_playback_pending');
            }
            return false;
        }
        if ($recording->completed_at || !AuctionRecording::allowsNewSessions()
            || $recording->driver !== config('recording.driver')
            || !in_array($recording->status, ['pending', 'acquired'], true)
            || !$this->auctionIsEligible($recording->live_video_id, $recording->channel)) {
            return false;
        }
        if ($recording->status === 'pending') {
            $this->transitionBeforeStart($recording, ['retry_at' => now()->addMinutes(3)]);
            if (!AuctionRecording::allowsNewSessions()
                || !$this->auctionIsEligible($recording->live_video_id, $recording->channel)) {
                return true;
            }
            $result = $this->request($recording, 'acquire');
            if (empty($result['resourceId'])) {
                throw new \RuntimeException('Missing recording resource');
            }
            $this->transitionBeforeStart($recording, [
                'resource_id' => $result['resourceId'], 'acquired_at' => now(), 'status' => 'acquired',
            ]);
            return true;
        }
        if ($recording->status === 'acquired') {
            if (!$recording->resource_id || !$recording->acquired_at || $recording->acquired_at->lte(now()->subMinutes(4))) {
                $this->transitionBeforeStart($recording, [
                    'status' => 'pending', 'resource_id' => null, 'acquired_at' => null,
                ]);
                return true;
            }
            if ($recording->driver === 'agora' && !app(AgoraService::class)->recordingReady($recording->channel)) {
                return false;
            }
            if (strpos($recording->prefix, '-') !== false) {
                $this->transitionBeforeStart($recording, ['prefix' => str_replace('-', '', $this->prefix($recording))]);
            }
            try {
                $result = $this->request($recording, 'start', function () use ($recording): void {
                    if (!AuctionRecording::allowsNewSessions() || $recording->driver !== config('recording.driver')) {
                        throw new RecordingClaimLost();
                    }
                    $this->transitionBeforeStart($recording, ['status' => 'starting'], true);
                    if (!AuctionRecording::allowsNewSessions()
                        || !$this->auctionIsEligible($recording->live_video_id, $recording->channel)
                        || !$this->operationClaim($recording)->whereNull('completed_at')->exists()) {
                        $this->claimOperation($recording, ['status' => 'acquired']);
                        throw new RecordingClaimLost();
                    }
                });
                if (empty($result['sid'])) {
                    throw new \RuntimeException('Missing recording sid');
                }
            } catch (RecordingClaimLost $exception) {
                throw $exception;
            } catch (AgoraStartRejected $exception) {
                if ($recording->status !== 'starting') {
                    throw $exception;
                } elseif ($exception->getCode() === 429) {
                    $this->claimOperation($recording, ['status' => 'acquired']);
                } else {
                    $this->claimOperation($recording, ['status' => 'pending', 'resource_id' => null, 'acquired_at' => null]);
                }
                throw $exception;
            } catch (\Throwable $exception) {
                if ($recording->status === 'starting') {
                    $this->claimOperation($recording, ['status' => 'start_unknown']);
                }
                throw $exception;
            }
            // The claim is never reused, including if a later worker flagged it as ambiguous.
            AuctionRecording::whereKey($recording->id)->whereIn('status', ['starting', 'start_unknown'])
                ->where('resource_id', $recording->resource_id)->whereNull('sid')
                ->update(['sid' => $result['sid'], 'status' => 'recording', 'retry_at' => null,
                    'failures' => 0, 'last_error' => null]);
            $recording->refresh();
            return false;
        }
        return false;
    }

    private function auctionIsEligible(int $id, string $channel): bool
    {
        $auction = LiveVideo::find($id, ['status', 'type', 'agora_channel_name']);

        return $auction && $auction->status === 'start' && $auction->type === 'live'
            && $auction->agora_channel_name === $channel;
    }

    private function operationClaim(AuctionRecording $recording)
    {
        return AuctionRecording::whereKey($recording->id)->where('status', $recording->status)
            ->where('retry_at', $recording->retry_at);
    }

    private function recordFailure(AuctionRecording $recording, string $code): void
    {
        $this->operationClaim($recording)->update(['failures' => $recording->failures + 1,
            'retry_at' => $this->retryAt($recording->failures), 'last_error' => $code]);
        $recording->refresh();
    }

    private function claimOperation(AuctionRecording $recording, array $changes, bool $firstStop = false): void
    {
        $attributes = (new AuctionRecording($changes))->getAttributes();
        $claim = $firstStop
            ? AuctionRecording::whereKey($recording->id)->where('status', 'recording')->whereNotNull('completed_at')
            : $this->operationClaim($recording);
        if ($claim->update($attributes) !== 1) {
            throw new RecordingClaimLost();
        }
        $recording->forceFill($changes)->syncOriginalAttributes(array_keys($changes));
    }

    private function transitionBeforeStart(AuctionRecording $recording, array $changes, bool $checkAuction = false): void
    {
        // Fence stale workers if the cache lock expires or is not shared.
        $claim = $this->operationClaim($recording)
            ->where('resource_id', $recording->resource_id)
            ->where('acquired_at', $recording->acquired_at)
            ->where('completed_at', $recording->completed_at);
        if ($checkAuction) {
            $claim->where('channel', $recording->channel)->whereNull('sid')
                ->where('acquired_at', '>', now()->subMinutes(4))
                ->whereHas('auction', function ($auction) use ($recording) {
                    $auction->where('status', 'start')->where('type', 'live')
                        ->where('agora_channel_name', $recording->channel);
                });
        }

        if ($claim->update($changes) !== 1) {
            throw new RecordingClaimLost();
        }
        $recording->forceFill($changes)->syncOriginalAttributes(array_keys($changes));
    }

    private function request(AuctionRecording $recording, string $action, ?callable $beforeStart = null): array
    {
        if ($recording->driver === 'mock') {
            if ($beforeStart !== null) {
                $beforeStart();
            }
            // No HTTP, token generation, S3 reads/writes or fake playable media.
            return ['resourceId' => 'mock-resource-' . $recording->id,
                'sid' => 'mock-sid-' . $recording->id,
                'serverResponse' => ['uploadingStatus' => 'uploaded']];
        }
        if ($recording->driver !== config('recording.driver') || $recording->disk !== 's3') {
            throw new \RuntimeException('Recording driver mismatch');
        }
        $agora = app(AgoraService::class);
        return $beforeStart === null
            ? $agora->recordingRequest($recording, $action)
            : $agora->recordingRequest($recording, $action, $beforeStart);
    }

    public function prefix(AuctionRecording $recording, bool $allowLegacy = true): string
    {
        $segment = $allowLegacy ? '(?:[a-zA-Z0-9]{32}|[a-f0-9]{8}(?:-[a-f0-9]{4}){3}-[a-f0-9]{12})' : '[a-zA-Z0-9]{32}';
        if (!in_array($recording->driver, ['mock', 'agora'], true)
            || $recording->disk !== ($recording->driver === 'mock' ? 'local' : 's3')
            || config('filesystems.disks.' . $recording->disk . '.driver') !== $recording->disk
            || !is_string($recording->prefix)
            || !preg_match('#\Arecordings/' . $recording->driver . '/' . $segment . '\z#', $recording->prefix)) {
            throw new \RuntimeException('Unsafe recording storage prefix');
        }
        if ($recording->driver === 'mock' && config('filesystems.disks.local.root') !== storage_path('app')) {
            throw new \RuntimeException('Mock recording storage has changed');
        }
        if ($recording->driver === 'agora' &&
            (config('recording.driver') !== 'agora' || !config('recording.live_enabled')
                || !is_string($recording->bucket) || trim($recording->bucket) === ''
                || $recording->bucket !== config('filesystems.disks.s3.bucket')
                || config('filesystems.disks.s3.root') || config('filesystems.disks.s3.endpoint'))) {
            throw new \RuntimeException('Live recording storage is disabled or has changed');
        }
        return $recording->prefix;
    }

    private function recoverCompletedUploadManifest(AuctionRecording $recording): array
    {
        if (!$recording->sid || !$recording->expires_at || !$recording->expires_at->isFuture()) {
            return [];
        }

        $prefix = $this->prefix($recording);
        $disk = $this->storageDisk($recording, $prefix);
        $path = $prefix . '/upload-completion.json';
        if (!$disk->exists($path)) {
            return [];
        }

        $evidence = json_decode($disk->get($path), true);
        if (data_get($evidence, 'sid') !== $recording->sid
            || data_get($evidence, 'serverResponse.uploadingStatus') !== 'uploaded') {
            return [];
        }

        return $this->completedUploadManifest($recording, $evidence);
    }

    private function completedUploadManifest(AuctionRecording $recording, array $result): ?array
    {
        if ($recording->driver === 'mock') {
            return null;
        }
        $files = data_get($result, 'serverResponse.fileList');
        if (!is_array($files)) {
            return [];
        }

        $segments = [];
        foreach ($files as $file) {
            $name = $file['fileName'] ?? null;
            if (!is_string($name)) {
                return [];
            }
            if (substr($name, -4) !== '.mp4') {
                continue;
            }
            if (!$this->isPlaybackName($name) || ($file['isPlayable'] ?? false) !== true) {
                return [];
            }
            $start = $file['sliceStartTime'] ?? null;
            $segments[$name] = is_int($start) && $start >= 0 ? $start : null;
        }

        // Use the provider's chronology when all segments have a start time.
        $hasTimes = !in_array(null, $segments, true);
        uksort($segments, function (string $first, string $second) use ($segments, $hasTimes): int {
            $timeOrder = $hasTimes ? $segments[$first] <=> $segments[$second] : 0;
            return $timeOrder ?: $this->comparePlaybackNames($first, $second);
        });
        return array_keys($segments);
    }

    public function playbackFiles(AuctionRecording $recording): array
    {
        $prefix = $this->prefix($recording);
        $manifest = $recording->playback_manifest;
        if ($manifest === [] || ($recording->driver === 'agora' && $manifest === null && $recording->status !== 'ready')) {
            return [];
        }

        $disk = $this->storageDisk($recording, $prefix);
        $expectedNames = $manifest === null ? null : array_fill_keys($manifest, true);
        $inventory = [];
        foreach ($disk->getDriver()->listContents($prefix) as $object) {
            $path = $object['path'];
            $name = substr($path, strlen($prefix) + 1);
            if ($object['type'] !== 'file' || strpos($path, $prefix . '/') !== 0
                || !$this->isPlaybackName($name) || ($expectedNames !== null && !isset($expectedNames[$name]))) {
                continue;
            }
            if ($manifest === null && $recording->driver === 'agora') {
                $session = preg_quote($recording->sid . '_' . $recording->channel, '/');
                if (!$recording->sid || !preg_match('/\A(?:bak[0-9]+_)?' . $session . '_[0-9]+\.mp4\z/', $name)) {
                    continue;
                }
            }
            // Flysystem's S3 and local listing include size, saving a metadata call per segment.
            $size = $object['size'] ?? $disk->size($path);
            $inventory[$name] = is_numeric($size) && $size > 0;
        }

        if ($manifest === null) {
            // Historical ready rows lack an expected segment count. Reject visible invalid media.
            $manifest = array_keys($inventory);
            usort($manifest, [$this, 'comparePlaybackNames']);
        }
        foreach ($manifest as $name) {
            if (empty($inventory[$name])) {
                return [];
            }
        }

        return array_map(function (string $name) use ($prefix): string {
            return $prefix . '/' . $name;
        }, $manifest);
    }

    private function isPlaybackName(string $name): bool
    {
        return strpos($name, '..') === false && preg_match('/\A[A-Za-z0-9_][A-Za-z0-9._-]*\.mp4\z/', $name);
    }

    private function storageDisk(AuctionRecording $recording, string $prefix)
    {
        $disk = Storage::disk($recording->disk);
        if ($recording->disk === 'local') {
            $directory = realpath($disk->path($prefix));
            $expected = realpath($disk->path('')) . DIRECTORY_SEPARATOR
                . str_replace('/', DIRECTORY_SEPARATOR, $prefix);
            if ($directory !== false && $directory !== $expected) {
                throw new \RuntimeException('Mock recording directory resolves outside its prefix');
            }
        }
        return $disk;
    }

    private function comparePlaybackNames(string $first, string $second): int
    {
        // Agora prepends bak0, bak1, ... after failover, with segment numbering restarting.
        $firstBackup = preg_match('/\Abak([0-9]+)_/', $first, $match) ? (int) $match[1] : -1;
        $secondBackup = preg_match('/\Abak([0-9]+)_/', $second, $match) ? (int) $match[1] : -1;
        return ($firstBackup <=> $secondBackup) ?: strnatcmp($first, $second) ?: strcmp($first, $second);
    }
}
