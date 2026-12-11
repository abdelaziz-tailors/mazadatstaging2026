<?php

namespace App\Services;

use App\Exceptions\AgoraStartRejected;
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
                if (!$video || $video->status !== 'start' || $video->type !== 'live' || !$video->agora_channel_name) {
                    return;
                }
                $driver = config('recording.driver');
                if (!in_array($driver, ['mock', 'agora'], true)) {
                    throw new \RuntimeException('Unknown recording driver');
                }
                // Readiness checks happen before acquire; mock never reaches Agora.
                if ($driver === 'agora' && !app(AgoraService::class)->recordingReady($video->agora_channel_name)) {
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
            if (!$recording->retry_at || !$recording->retry_at->isFuture()) {
                $this->advanceWithRetry($recording, $video);
            }
            if ($recording->expires_at && !$recording->expires_at->isFuture()
                && ($recording->status !== 'deleted' || !$recording->retry_at || !$recording->retry_at->isFuture())
                && (!$recording->deletion_retry_at || !$recording->deletion_retry_at->isFuture())) {
                $this->deleteExpiredMedia($recording);
            }
        } finally {
            $lock->release();
        }
    }

    private function advanceWithRetry(AuctionRecording $recording, ?LiveVideo $video): void
    {
        try {
            $this->advance($recording, $video);
            $recording->update(['failures' => 0, 'retry_at' => null,
                'last_error' => $recording->status === 'start_unknown' ? 'operator_recovery_required' : null]);
        } catch (\Throwable $exception) {
            // Persist a safe error code, never upstream response text.
            $recording->update(['failures' => $recording->failures + 1,
                'retry_at' => $this->retryAt($recording->failures),
                'last_error' => $recording->status === 'start_unknown'
                    ? 'operator_recovery_required' : 'recording_operation_failed']);
        }
    }

    private function deleteExpiredMedia(AuctionRecording $recording): void
    {
        try {
            $disk = Storage::disk($recording->disk);
            $prefix = $this->prefix($recording);
            if (count($disk->allFiles($prefix)) && !$disk->deleteDirectory($prefix)) {
                throw new \RuntimeException('Recording deletion failed');
            }
            if (count($disk->allFiles($prefix))) {
                throw new \RuntimeException('Recording deletion verification failed');
            }
            $recording->update([
                'status' => in_array($recording->status, ['processing', 'ready'], true) ? 'deleted' : $recording->status,
                'deletion_failures' => 0, 'deletion_retry_at' => null,
            ]);
        } catch (\Throwable $exception) {
            $recording->update(['deletion_failures' => $recording->deletion_failures + 1,
                'deletion_retry_at' => $this->retryAt($recording->deletion_failures)]);
        }
    }

    private function retryAt(int $failures): \Illuminate\Support\Carbon
    {
        return now()->addSeconds(min(3600, 60 * (2 ** min(6, $failures))));
    }

    private function advance(AuctionRecording $recording, ?LiveVideo $video): void
    {
        if ((!$video || $video->status === 'end') && !$recording->completed_at) {
            $completed = $video && $video->end_at ? \Carbon\Carbon::parse($video->end_at) : now();
            $recording->update(['completed_at' => $completed, 'expires_at' => $completed->copy()->addHours(48)]);
        }
        if (in_array($recording->status, ['starting', 'start_unknown'], true)) {
            // A lost start response cannot safely be retried without its sid.
            $recording->update(['status' => 'start_unknown', 'last_error' => 'operator_recovery_required']);
            return;
        }
        if ($recording->completed_at && in_array($recording->status, ['pending', 'acquired'], true)) {
            $recording->update(['status' => 'deleted']);
        }
        if (in_array($recording->status, ['recording', 'stopping'], true)) {
            $action = $recording->completed_at ? 'stop' : 'query';
            if ($action === 'stop') {
                $recording->update(['status' => 'stopping']);
            }
            $result = $this->request($recording, $action);
            if ($action === 'stop' || !empty($result['workerAbsent'])) {
                if (data_get($result, 'serverResponse.uploadingStatus') !== 'uploaded'
                    && (empty($result['workerAbsent']) || !$this->playbackFiles($recording))) {
                    throw new \RuntimeException('Recording upload is incomplete');
                }
                $recording->update(['status' => 'processing']);
            }
        }
        if ($recording->expires_at && !$recording->expires_at->isFuture()) {
            return;
        }
        if ($recording->status === 'processing' && count($this->playbackFiles($recording))) {
            $recording->update(['status' => 'ready']);
        }
        if ($recording->completed_at || in_array($recording->status, ['ready', 'deleted', 'processing'], true)) {
            return;
        }
        if ($recording->status === 'pending') {
            $result = $this->request($recording, 'acquire');
            if (empty($result['resourceId'])) {
                throw new \RuntimeException('Missing recording resource');
            }
            $recording->update(['resource_id' => $result['resourceId'], 'acquired_at' => now(), 'status' => 'acquired']);
            return;
        }
        if ($recording->status === 'acquired') {
            if ($recording->acquired_at->lt(now()->subMinutes(4))) {
                $recording->update(['status' => 'pending', 'resource_id' => null, 'acquired_at' => null]);
                return;
            }
            if ($recording->driver === 'agora' && !app(AgoraService::class)->recordingReady($recording->channel)) {
                return;
            }
            if (strpos($recording->prefix, '-') !== false) {
                $recording->update(['prefix' => str_replace('-', '', $this->prefix($recording))]);
            }
            try {
                $result = $this->request($recording, 'start', function () use ($recording) {
                    $recording->update(['status' => 'starting']);
                });
                if (empty($result['sid'])) {
                    throw new \RuntimeException('Missing recording sid');
                }
            } catch (AgoraStartRejected $exception) {
                if ($recording->status !== 'starting') {
                    throw $exception;
                } elseif ($exception->getCode() === 429) {
                    $recording->update(['status' => 'acquired']);
                } else {
                    $recording->update(['status' => 'pending', 'resource_id' => null, 'acquired_at' => null]);
                }
                throw $exception;
            } catch (\Throwable $exception) {
                if ($recording->status === 'starting') {
                    $recording->update(['status' => 'start_unknown']);
                }
                throw $exception;
            }
            $recording->update(['sid' => $result['sid'], 'status' => 'recording']);
        }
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
            || !preg_match('#\Arecordings/' . $recording->driver . '/' . $segment . '\z#', $recording->prefix)) {
            throw new \RuntimeException('Unsafe recording storage prefix');
        }
        if ($recording->driver === 'agora' &&
            (config('recording.driver') !== 'agora' || !config('recording.live_enabled')
                || $recording->bucket !== config('filesystems.disks.s3.bucket'))) {
            throw new \RuntimeException('Live recording storage is disabled');
        }
        return $recording->prefix;
    }

    public function playbackFiles(AuctionRecording $recording): array
    {
        return array_values(array_filter(Storage::disk($recording->disk)->allFiles($this->prefix($recording)),
            function ($file) use ($recording) {
                return strpos($file, $recording->prefix . '/') === 0
                    && strpos($file, '..') === false && substr($file, -4) === '.mp4';
            }));
    }
}
