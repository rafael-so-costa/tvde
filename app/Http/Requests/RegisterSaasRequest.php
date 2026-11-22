<?php

namespace App\Http\Requests;

use App\Rules\InternationalPhone;
use App\Rules\PortugueseNif;
use App\Support\PhoneNormalizer;
use App\Support\PortugueseDataNormalizer;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;

class RegisterSaasRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $this->merge([
            'email' => $this->normalizeEmail(
                $this->input('email')
            ),
            'company_email' => $this->normalizeEmail(
                $this->input('company_email')
            ),
            'company_nif' => PortugueseDataNormalizer::nif(
                $this->input('company_nif')
            ),
            'phone' => PhoneNormalizer::toE164(
                $this->input('phone')
            ) ?? $this->input('phone'),
            'company_phone' => PhoneNormalizer::toE164(
                $this->input('company_phone')
            ) ?? (
                trim((string) $this->input('company_phone')) === ''
                    ? null
                    : $this->input('company_phone')
            ),
        ]);
    }

    public function rules(): array
    {
        return [
            'name' => [
                'required',
                'string',
                'max:255',
            ],

            'email' => [
                'required',
                'email',
                'max:190',
                Rule::unique('users', 'email'),
            ],

            'phone' => [
                'required',
                'string',
                'max:20',
                new InternationalPhone,
            ],

            'password' => [
                'required',
                'confirmed',
                Password::min(8)
                    ->letters()
                    ->numbers(),
            ],

            'company_name' => [
                'required',
                'string',
                'max:255',
            ],

            'company_nif' => [
                'required',
                'string',
                'size:9',
                'regex:/^\d{9}$/',
                new PortugueseNif,
                Rule::unique('tenants', 'nif'),
            ],

            'company_email' => [
                'nullable',
                'email',
                'max:190',
            ],

            'company_phone' => [
                'nullable',
                'string',
                'max:20',
                new InternationalPhone,
            ],

            'terms' => [
                'accepted',
            ],
        ];
    }

    public function attributes(): array
    {
        return [
            'name' => 'nome',
            'email' => 'e-mail',
            'phone' => 'telefone',
            'password' => 'palavra-passe',
            'password_confirmation' => 'confirmação da palavra-passe',
            'company_name' => 'nome da empresa',
            'company_nif' => 'NIF da empresa',
            'company_email' => 'e-mail da empresa',
            'company_phone' => 'telefone da empresa',
            'terms' => 'termos de utilização',
        ];
    }

    private function normalizeEmail(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = mb_strtolower(
            trim($value)
        );

        return $value !== ''
            ? $value
            : null;
    }
}
