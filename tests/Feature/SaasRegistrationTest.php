<?php

use App\Models\Empresa;
use App\Models\Profile;
use App\Models\Role;
use App\Models\SaasPlan;
use App\Models\SaasSubscription;
use App\Models\Tenant;
use App\Models\User;
use Database\Seeders\RoleSeeder;
use Database\Seeders\SaasPlanSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed([
        RoleSeeder::class,
        SaasPlanSeeder::class,
    ]);
});

function saasRegistrationTestPayload(
    array $overrides = []
): array {
    return array_merge([
        'name' => 'Rafael Gestor',
        'email' => 'gestor@frotateste.pt',
        'phone' => '+351 910 000 000',
        'password' => 'SenhaTeste123',
        'password_confirmation' => 'SenhaTeste123',
        'company_name' => 'Frota Teste Lda',
        'company_nif' => '500123454',
        'company_email' => 'geral@frotateste.pt',
        'company_phone' => '+351 210 000 000',
        'terms' => true,
    ], $overrides);
}

test(
    'cadastro saas cria ambiente completo e inicia sessão',
    function () {
        $response = $this->post(
            '/registar',
            saasRegistrationTestPayload()
        );

        $response->assertRedirect(
            '/onboarding'
        );

        $user = User::query()
            ->where(
                'email',
                'gestor@frotateste.pt'
            )
            ->firstOrFail();

        $tenant = Tenant::query()
            ->where(
                'nif',
                '500123454'
            )
            ->firstOrFail();

        $starterPlan = SaasPlan::query()
            ->where(
                'codigo',
                'starter'
            )
            ->where(
                'ativo',
                true
            )
            ->firstOrFail();

        $empresa = Empresa::query()
            ->where(
                'tenant_id',
                $tenant->id
            )
            ->firstOrFail();

        $role = Role::query()
            ->where(
                'codigo',
                'admin_empresa'
            )
            ->firstOrFail();

        $this->assertAuthenticatedAs(
            $user
        );

        $response->assertSessionHas(
            'tenant_id',
            $tenant->id
        );

        $this->assertDatabaseHas(
            'profiles',
            [
                'user_id' => $user->id,
                'telefone' => '+351910000000',
            ]
        );

        $this->assertDatabaseHas(
            'tenant_users',
            [
                'tenant_id' => $tenant->id,
                'user_id' => $user->id,
                'status' => 'ativo',
                'principal' => true,
            ]
        );

        $this->assertDatabaseHas(
            'user_roles',
            [
                'tenant_id' => $tenant->id,
                'user_id' => $user->id,
                'role_id' => $role->id,
            ]
        );

        $this->assertDatabaseHas(
            'tenants',
            [
                'id' => $tenant->id,
                'saas_plan_id' => $starterPlan->id,
            ]
        );

        expect(
            $tenant->nome
        )->toBe(
            'Frota Teste Lda'
        );

        expect(
            $tenant->slug
        )->toBe(
            'frota-teste-lda'
        );

        expect(
            $empresa->nome_empresa
        )->toBe(
            'Frota Teste Lda'
        );

        expect(
            $empresa->status_cadastro
        )->toBe(
            'pendente'
        );

        expect(
            $user->last_login_at
        )->not->toBeNull();

        expect(
            data_get(
                $tenant->settings,
                'onboarding.required'
            )
        )->toBeTrue();

        expect(
            data_get(
                $tenant->settings,
                'onboarding.completed_at'
            )
        )->toBeNull();

        expect(
            $tenant->saas_plan_id
        )->toBe(
            $starterPlan->id
        );

        expect(
            $tenant->saasPlan
        )->not->toBeNull();

        expect(
            $tenant->saasPlan->codigo
        )->toBe(
            'starter'
        );
    }
);

test(
    'email duplicado não cria novo ambiente',
    function () {
        User::factory()
            ->create([
                'email' => 'gestor@frotateste.pt',
            ]);

        $this->post(
            '/registar',
            saasRegistrationTestPayload()
        )
            ->assertSessionHasErrors(
                'email'
            );

        expect(
            Tenant::query()
                ->count()
        )->toBe(0);

        expect(
            Empresa::query()
                ->count()
        )->toBe(0);
    }
);

test(
    'nif de empresa já registado não cria novo ambiente',
    function () {
        Tenant::create([
            'nome' => 'Empresa Existente',
            'slug' => 'empresa-existente',
            'nif' => '500123454',
            'ativo' => true,
        ]);

        $this->post(
            '/registar',
            saasRegistrationTestPayload([
                'email' => 'novo@frotateste.pt',
            ])
        )
            ->assertSessionHasErrors(
                'company_nif'
            );

        expect(
            User::query()
                ->where(
                    'email',
                    'novo@frotateste.pt'
                )
                ->exists()
        )->toBeFalse();
    }
);

test(
    'dados inválidos não criam registos parciais',
    function () {
        $this->post(
            '/registar',
            saasRegistrationTestPayload([
                'email' => 'email-invalido',
                'company_nif' => '123',
                'password' => 'abc',
                'password_confirmation' => 'xyz',
            ])
        )
            ->assertSessionHasErrors([
                'email',
                'company_nif',
                'password',
            ]);

        expect(
            User::query()
                ->count()
        )->toBe(0);

        expect(
            Tenant::query()
                ->count()
        )->toBe(0);

        expect(
            Empresa::query()
                ->count()
        )->toBe(0);

        expect(
            Profile::query()
                ->count()
        )->toBe(0);
    }
);

test(
    'empresas com mesmo nome recebem slugs distintos',
    function () {
        $this->post(
            '/registar',
            saasRegistrationTestPayload()
        )
            ->assertRedirect(
                '/onboarding'
            );

        auth()->logout();

        $this->post(
            '/registar',
            saasRegistrationTestPayload([
                'email' => 'segundo@frotateste.pt',
                'company_nif' => '500123462',
                'company_email' => 'segunda@frotateste.pt',
            ])
        )
            ->assertRedirect(
                '/onboarding'
            );

        expect(
            Tenant::query()
                ->orderBy(
                    'created_at'
                )
                ->pluck(
                    'slug'
                )
                ->all()
        )->toBe([
            'frota-teste-lda',
            'frota-teste-lda-2',
        ]);
    }
);

test(
    'cadastro saas exige aceite dos termos',
    function () {
        $this->post(
            '/registar',
            saasRegistrationTestPayload([
                'terms' => false,
            ])
        )
            ->assertSessionHasErrors(
                'terms'
            );

        expect(
            User::query()
                ->count()
        )->toBe(0);

        expect(
            Tenant::query()
                ->count()
        )->toBe(0);

        expect(
            Empresa::query()
                ->count()
        )->toBe(0);
    }
);
test('5c2a registo cria subscricao pendente sem periodo financeiro', function () {
    $this->post(
        '/registar',
        saasRegistrationTestPayload()
    )->assertRedirect('/onboarding');

    $tenant = Tenant::query()
        ->where('nif', '500123454')
        ->firstOrFail();

    $subscription = SaasSubscription::query()
        ->where('tenant_id', $tenant->id)
        ->firstOrFail();

    expect($subscription->status)
        ->toBe(SaasSubscription::STATUS_PENDING_PAYMENT);

    expect($subscription->price_amount)
        ->toBeNull();

    expect($subscription->current_period_starts_at)
        ->toBeNull();

    expect($subscription->current_period_ends_at)
        ->toBeNull();

    expect($subscription->saas_plan_id)
        ->toBe($tenant->saas_plan_id);
});

test('5c2a seeder preserva limites configurados no backoffice', function () {
    $starter = SaasPlan::query()
        ->where('codigo', 'starter')
        ->firstOrFail();

    expect($starter->limits)->toBe([
        'empresas' => 1,
        'veiculos' => 10,
        'motoristas' => 10,
        'utilizadores' => 10,
    ]);

    $starter->limits = [
        'empresas' => 1,
        'veiculos' => 37,
        'motoristas' => 24,
        'utilizadores' => 12,
    ];

    $starter->save();

    $this->seed(SaasPlanSeeder::class);

    $starter->refresh();

    expect($starter->limits)->toBe([
        'empresas' => 1,
        'veiculos' => 37,
        'motoristas' => 24,
        'utilizadores' => 12,
    ]);

    expect(
        SaasPlan::query()
            ->where('codigo', 'starter')
            ->count()
    )->toBe(1);
});

test('5c2y rejeita NIF com checksum incorreto', function () {
    $this->post(
        '/registar',
        saasRegistrationTestPayload([
            'company_nif' => '500123456',
        ])
    )->assertSessionHasErrors('company_nif');

    expect(User::count())->toBe(0);
    expect(Tenant::count())->toBe(0);
});

test('5c2y rejeita telefones invalidos', function () {
    $this->post(
        '/registar',
        saasRegistrationTestPayload([
            'phone' => '+351123',
            'company_phone' => '+351123',
        ])
    )->assertSessionHasErrors([
        'phone',
        'company_phone',
    ]);

    expect(User::count())->toBe(0);
    expect(Tenant::count())->toBe(0);
});

test('5c2y normaliza dados para formatos canonicos', function () {
    $this->post(
        '/registar',
        saasRegistrationTestPayload([
            'company_nif' => 'PT 500 123 454',
            'phone' => '+34 612 345 678',
            'company_phone' => '00351 213 456 789',
        ])
    )->assertRedirect('/onboarding');

    $tenant = Tenant::query()
        ->where('nif', '500123454')
        ->firstOrFail();

    $user = User::query()
        ->where('email', 'gestor@frotateste.pt')
        ->firstOrFail();

    $empresa = Empresa::query()
        ->where('tenant_id', $tenant->id)
        ->firstOrFail();

    expect(
        Profile::query()
            ->where('user_id', $user->id)
            ->value('telefone')
    )->toBe('+34612345678');

    expect($tenant->telefone)->toBe('+351213456789');
    expect($empresa->telemovel)->toBe('+351213456789');
});


test('S6 registo inicial respeita capacidade minima do starter', function (
    ?int $companies,
    ?int $users,
    array $expectedErrors
) {
    $plan = SaasPlan::query()
        ->where('codigo', 'starter')
        ->firstOrFail();

    $plan->update([
        'limits' => [
            'empresas' => $companies,
            'utilizadores' => $users,
            'veiculos' => 0,
            'motoristas' => 0,
        ],
    ]);

    $tables = [
        'users',
        'profiles',
        'tenants',
        'empresas',
        'tenant_users',
        'user_roles',
        'saas_subscriptions',
    ];

    $before = [];

    foreach ($tables as $table) {
        $before[$table] = \Illuminate\Support\Facades\DB::table($table)
            ->count();
    }

    $response = $this->from('/registar')->post(
        '/registar',
        saasRegistrationTestPayload()
    );

    if ($expectedErrors !== []) {
        $response->assertRedirect('/registar')
            ->assertSessionHasErrors($expectedErrors);

        $this->assertGuest();

        foreach ($tables as $table) {
            $this->assertDatabaseCount(
                $table,
                $before[$table]
            );
        }

        $this->assertDatabaseMissing('users', [
            'email' => 'gestor@frotateste.pt',
        ]);

        $this->assertDatabaseMissing('tenants', [
            'nif' => '500123454',
        ]);

        return;
    }

    $response->assertRedirect('/onboarding');

    $tenant = Tenant::query()
        ->where('nif', '500123454')
        ->firstOrFail();

    $user = User::query()
        ->where('email', 'gestor@frotateste.pt')
        ->firstOrFail();

    $this->assertAuthenticatedAs($user);

    expect($tenant->saas_plan_id)->toBe($plan->id);
    expect($tenant->empresas()->count())->toBe(1);
    expect($tenant->motoristas()->count())->toBe(0);
    expect($tenant->veiculos()->count())->toBe(0);

    expect(
        $tenant->tenantUsers()
            ->where('status', 'ativo')
            ->count()
    )->toBe(1);

    $subscription = SaasSubscription::query()
        ->where('tenant_id', $tenant->id)
        ->firstOrFail();

    expect($subscription->status)
        ->toBe(SaasSubscription::STATUS_PENDING_PAYMENT);

    expect($subscription->current_period_starts_at)
        ->toBeNull();

    expect($subscription->current_period_ends_at)
        ->toBeNull();

    expect($subscription->price_amount)
        ->toBeNull();

    expect(data_get($subscription->metadata, 'checkout_required'))
        ->toBeTrue();

    foreach ($tables as $table) {
        $this->assertDatabaseCount(
            $table,
            $before[$table] + 1
        );
    }
})->with([
    'empresas bloqueadas' => [
        0, 10, ['company_name'],
    ],
    'utilizadores bloqueados' => [
        1, 0, ['email'],
    ],
    'ambos bloqueados' => [
        0, 0, ['company_name', 'email'],
    ],
    'capacidade minima suficiente' => [
        1, 1, [],
    ],
    'capacidade ilimitada' => [
        null, null, [],
    ],
]);
