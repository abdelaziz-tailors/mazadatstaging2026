<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class LegacyNafathRequest extends FormRequest
{
    public function validationData(): array
    {
        $body = $this->json()->all();
        $body['registration_id'] = $this->header('X-Registration-Id');
        $body['registration_token'] = $this->header('X-Registration-Token');
        $body['verification_token'] = $this->header('X-Nafath-Verification-Token');

        return $body;
    }

    public function rules(): array
    {
        $rules = ['nationalId' => 'required|string|max:32'];
        if ($this->routeIs('nafath.legacy.status')) {
            return $rules + [
                'transId' => 'required|string|max:255',
                'random' => 'required|string|max:255',
                'verification_token' => 'required|string|size:64',
            ];
        }

        return $rules + [
            'service' => 'required|string|max:255',
            'user_id' => ['required', function ($attribute, $value, $fail) {
                if ((! is_int($value) && ! is_string($value))
                    || preg_match('/\A[1-9][0-9]{0,19}\z/', (string) $value) !== 1) {
                    $fail('The user_id must be a positive integer.');
                }
            }],
            'registration_id' => 'required|uuid',
            'registration_token' => 'required|string|size:64',
        ];
    }
}
