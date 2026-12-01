<?php

use App\Models\Empresa;
use App\Models\SaasPlan;
use App\Models\Tenant;
use App\Services\SaasEntitlementService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function entitlementTenant(
    array $overrides = []
): Tenant {
    return Tenant::create(
        array_merge([
            'nome' => 'Tenant Entitlement',

            'slug' => 'tenant-entitlement',

            'ativo' => true,

            'settings' => [
                'onboarding' => [
                    'required' => false,

                    'completed_at' => now()
                        ->toISOString(),
                ],
            ],
        ], $overrides)
    );
}

test(
    'feature usa configuração do plano',
    function () {
        $plan = SaasPlan::create([
            'codigo' => 'teste',

            'nome' => 'Teste',

            'ativo' => true,

            'features' => [
                'multi_company' => true,
            ],
        ]);

        $tenant = entitlementTenant([
            'saas_plan_id' => $plan->id,
        ]);

        $service = app(
            SaasEntitlementService::class
        );

        expect(
            $service
                ->multiCompanyEnabled(
                    $tenant
                )
        )->toBeTrue();
    }
);

test(
    'override saas do tenant tem prioridade sobre o plano',
    function () {
        $plan = SaasPlan::create([
            'codigo' => 'teste-override',

            'nome' => 'Teste Override',

            'ativo' => true,

            'features' => [
                'multi_company' => true,
            ],
        ]);

        $tenant = entitlementTenant([
            'saas_plan_id' => $plan->id,

            'settings' => [
                'onboarding' => [
                    'required' => false,
                ],

                'saas_overrides' => [
                    'features' => [
                        'multi_company' => false,
                    ],
                ],
            ],
        ]);

        $service = app(
            SaasEntitlementService::class
        );

        expect(
            $service
                ->featureOverride(
                    $tenant,
                    'multi_company'
                )
        )->toBeFalse();

        expect(
            $service
                ->multiCompanyEnabled(
                    $tenant
                )
        )->toBeFalse();
    }
);

test(
    'configuração legacy não sobrepõe plano saas',
    function () {
        $plan = SaasPlan::create([
            'codigo' => 'teste-legacy-plan',

            'nome' => 'Teste Legacy Plan',

            'ativo' => true,

            'features' => [
                'multi_company' => true,
            ],
        ]);

        $tenant = entitlementTenant([
            'saas_plan_id' => $plan->id,

            'settings' => [
                'onboarding' => [
                    'required' => false,
                ],

                'features' => [
                    'multi_company' => false,
                ],
            ],
        ]);

        $service = app(
            SaasEntitlementService::class
        );

        expect(
            $service
                ->multiCompanyEnabled(
                    $tenant
                )
        )->toBeTrue();
    }
);

test(
    'tenant legado sem plano respeita configuração antiga',
    function () {
        $tenant = entitlementTenant([
            'settings' => [
                'onboarding' => [
                    'required' => false,
                ],

                'features' => [
                    'multi_company' => true,
                ],
            ],
        ]);

        $service = app(
            SaasEntitlementService::class
        );

        expect(
            $service
                ->multiCompanyEnabled(
                    $tenant
                )
        )->toBeTrue();
    }
);

test(
    'tenant legado sem configuração mantém multiempresa',
    function () {
        $tenant = entitlementTenant([
            'settings' => [],
        ]);

        $service = app(
            SaasEntitlementService::class
        );

        expect(
            $service
                ->multiCompanyEnabled(
                    $tenant
                )
        )->toBeTrue();
    }
);

test(
    'limite usa override saas antes do plano',
    function () {
        $plan = SaasPlan::create([
            'codigo' => 'limite-override',

            'nome' => 'Limite Override',

            'ativo' => true,

            'limits' => [
                'empresas' => 2,
            ],
        ]);

        $tenant = entitlementTenant([
            'saas_plan_id' => $plan->id,

            'settings' => [
                'onboarding' => [
                    'required' => false,
                ],

                'saas_overrides' => [
                    'limits' => [
                        'empresas' => 5,
                    ],
                ],
            ],
        ]);

        $service = app(
            SaasEntitlementService::class
        );

        expect(
            $service->limit(
                $tenant,
                'empresas'
            )
        )->toBe(5);
    }
);

test(
    'limite nulo significa recurso sem limite definido',
    function () {
        $plan = SaasPlan::create([
            'codigo' => 'sem-limite',

            'nome' => 'Sem Limite',

            'ativo' => true,

            'limits' => [
                'empresas' => null,
            ],
        ]);

        $tenant = entitlementTenant([
            'saas_plan_id' => $plan->id,
        ]);

        $service = app(
            SaasEntitlementService::class
        );

        expect(
            $service->limit(
                $tenant,
                'empresas'
            )
        )->toBeNull();

        expect(
            $service->canCreate(
                $tenant,
                'empresas'
            )
        )->toBeTrue();
    }
);

test(
    'serviço bloqueia criação quando limite é atingido',
    function () {
        $plan = SaasPlan::create([
            'codigo' => 'limitado',

            'nome' => 'Limitado',

            'ativo' => true,

            'limits' => [
                'empresas' => 1,
            ],
        ]);

        $tenant = entitlementTenant([
            'saas_plan_id' => $plan->id,
        ]);

        $empresa = new Empresa([
            'nome_empresa' => 'Empresa Limite',

            'nif' => '501999999',

            'ativo' => true,

            'status_cadastro' => 'ativo',
        ]);

        $empresa->tenant_id =
            $tenant->id;

        $empresa->save();

        $service = app(
            SaasEntitlementService::class
        );

        expect(
            $service->usage(
                $tenant,
                'empresas'
            )
        )->toBe(1);

        expect(
            $service->canCreate(
                $tenant,
                'empresas'
            )
        )->toBeFalse();
    }
);


test('S6 guard nao utiliza plano previamente carregado e desatualizado', function () {
    $plan = SaasPlan::create([
        'codigo' => 's6-plano-atual',
        'nome' => 'Plano atual S6',
        'ativo' => true,
        'limits' => ['empresas' => 5],
        'features' => ['multi_company' => true],
    ]);

    $tenant = entitlementTenant([
        'saas_plan_id' => $plan->id,
    ]);

    $stalePlan = $plan->fresh();

    $plan->update([
        'limits' => ['empresas' => 0],
    ]);

    $guard = app(\App\Services\SaasQuotaGuard::class);

    try {
        $guard->withinTenant(
            $tenant->id,
            function (Tenant $locked) use ($guard, $stalePlan) {
                $locked->setRelation('saasPlan', $stalePlan);

                $guard->assertAvailable($locked, 'empresas');
            }
        );

        throw new \LogicException('A quota deveria ter bloqueado a operacao.');
    } catch (\Illuminate\Http\Exceptions\HttpResponseException $exception) {
        expect($exception->getResponse()->getStatusCode())
            ->toBe(403);

        $data = json_decode(
            $exception->getResponse()->getContent(),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        expect($data['code'])
            ->toBe('SAAS_PLAN_LIMIT_REACHED');

        expect($data['resource'])->toBe('empresas');
        expect($data['limit'])->toBe(0);
        expect($data['used'])->toBe(0);
    }

    expect($tenant->empresas()->count())->toBe(0);
});

test('S6 configuracoes da frota nao sobrescrevem override comercial recente', function () {
    $tenant = entitlementTenant([
        'settings' => [
            'unrelated' => ['preserve' => true],
            'saas_overrides' => [
                'limits' => ['empresas' => 10],
                'features' => ['multi_company' => true],
            ],
        ],
    ]);

    $stale = $tenant->fresh();

    $current = $tenant->fresh();
    $currentSettings = $current->settings;

    data_set(
        $currentSettings,
        'saas_overrides.limits.empresas',
        1
    );

    data_set(
        $currentSettings,
        'saas_overrides.features.multi_company',
        false
    );

    data_set(
        $currentSettings,
        'fleet.general.city',
        'Lisboa'
    );

    $current->update([
        'settings' => $currentSettings,
    ]);

    app(\App\Services\TenantSettingsService::class)
        ->update($stale, [
            'general' => [
                'commercial_name' => 'Frota S6',
            ],
        ]);

    $result = $tenant->fresh()->settings;

    expect(data_get($result, 'saas_overrides.limits.empresas'))
        ->toBe(1);

    expect(data_get($result, 'saas_overrides.features.multi_company'))
        ->toBeFalse();

    expect(data_get($result, 'fleet.general.city'))
        ->toBe('Lisboa');

    expect(data_get($result, 'fleet.general.commercial_name'))
        ->toBe('Frota S6');

    expect(data_get($result, 'unrelated.preserve'))
        ->toBeTrue();
});

test('S6 alteracao de plano com tenant antigo mantem subscricao e tenant sincronizados', function () {
    $first = SaasPlan::create([
        'codigo' => 's6-primeiro-plano',
        'nome' => 'Primeiro plano S6',
        'ativo' => true,
    ]);

    $second = SaasPlan::create([
        'codigo' => 's6-segundo-plano',
        'nome' => 'Segundo plano S6',
        'ativo' => true,
    ]);

    $tenant = entitlementTenant([
        'saas_plan_id' => $first->id,
    ]);

    $service = app(\App\Services\SaasSubscriptionService::class);

    $service->ensureForTenant($tenant, $first);

    $stale = $tenant->fresh();

    $service->changePlan($tenant->fresh(), $second);

    expect($tenant->fresh()->saas_plan_id)
        ->toBe($second->id);

    expect($stale->saas_plan_id)
        ->toBe($first->id);

    // The stale model already contains the destination ID.
    // The service must still persist it in the current record.
    $service->changePlan($stale, $first);

    expect($tenant->fresh()->saas_plan_id)
        ->toBe($first->id);

    expect($tenant->saasSubscription()->firstOrFail()->saas_plan_id)
        ->toBe($first->id);
});

test('S6 alteracao recusa plano entretanto inativado', function () {
    $first = SaasPlan::create([
        'codigo' => 's6-plano-origem',
        'nome' => 'Plano origem S6',
        'ativo' => true,
    ]);

    $destination = SaasPlan::create([
        'codigo' => 's6-plano-destino',
        'nome' => 'Plano destino S6',
        'ativo' => true,
    ]);

    $tenant = entitlementTenant([
        'saas_plan_id' => $first->id,
    ]);

    $service = app(\App\Services\SaasSubscriptionService::class);

    $service->ensureForTenant($tenant, $first);

    $stale = $destination->fresh();

    $destination->update([
        'ativo' => false,
    ]);

    expect($stale->ativo)->toBeTrue();

    expect(
        fn () => $service->changePlan($tenant, $stale)
    )->toThrow(
        \Illuminate\Validation\ValidationException::class
    );

    expect($tenant->fresh()->saas_plan_id)
        ->toBe($first->id);

    expect($tenant->saasSubscription()->firstOrFail()->saas_plan_id)
        ->toBe($first->id);
});
