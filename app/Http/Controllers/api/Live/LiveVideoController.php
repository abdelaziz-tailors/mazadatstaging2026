<?php

namespace App\Http\Controllers\api\Live;

use App\Helpers\TranslationHelper;
use App\Http\Controllers\Controller;
use App\Http\Controllers\FirebaseController;
use App\Http\Requests\api\Provider\Auth\CompeletProfileDoctorRequest;
use App\Http\Requests\api\Provider\Profile\UpdateFcmRequest;
use App\Http\Requests\api\User\Profile\GiftRequest;
use App\Http\Requests\api\Video\AddVideoRequest;
use App\Http\Requests\api\Video\UpdateVideoRequest;
use App\Http\Resources\NotificationResource;
use App\Http\Resources\User\MyLiveVideoResource;
use App\Http\Resources\User\ProfileResource;
use App\Http\Resources\User\SingleLiveVideoResource;
use App\Http\Resources\User\UserLiveVideoResource;
use App\Http\Resources\User\UserResource;
use App\Http\Resources\User\UserViewVideoResource;
use App\Http\Resources\User\VideoCommentResource;
use App\Jobs\SendFCMNotification;
use App\Services\FCMService;
use App\Models\Gift;
use App\Models\LiveVideo;
use App\Models\LiveVideoLike;
use App\Models\LiveVideoUser;
use App\Models\Notification;
use App\Models\Package;
use App\Models\User\User;
use App\Models\UserCoin;
use App\Models\UserGift;
use App\Models\UserSubscription;
use App\Models\Video;
use App\Models\VideoComment;
use App\Models\VideoView;
use App\Services\AgoraService;
use App\Services\LifecycleNotificationService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;


use App\Traits\ResponseTrait;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class LiveVideoController extends Controller
{
    use ResponseTrait;

    public function addView($id): JsonResponse
    {
        return $this->setViewerPresence($id, false);
    }

    public function leaveView($id): JsonResponse
    {
        return $this->setViewerPresence($id, true);
    }

    private function setViewerPresence($id, bool $leave): JsonResponse
    {
        if (!auth('api')->user()) {
            return $this->failed_response(TranslationHelper::translate('Un Authenticated'));
        }

        $found = DB::transaction(function () use ($id, $leave) {
            // Serialize presence changes for this auction, including publication.
            $video = LiveVideo::whereKey($id)->lockForUpdate()->first();
            if (!$video) {
                return false;
            }

            $userId = auth('api')->user()->id;
            if ($leave) {
                LiveVideoUser::where('live_video_id', $id)->where('user_id', $userId)
                    ->update(['leave' => 1]);
            } else {
                LiveVideoUser::updateOrCreate(
                    ['live_video_id' => $id, 'user_id' => $userId],
                    ['leave' => 0]
                );
                VideoView::updateOrCreate(['video_id' => $id, 'user_id' => $userId]);
            }

            $count = $video->in_live_video_user()->distinct()->count('user_id');
            try {
                app(FirebaseController::class)->LiveCount($id, $count);
            } catch (\Exception $e) {
                // Retrying either endpoint republishes the current count.
                Log::warning('Live viewer count publication failed', ['live_video_id' => $id]);
            }

            return true;
        });

        if (!$found) {
            return $this->failed_response(TranslationHelper::translate('Live Video Not Found'));
        }

        return $this->success_response(TranslationHelper::translate(' Added Successfully '), '');
    }

    public function add(AddVideoRequest $request): JsonResponse
    {
        if (!auth('api')->user()) {
            return $this->failed_response(TranslationHelper::translate('Un Authenticated'));
        }

        $file = [];

        if ($request->hasfile('image')) {

            foreach ($request->file('image') as $image) {
                $filename = Str::uuid() . '.' . $image->getClientOriginalExtension();
                $image->move(storage_path('app/public/image_video'), $filename);
                $file[] = 'image_video/' . $filename;
            }
        }

        if (is_null(auth('api')->user()->admin) || (auth('api')->user()->admin->partner == 'partner' ? true : false)) {
            return $this->failed_response('هذه الخاصية غير متاحة لك لانك ليست شريك', '422');
        } else {

            // Check if user has active subscription with available auctions
            $activeSubscription = UserSubscription::getActiveSubscription(auth('api')->user()->id);


            if (!$activeSubscription) {
                return $this->failed_response(
                    TranslationHelper::translate('You need to subscribe to create auctions. Please subscribe to continue.'),
                    '422'
                );
            }

            $admin_id = auth('api')->user()->admin->id ?? null;

            $videoType = $request->video_type ?? 'live';

            $channelName = null;
            $agoraToken = null;
            $agoraAppId = null;
            if ($videoType !== 'photo') {
                $agoraService = app(AgoraService::class);
                $channelName = $agoraService->generateChannelName(time());
                $agoraToken = $agoraService->generateToken($channelName);
                $agoraAppId = $agoraService->getAppId();
            }

            $utcSchedule = \App\Support\AuctionScheduleUtc::fromFields(
                $request->only(['date_start_at', 'time_start_at', 'date_end_at', 'time_end_at']),
                $request->input('timezone') ?: (
                    $videoType === 'live' ? \App\Support\AuctionScheduleUtc::mobileTimezone(null) : null
                )
            );
            $data = app(\App\Services\SubscriptionService::class)->createAuction([
                'user_id' => auth('api')->user()->id,
                'admin_id' => $admin_id,
                'partner_id' => auth('api')->user()->admin->id ?? null,
                'title_ar' => $request->title_ar,
                'start_price' => $request->input('start_price'),
                'date_start_at' => $request->date_start_at,
                'date_end_at' => $request->date_end_at,
                'time_start_at' => $request->time_start_at,
                'time_end_at' => $request->time_end_at,
                'schedule_start_utc' => $utcSchedule['schedule_start_utc'],
                'schedule_end_utc' => $utcSchedule['schedule_end_utc'],
                'schedule_timezone' => $utcSchedule['schedule_timezone'],
                'status' => 'pending',
                'image' => json_encode($file),
                'information_ar' => $request->information_ar,
                'terms_conditions_ar' => $request->terms_conditions_ar,
                'city_id' => $request->city_id ?? null,
                'type' => $videoType,
                'partners_type' => 'single',
                'commission_amount' => $request->input('commission_amount'),
                'commission_payer' => $request->input('commission_payer'),
                'service_fee' => $request->input('service_fee'),
                'agora_channel_name' => $channelName,
                'agora_token' => $agoraToken,
                'agora_app_id' => $agoraAppId,

                'title' => $request->title,
                'terms_conditions' => $request->terms_conditions,
                'information' => $request->information,


            ]);
        }
        try {
            $firebase = app(FirebaseController::class);
            $firebase->create($data);
        } catch (\Exception $t) {
        }


        $tokens_en = User::whereNotNull('fcm_token')->where('app_lang', 'en')->pluck('fcm_token')->toArray();
        $tokens_ar = User::whereNotNull('fcm_token')->where('app_lang', 'ar')->pluck('fcm_token')->toArray();

        $notification_record = [
            'title_en' => 'New Auction: ' . $data->title,
            'title_ar' => 'مزاد جديد: ' . $data->title_ar,
            'body_en' => 'Auction "' . $data->title . '" will be held on ' . $data->date_start_at . ' at ' . $data->time_start_at,
            'body_ar' => 'سيقام المزاد "' . $data->title . '" في ' . $data->date_start_at . ' في ' . $data->time_start_at,
        ];

        // Send FCM notifications directly
        try {
            $fcmService = app(FCMService::class);

            if (!empty($tokens_en)) {
                $result_en = $fcmService->sendToMultipleDevices(
                    $tokens_en,
                    $notification_record['title_en'],
                    $notification_record['body_en']
                );
                Log::info('Auction Add - EN notification result', $result_en);
            }

            if (!empty($tokens_ar)) {
                $result_ar = $fcmService->sendToMultipleDevices(
                    $tokens_ar,
                    $notification_record['title_ar'],
                    $notification_record['body_ar']
                );
                Log::info('Auction Add - AR notification result', $result_ar);
            }
        } catch (\Exception $e) {
            Log::error('Auction Add - FCM error: ' . $e->getMessage());
        }


        $data = new MyLiveVideoResource($data);
        return $this->success_response(TranslationHelper::translate(' Added Successfully '), $data);
    }

    public function update(UpdateVideoRequest $request, $id): JsonResponse
    {

        $requestData = $request->validated();
        if (!auth('api')->user()) {
            return $this->failed_response(TranslationHelper::translate('Un Authenticated'));
        }


        $live_video = LiveVideo::where('id', $id)->where('user_id', auth('api')->user()->id)->first();
        if (!$live_video) {
            return $this->failed_response(TranslationHelper::translate('Live Video Not Found'));
        }
        if ($live_video->status != 'pending') {
            return $this->failed_response(TranslationHelper::translate('live_video_cant_be_modified'));
        }

        $requestData['admin_id'] = auth('api')->user()->admin->id;
        $requestData['user_id'] = auth('api')->user()->id;
        // Only recompute when a schedule field changes; preserve partial-update semantics.
        if ($request->hasAny(['date_start_at', 'time_start_at', 'date_end_at', 'time_end_at', 'timezone'])) {
            $combined = [
                'date_start_at' => $request->input('date_start_at', $live_video->date_start_at),
                'time_start_at' => $request->input('time_start_at', $live_video->time_start_at),
                'date_end_at' => $request->input('date_end_at', $live_video->date_end_at),
                'time_end_at' => $request->input('time_end_at', $live_video->time_end_at),
            ];
            $requestData = array_merge($requestData, \App\Support\AuctionScheduleUtc::fromFields(
                $combined, ($live_video->type ?? 'live') === 'live'
                    ? \App\Support\AuctionScheduleUtc::mobileTimezone($request->input('timezone'), $live_video->schedule_timezone)
                    : ($request->input('timezone') ?: $live_video->schedule_timezone)
            ));
        }
        unset($requestData['timezone']);
        $live_video->update($requestData);

        // $live_video->update([
        //     'title' => $request->title,
        //     'title_ar' => $request->title_ar,
        //     'user_id' => auth('api')->user()->id,
        //     'information' => $request->information,
        //     'information_ar' => $request->information_ar,
        //     'date_start_at' => $request->date_start_at,
        //     'date_end_at' => $request->date_end_at,
        //     'time_start_at' => $request->time_start_at,
        //     'time_end_at' => $request->time_end_at,
        //     'terms_conditions' => $request->terms_conditions,
        //     'terms_conditions_ar' => $request->terms_conditions_ar,
        //     'city_id' => $request->city_id,
        //     'admin_id' => $admin_id,
        //     'partner_id' => $request->partner_id ?? null,
        //     'type' => $request->video_type,
        //     'partners_type' => $request->partners_type,
        // ]);


        if ($request->hasfile('image')) {
            $file = [];

            foreach ($request->file('image') as $image) {
                $name = 'image_video/' . rand(11111, 99999) . '_' . $image->getClientOriginalName();
                $image->move(public_path('../storage/app/public/image_video/'), $name);
                $file[] = $name;
            }
            $live_video->update([
                'image' => json_encode($file),
            ]);
        }

        $data = new MyLiveVideoResource($live_video);
        return $this->success_response(TranslationHelper::translate(' Added Successfully '), $data);
    }
    public function auctionAward(Request $request, $id): JsonResponse
    {
        if (!auth('api')->user()) {
            return $this->failed_response(TranslationHelper::translate('Un Authenticated'));
        }


        if (!$request->comment_id) {
            return $this->failed_response(TranslationHelper::translate('please  enter comment '));
        }



        $live_video = LiveVideo::where('id', $id)->where('user_id', auth('api')->user()->id)->first();
        if (!$live_video) {
            return $this->failed_response(TranslationHelper::translate('Live Video Not Found'));
        }

        $hight_pirce = VideoComment::where('id', $request->comment_id)->first();

        $live_video->update([
            'price' => $hight_pirce->comment,
            'user_price_id' => $hight_pirce->user_id,
        ]);
        $data = new MyLiveVideoResource($live_video);
        return $this->success_response(TranslationHelper::translate(' Added Successfully '), $data);
    }
    public function lastAuction($id): JsonResponse
    {
        $video = VideoComment::where('video_id', $id)->orderBy('id', 'DESC')->first();



        return $this->success_response(TranslationHelper::translate(' Added Successfully '), new VideoCommentResource($video));
    }



    public function start($id): JsonResponse
    {

        if (!auth('api')->user()) {
            return $this->failed_response('يجب تسجيل الدخول أولاً');
        }
        // VIEWER_START_COMPAT_20261102
        // Legacy clients may call start when joining an already live auction.
        // Non-owners receive viewer data only; they cannot change its status.
        $viewerAuction = LiveVideo::with('currentVideoItems')->find($id);

        // LIVE_VIEWER_SCHEDULE_JOIN_20261103
        // Joining is not the same as starting the broadcast or auction.
        if (!$viewerAuction) {
            return $this->failed_response('المزاد غير موجود');
        }

        $isViewer = (int) $viewerAuction->user_id !== (int) auth('api')->id();

        if ($isViewer && $viewerAuction->status === 'pending') {
            if ($viewerAuction->type !== 'live') {
                return $this->failed_response('لم يبدأ المزاد بعد');
            }

            $startValue = $viewerAuction->schedule_start_utc;
            $endValue = $viewerAuction->schedule_end_utc;

            // Legacy fallback only when the original timezone is known.
            if ((!$startValue || !$endValue)
                && $viewerAuction->schedule_timezone
                && $viewerAuction->date_start_at
                && $viewerAuction->time_start_at
                && $viewerAuction->date_end_at
                && $viewerAuction->time_end_at) {
                $zone = $viewerAuction->schedule_timezone;
                $startValue = \Carbon\CarbonImmutable::parse(
                    $viewerAuction->date_start_at . ' ' . $viewerAuction->time_start_at,
                    $zone
                )->utc()->toDateTimeString();
                $endValue = \Carbon\CarbonImmutable::parse(
                    $viewerAuction->date_end_at . ' ' . $viewerAuction->time_end_at,
                    $zone
                )->utc()->toDateTimeString();
            }

            if (!$startValue || !$endValue) {
                // Viewer can enter Live waiting screen without starting bidding.
                return $this->success_response(
                    'يمكنك دخول المزاد، في انتظار بدء البث',
                    new SingleLiveVideoResource($viewerAuction)
                );
            }

            $startUtc = \Carbon\CarbonImmutable::parse($startValue, 'UTC');
            $endUtc = \Carbon\CarbonImmutable::parse($endValue, 'UTC');
            $nowUtc = now('UTC');

            if ($nowUtc->lt($startUtc)) {
                return $this->failed_response('لم يبدأ موعد المزاد بعد');
            }

            if ($nowUtc->gte($endUtc)) {
                return $this->failed_response('انتهى موعد المزاد');
            }

            // Read-only access: no status update, no bidding permission.
            return $this->success_response(
                'يمكنك دخول المزاد الآن',
                new SingleLiveVideoResource($viewerAuction)
            );
        }

        if ($isViewer && $viewerAuction->status === 'end') {
            return $this->failed_response('انتهى المزاد');
        }



        if ($viewerAuction
            && (int) $viewerAuction->user_id !== (int) auth('api')->id()
            && $viewerAuction->status === 'start') {
            return $this->success_response(
                'تم فتح المزاد بنجاح',
                new SingleLiveVideoResource($viewerAuction)
            );
        }

        $data = DB::transaction(function () use ($id) {
            $data = LiveVideo::with('currentVideoItems')
                ->where('user_id', auth('api')->id())
                ->lockForUpdate()
                ->find($id);

            if (! $data) {
                return null;
            }

            $previousStatus = $data->status;
            $updated = $data->newQuery()->whereKey($data->id)
                ->where(function ($query) {
                    $query->where('status', '!=', 'end')->orWhereNull('status');
                })
                ->update(['status' => 'start']);
            abort_if($updated === 0, 409);

            $data->refresh();
            if ($previousStatus !== $data->status) {
                app(LifecycleNotificationService::class)->transitioned($data, ['status' => $previousStatus]);
            }

            return $data;
        });

        if (! $data) {
            return $this->failed_response('المزاد غير موجود');
        }

        try {
            $firebase = new FirebaseController();
            $firebase->ChangeLiveStatus($id, 'start');
        } catch (\Exception $t) {
        }


        $data = new MyLiveVideoResource($data);
        return $this->success_response('تم فتح المزاد بنجاح', $data);
    }
    public function end($id): JsonResponse
    {
        if (!auth('api')->user()) {
            return $this->failed_response(TranslationHelper::translate('Un Authenticated'));
        }

        $data = DB::transaction(function () use ($id) {
            $data = LiveVideo::with('currentVideoItems')
                ->where('user_id', auth('api')->id())
                ->lockForUpdate()
                ->find($id);

            if (! $data || $data->isEnded()) {
                return $data;
            }

            $data->update([
                'status' => 'end',
                //            'price'=>$hight_pirce->comment,
                //            'user_price_id'=>$hight_pirce->user_id,
                'end_at' => date('Y-m-d H:i:s'),
            ]);

            return $data;
        });

        if (! $data) {
            return $this->failed_response(TranslationHelper::translate('Live Video Not Found'));
        }

        try {
            $firebase = new FirebaseController();
            $firebase->removeLive($id);
        } catch (\Exception $t) {
        }

        $data = new MyLiveVideoResource($data);
        return $this->success_response(TranslationHelper::translate(' Added Successfully '), $data);
    }
    public function myVideoViewList($id): JsonResponse
    {
        if (!auth('api')->user()) {
            return $this->failed_response(TranslationHelper::translate('Un Authenticated'));
        }
        $data = VideoView::where('video_id', $id)->get();
        $data = UserViewVideoResource::collection($data);
        return $this->success_response(TranslationHelper::translate(' Added Successfully '), $data);
    }

    /**
     * The caller's own auctions, optionally filtered into one of three
     * status buckets — "upcoming", "inprogress" (live now), or "archive"
     * (ended) — matching the exact same bucket semantics already used by
     * the public AuctionSearchController::filter() endpoint:
     * - inprogress: status = 'start'
     * - archive: status = 'end'
     * - upcoming: status is null or anything other than 'start'/'end'
     */
    public function myList(Request $request): JsonResponse
    {
        if (!auth('api')->user()) {
            return $this->failed_response(TranslationHelper::translate('Un Authenticated'));
        }

        if ($request->has('status')) {
            $validator = \Illuminate\Support\Facades\Validator::make($request->all(), [
                'status' => 'in:inprogress,upcoming,archive',
            ], [
                'status.in' => TranslationHelper::translate('please choose a valid status (inprogress, upcoming, archive)'),
            ]);

            if ($validator->fails()) {
                return $this->failed_response($validator->errors()->first());
            }
        }

        $request->validate(['source_auction_id' => 'nullable|integer|exists:live_videos,id']);
        $source = null;
        if ($request->filled('source_auction_id')) {
            $source = LiveVideo::where('user_id', auth('api')->id())->find($request->source_auction_id);
            if (! $source) {
                return $this->failed_response(TranslationHelper::translate('Video Not found'), 404);
            }
        }

        $data = LiveVideo::query()
            ->with('currentVideoItems')
            ->when($source, function ($query) use ($source) {
                $query->where('type', $source->type)->where('id', '!=', $source->id);
            })
            ->where('user_id', auth('api')->user()->id)
            ->when($request->status === 'inprogress', function ($query) {
                $query->where('status', 'start');
            })
            ->when($request->status === 'archive', function ($query) {
                $query->where('status', 'end');
            })
            ->when($request->status === 'upcoming', function ($query) {
                $query->where(function ($q) {
                    $q->whereNull('status')->orWhereNotIn('status', ['start', 'end']);
                });
            })
            ->get();

        $data = MyLiveVideoResource::collection($data);

        return $this->success_response(TranslationHelper::translate(' Added Successfully '), $data);
    }
    public function SingleVideo($id): JsonResponse
    {
        if (!auth('api')->user()) {
            return $this->failed_response(TranslationHelper::translate('Un Authenticated'));
        }

        $data = LiveVideo::with('currentVideoItems')->find($id);

        if (!$data) {
            return $this->failed_response(TranslationHelper::translate('Live Video Not Found'));
        }





        $data = new SingleLiveVideoResource($data);

        return $this->success_response(TranslationHelper::translate(' Added Successfully '), $data);
    }
    public function delete($id): JsonResponse
    {
        $video = LiveVideo::where('id', $id)->where('user_id', auth('api')->user()->id)->first();
        if (!$video) {
            return $this->failed_response(TranslationHelper::translate('Video not found'));
        }
        $deleted = DB::transaction(function () use ($video) {
            $video = LiveVideo::whereKey($video->id)->lockForUpdate()->first();
            if (!$video) {
                return false;
            }

            // Hard deletion cascades to orders. Keep the auction and its
            // sale history, including soft-deleted orders and legacy awards.
            if (
                $video->orders()->withTrashed()->exists()
                || $video->video_items()->where(function ($query) {
                    $query->whereNotNull('user_finished_id')->orWhereNotNull('finished_price');
                })->exists()
            ) {
                return false;
            }

            return $video->delete();
        });

        if (!$deleted) {
            return $this->failed_response(TranslationHelper::translate('auction_has_sales_cannot_delete'), 422);
        }
        try {
            $firebase = new FirebaseController();
            $firebase->removeLive($id);
        } catch (\Exception $t) {
        }


        return $this->success_response(TranslationHelper::translate(' Video Delete Successfully '), '');
    }


    /**Refresh Agora token for live video
        Useful when tokens are about to expire during long streams
    **/
    public function refreshAgoraToken($id): JsonResponse
    {
        if (!auth('api')->user()) {
            return $this->failed_response(TranslationHelper::translate('Un Authenticated'));
        }

        $liveVideo = LiveVideo::find($id);
        if (!$liveVideo) {
            return $this->failed_response(TranslationHelper::translate('Live Video Not Found'));
        }

        // Generate new tokens
        $agoraService = new AgoraService();
        $userId = auth('api')->user()->id;

        // Ensure channel name exists
        if (empty($liveVideo->agora_channel_name)) {
            $channelName = $agoraService->generateChannelName($liveVideo->id);
            $liveVideo->update(['agora_channel_name' => $channelName]);
        } else {
            $channelName = $liveVideo->agora_channel_name;
        }

        $agoraCredentials = $agoraService->generateLiveStreamCredentials($channelName, $userId);

        // Update tokens in database
        $liveVideo->update([
            'agora_token_publisher' => $agoraCredentials['token_publisher'],
            'agora_token_subscriber' => $agoraCredentials['token_subscriber'],
            'agora_channel_name' => $channelName,
            'agora_app_id' => $agoraCredentials['app_id'],
        ]);

        return $this->success_response(
            TranslationHelper::translate('Token Refreshed Successfully'),
            [
                'agora_app_id' => $agoraCredentials['app_id'],
                'channel_name' => $channelName,
                'token_publisher' => $agoraCredentials['token_publisher'],
                'token_subscriber' => $agoraCredentials['token_subscriber'],
                'uid' => $userId,
                'token_verified' => $agoraCredentials['token_verified'] ?? ['publisher' => false, 'subscriber' => false],
            ]
        );
    }

    /**
     * Verify Agora token for a live video
     *
     * @param int $id - Live video ID
     * @param Request $request - Request containing token_type (publisher/subscriber)
     * @return JsonResponse
     */
    public function verifyAgoraToken($id, Request $request): JsonResponse
    {

        if (!auth('api')->user()) {
            return $this->failed_response(TranslationHelper::translate('Un Authenticated'));
        }

        $liveVideo = LiveVideo::find($id);
        if (!$liveVideo) {
            return $this->failed_response(TranslationHelper::translate('Live Video Not Found'));
        }

        $tokenType = $request->input('token_type', 'publisher'); // 'publisher' or 'subscriber'
        $token = $tokenType === 'publisher'
            ? $liveVideo->agora_token_publisher
            : $liveVideo->agora_token_subscriber;

        if (empty($token)) {
            return $this->failed_response('Token not found for this live video');
        }

        if (empty($liveVideo->agora_channel_name)) {
            return $this->failed_response('Channel name not found for this live video');
        }

        $agoraService = new AgoraService();
        $uid = $tokenType === 'publisher' ? $liveVideo->user_id : 0;

        $verification = $agoraService->verifyToken(
            $token,
            $liveVideo->agora_channel_name,
            $uid
        );

        if ($verification['valid']) {
            return $this->success_response(
                'Token is valid',
                [
                    'valid' => true,
                    'token_type' => $tokenType,
                    'channel_name' => $verification['channel_name'],
                    'uid' => $verification['uid'],
                    'expires_at' => $verification['expires_at'],
                    'privileges' => $verification['privileges'] ?? [],
                ]
            );
        } else {
            return $this->failed_response(
                'Token verification failed: ' . ($verification['error'] ?? 'Unknown error'),
                [
                    'valid' => false,
                    'token_type' => $tokenType,
                    'error' => $verification['error'] ?? 'Unknown error',
                ]
            );
        }
    }
}
