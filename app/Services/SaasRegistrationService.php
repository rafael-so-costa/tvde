<?php

namespace App\Services;

use App\Models\Empresa;
use App\Models\Profile;
use App\Models\Role;
use App\Models\SaasPlan;
use App\Models\SaasSubscription;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class SaasRegistrationService
{
    public function __construct(
        private SaasSubscriptionService $subscriptions
    ) {}

    public function register(array $data): array
    {
        $adminRole = Role::query()
            ->where(
                'codigo',
                'admin_empresa'
            )
            ->first();

        if (! $adminRole) {
            throw new RuntimeException(
                'A role admin_empresa não está configurada.'
            );
        }

        return DB::transaction(
            function () use (
                $data,
                $adminRole
            ): array {
                $starterPlan = SaasPlan::query()
                    ->where('codigo', 'starter')
                    ->where('ativo', true)
                    ->sharedLock()
                    ->first();

                if (! $starterPlan) {
                    throw new RuntimeException(
                        'O plano starter não está configurado.'
                    );
                }

                // Validate the initial resources before any insert.
                $this->assertInitialCapacity($starterPlan);

                $user = User::create([
                    'name' => $data['name'],
                    'email' => $data['email'],
                    'password' => $data['password'],
                    'ativo' => true,
                ]);

                Profile::create([
                    'user_id' => $user->id,
                    'telefone' => $data['phone'],
                    'timezone' => 'Europe/Lisbon',
                    'locale' => 'pt_PT',
                ]);

                $tenant = Tenant::create([
                    'saas_plan_id' => $starterPlan->id,

                    'nome' => $data['company_name'],

                    'slug' => $this->uniqueSlug(
                        $data['company_name']
                    ),

                    'nif' => $data['company_nif'],

                    'email' => $data['company_email']
                        ?? $data['email'],

                    'telefone' => $data['company_phone']
                        ?? $data['phone'],

                    'ativo' => true,

                    'settings' => [
                        'onboarding' => [
                            'required' => true,
                            'completed_at' => null,
                        ],

                        'legal' => [
                            'terms_accepted_at' => now()->toIso8601String(),
                            'privacy_notice_acknowledged_at' => now()->toIso8601String(),
                            'terms_version' => config('legal.last_updated'),
                        ],
                    ],
                ]);

                $subscription =
                    $this->subscriptions
                        ->ensureForTenant(
                            $tenant,
                            $starterPlan,
                            SaasSubscription::STATUS_PENDING_PAYMENT
                        );

                $empresa = new Empresa([
                    'nome_empresa' => $data['company_name'],

                    'nif' => $data['company_nif'],

                    'email' => $data['company_email']
                        ?? $data['email'],

                    'telemovel' => $data['company_phone']
                        ?? $data['phone'],

                    'nome_gerente' => $data['name'],

                    'ativo' => true,

                    'status_cadastro' => 'pendente',
                ]);

                $empresa->tenant_id =
                    $tenant->id;

                $empresa->save();

                TenantUser::create([
                    'tenant_id' => $tenant->id,
                    'user_id' => $user->id,
                    'status' => 'ativo',
                    'principal' => true,
                ]);

                UserRole::create([
                    'user_id' => $user->id,
                    'role_id' => $adminRole->id,
                    'tenant_id' => $tenant->id,
                ]);

                return [
                    'user' => $user,
                    'tenant' => $tenant,
                    'empresa' => $empresa,
                    'subscription' => $subscription,
                ];
            }
        );
    }

    private function assertInitialCapacity(SaasPlan $plan): void
    {
        $tenant = new Tenant();
        $tenant->saas_plan_id = $plan->id;
        $tenant->setRelation('saasPlan', $plan);

        $entitlements = app(SaasEntitlementService::class);

        $errors = [];

        $companies = $entitlements->limit(
            $tenant,
            'empresas'
        );

        $users = $entitlements->limit(
            $tenant,
            'utilizadores'
        );

        if ($companies !== null && $companies < 1) {
            $errors['company_name'] =
                'O plano inicial não permite criar a empresa necessária ao registo. Contacte o suporte.';
        }

        if ($users !== null && $users < 1) {
            $errors['email'] =
                'O plano inicial não permite criar a conta de administrador necessária ao registo. Contacte o suporte.';
        }

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }
    }

    private function uniqueSlug(
        string $name
    ): string {
        $base = Str::slug(
            $name
        );

        if ($base === '') {
            $base = 'empresa';
        }

        $slug = $base;
        $suffix = 2;

        while (
            Tenant::query()
                ->where(
                    'slug',
                    $slug
                )
                ->exists()
        ) {
            $slug = "{$base}-{$suffix}";

            $suffix++;
        }

        return $slug;
    }
}
