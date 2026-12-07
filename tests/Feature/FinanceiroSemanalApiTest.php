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

/*
|--------------------------------------------------------------------------
| FIN.5B.1 - Informacoes opcionais e prestacoes
|--------------------------------------------------------------------------
*/

test('fin5 aceita creditos e descontos sem descricao nem detalhes', function (): void {
    $tenant = fin3Tenant('fin5-simples');

    fin3Login($this, fin3User($tenant, 'configurar'));

    $f = fin3Preparar($this, $tenant);
    $url = '/api/financeiro/semanas/'.$f['semana'].'/itens';

    foreach ([$f['uber'], $f['comissao']] as $rubrica) {

        $dados = fin3Payload($f, [
            'rubrica_id' => $rubrica->id,
            'valor' => '50.00',
        ]);

        unset($dados['descricao']);

        $this->withHeaders(fin3Headers())
            ->postJson($url, $dados)
            ->assertCreated()
            ->assertJsonPath('data.descricao', '')
            ->assertJsonPath('data.detalhes', null)
            ->assertJsonPath('data.valor', '50.00');
    }

    expect(FinanceiroItem::count())->toBe(2);

    $this->withHeaders(fin3Headers())
        ->getJson('/api/financeiro/semanas/'.$f['semana'].'/resumo')
        ->assertOk()
        ->assertJsonPath('totais.creditos', '50.00')
        ->assertJsonPath('totais.descontos', '50.00')
        ->assertJsonPath('totais.saldo', '0.00');
});

test('fin5 guarda prestacao e detalhes sem duplicar movimentos', function (): void {
    $tenant = fin3Tenant('fin5-prestacao');

    fin3Login($this, fin3User($tenant, 'configurar'));

    $f = fin3Preparar($this, $tenant);

    $url = '/api/financeiro/semanas/'.$f['semana'].'/itens';

    $dados = fin3Payload($f, [
        'rubrica_id' => $f['comissao']->id,
        'valor' => '50.00',
        'descricao' => 'Reparacao de viatura',
        'chave_idempotencia' => 'fin5-prestacao-001',
        'detalhes' => [
            'observacoes' => 'Desconto semanal acordado',
            'referencia_documental' => 'FT 2026/145',
            'prestacao' => [
                'numero' => 1,
                'quantidade' => 10,
                'valor_total' => '500',
            ],
        ],
    ]);

    $id = $this->withHeaders(fin3Headers())
        ->postJson($url, $dados)
        ->assertCreated()
        ->assertJsonPath('data.detalhes.prestacao.numero', 1)
        ->assertJsonPath('data.detalhes.prestacao.quantidade', 10)
        ->assertJsonPath('data.detalhes.prestacao.valor_total', '500.00')
        ->assertJsonPath('data.detalhes.referencia_documental', 'FT 2026/145')
        ->json('data.id');

    $this->withHeaders(fin3Headers())
        ->postJson($url, $dados)
        ->assertOk()
        ->assertJsonPath('data.id', $id);

    $dados['detalhes']['prestacao']['numero'] = 2;

    $this->withHeaders(fin3Headers())
        ->postJson($url, $dados)
        ->assertUnprocessable();

    expect(FinanceiroItem::count())->toBe(1);

    $this->withHeaders(fin3Headers())
        ->getJson('/api/financeiro/semanas/'.$f['semana'].'/itens')
        ->assertOk()
        ->assertJsonPath(
            'apuramentos.0.itens.0.detalhes.prestacao.valor_total',
            '500.00'
        );

    expect(
        DB::table('financeiro_item_eventos')
            ->where('item_id', $id)->count()
    )->toBe(1);

    // Nenhuma prestacao futura foi gerada.
});

test('fin5 rejeita prestacoes invalidas e campos nao autorizados', function (): void {
    $tenant = fin3Tenant('fin5-invalido');

    fin3Login($this, fin3User($tenant, 'configurar'));

    $f = fin3Preparar($this, $tenant);
    $url = '/api/financeiro/semanas/'.$f['semana'].'/itens';

    foreach ([
        ['prestacao' => ['numero' => 1]],
        ['prestacao' => [
            'numero' => 11,
            'quantidade' => 10,
            'valor_total' => '500.00',
        ]],
        ['prestacao' => [
            'numero' => 1,
            'quantidade' => 10,
            'valor_total' => '20.00',
        ]],
        ['prestacao' => [
            'numero' => 0,
            'quantidade' => 10,
            'valor_total' => '500.00',
        ]],
        ['tenant_id' => $tenant->id],
        ['estado' => 'validado'],
    ] as $detalhes) {

        $this->withHeaders(fin3Headers())
            ->postJson($url, fin3Payload($f, [
                'valor' => '50.00',
                'detalhes' => $detalhes,
            ]))
            ->assertUnprocessable();
    }

    expect(FinanceiroItem::count())->toBe(0);
});

test('fin5 corrige e remove detalhes opcionais com auditoria', function (): void {
    $tenant = fin3Tenant('fin5-corrigir');

    fin3Login($this, fin3User($tenant, 'configurar'));

    $f = fin3Preparar($this, $tenant);

    $id = $this->withHeaders(fin3Headers())
        ->postJson(
            '/api/financeiro/semanas/'.$f['semana'].'/itens',
            fin3Payload($f, [
                'valor' => '50.00',
                'detalhes' => [
                    'prestacao' => [
                        'numero' => 1,
                        'quantidade' => 10,
                        'valor_total' => '500.00',
                    ],
                ],
            ])
        )
        ->assertCreated()
        ->json('data.id');

    $url = '/api/financeiro/itens/'.$id;

    $this->withHeaders(fin3Headers())
        ->patchJson($url, ['valor' => '60.00'])
        ->assertOk()
        ->assertJsonPath('data.detalhes.prestacao.numero', 1);

    $this->withHeaders(fin3Headers())
        ->patchJson($url, ['valor' => '501.00'])
        ->assertUnprocessable();

    $this->withHeaders(fin3Headers())
        ->patchJson($url, [
            'descricao' => null,
            'detalhes' => null,
        ])
        ->assertOk()
        ->assertJsonPath('data.descricao', '')
        ->assertJsonPath('data.detalhes', null)
        ->assertJsonPath('data.valor', '60.00');

    $eventos = DB::table('financeiro_item_eventos')
        ->where('item_id', $id);

    expect($eventos->count())->toBe(3);

    $evento = DB::table('financeiro_item_eventos')
        ->where('item_id', $id)
        ->where('acao', 'corrigido')
        ->get()
        ->first(function ($evento) {
            $depois = json_decode($evento->dados_depois, true);
            return array_key_exists('detalhes', $depois)
                && $depois['detalhes'] === null;
        });

    expect($evento)->not->toBeNull();

    $antes = json_decode($evento->dados_antes, true);
    $detalhesAntes = json_decode($antes['detalhes'], true);

    expect($detalhesAntes['prestacao']['quantidade'])->toBe(10);
});

test('fin5 preserva detalhes em semanas fechadas e impede alteracoes', function (): void {
    $tenant = fin3Tenant('fin5-fechada');

    fin3Login($this, fin3User($tenant, 'configurar'));

    $f = fin3Preparar($this, $tenant);

    $url = '/api/financeiro/semanas/'.$f['semana'].'/itens';

    $id = $this->withHeaders(fin3Headers())
        ->postJson($url, fin3Payload($f, [
            'detalhes' => [
                'observacoes' => 'Registo original',
            ],
        ]))
        ->assertCreated()
        ->json('data.id');

    $semana = FinanceiroSemana::findOrFail($f['semana']);
    $semana->estado = 'fechada';
    $semana->save();

    $this->withHeaders(fin3Headers())
        ->patchJson('/api/financeiro/itens/'.$id, [
            'detalhes' => [
                'observacoes' => 'Alteracao indevida',
            ],
        ])
        ->assertUnprocessable();

    $this->withHeaders(fin3Headers())
        ->getJson($url)
        ->assertOk()
        ->assertJsonPath(
            'apuramentos.0.itens.0.detalhes.observacoes',
            'Registo original'
        );

    expect(FinanceiroItem::count())->toBe(1);
});

test('fin54 inicia conferencia bloqueia criacao e permite correcao e devolucao', function (): void {
    $tenant = fin3Tenant('fin54-ciclo');
    $user = fin3User($tenant, 'configurar');

    fin3Login($this, $user);

    $f = fin3Preparar($this, $tenant);
    $url = '/api/financeiro/semanas/'.$f['semana'];

    $id = $this->withHeaders(fin3Headers())
        ->postJson($url.'/itens', fin3Payload($f))
        ->assertCreated()
        ->json('data.id');

    $this->withHeaders(fin3Headers())
        ->postJson($url.'/conferencia', ['acao' => 'iniciar'])
        ->assertOk()
        ->assertJsonPath('data.estado', 'em_conferencia');

    $this->withHeaders(fin3Headers())
        ->postJson($url.'/itens', fin3Payload($f))
        ->assertUnprocessable();

    $this->withHeaders(fin3Headers())
        ->patchJson('/api/financeiro/itens/'.$id, [
            'valor' => '105.50',
        ])
        ->assertOk()
        ->assertJsonPath('data.valor', '105.50');

    $this->withHeaders(fin3Headers())
        ->postJson($url.'/conferencia', ['acao' => 'iniciar'])
        ->assertUnprocessable();

    $this->withHeaders(fin3Headers())
        ->postJson($url.'/conferencia', ['acao' => 'devolver'])
        ->assertUnprocessable();

    $this->withHeaders(fin3Headers())
        ->postJson($url.'/conferencia', [
            'acao' => 'devolver',
            'motivo' => 'Falta um movimento',
        ])
        ->assertOk()
        ->assertJsonPath('data.estado', 'aberta');

    $historico = $this->withHeaders(fin3Headers())
        ->getJson($url.'/historico')
        ->assertOk()
        ->assertJsonCount(2, 'data')
        ->json('data');

    $devolucao = collect($historico)->firstWhere(
        'acao', 'devolvida_edicao'
    );

    expect($devolucao['motivo'])->toBe('Falta um movimento');
    expect($devolucao['user_id'])->toBe($user->id);
    expect(FinanceiroItem::count())->toBe(1);

    $this->withHeaders(fin3Headers())
        ->postJson($url.'/itens', fin3Payload($f))
        ->assertCreated();
});

test('fin54 anula movimento sem eliminar dados e atualiza resumo', function (): void {
    $tenant = fin3Tenant('fin54-anulacao');

    fin3Login($this, fin3User($tenant, 'configurar'));

    $f = fin3Preparar($this, $tenant);
    $url = '/api/financeiro/semanas/'.$f['semana'];

    $id = $this->withHeaders(fin3Headers())
        ->postJson($url.'/itens', fin3Payload($f, [
            'valor' => '50.00',
            'detalhes' => [
                'observacoes' => 'Movimento de teste',
            ],
        ]))
        ->assertCreated()
        ->json('data.id');

    $this->withHeaders(fin3Headers())
        ->postJson($url.'/conferencia', ['acao' => 'iniciar'])
        ->assertOk();

    $anular = '/api/financeiro/itens/'.$id.'/anular';

    $this->withHeaders(fin3Headers())
        ->postJson($anular, [])
        ->assertUnprocessable();

    $this->withHeaders(fin3Headers())
        ->postJson($anular, ['motivo' => 'Registo duplicado'])
        ->assertOk()
        ->assertJsonPath('data.estado', 'anulado')
        ->assertJsonPath('data.valor', '50.00')
        ->assertJsonPath('data.detalhes.observacoes', 'Movimento de teste');

    $this->withHeaders(fin3Headers())
        ->getJson($url.'/resumo')
        ->assertOk()
        ->assertJsonPath('totais.creditos', '0.00')
        ->assertJsonPath('totais.saldo', '0.00');

    $this->withHeaders(fin3Headers())
        ->postJson($anular, ['motivo' => 'Outra tentativa'])
        ->assertUnprocessable();

    $this->withHeaders(fin3Headers())
        ->patchJson('/api/financeiro/itens/'.$id, [
            'valor' => '75.00',
        ])
        ->assertUnprocessable();

    expect(FinanceiroItem::count())->toBe(1);

    $evento = DB::table('financeiro_item_eventos')
        ->where('item_id', $id)
        ->where('acao', 'anulado')
        ->sole();

    $dados = json_decode($evento->dados_depois, true);

    expect($dados['motivo_anulacao'])->toBe('Registo duplicado');
});

test('fin54 impede alteracoes em semanas validadas e fechadas', function (): void {
    $tenant = fin3Tenant('fin54-fecho');

    fin3Login($this, fin3User($tenant, 'configurar'));

    $f = fin3Preparar($this, $tenant);
    $url = '/api/financeiro/semanas/'.$f['semana'];

    $id = $this->withHeaders(fin3Headers())
        ->postJson($url.'/itens', fin3Payload($f))
        ->assertCreated()
        ->json('data.id');

    $semana = FinanceiroSemana::findOrFail($f['semana']);

    foreach (['validada', 'fechada'] as $estado) {
        $semana->estado = $estado;
        $semana->save();

        foreach (['iniciar', 'devolver'] as $acao) {
            $this->withHeaders(fin3Headers())
                ->postJson($url.'/conferencia', [
                    'acao' => $acao,
                    'motivo' => 'Teste de bloqueio',
                ])
                ->assertUnprocessable();
        }

        $this->withHeaders(fin3Headers())
            ->postJson('/api/financeiro/itens/'.$id.'/anular', [
                'motivo' => 'Tentativa indevida',
            ])
            ->assertUnprocessable();
    }

    expect(DB::table('financeiro_semana_eventos')->count())->toBe(0);
});

test('fin54 preserva isolamento entre tenants', function (): void {
    $a = fin3Tenant('fin54-tenant-a');
    $b = fin3Tenant('fin54-tenant-b');

    fin3Login($this, fin3User($a, 'configurar'));

    $f = fin3Preparar($this, $a);
    $url = '/api/financeiro/semanas/'.$f['semana'];

    $id = $this->withHeaders(fin3Headers())
        ->postJson($url.'/itens', fin3Payload($f))
        ->assertCreated()
        ->json('data.id');

    $this->withHeaders(fin3Headers())
        ->postJson($url.'/conferencia', ['acao' => 'iniciar'])
        ->assertOk();

    // Reiniciar a sessao e o guard antes do segundo login.
    // O middleware auth:sanctum pode ter alterado o guard default.
    $this->flushSession();

    $auth = $this->app['auth'];

    $auth->forgetGuards();
    $auth->shouldUse('web');

    $this->assertGuest('web');

    $userB = fin3User($b, 'configurar');

    fin3Login($this, $userB);

    $this->assertAuthenticatedAs($userB, 'web');

    // Controlo positivo: o segundo utilizador consegue
    // operar sobre uma semana do seu proprio tenant.
    $semanaB = $this->withHeaders(fin3Headers())
        ->postJson('/api/financeiro/semanas', [
            'data' => '2026-11-29',
        ])
        ->assertCreated()
        ->json('data.id');

    expect(
        FinanceiroSemana::findOrFail($semanaB)->tenant_id
    )->toBe($b->id);

    $this->withHeaders(fin3Headers())
        ->getJson('/api/financeiro/semanas/'.$semanaB.'/historico')
        ->assertOk()
        ->assertJsonCount(0, 'data');

    $this->withHeaders(fin3Headers())
        ->getJson($url.'/historico')
        ->assertNotFound();

    $this->withHeaders(fin3Headers())
        ->postJson($url.'/conferencia', [
            'acao' => 'devolver',
            'motivo' => 'Outro tenant',
        ])
        ->assertNotFound();

    $this->withHeaders(fin3Headers())
        ->postJson('/api/financeiro/itens/'.$id.'/anular', [
            'motivo' => 'Outro tenant',
        ])
        ->assertNotFound();

    expect(FinanceiroItem::findOrFail($id)->estado)->toBe('pendente');

    expect(
        FinanceiroSemana::findOrFail($f['semana'])->estado
    )->toBe('em_conferencia');

    expect(
        DB::table('financeiro_semana_eventos')
            ->where('tenant_id', $a->id)
            ->where('semana_id', $f['semana'])
            ->count()
    )->toBe(1);

    expect(
        DB::table('financeiro_semana_eventos')
            ->where('tenant_id', $b->id)
            ->count()
    )->toBe(0);
});

test('fin54 exige permissao de configuracao nas novas operacoes', function (): void {
    $tenant = fin3Tenant('fin54-permissao');

    fin3Login($this, fin3User($tenant, 'visualizar'));

    $id = (string) \Illuminate\Support\Str::uuid();

    $this->withHeaders(fin3Headers())
        ->postJson('/api/financeiro/semanas/'.$id.'/conferencia', [
            'acao' => 'iniciar',
        ])
        ->assertForbidden();

    $this->withHeaders(fin3Headers())
        ->postJson('/api/financeiro/itens/'.$id.'/anular', [
            'motivo' => 'Tentativa indevida',
        ])
        ->assertForbidden();
});

function fin55Preparar($test, string $slug): array
{
    $tenant = fin3Tenant($slug);
    $user = fin3User($tenant, 'configurar');

    fin3Login($test, $user);

    $f = fin3Preparar($test, $tenant);

    return [
        $tenant,
        $user,
        $f,
        '/api/financeiro/semanas/'.$f['semana'],
    ];
}

test('fin55 valida semana e persiste totais exatos por motorista', function (): void {
    [$tenant, $user, $f, $url] = fin55Preparar(
        $this,
        'fin55-totais'
    );

    $credit = $this->withHeaders(fin3Headers())
        ->postJson($url.'/itens', fin3Payload($f, [
            'valor' => '100.01',
        ]))
        ->assertCreated()
        ->json('data.id');

    $discount = $this->withHeaders(fin3Headers())
        ->postJson($url.'/itens', fin3Payload($f, [
            'rubrica_id' => $f['comissao']->id,
            'valor' => '150.02',
        ]))
        ->assertCreated()
        ->json('data.id');

    $motoristaB = $f['motorista']->replicate();
    $motoristaB->nif = '987654321';
    $motoristaB->email = 'motorista-b@fin55.test';
    $motoristaB->save();

    $segundo = $this->withHeaders(fin3Headers())
        ->postJson($url.'/itens', fin3Payload($f, [
            'motorista_id' => $motoristaB->id,
            'valor' => '25.50',
        ]))
        ->assertCreated()
        ->json('data.id');

    $anulado = $this->withHeaders(fin3Headers())
        ->postJson($url.'/itens', fin3Payload($f, [
            'valor' => '999.99',
        ]))
        ->assertCreated()
        ->json('data.id');

    $this->withHeaders(fin3Headers())
        ->postJson('/api/financeiro/itens/'.$anulado.'/anular', [
            'motivo' => 'Registo duplicado',
        ])
        ->assertOk();

    $this->withHeaders(fin3Headers())
        ->postJson($url.'/conferencia', [
            'acao' => 'iniciar',
        ])
        ->assertOk();

    $this->withHeaders(fin3Headers())
        ->getJson($url.'/resumo')
        ->assertOk()
        ->assertJsonPath('provisorio', true);

    // Impedir totais fornecidos pelo cliente.
    $this->withHeaders(fin3Headers())
        ->postJson($url.'/conferencia', [
            'acao' => 'validar',
            'saldo' => '999999.00',
        ])
        ->assertUnprocessable();

    $this->withHeaders(fin3Headers())
        ->postJson($url.'/conferencia', [
            'acao' => 'validar',
        ])
        ->assertOk()
        ->assertJsonPath('data.estado', 'validada');

    $semana = FinanceiroSemana::findOrFail($f['semana']);

    expect($semana->validada_em)->not->toBeNull();

    $a = \App\Models\FinanceiroApuramento::query()
        ->where('semana_id', $semana->id)
        ->where('motorista_id', $f['motorista']->id)
        ->sole();

    $b = \App\Models\FinanceiroApuramento::query()
        ->where('semana_id', $semana->id)
        ->where('motorista_id', $motoristaB->id)
        ->sole();

    expect($a->estado)->toBe('validado');
    expect($a->total_creditos)->toBe('100.01');
    expect($a->total_descontos)->toBe('150.02');
    expect($a->saldo_liquido)->toBe('-50.01');
    expect($a->validado_em)->not->toBeNull();

    expect($b->estado)->toBe('validado');
    expect($b->saldo_liquido)->toBe('25.50');

    foreach ([$credit, $discount, $segundo] as $id) {
        $item = FinanceiroItem::findOrFail($id);

        expect($item->estado)->toBe('validado');
        expect($item->validado_por)->toBe($user->id);
        expect($item->validado_em)->not->toBeNull();
    }

    expect(
        FinanceiroItem::findOrFail($anulado)->estado
    )->toBe('anulado');

    $this->withHeaders(fin3Headers())
        ->getJson($url.'/resumo')
        ->assertOk()
        ->assertJsonPath('provisorio', false)
        ->assertJsonPath('totais.creditos', '125.51')
        ->assertJsonPath('totais.descontos', '150.02')
        ->assertJsonPath('totais.saldo', '-24.51')
        ->assertJsonCount(2, 'motoristas');

    $this->withHeaders(fin3Headers())
        ->postJson($url.'/conferencia', [
            'acao' => 'validar',
        ])
        ->assertUnprocessable();

    $this->withHeaders(fin3Headers())
        ->postJson($url.'/itens', fin3Payload($f))
        ->assertUnprocessable();

    $this->withHeaders(fin3Headers())
        ->patchJson('/api/financeiro/itens/'.$credit, [
            'valor' => '1.00',
        ])
        ->assertUnprocessable();

    $this->withHeaders(fin3Headers())
        ->postJson('/api/financeiro/itens/'.$credit.'/anular', [
            'motivo' => 'Teste de bloqueio',
        ])
        ->assertUnprocessable();

    $evento = DB::table('financeiro_semana_eventos')
        ->where('semana_id', $semana->id)
        ->where('acao', 'semana_validada')
        ->sole();

    expect($evento->estado_anterior)->toBe('em_conferencia');
    expect($evento->estado_novo)->toBe('validada');
    expect($evento->user_id)->toBe($user->id);

    expect(
        DB::table('financeiro_item_eventos')
            ->where('tenant_id', $tenant->id)
            ->where('acao', 'validado')
            ->count()
    )->toBe(3);

    expect(
        FinanceiroItem::where('tenant_id', $tenant->id)->count()
    )->toBe(4);

    // Demonstrar que o resumo consolidado consulta os totais
    // persistidos, e nao recalcula a partir dos movimentos.
    // Alteracao artificial exclusivamente em SQLite de teste.
    DB::table('financeiro_itens')
        ->where('id', $credit)
        ->update(['valor' => '1.00']);

    $this->withHeaders(fin3Headers())
        ->getJson($url.'/resumo')
        ->assertOk()
        ->assertJsonPath('totais.creditos', '125.51')
        ->assertJsonPath('totais.saldo', '-24.51');
});

test('fin55 rejeita validacao direta e semana sem apuramentos', function (): void {
    [$tenant, $user, $f, $url] = fin55Preparar(
        $this,
        'fin55-vazia'
    );

    $this->withHeaders(fin3Headers())
        ->postJson($url.'/conferencia', [
            'acao' => 'validar',
        ])
        ->assertUnprocessable();

    $this->withHeaders(fin3Headers())
        ->postJson($url.'/conferencia', [
            'acao' => 'iniciar',
        ])
        ->assertOk();

    $this->withHeaders(fin3Headers())
        ->postJson($url.'/conferencia', [
            'acao' => 'validar',
        ])
        ->assertUnprocessable();

    $semana = FinanceiroSemana::findOrFail($f['semana']);

    expect($semana->estado)->toBe('em_conferencia');
    expect($semana->validada_em)->toBeNull();

    expect(
        DB::table('financeiro_semana_eventos')
            ->where('semana_id', $semana->id)
            ->where('acao', 'semana_validada')
            ->count()
    )->toBe(0);
});

test('fin55 protege limite decimal e reverte validacao excessiva', function (): void {
    [$tenant, $user, $f, $url] = fin55Preparar(
        $this,
        'fin55-overflow'
    );

    foreach (range(1, 2) as $n) {
        $this->withHeaders(fin3Headers())
            ->postJson($url.'/itens', fin3Payload($f, [
                'valor' => '6000000000000.00',
            ]))
            ->assertCreated();
    }

    $this->withHeaders(fin3Headers())
        ->postJson($url.'/conferencia', [
            'acao' => 'iniciar',
        ])
        ->assertOk();

    $this->withHeaders(fin3Headers())
        ->postJson($url.'/conferencia', [
            'acao' => 'validar',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('valor');

    expect(
        FinanceiroSemana::findOrFail($f['semana'])->estado
    )->toBe('em_conferencia');

    expect(
        FinanceiroItem::where('tenant_id', $tenant->id)
            ->where('estado', 'pendente')
            ->count()
    )->toBe(2);

    $apuramento = \App\Models\FinanceiroApuramento::query()
        ->where('semana_id', $f['semana'])
        ->sole();

    expect($apuramento->estado)->toBe('aberto');
    expect($apuramento->total_creditos)->toBeNull();
    expect($apuramento->saldo_liquido)->toBeNull();

    expect(
        DB::table('financeiro_item_eventos')
            ->where('tenant_id', $tenant->id)
            ->where('acao', 'validado')
            ->count()
    )->toBe(0);
});

test('fin55 rejeita movimento com estado incompatível', function (): void {
    [$tenant, $user, $f, $url] = fin55Preparar(
        $this,
        'fin55-estado'
    );

    $id = $this->withHeaders(fin3Headers())
        ->postJson($url.'/itens', fin3Payload($f))
        ->assertCreated()
        ->json('data.id');

    $item = FinanceiroItem::findOrFail($id);
    $item->estado = 'rejeitado';
    $item->save();

    $this->withHeaders(fin3Headers())
        ->postJson($url.'/conferencia', [
            'acao' => 'iniciar',
        ])
        ->assertOk();

    $this->withHeaders(fin3Headers())
        ->postJson($url.'/conferencia', [
            'acao' => 'validar',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('item');

    expect(
        FinanceiroSemana::findOrFail($f['semana'])->estado
    )->toBe('em_conferencia');

    expect(
        FinanceiroItem::findOrFail($id)->estado
    )->toBe('rejeitado');
});

test('fin55 validar exige permissao financeira de configuracao', function (): void {
    $tenant = fin3Tenant('fin55-permissoes');

    fin3Login(
        $this,
        fin3User($tenant, 'visualizar')
    );

    $id = (string) \Illuminate\Support\Str::uuid();

    $this->withHeaders(fin3Headers())
        ->postJson('/api/financeiro/semanas/'.$id.'/conferencia', [
            'acao' => 'validar',
        ])
        ->assertForbidden();
});

test('fin55 impede validacao de semanas de outro tenant', function (): void {
    [$a, $userA, $f, $url] = fin55Preparar(
        $this,
        'fin55-tenant-a'
    );

    $b = fin3Tenant('fin55-tenant-b');

    $this->withHeaders(fin3Headers())
        ->postJson($url.'/itens', fin3Payload($f))
        ->assertCreated();

    $this->withHeaders(fin3Headers())
        ->postJson($url.'/conferencia', [
            'acao' => 'iniciar',
        ])
        ->assertOk();

    $this->flushSession();

    $auth = $this->app['auth'];
    $auth->forgetGuards();
    $auth->shouldUse('web');

    $this->assertGuest('web');

    $userB = fin3User($b, 'configurar');

    fin3Login($this, $userB);

    $this->assertAuthenticatedAs($userB, 'web');

    $semanaB = $this->withHeaders(fin3Headers())
        ->postJson('/api/financeiro/semanas', [
            'data' => '2026-11-29',
        ])
        ->assertCreated()
        ->json('data.id');

    expect(
        FinanceiroSemana::findOrFail($semanaB)->tenant_id
    )->toBe($b->id);

    $this->withHeaders(fin3Headers())
        ->postJson($url.'/conferencia', [
            'acao' => 'validar',
        ])
        ->assertNotFound();

    expect(
        FinanceiroSemana::findOrFail($f['semana'])->estado
    )->toBe('em_conferencia');

    expect(
        FinanceiroItem::where('tenant_id', $a->id)
            ->where('estado', 'pendente')
            ->count()
    )->toBe(1);

    expect(
        DB::table('financeiro_semana_eventos')
            ->where('tenant_id', $a->id)
            ->where('acao', 'semana_validada')
            ->count()
    )->toBe(0);
});

test('fin55 rollback integral se falhar auditoria semanal', function (): void {
    [$tenant, $user, $f, $url] = fin55Preparar(
        $this,
        'fin55-rollback'
    );

    $id = $this->withHeaders(fin3Headers())
        ->postJson($url.'/itens', fin3Payload($f))
        ->assertCreated()
        ->json('data.id');

    $this->withHeaders(fin3Headers())
        ->postJson($url.'/conferencia', [
            'acao' => 'iniciar',
        ])
        ->assertOk();

    expect(DB::connection()->getDriverName())->toBe('sqlite');
    expect(DB::connection()->getDatabaseName())->toBe(':memory:');

    DB::unprepared(
        "CREATE TRIGGER fin55_force_audit_failure
         BEFORE INSERT ON financeiro_semana_eventos
         WHEN NEW.acao = 'semana_validada'
         BEGIN
             SELECT RAISE(ABORT, 'FIN55_TEST_AUDIT_FAILURE');
         END"
    );

    try {
        expect(fn () =>
            app(\App\Services\FinanceiroSemanalOperacaoService::class)
                ->alterarConferencia(
                    $tenant->id,
                    $f['semana'],
                    'validar',
                    null,
                    $user->id
                )
        )->toThrow(\Illuminate\Database\QueryException::class);

    } finally {
        DB::unprepared(
            'DROP TRIGGER IF EXISTS fin55_force_audit_failure'
        );
    }

    $semana = FinanceiroSemana::findOrFail($f['semana']);
    $item = FinanceiroItem::findOrFail($id);

    $apuramento = \App\Models\FinanceiroApuramento::query()
        ->where('semana_id', $semana->id)
        ->sole();

    expect($semana->estado)->toBe('em_conferencia');
    expect($semana->validada_em)->toBeNull();

    expect($item->estado)->toBe('pendente');
    expect($item->validado_em)->toBeNull();
    expect($item->validado_por)->toBeNull();

    expect($apuramento->estado)->toBe('aberto');
    expect($apuramento->total_creditos)->toBeNull();
    expect($apuramento->total_descontos)->toBeNull();
    expect($apuramento->saldo_liquido)->toBeNull();

    expect(
        DB::table('financeiro_item_eventos')
            ->where('item_id', $id)
            ->where('acao', 'validado')
            ->count()
    )->toBe(0);

    expect(
        DB::table('financeiro_semana_eventos')
            ->where('semana_id', $semana->id)
            ->where('acao', 'semana_validada')
            ->count()
    )->toBe(0);

    // Confirmar que uma nova tentativa legitima funciona.
    $this->withHeaders(fin3Headers())
        ->postJson($url.'/conferencia', [
            'acao' => 'validar',
        ])
        ->assertOk()
        ->assertJsonPath('data.estado', 'validada');
});

function fin55cPreparar($test, string $slug): array
{
    [$tenant, $user, $f, $url] = fin55Preparar(
        $test,
        $slug
    );

    $credito = $test->withHeaders(fin3Headers())
        ->postJson($url.'/itens', fin3Payload($f, [
            'valor' => '100.01',
        ]))
        ->assertCreated()
        ->json('data.id');

    $desconto = $test->withHeaders(fin3Headers())
        ->postJson($url.'/itens', fin3Payload($f, [
            'rubrica_id' => $f['comissao']->id,
            'valor' => '150.02',
        ]))
        ->assertCreated()
        ->json('data.id');

    $anulado = $test->withHeaders(fin3Headers())
        ->postJson($url.'/itens', fin3Payload($f, [
            'valor' => '999.99',
        ]))
        ->assertCreated()
        ->json('data.id');

    $test->withHeaders(fin3Headers())
        ->postJson('/api/financeiro/itens/'.$anulado.'/anular', [
            'motivo' => 'Registo duplicado',
        ])
        ->assertOk();

    foreach (['iniciar', 'validar'] as $acao) {
        $test->withHeaders(fin3Headers())
            ->postJson($url.'/conferencia', [
                'acao' => $acao,
            ])
            ->assertOk();
    }

    return [
        $tenant,
        $user,
        $f,
        $url,
        $credito,
        $desconto,
        $anulado,
    ];
}

test('fin55c fecha semana preservando saldos e movimentos', function (): void {
    [$tenant, $user, $f, $url, $credito, $desconto, $anulado] =
        fin55cPreparar($this, 'fin55c-fecho');

    $antes = FinanceiroItem::query()
        ->where('tenant_id', $tenant->id)
        ->orderBy('id')
        ->get()
        ->toArray();

    $this->withHeaders(fin3Headers())
        ->postJson($url.'/conferencia', [
            'acao' => 'fechar',
            'saldo' => '999.99',
        ])
        ->assertUnprocessable();

    $this->withHeaders(fin3Headers())
        ->postJson($url.'/conferencia', [
            'acao' => 'fechar',
        ])
        ->assertOk()
        ->assertJsonPath('data.estado', 'fechada');

    $semana = FinanceiroSemana::findOrFail($f['semana']);

    expect($semana->estado)->toBe('fechada');
    expect($semana->validada_em)->not->toBeNull();
    expect($semana->fechada_em)->not->toBeNull();

    $a = \App\Models\FinanceiroApuramento::query()
        ->where('semana_id', $semana->id)
        ->sole();

    expect($a->estado)->toBe('fechado');
    expect($a->fechado_em)->not->toBeNull();
    expect($a->total_creditos)->toBe('100.01');
    expect($a->total_descontos)->toBe('150.02');
    expect($a->saldo_liquido)->toBe('-50.01');

    expect(
        $a->fechado_em->equalTo($semana->fechada_em)
    )->toBeTrue();

    expect(
        FinanceiroItem::query()
            ->where('tenant_id', $tenant->id)
            ->orderBy('id')
            ->get()
            ->toArray()
    )->toBe($antes);

    expect(
        FinanceiroItem::findOrFail($anulado)->estado
    )->toBe('anulado');

    $this->withHeaders(fin3Headers())
        ->getJson($url.'/resumo')
        ->assertOk()
        ->assertJsonPath('provisorio', false)
        ->assertJsonPath('totais.creditos', '100.01')
        ->assertJsonPath('totais.descontos', '150.02')
        ->assertJsonPath('totais.saldo', '-50.01');

    foreach (['iniciar', 'devolver', 'validar', 'fechar'] as $acao) {
        $this->withHeaders(fin3Headers())
            ->postJson($url.'/conferencia', [
                'acao' => $acao,
                'motivo' => 'Teste de imutabilidade',
            ])
            ->assertUnprocessable();
    }

    $this->withHeaders(fin3Headers())
        ->postJson($url.'/itens', fin3Payload($f))
        ->assertUnprocessable();

    $this->withHeaders(fin3Headers())
        ->patchJson('/api/financeiro/itens/'.$credito, [
            'valor' => '1.00',
        ])
        ->assertUnprocessable();

    $this->withHeaders(fin3Headers())
        ->postJson('/api/financeiro/itens/'.$desconto.'/anular', [
            'motivo' => 'Tentativa indevida',
        ])
        ->assertUnprocessable();

    $evento = DB::table('financeiro_semana_eventos')
        ->where('semana_id', $semana->id)
        ->where('acao', 'semana_fechada')
        ->sole();

    expect($evento->estado_anterior)->toBe('validada');
    expect($evento->estado_novo)->toBe('fechada');
    expect($evento->user_id)->toBe($user->id);

    $this->withHeaders(fin3Headers())
        ->getJson($url.'/historico')
        ->assertOk()
        ->assertJsonCount(3, 'data');
});

test('fin55c permite fechar saldo zero com movimentos anulados', function (): void {
    [$tenant, $user, $f, $url] =
        fin55Preparar($this, 'fin55c-zero');

    $id = $this->withHeaders(fin3Headers())
        ->postJson($url.'/itens', fin3Payload($f))
        ->assertCreated()
        ->json('data.id');

    $this->withHeaders(fin3Headers())
        ->postJson('/api/financeiro/itens/'.$id.'/anular', [
            'motivo' => 'Movimento cancelado',
        ])
        ->assertOk();

    foreach (['iniciar', 'validar', 'fechar'] as $acao) {
        $this->withHeaders(fin3Headers())
            ->postJson($url.'/conferencia', [
                'acao' => $acao,
            ])
            ->assertOk();
    }

    $this->withHeaders(fin3Headers())
        ->getJson($url.'/resumo')
        ->assertOk()
        ->assertJsonPath('provisorio', false)
        ->assertJsonPath('totais.creditos', '0.00')
        ->assertJsonPath('totais.descontos', '0.00')
        ->assertJsonPath('totais.saldo', '0.00');

    expect(
        FinanceiroItem::findOrFail($id)->estado
    )->toBe('anulado');

    expect(
        FinanceiroSemana::findOrFail($f['semana'])->estado
    )->toBe('fechada');
});

test('fin55c impede fechar antes da validacao', function (): void {
    [$tenant, $user, $f, $url] =
        fin55Preparar($this, 'fin55c-transicao');

    $this->withHeaders(fin3Headers())
        ->postJson($url.'/itens', fin3Payload($f))
        ->assertCreated();

    $this->withHeaders(fin3Headers())
        ->postJson($url.'/conferencia', [
            'acao' => 'fechar',
        ])
        ->assertUnprocessable();

    $this->withHeaders(fin3Headers())
        ->postJson($url.'/conferencia', [
            'acao' => 'iniciar',
        ])
        ->assertOk();

    $this->withHeaders(fin3Headers())
        ->postJson($url.'/conferencia', [
            'acao' => 'fechar',
        ])
        ->assertUnprocessable();

    $semana = FinanceiroSemana::findOrFail($f['semana']);

    expect($semana->estado)->toBe('em_conferencia');
    expect($semana->fechada_em)->toBeNull();
});

test('fin55c bloqueia fecho quando totais divergem dos movimentos', function (): void {
    [$tenant, $user, $f, $url, $credito] =
        fin55cPreparar($this, 'fin55c-divergencia');

    // Simular corrupcao de dados exclusivamente em SQLite.
    DB::table('financeiro_itens')
        ->where('id', $credito)
        ->update(['valor' => '100.02']);

    $this->withHeaders(fin3Headers())
        ->postJson($url.'/conferencia', [
            'acao' => 'fechar',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('apuramento');

    $semana = FinanceiroSemana::findOrFail($f['semana']);

    expect($semana->estado)->toBe('validada');
    expect($semana->fechada_em)->toBeNull();

    $a = \App\Models\FinanceiroApuramento::query()
        ->where('semana_id', $semana->id)
        ->sole();

    expect($a->estado)->toBe('validado');
    expect($a->fechado_em)->toBeNull();
    expect($a->total_creditos)->toBe('100.01');
    expect($a->saldo_liquido)->toBe('-50.01');

    expect(
        DB::table('financeiro_semana_eventos')
            ->where('semana_id', $semana->id)
            ->where('acao', 'semana_fechada')
            ->count()
    )->toBe(0);
});

test('fin55c impede fechar com movimentos pendentes', function (): void {
    [$tenant, $user, $f, $url, $credito] =
        fin55cPreparar($this, 'fin55c-pendente');

    DB::table('financeiro_itens')
        ->where('id', $credito)
        ->update(['estado' => 'pendente']);

    $this->withHeaders(fin3Headers())
        ->postJson($url.'/conferencia', [
            'acao' => 'fechar',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('item');

    expect(
        FinanceiroSemana::findOrFail($f['semana'])->estado
    )->toBe('validada');

    expect(
        FinanceiroItem::findOrFail($credito)->estado
    )->toBe('pendente');
});

test('fin55c fechar exige permissao de configuracao', function (): void {
    $tenant = fin3Tenant('fin55c-permissao');

    fin3Login(
        $this,
        fin3User($tenant, 'visualizar')
    );

    $id = (string) \Illuminate\Support\Str::uuid();

    $this->withHeaders(fin3Headers())
        ->postJson('/api/financeiro/semanas/'.$id.'/conferencia', [
            'acao' => 'fechar',
        ])
        ->assertForbidden();
});

test('fin55c impede fechar semana de outro tenant', function (): void {
    [$a, $userA, $f, $url] =
        fin55cPreparar($this, 'fin55c-tenant-a');

    $b = fin3Tenant('fin55c-tenant-b');

    $this->flushSession();

    $auth = $this->app['auth'];
    $auth->forgetGuards();
    $auth->shouldUse('web');

    $this->assertGuest('web');

    $userB = fin3User($b, 'configurar');

    fin3Login($this, $userB);

    $this->assertAuthenticatedAs($userB, 'web');

    $semanaB = $this->withHeaders(fin3Headers())
        ->postJson('/api/financeiro/semanas', [
            'data' => '2026-11-29',
        ])
        ->assertCreated()
        ->json('data.id');

    expect(
        FinanceiroSemana::findOrFail($semanaB)->tenant_id
    )->toBe($b->id);

    $this->withHeaders(fin3Headers())
        ->getJson('/api/financeiro/semanas/'.$semanaB.'/historico')
        ->assertOk();

    $this->withHeaders(fin3Headers())
        ->postJson($url.'/conferencia', [
            'acao' => 'fechar',
        ])
        ->assertNotFound();

    $semana = FinanceiroSemana::findOrFail($f['semana']);

    expect($semana->estado)->toBe('validada');
    expect($semana->fechada_em)->toBeNull();

    expect(
        DB::table('financeiro_semana_eventos')
            ->where('tenant_id', $a->id)
            ->where('acao', 'semana_fechada')
            ->count()
    )->toBe(0);
});

test('fin55c reverte fecho integral quando auditoria falha', function (): void {
    [$tenant, $user, $f, $url] =
        fin55cPreparar($this, 'fin55c-rollback');

    expect(DB::connection()->getDriverName())->toBe('sqlite');
    expect(DB::connection()->getDatabaseName())->toBe(':memory:');

    $antes = FinanceiroItem::query()
        ->where('tenant_id', $tenant->id)
        ->orderBy('id')
        ->get()
        ->toArray();

    DB::unprepared(
        "CREATE TRIGGER fin55c_force_audit_failure
         BEFORE INSERT ON financeiro_semana_eventos
         WHEN NEW.acao = 'semana_fechada'
         BEGIN
             SELECT RAISE(ABORT, 'FIN55C_TEST_AUDIT_FAILURE');
         END"
    );

    try {
        expect(fn () =>
            app(\App\Services\FinanceiroSemanalOperacaoService::class)
                ->alterarConferencia(
                    $tenant->id,
                    $f['semana'],
                    'fechar',
                    null,
                    $user->id
                )
        )->toThrow(\Illuminate\Database\QueryException::class);

    } finally {
        DB::unprepared(
            'DROP TRIGGER IF EXISTS fin55c_force_audit_failure'
        );
    }

    $semana = FinanceiroSemana::findOrFail($f['semana']);

    $a = \App\Models\FinanceiroApuramento::query()
        ->where('semana_id', $semana->id)
        ->sole();

    expect($semana->estado)->toBe('validada');
    expect($semana->fechada_em)->toBeNull();

    expect($a->estado)->toBe('validado');
    expect($a->fechado_em)->toBeNull();
    expect($a->total_creditos)->toBe('100.01');
    expect($a->total_descontos)->toBe('150.02');
    expect($a->saldo_liquido)->toBe('-50.01');

    expect(
        FinanceiroItem::query()
            ->where('tenant_id', $tenant->id)
            ->orderBy('id')
            ->get()
            ->toArray()
    )->toBe($antes);

    expect(
        DB::table('financeiro_semana_eventos')
            ->where('semana_id', $semana->id)
            ->where('acao', 'semana_fechada')
            ->count()
    )->toBe(0);

    $this->withHeaders(fin3Headers())
        ->postJson($url.'/conferencia', [
            'acao' => 'fechar',
        ])
        ->assertOk()
        ->assertJsonPath('data.estado', 'fechada');
});

test('fin55d reverte validacao preserva snapshot e permite nova validacao', function (): void {
    [$tenant, $user, $f, $url, $credito, $desconto, $anulado] =
        fin55cPreparar($this, 'fin55d-reverter');

    $this->withHeaders(fin3Headers())
        ->postJson($url.'/conferencia', [
            'acao' => 'reverter_validacao',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('motivo');

    $this->withHeaders(fin3Headers())
        ->postJson($url.'/conferencia', [
            'acao' => 'reverter_validacao',
            'motivo' => '   ',
        ])
        ->assertUnprocessable();

    $this->withHeaders(fin3Headers())
        ->postJson($url.'/conferencia', [
            'acao' => 'reverter_validacao',
            'motivo' => 'Corrigir credito antes do fecho',
        ])
        ->assertOk()
        ->assertJsonPath('data.estado', 'em_conferencia');

    $semana = FinanceiroSemana::findOrFail($f['semana']);

    expect($semana->validada_em)->toBeNull();
    expect($semana->fechada_em)->toBeNull();

    $a = \App\Models\FinanceiroApuramento::query()
        ->where('semana_id', $semana->id)
        ->sole();

    expect($a->estado)->toBe('aberto');
    expect($a->total_creditos)->toBeNull();
    expect($a->total_descontos)->toBeNull();
    expect($a->saldo_liquido)->toBeNull();
    expect($a->validado_em)->toBeNull();

    foreach ([$credito, $desconto] as $id) {
        $item = FinanceiroItem::findOrFail($id);

        expect($item->estado)->toBe('pendente');
        expect($item->validado_por)->toBeNull();
        expect($item->validado_em)->toBeNull();
    }

    expect(
        FinanceiroItem::findOrFail($anulado)->estado
    )->toBe('anulado');

    $evento = DB::table('financeiro_semana_eventos')
        ->where('semana_id', $semana->id)
        ->where('acao', 'validacao_revertida')
        ->sole();

    expect($evento->estado_anterior)->toBe('validada');
    expect($evento->estado_novo)->toBe('em_conferencia');
    expect($evento->user_id)->toBe($user->id);
    expect($evento->motivo)->toBe('Corrigir credito antes do fecho');

    $snapshot = json_decode(
        $evento->dados_anteriores,
        true,
        512,
        JSON_THROW_ON_ERROR
    );

    expect($snapshot['semana']['estado'])->toBe('validada');
    expect($snapshot['apuramentos'])->toHaveCount(1);

    $anterior = $snapshot['apuramentos'][0];

    expect($anterior['total_creditos'])->toBe('100.01');
    expect($anterior['total_descontos'])->toBe('150.02');
    expect($anterior['saldo_liquido'])->toBe('-50.01');

    expect(
        DB::table('financeiro_item_eventos')
            ->where('tenant_id', $tenant->id)
            ->where('acao', 'validacao_revertida')
            ->count()
    )->toBe(2);

    $this->withHeaders(fin3Headers())
        ->getJson($url.'/resumo')
        ->assertOk()
        ->assertJsonPath('provisorio', true)
        ->assertJsonPath('totais.saldo', '-50.01');

    // A conferencia continua sem permitir novos movimentos.
    $this->withHeaders(fin3Headers())
        ->postJson($url.'/itens', fin3Payload($f))
        ->assertUnprocessable();

    $this->withHeaders(fin3Headers())
        ->patchJson('/api/financeiro/itens/'.$credito, [
            'valor' => '160.02',
        ])
        ->assertOk();

    foreach (['validar', 'fechar'] as $acao) {
        $this->withHeaders(fin3Headers())
            ->postJson($url.'/conferencia', ['acao' => $acao])
            ->assertOk();
    }

    $this->withHeaders(fin3Headers())
        ->getJson($url.'/resumo')
        ->assertOk()
        ->assertJsonPath('provisorio', false)
        ->assertJsonPath('totais.saldo', '10.00');

    // O snapshot da primeira validacao permanece intacto.
    expect(
        DB::table('financeiro_semana_eventos')
            ->where('id', $evento->id)
            ->value('dados_anteriores')
    )->toBe($evento->dados_anteriores);

    expect(
        FinanceiroItem::where('tenant_id', $tenant->id)->count()
    )->toBe(3);
});

test('fin55d impede reverter ou reabrir semana fechada', function (): void {
    [$tenant, $user, $f, $url] =
        fin55cPreparar($this, 'fin55d-fechada');

    $this->withHeaders(fin3Headers())
        ->postJson($url.'/conferencia', ['acao' => 'fechar'])
        ->assertOk();

    $semanaAntes = FinanceiroSemana::findOrFail(
        $f['semana']
    )->getAttributes();

    $itensAntes = FinanceiroItem::query()
        ->where('tenant_id', $tenant->id)
        ->orderBy('id')
        ->get()
        ->toArray();

    foreach (['reverter_validacao', 'reabrir', 'devolver'] as $acao) {
        $this->withHeaders(fin3Headers())
            ->postJson($url.'/conferencia', [
                'acao' => $acao,
                'motivo' => 'Tentativa de reabertura',
            ])
            ->assertUnprocessable();
    }

    expect(
        FinanceiroSemana::findOrFail($f['semana'])->getAttributes()
    )->toBe($semanaAntes);

    expect(
        FinanceiroItem::query()
            ->where('tenant_id', $tenant->id)
            ->orderBy('id')
            ->get()
            ->toArray()
    )->toBe($itensAntes);

    $this->withHeaders(fin3Headers())
        ->getJson($url.'/resumo')
        ->assertOk()
        ->assertJsonPath('provisorio', false)
        ->assertJsonPath('totais.saldo', '-50.01');

    expect(
        DB::table('financeiro_semana_eventos')
            ->where('semana_id', $f['semana'])
            ->where('acao', 'validacao_revertida')
            ->count()
    )->toBe(0);
});

test('fin55d exige permissao de configuracao', function (): void {
    $tenant = fin3Tenant('fin55d-permissao');

    fin3Login(
        $this,
        fin3User($tenant, 'visualizar')
    );

    $id = (string) \Illuminate\Support\Str::uuid();

    $this->withHeaders(fin3Headers())
        ->postJson('/api/financeiro/semanas/'.$id.'/conferencia', [
            'acao' => 'reverter_validacao',
            'motivo' => 'Teste de permissao',
        ])
        ->assertForbidden();
});

test('fin55d impede reversao de outro tenant', function (): void {
    [$a, $userA, $f, $url] =
        fin55cPreparar($this, 'fin55d-tenant-a');

    $b = fin3Tenant('fin55d-tenant-b');

    $this->flushSession();

    $auth = $this->app['auth'];
    $auth->forgetGuards();
    $auth->shouldUse('web');

    $this->assertGuest('web');

    $userB = fin3User($b, 'configurar');

    fin3Login($this, $userB);

    $this->assertAuthenticatedAs($userB, 'web');

    $semanaB = $this->withHeaders(fin3Headers())
        ->postJson('/api/financeiro/semanas', [
            'data' => '2026-11-29',
        ])
        ->assertCreated()
        ->json('data.id');

    expect(
        FinanceiroSemana::findOrFail($semanaB)->tenant_id
    )->toBe($b->id);

    $this->withHeaders(fin3Headers())
        ->postJson($url.'/conferencia', [
            'acao' => 'reverter_validacao',
            'motivo' => 'Outro tenant',
        ])
        ->assertNotFound();

    expect(
        FinanceiroSemana::findOrFail($f['semana'])->estado
    )->toBe('validada');

    expect(
        DB::table('financeiro_semana_eventos')
            ->where('tenant_id', $a->id)
            ->where('acao', 'validacao_revertida')
            ->count()
    )->toBe(0);
});

test('fin55d rollback integral se falhar gravacao do snapshot', function (): void {
    [$tenant, $user, $f, $url] =
        fin55cPreparar($this, 'fin55d-rollback');

    expect(DB::connection()->getDriverName())->toBe('sqlite');
    expect(DB::connection()->getDatabaseName())->toBe(':memory:');

    $semanaAntes = FinanceiroSemana::findOrFail(
        $f['semana']
    )->getAttributes();

    $apuramentoAntes = \App\Models\FinanceiroApuramento::query()
        ->where('semana_id', $f['semana'])
        ->sole()
        ->getAttributes();

    $itensAntes = FinanceiroItem::query()
        ->where('tenant_id', $tenant->id)
        ->orderBy('id')
        ->get()
        ->toArray();

    DB::unprepared(
        "CREATE TRIGGER fin55d_force_audit_failure
         BEFORE INSERT ON financeiro_semana_eventos
         WHEN NEW.acao = 'validacao_revertida'
         BEGIN
             SELECT RAISE(ABORT, 'FIN55D_TEST_AUDIT_FAILURE');
         END"
    );

    try {
        expect(fn () =>
            app(\App\Services\FinanceiroSemanalOperacaoService::class)
                ->alterarConferencia(
                    $tenant->id,
                    $f['semana'],
                    'reverter_validacao',
                    'Teste de rollback',
                    $user->id
                )
        )->toThrow(\Illuminate\Database\QueryException::class);

    } finally {
        DB::unprepared(
            'DROP TRIGGER IF EXISTS fin55d_force_audit_failure'
        );
    }

    expect(
        FinanceiroSemana::findOrFail($f['semana'])->getAttributes()
    )->toBe($semanaAntes);

    expect(
        \App\Models\FinanceiroApuramento::query()
            ->where('semana_id', $f['semana'])
            ->sole()
            ->getAttributes()
    )->toBe($apuramentoAntes);

    expect(
        FinanceiroItem::query()
            ->where('tenant_id', $tenant->id)
            ->orderBy('id')
            ->get()
            ->toArray()
    )->toBe($itensAntes);

    expect(
        DB::table('financeiro_item_eventos')
            ->where('tenant_id', $tenant->id)
            ->where('acao', 'validacao_revertida')
            ->count()
    )->toBe(0);

    expect(
        DB::table('financeiro_semana_eventos')
            ->where('semana_id', $f['semana'])
            ->where('acao', 'validacao_revertida')
            ->count()
    )->toBe(0);

    $this->withHeaders(fin3Headers())
        ->postJson($url.'/conferencia', [
            'acao' => 'reverter_validacao',
            'motivo' => 'Nova tentativa legitima',
        ])
        ->assertOk()
        ->assertJsonPath('data.estado', 'em_conferencia');
});

test('fin55d bloqueia reversao sem migration de snapshot', function (): void {
    [$tenant, $user, $f, $url] =
        fin55cPreparar($this, 'fin55d-schema');

    expect(DB::connection()->getDriverName())->toBe('sqlite');
    expect(DB::connection()->getDatabaseName())->toBe(':memory:');

    DB::table('migrations')
        ->where(
            'migration',
            '2026_12_05_130001_add_dados_anteriores_to_financeiro_semana_eventos'
        )
        ->delete();

    $this->withHeaders(fin3Headers())
        ->postJson($url.'/conferencia', [
            'acao' => 'reverter_validacao',
            'motivo' => 'Teste de schema',
        ])
        ->assertStatus(503);

    expect(
        FinanceiroSemana::findOrFail($f['semana'])->estado
    )->toBe('validada');

    // As consultas anteriores continuam disponiveis.
    $this->withHeaders(fin3Headers())
        ->getJson($url.'/resumo')
        ->assertOk()
        ->assertJsonPath('provisorio', false)
        ->assertJsonPath('totais.saldo', '-50.01');

    $this->withHeaders(fin3Headers())
        ->getJson($url.'/historico')
        ->assertOk();

    // O fecho anterior tambem permanece disponivel.
    $this->withHeaders(fin3Headers())
        ->postJson($url.'/conferencia', ['acao' => 'fechar'])
        ->assertOk()
        ->assertJsonPath('data.estado', 'fechada');
});

test('fin56a atualiza rubrica sem movimentos e preserva inicializacao', function (): void {
    [$tenant, $user, $f, $url] =
        fin55Preparar($this, 'fin56a-edicao');

    $id = $f['uber']->id;
    $endpoint = '/api/financeiro/rubricas/'.$id;

    $this->withHeaders(fin3Headers())
        ->patchJson($endpoint, [
            'nome' => 'Uber Portugal',
            'ordem' => 80,
            'ativo' => false,
        ])
        ->assertOk()
        ->assertJsonPath('data.nome', 'Uber Portugal')
        ->assertJsonPath('data.ordem', 80)
        ->assertJsonPath('data.ativo', false)
        ->assertJsonPath('data.tem_movimentos', false);

    $this->withHeaders(fin3Headers())
        ->postJson('/api/financeiro/rubricas/inicializar', [])
        ->assertOk()
        ->assertJsonPath('criadas', 0);

    $rubrica = FinanceiroRubrica::findOrFail($id);

    expect($rubrica->nome)->toBe('Uber Portugal');
    expect($rubrica->codigo)->toBe('uber');
    expect($rubrica->natureza)->toBe('credito');
    expect($rubrica->ativo)->toBeFalse();
    expect($rubrica->ordem)->toBe(80);

    $this->withHeaders(fin3Headers())
        ->postJson($url.'/itens', fin3Payload($f))
        ->assertNotFound();

    $this->withHeaders(fin3Headers())
        ->patchJson($endpoint, ['ativo' => true])
        ->assertOk()
        ->assertJsonPath('data.ativo', true);

    $this->withHeaders(fin3Headers())
        ->postJson($url.'/itens', fin3Payload($f))
        ->assertCreated();

    $rubricas = $this->withHeaders(fin3Headers())
        ->getJson('/api/financeiro/rubricas?natureza=credito')
        ->assertOk()
        ->json('data');

    $encontrada = collect($rubricas)->firstWhere('id', $id);

    expect($encontrada)->not->toBeNull();
    expect($encontrada['tem_movimentos'])->toBeTrue();
});

test('fin56a protege rubricas com historico e saldos fechados', function (): void {
    [$tenant, $user, $f, $url] =
        fin55cPreparar($this, 'fin56a-historico');

    $this->withHeaders(fin3Headers())
        ->postJson($url.'/conferencia', ['acao' => 'fechar'])
        ->assertOk();

    $id = $f['uber']->id;
    $endpoint = '/api/financeiro/rubricas/'.$id;

    $antes = FinanceiroItem::query()
        ->doTenant($tenant->id)
        ->orderBy('id')
        ->get()
        ->toArray();

    $this->withHeaders(fin3Headers())
        ->patchJson($endpoint, [
            'nome' => 'Outra designacao',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('nome');

    $this->withHeaders(fin3Headers())
        ->patchJson($endpoint, [
            'ordem' => 90,
            'ativo' => false,
        ])
        ->assertOk()
        ->assertJsonPath('data.ativo', false)
        ->assertJsonPath('data.tem_movimentos', true);

    expect(
        FinanceiroRubrica::findOrFail($id)->nome
    )->toBe($f['uber']->nome);

    $this->withHeaders(fin3Headers())
        ->getJson($url.'/resumo')
        ->assertOk()
        ->assertJsonPath('provisorio', false)
        ->assertJsonPath('totais.creditos', '100.01')
        ->assertJsonPath('totais.descontos', '150.02')
        ->assertJsonPath('totais.saldo', '-50.01');

    $rubricas = $this->withHeaders(fin3Headers())
        ->getJson('/api/financeiro/rubricas')
        ->assertOk()
        ->json('data');

    $encontrada = collect($rubricas)->firstWhere('id', $id);

    expect($encontrada['ativo'])->toBeFalse();
    expect($encontrada['tem_movimentos'])->toBeTrue();

    expect(
        FinanceiroItem::query()
            ->doTenant($tenant->id)
            ->orderBy('id')
            ->get()
            ->toArray()
    )->toBe($antes);
});

test('fin56a rejeita campos proibidos valores invalidos e eliminacao', function (): void {
    [$tenant, $user, $f, $url] =
        fin55Preparar($this, 'fin56a-validacao');

    $id = $f['uber']->id;
    $endpoint = '/api/financeiro/rubricas/'.$id;

    $antes = FinanceiroRubrica::findOrFail($id)->getAttributes();

    foreach ([
        [],
        ['codigo' => 'outro_codigo'],
        ['natureza' => 'desconto'],
        ['tenant_id' => $tenant->id],
        ['tem_movimentos' => false],
        ['nome' => '   '],
        ['nome' => str_repeat('a', 121)],
        ['ordem' => -1],
        ['ordem' => 10000],
        ['ativo' => 'invalido'],
    ] as $dados) {
        $this->withHeaders(fin3Headers())
            ->patchJson($endpoint, $dados)
            ->assertUnprocessable();
    }

    $this->withHeaders(fin3Headers())
        ->deleteJson($endpoint)
        ->assertStatus(405);

    expect(
        FinanceiroRubrica::findOrFail($id)->getAttributes()
    )->toBe($antes);
});

test('fin56a visualizar nao permite alterar rubricas', function (): void {
    $tenant = fin3Tenant('fin56a-permissao');

    $rubrica = app(
        \App\Services\FinanceiroSemanalOperacaoService::class
    )->criarRubrica($tenant->id, [
        'codigo' => 'teste_permissao',
        'nome' => 'Rubrica protegida',
        'natureza' => 'credito',
        'ordem' => 0,
    ]);

    fin3Login(
        $this,
        fin3User($tenant, 'visualizar')
    );

    $this->withHeaders(fin3Headers())
        ->getJson('/api/financeiro/rubricas')
        ->assertOk();

    $this->withHeaders(fin3Headers())
        ->patchJson(
            '/api/financeiro/rubricas/'.$rubrica->id,
            ['ativo' => false]
        )
        ->assertForbidden();

    expect(
        $rubrica->fresh()->ativo
    )->toBeTrue();
});

test('fin56a impede alterar rubricas de outro tenant', function (): void {
    $a = fin3Tenant('fin56a-tenant-a');
    $b = fin3Tenant('fin56a-tenant-b');

    $service = app(
        \App\Services\FinanceiroSemanalOperacaoService::class
    );

    $rubricaA = $service->criarRubrica($a->id, [
        'codigo' => 'rubrica_comum',
        'nome' => 'Rubrica A',
        'natureza' => 'credito',
        'ordem' => 0,
    ]);

    $rubricaB = $service->criarRubrica($b->id, [
        'codigo' => 'rubrica_comum',
        'nome' => 'Rubrica B',
        'natureza' => 'credito',
        'ordem' => 0,
    ]);

    fin3Login(
        $this,
        fin3User($a, 'configurar')
    );

    $this->withHeaders(fin3Headers())
        ->patchJson(
            '/api/financeiro/rubricas/'.$rubricaA->id,
            ['ordem' => 10]
        )
        ->assertOk();

    $this->withHeaders(fin3Headers())
        ->patchJson(
            '/api/financeiro/rubricas/'.$rubricaB->id,
            ['ativo' => false]
        )
        ->assertNotFound();

    expect($rubricaA->fresh()->ordem)->toBe(10);
    expect($rubricaB->fresh()->ordem)->toBe(0);
    expect($rubricaB->fresh()->ativo)->toBeTrue();
});

test('fin56c preserva correcao e anulacao de rubrica inativa', function (string $fase): void {
    [$tenant, $user, $f, $url] = fin55Preparar($this, 'fin56c-'.$fase);
    $headers = fin3Headers();

    $a = $this->withHeaders($headers)->postJson($url.'/itens', fin3Payload($f, [
        'valor' => '100.01',
    ]))->assertCreated()->json('data.id');

    $b = $this->withHeaders($headers)->postJson($url.'/itens', fin3Payload($f, [
        'valor' => '20.00',
    ]))->assertCreated()->json('data.id');

    $this->withHeaders($headers)
        ->patchJson('/api/financeiro/rubricas/'.$f['uber']->id, [
            'ativo' => false,
        ])
        ->assertOk()
        ->assertJsonPath('data.ativo', false);

    $this->withHeaders($headers)
        ->postJson($url.'/itens', fin3Payload($f))
        ->assertNotFound();

    if ($fase === 'em_conferencia') {
        $this->withHeaders($headers)
            ->postJson($url.'/conferencia', ['acao' => 'iniciar'])
            ->assertOk();
    }

    $this->withHeaders($headers)
        ->patchJson('/api/financeiro/itens/'.$a, [
            'valor' => '105.02',
        ])
        ->assertOk()
        ->assertJsonPath('data.valor', '105.02');

    $this->withHeaders($headers)
        ->postJson('/api/financeiro/itens/'.$b.'/anular', [
            'motivo' => 'Duplicacao identificada',
        ])
        ->assertOk()
        ->assertJsonPath('data.estado', 'anulado');

    $this->withHeaders($headers)
        ->getJson($url.'/resumo')
        ->assertOk()
        ->assertJsonPath('totais.creditos', '105.02');

    if ($fase === 'aberta') {
        $this->withHeaders($headers)
            ->postJson($url.'/conferencia', ['acao' => 'iniciar'])
            ->assertOk();
    }

    foreach (['validar', 'fechar'] as $acao) {
        $this->withHeaders($headers)
            ->postJson($url.'/conferencia', ['acao' => $acao])
            ->assertOk();
    }

    $this->withHeaders($headers)
        ->patchJson('/api/financeiro/itens/'.$a, [
            'valor' => '1.00',
        ])
        ->assertUnprocessable();

    $this->withHeaders($headers)
        ->postJson('/api/financeiro/itens/'.$a.'/anular', [
            'motivo' => 'Teste',
        ])
        ->assertUnprocessable();

    $this->withHeaders($headers)
        ->getJson($url.'/resumo')
        ->assertOk()
        ->assertJsonPath('provisorio', false)
        ->assertJsonPath('totais.creditos', '105.02');

    expect(FinanceiroItem::findOrFail($b)->estado)->toBe('anulado');
    expect(FinanceiroItem::findOrFail($a)->estado)->toBe('validado');
    expect(FinanceiroRubrica::findOrFail($f['uber']->id)->ativo)->toBeFalse();
})->with(['aberta', 'em_conferencia']);

function fin56bLogs(string $tenantId): \Illuminate\Database\Eloquent\Builder
{
    return \App\Models\AuditLog::query()
        ->where('tenant_id', $tenantId)
        ->where('module', 'financeiro')
        ->where('auditable_type', FinanceiroRubrica::class);
}

test('fin56b audita inicializacao uma unica vez', function (): void {
    $tenant = fin3Tenant('fin56b-init');
    $user = fin3User($tenant, 'configurar');
    fin3Login($this, $user);
    $url = '/api/financeiro/rubricas/inicializar';
    $count = count(\App\Support\FinanceiroRubricaCatalog::defaults());

    $this->withHeaders(fin3Headers())->postJson($url, [])->assertOk();
    $logs = fin56bLogs($tenant->id)->get();
    expect($logs)->toHaveCount($count);

    foreach ($logs as $log) {
        $r = FinanceiroRubrica::findOrFail($log->auditable_id);
        expect($log->action)->toBe('created');
        expect($log->actor_user_id)->toBe($user->id);
        expect($log->source)->toBe('web');
        expect($log->old_values)->toBeNull();
        expect($log->new_values)->toBe($r->only([
            'codigo', 'nome', 'natureza', 'ordem', 'ativo',
        ]));
    }

    $this->withHeaders(fin3Headers())->postJson($url, [])->assertOk();
    expect(fin56bLogs($tenant->id)->count())->toBe($count);
});

test('fin56b audita criacao alteracoes e ignora pedidos sem mudancas', function (): void {
    $tenant = fin3Tenant('fin56b-edicao');
    $user = fin3User($tenant, 'configurar');
    fin3Login($this, $user);
    $url = '/api/financeiro/rubricas';
    $nome = '{"nome":"Rubrica"}';

    $id = $this->withHeaders(fin3Headers())->postJson($url, [
        'codigo' => 'auditoria_teste',
        'nome' => $nome,
        'natureza' => 'credito',
    ])->assertCreated()->json('data.id');

    $log = fin56bLogs($tenant->id)->sole();
    expect($log->new_values['nome'])->toBe($nome);
    expect($log->new_values['ativo'])->toBeTrue();
    expect($log->new_values['ordem'])->toBe(0);

    $dados = [
        'nome' => 'Rubrica revista',
        'ordem' => 8,
        'ativo' => false,
    ];

    $this->withHeaders(fin3Headers())
        ->patchJson($url.'/'.$id, $dados)->assertOk();

    $alteracao = fin56bLogs($tenant->id)
        ->where('action', 'updated')->sole();

    expect($alteracao->actor_user_id)->toBe($user->id);

    expect($alteracao->old_values)->toBe([
        'nome' => $nome,
        'ordem' => 0,
        'ativo' => true,
    ]);

    expect($alteracao->new_values)->toBe($dados);

    $this->withHeaders(fin3Headers())
        ->patchJson($url.'/'.$id, $dados)->assertOk();

    expect(fin56bLogs($tenant->id)->count())->toBe(2);

    $this->withHeaders(fin3Headers())
        ->patchJson($url.'/'.$id, ['natureza' => 'desconto'])
        ->assertUnprocessable();

    expect(fin56bLogs($tenant->id)->count())->toBe(2);

    $this->withHeaders(fin3Headers())
        ->patchJson($url.'/'.$id, ['ativo' => true])->assertOk();

    expect(fin56bLogs($tenant->id)->count())->toBe(3);

    $reativacao = fin56bLogs($tenant->id)
        ->where('action', 'updated')->get()
        ->first(fn ($l) => $l->new_values === ['ativo' => true]);

    expect($reativacao)->not->toBeNull();
    expect($reativacao->old_values)->toBe(['ativo' => false]);
});

test('fin56b consulta auditoria financeira respeita tenant', function (): void {
    $a = fin3Tenant('fin56b-tenant-a');
    $b = fin3Tenant('fin56b-tenant-b');

    $service = app(\App\Services\FinanceiroSemanalOperacaoService::class);

    $dados = [
        'codigo' => 'rubrica_auditada',
        'nome' => 'Rubrica',
        'natureza' => 'credito',
    ];

    $rubricaB = $service->criarRubrica($b->id, $dados);
    $logB = fin56bLogs($b->id)->sole();

    $user = fin3User($a, 'configurar');

    $permission = Permission::firstOrCreate(
        ['codigo' => 'auditoria'],
        ['modulo' => 'auditoria', 'nome' => 'Auditoria']
    );

    UserPermission::create([
        'tenant_id' => $a->id,
        'user_id' => $user->id,
        'permission_id' => $permission->id,
        'nivel' => 'visualizar',
    ]);

    fin3Login($this, $user);

    $id = $this->withHeaders(fin3Headers())
        ->postJson('/api/financeiro/rubricas', $dados)
        ->assertCreated()->json('data.id');

    $logA = fin56bLogs($a->id)->sole();

    $this->withHeaders(fin3Headers())
        ->getJson('/api/auditoria?module=financeiro')
        ->assertOk()
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.subject_id', $id)
        ->assertJsonPath('data.0.module_label', 'Financeiro');

    $this->withHeaders(fin3Headers())
        ->getJson('/api/auditoria/'.$logA->id)
        ->assertOk()
        ->assertJsonPath('data.new_values.codigo', 'rubrica_auditada');

    $this->withHeaders(fin3Headers())
        ->getJson('/api/auditoria/'.$logB->id)
        ->assertNotFound();

    expect($logB->auditable_id)->toBe($rubricaB->id);
});

test('fin56b falha de auditoria reverte criacao inicializacao e edicao', function (): void {
    expect(DB::connection()->getDriverName())->toBe('sqlite');
    expect(DB::connection()->getDatabaseName())->toBe(':memory:');

    $tenant = fin3Tenant('fin56b-rollback');
    $service = app(\App\Services\FinanceiroSemanalOperacaoService::class);

    $dados = [
        'codigo' => 'rubrica_base',
        'nome' => 'Base',
        'natureza' => 'credito',
    ];

    $r = $service->criarRubrica($tenant->id, $dados);
    $antes = $r->fresh()->getAttributes();

    DB::unprepared("CREATE TRIGGER fin56b_audit_fail BEFORE INSERT ON audit_logs
        WHEN NEW.module = 'financeiro' AND (
            NEW.action = 'updated' OR NEW.subject_label IN ('Bolt', 'Falha manual')
        ) BEGIN SELECT RAISE(ABORT, 'FIN56B_AUDIT_FAIL'); END");

    try {
        expect(fn () =>
            $service->inicializarRubricas($tenant->id)
        )->toThrow(\Illuminate\Database\QueryException::class);

        expect(fn () =>
            $service->criarRubrica($tenant->id, [
                'codigo' => 'falha_manual',
                'nome' => 'Falha manual',
                'natureza' => 'credito',
            ])
        )->toThrow(\Illuminate\Database\QueryException::class);

        expect(fn () =>
            $service->atualizarRubrica(
                $tenant->id, $r->id, ['ativo' => false]
            )
        )->toThrow(\Illuminate\Database\QueryException::class);

    } finally {
        DB::unprepared('DROP TRIGGER IF EXISTS fin56b_audit_fail');
    }

    expect(
        FinanceiroRubrica::query()->doTenant($tenant->id)->count()
    )->toBe(1);

    expect(fin56bLogs($tenant->id)->count())->toBe(1);
    expect($r->fresh()->getAttributes())->toBe($antes);

    expect(
        $service->inicializarRubricas($tenant->id)
    )->toBe(count(\App\Support\FinanceiroRubricaCatalog::defaults()));
});

test('fin56b ausencia de tabela de auditoria bloqueia escrita', function (): void {
    expect(DB::connection()->getDriverName())->toBe('sqlite');
    expect(DB::connection()->getDatabaseName())->toBe(':memory:');

    $tenant = fin3Tenant('fin56b-schema');

    $service = app(\App\Services\FinanceiroSemanalOperacaoService::class);

    $r = $service->criarRubrica($tenant->id, [
        'codigo' => 'rubrica_schema',
        'nome' => 'Base',
        'natureza' => 'credito',
    ]);

    $schema = DB::connection()->getSchemaBuilder();
    $schema->rename('audit_logs', 'audit_logs_fin56b_test');

    try {
        try {
            $service->atualizarRubrica(
                $tenant->id, $r->id, ['ativo' => false]
            );

            throw new \RuntimeException(
                'A operacao devia ter sido bloqueada.'
            );

        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {

            expect($e->getStatusCode())->toBe(503);
        }

        expect($r->fresh()->ativo)->toBeTrue();

    } finally {
        $schema->rename('audit_logs_fin56b_test', 'audit_logs');
    }

    expect(fin56bLogs($tenant->id)->count())->toBe(1);

    $service->atualizarRubrica(
        $tenant->id, $r->id, ['ativo' => false]
    );

    expect(fin56bLogs($tenant->id)->count())->toBe(2);
});

test('fin56c2c chave idempotente protege semanas e rubricas distintas', function (): void {
    [$tenant, $user, $f, $url] = fin55Preparar($this, 'fin56c2c-chave');
    $headers = fin3Headers();

    $dados = fin3Payload($f, [
        'chave_idempotencia' => 'fin56c2c-pedido-001',
    ]);

    $id = $this->withHeaders($headers)->postJson($url.'/itens', $dados)
        ->assertCreated()->json('data.id');

    $this->withHeaders($headers)->postJson($url.'/itens', $dados)
        ->assertOk()->assertJsonPath('data.id', $id);

    $this->withHeaders($headers)->postJson($url.'/itens', array_replace($dados, [
        'rubrica_id' => $f['comissao']->id,
    ]))->assertUnprocessable()->assertJsonValidationErrors('chave_idempotencia');

    $outra = $this->withHeaders($headers)->postJson('/api/financeiro/semanas', [
        'data' => '2026-11-29',
    ])->assertCreated()->json('data.id');

    $this->withHeaders($headers)->postJson('/api/financeiro/semanas/'.$outra.'/itens', array_replace($dados, [
        'data_referencia' => '2026-11-27',
    ]))->assertUnprocessable()->assertJsonValidationErrors('chave_idempotencia');

    expect(FinanceiroItem::query()->doTenant($tenant->id)->count())->toBe(1);

    expect(
        DB::table('financeiro_item_eventos')
            ->where('tenant_id', $tenant->id)->count()
    )->toBe(1);

    expect(
        \App\Models\FinanceiroApuramento::query()->doTenant($tenant->id)
            ->where('semana_id', $outra)->count()
    )->toBe(0);
});

test('fin56c2c mesma chave pode ser usada por tenants independentes', function (): void {
    [$a, $userA, $f, $url] = fin55Preparar($this, 'fin56c2c-tenant-a');
    $chave = 'fin56c2c-tenant-key';

    $idA = $this->withHeaders(fin3Headers())->postJson($url.'/itens', fin3Payload($f, [
        'chave_idempotencia' => $chave,
    ]))->assertCreated()->json('data.id');

    $this->flushSession();

    $auth = $this->app['auth'];
    $auth->forgetGuards();
    $auth->shouldUse('web');

    $this->assertGuest('web');

    [$b, $userB, $fB, $urlB] = fin55Preparar($this, 'fin56c2c-tenant-b');

    $this->assertAuthenticatedAs($userB, 'web');

    $idB = $this->withHeaders(fin3Headers())->postJson($urlB.'/itens', fin3Payload($fB, [
        'chave_idempotencia' => $chave,
    ]))->assertCreated()->json('data.id');

    expect($idB)->not->toBe($idA);
    expect(FinanceiroItem::findOrFail($idA)->tenant_id)->toBe($a->id);
    expect(FinanceiroItem::findOrFail($idB)->tenant_id)->toBe($b->id);
});

test('fin56c2c leituras semanais executam dentro de uma transacao', function (): void {
    [$tenant, $user, $f, $url] = fin55Preparar($this, 'fin56c2c-leitura');

    $this->withHeaders(fin3Headers())->postJson($url.'/itens', fin3Payload($f))
        ->assertCreated();

    $nivel = DB::connection()->transactionLevel();
    $leituras = [];

    DB::listen(function (\Illuminate\Database\Events\QueryExecuted $q) use (&$leituras): void {
        if (
            preg_match('/^\s*select\b/i', $q->sql) &&
            preg_match('/\bfinanceiro_(semanas|apuramentos|itens|rubricas)\b/i', $q->sql)
        ) {
            $leituras[] = $q->connection->transactionLevel();
        }
    });

    foreach (['resumo', 'itens'] as $endpoint) {

        $leituras = [];

        $this->withHeaders(fin3Headers())->getJson($url.'/'.$endpoint)
            ->assertOk()->assertJsonPath('semana.estado', 'aberta');

        expect(count($leituras))->toBeGreaterThanOrEqual(2);

        foreach ($leituras as $leitura) {
            expect($leitura)->toBeGreaterThan($nivel);
        }

        expect(DB::connection()->transactionLevel())->toBe($nivel);
    }
});

test('fin56c2c resumo provisório rejeita overflow inteiro sem gravar', function (): void {
    expect(DB::connection()->getDriverName())->toBe('sqlite');
    expect(DB::connection()->getDatabaseName())->toBe(':memory:');

    [$tenant, $user, $f, $url] = fin55Preparar($this, 'fin56c2c-overflow');

    $id = $this->withHeaders(fin3Headers())->postJson($url.'/itens', fin3Payload($f, [
        'valor' => '9000000000000.00',
    ]))->assertCreated()->json('data.id');

    // Dados sinteticos exclusivos do teste em memoria.
    $base = FinanceiroItem::findOrFail($id)->getAttributes();
    $quantidade = intdiv(PHP_INT_MAX, 900000000000000) + 1;
    $lote = [];

    for ($i = 1; $i < $quantidade; $i++) {

        $linha = $base;
        $linha['id'] = (string) \Illuminate\Support\Str::uuid();
        $lote[] = $linha;

        if (count($lote) === 25) {
            DB::table('financeiro_itens')->insert($lote);
            $lote = [];
        }
    }

    if ($lote !== []) {
        DB::table('financeiro_itens')->insert($lote);
    }

    $this->withHeaders(fin3Headers())->getJson($url.'/resumo')
        ->assertUnprocessable()->assertJsonValidationErrors('valor');

    expect(
        FinanceiroSemana::findOrFail($f['semana'])->estado
    )->toBe('aberta');

    expect(
        FinanceiroItem::query()->doTenant($tenant->id)->count()
    )->toBe($quantidade);

    expect(
        DB::table('financeiro_item_eventos')
            ->where('tenant_id', $tenant->id)->count()
    )->toBe(1);
});


function fin61Preparar($test, string $slug): array
{
    [$tenant, $user, $f, $url] = fin55cPreparar($test, $slug);

    $test->withHeaders(fin3Headers())
        ->postJson($url.'/conferencia', ['acao' => 'fechar'])
        ->assertOk();

    $id = $test->withHeaders(fin3Headers())
        ->postJson('/api/financeiro/semanas', ['data' => '2026-11-23'])
        ->assertCreated()->json('data.id');

    $f['destino'] = $id;

    return [
        $tenant,
        $user,
        $f,
        '/api/financeiro/semanas/'.$id.'/itens',
    ];
}

function fin61Payload(array $f, array $extra = []): array
{
    return array_replace(fin3Payload($f, [
        'valor' => '25.01',
        'data_referencia' => '2026-11-23',
        'chave_idempotencia' => 'fin61-regularizacao-001',
        'regularizacao' => [
            'data_origem' => '2026-11-20',
            'motivo' => 'Ajuste de receita',
        ],
    ]), $extra);
}

function fin61Origem(array $f): array
{
    $a = \App\Models\FinanceiroApuramento::query()
        ->where('semana_id', $f['semana'])->sole();

    $ids = DB::table('financeiro_itens')
        ->where('apuramento_id', $a->id)->pluck('id');

    return [
        FinanceiroSemana::findOrFail($f['semana'])->getAttributes(),
        $a->getAttributes(),
        DB::table('financeiro_itens')
            ->whereIn('id', $ids)->orderBy('id')->get()->toJson(),
        DB::table('financeiro_item_eventos')
            ->whereIn('item_id', $ids)->orderBy('id')->get()->toJson(),
        DB::table('financeiro_semana_eventos')
            ->where('semana_id', $f['semana'])
            ->orderBy('id')->get()->toJson(),
    ];
}

test('fin61 credito e desconto preservam origem e repeticao', function (): void {
    [$t, $u, $f, $url] = fin61Preparar($this, 'fin61-ambos');

    $antes = fin61Origem($f);
    $payload = fin61Payload($f);

    $id = $this->withHeaders(fin3Headers())->postJson($url, $payload)
        ->assertCreated()
        ->assertJsonPath('data.detalhes.regularizacao.semana_id', $f['semana'])
        ->assertJsonPath('data.detalhes.regularizacao.motivo', 'Ajuste de receita')
        ->json('data.id');

    $this->withHeaders(fin3Headers())->postJson($url, $payload)
        ->assertOk()->assertJsonPath('data.id', $id);

    $this->withHeaders(fin3Headers())
        ->postJson($url, array_replace($payload, ['valor' => '25.02']))
        ->assertUnprocessable();

    $this->withHeaders(fin3Headers())->postJson($url, fin61Payload($f, [
        'rubrica_id' => $f['comissao']->id,
        'valor' => '5.01',
        'chave_idempotencia' => 'fin61-regularizacao-002',
    ]))->assertCreated();

    $this->withHeaders(fin3Headers())
        ->getJson('/api/financeiro/semanas/'.$f['destino'].'/resumo')
        ->assertOk()
        ->assertJsonPath('totais.creditos', '25.01')
        ->assertJsonPath('totais.descontos', '5.01')
        ->assertJsonPath('totais.saldo', '20.00');

    expect(fin61Origem($f))->toBe($antes);

    $evento = DB::table('financeiro_item_eventos')
        ->where('item_id', $id)->where('acao', 'criado')->sole();

    $snapshot = json_decode(
        $evento->dados_depois, true, 512, JSON_THROW_ON_ERROR
    );

    expect(
        json_decode($snapshot['detalhes'], true)['regularizacao']['semana_id']
    )->toBe($f['semana']);
});

test('fin61 rejeita origem inexistente aberta futura e motivo vazio', function (): void {
    [$t, $u, $f, $url] = fin61Preparar($this, 'fin61-invalida');

    $this->withHeaders(fin3Headers())
        ->postJson('/api/financeiro/semanas', ['data' => '2026-11-09'])
        ->assertCreated();

    $antes = DB::table('financeiro_itens')->count();

    foreach (['2026-11-10', '2026-10-01', '2026-11-23', '2026-12-01'] as $data) {
        $this->withHeaders(fin3Headers())->postJson($url, fin61Payload($f, [
            'regularizacao' => [
                'data_origem' => $data,
                'motivo' => 'Teste',
            ],
        ]))->assertUnprocessable();
    }

    $this->withHeaders(fin3Headers())->postJson($url, fin61Payload($f, [
        'regularizacao' => [
            'data_origem' => '2026-11-20',
            'motivo' => '   ',
        ],
    ]))->assertUnprocessable();

    $p = fin61Payload($f);
    unset($p['chave_idempotencia']);

    $this->withHeaders(fin3Headers())->postJson($url, $p)
        ->assertUnprocessable();

    $this->withHeaders(fin3Headers())
        ->postJson(
            '/api/financeiro/semanas/'.$f['semana'].'/itens',
            fin61Payload($f, ['data_referencia' => '2026-11-20'])
        )->assertUnprocessable();

    expect(DB::table('financeiro_itens')->count())->toBe($antes);
});

test('fin61 exige apuramento fechado do proprio motorista e tenant', function (): void {
    [$t, $u, $f, $url] = fin61Preparar($this, 'fin61-tenant');

    $other = fin3Tenant('fin61-estranho');
    $m = fin3Motorista($other);

    $this->withHeaders(fin3Headers())->postJson($url, fin61Payload($f, [
        'motorista_id' => $m->id,
    ]))->assertNotFound();

    $m = new Motorista([
        'nome_completo' => 'Outro motorista',
        'nif' => '987654321',
        'email' => 'outro@fin61.test',
    ]);

    $m->tenant_id = $t->id;
    $m->save();

    $this->withHeaders(fin3Headers())->postJson($url, fin61Payload($f, [
        'motorista_id' => $m->id,
    ]))->assertUnprocessable();

    $this->withHeaders(fin3Headers())->postJson($url, fin61Payload($f, [
        'regularizacao' => [
            'data_origem' => '2026-11-20',
            'motivo' => 'Teste',
            'semana_id' => $f['semana'],
        ],
    ]))->assertUnprocessable();
});

test('fin61 edicao conserva referencia e nao permite transformar historico', function (): void {
    [$t, $u, $f, $url] = fin61Preparar($this, 'fin61-edicao');

    $id = $this->withHeaders(fin3Headers())
        ->postJson($url, fin61Payload($f))
        ->assertCreated()->json('data.id');

    $orig = FinanceiroItem::findOrFail($id)->detalhes['regularizacao'];

    $itemUrl = '/api/financeiro/itens/'.$id;

    $this->withHeaders(fin3Headers())->patchJson($itemUrl, [
        'valor' => '26.00',
        'detalhes' => null,
    ])->assertOk();

    expect(
        FinanceiroItem::findOrFail($id)->detalhes['regularizacao']
    )->toBe($orig);

    $this->withHeaders(fin3Headers())->patchJson($itemUrl, [
        'regularizacao' => null,
    ])->assertUnprocessable();

    $this->withHeaders(fin3Headers())->patchJson($itemUrl, [
        'detalhes' => [
            'regularizacao' => ['motivo' => 'Falsificado'],
        ],
    ])->assertUnprocessable();

    expect(
        FinanceiroItem::findOrFail($id)->detalhes['regularizacao']
    )->toBe($orig);
});

test('fin61 rollback da auditoria nao cria apuramento ou regularizacao', function (): void {
    [$t, $u, $f, $url] = fin61Preparar($this, 'fin61-auditoria');

    $antes = fin61Origem($f);
    $n = DB::table('financeiro_itens')->count();

    DB::unprepared(
        "CREATE TRIGGER fin61_fail
        BEFORE INSERT ON financeiro_item_eventos
        BEGIN
            SELECT RAISE(ABORT, 'FIN61_TEST_AUDIT');
        END"
    );

    try {
        expect(fn () =>
            app(\App\Services\FinanceiroSemanalOperacaoService::class)
                ->criarItem(
                    $t->id,
                    $f['destino'],
                    fin61Payload($f),
                    $u->id
                )
        )->toThrow(\Illuminate\Database\QueryException::class);

    } finally {
        DB::unprepared('DROP TRIGGER IF EXISTS fin61_fail');
    }

    expect(DB::table('financeiro_itens')->count())->toBe($n);

    expect(
        DB::table('financeiro_apuramentos')
            ->where('semana_id', $f['destino'])->count()
    )->toBe(0);

    expect(fin61Origem($f))->toBe($antes);
});


function fin7Url(array $f,string $formato): string
{
    return '/api/financeiro/semanas/'
        .$f['semana'].'/exportar/'.$formato;
}

function fin7Snapshot(string $tenant): array
{
    $out = [];

    foreach ([
        'financeiro_semanas',
        'financeiro_apuramentos',
        'financeiro_itens',
        'financeiro_item_eventos',
        'financeiro_semana_eventos',
        'financeiro_item_imputacoes',
        'financeiro_obrigacoes',
        'financeiro_lancamentos',
        'financeiro_pagamentos',
    ] as $table) {
        $out[$table] = DB::table($table)
            ->where('tenant_id',$tenant)
            ->orderBy('id')->get()->toJson();
    }

    return $out;
}

test('fin7 xlsx real numerico protegido e com regularizacoes', function (): void {

    [$t,$u,$f,$url] = fin61Preparar($this,'fin7-xlsx');

    $this->withHeaders(fin3Headers())
        ->postJson($url,fin61Payload($f,[
            'descricao'=>'=1+1',
        ]))
        ->assertCreated();

    $antes = fin7Snapshot($t->id);

    $response = $this->withHeaders(fin3Headers())
        ->get('/api/financeiro/semanas/'.$f['destino'].'/exportar/xlsx')
        ->assertOk()
        ->assertHeader(
            'Content-Type',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'
        );

    $bytes = $response->getContent();

    expect(str_starts_with($bytes,"PK\x03\x04"))->toBeTrue();

    expect($bytes)
        ->toContain('[Content_Types].xml')
        ->toContain('xl/workbook.xml')
        ->toContain('xl/worksheets/sheet5.xml')
        ->toContain('<v>25.01</v>')
        ->toContain(
            '<c r="G2" s="0" t="inlineStr"><is><t xml:space="preserve">=1+1'
            ."\n"
            .'Regularização: semana 47/2026 — Ajuste de receita</t></is></c>'
        )
        ->toContain('Ajuste de receita')
        ->toContain('Provisório');

    expect(str_contains($bytes,'<f>'))->toBeFalse();

    expect(
        $response->headers->get('Cache-Control')
    )->toContain('no-store');

    expect(fin7Snapshot($t->id))->toBe($antes);
});

test('fin7 pdf legivel com valores e sem efeitos financeiros', function (): void {

    [$t,$u,$f,$url] = fin55Preparar($this,'fin7-pdf');

    $this->withHeaders(fin3Headers())
        ->postJson($url.'/itens',fin3Payload($f,[
            'valor'=>'100.01',
        ]))
        ->assertCreated();

    $antes = fin7Snapshot($t->id);

    $r = $this->withHeaders(fin3Headers())
        ->get(fin7Url($f,'pdf'))
        ->assertOk()
        ->assertHeader('Content-Type','application/pdf');

    $bytes = $r->getContent();

    expect(str_starts_with($bytes,'%PDF-'))->toBeTrue();

    $texto = (new \Smalot\PdfParser\Parser())
        ->parseContent($bytes)->getText();

    expect($texto)->toContain('FrotaPro');

    expect(
        preg_match('/100[,.]01/',$texto)
    )->toBe(1);

    expect(
        $r->headers->get('Content-Disposition')
    )->toContain('.pdf');

    expect(fin7Snapshot($t->id))->toBe($antes);
});

test('fin7 exportacoes exigem autenticacao', function (): void {

    $id = (string)\Illuminate\Support\Str::uuid();

    foreach (['xlsx','pdf'] as $formato) {

        $this->withHeaders(fin3Headers())
            ->get('/api/financeiro/semanas/'.$id.'/exportar/'.$formato)
            ->assertUnauthorized();
    }
});

test('fin7 exportacoes exigem permissao financeira', function (): void {

    $t = fin3Tenant('fin7-sem-permissao');

    fin3Login($this,fin3User($t,'nenhum'));

    $id = (string)\Illuminate\Support\Str::uuid();

    foreach (['xlsx','pdf'] as $formato) {

        $this->withHeaders(fin3Headers())
            ->get('/api/financeiro/semanas/'.$id.'/exportar/'.$formato)
            ->assertForbidden();
    }
});

test('fin7 perfil consulta exporta apenas semanas do proprio tenant', function (): void {

    [$t,$u,$f,$url] = fin55Preparar($this,'fin7-perfil');

    $other = fin3Tenant('fin7-outro-tenant');

    $s = new FinanceiroSemana([
        'ano_iso'=>2026,
        'numero_semana'=>47,
        'data_inicio'=>'2026-11-16',
        'data_fim'=>'2026-11-22',
        'estado'=>'aberta',
    ]);

    $s->tenant_id = $other->id;
    $s->save();

    $this->flushSession();

    $auth = $this->app['auth'];

    $auth->forgetGuards();
    $auth->shouldUse('web');

    $this->assertGuest('web');

    fin3Login($this,fin3User($t,'visualizar'));

    $this->withHeaders(fin3Headers())
        ->get(fin7Url($f,'xlsx'))
        ->assertOk();

    foreach (['xlsx','pdf'] as $formato) {

        $this->withHeaders(fin3Headers())
            ->get('/api/financeiro/semanas/'.$s->id.'/exportar/'.$formato)
            ->assertNotFound();
    }

    $this->withHeaders(fin3Headers())
        ->get(fin7Url($f,'csv'))
        ->assertNotFound();
});
