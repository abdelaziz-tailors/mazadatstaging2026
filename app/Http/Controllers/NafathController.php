<?php
namespace App\Http\Controllers;

use App\Http\Requests\NafathRegistrationRequest;
use App\Services\NafathRegistration;
use Illuminate\Http\JsonResponse;

class NafathController extends Controller
{
    public function sendRequest(NafathRegistrationRequest $request, NafathRegistration $registration): JsonResponse
    {
        try {
            return response()->json(['success' => true, 'data' => $registration->initiate($request->validated())]);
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
