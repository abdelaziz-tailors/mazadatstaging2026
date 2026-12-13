<?php

namespace App\Http\Controllers\api\Live;

use App\Http\Controllers\Controller;
use App\Models\AuctionRecording;
use App\Services\AuctionRecordingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;

class AuctionReplayController extends Controller
{
    private const PRIVATE_HEADERS = ['Cache-Control' => 'private, no-store'];

    public function show(int $id, Request $request, AuctionRecordingService $service)
    {
        abort_unless(config('recording.enabled'), 404, '', self::PRIVATE_HEADERS);
        $recording = AuctionRecording::where('live_video_id', $id)->firstOrFail();
        $auction = $recording->auction;
        // Conservative access policy: only the auction organizer can replay.
        $userId = auth('api')->id();
        abort_unless($auction && $userId && (int) $auction->user_id === (int) $userId, 403, '', self::PRIVATE_HEADERS);
        abort_unless($auction->isEnded() && $recording->replayAvailable(), 410, '', self::PRIVATE_HEADERS);

        $expires = now()->addMinutes(5)->min($recording->expires_at);
        if ($request->has('file')) {
            $signedExpiry = $request->query('expires');
            abort_unless(is_string($signedExpiry) && ctype_digit($signedExpiry)
                && (int) $signedExpiry > now()->timestamp && $request->hasValidSignature(), 403, '', self::PRIVATE_HEADERS);
            $expires = $expires->min(now()->setTimestamp((int) $signedExpiry));
        }

        try {
            $files = $service->playbackFiles($recording);
        } catch (\Throwable $exception) {
            abort(503, 'Replay storage is temporarily unavailable.', self::PRIVATE_HEADERS);
        }
        abort_unless($files && $recording->expires_at->isFuture(), 410, '', self::PRIVATE_HEADERS);

        if (!$request->has('file')) {
            abort_unless($expires->isFuture(), 503, 'Replay storage is temporarily unavailable.', self::PRIVATE_HEADERS);
            $urls = [];
            foreach ($files as $file) {
                $urls[] = URL::temporarySignedRoute('auction.replay', $expires,
                    ['id' => $id, 'file' => $file]);
            }
            return response()->json(['urls' => $urls, 'expires_at' => $expires], 200, self::PRIVATE_HEADERS);
        }

        $file = $request->query('file');
        abort_unless(is_string($file) && in_array($file, $files, true), 404, '', self::PRIVATE_HEADERS);
        abort_unless($expires->isFuture(), 403, '', self::PRIVATE_HEADERS);
        try {
            $disk = Storage::disk($recording->disk);
            if ($recording->driver === 'agora') {
                return redirect()->away($disk->temporaryUrl($file, $expires,
                    ['ResponseContentType' => 'video/mp4', 'ResponseCacheControl' => 'private, no-store']),
                    302, self::PRIVATE_HEADERS);
            }
            return $disk->response($file, null, self::PRIVATE_HEADERS + ['Content-Type' => 'video/mp4']);
        } catch (\Throwable $exception) {
            abort(503, 'Replay storage is temporarily unavailable.', self::PRIVATE_HEADERS);
        }
    }
}
