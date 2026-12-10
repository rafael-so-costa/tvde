<?php

/*
|--------------------------------------------------------------------------
| B02 - Isolamento entre organizacoes (varrimento de rotas)
|--------------------------------------------------------------------------
|
| O isolamento depende de filtro manual (tenant_id) em cada consulta, sem
| global scope. Este ficheiro cria um utilizador administrador da
| organizacao A e percorre TODAS as rotas protegidas pelo middleware
| "tenant" com ids inexistentes, registando as consultas SQL feitas.
|
| Regra: uma consulta de leitura, alteracao ou remocao a uma tabela que
| tem a coluna tenant_id tem de filtrar por tenant_id. Se aparecer uma
| nova rota sem filtro, o teste falha e indica a rota e a tabela.
|
| Tabelas legitimamente globais ficam em b02Globais(), com o motivo.
| Rotas/tabelas ja analisadas e aceites ficam em b02Aceites().
*/

use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

/**
 * Tabelas com tenant_id que sao consultadas sem esse filtro de forma
 * legitima (consultas por utilizador, antes de existir organizacao).
 */
function b02Globais(): array
{
    return [
        'users',
        'tenant_users',
        'user_roles',
        'user_permissions',
    ];
}

/**
 * Pares "tabela|METHOD uri" analisados e aceites, com o motivo em comentario.
 */
function b02Aceites(): array
{
    return [
        // 'tabela|GET api/exemplo/{id}', // motivo

        // Nota (chat_conversations): tenant_id NULL = conversa global (suporte
        // da plataforma). O filtro e ("tenant_id" = ? or "tenant_id" is null) e
        // exige sempre que o utilizador seja participante (ChatService).

        // AuditService recarrega com fresh() a rubrica acabada de gravar
        // nesta mesma operacao (id gerado no servidor, nao vem do cliente).
        'financeiro_rubricas|POST api/financeiro/rubricas/inicializar',
    ];
}

function b02TabelasComTenant(): array
{
    return collect(Schema::getTableListing())
        ->filter(fn (string $tabela): bool => Schema::hasColumn($tabela, 'tenant_id'))
        ->map(fn (string $tabela): string => Str::afterLast($tabela, '.'))
        ->values()
        ->all();
}

/**
 * Remove os blocos "(select ...)" por correspondencia de parenteses,
 * incluindo parenteses aninhados (ex.: sum(...) dentro da subconsulta).
 */
function b02SemSubconsultas(string $s): string
{
    while (preg_match('/\(\s*select\b/', $s, $m, PREG_OFFSET_CAPTURE) === 1) {
        $inicio = $m[0][1];
        $profundidade = 0;
        $fim = null;

        for ($i = $inicio, $n = strlen($s); $i < $n; $i++) {
            if ($s[$i] === '(') {
                $profundidade++;
            } elseif ($s[$i] === ')') {
                $profundidade--;

                if ($profundidade === 0) {
                    $fim = $i;

                    break;
                }
            }
        }

        if ($fim === null) {
            break;
        }

        $s = substr($s, 0, $inicio).substr($s, $fim + 1);
    }

    return $s;
}

/**
 * Analisa a consulta exterior (sem subconsultas). Devolve [tabela principal
 * ou null, texto onde procurar tenant_id]. Se a consulta exterior nao tem
 * FROM (ex.: select exists(...)), analisa a consulta completa.
 */
function b02Alvo(string $sql): array
{
    $completo = strtolower(trim($sql));
    $externo = $completo;

    // So se retiram as subconsultas; os agrupamentos de condicoes, como
    // ("tenant_id" = ? or "tenant_id" is null), ficam.
    $externo = b02SemSubconsultas($externo);

    $padroes = [
        '/^select\b.*?\bfrom\s+["`]?([a-z0-9_]+)["`]?/s',
        '/^update\s+["`]?([a-z0-9_]+)["`]?/',
        '/^delete\s+from\s+["`]?([a-z0-9_]+)["`]?/',
    ];

    foreach ([$externo, $completo] as $texto) {
        foreach ($padroes as $padrao) {
            if (preg_match($padrao, $texto, $m) === 1) {
                return [$m[1], $texto];
            }
        }
    }

    return [null, $completo];
}

/**
 * Devolve a tabela principal da consulta se ela tem tenant_id e a consulta
 * (select/update/delete) nao menciona tenant_id. Caso contrario, null.
 */
function b02TabelaSemTenant(string $sql, array $tabelas, array $globais = []): ?string
{
    [$tabela, $texto] = b02Alvo($sql);

    if ($tabela === null) {
        return null;
    }

    if (! in_array($tabela, $tabelas, true) || in_array($tabela, $globais, true)) {
        return null;
    }

    return str_contains($texto, 'tenant_id') ? null : $tabela;
}

function b02TabelaPrincipal(string $sql): ?string
{
    return b02Alvo($sql)[0];
}
function b02Rotas(): array
{
    $rotas = [];

    foreach (Route::getRoutes()->getRoutes() as $route) {
        if (in_array('tenant', $route->gatherMiddleware(), true)) {
            $rotas[] = $route;
        }
    }

    return $rotas;
}

function b02Metodo($route): string
{
    foreach ($route->methods() as $metodo) {
        if (! in_array($metodo, ['HEAD', 'OPTIONS'], true)) {
            return $metodo;
        }
    }

    return 'GET';
}

/**
 * Constroi o URL com ids inexistentes. null se nao for possivel
 * satisfazer a restricao de um parametro.
 */
function b02Url($route): ?string
{
    $falhou = false;

    $url = preg_replace_callback(
        '/\{([a-zA-Z_]+)\??\}/',
        function (array $m) use ($route, &$falhou): string {
            $nome = $m[1];
            $regra = $route->wheres[$nome] ?? null;
            $uuid = (string) Str::uuid();

            if ($regra === null) {
                return str_contains(strtolower($nome), 'id') ? $uuid : 'inexistente';
            }

            if (preg_match('#^(?:'.$regra.')$#', $uuid) === 1) {
                return $uuid;
            }

            $alternativas = explode('|', $regra);

            if (preg_match('/^[a-z0-9_-]+$/i', $alternativas[0]) === 1) {
                return $alternativas[0];
            }

            $falhou = true;

            return '';
        },
        $route->uri()
    );

    return $falhou ? null : '/'.ltrim($url, '/');
}

function b02Preparar($test): void
{
    $a = Tenant::create([
        'nome' => 'B02 Organizacao A',
        'slug' => 'b02-a',
        'ativo' => true,
    ]);

    Tenant::create([
        'nome' => 'B02 Organizacao B',
        'slug' => 'b02-b',
        'ativo' => true,
    ]);

    $user = User::factory()->create([
        'password' => Hash::make('SenhaTeste123!'),
        'ativo' => true,
    ]);

    TenantUser::create([
        'tenant_id' => $a->id,
        'user_id' => $user->id,
        'status' => 'ativo',
        'principal' => true,
    ]);

    $papel = Role::firstOrCreate(
        ['codigo' => 'admin_empresa'],
        ['nome' => 'Administrador da empresa', 'sistema' => true]
    );

    UserRole::create([
        'user_id' => $user->id,
        'role_id' => $papel->id,
        'tenant_id' => $a->id,
    ]);

    $test->postJson('/login', [
        'email' => $user->email,
        'password' => 'SenhaTeste123!',
    ])->assertOk();

    $test->withHeaders([
        'Origin' => 'http://localhost:8000',
        'Referer' => 'http://localhost:8000/',
        'Accept' => 'application/json',
    ]);
}

/**
 * Percorre as rotas uma unica vez por execucao e guarda o resultado.
 */
function b02Varrimento($test): array
{
    static $resultado = null;

    if ($resultado !== null) {
        return $resultado;
    }

    set_time_limit(0);

    Http::fake();
    Queue::fake();

    // Em producao estas funcionalidades estao ativas; nos testes vem
    // desativadas por omissao e responderiam 503 antes de qualquer consulta.
    config([
        'billing.credits.enabled' => true,
        'billing.credits.spending_enabled' => true,
        'billing.credits.partial_enabled' => true,
        'billing.advance_payments.enabled' => true,
        'billing.coupons.enabled' => true,
    ]);

    b02Preparar($test);

    $tabelas = b02TabelasComTenant();
    $globais = b02Globais();
    $aceites = b02Aceites();

    $atual = null;
    $consultas = [];

    DB::listen(function ($consulta) use (&$atual, &$consultas): void {
        if ($atual !== null) {
            $consultas[] = [$atual, $consulta->sql];
        }
    });

    $semFiltro = [];
    $vistas = [];
    $estados = [];
    $amostra = [];
    $totalConsultas = 0;
    $erros = [];
    $varridas = 0;
    $saltadas = [];

    foreach (b02Rotas() as $route) {
        $url = b02Url($route);
        $metodo = b02Metodo($route);
        $modelo = $metodo.' '.$route->uri();

        if ($url === null) {
            $saltadas[] = $modelo;

            continue;
        }

        $atual = $modelo;
        $consultas = [];

        try {
            $estado = $test->json($metodo, $url)->getStatusCode();
        } catch (Throwable $e) {
            $estado = 'EXC '.get_class($e).': '.Str::limit($e->getMessage(), 120);
        }

        $atual = null;
        $varridas++;
        $totalConsultas += count($consultas);
        $chaveEstado = is_int($estado) ? (string) $estado : 'excecao';
        $estados[$chaveEstado] = ($estados[$chaveEstado] ?? 0) + 1;

        if (count($amostra) < 8) {
            $amostra[$modelo] = $chaveEstado.' q='.count($consultas);
        }

        if (! is_int($estado) || $estado >= 500) {
            $erros[$modelo] = $estado;
        }

        foreach ($consultas as [$origem, $sql]) {
            $principal = b02TabelaPrincipal($sql);

            if (
                $principal !== null
                && in_array($principal, $tabelas, true)
                && str_contains(strtolower($sql), 'tenant_id')
            ) {
                $vistas[$principal] = true;
            }

            $tabela = b02TabelaSemTenant($sql, $tabelas, $globais);

            if ($tabela === null || in_array($tabela.'|'.$origem, $aceites, true)) {
                continue;
            }

            $semFiltro[$tabela.'|'.$origem] = Str::limit($sql, 160);
        }
    }

    $resultado = [
        'varridas' => $varridas,
        'saltadas' => $saltadas,
        'semFiltro' => $semFiltro,
        'erros' => $erros,
        'vistas' => array_keys($vistas),
        'estados' => $estados,
        'amostra' => $amostra,
        'totalConsultas' => $totalConsultas,
    ];

    return $resultado;
}

test('b02 o analisador reconhece consultas sem filtro de tenant', function (): void {
    $tabelas = ['veiculos', 'users'];

    expect(b02TabelaSemTenant('select * from "veiculos" where "id" = ? limit 1', $tabelas))->toBe('veiculos');
    expect(b02TabelaSemTenant('select count(*) as aggregate from "veiculos"', $tabelas))->toBe('veiculos');
    expect(b02TabelaSemTenant('update "veiculos" set "x" = ? where "id" = ?', $tabelas))->toBe('veiculos');
    expect(b02TabelaSemTenant('delete from "veiculos" where "id" = ?', $tabelas))->toBe('veiculos');

    expect(b02TabelaSemTenant('select * from "veiculos" where "id" = ? and "tenant_id" = ? limit 1', $tabelas))->toBeNull();
    expect(b02TabelaSemTenant('select * from "veiculos" where "veiculos"."tenant_id" = ?', $tabelas))->toBeNull();
    expect(b02TabelaSemTenant('select * from "outra" where "id" = ?', $tabelas))->toBeNull();
    expect(b02TabelaSemTenant('insert into "veiculos" ("id") values (?)', $tabelas))->toBeNull();
    expect(b02TabelaSemTenant('select * from "users" where "id" = ?', $tabelas, ['users']))->toBeNull();

    // A tabela principal e a da consulta exterior, nao a de uma subconsulta.
    expect(b02TabelaSemTenant('select "a".*, (select sum("v"."n") from "veiculos" as "v" where "a"."id" = "v"."a_id") as s from "a" where "a"."id" = ?', $tabelas))->toBeNull();
    // Um tenant_id numa subconsulta nao protege a consulta exterior.
    expect(b02TabelaSemTenant('select * from "veiculos" where "id" in (select "id" from "x" where "tenant_id" = ?)', $tabelas))->toBe('veiculos');
    // Agrupamento de condicoes com tenant_id conta como filtro.
    expect(b02TabelaSemTenant('select * from "veiculos" where ("tenant_id" = ? or "tenant_id" is null) and "id" = ?', $tabelas))->toBeNull();
    expect(b02TabelaSemTenant('select * from "veiculos" where ("a" = ? or "b" = ?) and "id" = ?', $tabelas))->toBe('veiculos');
    // exists() so tem FROM dentro dos parenteses: analisa-se a consulta completa.
    expect(b02TabelaSemTenant('select exists(select * from "veiculos" where "id" = ?) as "exists"', $tabelas))->toBe('veiculos');
    expect(b02TabelaSemTenant('select exists(select * from "veiculos" where "id" = ? and "tenant_id" = ?) as "exists"', $tabelas))->toBeNull();
});

test('b02 nenhuma rota de organizacao usa route-model binding implicito', function (): void {
    $encontrados = [];
    $total = 0;

    foreach (b02Rotas() as $route) {
        $total++;
        $acao = $route->getAction('uses');

        if ($acao instanceof Closure) {
            $reflexao = new ReflectionFunction($acao);
        } else {
            $nome = (string) $route->getActionName();
            [$classe, $metodo] = array_pad(explode('@', $nome, 2), 2, '__invoke');

            if (! class_exists($classe) || ! method_exists($classe, $metodo)) {
                continue;
            }

            $reflexao = new ReflectionMethod($classe, $metodo);
        }

        foreach ($reflexao->getParameters() as $parametro) {
            $tipo = $parametro->getType();

            if (! $tipo instanceof ReflectionNamedType || $tipo->isBuiltin()) {
                continue;
            }

            if (
                is_subclass_of($tipo->getName(), Model::class)
                && in_array($parametro->getName(), $route->parameterNames(), true)
            ) {
                $encontrados[] = b02Metodo($route).' '.$route->uri().' -> $'.$parametro->getName();
            }
        }
    }

    expect($total)->toBeGreaterThan(50);

    if ($encontrados !== []) {
        $this->fail(
            "Rotas com route-model binding implicito (ignora tenant_id):\n"
            .implode("\n", $encontrados)
        );
    }

    expect($encontrados)->toBeEmpty();
});

test('b02 todas as consultas das rotas de organizacao filtram por tenant_id', function (): void {
    $r = b02Varrimento($this);

    expect($r['varridas'])->toBeGreaterThan(50);

    // Salvaguarda: se o varrimento mal chega aos controladores, passar nao prova nada.
    $vistas = array_values(array_diff($r['vistas'], ['saas_subscriptions']));
    sort($vistas);

    if (count($vistas) < 8) {
        $this->fail(
            'Varrimento pouco profundo: so viu '.count($vistas)
            .' tabelas filtradas por tenant_id: '.implode(', ', $vistas)
            ."\nEstados: ".json_encode($r['estados'])
            ."\nConsultas registadas: ".$r['totalConsultas']
            ."\nAmostra: ".json_encode($r['amostra'], JSON_UNESCAPED_SLASHES)
        );
    }

    if ($r['semFiltro'] !== []) {
        $linhas = [];

        foreach ($r['semFiltro'] as $chave => $sql) {
            $linhas[] = $chave.'  =>  '.$sql;
        }

        sort($linhas);

        $this->fail(
            'Consultas sem tenant_id ('.count($linhas).') em '.$r['varridas']
            ." rotas varridas:\n".implode("\n", $linhas)
        );
    }

    expect($r['semFiltro'])->toBeEmpty();
});

test('b02 nenhuma rota de organizacao rebenta com ids inexistentes', function (): void {
    $r = b02Varrimento($this);

    if ($r['erros'] !== []) {
        $linhas = [];

        foreach ($r['erros'] as $rota => $estado) {
            $linhas[] = $rota.'  =>  '.$estado;
        }

        sort($linhas);

        $this->fail(
            'Rotas com erro 5xx ou excecao ('.count($linhas).") :\n".implode("\n", $linhas)
        );
    }

    expect($r['erros'])->toBeEmpty();
});