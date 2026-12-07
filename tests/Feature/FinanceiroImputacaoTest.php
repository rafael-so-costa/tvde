<?php

use App\Models\Permission;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Models\UserPermission;
use App\Services\FinanceiroImputacaoService;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;

uses(RefreshDatabase::class);

function fin6b3Row(string $table, array $data): string
{
    $id = (string) Str::uuid();
    DB::table($table)->insert(['id' => $id] + $data);
    return $id;
}

function fin6b3User(Tenant $tenant, string $nivel): User
{
    $user = User::factory()->create(['ativo' => true]);

    TenantUser::create([
        'tenant_id' => $tenant->id,
        'user_id' => $user->id,
        'status' => 'ativo',
        'principal' => true,
    ]);

    $p = Permission::firstOrCreate(
        ['codigo' => 'financeiro'],
        ['modulo' => 'financeiro', 'nome' => 'Financeiro']
    );

    UserPermission::create([
        'user_id' => $user->id,
        'tenant_id' => $tenant->id,
        'permission_id' => $p->id,
        'nivel' => $nivel,
    ]);

    return $user;
}

function fin6b3Fixture(string $slug): array
{
    $t = Tenant::create(['nome' => $slug, 'slug' => $slug, 'ativo' => true]);
    $scope = ['tenant_id' => $t->id];

    $empresa = fn (string $nome, bool $ativo) => fin6b3Row('empresas', $scope + [
        'nome_empresa' => $nome,
        'nif' => '123456789',
        'ativo' => $ativo,
    ]);

    $a = $empresa('Alfa', true);
    $b = $empresa('Beta', true);
    $inactive = $empresa('Inativa', false);

    $semana = fin6b3Row('financeiro_semanas', $scope + [
        'ano_iso' => 2026,
        'numero_semana' => 47,
        'data_inicio' => '2026-11-16',
        'data_fim' => '2026-11-22',
    ]);

    $motorista = fin6b3Row('motoristas', $scope + [
        'nome_completo' => 'Motorista teste',
    ]);

    $apuramento = fin6b3Row('financeiro_apuramentos', $scope + [
        'semana_id' => $semana,
        'motorista_id' => $motorista,
    ]);

    $credito = fin6b3Row('financeiro_rubricas', $scope + [
        'codigo' => 'credito',
        'nome' => 'Credito',
        'natureza' => 'credito',
    ]);

    $desconto = fin6b3Row('financeiro_rubricas', $scope + [
        'codigo' => 'desconto',
        'nome' => 'Desconto',
        'natureza' => 'desconto',
    ]);

    $item = fn ($rubrica, $valor) => fin6b3Row('financeiro_itens', $scope + [
        'apuramento_id' => $apuramento,
        'rubrica_id' => $rubrica,
        'valor' => $valor,
        'descricao' => 'Teste',
        'data_referencia' => '2026-11-20',
    ]);

    return [
        'tenant' => $t,
        'a' => $a,
        'b' => $b,
        'inactive' => $inactive,
        'semana' => $semana,
        'apuramento' => $apuramento,
        'item' => $item($credito, '650.00'),
        'outro' => $item($desconto, '100.00'),
        'user' => fin6b3User($t, 'configurar'),
    ];
}

function fin6b3Assign(
    array $f,
    ?string $empresa = null,
    ?string $item = null,
    string $motivo = 'Confirmado pelo gestor',
    ?User $actor = null
): object {
    return app(FinanceiroImputacaoService::class)->atribuir(
        $f['tenant']->id,
        $item ?? $f['item'],
        $empresa ?? $f['a'],
        $motivo,
        $actor ?? $f['user']
    );
}

function fin6b3Events(array $f)
{
    return DB::table('financeiro_item_eventos')
        ->where('tenant_id', $f['tenant']->id)
        ->where('item_id', $f['item']);
}

function fin6b3Status(callable $fn, int $status): void
{
    try {
        $fn();
    } catch (HttpException $e) {
        expect($e->getStatusCode())->toBe($status);
        return;
    }

    throw new RuntimeException('Excecao HTTP esperada.');
}

test('fin6b3 conserva movimentos legados sem imputacao automatica', function (): void {
    $f = fin6b3Fixture('fin6b3-legado');

    expect(DB::table('financeiro_item_imputacoes')->count())->toBe(0)
        ->and(DB::table('financeiro_itens')->where('tenant_id', $f['tenant']->id)->count())->toBe(2)
        ->and(DB::table('financeiro_apuramentos')->where('id', $f['apuramento'])->value('saldo_liquido'))->toBeNull();
});

test('fin6b3 permite empresas diferentes no mesmo apuramento sem modificar valores', function (): void {
    $f = fin6b3Fixture('fin6b3-duas');

    $antes = DB::table('financeiro_itens')->orderBy('id')->get()->toJson();
    $apuramento = DB::table('financeiro_apuramentos')->where('id', $f['apuramento'])->first();

    $a = fin6b3Assign($f);
    $b = fin6b3Assign($f, $f['b'], $f['outro']);

    expect($a->empresa_id)->toBe($f['a'])
        ->and($b->empresa_id)->toBe($f['b'])
        ->and($a->atribuido_por)->toBe($f['user']->id)
        ->and(DB::table('financeiro_itens')->orderBy('id')->get()->toJson())->toBe($antes);

    expect(DB::table('financeiro_apuramentos')->where('id', $f['apuramento'])->first())->toEqual($apuramento);
});

test('fin6b3 altera imputacao com auditoria e repeticao idempotente', function (): void {
    $f = fin6b3Fixture('fin6b3-audit');

    $a = fin6b3Assign($f);
    $b = fin6b3Assign($f, $f['b'], motivo: 'Correcao confirmada');
    $c = fin6b3Assign($f, $f['b'], motivo: 'Correcao confirmada');

    $evento = fin6b3Events($f)->where('acao', 'imputacao_alterada')->first();

    expect($b->id)->toBe($a->id)
        ->and($c->id)->toBe($a->id)
        ->and(fin6b3Events($f)->count())->toBe(2)
        ->and($evento->user_id)->toBe($f['user']->id)
        ->and(json_decode($evento->dados_antes, true)['empresa_id'])->toBe($f['a'])
        ->and(json_decode($evento->dados_depois, true)['empresa_id'])->toBe($f['b'])
        ->and(json_decode($evento->dados_depois, true)['motivo'])->toBe('Correcao confirmada');
});

test('fin6b3 rejeita empresa e movimento de outro tenant', function (): void {
    $a = fin6b3Fixture('fin6b3-tenant-a');
    $b = fin6b3Fixture('fin6b3-tenant-b');

    expect(fn () => fin6b3Assign($a, $b['a']))->toThrow(ModelNotFoundException::class);
    expect(fn () => fin6b3Assign($a, item: $b['item']))->toThrow(ModelNotFoundException::class);

    expect(DB::table('financeiro_item_imputacoes')->count())->toBe(0);
});

test('fin6b3 aplica chaves compostas e unicidade na base de dados', function (): void {
    $a = fin6b3Fixture('fin6b3-fk-a');
    $b = fin6b3Fixture('fin6b3-fk-b');

    $dados = [
        'tenant_id' => $a['tenant']->id,
        'item_id' => $a['item'],
        'empresa_id' => $a['a'],
        'motivo' => 'Teste',
    ];

    foreach ([
        ['empresa_id' => $b['a']],
        ['item_id' => $b['item']],
        ['empresa_id' => (string) Str::uuid()],
    ] as $override) {
        expect(fn () => fin6b3Row(
            'financeiro_item_imputacoes',
            array_replace($dados, $override)
        ))->toThrow(QueryException::class);
    }

    $id = fin6b3Row('financeiro_item_imputacoes', $dados);

    expect(fn () => fin6b3Row(
        'financeiro_item_imputacoes', $dados
    ))->toThrow(QueryException::class);

    expect(fn () => DB::table('financeiro_item_imputacoes')
        ->where('id', $id)->update(['empresa_id' => $b['a']])
    )->toThrow(QueryException::class);

    expect(fn () => DB::table('empresas')
        ->where('id', $a['a'])->delete()
    )->toThrow(QueryException::class);

    expect(fn () => DB::table('financeiro_itens')
        ->where('id', $a['item'])->delete()
    )->toThrow(QueryException::class);

    expect(DB::table('financeiro_item_imputacoes')->count())->toBe(1);
});

test('fin6b3 permite conferencia mas protege semanas validadas e fechadas e movimentos anulados', function (): void {
    $f = fin6b3Fixture('fin6b3-estados');

    $semana = DB::table('financeiro_semanas')->where('id', $f['semana']);

    $semana->update(['estado' => 'em_conferencia']);
    fin6b3Assign($f);

    foreach (['validada', 'fechada', 'arquivada'] as $estado) {
        $semana->update(['estado' => $estado]);
        expect(fn () => fin6b3Assign($f, $f['b']))->toThrow(ValidationException::class);
    }

    $semana->update(['estado' => 'aberta']);

    DB::table('financeiro_itens')->where('id', $f['item'])
        ->update(['estado' => 'anulado']);

    expect(fn () => fin6b3Assign($f, $f['b']))->toThrow(ValidationException::class);

    expect(DB::table('financeiro_item_imputacoes')->value('empresa_id'))->toBe($f['a'])
        ->and(fin6b3Events($f)->count())->toBe(1);
});

test('fin6b3 rejeita motivo vazio e empresa inativa', function (): void {
    $f = fin6b3Fixture('fin6b3-invalido');

    expect(fn () => fin6b3Assign($f, motivo: '   '))->toThrow(ValidationException::class);
    expect(fn () => fin6b3Assign($f, motivo: str_repeat('x', 2001)))->toThrow(ValidationException::class);
    expect(fn () => fin6b3Assign($f, $f['inactive']))->toThrow(ValidationException::class);

    expect(DB::table('financeiro_item_imputacoes')->count())->toBe(0);
});

test('fin6b3 exige permissao configurar e acesso ao tenant', function (): void {
    $a = fin6b3Fixture('fin6b3-auth-a');
    $b = fin6b3Fixture('fin6b3-auth-b');

    $viewer = fin6b3User($a['tenant'], 'visualizar');

    fin6b3Status(fn () => fin6b3Assign($a, actor: $viewer), 403);
    fin6b3Status(fn () => fin6b3Assign($a, actor: $b['user']), 403);

    expect(DB::table('financeiro_item_imputacoes')->count())->toBe(0);
});

test('fin6b3 reverte criacao e alteracao quando auditoria falha', function (): void {
    $f = fin6b3Fixture('fin6b3-rollback');

    $trigger = "CREATE TRIGGER fin6b3_abort BEFORE INSERT ON financeiro_item_eventos BEGIN SELECT RAISE(ABORT, 'audit failure'); END";

    DB::unprepared($trigger);

    expect(fn () => fin6b3Assign($f))->toThrow(QueryException::class);
    expect(DB::table('financeiro_item_imputacoes')->count())->toBe(0);

    DB::unprepared('DROP TRIGGER fin6b3_abort');

    fin6b3Assign($f);

    DB::unprepared($trigger);

    expect(fn () => fin6b3Assign($f, $f['b']))->toThrow(QueryException::class);

    expect(DB::table('financeiro_item_imputacoes')->value('empresa_id'))->toBe($f['a'])
        ->and(fin6b3Events($f)->count())->toBe(1);

    DB::unprepared('DROP TRIGGER fin6b3_abort');
});

test('fin6b3 bloqueia servico sem migration registada', function (): void {
    $f = fin6b3Fixture('fin6b3-schema');

    DB::table('migrations')->where(
        'migration',
        '2026_12_06_210001_create_financeiro_item_imputacoes_table'
    )->delete();

    fin6b3Status(fn () => fin6b3Assign($f), 503);

    expect(DB::table('financeiro_item_imputacoes')->count())->toBe(0);
});


function fin6b3bLogin($test, User $user): void
{
    $user->forceFill(['password' => \Illuminate\Support\Facades\Hash::make('SenhaTeste123!')])->save();
    $test->postJson('/login', ['email' => $user->email, 'password' => 'SenhaTeste123!'])->assertOk();
    $test->withHeaders(['Origin' => 'http://localhost:8000', 'Referer' => 'http://localhost:8000/', 'Accept' => 'application/json']);
}

function fin6b3bUrl(array $f): string
{
    return '/api/financeiro/itens/'.$f['item'].'/imputacao';
}

function fin6b3bContrato(array $f, string $empresa, array $override = []): string
{
    return fin6b3Row('contratos', array_replace([
        'tenant_id' => $f['tenant']->id,
        'motorista_id' => DB::table('financeiro_apuramentos')->where('id', $f['apuramento'])->value('motorista_id'),
        'empresa_id' => $empresa, 'tipo' => 'teste_contratual', 'status' => 'assinado',
        'data_inicio' => '2026-11-16', 'data_fim' => '2026-11-20', 'data_assinatura' => '2026-11-16 12:00:00',
    ], $override));
}

test('fin6b3b api exige autenticacao e permissao', function (): void {
    $f = fin6b3Fixture('fin6b3b-auth'); $url = fin6b3bUrl($f);
    $this->getJson($url)->assertUnauthorized();
    $this->patchJson($url, [])->assertUnauthorized();
    fin6b3bLogin($this, fin6b3User($f['tenant'], 'nenhum'));
    $this->getJson($url)->assertForbidden();
    $this->patchJson($url, [])->assertForbidden();
});

test('fin6b3b consulta nao autoriza escrita', function (): void {
    $f = fin6b3Fixture('fin6b3b-view');
    fin6b3bLogin($this, fin6b3User($f['tenant'], 'visualizar'));
    $url = fin6b3bUrl($f);
    $this->getJson($url)->assertOk()->assertJsonPath('data.editavel', false)->assertJsonCount(3, 'data.empresas');
    $this->patchJson($url, ['empresa_id' => $f['a'], 'motivo' => 'Teste'])->assertForbidden();
    expect(DB::table('financeiro_item_imputacoes')->count())->toBe(0);
});

test('fin6b3b contexto filtra contratos por data estado motorista e tenant', function (): void {
    $f = fin6b3Fixture('fin6b3b-evidencia'); $b = fin6b3Fixture('fin6b3b-externo');
    fin6b3bContrato($f, $f['a']);
    fin6b3bContrato($f, $f['a']);
    fin6b3bContrato($f, $f['b'], ['data_fim' => '2026-11-19']);
    fin6b3bContrato($f, $f['b'], ['data_inicio' => '2026-11-21', 'data_fim' => null]);
    fin6b3bContrato($f, $f['b'], ['status' => 'rascunho']);
    fin6b3bContrato($f, $f['b'], ['status' => 'encerrado']);
    fin6b3bContrato($f, $f['b'], ['data_assinatura' => null]);
    fin6b3bContrato($f, $f['b'], ['data_assinatura' => '2026-11-21 12:00:00']);
    fin6b3bContrato($f, $f['b'], ['motorista_id' => null]);
    fin6b3bContrato($f, $b['a']);
    fin6b3bLogin($this, $f['user']);
    $data = $this->getJson(fin6b3bUrl($f))->assertOk()->assertJsonPath('data.data_referencia', '2026-11-20')
        ->assertJsonPath('data.confirmacao_manual_obrigatoria', true)->assertJsonPath('data.imputacao', null)->json('data');
    $e = collect($data['empresas'])->keyBy('id');
    expect($e->count())->toBe(3)->and($e[$f['a']]['tipos_contrato_encontrados'])->toBe(['teste_contratual'])
        ->and($e[$f['b']]['tipos_contrato_encontrados'])->toBe([])->and($e->has($b['a']))->toBeFalse();
    expect(DB::table('financeiro_item_imputacoes')->count())->toBe(0);
});

test('fin6b3b apresenta varias empresas e inativas sem atribuir automaticamente', function (): void {
    $f = fin6b3Fixture('fin6b3b-varias');
    foreach ([$f['a'], $f['b'], $f['inactive']] as $id) fin6b3bContrato($f, $id, ['data_fim' => null]);
    fin6b3bLogin($this, $f['user']);
    $data = $this->getJson(fin6b3bUrl($f))->assertOk()->assertJsonPath('data.imputacao', null)->json('data');
    $e = collect($data['empresas'])->keyBy('id');
    expect($e[$f['a']]['tipos_contrato_encontrados'])->toBe(['teste_contratual'])
        ->and($e[$f['b']]['tipos_contrato_encontrados'])->toBe(['teste_contratual'])
        ->and($e[$f['inactive']]['ativo'])->toBeFalse();
});

test('fin6b3b atribuicao manual sem contrato exige motivo e preserva valores', function (): void {
    $f = fin6b3Fixture('fin6b3b-manual'); fin6b3bLogin($this, $f['user']); $url = fin6b3bUrl($f);
    $this->patchJson($url, ['empresa_id' => $f['a']])->assertUnprocessable();
    $this->patchJson($url, ['empresa_id' => $f['a'], 'motivo' => 'Confirmacao documental'])->assertOk()->assertJsonPath('data.empresa_id', $f['a']);
    $this->getJson($url)->assertOk()->assertJsonPath('data.imputacao.empresa_id', $f['a']);
    $this->patchJson($url, ['empresa_id' => $f['b'], 'motivo' => 'Correcao confirmada'])->assertOk()->assertJsonPath('data.empresa_id', $f['b']);
    expect(fin6b3Events($f)->count())->toBe(2)
        ->and((float) DB::table('financeiro_itens')->where('id', $f['item'])->value('valor'))->toBe(650.0);
});

test('fin6b3b protege tenant campos e empresa inativa', function (): void {
    $f = fin6b3Fixture('fin6b3b-seg-a'); $b = fin6b3Fixture('fin6b3b-seg-b'); fin6b3bLogin($this, $f['user']);
    $url = fin6b3bUrl($f); $dados = ['empresa_id' => $f['a'], 'motivo' => 'Teste'];
    $this->getJson(fin6b3bUrl($b))->assertNotFound();
    $this->patchJson(fin6b3bUrl($b), $dados)->assertNotFound();
    $this->patchJson($url, array_replace($dados, ['empresa_id' => $b['a']]))->assertNotFound();
    $this->patchJson($url, array_replace($dados, ['empresa_id' => $f['inactive']]))->assertUnprocessable();
    $this->patchJson($url, $dados + ['valor' => '1.00'])->assertUnprocessable();
    $this->getJson($url.'?tenant_id='.$b['tenant']->id)->assertUnprocessable();
    expect(DB::table('financeiro_item_imputacoes')->count())->toBe(0);
});

test('fin6b3b preserva consulta de semana fechada e impede alteracao e eliminacao', function (): void {
    $f = fin6b3Fixture('fin6b3b-fecho'); fin6b3bLogin($this, $f['user']); $url = fin6b3bUrl($f);
    $this->patchJson($url, ['empresa_id' => $f['a'], 'motivo' => 'Teste'])->assertOk();
    DB::table('financeiro_semanas')->where('id', $f['semana'])->update(['estado' => 'fechada']);
    $this->getJson($url)->assertOk()->assertJsonPath('data.editavel', false)->assertJsonPath('data.imputacao.empresa_id', $f['a']);
    $this->patchJson($url, ['empresa_id' => $f['b'], 'motivo' => 'Teste'])->assertUnprocessable();
    $this->deleteJson($url)->assertStatus(405);
    expect(fin6b3Events($f)->count())->toBe(1);
});

test('fin6b3b api sem migration nao bloqueia apuramento existente', function (): void {
    $f = fin6b3Fixture('fin6b3b-schema'); fin6b3bLogin($this, $f['user']); $url = fin6b3bUrl($f);
    DB::table('migrations')->where('migration', '2026_12_06_210001_create_financeiro_item_imputacoes_table')->delete();
    $this->getJson($url)->assertStatus(503);
    $this->patchJson($url, ['empresa_id' => $f['a'], 'motivo' => 'Teste'])->assertStatus(503);
    $this->getJson('/api/financeiro/semanas?ano=2026')->assertOk();
});


function fin6b4Preparar(array $f, ?User $actor = null): array
{
    return app(\App\Services\FinanceiroObrigacaoService::class)
        ->preparar($f['tenant']->id, $f['semana'], $actor ?? $f['user']);
}

function fin6b4Gerar(array $f, string $hash, ?User $actor = null): array
{
    return app(\App\Services\FinanceiroObrigacaoService::class)
        ->gerar($f['tenant']->id, $f['semana'], $actor ?? $f['user'], $hash);
}

function fin6b4Atribuir(array $f, bool $mesma = false): void
{
    fin6b3Assign($f);
    fin6b3Assign($f, $mesma ? $f['a'] : $f['b'], $f['outro']);
}

function fin6b4Validar(array $f, bool $fechar = true): void
{
    $service = app(\App\Services\FinanceiroSemanalOperacaoService::class);

    foreach (
        $fechar
            ? ['iniciar', 'validar', 'fechar']
            : ['iniciar', 'validar']
        as $acao
    ) {
        $service->alterarConferencia(
            $f['tenant']->id,
            $f['semana'],
            $acao,
            null,
            $f['user']->id
        );
    }
}

function fin6b4Grupo(array $plano, string $empresa): array
{
    return collect($plano['grupos'])->firstWhere('empresa_id', $empresa);
}

test('fin6b4 gera obrigacoes por empresa sem alterar apuramento ou tesouraria', function (): void {
    $f = fin6b3Fixture('fin6b4-grupos');
    fin6b4Atribuir($f);
    fin6b4Validar($f);

    $antes = DB::table('financeiro_itens')->orderBy('id')->get()->toJson();
    $apuramento = DB::table('financeiro_apuramentos')
        ->where('id', $f['apuramento'])->first();

    $p = fin6b4Preparar($f);

    expect(DB::table('financeiro_obrigacoes')->count())->toBe(0)
        ->and($p['saldo_liquido'])->toBe('550.00')
        ->and(fin6b4Grupo($p, $f['a'])['saldo_liquido'])->toBe('650.00')
        ->and(fin6b4Grupo($p, $f['a'])['natureza'])->toBe('a_pagar')
        ->and(fin6b4Grupo($p, $f['b'])['saldo_liquido'])->toBe('-100.00')
        ->and(fin6b4Grupo($p, $f['b'])['natureza'])->toBe('a_receber');

    $r = fin6b4Gerar($f, $p['plano_sha256']);

    expect(count($r['obrigacoes']))->toBe(2)
        ->and($r['liquidacao_disponivel'])->toBeFalse()
        ->and(DB::table('financeiro_itens')->orderBy('id')->get()->toJson())->toBe($antes)
        ->and(DB::table('financeiro_lancamentos')->count())->toBe(0)
        ->and(DB::table('financeiro_pagamentos')->count())->toBe(0)
        ->and(DB::table('financeiro_apuramentos')
            ->where('id', $f['apuramento'])->first())->toEqual($apuramento);

    $row = DB::table('financeiro_obrigacoes')
        ->where('empresa_id', $f['a'])->first();

    expect($row->confirmado_por)->toBe($f['user']->id)
        ->and(json_decode($row->snapshot, true)[0]['item_id'])->toBe($f['item']);
});

test('fin6b4 saldo global zero nao compensa empresas distintas', function (): void {
    $f = fin6b3Fixture('fin6b4-global-zero');

    DB::table('financeiro_itens')->where('id', $f['outro'])
        ->update(['valor' => '650.00']);

    fin6b4Atribuir($f);
    fin6b4Validar($f);

    $p = fin6b4Preparar($f);

    expect($p['saldo_liquido'])->toBe('0.00')
        ->and(fin6b4Grupo($p, $f['a'])['saldo_liquido'])->toBe('650.00')
        ->and(fin6b4Grupo($p, $f['b'])['saldo_liquido'])->toBe('-650.00');

    expect(count(fin6b4Gerar($f, $p['plano_sha256'])['obrigacoes']))->toBe(2);
});

test('fin6b4 regista grupo de saldo zero na mesma empresa', function (): void {
    $f = fin6b3Fixture('fin6b4-zero');

    DB::table('financeiro_itens')->where('id', $f['outro'])
        ->update(['valor' => '650.00']);

    fin6b4Atribuir($f, true);
    fin6b4Validar($f);

    $p = fin6b4Preparar($f);

    expect(count($p['grupos']))->toBe(1)
        ->and($p['grupos'][0]['natureza'])->toBe('saldo_zero');

    fin6b4Gerar($f, $p['plano_sha256']);

    expect(DB::table('financeiro_obrigacoes')->value('natureza'))->toBe('saldo_zero')
        ->and(DB::table('financeiro_pagamentos')->count())->toBe(0);
});

test('fin6b4 bloqueia todo o plano quando falta imputacao', function (): void {
    $f = fin6b3Fixture('fin6b4-falta');

    fin6b3Assign($f);
    fin6b4Validar($f);

    expect(fn () => fin6b4Preparar($f))->toThrow(ValidationException::class);

    expect(fn () => fin6b4Gerar($f, str_repeat('a', 64)))
        ->toThrow(ValidationException::class);

    expect(DB::table('financeiro_obrigacoes')->count())->toBe(0);
});

test('fin6b4 permite previsualizar validada mas exige fecho para gerar', function (): void {
    $f = fin6b3Fixture('fin6b4-estados');

    fin6b4Atribuir($f);

    expect(fn () => fin6b4Preparar($f))->toThrow(ValidationException::class);

    fin6b4Validar($f, false);

    $p = fin6b4Preparar($f);

    expect($p['pode_gerar'])->toBeFalse();

    expect(fn () => fin6b4Gerar($f, $p['plano_sha256']))
        ->toThrow(ValidationException::class);

    app(\App\Services\FinanceiroSemanalOperacaoService::class)
        ->alterarConferencia(
            $f['tenant']->id,
            $f['semana'],
            'fechar',
            null,
            $f['user']->id
        );

    expect(fn () => fin6b4Gerar($f, $p['plano_sha256']))
        ->toThrow(ValidationException::class);

    expect(fin6b4Preparar($f)['pode_gerar'])->toBeTrue();
});

test('fin6b4 rejeita totais validados divergentes', function (): void {
    $f = fin6b3Fixture('fin6b4-totais');

    fin6b4Atribuir($f);
    fin6b4Validar($f);

    DB::table('financeiro_apuramentos')->where('id', $f['apuramento'])
        ->update(['total_creditos' => '651.00']);

    expect(fn () => fin6b4Preparar($f))->toThrow(ValidationException::class);
    expect(DB::table('financeiro_obrigacoes')->count())->toBe(0);
});

test('fin6b4 repeticao idempotente preserva identidade e rejeita outro hash', function (): void {
    $f = fin6b3Fixture('fin6b4-repetir');

    fin6b4Atribuir($f);
    fin6b4Validar($f);

    $p = fin6b4Preparar($f);
    $a = fin6b4Gerar($f, $p['plano_sha256']);

    $antes = DB::table('financeiro_obrigacoes')
        ->orderBy('id')->get()->toJson();

    $b = fin6b4Gerar($f, $p['plano_sha256']);

    expect($b['obrigacoes'])->toBe($a['obrigacoes'])
        ->and(DB::table('financeiro_obrigacoes')
            ->orderBy('id')->get()->toJson())->toBe($antes);

    expect(fn () => fin6b4Gerar($f, str_repeat('0', 64)))
        ->toThrow(ValidationException::class);
});

test('fin6b4 respeita permissao e isolamento entre tenants', function (): void {
    $f = fin6b3Fixture('fin6b4-auth');
    $b = fin6b3Fixture('fin6b4-exterior');

    fin6b4Atribuir($f);
    fin6b4Validar($f);

    $viewer = fin6b3User($f['tenant'], 'visualizar');
    $p = fin6b4Preparar($f, $viewer);

    expect($p['pode_gerar'])->toBeFalse();

    fin6b3Status(fn () => fin6b4Gerar($f, $p['plano_sha256'], $viewer), 403);
    fin6b3Status(fn () => fin6b4Preparar($f, $b['user']), 403);

    expect(fn () => app(\App\Services\FinanceiroObrigacaoService::class)
        ->preparar($f['tenant']->id, $b['semana'], $f['user']))
        ->toThrow(ModelNotFoundException::class);
});

test('fin6b4 ignora anulados e nao cria obrigacao sem movimentos ativos', function (): void {
    $f = fin6b3Fixture('fin6b4-anulados');

    DB::table('financeiro_itens')->where('apuramento_id', $f['apuramento'])
        ->update(['estado' => 'anulado']);

    fin6b4Validar($f);

    $p = fin6b4Preparar($f);
    $r = fin6b4Gerar($f, $p['plano_sha256']);

    expect($r['grupos'])->toBe([])
        ->and($r['obrigacoes'])->toBe([])
        ->and($r['saldo_liquido'])->toBe('0.00');
});

test('fin6b4 chaves compostas impedem obrigacoes cruzadas e duplicadas', function (): void {
    $f = fin6b3Fixture('fin6b4-fk');
    $b = fin6b3Fixture('fin6b4-fk-b');

    fin6b4Atribuir($f);
    fin6b4Validar($f);

    $p = fin6b4Preparar($f);
    fin6b4Gerar($f, $p['plano_sha256']);

    $row = (array) DB::table('financeiro_obrigacoes')
        ->where('empresa_id', $f['a'])->first();

    unset($row['id']);

    foreach ([
        [],
        ['empresa_id' => $b['a']],
        ['apuramento_id' => $b['apuramento']],
    ] as $override) {
        expect(fn () => fin6b3Row(
            'financeiro_obrigacoes',
            array_replace($row, $override)
        ))->toThrow(QueryException::class);
    }

    expect(DB::table('financeiro_obrigacoes')->count())->toBe(2);
});

test('fin6b4 reverte todo o conjunto se falhar a segunda obrigacao', function (): void {
    $f = fin6b3Fixture('fin6b4-rollback');

    fin6b4Atribuir($f);
    fin6b4Validar($f);

    $p = fin6b4Preparar($f);
    $empresa = $p['grupos'][1]['empresa_id'];

    DB::unprepared(
        "CREATE TRIGGER fin6b4_abort BEFORE INSERT ON financeiro_obrigacoes WHEN NEW.empresa_id = '$empresa' BEGIN SELECT RAISE(ABORT, 'obligation failure'); END"
    );

    try {
        expect(fn () => fin6b4Gerar($f, $p['plano_sha256']))
            ->toThrow(QueryException::class);

        expect(DB::table('financeiro_obrigacoes')->count())->toBe(0);

    } finally {
        DB::unprepared('DROP TRIGGER fin6b4_abort');
    }

    expect(count(fin6b4Gerar($f, $p['plano_sha256'])['obrigacoes']))->toBe(2);
});

test('fin6b4 conjunto incompleto nao e reparado silenciosamente', function (): void {
    $f = fin6b3Fixture('fin6b4-divergencia');

    fin6b4Atribuir($f);
    fin6b4Validar($f);

    $p = fin6b4Preparar($f);
    fin6b4Gerar($f, $p['plano_sha256']);

    DB::table('financeiro_obrigacoes')->where('empresa_id', $f['a'])->delete();

    expect(fn () => fin6b4Preparar($f))->toThrow(ValidationException::class);

    expect(fn () => fin6b4Gerar($f, $p['plano_sha256']))
        ->toThrow(ValidationException::class);

    expect(DB::table('financeiro_obrigacoes')->count())->toBe(1);
});

test('fin6b4 separa motoristas da mesma empresa e preserva centimos', function (): void {
    $f = fin6b3Fixture('fin6b4-motoristas');

    $scope = ['tenant_id' => $f['tenant']->id];

    $m = fin6b3Row('motoristas', $scope + [
        'nome_completo' => 'Outro motorista',
    ]);

    $a = fin6b3Row('financeiro_apuramentos', $scope + [
        'semana_id' => $f['semana'],
        'motorista_id' => $m,
    ]);

    $rubrica = DB::table('financeiro_itens')
        ->where('id', $f['item'])->value('rubrica_id');

    foreach (['0.10', '0.20'] as $v) {
        $i = fin6b3Row('financeiro_itens', $scope + [
            'apuramento_id' => $a,
            'rubrica_id' => $rubrica,
            'valor' => $v,
            'descricao' => 'Teste',
            'data_referencia' => '2026-11-20',
        ]);

        fin6b3Assign($f, $f['a'], $i);
    }

    fin6b4Atribuir($f);
    fin6b4Validar($f);

    $p = fin6b4Preparar($f);

    expect(count($p['grupos']))->toBe(3)
        ->and($p['saldo_liquido'])->toBe('550.30');

    $r = collect($p['grupos'])->firstWhere('apuramento_id', $a);

    expect($r['saldo_liquido'])->toBe('0.30');

    expect(count(fin6b4Gerar($f, $p['plano_sha256'])['obrigacoes']))->toBe(3);
});

test('fin6b4 recusa plano desatualizado mesmo quando valores nao mudaram', function (): void {
    $f = fin6b3Fixture('fin6b4-hash');

    fin6b4Atribuir($f);
    fin6b4Validar($f);

    $p = fin6b4Preparar($f);

    DB::table('financeiro_item_imputacoes')->where('item_id', $f['item'])
        ->update(['motivo' => 'Snapshot divergente']);

    expect(fn () => fin6b4Gerar($f, $p['plano_sha256']))
        ->toThrow(ValidationException::class);

    expect(DB::table('financeiro_obrigacoes')->count())->toBe(0);
});

test('fin6b4 indisponibilidade da migration nao altera apuramento', function (): void {
    $f = fin6b3Fixture('fin6b4-schema');

    fin6b4Atribuir($f);
    fin6b4Validar($f);

    DB::table('migrations')->where(
        'migration',
        '2026_12_06_220001_create_financeiro_obrigacoes_table'
    )->delete();

    fin6b3Status(fn () => fin6b4Preparar($f), 503);
    fin6b3Status(fn () => fin6b4Gerar($f, str_repeat('a', 64)), 503);

    expect(DB::table('financeiro_obrigacoes')->count())->toBe(0);
});


function fin6b4bUrl(array $f): string
{
    return '/api/financeiro/semanas/'.$f['semana'].'/obrigacoes';
}

function fin6b4bLogs(array $f)
{
    return \App\Models\AuditLog::query()
        ->where('tenant_id', $f['tenant']->id)
        ->where('auditable_type', 'financeiro_obrigacao');
}

test('fin6b4b api exige autenticacao e permissao', function (): void {
    $f = fin6b3Fixture('fin6b4b-auth');
    $url = fin6b4bUrl($f);

    $this->getJson($url)->assertUnauthorized();
    $this->postJson($url, [])->assertUnauthorized();

    fin6b3bLogin(
        $this,
        fin6b3User($f['tenant'], 'nenhum')
    );

    $this->getJson($url)->assertForbidden();
    $this->postJson($url, [])->assertForbidden();
});

test('fin6b4b consulta nao gera obrigacoes nem auditoria', function (): void {
    $f = fin6b3Fixture('fin6b4b-view');

    fin6b4Atribuir($f);
    fin6b4Validar($f);

    fin6b3bLogin(
        $this,
        fin6b3User($f['tenant'], 'visualizar')
    );

    $url = fin6b4bUrl($f);

    $p = $this->getJson($url)->assertOk()
        ->assertJsonPath('data.pode_gerar', false)
        ->assertJsonPath('data.saldo_liquido', '550.00')
        ->assertJsonCount(2, 'data.grupos')
        ->json('data');

    $this->postJson($url, [
        'plano_sha256' => $p['plano_sha256'],
    ])->assertForbidden();

    expect(DB::table('financeiro_obrigacoes')->count())->toBe(0)
        ->and(fin6b4bLogs($f)->count())->toBe(0);
});

test('fin6b4b gera e audita uma vez por obrigacao com valores exatos', function (): void {
    $f = fin6b3Fixture('fin6b4b-store');

    fin6b4Atribuir($f);
    fin6b4Validar($f);

    fin6b3bLogin($this, $f['user']);

    $url = fin6b4bUrl($f);

    $p = $this->getJson($url)
        ->assertOk()->json('data');

    expect(fin6b4bLogs($f)->count())->toBe(0);

    $data = ['plano_sha256' => $p['plano_sha256']];

    $r = $this->postJson($url, $data)
        ->assertOk()
        ->assertJsonCount(2, 'data.obrigacoes')
        ->assertJsonPath('data.liquidacao_disponivel', false)
        ->json('data');

    $logs = fin6b4bLogs($f)
        ->get()->keyBy('auditable_id');

    expect($logs->count())->toBe(2);

    foreach ($r['obrigacoes'] as $o) {
        $log = $logs[$o['id']];
        $g = fin6b4Grupo($p, $o['empresa_id']);

        expect($log->actor_user_id)->toBe($f['user']->id)
            ->and($log->module)->toBe('financeiro')
            ->and($log->action)->toBe('created')
            ->and($log->source)->toBe('web')
            ->and($log->new_values['semana_id'])->toBe($f['semana'])
            ->and($log->new_values['empresa_id'])->toBe($o['empresa_id'])
            ->and($log->new_values['saldo_liquido'])->toBe($g['saldo_liquido'])
            ->and($log->new_values['total_creditos'])->toBe($g['total_creditos'])
            ->and($log->new_values['total_descontos'])->toBe($g['total_descontos'])
            ->and($log->new_values['plano_sha256'])->toBe($p['plano_sha256']);
    }

    $antes = fin6b4bLogs($f)
        ->orderBy('id')->get()->toJson();

    $this->postJson($url, $data)
        ->assertOk()
        ->assertJsonPath('data.obrigacoes', $r['obrigacoes']);

    expect(fin6b4bLogs($f)->orderBy('id')->get()->toJson())->toBe($antes)
        ->and(DB::table('financeiro_obrigacoes')->count())->toBe(2)
        ->and(DB::table('financeiro_lancamentos')->count())->toBe(0)
        ->and(DB::table('financeiro_pagamentos')->count())->toBe(0);
});

test('fin6b4b api isola semanas de outros tenants', function (): void {
    $f = fin6b3Fixture('fin6b4b-scope-a');
    $b = fin6b3Fixture('fin6b4b-scope-b');

    fin6b4Atribuir($b);
    fin6b4Validar($b);

    $p = fin6b4Preparar($b);

    fin6b3bLogin($this, $f['user']);

    $this->getJson(fin6b4bUrl($b))->assertNotFound();

    $this->postJson(fin6b4bUrl($b), [
        'plano_sha256' => $p['plano_sha256'],
    ])->assertNotFound();

    expect(DB::table('financeiro_obrigacoes')->count())->toBe(0)
        ->and(fin6b4bLogs($b)->count())->toBe(0);
});

test('fin6b4b api rejeita campos protegidos hashes invalidos e metodos destrutivos', function (): void {
    $f = fin6b3Fixture('fin6b4b-input');

    fin6b4Atribuir($f);
    fin6b4Validar($f);

    fin6b3bLogin($this, $f['user']);

    $url = fin6b4bUrl($f);
    $p = $this->getJson($url)->assertOk()->json('data');

    $this->getJson(
        $url.'?tenant_id='.$f['tenant']->id
    )->assertUnprocessable();

    foreach ([
        [],
        ['plano_sha256' => 'abc'],
        ['plano_sha256' => str_repeat('A', 64)],
        ['plano_sha256' => str_repeat('0', 64)],
        ['plano_sha256' => ['x']],
    ] as $body) {
        $this->postJson($url, $body)->assertUnprocessable();
    }

    foreach ([
        'valor',
        'tenant_id',
        'empresa_id',
        'confirmado_por',
        'saldo_liquido',
    ] as $field) {

        $this->postJson($url, [
            'plano_sha256' => $p['plano_sha256'],
            $field => '1',
        ])->assertUnprocessable();
    }

    $this->deleteJson($url)->assertStatus(405);
    $this->patchJson($url, [])->assertStatus(405);

    expect(DB::table('financeiro_obrigacoes')->count())->toBe(0)
        ->and(fin6b4bLogs($f)->count())->toBe(0);
});

test('fin6b4b exige fecho e novo hash apos validacao', function (): void {
    $f = fin6b3Fixture('fin6b4b-state');

    fin6b4Atribuir($f);
    fin6b3bLogin($this, $f['user']);

    $url = fin6b4bUrl($f);

    $this->getJson($url)->assertUnprocessable();

    fin6b4Validar($f, false);

    $p = $this->getJson($url)
        ->assertOk()
        ->assertJsonPath('data.pode_gerar', false)
        ->json('data');

    $this->postJson($url, [
        'plano_sha256' => $p['plano_sha256'],
    ])->assertUnprocessable();

    app(\App\Services\FinanceiroSemanalOperacaoService::class)
        ->alterarConferencia(
            $f['tenant']->id,
            $f['semana'],
            'fechar',
            null,
            $f['user']->id
        );

    $this->postJson($url, [
        'plano_sha256' => $p['plano_sha256'],
    ])->assertUnprocessable();

    $q = $this->getJson($url)
        ->assertOk()
        ->assertJsonPath('data.pode_gerar', true)
        ->json('data');

    expect($q['plano_sha256'])->not->toBe($p['plano_sha256']);

    $this->postJson($url, [
        'plano_sha256' => $q['plano_sha256'],
    ])->assertOk();
});

test('fin6b4b bloqueia geracao com imputacao em falta', function (): void {
    $f = fin6b3Fixture('fin6b4b-missing');

    fin6b3Assign($f);
    fin6b4Validar($f);

    fin6b3bLogin($this, $f['user']);

    $url = fin6b4bUrl($f);

    $this->getJson($url)
        ->assertUnprocessable()
        ->assertJsonValidationErrors('imputacao');

    $this->postJson($url, [
        'plano_sha256' => str_repeat('a', 64),
    ])->assertUnprocessable();

    expect(DB::table('financeiro_obrigacoes')->count())->toBe(0)
        ->and(fin6b4bLogs($f)->count())->toBe(0);
});

test('fin6b4b falha de segunda auditoria reverte todas as obrigacoes e logs', function (): void {
    $f = fin6b3Fixture('fin6b4b-audit-fail');

    fin6b4Atribuir($f);
    fin6b4Validar($f);

    $p = fin6b4Preparar($f);

    DB::unprepared(
        "CREATE TRIGGER fin6b4b_abort BEFORE INSERT ON audit_logs WHEN NEW.auditable_type = 'financeiro_obrigacao' AND (SELECT COUNT(*) FROM audit_logs WHERE auditable_type = 'financeiro_obrigacao') = 1 BEGIN SELECT RAISE(ABORT, 'audit failure'); END"
    );

    try {
        expect(fn () => fin6b4Gerar($f, $p['plano_sha256']))
            ->toThrow(QueryException::class);

        expect(DB::table('financeiro_obrigacoes')->count())->toBe(0)
            ->and(fin6b4bLogs($f)->count())->toBe(0);

    } finally {
        DB::unprepared('DROP TRIGGER fin6b4b_abort');
    }

    expect(count(
        fin6b4Gerar($f, $p['plano_sha256'])['obrigacoes']
    ))->toBe(2)
        ->and(fin6b4bLogs($f)->count())->toBe(2);
});

test('fin6b4b ausencia de auditoria bloqueia escrita mas nao consulta', function (): void {
    $f = fin6b3Fixture('fin6b4b-no-audit');

    fin6b4Atribuir($f);
    fin6b4Validar($f);

    fin6b3bLogin($this, $f['user']);

    $url = fin6b4bUrl($f);
    $p = $this->getJson($url)->assertOk()->json('data');

    \Illuminate\Support\Facades\Schema::drop('audit_logs');

    $this->getJson($url)->assertOk();

    $this->postJson($url, [
        'plano_sha256' => $p['plano_sha256'],
    ])->assertStatus(503);

    expect(DB::table('financeiro_obrigacoes')->count())->toBe(0);
});

test('fin6b4b migration indisponivel nao bloqueia financeiro semanal', function (): void {
    $f = fin6b3Fixture('fin6b4b-schema');

    fin6b3bLogin($this, $f['user']);

    DB::table('migrations')->where(
        'migration',
        '2026_12_06_220001_create_financeiro_obrigacoes_table'
    )->delete();

    $this->getJson(fin6b4bUrl($f))->assertStatus(503);

    $this->postJson(fin6b4bUrl($f), [
        'plano_sha256' => str_repeat('a', 64),
    ])->assertStatus(503);

    $this->getJson('/api/financeiro/semanas?ano=2026')
        ->assertOk();
});


function fin6b4cAcao(array $f, string $acao, ?string $motivo = null): void
{
    app(\App\Services\FinanceiroSemanalOperacaoService::class)->alterarConferencia(
        $f['tenant']->id, $f['semana'], $acao, $motivo, $f['user']->id
    );
}

function fin6b4cEstado(array $f): string
{
    return DB::table('financeiro_semanas')->where('id', $f['semana'])->value('estado');
}

function fin6b4cSnapshot(array $f): array
{
    $snapshot = [];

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
        'audit_logs',
    ] as $table) {
        $snapshot[$table] = DB::table($table)
            ->where('tenant_id', $f['tenant']->id)
            ->orderBy('id')->get()->toJson();
    }

    return $snapshot;
}

test('fin6b4c protecao ativa bloqueia validacao incompleta e preserva todos os dados', function (): void {
    config(['financeiro_obrigacoes.exigir_imputacao' => true]);

    $f = fin6b3Fixture('fin6b4c-missing');

    fin6b3Assign($f);
    fin6b4cAcao($f, 'iniciar');

    $antes = fin6b4cSnapshot($f);

    expect(fn () => fin6b4cAcao($f, 'validar'))
        ->toThrow(ValidationException::class);

    expect(fin6b4cEstado($f))->toBe('em_conferencia')
        ->and(fin6b4cSnapshot($f))->toBe($antes);

    fin6b3Assign($f, $f['b'], $f['outro']);
    fin6b4cAcao($f, 'validar');

    expect(fin6b4cEstado($f))->toBe('validada');
});

test('fin6b4c semana legada validada exige reversao e imputacao antes do fecho', function (): void {
    config(['financeiro_obrigacoes.exigir_imputacao' => false]);

    $f = fin6b3Fixture('fin6b4c-legacy');

    fin6b4Validar($f, false);

    config(['financeiro_obrigacoes.exigir_imputacao' => true]);

    $antes = fin6b4cSnapshot($f);

    expect(fn () => fin6b4cAcao($f, 'fechar'))
        ->toThrow(ValidationException::class);

    expect(fin6b4cEstado($f))->toBe('validada')
        ->and(fin6b4cSnapshot($f))->toBe($antes);

    fin6b4cAcao($f, 'reverter_validacao', 'Completar imputacoes');

    fin6b4Atribuir($f);
    fin6b4cAcao($f, 'validar');
    fin6b4cAcao($f, 'fechar');

    expect(fin6b4cEstado($f))->toBe('fechada');

    expect(fn () => fin6b4cAcao(
        $f, 'reverter_validacao', 'Teste'
    ))->toThrow(ValidationException::class);
});

test('fin6b4c valida e fecha com empresas distintas sem gerar obrigacoes automaticamente', function (): void {
    config(['financeiro_obrigacoes.exigir_imputacao' => true]);

    $f = fin6b3Fixture('fin6b4c-valid');

    fin6b4Atribuir($f);
    fin6b4Validar($f);

    $p = fin6b4Preparar($f);

    expect(fin6b4cEstado($f))->toBe('fechada')
        ->and($p['saldo_liquido'])->toBe('550.00')
        ->and(count($p['grupos']))->toBe(2)
        ->and(DB::table('financeiro_obrigacoes')->count())->toBe(0)
        ->and(DB::table('financeiro_lancamentos')->count())->toBe(0)
        ->and(DB::table('financeiro_pagamentos')->count())->toBe(0);

    expect(count(
        fin6b4Gerar($f, $p['plano_sha256'])['obrigacoes']
    ))->toBe(2);
});

test('fin6b4c movimentos anulados nao exigem imputacao', function (): void {
    config(['financeiro_obrigacoes.exigir_imputacao' => true]);

    $f = fin6b3Fixture('fin6b4c-anul');

    DB::table('financeiro_itens')
        ->where('apuramento_id', $f['apuramento'])
        ->update(['estado' => 'anulado']);

    fin6b4Validar($f);

    $p = fin6b4Preparar($f);

    expect(fin6b4cEstado($f))->toBe('fechada')
        ->and($p['grupos'])->toBe([])
        ->and($p['saldo_liquido'])->toBe('0.00');
});

test('fin6b4c empresa desativada depois da atribuicao preserva responsabilidade', function (): void {
    config(['financeiro_obrigacoes.exigir_imputacao' => true]);

    $f = fin6b3Fixture('fin6b4c-inactive');

    fin6b4Atribuir($f);

    DB::table('empresas')
        ->where('id', $f['a'])
        ->update(['ativo' => false]);

    fin6b4Validar($f);

    $p = fin6b4Preparar($f);

    expect(fin6b4Grupo($p, $f['a'])['saldo_liquido'])
        ->toBe('650.00');
});

test('fin6b4c protecao ativa falha fechada quando migration indisponivel', function (): void {
    config(['financeiro_obrigacoes.exigir_imputacao' => true]);

    $f = fin6b3Fixture('fin6b4c-schema');

    fin6b4Atribuir($f);
    fin6b4cAcao($f, 'iniciar');

    DB::table('migrations')->where(
        'migration',
        '2026_12_06_220001_create_financeiro_obrigacoes_table'
    )->delete();

    $antes = fin6b4cSnapshot($f);

    fin6b3Status(
        fn () => fin6b4cAcao($f, 'validar'),
        503
    );

    expect(fin6b4cSnapshot($f))->toBe($antes);
});

test('fin6b4c nova verificacao impede fecho com imputacao entretanto corrompida', function (): void {
    config(['financeiro_obrigacoes.exigir_imputacao' => true]);

    $f = fin6b3Fixture('fin6b4c-corrupt');

    fin6b4Atribuir($f);
    fin6b4Validar($f, false);

    DB::table('financeiro_item_imputacoes')
        ->where('item_id', $f['outro'])
        ->update(['motivo' => ' ']);

    $antes = fin6b4cSnapshot($f);

    expect(fn () => fin6b4cAcao($f, 'fechar'))
        ->toThrow(ValidationException::class);

    expect(fin6b4cSnapshot($f))->toBe($antes);
});

test('fin6b4c api comunica imputacoes em falta e permite correcao sem perder conferencia', function (): void {
    config(['financeiro_obrigacoes.exigir_imputacao' => true]);

    $f = fin6b3Fixture('fin6b4c-api');

    fin6b3bLogin($this, $f['user']);

    $url = '/api/financeiro/semanas/'.$f['semana'].'/conferencia';

    $this->postJson($url, ['acao' => 'iniciar'])
        ->assertOk();

    $this->postJson($url, ['acao' => 'validar'])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('imputacao');

    expect(fin6b4cEstado($f))->toBe('em_conferencia');

    fin6b4Atribuir($f);

    $this->postJson($url, ['acao' => 'validar'])
        ->assertOk();

    $this->postJson($url, ['acao' => 'fechar'])
        ->assertOk();

    expect(fin6b4cEstado($f))->toBe('fechada');
});

function fin6cFixture(string $slug, bool $zero = false, bool $globalZero = false): array
{
    \Illuminate\Support\Facades\Http::preventStrayRequests();
    config(['financeiro_obrigacoes.exigir_imputacao' => true]);

    $f = fin6b3Fixture($slug);

    if ($zero || $globalZero) {
        DB::table('financeiro_itens')->where('id', $f['outro'])->update(['valor' => '650.00']);
    }

    fin6b4Atribuir($f, $zero);
    fin6b4Validar($f);

    $p = fin6b4Gerar($f, fin6b4Preparar($f)['plano_sha256']);

    $f['oa'] = collect($p['obrigacoes'])->firstWhere('empresa_id', $f['a'])['id'];
    $f['ob'] = $zero ? null : collect($p['obrigacoes'])->firstWhere('empresa_id', $f['b'])['id'];

    $f['ca'] = fin6cConta($f, $f['a'], 'Banco Alfa');
    $f['cb'] = fin6cConta($f, $f['b'], 'Banco Beta');

    return $f;
}

function fin6cConta(array $f, ?string $empresa, string $nome, bool $ativo = true): string
{
    return fin6b3Row('financeiro_contas', [
        'tenant_id' => $f['tenant']->id,
        'empresa_id' => $empresa,
        'nome' => $nome,
        'tipo' => 'banco',
        'moeda' => 'EUR',
        'ativo' => $ativo,
    ]);
}

function fin6cDados(array $f, string $valor = '100.00', ?string $conta = null): array
{
    return [
        'conta_id' => $conta ?? $f['ca'],
        'valor' => $valor,
        'data_pagamento' => now('Europe/Lisbon')->toDateString(),
        'metodo' => 'transferencia',
        'referencia' => 'REF-TESTE',
        'idempotency_key' => (string) Str::uuid(),
    ];
}

function fin6cRegistar(array $f, array $dados, ?string $id = null, ?User $actor = null): array
{
    return app(\App\Services\FinanceiroLiquidacaoService::class)->registar(
        $f['tenant']->id,
        $id ?? $f['oa'],
        $actor ?? $f['user'],
        $dados
    );
}

function fin6cConsultar(array $f, ?string $id = null, ?User $actor = null): array
{
    return app(\App\Services\FinanceiroLiquidacaoService::class)->consultar(
        $f['tenant']->id,
        $id ?? $f['oa'],
        $actor ?? $f['user']
    );
}

function fin6cAudits()
{
    return DB::table('audit_logs')->where('auditable_type', 'financeiro_liquidacao');
}

function fin6cHistorico(): array
{
    $r = [];

    foreach ([
        'financeiro_semanas',
        'financeiro_apuramentos',
        'financeiro_itens',
        'financeiro_item_eventos',
        'financeiro_semana_eventos',
        'financeiro_item_imputacoes',
        'financeiro_obrigacoes',
        'financeiro_contas',
    ] as $t) {
        $r[$t] = DB::table($t)->orderBy('id')->get()->toJson();
    }

    return $r;
}

test('fin6c consulta sem criar lancamento ou pagamento', function (): void {

    $f = fin6cFixture('fin6c-consulta');
    $r = fin6cConsultar($f);

    expect($r['total'])->toBe('650.00')
        ->and($r['pendente'])->toBe('650.00')
        ->and($r['estado'])->toBe('pendente')
        ->and($r['lancamento_id'])->toBeNull()
        ->and($r['pode_liquidar'])->toBeTrue()
        ->and(array_column($r['contas'], 'id'))->toBe([$f['ca']])
        ->and(DB::table('financeiro_lancamentos')->count())->toBe(0)
        ->and(fin6cAudits()->count())->toBe(0);
});

test('fin6c pagamento parcial e total com centimos e historico imutavel', function (): void {

    $f = fin6cFixture('fin6c-parcial');
    $antes = fin6cHistorico();

    $a = fin6cRegistar($f, fin6cDados($f, '123.45'));

    expect($a['estado'])->toBe('parcial')
        ->and($a['pendente'])->toBe('526.55');

    $b = fin6cRegistar($f, fin6cDados($f, '526.55'));

    expect($b['estado'])->toBe('liquidado')
        ->and($b['liquidado'])->toBe('650.00')
        ->and($b['pendente'])->toBe('0.00')
        ->and($b['lancamento_id'])->toBe($a['lancamento_id'])
        ->and($b['pode_liquidar'])->toBeFalse()
        ->and(DB::table('financeiro_lancamentos')->value('tipo'))->toBe('despesa')
        ->and(DB::table('financeiro_lancamentos')->count())->toBe(1)
        ->and(DB::table('financeiro_pagamentos')->count())->toBe(2)
        ->and(fin6cAudits()->count())->toBe(2)
        ->and(fin6cHistorico())->toBe($antes);

    expect(fn () => fin6cRegistar($f, fin6cDados($f, '0.01')))
        ->toThrow(ValidationException::class);

    expect(fn () => fin6b4cAcao($f, 'reverter_validacao', 'Nao permitido'))
        ->toThrow(ValidationException::class);

    expect(fin6cHistorico())->toBe($antes);
});

test('fin6c recebimento separado mesmo com saldo consolidado zero', function (): void {

    $f = fin6cFixture('fin6c-receber', globalZero: true);

    $r = fin6cRegistar(
        $f,
        fin6cDados($f, '650.00', $f['cb']),
        $f['ob']
    );

    expect($r['natureza'])->toBe('a_receber')
        ->and($r['estado'])->toBe('liquidado')
        ->and(DB::table('financeiro_lancamentos')->value('tipo'))->toBe('receita')
        ->and(fin6cConsultar($f)['pendente'])->toBe('650.00');
});

test('fin6c repeticao idempotente apos liquidacao total', function (): void {

    $f = fin6cFixture('fin6c-repetir');
    $d = fin6cDados($f, '650.00');

    $a = fin6cRegistar($f, $d);
    $b = fin6cRegistar($f, $d);

    expect($b['pagamento_id'])->toBe($a['pagamento_id'])
        ->and($b['repetido'])->toBeTrue()
        ->and($b['estado'])->toBe('liquidado')
        ->and(fin6cAudits()->count())->toBe(1)
        ->and(DB::table('financeiro_pagamentos')->count())->toBe(1);

    expect(fn () => fin6cRegistar($f, array_replace($d, ['valor' => '1.00'])))
        ->toThrow(ValidationException::class);

    expect(fn () => fin6cRegistar($f, array_replace($d, ['conta_id' => $f['cb']]), $f['ob']))
        ->toThrow(ValidationException::class);
});

test('fin6c rejeita montantes invalidos excedentes e data futura', function (): void {

    $f = fin6cFixture('fin6c-valores');

    foreach (['650.01', '0.00', '-1.00', '1.001', '1e2', 10.01, '10000000000000.00'] as $v) {

        expect(fn () => fin6cRegistar($f, array_replace(fin6cDados($f), ['valor' => $v])))
            ->toThrow(ValidationException::class);
    }

    expect(fn () => fin6cRegistar($f, array_replace(fin6cDados($f), [
        'data_pagamento' => now('Europe/Lisbon')->addDay()->toDateString(),
    ])))->toThrow(ValidationException::class);

    expect(DB::table('financeiro_lancamentos')->count())->toBe(0)
        ->and(DB::table('financeiro_pagamentos')->count())->toBe(0);
});

test('fin6c conta de outra empresa legada inativa e outro tenant bloqueadas', function (): void {

    $f = fin6cFixture('fin6c-contas');
    $g = fin6cFixture('fin6c-externa');

    foreach ([
        $f['cb'],
        fin6cConta($f, null, 'Legada'),
        fin6cConta($f, $f['a'], 'Inativa', false),
    ] as $id) {

        expect(fn () => fin6cRegistar($f, fin6cDados($f, conta: $id)))
            ->toThrow(ValidationException::class);
    }

    fin6b3Status(fn () => fin6cRegistar($f, fin6cDados($f, conta: $g['ca'])), 404);

    fin6b3Status(fn () => fin6cConsultar($f, $g['oa']), 404);

    expect(DB::table('financeiro_pagamentos')->count())->toBe(0);
});

test('fin6c saldo zero sem lancamento nem pagamento', function (): void {

    $f = fin6cFixture('fin6c-zero', true);
    $r = fin6cConsultar($f);

    expect($r['estado'])->toBe('saldo_zero')
        ->and($r['total'])->toBe('0.00')
        ->and($r['pode_liquidar'])->toBeFalse();

    expect(fn () => fin6cRegistar($f, fin6cDados($f)))
        ->toThrow(ValidationException::class);

    expect(DB::table('financeiro_lancamentos')->count())->toBe(0);
});

test('fin6c falha de auditoria reverte primeiro pagamento e lancamento', function (): void {

    $f = fin6cFixture('fin6c-audit');

    DB::unprepared("CREATE TRIGGER fin6c_audit_abort BEFORE INSERT ON audit_logs WHEN NEW.auditable_type = 'financeiro_liquidacao' BEGIN SELECT RAISE(ABORT, 'audit failure'); END");

    try {

        expect(fn () => fin6cRegistar($f, fin6cDados($f)))
            ->toThrow(QueryException::class);

        expect(DB::table('financeiro_lancamentos')->count())->toBe(0)
            ->and(DB::table('financeiro_pagamentos')->count())->toBe(0)
            ->and(fin6cAudits()->count())->toBe(0);

    } finally {
        DB::unprepared('DROP TRIGGER fin6c_audit_abort');
    }

    expect(fin6cRegistar($f, fin6cDados($f))['estado'])->toBe('parcial');
});

test('fin6c falha de auditoria reverte liquidacao adicional', function (): void {

    $f = fin6cFixture('fin6c-audit-parcial');

    fin6cRegistar($f, fin6cDados($f));

    $antes = fin6cConsultar($f);

    DB::unprepared("CREATE TRIGGER fin6c_audit_abort BEFORE INSERT ON audit_logs WHEN NEW.auditable_type = 'financeiro_liquidacao' BEGIN SELECT RAISE(ABORT, 'audit failure'); END");

    try {

        expect(fn () => fin6cRegistar($f, fin6cDados($f, '550.00')))
            ->toThrow(QueryException::class);

        expect(fin6cConsultar($f))->toEqual($antes)
            ->and(fin6cAudits()->count())->toBe(1);

    } finally {
        DB::unprepared('DROP TRIGGER fin6c_audit_abort');
    }
});

test('fin6c plano ou estado do lancamento corrompido bloqueia liquidacao', function (): void {

    $f = fin6cFixture('fin6c-integridade');

    fin6cRegistar($f, fin6cDados($f));

    DB::table('financeiro_lancamentos')->update([
        'estado' => 'liquidado',
    ]);

    expect(fn () => fin6cConsultar($f))
        ->toThrow(ValidationException::class);

    expect(fn () => fin6cRegistar($f, fin6cDados($f)))
        ->toThrow(ValidationException::class);

    DB::table('financeiro_lancamentos')->update([
        'estado' => 'parcial',
    ]);

    DB::table('financeiro_obrigacoes')->where('id', $f['oa'])->update([
        'saldo_liquido' => '651.00',
    ]);

    expect(fn () => fin6cRegistar($f, fin6cDados($f)))
        ->toThrow(ValidationException::class);

    expect(DB::table('financeiro_pagamentos')->count())->toBe(1);
});

test('fin6c migration nao registada bloqueia operacao', function (): void {

    $f = fin6cFixture('fin6c-schema');

    DB::table('migrations')->where(
        'migration',
        '2026_12_06_120001_add_empresa_to_financeiro_contas'
    )->delete();

    fin6b3Status(fn () => fin6cConsultar($f), 503);
    fin6b3Status(fn () => fin6cRegistar($f, fin6cDados($f)), 503);

    expect(DB::table('financeiro_pagamentos')->count())->toBe(0);
});

test('fin6c api exige autenticacao e bloqueia perfil de consulta', function (): void {

    $f = fin6cFixture('fin6c-api-view');

    $url = '/api/financeiro/obrigacoes/'.$f['oa'].'/liquidacao';

    $this->getJson($url)->assertUnauthorized();

    $this->postJson($url, fin6cDados($f))->assertUnauthorized();

    fin6b3bLogin($this, fin6b3User($f['tenant'], 'visualizar'));

    $this->getJson($url)->assertOk()
        ->assertJsonPath('data.pode_liquidar', false);

    $this->postJson($url, fin6cDados($f))->assertForbidden();

    expect(DB::table('financeiro_pagamentos')->count())->toBe(0);
});

test('fin6c api liquida isola tenants e rejeita campos protegidos', function (): void {

    $f = fin6cFixture('fin6c-api');
    $g = fin6cFixture('fin6c-api-externa');

    $url = '/api/financeiro/obrigacoes/'.$f['oa'].'/liquidacao';

    fin6b3bLogin($this, $f['user']);

    $d = fin6cDados($f);

    $this->postJson($url, $d + [
        'empresa_id' => $g['a'],
    ])->assertUnprocessable();

    $this->getJson('/api/financeiro/obrigacoes/'.$g['oa'].'/liquidacao')
        ->assertNotFound();

    $this->postJson($url, $d)->assertOk()
        ->assertJsonPath('data.liquidado', '100.00');

    $this->postJson($url, $d)->assertOk()
        ->assertJsonPath('data.repetido', true);

    $this->deleteJson($url)->assertStatus(405);

    expect(DB::table('financeiro_pagamentos')->count())->toBe(1)
        ->and(fin6cAudits()->count())->toBe(1);
});

function fin6deFixture(string $slug): array
{
    $f=fin6cFixture($slug);
    $r=fin6cRegistar($f,fin6cDados($f));
    $f['pid']=$r['pagamento_id'];

    $f['url']='/api/financeiro/obrigacoes/'.$f['oa']
        .'/pagamentos/'.$f['pid'].'/comprovativo';

    return $f;
}

function fin6deFile(string $suffix=''): \Illuminate\Http\UploadedFile
{
    return \Illuminate\Http\UploadedFile::fake()->createWithContent(
        'prova.pdf',"%PDF-1.4\n%%EOF\n".$suffix
    );
}

test('fin6de anexa cifra consulta e descarrega sem alterar pagamento', function (): void {

    $f=fin6deFixture('fin6de-anexar');

    fin6b3bLogin($this,$f['user']);

    $antes=fin6cHistorico();
    $pagos=DB::table('financeiro_pagamentos')->get()->toJson();

    $this->getJson($f['url'])->assertOk()
        ->assertJsonPath('data',null);

    $a=$this->post($f['url'],['ficheiro'=>fin6deFile()])
        ->assertOk()->json('data');

    $this->post($f['url'],['ficheiro'=>fin6deFile()])
        ->assertOk()->assertJsonPath('data.id',$a['id']);

    $this->getJson($f['url'])->assertOk()
        ->assertJsonPath('data.sha256',hash('sha256',"%PDF-1.4\n%%EOF\n"))
        ->assertJsonMissingPath('data.conteudo_cifrado');

    $this->get($f['url'].'/ficheiro')->assertOk()
        ->assertHeader('Content-Type','application/pdf')
        ->assertContent("%PDF-1.4\n%%EOF\n");

    $p=DB::table('financeiro_pagamento_comprovativos')->first();

    expect($p->conteudo_cifrado)->not->toContain('%PDF-1.4')
        ->and(DB::table('financeiro_pagamento_comprovativos')->count())->toBe(1)
        ->and(DB::table('audit_logs')->where('auditable_type','financeiro_comprovativo')->count())->toBe(1)
        ->and(fin6cHistorico())->toBe($antes)
        ->and(DB::table('financeiro_pagamentos')->get()->toJson())->toBe($pagos);

    expect(fin6cConsultar($f)['pagamentos'][0]['idempotency_key'])
        ->not->toBeNull();
});

test('fin6de rejeita substituicao ficheiro falso e campos protegidos', function (): void {

    $f=fin6deFixture('fin6de-invalidos');

    fin6b3bLogin($this,$f['user']);

    $this->post($f['url'],[
        'ficheiro'=>\Illuminate\Http\UploadedFile::fake()
            ->createWithContent('falso.pdf','<html>teste</html>'),
    ])->assertUnprocessable();

    $this->post($f['url'],[
        'ficheiro'=>fin6deFile(),
        'tenant_id'=>$f['tenant']->id,
    ])->assertUnprocessable();

    $this->post($f['url'],[
        'ficheiro'=>fin6deFile(str_repeat('x',2097152)),
    ])->assertUnprocessable();

    $this->post($f['url'],['ficheiro'=>fin6deFile()])->assertOk();

    $this->post($f['url'],[
        'ficheiro'=>fin6deFile('diferente'),
    ])->assertUnprocessable();

    expect(DB::table('financeiro_pagamento_comprovativos')->count())->toBe(1);
});

test('fin6de isola obrigacoes pagamentos e tenants', function (): void {

    $f=fin6deFixture('fin6de-isolar-a');
    $g=fin6deFixture('fin6de-isolar-b');

    fin6b3bLogin($this,$f['user']);

    $this->getJson($g['url'])->assertNotFound();

    $this->post($g['url'],[
        'ficheiro'=>fin6deFile(),
    ])->assertNotFound();

    $this->getJson(
        str_replace($f['pid'],$g['pid'],$f['url'])
    )->assertNotFound();

    expect(DB::table('financeiro_pagamento_comprovativos')->count())->toBe(0);
});

test('fin6de perfil de consulta nao pode anexar', function (): void {

    $f=fin6deFixture('fin6de-leitura');

    fin6b3bLogin($this,fin6b3User($f['tenant'],'visualizar'));

    $this->getJson($f['url'])->assertOk();

    $this->post($f['url'],[
        'ficheiro'=>fin6deFile(),
    ])->assertForbidden();

    expect(DB::table('financeiro_pagamento_comprovativos')->count())->toBe(0);
});

test('fin6de falha de auditoria reverte apenas comprovativo', function (): void {

    $f=fin6deFixture('fin6de-rollback');

    fin6b3bLogin($this,$f['user']);

    DB::unprepared("CREATE TRIGGER fin6de_fail BEFORE INSERT ON audit_logs WHEN NEW.auditable_type='financeiro_comprovativo' BEGIN SELECT RAISE(ABORT,'audit failure'); END");

    try {
        $this->withoutExceptionHandling();

        expect(fn ()=>$this->post($f['url'],[
            'ficheiro'=>fin6deFile(),
        ]))->toThrow(QueryException::class);

        expect(DB::table('financeiro_pagamento_comprovativos')->count())
            ->toBe(0)
            ->and(DB::table('financeiro_pagamentos')->count())->toBe(1);

    } finally {
        DB::unprepared('DROP TRIGGER fin6de_fail');
        $this->withExceptionHandling();
    }

    $this->post($f['url'],['ficheiro'=>fin6deFile()])->assertOk();
});

test('fin6de schema ausente nao bloqueia liquidacao existente', function (): void {

    $f=fin6deFixture('fin6de-schema');

    fin6b3bLogin($this,$f['user']);

    DB::table('migrations')->where(
        'migration',
        '2026_12_06_234001_create_financeiro_pagamento_comprovativos_table'
    )->delete();

    $this->getJson($f['url'])->assertStatus(503);

    $this->post($f['url'],[
        'ficheiro'=>fin6deFile(),
    ])->assertStatus(503);

    expect(fin6cConsultar($f)['liquidado'])->toBe('100.00');
});

test('fin6de fk composta e rollback protegem comprovativos', function (): void {

    $f=fin6deFixture('fin6de-fk-a');
    $g=fin6deFixture('fin6de-fk-b');

    fin6b3bLogin($this,$f['user']);

    $this->post($f['url'],['ficheiro'=>fin6deFile()])->assertOk();

    $row=(array) DB::table('financeiro_pagamento_comprovativos')->first();

    expect(fn()=>DB::table('financeiro_pagamento_comprovativos')
        ->insert(array_replace($row,[
            'id'=>(string)Str::uuid(),
            'pagamento_id'=>$g['pid'],
        ])))->toThrow(QueryException::class);

    expect(fn()=>DB::table('financeiro_pagamentos')
        ->where('id',$f['pid'])->delete())
        ->toThrow(QueryException::class);

    $m=require database_path(
        'migrations/2026_12_06_234001_create_financeiro_pagamento_comprovativos_table.php'
    );

    expect(fn()=>$m->down())->toThrow(
        RuntimeException::class,
        'Existem comprovativos financeiros.'
    );

    expect(DB::table('financeiro_pagamento_comprovativos')->count())->toBe(1);
});


test('fin61 regularizacao conserva integralmente a semana liquidada', function (): void {
    $f = fin6cFixture('fin61-liquidada');

    $total = fin6cConsultar($f)['pendente'];

    fin6cRegistar($f, fin6cDados($f, $total));

    expect(fin6cConsultar($f)['pendente'])->toBe('0.00');

    $t = $f['tenant']->id;

    $o = \Illuminate\Support\Facades\DB::table('financeiro_obrigacoes')
        ->where('tenant_id', $t)
        ->where('id', $f['oa'])
        ->sole();

    $a = \App\Models\FinanceiroApuramento::query()
        ->doTenant($t)->findOrFail($o->apuramento_id);

    $s = \App\Models\FinanceiroSemana::query()
        ->doTenant($t)->findOrFail($a->semana_id);

    $snapshot = function () use ($t, $a, $s): array {

        $out = [];

        foreach ([
            'financeiro_obrigacoes',
            'financeiro_lancamentos',
            'financeiro_pagamentos',
            'financeiro_pagamento_comprovativos',
        ] as $table) {

            $out[$table] = \Illuminate\Support\Facades\DB::table($table)
                ->where('tenant_id', $t)
                ->orderBy('id')->get()->toJson();
        }

        $out['semana'] = $s->fresh()->getAttributes();
        $out['apuramento'] = $a->fresh()->getAttributes();

        $out['itens'] = \Illuminate\Support\Facades\DB::table('financeiro_itens')
            ->where('apuramento_id', $a->id)
            ->orderBy('id')->get()->toJson();

        return $out;
    };

    $antes = $snapshot();

    $svc = app(\App\Services\FinanceiroSemanalOperacaoService::class);

    $destino = $svc->criarSemana(
        $t, $s->data_fim->copy()->addDay()->toDateString()
    );

    $rubrica = \Illuminate\Support\Facades\DB::table('financeiro_rubricas')
        ->where('tenant_id', $t)
        ->where('natureza', 'credito')
        ->where('ativo', true)
        ->first();

    expect($rubrica)->not->toBeNull();

    $r = $svc->criarItem($t, $destino->id, [
        'motorista_id' => $a->motorista_id,
        'rubrica_id' => $rubrica->id,
        'valor' => '12.34',
        'descricao' => 'Regularizacao posterior',
        'data_referencia' => $destino->data_inicio->toDateString(),
        'chave_idempotencia' => 'fin61-liquidada-001',
        'regularizacao' => [
            'data_origem' => $s->data_inicio->toDateString(),
            'motivo' => 'Ajuste posterior a liquidacao',
        ],
    ], $f['user']->id);

    expect($r['criado'])->toBeTrue();

    expect(
        $r['item']->detalhes['regularizacao']['semana_id']
    )->toBe($s->id);

    expect($snapshot())->toBe($antes);
});


test('fin7 extrato inclui liquidacoes sem modificar historico', function (): void {

    $f = fin6cFixture('fin7-liquidacao');

    fin6cRegistar($f,fin6cDados($f,'100.00'));

    $tenant = $f['tenant']->id;

    $o = \Illuminate\Support\Facades\DB::table('financeiro_obrigacoes')
        ->where('tenant_id',$tenant)
        ->where('id',$f['oa'])
        ->sole();

    $a = \App\Models\FinanceiroApuramento::query()
        ->doTenant($tenant)
        ->findOrFail($o->apuramento_id);

    $snapshot = function () use ($tenant): array {

        $out = [];

        foreach ([
            'financeiro_semanas',
            'financeiro_apuramentos',
            'financeiro_itens',
            'financeiro_obrigacoes',
            'financeiro_lancamentos',
            'financeiro_pagamentos',
        ] as $table) {

            $out[$table] = \Illuminate\Support\Facades\DB::table($table)
                ->where('tenant_id',$tenant)
                ->orderBy('id')->get()->toJson();
        }

        return $out;
    };

    $antes = $snapshot();

    $svc = app(\App\Services\FinanceiroExtratoService::class);

    $r = $svc->dados(
        $tenant,
        $a->semana_id,
        $f['user'],
        'xlsx'
    );

    $folhas = $r['folhas'];

    expect(array_keys($folhas))->toBe([
        'Identificação',
        'Apuramentos',
        'Movimentos',
        'Obrigações',
        'Liquidações',
    ]);

    expect(count($folhas['Obrigações']))->toBeGreaterThan(1);

    expect(count($folhas['Liquidações']))->toBe(2);

    expect($folhas['Liquidações'][1][5])->toBe([
        'n'=>'100.00',
    ]);

    $bytes = \App\Support\FinanceiroXlsx::gerar($folhas);

    expect($bytes)->toContain('<v>100.00</v>');

    expect($snapshot())->toBe($antes);
});
