<?php

use App\Models\FinanceiroItem;
use App\Models\FinanceiroRubrica;
use App\Models\FinanceiroSemana;
use App\Models\Motorista;
use App\Models\Permission;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Models\UserPermission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

function fin3Tenant(string $slug): Tenant
{
    return Tenant::create([
        'nome' => 'FIN3 '.$slug,
        'slug' => $slug,
        'ativo' => true,
    ]);
}

function fin3User(Tenant $tenant, string $nivel): User
{
    $user = User::factory()->create([
        'password' => Hash::make('SenhaTeste123!'),
        'ativo' => true,
    ]);

    TenantUser::create([
        'tenant_id' => $tenant->id,
        'user_id' => $user->id,
        'status' => 'ativo',
        'principal' => true,
    ]);

    if ($nivel !== 'nenhum') {
        $permissao = Permission::firstOrCreate(
            ['codigo' => 'financeiro'],
            [
                'modulo' => 'financeiro',
                'nome' => 'Financeiro',
            ]
        );

        UserPermission::create([
            'user_id' => $user->id,
            'tenant_id' => $tenant->id,
            'permission_id' => $permissao->id,
            'nivel' => $nivel,
        ]);
    }

    return $user;
}

function fin3Login($test, User $user): void
{
    $test->postJson('/login', [
        'email' => $user->email,
        'password' => 'SenhaTeste123!',
    ])->assertOk();
}

function fin3Headers(): array
{
    return [
        'Origin' => 'http://localhost:8000',
        'Referer' => 'http://localhost:8000/',
        'Accept' => 'application/json',
    ];
}

function fin3Motorista(Tenant $tenant): Motorista
{
    $motorista = new Motorista([
        'nome_completo' => 'Motorista Financeiro',
        'nif' => '123456789',
        'email' => 'motorista@fin3.test',
    ]);

    $motorista->tenant_id = $tenant->id;
    $motorista->save();

    return $motorista;
}

function fin3Preparar($test, Tenant $tenant): array
{
    $semana = $test
        ->withHeaders(fin3Headers())
        ->postJson(
            '/api/financeiro/semanas',
            ['data' => '2026-11-22']
        )
        ->assertCreated()
        ->json('data.id');

    $test
        ->withHeaders(fin3Headers())
        ->postJson(
            '/api/financeiro/rubricas/inicializar',
            []
        )
        ->assertOk();

    $uber = FinanceiroRubrica::query()
        ->where('tenant_id', $tenant->id)
        ->where('codigo', 'uber')
        ->firstOrFail();

    $comissao = FinanceiroRubrica::query()
        ->where('tenant_id', $tenant->id)
        ->where('codigo', 'comissao')
        ->firstOrFail();

    return [
        'semana' => $semana,
        'motorista' => fin3Motorista($tenant),
        'uber' => $uber,
        'comissao' => $comissao,
    ];
}

function fin3Payload(array $f, array $extra = []): array
{
    return array_merge([
        'motorista_id' => $f['motorista']->id,
        'rubrica_id' => $f['uber']->id,
        'valor' => '100.00',
        'descricao' => 'Viagens da Uber',
        'data_referencia' => '2026-11-20',
    ], $extra);
}

test('fin3 exige autenticacao', function (): void {
    $this->withHeaders(fin3Headers())
        ->getJson('/api/financeiro/semanas?ano=2026')
        ->assertUnauthorized();
});

test('fin3 exige permissao financeira', function (): void {
    $tenant = fin3Tenant('permissoes');
    fin3Login($this, fin3User($tenant, 'nenhum'));

    $this->withHeaders(fin3Headers())
        ->getJson('/api/financeiro/semanas?ano=2026')
        ->assertForbidden();

    $this->withHeaders(fin3Headers())
        ->postJson(
            '/api/financeiro/semanas',
            ['data' => '2026-11-22']
        )
        ->assertForbidden();
});

test('fin3 visualizar nao permite escrever', function (): void {
    $tenant = fin3Tenant('leitura');

    fin3Login(
        $this,
        fin3User($tenant, 'visualizar')
    );

    $this->withHeaders(fin3Headers())
        ->getJson('/api/financeiro/semanas?ano=2026')
        ->assertOk();

    $this->withHeaders(fin3Headers())
        ->postJson(
            '/api/financeiro/rubricas/inicializar',
            []
        )
        ->assertForbidden();
});

test('fin3 inicializacao de semanas e rubricas e idempotente', function (): void {
    $tenant = fin3Tenant('inicializar');
    fin3Login($this, fin3User($tenant, 'configurar'));

    $primeira = $this->withHeaders(fin3Headers())
        ->postJson(
            '/api/financeiro/semanas',
            ['data' => '2026-11-22']
        )
        ->assertCreated()
        ->json('data.id');

    $segunda = $this->withHeaders(fin3Headers())
        ->postJson(
            '/api/financeiro/semanas',
            ['data' => '2026-11-20']
        )
        ->assertCreated()
        ->json('data.id');

    expect($segunda)->toBe($primeira);
    expect(FinanceiroSemana::count())->toBe(1);

    $criadas = $this->withHeaders(fin3Headers())
        ->postJson(
            '/api/financeiro/rubricas/inicializar',
            []
        )
        ->assertOk()
        ->json('criadas');

    expect($criadas)->toBeGreaterThan(10);

    $this->withHeaders(fin3Headers())
        ->postJson(
            '/api/financeiro/rubricas/inicializar',
            []
        )
        ->assertOk()
        ->assertJsonPath('criadas', 0);

    expect(FinanceiroRubrica::count())->toBe($criadas);
});

test('fin3 permite rubricas personalizadas', function (): void {
    $tenant = fin3Tenant('rubricas');
    fin3Login($this, fin3User($tenant, 'configurar'));

    $dados = [
        'codigo' => 'lavagens',
        'nome' => 'Lavagens',
        'natureza' => 'desconto',
    ];

    $this->withHeaders(fin3Headers())
        ->postJson('/api/financeiro/rubricas', $dados)
        ->assertCreated();

    $this->withHeaders(fin3Headers())
        ->postJson('/api/financeiro/rubricas', $dados)
        ->assertUnprocessable();
});

test('fin3 calcula creditos descontos e saldo corretamente', function (): void {
    $tenant = fin3Tenant('totais');
    fin3Login($this, fin3User($tenant, 'configurar'));

    $f = fin3Preparar($this, $tenant);

    $url = '/api/financeiro/semanas/'
        .$f['semana'].'/itens';

    $this->withHeaders(fin3Headers())
        ->postJson(
            $url,
            fin3Payload($f, ['valor' => '123.45'])
        )
        ->assertCreated();

    $this->withHeaders(fin3Headers())
        ->postJson(
            $url,
            fin3Payload($f, [
                'rubrica_id' => $f['comissao']->id,
                'valor' => '23.46',
                'descricao' => 'Comissao semanal',
            ])
        )
        ->assertCreated();

    $this->withHeaders(fin3Headers())
        ->getJson(
            '/api/financeiro/semanas/'
            .$f['semana'].'/resumo'
        )
        ->assertOk()
        ->assertJsonPath('totais.creditos', '123.45')
        ->assertJsonPath('totais.descontos', '23.46')
        ->assertJsonPath('totais.saldo', '99.99')
        ->assertJsonPath('provisorio', true);

    expect(FinanceiroItem::count())->toBe(2);

    expect(
        DB::table('financeiro_item_eventos')->count()
    )->toBe(2);
});

test('fin3 impede dados de outro tenant e campos proibidos', function (): void {
    $a = fin3Tenant('tenant-a');
    $b = fin3Tenant('tenant-b');

    fin3Login($this, fin3User($a, 'configurar'));

    $f = fin3Preparar($this, $a);
    $outro = fin3Motorista($b);

    $url = '/api/financeiro/semanas/'
        .$f['semana'].'/itens';

    $this->withHeaders(fin3Headers())
        ->postJson(
            $url,
            fin3Payload($f, [
                'motorista_id' => $outro->id,
            ])
        )
        ->assertNotFound();

    $this->withHeaders(fin3Headers())
        ->postJson(
            $url,
            fin3Payload($f, [
                'tenant_id' => $b->id,
            ])
        )
        ->assertUnprocessable();

    $this->withHeaders(fin3Headers())
        ->postJson(
            $url,
            fin3Payload($f, [
                'origem_tipo' => 'integracao',
            ])
        )
        ->assertUnprocessable();

    expect(FinanceiroItem::count())->toBe(0);
});

test('fin3 valida montantes e datas da semana', function (): void {
    $tenant = fin3Tenant('validacao');
    fin3Login($this, fin3User($tenant, 'configurar'));

    $f = fin3Preparar($this, $tenant);

    $url = '/api/financeiro/semanas/'
        .$f['semana'].'/itens';

    $this->withHeaders(fin3Headers())
        ->postJson(
            $url,
            fin3Payload($f, [
                'data_referencia' => '2026-11-23',
            ])
        )
        ->assertUnprocessable();

    foreach ([
        '0',
        '-1.00',
        '12.345',
        '1,00',
    ] as $valor) {
        $this->withHeaders(fin3Headers())
            ->postJson(
                $url,
                fin3Payload($f, [
                    'valor' => $valor,
                ])
            )
            ->assertUnprocessable();
    }

    expect(FinanceiroItem::count())->toBe(0);
});

test('fin3 impede duplicacao de pedido idempotente', function (): void {
    $tenant = fin3Tenant('idempotencia');
    fin3Login($this, fin3User($tenant, 'configurar'));

    $f = fin3Preparar($this, $tenant);

    $url = '/api/financeiro/semanas/'
        .$f['semana'].'/itens';

    $dados = fin3Payload($f, [
        'chave_idempotencia' => 'fin3-pedido-001',
    ]);

    $this->withHeaders(fin3Headers())
        ->postJson($url, $dados)
        ->assertCreated();

    $this->withHeaders(fin3Headers())
        ->postJson($url, $dados)
        ->assertOk();

    $this->withHeaders(fin3Headers())
        ->postJson(
            $url,
            array_merge($dados, [
                'valor' => '101.00',
            ])
        )
        ->assertUnprocessable();

    expect(FinanceiroItem::count())->toBe(1);

    expect(
        DB::table('financeiro_item_eventos')->count()
    )->toBe(1);
});

test('fin3 corrige item manual e regista auditoria', function (): void {
    $tenant = fin3Tenant('correcao');
    fin3Login($this, fin3User($tenant, 'configurar'));

    $f = fin3Preparar($this, $tenant);

    $id = $this->withHeaders(fin3Headers())
        ->postJson(
            '/api/financeiro/semanas/'
            .$f['semana'].'/itens',
            fin3Payload($f)
        )
        ->assertCreated()
        ->json('data.id');

    $this->withHeaders(fin3Headers())
        ->patchJson(
            '/api/financeiro/itens/'.$id,
            [
                'valor' => '95.25',
                'descricao' => 'Valor corrigido',
            ]
        )
        ->assertOk()
        ->assertJsonPath('data.valor', '95.25');

    $this->withHeaders(fin3Headers())
        ->patchJson(
            '/api/financeiro/itens/'.$id,
            ['estado' => 'validado']
        )
        ->assertUnprocessable();

    expect(
        DB::table('financeiro_item_eventos')
            ->where('item_id', $id)
            ->count()
    )->toBe(2);
});

test('fin3 bloqueia escrita quando semana esta fechada', function (): void {
    $tenant = fin3Tenant('fechada');
    fin3Login($this, fin3User($tenant, 'configurar'));

    $f = fin3Preparar($this, $tenant);

    $url = '/api/financeiro/semanas/'
        .$f['semana'].'/itens';

    $id = $this->withHeaders(fin3Headers())
        ->postJson(
            $url,
            fin3Payload($f)
        )
        ->assertCreated()
        ->json('data.id');

    $semana = FinanceiroSemana::findOrFail(
        $f['semana']
    );

    $semana->estado = 'fechada';
    $semana->save();

    $this->withHeaders(fin3Headers())
        ->postJson(
            $url,
            fin3Payload($f)
        )
        ->assertUnprocessable();

    $this->withHeaders(fin3Headers())
        ->patchJson(
            '/api/financeiro/itens/'.$id,
            ['valor' => '80.00']
        )
        ->assertUnprocessable();
});