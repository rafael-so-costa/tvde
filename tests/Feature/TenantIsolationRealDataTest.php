<?php

/*
|--------------------------------------------------------------------------
| B02 - Isolamento entre organizacoes com dados reais
|--------------------------------------------------------------------------
|
| Cria registos reais na organizacao B (empresa, motorista, proprietario,
| veiculo) e tenta le-los, altera-los e apaga-los como administrador da
| organizacao A. Esperado: 403/404 e nada alterado na B.
|
| Controlo: os MESMOS pedidos, feitos pelo administrador da B, tem de ter
| sucesso. Sem isto, um 404 podia dever-se a um corpo invalido ou a uma
| rota mal escrita, e nao ao isolamento.
|
| O varrimento (TenantIsolationSweepTest) usa ids inexistentes e nos PATCH o
| FormRequest valida antes do controlador procurar o registo; aqui os
| corpos sao validos para o pedido chegar a procura.
*/

use App\Models\Motorista;
use App\Models\Proprietario;
use App\Models\Role;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Models\UserRole;
use App\Models\Veiculo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function b02dUtilizador(Tenant $tenant, string $email): User
{
    $user = User::factory()->create([
        'email' => $email,
        'password' => Hash::make('SenhaTeste123!'),
        'ativo' => true,
    ]);

    TenantUser::create([
        'tenant_id' => $tenant->id,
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
        'tenant_id' => $tenant->id,
    ]);

    return $user;
}

function b02dEntrar($test, User $user): void
{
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
 * Cria os 4 registos de uma organizacao. $marca ('01', '02') torna unicos
 * NIF, email, matricula e chassi.
 */
function b02dDados(Tenant $tenant, string $marca): array
{
    $empresa = (string) Str::uuid();

    DB::table('empresas')->insert([
        'id' => $empresa,
        'tenant_id' => $tenant->id,
        'nome_empresa' => 'Empresa '.$marca,
        'nif' => '5000000'.$marca,
    ]);

    $motorista = new Motorista([
        'nome_completo' => 'Motorista '.$marca,
        'nif' => '2500000'.$marca,
        'email' => 'motorista'.$marca.'@b02.test',
    ]);
    $motorista->tenant_id = $tenant->id;
    $motorista->ativo = true;
    $motorista->save();

    $proprietario = new Proprietario([
        'tipo' => 'pessoa_fisica',
        'nome_completo' => 'Proprietario '.$marca,
        'nif' => '2600000'.$marca,
        'email' => 'proprietario'.$marca.'@b02.test',
        'telemovel' => '+351912345678',
        'data_nascimento' => '1980-01-01',
        'tipo_documento' => 'cartao_cidadao',
        'numero_documento' => '123456'.$marca,
        'documento_valid_until' => '2030-01-01',
        'endereco_rua' => 'Rua B02',
        'endereco_cidade' => 'Lisboa',
        'endereco_cep' => '1000-100',
    ]);
    $proprietario->tenant_id = $tenant->id;
    $proprietario->sincronizarCadastro();
    $proprietario->save();

    $veiculo = new Veiculo([
        'matricula' => 'AA-'.$marca.'-AA',
        'data_matricula' => '2024-01-10',
        'marca' => 'Tesla',
        'modelo' => 'Model 3',
        'cor' => 'Branco',
        'combustivel' => 'El'."\u{00e9}".'trico',
        'lugares' => 5,
        'portas' => 4,
        'chassi' => 'WVWZZZ1JZXW0000'.$marca,
        'potencia' => 283,
        'proprietario_id' => $proprietario->id,
        'carta_verde' => 'CV-'.$marca,
        'carta_verde_valid_until' => '2030-01-01',
        'inspecao_tvde' => 'ITVDE-'.$marca,
        'inspecao_tvde_valid_until' => '2030-06-01',
        'uber_valid_until' => '2030-07-01',
        'bolt_valid_until' => '2030-08-01',
        'extintor_valid_until' => '2030-09-01',
        'valor_caucao' => 500,
        'valor_aluguel' => 250,
        'via_verde' => 'VV-'.$marca,
        'fotos_galeria' => [],
    ]);
    $veiculo->tenant_id = $tenant->id;
    $veiculo->sincronizarCadastro();
    $veiculo->save();

    return [
        'empresa' => $empresa,
        'motorista' => (string) $motorista->id,
        'proprietario' => (string) $proprietario->id,
        'veiculo' => (string) $veiculo->id,
    ];
}

function b02dSnapshot(array $ids): array
{
    $tabelas = [
        'empresa' => 'empresas',
        'motorista' => 'motoristas',
        'proprietario' => 'proprietarios',
        'veiculo' => 'veiculos',
    ];

    $resultado = [];

    foreach ($tabelas as $chave => $tabela) {
        $linha = DB::table($tabela)->where('id', $ids[$chave])->first();
        $resultado[$chave] = $linha === null ? null : (array) $linha;
    }

    return $resultado;
}

/**
 * [metodo, url, corpo, o dono (B) deve ter sucesso?]. A ordem importa: os
 * DELETE vem depois dos restantes pedidos do mesmo recurso e os
 * dependentes (veiculo) antes dos de que dependem (proprietario).
 */
function b02dCasos(array $ids): array
{
    $e = $ids['empresa'];
    $m = $ids['motorista'];
    $p = $ids['proprietario'];
    $v = $ids['veiculo'];

    return [
        ['GET', "/api/motoristas/$m", [], true],
        ['PATCH', "/api/motoristas/$m", ['nome_completo' => 'Alterado'], true],
        ['PATCH', "/api/motoristas/$m/status", ['ativo' => false], true],
        ['GET', "/api/motoristas/$m/foto", [], false],
        ['DELETE', "/api/motoristas/$m", [], true],

        ['GET', "/api/veiculos/$v", [], true],
        ['PATCH', "/api/veiculos/$v", ['cor' => 'Preto'], true],
        ['PATCH', "/api/veiculos/$v/status", ['ativo' => false], true],
        ['DELETE', "/api/veiculos/$v", [], true],

        ['GET', "/api/proprietarios/$p", [], true],
        ['PATCH', "/api/proprietarios/$p", ['nome_completo' => 'Alterado'], true],
        ['PATCH', "/api/proprietarios/$p/status", ['ativo' => false], true],
        ['DELETE', "/api/proprietarios/$p", [], true],

        ['GET', "/api/empresas/$e", [], true],
        ['PATCH', "/api/empresas/$e", ['privacidade_contacto_email' => 'alterado@b02.test'], true],
        ['GET', "/api/empresas/$e/logo", [], false],
        ['DELETE', "/api/empresas/$e/logo", [], false],
        ['DELETE', "/api/empresas/$e", [], true],
    ];
}

function b02dCenario(): array
{
    $a = Tenant::create(['nome' => 'B02 Real A', 'slug' => 'b02-real-a', 'ativo' => true]);
    $b = Tenant::create(['nome' => 'B02 Real B', 'slug' => 'b02-real-b', 'ativo' => true]);

    return [
        'userA' => b02dUtilizador($a, 'admin.a@b02.test'),
        'userB' => b02dUtilizador($b, 'admin.b@b02.test'),
        'idsA' => b02dDados($a, '01'),
        'idsB' => b02dDados($b, '02'),
    ];
}

test('b02 a organizacao A nao le, altera nem apaga registos da B', function (): void {
    $c = b02dCenario();
    $antes = b02dSnapshot($c['idsB']);

    b02dEntrar($this, $c['userA']);

    $falhas = [];

    foreach (b02dCasos($c['idsB']) as [$metodo, $url, $corpo]) {
        $estado = $this->json($metodo, $url, $corpo)->getStatusCode();

        if (! in_array($estado, [403, 404], true)) {
            $falhas[] = $metodo.' '.$url.'  =>  '.$estado;
        }
    }

    $depois = b02dSnapshot($c['idsB']);

    foreach ($antes as $chave => $linha) {
        if ($linha !== $depois[$chave]) {
            $falhas[] = 'REGISTO ALTERADO/APAGADO NA B: '.$chave;
        }
    }

    if ($falhas !== []) {
        $this->fail("Acesso indevido a dados da organizacao B:\n".implode("\n", $falhas));
    }

    expect($falhas)->toBeEmpty();
});

test('b02 controlo: o dono (B) tem sucesso nos mesmos pedidos', function (): void {
    $c = b02dCenario();

    b02dEntrar($this, $c['userB']);

    $falhas = [];

    foreach (b02dCasos($c['idsB']) as [$metodo, $url, $corpo, $deveTerSucesso]) {
        if (! $deveTerSucesso) {
            continue;
        }

        $estado = $this->json($metodo, $url, $corpo)->getStatusCode();

        if ($estado < 200 || $estado >= 300) {
            $falhas[] = $metodo.' '.$url.'  =>  '.$estado;
        }
    }

    if ($falhas !== []) {
        $this->fail("O dono nao conseguiu fazer o pedido (o teste de isolamento nao prova nada):\n".implode("\n", $falhas));
    }

    expect($falhas)->toBeEmpty();
});