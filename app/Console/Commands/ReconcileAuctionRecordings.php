<?php

namespace App\Console\Commands;

use App\Jobs\ReconcileAuctionRecording;
use App\Models\AuctionRecording;
use App\Models\LiveVideo;
use Illuminate\Console\Command;

class ReconcileAuctionRecordings extends Command
{
    protected $signature = 'recordings:reconcile';
    protected $description = 'Reconcile recording lifecycle and verify expired media deletion';

    public function handle()
    {
        if (!config('recording.enabled')) {
            return 0;
        }

        $now = now();
        $deletionDue = function ($query) use ($now) {
            $query->whereNull('deletion_retry_at')->orWhere('deletion_retry_at', '<=', $now);
        };
        $recordings = AuctionRecording::where(function ($query) use ($now, $deletionDue) {
            $query->where(function ($query) use ($now, $deletionDue) {
                $query->where(function ($query) use ($now) {
                    $query->whereNull('retry_at')->orWhere('retry_at', '<=', $now);
                })->where(function ($query) use ($deletionDue) {
                    $query->whereNotIn('status', ['ready', 'processing', 'deleted'])->orWhere($deletionDue);
                });
            })->orWhere(function ($query) use ($now, $deletionDue) {
                $query->whereIn('status', ['recording', 'stopping'])
                    ->where('expires_at', '<=', $now)->where($deletionDue);
            });
        });

        if (config('recording.s3_lifecycle_cleanup')) {
            $cutoff = $now->copy()->subHours(72);
            $recordings->where(function ($query) use ($cutoff) {
                $query->where('status', '!=', 'deleted')->orWhere('disk', '!=', 's3')
                    ->orWhereNull('expires_at')->orWhere('expires_at', '>', $cutoff);
            });
        }

        $recordings->chunkById(100, function ($rows) {
            foreach ($rows as $row) {
                dispatch(new ReconcileAuctionRecording($row->live_video_id));
            }
        });

        LiveVideo::where('status', 'start')->where('type', 'live')
            ->whereNotNull('agora_channel_name')
            ->whereNotIn('id', AuctionRecording::select('live_video_id'))
            ->chunkById(100, function ($videos) {
                foreach ($videos as $video) {
                    dispatch(new ReconcileAuctionRecording($video->id));
                }
            });

        return 0;
    }
}
