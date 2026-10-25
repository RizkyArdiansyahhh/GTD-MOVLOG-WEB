<?php

declare(strict_types=1);

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreCustomerRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'company_name' => 'required|string|max:255',
            'pic_name'     => 'required|string|max:255',
            'phone'        => 'required|string|min:10|max:15',
            'email'        => 'required|email|max:255|unique:customers,email',
            'address'      => 'nullable|string',
        ];
    }

    public function messages(): array
    {
        return [
            'company_name.required' => 'Nama PT wajib diisi.',
            'pic_name.required'     => 'Nama PIC wajib diisi.',
            'phone.required'        => 'Nomor telepon wajib diisi.',
            'phone.min'             => 'Nomor HP minimal 10 karakter.',
            'phone.max'             => 'Nomor HP maksimal 15 karakter.',
            'email.required'        => 'Email PT wajib diisi.',
            'email.email'           => 'Format email tidak valid.',
            'email.unique'          => 'Email ini sudah terdaftar untuk customer lain.',
        ];
    }
}
