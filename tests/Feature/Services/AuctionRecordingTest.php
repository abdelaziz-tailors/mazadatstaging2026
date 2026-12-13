<?php

namespace Tests\Feature\Services;

use App\Http\Controllers\api\Live\AuctionReplayController;
use App\Jobs\ReconcileAuctionRecording;
use App\Models\AuctionRecording;
use App\Models\LiveVideo;
use App\Services\AgoraService;
use App\Services\AuctionRecordingService;
use App\Services\LifecycleNotificationService;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

class AuctionRecordingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        \Laravel\Telescope\Telescope::stopRecording();
        $this->mock(LifecycleNotificationService::class)->shouldReceive('transitioned')->byDefault();
        // Never use the repository's configured database or run its migrations.
        config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => ':memory:',
            'database.connections.sqlite.url' => null,
            'recording.enabled' => true, 'recording.driver' => 'mock',
            'recording.live_enabled' => false, 'cache.default' => 'array']);
        DB::purge('sqlite');
        Schema::create('live_videos', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('user_id')->default(1);
            // Eloquent caches guardable columns across test cases using LiveVideo.
            $table->unsignedBigInteger('partner_id')->nullable();
            $table->string('date_start_at')->nullable();
            $table->string('time_start_at')->nullable();
            $table->timestamp('upcoming_reminder_sent_at')->nullable();
            $table->string('status');
            $table->string('type');
            $table->string('agora_channel_name');
            $table->timestamp('end_at')->nullable();
            $table->timestamps();
        });
        require_once database_path('migrations/2026_10_18_000000_create_auction_recordings_table.php');
        (new \CreateAuctionRecordingsTable())->up();
        require_once database_path('migrations/2026_12_11_000000_add_deletion_retry_to_auction_recordings.php');
        (new \AddDeletionRetryToAuctionRecordings())->up();
        require_once database_path('migrations/2026_12_13_000000_add_playback_manifest_to_auction_recordings.php');
        (new \AddPlaybackManifestToAuctionRecordings())->up();
        Storage::fake('local');
    }

    private function expectNoHttp(): void
    {
        Http::fake(function () {
            $this->fail('Unexpected HTTP request');
        });
    }

    private function video(): LiveVideo
    {
        return LiveVideo::create(['status' => 'start', 'type' => 'live', 'agora_channel_name' => 'auction-test']);
    }

    private function tick(LiveVideo $video): AuctionRecording
    {
        app(AuctionRecordingService::class)->reconcile($video->id);
        return AuctionRecording::where('live_video_id', $video->id)->firstOrFail();
    }

    private function authenticate(int $userId): void
    {
        \Illuminate\Support\Facades\Auth::shouldReceive('guard')->with('api')->andReturn(new class($userId) {
            private $userId;
            public function __construct($id) { $this->userId = $id; }
            public function id() { return $this->userId; }
        });
    }

    public function test_manifest_migration_preserves_a_historical_recording(): void
    {
        config(['database.connections.manifest_fixture' => config('database.connections.sqlite')]);
        DB::setDefaultConnection('manifest_fixture');
        try {
            (new \CreateAuctionRecordingsTable())->up();
            $historicalId = DB::table('auction_recordings')->insertGetId([
                'live_video_id' => 1, 'driver' => 'agora', 'disk' => 's3',
                'channel' => 'historical', 'uid' => '123', 'prefix' => 'recordings/agora/' . str_repeat('a', 32),
                'status' => 'ready', 'sid' => 'existing-sid', 'expires_at' => now()->addHour()]);
            (new \AddPlaybackManifestToAuctionRecordings())->up();
            $historical = AuctionRecording::findOrFail($historicalId);
            $this->assertSame('existing-sid', $historical->sid);
            $this->assertSame('ready', $historical->status);
            $this->assertArrayHasKey('playback_manifest', $historical->getAttributes());
            $this->assertNull($historical->playback_manifest);
        } finally {
            DB::disconnect('manifest_fixture');
            DB::setDefaultConnection('sqlite');
        }
    }

    public function test_mock_lifecycle_is_idempotent_and_never_calls_agora(): void
    {
        $this->expectNoHttp();
        $video = $this->video();
        $recording = $this->tick($video);
        $this->assertSame('acquired', $recording->status);
        $this->assertMatchesRegularExpression('#^recordings/mock/[a-zA-Z0-9]{32}$#D', $recording->prefix);
        $this->assertSame('recording', $this->tick($video)->status);
        $this->tick($video);
        $this->assertSame(1, AuctionRecording::count());
        $video->update(['status' => 'end', 'end_at' => now()]);
        $recording = $this->tick($video);
        $this->assertSame('processing', $recording->status);
        $this->assertSame(48 * 3600, $recording->expires_at->diffInSeconds($recording->completed_at));
        Storage::disk('local')->put($recording->prefix . '/replay.mp4', 'fixture');
        $this->assertSame('ready', $this->tick($video)->status);
        Http::assertNothingSent();
    }

    public function test_expiry_removes_media_and_late_uploads(): void
    {
        $video = $this->video();
        $recording = $this->tick($video);
        $recording->update(['status' => 'ready', 'completed_at' => now()->subHours(49), 'expires_at' => now()->subHour()]);
        $file = $recording->prefix . '/replay.mp4';
        $unrelated = $recording->prefix . 'other/replay.mp4';
        Storage::disk('local')->put($file, 'fixture');
        Storage::disk('local')->put($unrelated, 'unrelated fixture');
        $recording = $this->tick($video);
        $this->assertSame('deleted', $recording->status);
        Storage::disk('local')->assertMissing($file);
        Storage::disk('local')->put($file, 'late upload');
        $this->tick($video);
        Storage::disk('local')->assertExists($file);
        $recording->update(['deletion_retry_at' => now()->subSecond()]);
        $this->tick($video);
        Storage::disk('local')->assertMissing($file);
        Storage::disk('local')->assertExists($unrelated);
    }

    public function test_tombstone_dispatch_respects_the_lifecycle_cutoff_and_retry_time(): void
    {
        Queue::fake();
        config(['recording.s3_lifecycle_cleanup' => true]);
        $eligible = [];
        foreach ([
            [71, now()->subMinute(), 0, true],
            [72, now()->subMinute(), 0, false],
            [71, now()->addMinute(), 0, false],
            [73, now()->subMinute(), 1, true],
            [73, now()->addMinute(), 1, false],
            [74, null, 0, true],
        ] as [$hours, $nextSweep, $failures, $shouldDispatch]) {
            $recording = $this->tick($this->video());
            $recording->update(['disk' => 's3', 'status' => 'deleted',
                'completed_at' => now()->subHours($hours + 48),
                'expires_at' => now()->subHours($hours),
                'deletion_retry_at' => $nextSweep, 'deletion_failures' => $failures]);
            if ($shouldDispatch) {
                $eligible[] = $recording->live_video_id;
            }
        }

        $this->artisan('recordings:reconcile')->assertExitCode(0);
        Queue::assertPushed(ReconcileAuctionRecording::class, count($eligible));
        foreach ($eligible as $auctionId) {
            Queue::assertPushed(ReconcileAuctionRecording::class, fn ($job) => $job->auctionId === $auctionId);
        }
        $this->assertSame(6, AuctionRecording::where('status', 'deleted')->count());
    }

    public function test_ended_legacy_recordings_receive_expiration_during_drain(): void
    {
        Queue::fake();
        $endedAt = now()->subHours(12)->startOfSecond();
        $active = $this->tick($this->video());
        $active->update(['status' => 'ready']);
        $ended = $this->video();
        $recording = $this->tick($ended);
        $recording->update(['status' => 'ready']);
        $ended->update(['status' => 'end', 'end_at' => $endedAt]);
        config(['recording.drain_only' => true]);

        $this->artisan('recordings:reconcile')->assertExitCode(0);
        Queue::assertPushed(ReconcileAuctionRecording::class, 1);
        Queue::assertPushed(ReconcileAuctionRecording::class, fn ($job) => $job->auctionId === $ended->id);

        $recording = $this->tick($ended);
        $this->assertTrue($recording->completed_at->equalTo($endedAt));
        $this->assertTrue($recording->expires_at->equalTo($endedAt->copy()->addHours(48)));
    }

    public function test_lost_start_response_is_never_automatically_restarted(): void
    {
        $this->expectNoHttp();
        $video = $this->video();
        $recording = $this->tick($video);
        $recording->update(['status' => 'starting']);
        $this->assertSame('starting', $this->tick($video)->status);
        AuctionRecording::whereKey($recording->id)->update(['updated_at' => now()->subMinutes(4)]);
        $this->assertSame('start_unknown', $this->tick($video)->status);
        $this->assertSame('start_unknown', $this->tick($video)->status);
        Http::assertNothingSent();
    }

    public function test_invalid_storage_prefix_is_rejected_and_backed_off(): void
    {
        $video = $this->video();
        $recording = $this->tick($video);
        $recording->update(['status' => 'ready', 'prefix' => '../unrelated',
            'completed_at' => now()->subHours(49), 'expires_at' => now()->subHour()]);
        $recording = $this->tick($video);
        $this->assertSame(1, $recording->deletion_failures);
        $this->assertTrue($recording->deletion_retry_at->isFuture());
        $this->assertSame(1, $this->tick($video)->deletion_failures);
    }

    public function test_cleanup_rejects_storage_drift_before_resolving_a_disk(): void
    {
        $video = $this->video();
        $recording = $this->tick($video);
        $this->configureAgora();
        $recording->update(['status' => 'ready', 'driver' => 'agora', 'disk' => 's3',
            'prefix' => 'recordings/agora/' . str_repeat('a', 32), 'bucket' => 'previous-bucket',
            'completed_at' => now()->subHours(49), 'expires_at' => now()->subHour()]);
        Storage::shouldReceive('disk')->never();
        $recording = $this->tick($video);
        $this->assertSame(1, $recording->deletion_failures);

        $recording->update(['bucket' => 'test-bucket', 'deletion_retry_at' => null]);
        config(['filesystems.disks.s3.endpoint' => 'https://unexpected.invalid']);
        $recording = $this->tick($video);
        $this->assertSame(2, $recording->deletion_failures);

        config(['filesystems.disks.s3.endpoint' => null, 'filesystems.disks.s3.driver' => 'local']);
        $recording->update(['deletion_retry_at' => null]);
        $this->assertSame(3, $this->tick($video)->deletion_failures);
    }

    public function test_cleanup_retries_when_storage_still_lists_files_after_deletion(): void
    {
        $video = $this->video();
        $recording = $this->tick($video);
        $this->configureAgora();
        $recording->update(['status' => 'ready', 'driver' => 'agora', 'disk' => 's3',
            'prefix' => 'recordings/agora/' . str_repeat('a', 32), 'bucket' => 'test-bucket',
            'completed_at' => now()->subHours(49), 'expires_at' => now()->subHour()]);
        $file = $recording->prefix . '/segment.mp4';
        $disk = Mockery::mock();
        Storage::shouldReceive('disk')->with('s3')->andReturn($disk);
        $disk->shouldReceive('allFiles')->with($recording->prefix)->times(4)->andReturn([$file], [$file], [$file], []);
        $disk->shouldReceive('deleteDirectory')->with($recording->prefix)->twice()->andReturn(true);

        $recording = $this->tick($video);
        $this->assertSame('ready', $recording->status);
        $this->assertSame(1, $recording->deletion_failures);
        $this->assertTrue($recording->deletion_retry_at->isFuture());
        $recording->update(['deletion_retry_at' => now()->subSecond()]);

        $recording = $this->tick($video);
        $this->assertSame('deleted', $recording->status);
        $this->assertSame(0, $recording->deletion_failures);
    }

    public function test_stale_cleanup_cannot_overwrite_a_concurrent_stop_result(): void
    {
        $video = $this->video();
        $recording = $this->tick($video);
        $this->configureAgora();
        $recording->update(['status' => 'stopping', 'driver' => 'agora', 'disk' => 's3',
            'prefix' => 'recordings/agora/' . str_repeat('a', 32), 'bucket' => 'test-bucket',
            'retry_at' => now()->addMinute(), 'completed_at' => now()->subHours(49), 'expires_at' => now()->subHour()]);
        $disk = Mockery::mock();
        Storage::shouldReceive('disk')->with('s3')->andReturn($disk);
        $disk->shouldReceive('allFiles')->with($recording->prefix)->once()
            ->andReturn([$recording->prefix . '/segment.mp4']);
        $disk->shouldReceive('deleteDirectory')->with($recording->prefix)->once()
            ->andReturnUsing(function () use ($recording) {
                AuctionRecording::whereKey($recording->id)->update(['status' => 'processing', 'retry_at' => null]);
                return false;
            });

        $recording = $this->tick($video);
        $this->assertSame('processing', $recording->status);
        $this->assertNull($recording->retry_at);
        $this->assertNull($recording->deletion_retry_at);
        $this->assertSame(0, $recording->deletion_failures);
    }

    public function test_live_gate_prevents_all_network_operations(): void
    {
        $this->expectNoHttp();
        config(['recording.driver' => 'agora']);
        $this->expectException(\RuntimeException::class);
        try {
            app(AgoraService::class)->recordingReady('test');
        } finally {
            Http::assertNothingSent();
        }
    }

    public function test_photos_and_disabled_recording_do_not_create_sessions(): void
    {
        $video = $this->video();
        $video->update(['type' => 'photo']);
        app(AuctionRecordingService::class)->reconcile($video->id);
        $video->update(['type' => 'live']);
        config(['recording.enabled' => false]);
        app(AuctionRecordingService::class)->reconcile($video->id);
        $this->assertSame(0, AuctionRecording::count());
    }

    public function test_lock_prevents_concurrent_reconciliation(): void
    {
        $video = $this->video();
        $lock = \Illuminate\Support\Facades\Cache::lock('auction-recording:' . $video->id, 180);
        $lock->get();
        app(AuctionRecordingService::class)->reconcile($video->id);
        $this->assertSame(0, AuctionRecording::count());
        $lock->release();
        $this->assertSame('acquired', $this->tick($video)->status);
    }

    public function test_stop_failure_retries_after_backoff(): void
    {
        $video = $this->video();
        $recording = $this->tick($video);
        $recording->update(['driver' => 'agora', 'disk' => 's3', 'status' => 'recording', 'sid' => 'test']);
        config(['recording.driver' => 'agora']);
        $agora = Mockery::mock(AgoraService::class);
        $agora->shouldReceive('recordingRequest')->once()->withArgs(function ($row, $action) {
            return $action === 'stop';
        })->andThrow(new \RuntimeException('private upstream failure'));
        $this->app->instance(AgoraService::class, $agora);
        $video->update(['status' => 'end', 'end_at' => now()]);
        $this->assertSame('stopping', $this->tick($video)->status);
        $this->assertSame('recording_stop_failed', $recording->fresh()->last_error);
        $this->tick($video); // backoff suppresses a second request
        $recording->update(['retry_at' => now()->subSecond()]);
        $agora->shouldReceive('recordingRequest')->once()
            ->andReturn(['serverResponse' => ['uploadingStatus' => 'backuped']]);
        $recording = $this->tick($video);
        $this->assertSame('stopping', $recording->status);
        $this->assertSame('recording_stop_upload_unconfirmed', $recording->last_error);
        $this->assertTrue($recording->retry_at->isFuture());
        $recording->update(['retry_at' => now()->subSecond()]);
        $agora->shouldReceive('recordingRequest')->once()->andReturn($this->uploadedStop());
        Storage::fake('s3');
        config(['recording.live_enabled' => true]);
        // Correct persisted prefix before the storage verification.
        $recording->update(['prefix' => 'recordings/agora/' . \Illuminate\Support\Str::uuid(),
            'bucket' => 'test-bucket']);
        config(['filesystems.disks.s3.bucket' => 'test-bucket']);
        $this->assertSame('processing', $this->tick($video)->status);
    }

    public function test_stale_job_cannot_start_after_another_worker_claims_the_recording(): void
    {
        $video = $this->video();
        $recording = $this->tick($video);
        $recording->update(['driver' => 'agora', 'disk' => 's3']);
        $this->configureAgora();

        $agora = $this->mock(AgoraService::class);
        $agora->shouldReceive('recordingReady')->once()->andReturnUsing(function () use ($video) {
            // Interleave workers after the first reads "acquired", simulating lost cache ownership.
            \Illuminate\Support\Facades\Cache::lock('auction-recording:' . $video->id)->forceRelease();
            (new ReconcileAuctionRecording($video->id))->handle(app(AuctionRecordingService::class));
            return true;
        });
        $agora->shouldReceive('recordingReady')->once()->andReturn(true);
        $starts = 0;
        $agora->shouldReceive('recordingRequest')->twice()->andReturnUsing(
            function ($row, $action, $claim) use (&$starts) {
                $this->assertSame('start', $action);
                $claim();
                $starts++;
                return ['sid' => 'winning-session'];
            }
        );

        (new ReconcileAuctionRecording($video->id))->handle(app(AuctionRecordingService::class));

        $this->assertSame(1, $starts);
        $this->assertSame('recording', $recording->fresh()->status);
        $this->assertSame('winning-session', $recording->fresh()->sid);
        $this->assertSame(0, $recording->fresh()->failures);
    }

    public function test_expired_stop_and_deletion_keep_separate_retry_state(): void
    {
        $video = $this->video();
        $recording = $this->tick($video);
        $this->configureAgora();
        $video->update(['status' => 'end', 'end_at' => now()->subHours(49)]);
        $recording->update(['driver' => 'agora', 'disk' => 's3', 'status' => 'stopping', 'sid' => 'session',
            'prefix' => 'recordings/agora/' . str_repeat('a', 32), 'bucket' => 'test-bucket']);
        $disk = Mockery::mock();
        Storage::shouldReceive('disk')->with('s3')->andReturn($disk);
        $disk->shouldReceive('allFiles')->with($recording->prefix)->once()->andReturn(['replay.mp4']);
        $disk->shouldReceive('deleteDirectory')->with($recording->prefix)->once()->andReturn(false);
        $agora = $this->mock(AgoraService::class);
        $agora->shouldReceive('recordingRequest')->with(Mockery::type(AuctionRecording::class), 'stop')
            ->once()->andThrow(new \RuntimeException('Stop failed'));

        $recording = $this->tick($video);
        $this->assertSame('stopping', $recording->status);
        $this->assertTrue($recording->retry_at->isFuture());
        $this->assertTrue($recording->deletion_retry_at->isFuture());

        $recording->update(['retry_at' => now()->subSecond()]);
        $agora->shouldReceive('recordingRequest')->with(Mockery::type(AuctionRecording::class), 'stop')
            ->once()->andReturn($this->uploadedStop());
        $recording = $this->tick($video);
        $this->assertSame('processing', $recording->status);
        $this->assertNull($recording->retry_at);
        $this->assertSame(1, $recording->deletion_failures);

        $recording->update(['deletion_retry_at' => now()->subSecond()]);
        $disk->shouldReceive('allFiles')->with($recording->prefix)->once()->andReturn([]);
        $recording = $this->tick($video);
        $this->assertSame('deleted', $recording->status);
        $this->assertTrue($recording->deletion_retry_at->isFuture());
    }

    public function test_worker_absence_leaves_stop_unconfirmed_even_when_media_is_present(): void
    {
        $video = $this->video();
        $recording = $this->tick($video);
        $this->configureAgora();
        Storage::fake('s3');
        $video->update(['status' => 'end', 'end_at' => now()]);
        $recording->update(['driver' => 'agora', 'disk' => 's3', 'status' => 'stopping', 'sid' => 'session',
            'prefix' => 'recordings/agora/' . str_repeat('a', 32), 'bucket' => 'test-bucket']);
        $this->mock(AgoraService::class)->shouldReceive('recordingRequest')
            ->with(Mockery::type(AuctionRecording::class), 'stop')->twice()->andReturn(['workerAbsent' => true]);

        $recording = $this->tick($video);
        $this->assertSame('stopping', $recording->status);
        $this->assertTrue($recording->retry_at->isFuture());
        $recording->update(['retry_at' => now()->subSecond()]);
        Storage::disk('s3')->put($recording->prefix . '/replay.mp4', 'fixture');
        $this->assertSame('stopping', $this->tick($video)->status);
        $this->assertSame('recording_stop_worker_absent', $recording->fresh()->last_error);
    }

    /** @dataProvider lostStopResponses */
    public function test_stop_recovers_provider_manifest_and_waits_for_every_nonempty_mp4(?array $response): void
    {
        $video = $this->video();
        $recording = $this->tick($video);
        $this->configureAgora();
        $disk = Storage::fake('s3');
        $recording->update(['driver' => 'agora', 'disk' => 's3', 'status' => 'recording', 'sid' => 'session',
            'prefix' => 'recordings/agora/' . str_repeat('a', 32), 'bucket' => 'test-bucket']);
        $video->update(['status' => 'end', 'end_at' => now()]);

        $stop = $this->mock(AgoraService::class)->shouldReceive('recordingRequest')
            ->with(Mockery::type(AuctionRecording::class), 'stop')->twice();
        if ($response === null) {
            $stop->andThrow(new \RuntimeException('Lost Stop response'));
        } else {
            $stop->andReturn($response);
        }

        $evidence = $this->uploadedStop();
        $evidence['sid'] = 'wrong-session';
        $evidence['serverResponse']['fileList'][] = ['fileName' => 'replay2.mp4', 'isPlayable' => true];
        $path = $recording->prefix . '/upload-completion.json';
        $disk->put($path, json_encode($evidence));
        $disk->put($recording->prefix . '/replay.mp4', 'complete');
        $this->assertSame('stopping', $this->tick($video)->status);

        $evidence['sid'] = $recording->sid;
        $disk->put($path, json_encode($evidence));
        $disk->put($recording->prefix . '/replay2.mp4', '');
        $recording->update(['retry_at' => now()->subSecond()]);
        $recording = $this->tick($video);
        $this->assertSame('processing', $recording->status);
        $this->assertSame(['replay.mp4', 'replay2.mp4'], $recording->playback_manifest);

        $disk->put($recording->prefix . '/replay2.mp4', 'complete');
        $recording->update(['retry_at' => now()->subSecond()]);
        $this->assertTrue($this->tick($video)->replayAvailable());
    }

    public function lostStopResponses(): array
    {
        return [
            'missing response' => [null],
            'empty response' => [[]],
            'absent worker' => [['workerAbsent' => true]],
        ];
    }

    private function uploadedStop(): array
    {
        return ['serverResponse' => ['uploadingStatus' => 'uploaded',
            'fileList' => [['fileName' => 'replay.mp4', 'isPlayable' => true]]]];
    }

    public function test_drain_pauses_discovery_and_queued_start_but_continues_query_stop_replay_and_cleanup(): void
    {
        $this->configureAgora();
        Storage::fake('s3');
        $first = $this->video();
        $second = $this->video();
        $pending = $this->video();
        $undiscovered = $this->video();
        $agora = $this->mock(AgoraService::class);
        $agora->shouldReceive('recordingReady')->times(3)->andReturn(true);
        $agora->shouldReceive('recordingRequest')->with(Mockery::type(AuctionRecording::class), 'acquire')
            ->twice()->andReturn(['resourceId' => 'resource']);
        $agora->shouldReceive('recordingRequest')->once()->withArgs(function ($recording, $action, $claim) {
            return $action === 'start' && is_callable($claim);
        })->andReturnUsing(function ($recording, $action, $claim) {
            $claim();
            return ['sid' => 'session'];
        });
        $ongoing = $this->tick($first);
        $this->assertSame('recording', $this->tick($first)->status);
        $waiting = $this->tick($second);
        $waiting->update(['acquired_at' => now()->subMinutes(6)]);
        $waitingRecord = $waiting->replicate();
        $waitingRecord->live_video_id = $pending->id;
        $waitingRecord->prefix = 'recordings/agora/' . str_repeat('p', 32);
        $waitingRecord->status = 'pending';
        $waitingRecord->resource_id = null;
        $waitingRecord->save();

        config(['recording.drain_only' => true]);
        Queue::fake();
        $this->artisan('recordings:reconcile')->assertExitCode(0);
        Queue::assertPushed(ReconcileAuctionRecording::class, 1);
        (new ReconcileAuctionRecording($undiscovered->id))->handle(app(AuctionRecordingService::class));
        $this->assertFalse(AuctionRecording::where('live_video_id', $undiscovered->id)->exists());
        $this->assertSame('acquired', $this->tick($second)->status);
        $this->assertSame('pending', $this->tick($pending)->status);
        $agora->shouldReceive('recordingRequest')->with(Mockery::type(AuctionRecording::class), 'query')
            ->once()->andReturn([]);
        $this->assertSame('recording', $this->tick($first)->status);
        $first->update(['status' => 'end', 'end_at' => now()]);
        $backupedStop = $this->uploadedStop();
        $backupedStop['serverResponse']['uploadingStatus'] = 'backuped';
        $agora->shouldReceive('recordingRequest')->with(Mockery::type(AuctionRecording::class), 'stop')
            ->once()->andReturn($backupedStop);
        $this->assertSame('processing', $this->tick($first)->status);
        Storage::disk('s3')->put($ongoing->prefix . '/replay.mp4', 'complete');
        AuctionRecording::whereKey($ongoing->id)->update(['retry_at' => now()->subSecond()]);
        $ongoing = $this->tick($first);
        $this->assertSame('ready', $ongoing->status);
        $this->authenticate(1);
        $this->assertSame(200, app(AuctionReplayController::class)->show($first->id, Request::create('/'),
            app(AuctionRecordingService::class))->getStatusCode());
        $ongoing->update(['expires_at' => now()->subSecond()]);
        $this->assertSame('deleted', $this->tick($first)->status);

        config(['recording.drain_only' => false]);
        $this->assertSame('pending', $this->tick($second)->status);
        $pending->update(['status' => 'end', 'end_at' => now()]);
        $this->assertSame('deleted', $this->tick($pending)->status);
    }

    public function test_query_failure_with_visible_mp4_cannot_publish_or_delay_first_stop(): void
    {
        $video = $this->video();
        $recording = $this->tick($video);
        $this->configureAgora();
        Storage::fake('s3');
        $recording->update(['driver' => 'agora', 'disk' => 's3', 'status' => 'recording', 'sid' => 'session',
            'prefix' => 'recordings/agora/' . str_repeat('a', 32), 'bucket' => 'test-bucket']);
        Storage::disk('s3')->put($recording->prefix . '/replay.mp4', 'partial');
        $agora = $this->mock(AgoraService::class);
        $agora->shouldReceive('recordingRequest')->with(Mockery::type(AuctionRecording::class), 'query')
            ->once()->andReturn(['workerAbsent' => true]);
        $agora->shouldReceive('recordingRequest')->with(Mockery::type(AuctionRecording::class), 'stop')
            ->once()->andThrow(new \RuntimeException('Stop failed'));
        $recording = $this->tick($video);
        $this->assertSame('recording', $recording->status);
        $this->assertSame('recording_query_worker_absent', $recording->last_error);
        $this->assertTrue($recording->retry_at->isFuture());
        $video->update(['status' => 'end', 'end_at' => now()]);
        Queue::fake();
        $this->artisan('recordings:reconcile')->assertExitCode(0);
        Queue::assertPushed(ReconcileAuctionRecording::class, 1);
        $recording = $this->tick($video);
        $this->assertSame('stopping', $recording->status);
        $this->assertSame('recording_stop_failed', $recording->last_error);
        $this->assertEquals(1, $recording->failures);
        $this->assertTrue($recording->retry_at->isFuture());
        $this->assertSame('stopping', $this->tick($video)->status);
    }

    public function test_late_query_cannot_overwrite_stop_result_after_cache_lock_loss(): void
    {
        $video = $this->video();
        $recording = $this->tick($video);
        $this->configureAgora();
        Storage::fake('s3');
        $recording->update(['driver' => 'agora', 'disk' => 's3', 'status' => 'recording', 'sid' => 'session',
            'prefix' => 'recordings/agora/' . str_repeat('a', 32), 'bucket' => 'test-bucket']);
        $agora = $this->mock(AgoraService::class);
        $agora->shouldReceive('recordingRequest')->with(Mockery::type(AuctionRecording::class), 'query')
            ->once()->andReturnUsing(function () use ($video) {
                $video->update(['status' => 'end', 'end_at' => now()]);
                \Illuminate\Support\Facades\Cache::lock('auction-recording:' . $video->id)->forceRelease();
                $this->assertSame('processing', $this->tick($video)->status);
                return ['workerAbsent' => true];
            });
        $agora->shouldReceive('recordingRequest')->with(Mockery::type(AuctionRecording::class), 'stop')
            ->once()->andReturnUsing(function () use ($video) {
                \Illuminate\Support\Facades\Cache::lock('auction-recording:' . $video->id)->forceRelease();
                $this->assertSame('stopping', $this->tick($video)->status);
                return $this->uploadedStop();
            });

        $recording = $this->tick($video);
        $this->assertSame('processing', $recording->status);
        $this->assertSame('recording_playback_pending', $recording->last_error);
        $this->assertTrue($recording->retry_at->isFuture());
        $this->assertSame(['replay.mp4'], $recording->playback_manifest);
    }

    /** @dataProvider startInvalidations */
    public function test_start_claim_revalidates_after_readiness(string $change): void
    {
        $video = $this->video();
        $recording = $this->tick($video);
        $this->configureAgora();
        $recording->update(['driver' => 'agora', 'disk' => 's3']);
        $agora = $this->mock(AgoraService::class);
        $agora->shouldReceive('recordingReady')->once()->andReturnUsing(function () use ($video, $change) {
            if ($change === 'end') {
                LiveVideo::whereKey($video->id)->update(['status' => 'end', 'end_at' => now()]);
            } elseif ($change === 'channel') {
                LiveVideo::whereKey($video->id)->update(['agora_channel_name' => 'replaced']);
            } elseif ($change === 'deleted') {
                LiveVideo::whereKey($video->id)->delete();
            } else {
                config(['recording.drain_only' => true]);
            }
            return true;
        });
        $agora->shouldReceive('recordingRequest')->zeroOrMoreTimes()->andReturnUsing(function ($row, $action, $claim) {
            $claim();
            $this->fail('An ineligible Start was sent');
        });
        $this->assertSame('acquired', $this->tick($video)->status);
        $this->assertNull($recording->fresh()->sid);
        $this->assertNull($recording->fresh()->last_error);
    }

    public function startInvalidations(): array
    {
        return [['end'], ['channel'], ['deleted'], ['drain']];
    }

    public function test_replay_route_enforces_api_authentication(): void
    {
        $this->withoutMiddleware(\App\Http\Middleware\APISettings::class);
        $route = app('router')->getRoutes()->getByName('auction.replay');
        $this->assertContains('APISettings', $route->gatherMiddleware());
        $this->assertContains('auth:api', $route->gatherMiddleware());
        $this->getJson('/api/live/replay/42')->assertUnauthorized();
    }

    /** @dataProvider deniedReplay */
    public function test_replay_authorization_and_expiry(int $userId, bool $expired, int $expected): void
    {
        $video = $this->video();
        $recording = $this->tick($video);
        $video->update(['status' => 'end']);
        $recording->update(['status' => 'ready', 'expires_at' => $expired ? now()->subSecond() : now()->addHour()]);
        $this->authenticate($userId);
        try {
            app(AuctionReplayController::class)->show($video->id, Request::create('/'), app(AuctionRecordingService::class));
            $this->fail('Replay should be denied');
        } catch (HttpException $exception) {
            $this->assertSame($expected, $exception->getStatusCode());
        }
    }

    public static function deniedReplay(): array
    {
        return [[2, false, 403], [1, true, 410], [0, false, 403]];
    }

    public function test_signed_playback_is_capped_by_replay_expiry_and_can_be_redeemed(): void
    {
        $video = $this->video();
        $recording = $this->tick($video);
        $video->update(['status' => 'end']);
        $recording->update(['status' => 'ready', 'expires_at' => now()->addMinute()]);
        Storage::disk('local')->put($recording->prefix . '/replay.mp4', 'fixture');
        $this->authenticate(1);
        $controller = app(AuctionReplayController::class);
        $service = app(AuctionRecordingService::class);
        $response = $controller->show($video->id, Request::create('/'), $service);
        $data = $response->getData(true);
        $this->assertCount(1, $data['urls']);
        parse_str(parse_url($data['urls'][0], PHP_URL_QUERY), $query);
        $this->assertSame($recording->fresh()->expires_at->timestamp, (int) $query['expires']);
        $playback = $controller->show($video->id, Request::create($data['urls'][0]), $service);
        $this->assertSame('video/mp4', $playback->headers->get('Content-Type'));
    }

    public function test_unsigned_file_request_is_denied(): void
    {
        $video = $this->video();
        $recording = $this->tick($video);
        $video->update(['status' => 'end']);
        $recording->update(['status' => 'ready', 'expires_at' => now()->addHour()]);
        $this->authenticate(1);
        $this->expectException(HttpException::class);
        app(AuctionReplayController::class)->show($video->id,
            Request::create('/?file=arbitrary.mp4'), app(AuctionRecordingService::class));
    }

    public function test_ready_replay_rejects_empty_or_partial_media(): void
    {
        $video = $this->video();
        $recording = $this->tick($video);
        $video->update(['status' => 'end']);
        $recording->update(['status' => 'ready', 'expires_at' => now()->addHour(),
            'playback_manifest' => ['part2.mp4', 'part10.mp4']]);
        $this->authenticate(1);
        $controller = app(AuctionReplayController::class);
        $service = app(AuctionRecordingService::class);
        $disk = Storage::disk('local');
        $prefix = $recording->prefix . '/';

        foreach (['missing', 'partial', 'empty-second'] as $condition) {
            if ($condition !== 'missing') {
                $disk->put($prefix . 'part2.mp4', 'video');
            }
            if ($condition === 'empty-second') {
                $disk->put($prefix . 'part10.mp4', '');
            }
            try {
                $controller->show($video->id, Request::create('/'), $service);
                $this->fail('Incomplete replay must be unavailable');
            } catch (HttpException $exception) {
                $this->assertSame(410, $exception->getStatusCode(), $condition);
            }
        }

        $disk->put($prefix . 'part10.mp4', 'video');
        $disk->put($prefix . 'part1-unexpected.mp4', 'video');
        $disk->put($prefix . 'index.m3u8', 'playlist');
        $response = $controller->show($video->id, Request::create('/'), $service);
        $paths = array_map(function ($url) {
            parse_str(parse_url($url, PHP_URL_QUERY), $query);
            return $query['file'];
        }, $response->getData(true)['urls']);
        $this->assertSame([$prefix . 'part2.mp4', $prefix . 'part10.mp4'], $paths);
    }

    public function test_redeeming_s3_replay_uses_original_signature_deadline(): void
    {
        $video = $this->video();
        $recording = $this->tick($video);
        $this->configureAgora();
        $disk = Storage::fake('s3');
        $video->update(['status' => 'end']);
        $recording->update(['driver' => 'agora', 'disk' => 's3', 'status' => 'ready',
            'prefix' => 'recordings/agora/' . str_repeat('a', 32), 'bucket' => 'test-bucket',
            'expires_at' => now()->addHour(), 'playback_manifest' => ['replay.mp4']]);
        $file = $recording->prefix . '/replay.mp4';
        $disk->put($file, 'video');
        $this->authenticate(1);
        $deadline = now()->addSeconds(20);
        $url = \Illuminate\Support\Facades\URL::temporarySignedRoute('auction.replay', $deadline,
            ['id' => $video->id, 'file' => $file]);
        $signedRequest = null;
        $disk->buildTemporaryUrlsUsing(function ($path, $expires, $options) use (&$signedRequest) {
            $signedRequest = [$path, $expires->timestamp, $options['ResponseCacheControl']];
            return 'https://private-storage.invalid/presigned';
        });

        $response = app(AuctionReplayController::class)->show($video->id, Request::create($url),
            app(AuctionRecordingService::class));
        $this->assertSame([$file, $deadline->timestamp, 'private, no-store'], $signedRequest);
        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('https://private-storage.invalid/presigned', $response->headers->get('Location'));
        $this->assertTrue($response->headers->hasCacheControlDirective('no-store'));
    }

    public function test_locked_s3_adapter_lists_signs_and_verifies_deletion_with_mocked_sdk(): void
    {
        $video = $this->video();
        $recording = $this->tick($video);
        $this->configureAgora();
        $video->update(['status' => 'end', 'end_at' => now()]);
        $prefix = 'recordings/agora/' . str_repeat('a', 32);
        $unrelated = 'recordings/agora/' . str_repeat('b', 32) . '/other.mp4';
        $file = $prefix . '/replay.mp4';
        $objects = [$file => 100, $unrelated => 100];
        $denyList = false;
        $commands = [];
        config(['filesystems.disks.s3.handler' => function (\Aws\CommandInterface $command) use (
            &$objects, &$denyList, &$commands, $prefix
        ) {
            $this->assertSame('test-bucket', $command['Bucket']);
            $type = $command->getName();
            $commands[] = $type;
            if (in_array($type, ['ListObjects', 'ListObjectsV2'], true)) {
                $this->assertSame($prefix . '/', $command['Prefix']);
                if ($denyList) {
                    return \GuzzleHttp\Promise\Create::rejectionFor(
                        new \Aws\Exception\AwsException('Fixture access denied', $command, ['code' => 'AccessDenied']));
                }
                $contents = [];
                foreach ($objects as $key => $size) {
                    if (str_starts_with($key, $command['Prefix'])) {
                        $contents[] = ['Key' => $key, 'Size' => $size];
                    }
                }
                return \GuzzleHttp\Promise\Create::promiseFor(new \Aws\Result([
                    'Contents' => $contents, 'IsTruncated' => false,
                ]));
            }
            if ($type === 'DeleteObjects') {
                foreach ($command['Delete']['Objects'] as $object) {
                    $this->assertStringStartsWith($prefix . '/', $object['Key']);
                    unset($objects[$object['Key']]);
                }
                return \GuzzleHttp\Promise\Create::promiseFor(new \Aws\Result());
            }
            $this->fail('Unexpected S3 SDK operation ' . $type);
        }]);
        $recording->update(['driver' => 'agora', 'disk' => 's3', 'status' => 'ready',
            'prefix' => $prefix, 'bucket' => 'test-bucket', 'completed_at' => now(),
            'expires_at' => now()->addHours(48), 'playback_manifest' => ['replay.mp4']]);
        $this->authenticate(1);
        $service = app(AuctionRecordingService::class);
        $controller = app(AuctionReplayController::class);
        $this->assertSame([$file], $service->playbackFiles($recording));
        $this->assertCount(1, $commands);

        $deadline = now()->addSeconds(45);
        $request = Request::create(\Illuminate\Support\Facades\URL::temporarySignedRoute(
            'auction.replay', $deadline, ['id' => $video->id, 'file' => $file]));
        $response = $controller->show($video->id, $request, $service);
        $location = parse_url($response->headers->get('Location'));
        parse_str($location['query'], $signature);
        $this->assertSame(302, $response->getStatusCode());
        $this->assertSame('https', $location['scheme']);
        $this->assertStringContainsString('test-bucket', $location['host']);
        $this->assertSame('private, no-store', $signature['response-cache-control']);
        $this->assertNotEmpty($signature['X-Amz-Signature']);
        $signedAt = strtotime($signature['X-Amz-Date']);
        $this->assertNotFalse($signedAt);
        $this->assertLessThanOrEqual($deadline->timestamp, $signedAt + (int) $signature['X-Amz-Expires']);
        $this->assertCount(2, $commands);

        $denyList = true;
        try {
            $controller->show($video->id, Request::create('/'), $service);
            $this->fail('Denied S3 listing must be unavailable');
        } catch (HttpException $exception) {
            $this->assertSame(503, $exception->getStatusCode());
        }

        $denyList = false;
        $recording->update(['expires_at' => now()->subSecond()]);
        $this->assertSame('deleted', $this->tick($video)->status);
        $this->assertSame([$unrelated => 100], $objects);
        $this->assertContains('DeleteObjects', $commands);
    }

    public function test_replay_rejects_tampered_expired_and_cross_recording_urls(): void
    {
        $video = $this->video();
        $recording = $this->tick($video);
        $video->update(['status' => 'end']);
        $recording->update(['status' => 'ready', 'expires_at' => now()->addHour()]);
        $file = $recording->prefix . '/part2.mp4';
        Storage::disk('local')->put($file, 'video');
        $this->authenticate(1);
        $controller = app(AuctionReplayController::class);
        $service = app(AuctionRecordingService::class);
        $signed = \Illuminate\Support\Facades\URL::temporarySignedRoute('auction.replay', now()->addMinute(),
            ['id' => $video->id, 'file' => $file]);
        $expired = \Illuminate\Support\Facades\URL::temporarySignedRoute('auction.replay', now()->subSecond(),
            ['id' => $video->id, 'file' => $file]);
        $otherRecording = \Illuminate\Support\Facades\URL::temporarySignedRoute('auction.replay', now()->addMinute(),
            ['id' => $video->id, 'file' => 'recordings/mock/' . str_repeat('z', 32) . '/part2.mp4']);

        foreach ([[str_replace('part2.mp4', 'part3.mp4', $signed), 403], [$expired, 403], [$otherRecording, 404]] as [$url, $status]) {
            try {
                $controller->show($video->id, Request::create($url), $service);
                $this->fail('Invalid playback request must be rejected');
            } catch (HttpException $exception) {
                $this->assertSame($status, $exception->getStatusCode());
            }
        }
    }

    public function test_replay_reports_storage_failure_separately_from_missing_media(): void
    {
        $video = $this->video();
        $recording = $this->tick($video);
        $video->update(['status' => 'end']);
        $recording->update(['status' => 'ready', 'expires_at' => now()->addHour()]);
        $this->authenticate(1);
        Storage::shouldReceive('disk')->with('local')->once()->andThrow(new \RuntimeException('Access denied'));
        try {
            app(AuctionReplayController::class)->show($video->id, Request::create('/'),
                app(AuctionRecordingService::class));
            $this->fail('Storage outage must be reported as unavailable');
        } catch (HttpException $exception) {
            $this->assertSame(503, $exception->getStatusCode());
            $this->assertSame('Replay storage is temporarily unavailable.', $exception->getMessage());
        }
    }

    public function test_telescope_filters_replay_and_recording_client_requests_in_local_environment(): void
    {
        $this->app->instance('env', 'local');
        $this->app->instance('request', Request::create('/api/live/replay/42?signature=opaque'));
        $filters = \Laravel\Telescope\Telescope::$filterUsing;
        (new \App\Providers\TelescopeServiceProvider($this->app))->register();
        $isRecorded = function (string $type, string $uri): bool {
            $entry = \Laravel\Telescope\IncomingEntry::make(['uri' => $uri])->type($type);
            return collect(\Laravel\Telescope\Telescope::$filterUsing)->every(function ($filter) use ($entry) {
                return $filter($entry);
            });
        };
        try {
            $this->assertFalse($isRecorded('request', '/api/live/replay/42?signature=opaque'));
            $this->app->instance('request', Request::create('/'));
            $this->assertFalse($isRecorded('client_request', 'https://api.agora.io/v1/apps/example/cloud_recording/resourceid/example/mode/mix/start'));
            $this->assertFalse($isRecorded('client_request', 'https://api.agora.io/dev/v1/channel/user/example/example'));
            $this->assertTrue($isRecorded('client_request', 'https://example.test/health'));
        } finally {
            \Laravel\Telescope\Telescope::$filterUsing = $filters;
        }
    }

    private function configureAgora(): void
    {
        config(['recording.driver' => 'agora', 'recording.live_enabled' => true,
            'recording.customer_id' => 'test-id', 'recording.customer_secret' => 'test-secret',
            'recording.storage_region' => 0, 'services.agora.app_id' => str_repeat('a', 32),
            'services.agora.app_certificate' => str_repeat('b', 32),
            'filesystems.disks.s3.key' => 'test-key', 'filesystems.disks.s3.secret' => 'test-secret',
            'filesystems.disks.s3.endpoint' => null, 'filesystems.disks.s3.use_path_style_endpoint' => false,
            'filesystems.disks.s3.bucket' => 'test-bucket', 'filesystems.disks.s3.region' => 'us-east-1']);
    }

    public function test_rest_actions_use_expected_paths_and_private_storage_prefix(): void
    {
        $this->configureAgora();
        Http::fake(['api.agora.io/*' => Http::response(['resourceId' => 'resource', 'sid' => 'session',
            'serverResponse' => ['uploadingStatus' => 'uploaded', 'status' => 5]], 200)]);
        $recording = new AuctionRecording(['driver' => 'agora', 'disk' => 's3', 'channel' => 'test-channel',
            'uid' => '12345', 'resource_id' => 'resource', 'sid' => 'session',
            'prefix' => 'recordings/agora/' . str_repeat('aB1c', 8),
            'bucket' => 'test-bucket', 'app_id' => str_repeat('a', 32)]);
        $service = new AgoraService();
        $claims = 0;
        foreach (['acquire', 'start', 'query', 'stop'] as $action) {
            $service->recordingRequest($recording, $action, function () use (&$claims) {
                $claims++;
            });
        }
        $this->assertSame(1, $claims);
        Http::assertSentCount(4);
        Http::assertSent(function ($request) use ($recording) {
            return substr($request->url(), -6) === '/start'
                && $request['clientRequest']['storageConfig']['fileNamePrefix'] === explode('/', $recording->prefix)
                && $request['uid'] === '12345';
        });
        Http::assertSent(function ($request) {
            return $request->method() === 'GET' && substr($request->url(), -6) === '/query';
        });
    }

    public function test_partial_upload_is_not_treated_as_completed(): void
    {
        $this->configureAgora();
        Http::fake(['api.agora.io/*' => Http::response(['serverResponse' => ['uploadingStatus' => 'backuped']], 206)]);
        $this->expectExceptionMessage('Agora recording request failed');
        try {
            (new AgoraService())->recordingRequest(new AuctionRecording(['driver' => 'agora',
                'resource_id' => 'r', 'sid' => 's', 'channel' => 'c', 'uid' => '123',
                'app_id' => config('services.agora.app_id'), 'bucket' => 'test-bucket']), 'stop');
        } finally {
            Http::assertSent(function ($request, $response) {
                return $request->method() === 'POST' && substr($request->url(), -5) === '/stop'
                    && $response->status() === 206;
            });
        }
    }

    public function test_invalid_storage_regions_are_rejected_before_http(): void
    {
        $this->configureAgora();
        $this->expectNoHttp();
        foreach (['', ' ', false, '0.0', '0junk', -1, 17, 99] as $region) {
            config(['recording.storage_region' => $region]);
            try {
                (new AgoraService())->recordingReady('test');
                $this->fail('Expected an invalid region to be rejected');
            } catch (\RuntimeException $exception) {
                $this->assertSame('Invalid Agora storage region', $exception->getMessage());
            }
        }
        Http::assertNothingSent();
    }

    public function test_outbound_drain_gate_and_missing_broadcaster(): void
    {
        $this->configureAgora();
        $agora = new AgoraService();
        $recording = $this->providerRecording();
        Http::fake(function ($request) {
            if (str_contains($request->url(), '/dev/')) {
                return Http::response(['success' => true, 'data' => ['channel_exist' => true, 'broadcasters' => []]]);
            }
            return Http::response(['serverResponse' => ['status' => 5, 'uploadingStatus' => 'uploaded']]);
        });
        $this->assertFalse($agora->recordingReady('test'));
        app(AuctionRecordingService::class)->reconcile($this->video()->id);
        $this->assertSame(0, AuctionRecording::count());
        config(['recording.drain_only' => true]);
        foreach (['readiness', 'acquire', 'start'] as $action) {
            try {
                $action === 'readiness' ? $agora->recordingReady('test') : $agora->recordingRequest($recording, $action);
                $this->fail('Drain must prevent a new recording operation');
            } catch (\RuntimeException $exception) {
                $this->assertSame('New recording sessions are paused', $exception->getMessage());
            }
        }
        config(['filesystems.disks.s3.bucket' => 'temporarily-changed', 'filesystems.disks.s3.key' => null]);
        $this->assertSame(5, $agora->recordingRequest($recording, 'query')['serverResponse']['status']);
        $this->assertSame('uploaded', $agora->recordingRequest($recording, 'stop')['serverResponse']['uploadingStatus']);
        Http::assertSentCount(4);
    }

    public function test_rtc_token_generation_remains_available_when_recording_is_disabled(): void
    {
        $this->configureAgora();
        config(['recording.enabled' => false]);
        $this->expectNoHttp();
        $agora = new AgoraService();
        $channel = $agora->generateChannelName(42);
        $this->assertStringStartsWith('auction_42_', $channel);
        $this->assertStringStartsWith('007', $agora->generateToken($channel, 123, 'publisher'));
        $this->assertStringStartsWith('007', $agora->generateToken($channel, 456, 'subscriber'));
        Http::assertNothingSent();
    }

    /** @dataProvider transportFailures */
    public function test_recording_transport_rejects_errors_without_following_redirects_or_retrying(
        string $action, int $status, $body, string $error
    ): void {
        $this->configureAgora();
        $attempts = 0;
        Http::fake(function ($request, array $options) use (&$attempts, $action, $status, $body) {
            $this->assertSame(1, ++$attempts);
            $this->assertStringStartsWith('https://api.agora.io/', $request->url());
            $this->assertFalse($options['allow_redirects']);
            $this->assertTrue($options['verify']);
            $this->assertEquals(3, $options['connect_timeout']);
            $this->assertEquals($action === 'stop' ? 25 : 10, $options['timeout']);
            if ($status === 0) {
                throw new \Illuminate\Http\Client\ConnectionException('internal transport details');
            }
            return Http::response($body, $status, ['Location' => 'https://unexpected.invalid']);
        });
        $this->expectExceptionMessage($error);
        (new AgoraService())->recordingRequest($this->providerRecording(), $action, function () {});
    }

    public static function transportFailures(): array
    {
        return [
            ['acquire', 0, [], 'Agora recording connection failed'],
            ['start', 0, [], 'Agora recording connection failed'],
            ['query', 0, [], 'Agora recording connection failed'],
            ['stop', 0, [], 'Agora recording connection failed'],
            ['stop', 307, [], 'Agora recording request failed'],
            ['acquire', 200, [], 'Invalid Agora recording response'],
            ['query', 200, '{broken', 'Invalid Agora recording response'],
            ['stop', 200, [], 'Invalid Agora recording response'],
            ['query', 200, ['sid' => 'unrelated', 'serverResponse' => ['status' => 5]], 'Agora recording response identity mismatch'],
            ['query', 400, [], 'Agora recording request failed'],
            ['query', 401, [], 'Agora recording request failed'],
            ['query', 403, [], 'Agora recording request failed'],
            ['query', 404, [], 'Agora recording request failed'],
            ['query', 429, [], 'Agora recording request failed'],
            ['query', 500, [], 'Agora recording request failed'],
            ['query', 502, [], 'Agora recording request failed'],
            ['query', 503, [], 'Agora recording request failed'],
            ['query', 504, [], 'Agora recording request failed'],
        ];
    }

    private function providerRecording(): AuctionRecording
    {
        return new AuctionRecording(['driver' => 'agora', 'disk' => 's3', 'channel' => 'test', 'uid' => '123',
            'resource_id' => 'resource', 'sid' => 'session', 'prefix' => 'recordings/agora/' . str_repeat('a', 32),
            'app_id' => config('services.agora.app_id'), 'bucket' => 'test-bucket']);
    }

    public function test_bucket_mismatch_leaves_start_unsent_and_recording_acquired(): void
    {
        $video = $this->video();
        $recording = $this->tick($video);
        $this->configureAgora();
        $recording->update(['driver' => 'agora', 'disk' => 's3',
            'app_id' => config('services.agora.app_id'), 'bucket' => 'old-bucket',
            'prefix' => 'recordings/agora/' . str_repeat('a', 32)]);
        Http::fake(function ($request) {
            $this->assertStringStartsWith('https://api.agora.io/dev/', $request->url());
            return Http::response(['success' => true,
                'data' => ['channel_exist' => true, 'broadcasters' => [123]]]);
        });

        $recording = $this->tick($video);
        $this->assertSame('acquired', $recording->status);
        $this->assertTrue($recording->retry_at->isFuture());
        Http::assertSentCount(1);
    }

    /** @dataProvider workerActions */
    public function test_worker_absence_waits_for_failover_and_recovery_resets_the_window(string $action): void
    {
        $this->configureAgora();
        $absent = ['code' => 404, 'reason' => 'failed to find worker'];
        $present = ['sid' => 's', 'serverResponse' => ['status' => 5, 'uploadingStatus' => 'uploaded']];
        Http::fakeSequence('api.agora.io/*')->push($absent, 404)->push($present)
            ->push($absent, 404)->push($absent, 404);
        $recording = new AuctionRecording(['driver' => 'agora', 'resource_id' => 'r', 'sid' => 's', 'channel' => 'test', 'uid' => '123',
            'app_id' => config('services.agora.app_id'), 'bucket' => 'test-bucket']);
        $agora = new AgoraService();

        foreach ([true, false] as $recover) {
            try {
                $agora->recordingRequest($recording, $action);
                $this->fail('The first 404 must be retryable');
            } catch (\RuntimeException $exception) {
                $this->assertSame('Agora recording worker may be failing over', $exception->getMessage());
            }
            if ($recover) {
                $this->travel(91)->seconds();
                $this->assertSame($present, $agora->recordingRequest($recording, $action));
            }
        }
        $this->travel(90)->seconds();
        $this->assertSame(['workerAbsent' => true], $agora->recordingRequest($recording, $action));
        $this->travelBack();
        foreach (Http::recorded() as [$request]) {
            $this->assertStringEndsWith('/resourceid/r/sid/s/mode/mix/' . $action, $request->url());
        }
    }

    public static function workerActions(): array
    {
        return [['query'], ['stop']];
    }

    /** @dataProvider startFailures */
    public function test_start_failure_classification_controls_the_next_attempt(int $status, string $expected): void
    {
        $video = $this->video();
        $recording = $this->tick($video);
        $this->configureAgora();
        $recording->update(['driver' => 'agora', 'disk' => 's3',
            'app_id' => config('services.agora.app_id'), 'bucket' => 'test-bucket',
            'prefix' => 'recordings/agora/' . str_repeat('aB1c', 8)]);
        Http::fake([
            'api.agora.io/dev/*' => Http::response(['success' => true,
                'data' => ['channel_exist' => true, 'broadcasters' => [123]]]),
            'api.agora.io/*/start' => Http::sequence()->push($status === 404 && $expected === 'pending'
                ? ['message' => 'no Route matched with those values'] : [], $status)->push(['sid' => 'session']),
            'api.agora.io/*/acquire' => Http::response(['resourceId' => 'replacement']),
        ]);

        $this->assertSame($expected, $this->tick($video)->status);
        $this->assertTrue($recording->fresh()->retry_at->isFuture());
        $this->travel(61)->seconds();
        if ($expected === 'pending') {
            $recording = $this->tick($video);
            $this->assertSame('acquired', $recording->status);
            $this->assertSame('replacement', $recording->resource_id);
        }
        $this->assertSame($expected === 'start_unknown' ? 'start_unknown' : 'recording', $this->tick($video)->status);
        $this->travelBack();
        Http::assertSentCount(['pending' => 5, 'acquired' => 4, 'start_unknown' => 2][$expected]);
    }

    public static function startFailures(): array
    {
        return [[429, 'acquired'], [404, 'pending'], [404, 'start_unknown'], [504, 'start_unknown'], [200, 'start_unknown']];
    }
}
