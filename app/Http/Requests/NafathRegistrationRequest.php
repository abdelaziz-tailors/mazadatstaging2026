<?php
namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

class NafathRegistrationRequest extends FormRequest
{
    public function authorize(): bool { return true; }
    public function rules(): array
    {
        $rules = ['user_id' => 'prohibited', 'transId' => 'prohibited', 'random' => 'prohibited',
            'service' => 'prohibited', 'nationalId' => 'prohibited'];
        if (Str::endsWith($this->path(), 'status')) {
            return $rules + ['verification_id' => 'required|uuid', 'verification_token' => 'required|string|size:64'];
        }
        return $rules + ['national_id' => 'required|string|max:32', 'locale' => 'required|in:ar,en',
            'registration_id' => 'required|uuid', 'registration_token' => 'required|string|size:64'];
    }
}
