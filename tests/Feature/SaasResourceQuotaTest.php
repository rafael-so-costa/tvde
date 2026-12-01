<?php

use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\SaasPlan;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

function s6QuotaCases(): array
{
    return [
        'empresas' => [
            'empresas',
            ['nome_empresa' => 'Empresa A', 'nif' => '500000018'],
            ['nome_empresa' => 'Empresa B', 'nif' => '500000077'],
        ],
        'motoristas' => [
            'motoristas',
            ['nome_completo' => 'Motorista A'],
            ['nome_completo' => 'Motorista B'],
        ],
        'veiculos' => [
            'veiculos',
            [
                'matricula' => 'AA-00-AA',
                'marca' => 'Tesla',
                'modelo' => 'Model 3',
            ],
            [
                'matricula' => 'BB-11-BB',
                'marca' => 'Tesla',
                'modelo' => 'Model Y',
            ],
        ],
    ];
}

function s6QuotaLogin(
    $test,
    string $resource,
    ?int $limit,
    bool $multi = true,
    array $settings = []
): Tenant {
    $plan = SaasPlan::create([
        'codigo' => 's6-quota',
        'nome' => 'S6 quota',
        'ativo' => true,
        'limits' => [$resource => $limit],
        'features' => ['multi_company' => $multi],
    ]);

    $tenant = Tenant::create([
        'nome' => 'Tenant S6',
        'slug' => 'tenant-s6',
        'ativo' => true,
        'saas_plan_id' => $plan->id,
        'settings' => $settings,
    ]);

    $user = User::factory()->create([
        'email' => 'quota-s6@frotapro.test',
        'password' => Hash::make('SenhaTeste123!'),
        'ativo' => true,
    ]);

    TenantUser::create([
        'tenant_id' => $tenant->id,
        'user_id' => $user->id,
        'status' => 'ativo',
        'principal' => true,
    ]);

    $role = Role::create([
        'codigo' => 'funcionario',
        'nome' => 'Funcionário',
        'sistema' => true,
    ]);

    UserRole::create([
        'user_id' => $user->id,
        'role_id' => $role->id,
        'tenant_id' => $tenant->id,
    ]);

    $permission = Permission::create([
        'codigo' => $resource,
        'modulo' => $resource,
        'nome' => $resource,
    ]);

    RolePermission::create([
        'role_id' => $role->id,
        'permission_id' => $permission->id,
        'nivel' => 'configurar',
    ]);

    $test->withHeaders([
        'Origin' => 'http://localhost:8000',
        'Referer' => 'http://localhost:8000/',
        'Accept' => 'application/json',
    ])->postJson('/login', [
        'email' => $user->email,
        'password' => 'SenhaTeste123!',
    ])->assertOk();

    return $tenant;
}

test('S6 permite a ultima vaga e bloqueia o cadastro seguinte', function (
    $resource, $first, $second
) {
    $tenant = s6QuotaLogin($this, $resource, 1);

    $this->postJson('/api/'.$resource, $first)
        ->assertCreated();

    $this->postJson('/api/'.$resource, $second)
        ->assertForbidden()
        ->assertJsonPath('code', 'SAAS_PLAN_LIMIT_REACHED')
        ->assertJsonPath('resource', $resource)
        ->assertJsonPath('limit', 1)
        ->assertJsonPath('used', 1);

    expect($tenant->{$resource}()->count())->toBe(1);
})->with(s6QuotaCases());

test('S6 quota zero bloqueia inclusive o primeiro cadastro', function (
    $resource, $first, $second
) {
    $tenant = s6QuotaLogin($this, $resource, 0);

    $this->postJson('/api/'.$resource, $first)
        ->assertForbidden()
        ->assertJsonPath('code', 'SAAS_PLAN_LIMIT_REACHED')
        ->assertJsonPath('limit', 0);

    expect($tenant->{$resource}()->count())->toBe(0);
})->with(s6QuotaCases());

test('S6 quota nula permite novos cadastros', function (
    $resource, $first, $second
) {
    $tenant = s6QuotaLogin($this, $resource, null);

    $this->postJson('/api/'.$resource, $first)
        ->assertCreated();

    $this->postJson('/api/'.$resource, $second)
        ->assertCreated();

    expect($tenant->{$resource}()->count())->toBe(2);
})->with(s6QuotaCases());

test('S6 override aumenta capacidade acima do plano', function (
    $resource, $first, $second
) {
    $tenant = s6QuotaLogin(
        $this,
        $resource,
        1,
        true,
        [
            'saas_overrides' => [
                'limits' => [$resource => 2],
            ],
        ]
    );

    $this->postJson('/api/'.$resource, $first)
        ->assertCreated();

    $this->postJson('/api/'.$resource, $second)
        ->assertCreated();

    expect($tenant->{$resource}()->count())->toBe(2);
})->with(s6QuotaCases());

test('S6 quota de outro tenant nao consome capacidade', function (
    $resource, $first, $second
) {
    $tenant = s6QuotaLogin($this, $resource, 1);

    $other = Tenant::create([
        'nome' => 'Outro S6',
        'slug' => 'outro-s6',
        'ativo' => true,
    ]);

    $other->{$resource}()->create($second);

    $this->postJson('/api/'.$resource, $first)
        ->assertCreated();

    expect($tenant->{$resource}()->count())->toBe(1);
    expect($other->{$resource}()->count())->toBe(1);
})->with(s6QuotaCases());

test('S6 registo inativo continua a consumir quota', function (
    $resource, $first, $second
) {
    $tenant = s6QuotaLogin($this, $resource, 1);

    $this->postJson('/api/'.$resource, $first)
        ->assertCreated();

    $tenant->{$resource}()
        ->firstOrFail()
        ->forceFill(['ativo' => false])
        ->save();

    $this->postJson('/api/'.$resource, $second)
        ->assertForbidden()
        ->assertJsonPath('used', 1);
})->with(s6QuotaCases());

test('S6 eliminacao legitima liberta capacidade', function (
    $resource, $first, $second
) {
    $tenant = s6QuotaLogin($this, $resource, 1);

    $id = $this->postJson('/api/'.$resource, $first)
        ->assertCreated()
        ->json('data.id');

    $this->deleteJson('/api/'.$resource.'/'.$id)
        ->assertNoContent();

    $this->postJson('/api/'.$resource, $second)
        ->assertCreated();

    expect($tenant->{$resource}()->count())->toBe(1);
})->with(s6QuotaCases());

test('S6 downgrade conserva registos e permite edicao', function (
    $resource, $first, $second
) {
    $tenant = s6QuotaLogin($this, $resource, 1);

    $id = $this->postJson('/api/'.$resource, $first)
        ->assertCreated()
        ->json('data.id');

    $tenant->saasPlan()
        ->firstOrFail()
        ->update(['limits' => [$resource => 0]]);

    $this->postJson('/api/'.$resource, $second)
        ->assertForbidden()
        ->assertJsonPath('limit', 0);

    $this->patchJson('/api/'.$resource.'/'.$id, $first)
        ->assertOk();

    expect($tenant->{$resource}()->count())->toBe(1);
})->with(s6QuotaCases());

test('S6 multiempresa desativada prevalece sobre limite numerico', function () {
    $tenant = s6QuotaLogin($this, 'empresas', 5, false);

    [, $first, $second] = s6QuotaCases()['empresas'];

    $this->postJson('/api/empresas', $first)
        ->assertCreated();

    $this->postJson('/api/empresas', $second)
        ->assertForbidden()
        ->assertJsonPath(
            'message',
            'O plano atual permite apenas uma empresa.'
        )
        ->assertJsonPath('limit', 1);

    $this->getJson('/api/empresas')
        ->assertOk()
        ->assertJsonPath('meta.can_create', false);

    expect($tenant->empresas()->count())->toBe(1);
});

test('S6 multiempresa ativa respeita limite numerico no meta', function () {
    s6QuotaLogin($this, 'empresas', 1, true);

    [, $first] = s6QuotaCases()['empresas'];

    $this->getJson('/api/empresas')
        ->assertOk()
        ->assertJsonPath('meta.can_create', true);

    $this->postJson('/api/empresas', $first)
        ->assertCreated();

    $this->getJson('/api/empresas')
        ->assertOk()
        ->assertJsonPath('meta.can_create', false);
});


test('S6 UI API quota acompanha criacao e eliminacao', function (
    $resource, $first, $second
) {
    s6QuotaLogin($this, $resource, 1);

    $url = '/api/saas/quotas/'.$resource;

    $this->getJson($url)
        ->assertOk()
        ->assertJsonPath('data.used', 0)
        ->assertJsonPath('data.limit', 1)
        ->assertJsonPath('data.remaining', 1)
        ->assertJsonPath('data.can_create', true);

    $id = $this->postJson('/api/'.$resource, $first)
        ->assertCreated()
        ->json('data.id');

    $this->getJson($url)
        ->assertOk()
        ->assertJsonPath('data.used', 1)
        ->assertJsonPath('data.remaining', 0)
        ->assertJsonPath('data.can_create', false);

    $this->deleteJson('/api/'.$resource.'/'.$id)
        ->assertNoContent();

    $this->getJson($url)
        ->assertOk()
        ->assertJsonPath('data.used', 0)
        ->assertJsonPath('data.can_create', true);
})->with(s6QuotaCases());

test('S6 UI API quota distingue zero de ilimitado', function (
    $resource, $first, $second
) {
    $tenant = s6QuotaLogin($this, $resource, 0);
    $url = '/api/saas/quotas/'.$resource;

    $this->getJson($url)
        ->assertOk()
        ->assertJsonPath('data.limit', 0)
        ->assertJsonPath('data.can_create', false);

    $tenant->saasPlan()->firstOrFail()
        ->update(['limits' => [$resource => null]]);

    $this->getJson($url)
        ->assertOk()
        ->assertJsonPath('data.limit', null)
        ->assertJsonPath('data.remaining', null)
        ->assertJsonPath('data.can_create', true);
})->with(s6QuotaCases());

test('S6 UI API quota respeita downgrade', function (
    $resource, $first, $second
) {
    $tenant = s6QuotaLogin($this, $resource, 2);

    $this->postJson('/api/'.$resource, $first)
        ->assertCreated();

    $this->postJson('/api/'.$resource, $second)
        ->assertCreated();

    $tenant->saasPlan()->firstOrFail()
        ->update(['limits' => [$resource => 1]]);

    $this->getJson('/api/saas/quotas/'.$resource)
        ->assertOk()
        ->assertJsonPath('data.used', 2)
        ->assertJsonPath('data.limit', 1)
        ->assertJsonPath('data.remaining', 0)
        ->assertJsonPath('data.excess', 1)
        ->assertJsonPath('data.can_create', false);
})->with(s6QuotaCases());

test('S6 UI API quota respeita plano monoempresa', function () {
    s6QuotaLogin($this, 'empresas', null, false);

    $this->getJson('/api/saas/quotas/empresas')
        ->assertOk()
        ->assertJsonPath('data.limit', 1);
});

test('S6 UI API quota respeita permissoes', function () {
    s6QuotaLogin($this, 'motoristas', 2);

    $this->getJson('/api/saas/quotas/veiculos')
        ->assertForbidden();

    $this->getJson('/api/saas/quotas/utilizadores')
        ->assertForbidden();
});

test('S6 UI API quota rejeita tenant externo', function () {
    $tenant = s6QuotaLogin($this, 'motoristas', 2);

    $this->getJson('/api/saas/quotas/motoristas')
        ->assertOk()
        ->assertJsonPath('data.tenant_id', (string) $tenant->id);

    $this->getJson('/api/saas/quotas/motoristas?tenant_id=externo')
        ->assertUnprocessable();
});

test('S6 UI API quota exige autenticacao', function () {
    $this->getJson('/api/saas/quotas/motoristas')
        ->assertUnauthorized();
});

/*
|--------------------------------------------------------------------------
| S6.UI.3D.4A - User quota API
|--------------------------------------------------------------------------
*/

function s6UiUsersApiLogin(
    $test,
    ?int $limit = 3,
    array $settings = []
): Tenant {
    $tenant = s6QuotaLogin(
        $test,
        'utilizadores',
        $limit,
        true,
        $settings
    );

    $user = User::query()
        ->where(
            'email',
            'quota-s6@frotapro.test'
        )
        ->firstOrFail();

    $role = Role::firstOrCreate(
        ['codigo' => 'admin_empresa'],
        [
            'nome' => 'Administrador da empresa',
            'sistema' => true,
        ]
    );

    UserRole::create([
        'user_id' => $user->id,
        'role_id' => $role->id,
        'tenant_id' => $tenant->id,
    ]);

    return $tenant;
}

function s6UiUsersApiMembership(
    Tenant $tenant,
    string $status = 'ativo'
): TenantUser {
    $user = User::factory()->create([
        'ativo' => true,
    ]);

    return TenantUser::create([
        'tenant_id' => $tenant->id,
        'user_id' => $user->id,
        'status' => $status,
        'principal' => true,
    ]);
}

test('S6 UI USERS API administrador autorizado consulta quota', function () {
    $tenant = s6UiUsersApiLogin($this, 3);

    $response = $this->getJson(
        '/api/saas/quotas/utilizadores'
    );

    $response
        ->assertOk()
        ->assertJsonPath(
            'data.tenant_id',
            (string) $tenant->id
        )
        ->assertJsonPath('data.resource', 'utilizadores')
        ->assertJsonPath('data.limit', 3)
        ->assertJsonPath('data.used', 1)
        ->assertJsonPath('data.remaining', 2)
        ->assertJsonPath('data.excess', 0)
        ->assertJsonPath('data.can_create', true);

    expect(
        $response->headers->get('Cache-Control')
    )->toContain('private')
        ->toContain('no-store');
});

test('S6 UI USERS API contabiliza apenas associacoes ativas', function () {
    $tenant = s6UiUsersApiLogin($this, 5);

    $membership = s6UiUsersApiMembership(
        $tenant,
        'ativo'
    );

    $url = '/api/saas/quotas/utilizadores';

    $this->getJson($url)
        ->assertOk()
        ->assertJsonPath('data.used', 2)
        ->assertJsonPath('data.remaining', 3);

    $membership->update([
        'status' => 'suspenso',
    ]);

    $this->getJson($url)
        ->assertOk()
        ->assertJsonPath('data.used', 1)
        ->assertJsonPath('data.remaining', 4);

    $membership->update([
        'status' => 'ativo',
    ]);

    $this->getJson($url)
        ->assertOk()
        ->assertJsonPath('data.used', 2)
        ->assertJsonPath('data.remaining', 3);
});

test('S6 UI USERS API isola consumo entre organizacoes', function () {
    $tenant = s6UiUsersApiLogin($this, 3);

    $other = Tenant::create([
        'nome' => 'Outro tenant S6 UI',
        'slug' => 'outro-tenant-s6-ui',
        'ativo' => true,
    ]);

    s6UiUsersApiMembership($other);
    s6UiUsersApiMembership($other);
    s6UiUsersApiMembership($other);

    $this->getJson(
        '/api/saas/quotas/utilizadores'
    )
        ->assertOk()
        ->assertJsonPath(
            'data.tenant_id',
            (string) $tenant->id
        )
        ->assertJsonPath('data.used', 1)
        ->assertJsonPath('data.remaining', 2);
});

test('S6 UI USERS API limite atingido sem capacidade', function () {
    $tenant = s6UiUsersApiLogin($this, 2);

    s6UiUsersApiMembership($tenant);

    $this->getJson(
        '/api/saas/quotas/utilizadores'
    )
        ->assertOk()
        ->assertJsonPath('data.limit', 2)
        ->assertJsonPath('data.used', 2)
        ->assertJsonPath('data.remaining', 0)
        ->assertJsonPath('data.excess', 0)
        ->assertJsonPath('data.can_create', false);
});

test('S6 UI USERS API downgrade apresenta excesso', function () {
    $tenant = s6UiUsersApiLogin($this, 3);

    s6UiUsersApiMembership($tenant);
    s6UiUsersApiMembership($tenant);

    $tenant->saasPlan()
        ->firstOrFail()
        ->update([
            'limits' => ['utilizadores' => 1],
        ]);

    $this->getJson(
        '/api/saas/quotas/utilizadores'
    )
        ->assertOk()
        ->assertJsonPath('data.used', 3)
        ->assertJsonPath('data.limit', 1)
        ->assertJsonPath('data.remaining', 0)
        ->assertJsonPath('data.excess', 2)
        ->assertJsonPath('data.can_create', false);

    expect(
        TenantUser::query()
            ->where('tenant_id', $tenant->id)
            ->where('status', 'ativo')
            ->count()
    )->toBe(3);
});

test('S6 UI USERS API quota ilimitada', function () {
    $tenant = s6UiUsersApiLogin($this, null);

    s6UiUsersApiMembership($tenant);

    $this->getJson(
        '/api/saas/quotas/utilizadores'
    )
        ->assertOk()
        ->assertJsonPath('data.limit', null)
        ->assertJsonPath('data.used', 2)
        ->assertJsonPath('data.remaining', null)
        ->assertJsonPath('data.excess', 0)
        ->assertJsonPath('data.can_create', true);
});

test('S6 UI USERS API respeita override comercial', function () {
    $tenant = s6UiUsersApiLogin(
        $this,
        1,
        [
            'saas_overrides' => [
                'limits' => [
                    'utilizadores' => 4,
                ],
            ],
        ]
    );

    s6UiUsersApiMembership($tenant);

    $this->getJson(
        '/api/saas/quotas/utilizadores'
    )
        ->assertOk()
        ->assertJsonPath('data.limit', 4)
        ->assertJsonPath('data.used', 2)
        ->assertJsonPath('data.remaining', 2)
        ->assertJsonPath('data.excess', 0)
        ->assertJsonPath('data.can_create', true);
});

test('S6 UI USERS API rejeita manipulacao de tenant', function () {
    $tenant = s6UiUsersApiLogin($this, 3);

    $other = Tenant::create([
        'nome' => 'Tenant externo S6 UI',
        'slug' => 'tenant-externo-s6-ui',
        'ativo' => true,
    ]);

    s6UiUsersApiMembership($other);

    $url = '/api/saas/quotas/utilizadores';

    $this->getJson(
        $url.'?tenant_id='.$other->id
    )->assertUnprocessable();

    $this->getJson($url)
        ->assertOk()
        ->assertJsonPath(
            'data.tenant_id',
            (string) $tenant->id
        )
        ->assertJsonPath('data.used', 1);
});


/*
|--------------------------------------------------------------------------
| S6.UI.3D.4C - Tenant context and quota permissions
|--------------------------------------------------------------------------
*/

function s6UiContextApiTenant(
    int $limit = 7
): Tenant {
    $plan = SaasPlan::create([
        'codigo' => 's6-ui-context-plan',
        'nome' => 'Plano contexto S6 UI',
        'ativo' => true,
        'limits' => ['utilizadores' => $limit],
        'features' => ['multi_company' => true],
    ]);

    return Tenant::create([
        'nome' => 'Tenant contexto S6 UI',
        'slug' => 'tenant-contexto-s6-ui',
        'ativo' => true,
        'saas_plan_id' => $plan->id,
    ]);
}

function s6UiContextApiAssociate(
    Tenant $tenant,
    string $status = 'ativo',
    bool $admin = true
): void {
    $user = User::query()
        ->where('email', 'quota-s6@frotapro.test')
        ->firstOrFail();

    TenantUser::create([
        'tenant_id' => $tenant->id,
        'user_id' => $user->id,
        'status' => $status,
        'principal' => false,
    ]);

    $role = Role::query()
        ->where(
            'codigo',
            $admin ? 'admin_empresa' : 'funcionario'
        )
        ->firstOrFail();

    UserRole::create([
        'user_id' => $user->id,
        'role_id' => $role->id,
        'tenant_id' => $tenant->id,
    ]);
}

test('S6 UI CONTEXT API alterna entre organizacoes autorizadas', function () {
    $first = s6UiUsersApiLogin($this, 3);
    $second = s6UiContextApiTenant(7);

    s6UiContextApiAssociate($second);
    s6UiUsersApiMembership($second);

    $url = '/api/saas/quotas/utilizadores';

    $this->getJson($url)
        ->assertOk()
        ->assertJsonPath('data.tenant_id', (string) $first->id)
        ->assertJsonPath('data.limit', 3)
        ->assertJsonPath('data.used', 1);

    $this->postJson('/api/tenant-context', [
        'tenant_id' => $second->id,
    ])->assertOk();

    $this->getJson($url)
        ->assertOk()
        ->assertJsonPath('data.tenant_id', (string) $second->id)
        ->assertJsonPath('data.limit', 7)
        ->assertJsonPath('data.used', 2)
        ->assertJsonPath('data.remaining', 5);
});

test('S6 UI CONTEXT API regressa a quota original', function () {
    $first = s6UiUsersApiLogin($this, 2);
    $second = s6UiContextApiTenant(8);

    s6UiContextApiAssociate($second);
    s6UiUsersApiMembership($first);

    $url = '/api/saas/quotas/utilizadores';

    $this->postJson('/api/tenant-context', [
        'tenant_id' => $second->id,
    ])->assertOk();

    $this->getJson($url)
        ->assertOk()
        ->assertJsonPath('data.tenant_id', (string) $second->id)
        ->assertJsonPath('data.limit', 8)
        ->assertJsonPath('data.used', 1)
        ->assertJsonPath('data.can_create', true);

    $this->postJson('/api/tenant-context', [
        'tenant_id' => $first->id,
    ])->assertOk();

    $this->getJson($url)
        ->assertOk()
        ->assertJsonPath('data.tenant_id', (string) $first->id)
        ->assertJsonPath('data.limit', 2)
        ->assertJsonPath('data.used', 2)
        ->assertJsonPath('data.can_create', false);
});

test('S6 UI CONTEXT API rejeita organizacao externa', function () {
    $first = s6UiUsersApiLogin($this, 3);
    $second = s6UiContextApiTenant(7);

    s6UiUsersApiMembership($second);

    $this->postJson('/api/tenant-context', [
        'tenant_id' => $second->id,
    ])->assertForbidden();

    $this->getJson('/api/saas/quotas/utilizadores')
        ->assertOk()
        ->assertJsonPath('data.tenant_id', (string) $first->id)
        ->assertJsonPath('data.limit', 3)
        ->assertJsonPath('data.used', 1);
});

test('S6 UI CONTEXT API rejeita associacao suspensa', function () {
    $first = s6UiUsersApiLogin($this, 3);
    $second = s6UiContextApiTenant(7);

    s6UiContextApiAssociate($second, 'suspenso');

    $this->postJson('/api/tenant-context', [
        'tenant_id' => $second->id,
    ])->assertForbidden();

    $this->getJson('/api/saas/quotas/utilizadores')
        ->assertOk()
        ->assertJsonPath('data.tenant_id', (string) $first->id)
        ->assertJsonPath('data.used', 1);
});

test('S6 UI CONTEXT API perfil administrativo nao transita entre tenants', function () {
    $first = s6UiUsersApiLogin($this, 3);
    $second = s6UiContextApiTenant(7);

    s6UiContextApiAssociate($second, 'ativo', false);

    $url = '/api/saas/quotas/utilizadores';

    $this->getJson($url)
        ->assertOk()
        ->assertJsonPath('data.tenant_id', (string) $first->id);

    $this->postJson('/api/tenant-context', [
        'tenant_id' => $second->id,
    ])->assertOk();

    $response = $this->getJson($url);

    $response->assertForbidden()
        ->assertJsonMissingPath('data.used')
        ->assertJsonMissingPath('data.limit');

    $this->postJson('/api/tenant-context', [
        'tenant_id' => $first->id,
    ])->assertOk();

    $this->getJson($url)
        ->assertOk()
        ->assertJsonPath('data.tenant_id', (string) $first->id);
});

test('S6 UI CONTEXT API permissao delegada nao expoe quota global', function () {
    s6QuotaLogin($this, 'funcionarios', 3);

    $this->getJson('/api/funcionarios')
        ->assertOk();

    $response = $this->getJson(
        '/api/saas/quotas/utilizadores'
    );

    $response->assertForbidden()
        ->assertJsonMissingPath('data.used')
        ->assertJsonMissingPath('data.limit');
});


/*
|--------------------------------------------------------------------------
| S6.UI.FINAL.2 - Super administrator quota integration
|--------------------------------------------------------------------------
*/

function s6FinalSuperAdminLogin($test): Tenant
{
    $tenant = s6QuotaLogin(
        $test,
        'utilizadores',
        3
    );

    $user = User::query()
        ->where('email', 'quota-s6@frotapro.test')
        ->firstOrFail();

    $role = Role::firstOrCreate(
        ['codigo' => 'super_admin'],
        [
            'nome' => 'Superadministrador',
            'sistema' => true,
        ]
    );

    UserRole::create([
        'user_id' => $user->id,
        'role_id' => $role->id,
        'tenant_id' => null,
    ]);

    expect(
        $user->fresh()->isSuperAdmin()
    )->toBeTrue();

    return $tenant;
}

test('S6 FINAL SUPERADMIN consulta os quatro recursos sem associacao direta', function () {
    s6FinalSuperAdminLogin($this);

    $target = s6UiContextApiTenant(7);

    s6UiUsersApiMembership($target);

    $admin = User::query()
        ->where('email', 'quota-s6@frotapro.test')
        ->firstOrFail();

    expect(
        TenantUser::query()
            ->where('tenant_id', $target->id)
            ->where('user_id', $admin->id)
            ->exists()
    )->toBeFalse();

    $this->getJson('/api/tenant-options')
        ->assertOk()
        ->assertJsonFragment([
            'id' => (string) $target->id,
        ]);

    $this->postJson('/api/tenant-context', [
        'tenant_id' => $target->id,
    ])->assertOk()
        ->assertJsonPath(
            'data.id',
            (string) $target->id
        );

    foreach ([
        'empresas',
        'motoristas',
        'veiculos',
        'utilizadores',
    ] as $resource) {
        $this->getJson('/api/saas/quotas/'.$resource)
            ->assertOk()
            ->assertJsonPath(
                'data.tenant_id',
                (string) $target->id
            )
            ->assertJsonPath(
                'data.resource',
                $resource
            );
    }

    $this->getJson('/api/saas/quotas/utilizadores')
        ->assertOk()
        ->assertJsonPath('data.limit', 7)
        ->assertJsonPath('data.used', 1)
        ->assertJsonPath('data.remaining', 6)
        ->assertJsonPath('data.can_create', true);
});

test('S6 FINAL SUPERADMIN nao seleciona organizacao desativada', function () {
    $first = s6FinalSuperAdminLogin($this);

    $target = s6UiContextApiTenant(7);

    $target->update([
        'ativo' => false,
    ]);

    $this->postJson('/api/tenant-context', [
        'tenant_id' => $first->id,
    ])->assertOk();

    $this->getJson('/api/tenant-options')
        ->assertOk()
        ->assertJsonMissing([
            'id' => (string) $target->id,
        ]);

    $this->postJson('/api/tenant-context', [
        'tenant_id' => $target->id,
    ])->assertUnprocessable()
        ->assertJsonValidationErrors('tenant_id');

    $this->getJson('/api/saas/quotas/utilizadores')
        ->assertOk()
        ->assertJsonPath(
            'data.tenant_id',
            (string) $first->id
        )
        ->assertJsonPath('data.limit', 3);
});

test('S6 FINAL SUPERADMIN respeita contexto e rejeita tenant injetado', function () {
    $first = s6FinalSuperAdminLogin($this);

    $target = s6UiContextApiTenant(7);

    $this->postJson('/api/tenant-context', [
        'tenant_id' => $target->id,
    ])->assertOk();

    $url = '/api/saas/quotas/utilizadores';

    $this->getJson(
        $url.'?tenant_id='.$first->id
    )->assertUnprocessable()
        ->assertJsonValidationErrors('tenant_id');

    $this->getJson($url)
        ->assertOk()
        ->assertJsonPath(
            'data.tenant_id',
            (string) $target->id
        )
        ->assertJsonPath('data.limit', 7);

    $this->postJson('/api/tenant-context', [
        'tenant_id' => $first->id,
    ])->assertOk();

    $this->getJson($url)
        ->assertOk()
        ->assertJsonPath(
            'data.tenant_id',
            (string) $first->id
        )
        ->assertJsonPath('data.limit', 3)
        ->assertJsonPath('data.used', 1);
});
