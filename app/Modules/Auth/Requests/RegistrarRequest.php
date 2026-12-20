<?php

declare(strict_types=1);

namespace App\Modules\Auth\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

class RegistrarRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'nome' => ['required', 'string', 'max:200'],
            'email' => ['required', 'email', 'unique:usuarios,email'],
            'password' => ['required', 'string', Password::defaults(), 'confirmed'],
            'empresa' => ['required', 'string', 'max:200'],
        ];
    }
}
