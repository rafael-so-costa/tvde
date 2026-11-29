<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rules\Password;

class AcceptFuncionarioInvitationRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'password'=>[
                'required',
                'confirmed',
                Password::defaults(),
            ],

            'email'=>['prohibited'],
            'tenant_id'=>['prohibited'],
            'user_id'=>['prohibited'],
        ];
    }
}
