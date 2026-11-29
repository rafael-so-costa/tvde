<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

class UpdateMyPasswordRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'current_password'=>[
                'required',
                'string',
                'current_password:web',
            ],

            'password'=>[
                'required',
                'string',
                'confirmed',
                Password::defaults(),
            ],

            'user_id'=>['prohibited'],
            'email'=>['prohibited'],
        ];
    }
}
