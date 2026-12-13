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
        $newSessions = AuctionRecording::allowsNewSessions();
        $lifecycleDue = function ($query) use ($now) {
            $query->whereNull('retry_at')->orWhere('retry_at', '<=', $now);
        };
        $deletionDue = function ($query) use ($now) {
            $query->whereNull('deletion_retry_at')->orWhere('deletion_retry_at', '<=', $now);
        };
        $ended = function ($query) {
            $query->whereNotNull('completed_at')->orWhereDoesntHave('auction')
                ->orWhereHas('auction', function ($auction) {
                    $auction->where('status', 'end');
                });
        };
        $recordings = AuctionRecording::where(function ($query) use ($now, $newSessions, $lifecycleDue, $deletionDue, $ended) {
            $query->where(function ($due) use ($lifecycleDue, $newSessions, $now) {
                $due->where($lifecycleDue)->where(function ($states) use ($newSessions, $now) {
                    $states->whereIn('status', ['recording', 'stopping'])
                        ->orWhere(function ($processing) use ($now) {
                            $processing->where('status', 'processing')->where('expires_at', '>', $now);
                        });
                    if ($newSessions) {
                        $states->orWhere(function ($waiting) {
                            $waiting->whereIn('status', ['pending', 'acquired'])->where('driver', config('recording.driver'))
                                ->whereHas('auction', function ($auction) {
                                    $auction->where('status', 'start')->where('type', 'live')
                                        ->whereColumn('live_videos.agora_channel_name', 'auction_recordings.channel');
                                });
                        });
                    }
                });
            })->orWhere(function ($urgent) use ($ended) {
                $urgent->where('status', 'recording')->where($ended);
            })->orWhere(function ($endedWaiting) use ($ended, $lifecycleDue) {
                $endedWaiting->whereIn('status', ['pending', 'acquired'])->where($ended)->where($lifecycleDue);
            })->orWhere(function ($waiting) use ($ended) {
                $waiting->where('status', 'start_unknown')->whereNull('completed_at')->where($ended);
            })->orWhere(function ($legacy) use ($ended) {
                $legacy->whereIn('status', ['processing', 'ready', 'deleted'])
                    ->whereNull('completed_at')->where($ended);
            })->orWhere(function ($starting) use ($now) {
                $starting->where('status', 'starting')->where('updated_at', '<=', $now->copy()->subMinutes(3));
            })->orWhere(function ($expired) use ($now, $deletionDue) {
                $expired->where('expires_at', '<=', $now)->where($deletionDue);
            });
        });

        if (config('recording.s3_lifecycle_cleanup')) {
            $cutoff = $now->copy()->subHours(72);
            $recordings->where(function ($query) use ($cutoff) {
                $query->where('status', '!=', 'deleted')->orWhere('disk', '!=', 's3')
                    ->orWhereNull('expires_at')->orWhere('expires_at', '>', $cutoff)
                    ->orWhereNull('deletion_retry_at')->orWhere('deletion_failures', '>', 0);
            });
        }

        $recordings->chunkById(100, function ($rows) {
            foreach ($rows as $row) {
                $this->dispatchRecording($row->live_video_id);
            }
        });

        if (!$newSessions) {
            return 0;
        }
        LiveVideo::where('status', 'start')->where('type', 'live')
            ->whereNotNull('agora_channel_name')
            ->where('agora_channel_name', '!=', '')
            ->whereNotIn('id', AuctionRecording::select('live_video_id'))
            ->chunkById(100, function ($videos) {
                foreach ($videos as $video) {
                    $this->dispatchRecording($video->id);
                }
            });

        return 0;
    }

    private function dispatchRecording(int $auctionId): void
    {
        try {
            dispatch(new ReconcileAuctionRecording($auctionId));
        } catch (\Throwable $exception) {
            \Illuminate\Support\Facades\Log::warning('Recording reconciliation dispatch failed', [
                'auction_id' => $auctionId,
            ]);
        }
    }
}
