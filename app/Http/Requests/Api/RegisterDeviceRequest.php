<?php

declare(strict_types=1);

namespace App\Http\Requests\Api;

use Illuminate\Foundation\Http\FormRequest;

class RegisterDeviceRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user() !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'push_id'      => ['required', 'string', 'max:512'],
            'push_id_type' => ['sometimes', 'string', 'in:fcm_token,fid'],
            'platform'     => ['required', 'string', 'in:android,ios,web'],
            'device_name'  => ['nullable', 'string', 'max:120'],
        ];
    }
}
