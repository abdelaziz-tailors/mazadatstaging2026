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
        Storage::disk('local')->put($file, 'fixture');
        $this->assertSame('deleted', $this->tick($video)->status);
        Storage::disk('local')->assertMissing($file);
        Storage::disk('local')->put($file, 'late upload');
        $this->tick($video);
        Storage::disk('local')->assertMissing($file);
    }

    public function test_tombstone_dispatch_respects_the_lifecycle_cutoff_and_retry_time(): void
    {
        Queue::fake();
        config(['recording.s3_lifecycle_cleanup' => true]);
        foreach ([[71, false], [72, false], [71, true]] as [$hours, $backedOff]) {
            $recording = $this->tick($this->video());
            $recording->update(['disk' => 's3', 'status' => 'deleted',
                'expires_at' => now()->subHours($hours),
                'retry_at' => $backedOff ? now()->addMinute() : null]);
            if ($hours === 71 && !$backedOff) {
                $eligibleAuctionId = $recording->live_video_id;
            }
        }

        $this->artisan('recordings:reconcile')->assertExitCode(0);
        Queue::assertPushed(ReconcileAuctionRecording::class, 1);
        Queue::assertPushed(ReconcileAuctionRecording::class, function ($job) use ($eligibleAuctionId) {
            return $job->auctionId === $eligibleAuctionId;
        });
        $this->assertSame(3, AuctionRecording::where('status', 'deleted')->count());
    }

    public function test_lost_start_response_is_never_automatically_restarted(): void
    {
        $this->expectNoHttp();
        $video = $this->video();
        $recording = $this->tick($video);
        $recording->update(['status' => 'starting']);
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
        $agora->shouldReceive('recordingRequest')->once()->andReturn(['serverResponse' => ['uploadingStatus' => 'uploaded']]);
        Storage::fake('s3');
        config(['recording.live_enabled' => true]);
        // Correct persisted prefix before the storage verification.
        $recording->update(['prefix' => 'recordings/agora/' . \Illuminate\Support\Str::uuid(),
            'bucket' => config('filesystems.disks.s3.bucket')]);
        $this->assertSame('processing', $this->tick($video)->status);
    }

    public function test_stale_job_cannot_start_after_another_worker_claims_the_recording(): void
    {
        $video = $this->video();
        $recording = $this->tick($video);
        $recording->update(['driver' => 'agora', 'disk' => 's3']);
        config(['recording.driver' => 'agora']);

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
            ->once()->andReturn(['serverResponse' => ['uploadingStatus' => 'uploaded']]);
        $recording = $this->tick($video);
        $this->assertSame('processing', $recording->status);
        $this->assertNull($recording->retry_at);
        $this->assertSame(1, $recording->deletion_failures);

        $recording->update(['deletion_retry_at' => now()->subSecond()]);
        $disk->shouldReceive('allFiles')->with($recording->prefix)->twice()->andReturn([]);
        $recording = $this->tick($video);
        $this->assertSame('deleted', $recording->status);
        $this->assertNull($recording->deletion_retry_at);
    }

    public function test_worker_absence_leaves_stop_unconfirmed_until_media_is_present(): void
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
        $this->assertSame('ready', $this->tick($video)->status);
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

    private function configureAgora(): void
    {
        config(['recording.driver' => 'agora', 'recording.live_enabled' => true,
            'recording.customer_id' => 'test-id', 'recording.customer_secret' => 'test-secret',
            'recording.storage_region' => 0, 'services.agora.app_id' => str_repeat('a', 32),
            'services.agora.app_certificate' => str_repeat('b', 32),
            'filesystems.disks.s3.key' => 'test-key', 'filesystems.disks.s3.secret' => 'test-secret',
            'filesystems.disks.s3.bucket' => 'test-bucket', 'filesystems.disks.s3.region' => 'us-east-1']);
    }

    public function test_rest_actions_use_expected_paths_and_private_storage_prefix(): void
    {
        $this->configureAgora();
        Http::fake(['api.agora.io/*' => Http::response(['resourceId' => 'resource', 'sid' => 'session',
            'serverResponse' => ['uploadingStatus' => 'uploaded']], 200)]);
        $recording = new AuctionRecording(['driver' => 'agora', 'disk' => 's3', 'channel' => 'test-channel',
            'uid' => '12345', 'resource_id' => 'resource', 'sid' => 'session',
            'prefix' => 'recordings/agora/' . str_repeat('aB1c', 8),
            'bucket' => 'test-bucket', 'app_id' => str_repeat('a', 32)]);
        $service = new AgoraService();
        foreach (['acquire', 'start', 'query', 'stop'] as $action) {
            $service->recordingRequest($recording, $action);
        }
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
        Http::fakeSequence('api.agora.io/*')->push([], 404)->push(['sid' => 's'])
            ->push([], 404)->push([], 404);
        $recording = new AuctionRecording(['driver' => 'agora', 'resource_id' => 'r', 'sid' => 's',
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
                $this->assertSame(['sid' => 's'], $agora->recordingRequest($recording, $action));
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
            'api.agora.io/*/start' => Http::sequence()->push([], $status)->push(['sid' => 'session']),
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
        return [[429, 'acquired'], [404, 'pending'], [504, 'start_unknown'], [200, 'start_unknown']];
    }
}
