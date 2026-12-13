<?php

namespace App\Http\Controllers\api\User\Auth;

use App\Http\Controllers\Controller;
use App\Http\Requests\api\User\Auth\RegisterRequest;
use App\Helpers\TranslationHelper;
use App\Models\User\User;
use App\Services\PendingNafathRegistration;
use App\Traits\HelperTrait;
use App\Traits\ResponseTrait;
use Illuminate\Support\Facades\DB;

class RegisterController extends Controller
{
    use HelperTrait, ResponseTrait;

    public function __invoke(RegisterRequest $request)
    {
        try {
            $pending = app(PendingNafathRegistration::class);
            $pending->requireTransactionalTables(['users', 'credential_groups', 'registration_locks']);
            return DB::transaction(function () use ($request, $pending) {
                $identity = app(\App\Services\RegistrationIdentity::class);
                $identity->lock($request->phone);
                $groupId = $identity->resolve($request->phone, $request->email, $request->password);
                if (\App\Helpers\MobileNumber::matching(User::withTrashed(), $request->phone)
                    ->where('user_type', $request->input('user_type') ?: 'buyer')->exists()) {
                    throw \Illuminate\Validation\ValidationException::withMessages(['phone' => TranslationHelper::translate('phone_number_exists')]);
                }
                if (! $groupId) {
                    $groupId = DB::table('credential_groups')->insertGetId([
                        'phone' => $request->phone, 'email' => $identity->email($request->email),
                        'password' => bcrypt($request->password),
                    ]);
                }
                $commercialRegisterName = null;
                if (($request->user_type ?? 'buyer') === 'vendor' && $request->hasFile('commercial_register')) {
                    $file = $request->file('commercial_register');
                    $commercialRegisterName = 'vendor-commercial-files/'.mt_rand(11111, 99999).'_'.$file->getClientOriginalName();
                    $file->move(public_path('../storage/app/public/vendor-commercial-files'), $commercialRegisterName);
                }
                $data = $pending->create([
                    'credential_group_id' => $groupId,
                    'name' => $request->name, 'email' => $identity->email($request->email),
                    'phone' => $request->phone, 'user_name' => $request->user_name,
                    'national_id' => $request->input('national_id'), 'user_type' => $request->user_type ?? 'buyer',
                    'city_id' => $request->city, 'commercial_register' => $commercialRegisterName,
                    'password' => DB::table('credential_groups')->where('id', $groupId)->value('password'),
                ], includeUserId: true);
                return $this->success_response('Continue to Nafath identity verification.', $data)
                    ->header('Cache-Control', 'private, no-store');
            }, 3);
        } catch (\Illuminate\Validation\ValidationException $exception) {
            return response()->json(['code' => 422, 'success' => false,
                'message' => collect($exception->errors())->flatten()->first(), 'errors' => $exception->errors()], 422);
        } catch (\Illuminate\Database\QueryException $exception) {
            if (\App\Exceptions\Handler::identityConflict($exception)) {
                return app(\App\Exceptions\Handler::class)->render($request, $exception);
            }
            return $this->failed_response('Registration is unavailable.', 503);
        }
    }

    public function UserCheckData(RegisterRequest $request)
    {
        return $this->success_response(TranslationHelper::translate('successfully'), '');
    }
}
