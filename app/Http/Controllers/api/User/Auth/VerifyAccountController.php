<?php

namespace App\Http\Controllers\api\User\Auth;

use App\Http\Controllers\Controller;
use Illuminate\Http\JsonResponse;

/** Registration OTP activation is retired. Historical staged OTPs cannot create users. */
class VerifyAccountController extends Controller
{
    public function __invoke(): JsonResponse
    {
        return response()->json(['success' => false, 'code' => 410,
            'message' => 'Registration OTP verification is retired. Continue through Nafath registration.'], 410);
    }
}
