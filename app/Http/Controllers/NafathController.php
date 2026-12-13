<?php
namespace App\Http\Controllers;

use App\Http\Requests\LegacyNafathRequest;
use App\Http\Requests\NafathRegistrationRequest;
use App\Services\NafathRegistration;
use Illuminate\Http\JsonResponse;
use Symfony\Component\HttpFoundation\AcceptHeader;

class NafathController extends Controller
{
    public function sendRequest(NafathRegistrationRequest $request, NafathRegistration $registration): JsonResponse
    {
        try {
            return response()->json(['success' => true, 'data' => $registration->initiate($request->validated())])
                ->header('Cache-Control', 'private, no-store');
        } catch (\Illuminate\Database\QueryException $e) {
            return response()->json(['success' => false, 'message' => 'Identity verification is unavailable.'], 503);
        }
    }
    public function sendLegacyRequest(LegacyNafathRequest $request, NafathRegistration $registration): JsonResponse
    {
        $data = $request->validated();
        $approvedService = config('services.nafath.service');
        if (is_string($approvedService) && $approvedService !== '' && $data['service'] !== $approvedService) {
            throw \Illuminate\Validation\ValidationException::withMessages(['service' => 'Unsupported identity verification service.']);
        }

        try {
            $result = $registration->initiate([
                'national_id' => $data['nationalId'], 'locale' => $this->legacyLocale($request->header('Accept-Language')),
                'user_id' => $data['user_id'], 'registration_id' => $data['registration_id'],
                'registration_token' => $data['registration_token'],
            ], true);

            return response()->json([
                'request_id' => $result['verification_id'], 'transId' => $result['provider_trans_id'],
                'random' => $result['random'],
            ])->header('X-Nafath-Verification-Token', $result['verification_token'])
                ->header('Cache-Control', 'private, no-store');
        } catch (\Illuminate\Database\QueryException $e) {
            return response()->json(['success' => false, 'message' => 'Identity verification is unavailable.'], 503);
        }
    }

    private function legacyLocale(?string $header): string
    {
        if ($header === null || trim($header) === '') {
            $locale = config('app.locale');
            return in_array($locale, ['ar', 'en'], true) ? $locale : 'ar';
        }

        foreach (AcceptHeader::fromString($header)->all() as $language) {
            $locale = explode('-', strtolower($language->getValue()), 2)[0];
            if ($language->getQuality() > 0 && in_array($locale, ['ar', 'en'], true)) {
                return $locale;
            }
        }

        throw \Illuminate\Validation\ValidationException::withMessages(['Accept-Language' => 'Unsupported language.']);
    }

    public function getLegacyStatus(LegacyNafathRequest $request, NafathRegistration $registration): JsonResponse
    {
        try {
            $result = $registration->status($request->validated(), legacy: true);
            if (in_array($result['status'], ['INITIATING', 'INDETERMINATE'], true)) {
                $result['status'] = 'WAITING';
            }

            return response()->json($result)->header('Cache-Control', 'private, no-store');
        } catch (\Illuminate\Database\QueryException $e) {
            return response()->json(['success' => false, 'message' => 'Identity verification is unavailable.'], 503);
        }
    }

    public function getStatus(NafathRegistrationRequest $request, NafathRegistration $registration): JsonResponse
    {
        try {
            return response()->json(['success' => true, 'data' => $registration->status($request->validated())]);
        } catch (\Illuminate\Database\QueryException $e) {
            return response()->json(['success' => false, 'message' => 'Identity verification is unavailable.'], 503);
        }
    }
    public function callback(\Illuminate\Http\Request $request, \App\Services\NafathCallback $callback): JsonResponse
    {
        $data = $request->validate(['token' => 'required|string|max:32768',
            'transId' => 'required|string|max:255', 'requestId' => 'required|uuid']);
        try {
            $callback->accept($data);
            return response()->json(['success' => true]);
        } catch (\Illuminate\Database\QueryException $e) {
            return response()->json(['success' => false, 'message' => 'Identity verification is unavailable.'], 503);
        }
    }
}
