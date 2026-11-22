<?php

use App\Models\Empresa;
use App\Models\Permission;
use App\Models\Role;
use App\Models\RolePermission;
use App\Models\Tenant;
use App\Models\TenantUser;
use App\Models\User;
use App\Models\UserRole;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

function empresaSpaHeaders(): array
{
    return [
        'Origin' => 'http://localhost:8000',
        'Referer' => 'http://localhost:8000/',
        'Accept' => 'application/json',
    ];
}

function criarTenantEmpresa(string $nome, string $slug): Tenant
{
    return Tenant::create([
        'nome' => $nome,
        'slug' => $slug,
        'ativo' => true,
    ]);
}

function criarUsuarioEmpresa(
    string $email,
    Tenant $tenant,
    string $nivel
): User {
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
        'codigo' => 'empresas',
        'modulo' => 'empresas',
        'nome' => 'Empresas',
    ]);

    RolePermission::create([
        'role_id' => $role->id,
        'permission_id' => $permission->id,
        'nivel' => $nivel,
    ]);

    return $user;
}

function autenticarUsuarioEmpresa($test, User $user): void
{
    $test->postJson('/login', [
        'email' => $user->email,
        'password' => 'SenhaTeste123!',
    ])->assertOk();
}

function criarEmpresaNoTenant(
    Tenant $tenant,
    string $nome,
    string $nif
): Empresa {
    $empresa = new Empresa([
        'nome_empresa' => $nome,
        'nif' => $nif,
    ]);

    $empresa->tenant_id = $tenant->id;
    $empresa->save();

    return $empresa;
}

test('rotas de empresas exigem autenticação', function () {
    $this->withHeaders(empresaSpaHeaders())
        ->getJson('/api/empresas')
        ->assertUnauthorized();
});

test('cliente não pode definir tenant id ao criar empresa', function () {
    $tenant = criarTenantEmpresa(
        'Empresa Tenant',
        'empresa-tenant-prohibited'
    );

    $user = criarUsuarioEmpresa(
        'empresa.prohibited@frotapro.test',
        $tenant,
        'configurar'
    );

    autenticarUsuarioEmpresa($this, $user);

    $outroTenant = criarTenantEmpresa(
        'Outro Tenant',
        'outro-tenant-prohibited'
    );

    $this->withHeaders(empresaSpaHeaders())
        ->postJson('/api/empresas', [
            'tenant_id' => $outroTenant->id,
            'nome_empresa' => 'Empresa Maliciosa',
            'nif' => '500000000',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('tenant_id');

    $this->assertDatabaseMissing('empresas', [
        'nome_empresa' => 'Empresa Maliciosa',
    ]);
});

test('tenant da empresa é definido pelo contexto e defaults são aplicados', function () {
    $tenant = criarTenantEmpresa(
        'Tenant Contexto',
        'tenant-contexto-empresa'
    );

    $user = criarUsuarioEmpresa(
        'empresa.contexto@frotapro.test',
        $tenant,
        'configurar'
    );

    autenticarUsuarioEmpresa($this, $user);

    $response = $this->withHeaders(empresaSpaHeaders())
        ->postJson('/api/empresas', [
            'nome_empresa' => 'Frota Lisboa Lda',
            'nif' => '500000018',
            'email' => 'geral@frotalisboa.pt',
            'capital_social' => 25000.50,
        ]);

    $response
        ->assertCreated()
        ->assertJsonPath('data.tenant_id', $tenant->id)
        ->assertJsonPath('data.nome_empresa', 'Frota Lisboa Lda')
        ->assertJsonPath('data.ativo', true)
        ->assertJsonPath('data.status_cadastro', 'pendente');

    $this->assertDatabaseHas('empresas', [
        'tenant_id' => $tenant->id,
        'nome_empresa' => 'Frota Lisboa Lda',
        'nif' => '500000018',
        'ativo' => true,
        'status_cadastro' => 'pendente',
    ]);
});

test('listagem retorna apenas empresas do tenant atual', function () {
    $tenantA = criarTenantEmpresa(
        'Tenant A',
        'tenant-a-listagem'
    );

    $tenantB = criarTenantEmpresa(
        'Tenant B',
        'tenant-b-listagem'
    );

    $user = criarUsuarioEmpresa(
        'empresa.listagem@frotapro.test',
        $tenantA,
        'visualizar'
    );

    criarEmpresaNoTenant(
        $tenantA,
        'Empresa Visível',
        '500000026'
    );

    criarEmpresaNoTenant(
        $tenantB,
        'Empresa Oculta',
        '500000034'
    );

    autenticarUsuarioEmpresa($this, $user);

    $response = $this->withHeaders(empresaSpaHeaders())
        ->getJson('/api/empresas')
        ->assertOk();

    $response
        ->assertJsonCount(1, 'data')
        ->assertJsonPath('data.0.nome_empresa', 'Empresa Visível');

    $nomes = collect($response->json('data'))
        ->pluck('nome_empresa');

    expect($nomes)
        ->toContain('Empresa Visível')
        ->not->toContain('Empresa Oculta');
});

test('utilizador não consegue consultar empresa de outro tenant', function () {
    $tenantA = criarTenantEmpresa(
        'Tenant A',
        'tenant-a-show'
    );

    $tenantB = criarTenantEmpresa(
        'Tenant B',
        'tenant-b-show'
    );

    $user = criarUsuarioEmpresa(
        'empresa.show@frotapro.test',
        $tenantA,
        'visualizar'
    );

    $empresaB = criarEmpresaNoTenant(
        $tenantB,
        'Empresa Tenant B',
        '500000042'
    );

    autenticarUsuarioEmpresa($this, $user);

    $this->withHeaders(empresaSpaHeaders())
        ->getJson("/api/empresas/{$empresaB->id}")
        ->assertNotFound();
});

test('utilizador não consegue alterar nem apagar empresa de outro tenant', function () {
    $tenantA = criarTenantEmpresa(
        'Tenant A',
        'tenant-a-write'
    );

    $tenantB = criarTenantEmpresa(
        'Tenant B',
        'tenant-b-write'
    );

    $user = criarUsuarioEmpresa(
        'empresa.write@frotapro.test',
        $tenantA,
        'configurar'
    );

    $empresaB = criarEmpresaNoTenant(
        $tenantB,
        'Empresa Protegida',
        '500000050'
    );

    autenticarUsuarioEmpresa($this, $user);

    $this->withHeaders(empresaSpaHeaders())
        ->patchJson("/api/empresas/{$empresaB->id}", [
            'nome_empresa' => 'Empresa Invadida',
        ])
        ->assertNotFound();

    $this->assertDatabaseHas('empresas', [
        'id' => $empresaB->id,
        'nome_empresa' => 'Empresa Protegida',
    ]);

    $this->withHeaders(empresaSpaHeaders())
        ->deleteJson("/api/empresas/{$empresaB->id}")
        ->assertNotFound();

    $this->assertDatabaseHas('empresas', [
        'id' => $empresaB->id,
    ]);
});

test('nível visualizar permite leitura mas bloqueia criação', function () {
    $tenant = criarTenantEmpresa(
        'Tenant Visualizar',
        'tenant-visualizar'
    );

    $user = criarUsuarioEmpresa(
        'empresa.visualizar@frotapro.test',
        $tenant,
        'visualizar'
    );

    criarEmpresaNoTenant(
        $tenant,
        'Empresa Existente',
        '500000069'
    );

    autenticarUsuarioEmpresa($this, $user);

    $this->withHeaders(empresaSpaHeaders())
        ->getJson('/api/empresas')
        ->assertOk();

    $this->withHeaders(empresaSpaHeaders())
        ->postJson('/api/empresas', [
            'nome_empresa' => 'Empresa Não Permitida',
            'nif' => '500000077',
        ])
        ->assertForbidden()
        ->assertJsonPath(
            'message',
            'Sem permissão suficiente para este recurso.'
        );

    $this->assertDatabaseMissing('empresas', [
        'nome_empresa' => 'Empresa Não Permitida',
    ]);
});

test('nível configurar permite criar atualizar e apagar empresa do próprio tenant', function () {
    $tenant = criarTenantEmpresa(
        'Tenant Configurar',
        'tenant-configurar'
    );

    $user = criarUsuarioEmpresa(
        'empresa.configurar@frotapro.test',
        $tenant,
        'configurar'
    );

    autenticarUsuarioEmpresa($this, $user);

    $createResponse = $this->withHeaders(empresaSpaHeaders())
        ->postJson('/api/empresas', [
            'nome_empresa' => 'Empresa CRUD',
            'nif' => '500000085',
            'email' => 'crud@empresa.pt',
        ])
        ->assertCreated();

    $empresaId = $createResponse->json('data.id');

    expect($empresaId)->not->toBeNull();

    $this->withHeaders(empresaSpaHeaders())
        ->patchJson("/api/empresas/{$empresaId}", [
            'nome_empresa' => 'Empresa CRUD Atualizada',
            'status_cadastro' => 'ativo',
        ])
        ->assertOk()
        ->assertJsonPath(
            'data.nome_empresa',
            'Empresa CRUD Atualizada'
        )
        ->assertJsonPath(
            'data.status_cadastro',
            'ativo'
        );

    $this->assertDatabaseHas('empresas', [
        'id' => $empresaId,
        'tenant_id' => $tenant->id,
        'nome_empresa' => 'Empresa CRUD Atualizada',
        'status_cadastro' => 'ativo',
    ]);

    $this->withHeaders(empresaSpaHeaders())
        ->deleteJson("/api/empresas/{$empresaId}")
        ->assertNoContent();

    $this->assertDatabaseMissing('empresas', [
        'id' => $empresaId,
    ]);
});
test(
    'tenant saas single company não pode criar segunda empresa',
    function () {
        $tenant =
            criarTenantEmpresa(
                'Tenant SaaS',
                'tenant-saas-single'
            );

        $tenant->settings = [
            'onboarding' => [
                'required' => false,
                'completed_at' => now()->toISOString(),
            ],
            'features' => [
                'multi_company' => false,
            ],
        ];

        $tenant->save();

        criarEmpresaNoTenant(
            $tenant,
            'Empresa Principal',
            '500100004'
        );

        $user =
            criarUsuarioEmpresa(
                'single.company@frotapro.test',
                $tenant,
                'configurar'
            );

        autenticarUsuarioEmpresa(
            $this,
            $user
        );

        $this
            ->withHeaders(
                empresaSpaHeaders()
            )
            ->postJson(
                '/api/empresas',
                [
                    'nome_empresa' => 'Segunda Empresa',

                    'nif' => '500100012',
                ]
            )
            ->assertForbidden()
            ->assertJsonPath(
                'message',
                'O plano atual permite apenas uma empresa.'
            );

        $this->assertDatabaseMissing(
            'empresas',
            [
                'tenant_id' => $tenant->id,

                'nome_empresa' => 'Segunda Empresa',
            ]
        );
    }
);

test(
    'tenant saas single company não pode eliminar empresa principal',
    function () {
        $tenant =
            criarTenantEmpresa(
                'Tenant SaaS Protegido',
                'tenant-saas-protegido'
            );

        $tenant->settings = [
            'onboarding' => [
                'required' => false,
            ],
            'features' => [
                'multi_company' => false,
            ],
        ];

        $tenant->save();

        $empresa =
            criarEmpresaNoTenant(
                $tenant,
                'Empresa Principal',
                '500100020'
            );

        $user =
            criarUsuarioEmpresa(
                'protected.company@frotapro.test',
                $tenant,
                'configurar'
            );

        autenticarUsuarioEmpresa(
            $this,
            $user
        );

        $this
            ->withHeaders(
                empresaSpaHeaders()
            )
            ->deleteJson(
                "/api/empresas/{$empresa->id}"
            )
            ->assertForbidden()
            ->assertJsonPath(
                'message',
                'A empresa principal não pode ser eliminada.'
            );

        $this->assertDatabaseHas(
            'empresas',
            [
                'id' => $empresa->id,
            ]
        );
    }
);

test(
    'tenant legado mantém suporte multiempresa',
    function () {
        $tenant =
            criarTenantEmpresa(
                'Tenant Legado',
                'tenant-legado-multi'
            );

        criarEmpresaNoTenant(
            $tenant,
            'Empresa Um',
            '500100039'
        );

        $user =
            criarUsuarioEmpresa(
                'legacy.multi@frotapro.test',
                $tenant,
                'configurar'
            );

        autenticarUsuarioEmpresa(
            $this,
            $user
        );

        $response =
            $this
                ->withHeaders(
                    empresaSpaHeaders()
                )
                ->postJson(
                    '/api/empresas',
                    [
                        'nome_empresa' => 'Empresa Dois',

                        'nif' => '500100047',
                    ]
                )
                ->assertCreated();

        $empresaId =
            $response->json(
                'data.id'
            );

        $this
            ->withHeaders(
                empresaSpaHeaders()
            )
            ->deleteJson(
                "/api/empresas/{$empresaId}"
            )
            ->assertNoContent();
    }
);

test(
    'empresa normaliza dados portugueses antes de guardar',
    function () {
        $tenant = criarTenantEmpresa(
            'Tenant Normalização',
            'tenant-normalizacao-empresa'
        );

        $user = criarUsuarioEmpresa(
            'normalizacao.empresa@frotapro.test',
            $tenant,
            'configurar'
        );

        autenticarUsuarioEmpresa(
            $this,
            $user
        );

        $response = $this
            ->withHeaders(
                empresaSpaHeaders()
            )
            ->postJson(
                '/api/empresas',
                [
                    'nome_empresa' => 'Empresa Normalizada Lda',

                    'nif' => 'PT 501 234 560',

                    'email' => '  GERAL@EMPRESA.PT  ',

                    'telemovel' => '+351 912 345 678',

                    'endereco_cep' => '1000 001',

                    'iban' => 'PT50 1234 4321 1234 5678 9017 2',
                ]
            )
            ->assertCreated();

        $response
            ->assertJsonPath(
                'data.nif',
                '501234560'
            )
            ->assertJsonPath(
                'data.email',
                'geral@empresa.pt'
            )
            ->assertJsonPath(
                'data.telemovel',
                '+351912345678'
            )
            ->assertJsonPath(
                'data.endereco_cep',
                '1000-001'
            )
            ->assertJsonPath(
                'data.iban',
                'PT50123443211234567890172'
            );

        $this->assertDatabaseHas(
            'empresas',
            [
                'tenant_id' => $tenant->id,

                'nif' => '501234560',

                'email' => 'geral@empresa.pt',

                'telemovel' => '+351912345678',

                'endereco_cep' => '1000-001',

                'iban' => 'PT50123443211234567890172',
            ]
        );
    }
);

test(
    'empresa rejeita dados portugueses estruturalmente invalidos',
    function () {
        $tenant = criarTenantEmpresa(
            'Tenant Inválido',
            'tenant-invalido-empresa'
        );

        $user = criarUsuarioEmpresa(
            'invalido.empresa@frotapro.test',
            $tenant,
            'configurar'
        );

        autenticarUsuarioEmpresa(
            $this,
            $user
        );

        $this
            ->withHeaders(
                empresaSpaHeaders()
            )
            ->postJson(
                '/api/empresas',
                [
                    'nome_empresa' => 'Empresa Inválida',

                    'nif' => '123456780',

                    'telemovel' => '123456780',

                    'endereco_cep' => '0000-000',

                    'iban' => 'PT50123443211234567890173',
                ]
            )
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'nif',
                'telemovel',
                'endereco_cep',
                'iban',
            ]);

        $this->assertDatabaseMissing(
            'empresas',
            [
                'tenant_id' => $tenant->id,

                'nome_empresa' => 'Empresa Inválida',
            ]
        );
    }
);

test(
    'nif de empresa não pode repetir dentro do mesmo tenant',
    function () {
        $tenant = criarTenantEmpresa(
            'Tenant NIF Único',
            'tenant-nif-unico'
        );

        criarEmpresaNoTenant(
            $tenant,
            'Empresa Existente',
            '501234560'
        );

        $user = criarUsuarioEmpresa(
            'nif.unico@frotapro.test',
            $tenant,
            'configurar'
        );

        autenticarUsuarioEmpresa(
            $this,
            $user
        );

        $this
            ->withHeaders(
                empresaSpaHeaders()
            )
            ->postJson(
                '/api/empresas',
                [
                    'nome_empresa' => 'Empresa Duplicada',

                    'nif' => 'PT 501 234 560',
                ]
            )
            ->assertUnprocessable()
            ->assertJsonValidationErrors(
                'nif'
            );

        $this->assertDatabaseMissing(
            'empresas',
            [
                'tenant_id' => $tenant->id,

                'nome_empresa' => 'Empresa Duplicada',
            ]
        );
    }
);

test(
    'mesmo nif de empresa pode existir em tenants diferentes',
    function () {
        $tenantA = criarTenantEmpresa(
            'Tenant NIF A',
            'tenant-nif-a'
        );

        $tenantB = criarTenantEmpresa(
            'Tenant NIF B',
            'tenant-nif-b'
        );

        criarEmpresaNoTenant(
            $tenantB,
            'Empresa Outro Tenant',
            '501234560'
        );

        $user = criarUsuarioEmpresa(
            'nif.outro.tenant@frotapro.test',
            $tenantA,
            'configurar'
        );

        autenticarUsuarioEmpresa(
            $this,
            $user
        );

        $this
            ->withHeaders(
                empresaSpaHeaders()
            )
            ->postJson(
                '/api/empresas',
                [
                    'nome_empresa' => 'Empresa Tenant Atual',

                    'nif' => '501234560',
                ]
            )
            ->assertCreated();

        $this->assertDatabaseHas(
            'empresas',
            [
                'tenant_id' => $tenantA->id,

                'nif' => '501234560',
            ]
        );

        $this->assertDatabaseHas(
            'empresas',
            [
                'tenant_id' => $tenantB->id,

                'nif' => '501234560',
            ]
        );
    }
);

test(
    'atualizacao de empresa normaliza dados e ignora o proprio nif na unicidade',
    function () {
        $tenant = criarTenantEmpresa(
            'Tenant Update Empresa',
            'tenant-update-empresa'
        );

        $empresa = criarEmpresaNoTenant(
            $tenant,
            'Empresa Original',
            '501234560'
        );

        $user = criarUsuarioEmpresa(
            'update.empresa@frotapro.test',
            $tenant,
            'configurar'
        );

        autenticarUsuarioEmpresa(
            $this,
            $user
        );

        $this
            ->withHeaders(
                empresaSpaHeaders()
            )
            ->patchJson(
                "/api/empresas/{$empresa->id}",
                [
                    'nif' => 'PT 501 234 560',

                    'email' => '  NOVO@EMPRESA.PT ',

                    'telemovel' => '00351 213 456 789',

                    'endereco_cep' => '1999 999',
                ]
            )
            ->assertOk()
            ->assertJsonPath(
                'data.nif',
                '501234560'
            )
            ->assertJsonPath(
                'data.email',
                'novo@empresa.pt'
            )
            ->assertJsonPath(
                'data.telemovel',
                '+351213456789'
            )
            ->assertJsonPath(
                'data.endereco_cep',
                '1999-999'
            );

        $this->assertDatabaseHas(
            'empresas',
            [
                'id' => $empresa->id,

                'nif' => '501234560',

                'email' => 'novo@empresa.pt',

                'telemovel' => '+351213456789',

                'endereco_cep' => '1999-999',
            ]
        );
    }
);

/*
 * FROTAPRO_4R14B4Y
 *
 * Testes HTTP utilizando exclusivamente
 * SQLite em memoria.
 *
 * A remocao de colunas acontece apenas na
 * base temporaria do teste.
 */

test(
    '4r14b4y API anuncia RGPD disponivel com schema completo',
    function (): void {
        $tenant = criarTenantEmpresa(
            'Tenant RGPD Schema',
            'tenant-rgpd-schema-4y'
        );

        $user = criarUsuarioEmpresa(
            'rgpd-schema-4y@example.invalid',
            $tenant,
            'configurar'
        );

        autenticarUsuarioEmpresa($this, $user);

        $this
            ->withHeaders(empresaSpaHeaders())
            ->getJson('/api/empresas')
            ->assertOk()
            ->assertJsonPath(
                'meta.rgpd_privacidade_disponivel',
                true
            );
    }
);

test(
    '4r14b4y API cria e atualiza empresa sem colunas RGPD',
    function (): void {
        /*
         * Eliminar as colunas apenas do SQLite
         * temporario criado por RefreshDatabase.
         */
        \Illuminate\Support\Facades\Schema::table(
            'empresas',
            function (
                \Illuminate\Database\Schema\Blueprint $table
            ): void {
                $table->dropColumn(
                    \App\Services\EmpresaRgpdSchemaGuard::COLUMNS
                );
            }
        );

        expect(
            app(
                \App\Services\EmpresaRgpdSchemaGuard::class
            )->available()
        )->toBeFalse();

        $tenant = criarTenantEmpresa(
            'Tenant Schema Legado',
            'tenant-schema-legado-4y'
        );

        $user = criarUsuarioEmpresa(
            'rgpd-legado-4y@example.invalid',
            $tenant,
            'configurar'
        );

        autenticarUsuarioEmpresa($this, $user);

        $this
            ->withHeaders(empresaSpaHeaders())
            ->getJson('/api/empresas')
            ->assertOk()
            ->assertJsonPath(
                'meta.rgpd_privacidade_disponivel',
                false
            );

        /*
         * O cliente envia campos RGPD vazios.
         * A API nao deve tentar grava-los.
         */
        $create = $this
            ->withHeaders(empresaSpaHeaders())
            ->postJson('/api/empresas', [
                'nome_empresa' =>
                    'Empresa Schema Legado',

                'nif' => '500000018',

                'privacidade_contacto_email' => null,

                'privacidade_prazo_contratos' => '',
            ])
            ->assertCreated();

        $id = $create->json('data.id');

        expect($id)->not->toBeNull();

        $this
            ->withHeaders(empresaSpaHeaders())
            ->patchJson("/api/empresas/{$id}", [
                'nome_empresa' =>
                    'Empresa Schema Legado Atualizada',

                'privacidade_contacto_email' => null,
            ])
            ->assertOk()
            ->assertJsonPath(
                'data.nome_empresa',
                'Empresa Schema Legado Atualizada'
            );

        $this->assertDatabaseHas('empresas', [
            'id' => $id,
            'nome_empresa' =>
                'Empresa Schema Legado Atualizada',
        ]);
    }
);

test(
    '4r14b4y API rejeita dados RGPD quando colunas faltam',
    function (): void {
        \Illuminate\Support\Facades\Schema::table(
            'empresas',
            function (
                \Illuminate\Database\Schema\Blueprint $table
            ): void {
                $table->dropColumn(
                    \App\Services\EmpresaRgpdSchemaGuard::COLUMNS
                );
            }
        );

        $tenant = criarTenantEmpresa(
            'Tenant RGPD Protegido',
            'tenant-rgpd-protegido-4y'
        );

        $user = criarUsuarioEmpresa(
            'rgpd-protegido-4y@example.invalid',
            $tenant,
            'configurar'
        );

        autenticarUsuarioEmpresa($this, $user);

        /*
         * Criacao com valor RGPD preenchido:
         * HTTP 422, sem inserir empresa.
         */
        $this
            ->withHeaders(empresaSpaHeaders())
            ->postJson('/api/empresas', [
                'nome_empresa' => 'Empresa Rejeitada',
                'nif' => '500000018',
                'privacidade_contacto_email' =>
                    'privacidade@example.invalid',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'privacidade_contacto_email',
            ]);

        $this->assertDatabaseMissing('empresas', [
            'nome_empresa' => 'Empresa Rejeitada',
        ]);

        /*
         * Atualizacao com valor RGPD preenchido:
         * tambem nao pode alterar a empresa.
         */
        $empresa = criarEmpresaNoTenant(
            $tenant,
            'Empresa Original',
            '500000034'
        );

        $this
            ->withHeaders(empresaSpaHeaders())
            ->patchJson(
                "/api/empresas/{$empresa->id}",
                [
                    'nome_empresa' => 'Empresa Alterada',
                    'privacidade_contacto_email' =>
                        'privacidade@example.invalid',
                ]
            )
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'privacidade_contacto_email',
            ]);

        $this->assertDatabaseHas('empresas', [
            'id' => $empresa->id,
            'nome_empresa' => 'Empresa Original',
        ]);
    }
);

test('logotipo da empresa e guardado em armazenamento privado', function () {
    Storage::fake('local');

    $tenant = criarTenantEmpresa(
        'Tenant Logo Privado',
        'tenant-logo-privado'
    );

    $user = criarUsuarioEmpresa(
        'logo.privado@frotapro.test',
        $tenant,
        'configurar'
    );

    $empresa = criarEmpresaNoTenant(
        $tenant,
        'Empresa Com Logo',
        '500000018'
    );

    autenticarUsuarioEmpresa($this, $user);

    $this->withHeaders(empresaSpaHeaders())
        ->post(
            "/api/empresas/{$empresa->id}/logo",
            [
                'logo' => UploadedFile::fake()->image(
                    'logotipo.png',
                    400,
                    400
                ),
            ]
        )
        ->assertOk()
        ->assertJsonPath(
            'data.logo_url',
            route('empresas.logo', ['id' => $empresa->id])
        );

    $path = $empresa->fresh()->getRawOriginal('logo_url');

    expect($path)->toStartWith(
        "empresas/{$tenant->id}/{$empresa->id}/logo/"
    );

    Storage::disk('local')->assertExists($path);

        $response = $this->withHeaders(empresaSpaHeaders())
        ->get("/api/empresas/{$empresa->id}/logo")
        ->assertOk();

    $cache = $response->baseResponse->headers;

    expect($cache->hasCacheControlDirective('private'))
        ->toBeTrue();

    expect($cache->hasCacheControlDirective('public'))
        ->toBeFalse();

    expect($cache->hasCacheControlDirective('no-store'))
        ->toBeTrue();
});

test('substituir e remover logotipo elimina ficheiro anterior', function () {
    Storage::fake('local');

    $tenant = criarTenantEmpresa(
        'Tenant Logo Substituicao',
        'tenant-logo-substituicao'
    );

    $user = criarUsuarioEmpresa(
        'logo.substituicao@frotapro.test',
        $tenant,
        'configurar'
    );

    $empresa = criarEmpresaNoTenant(
        $tenant,
        'Empresa Logo Substituicao',
        '500000018'
    );

    autenticarUsuarioEmpresa($this, $user);

    $url = "/api/empresas/{$empresa->id}/logo";

    $this->withHeaders(empresaSpaHeaders())
        ->post($url, [
            'logo' => UploadedFile::fake()->image(
                'primeiro.png',
                400,
                400
            ),
        ])
        ->assertOk();

    $first = $empresa->fresh()->getRawOriginal('logo_url');

    $this->withHeaders(empresaSpaHeaders())
        ->post($url, [
            'logo' => UploadedFile::fake()->image(
                'segundo.png',
                500,
                500
            ),
        ])
        ->assertOk();

    $second = $empresa->fresh()->getRawOriginal('logo_url');

    expect($first)->not->toBe($second);

    Storage::disk('local')->assertMissing($first);
    Storage::disk('local')->assertExists($second);

    $this->withHeaders(empresaSpaHeaders())
        ->deleteJson($url)
        ->assertOk()
        ->assertJsonPath('data.logo_url', null);

    Storage::disk('local')->assertMissing($second);

    $this->withHeaders(empresaSpaHeaders())
        ->get($url)
        ->assertNotFound();
});

test('logo de outro tenant nao pode ser consultado ou alterado', function () {
    Storage::fake('local');

    $tenantA = criarTenantEmpresa(
        'Tenant A Logo',
        'tenant-a-logo'
    );

    $tenantB = criarTenantEmpresa(
        'Tenant B Logo',
        'tenant-b-logo'
    );

    $user = criarUsuarioEmpresa(
        'logo.tenant.a@frotapro.test',
        $tenantA,
        'configurar'
    );

    $empresaB = criarEmpresaNoTenant(
        $tenantB,
        'Empresa Tenant B',
        '500000018'
    );

    autenticarUsuarioEmpresa($this, $user);

    $url = "/api/empresas/{$empresaB->id}/logo";

    $this->withHeaders(empresaSpaHeaders())
        ->get($url)
        ->assertNotFound();

    $this->withHeaders(empresaSpaHeaders())
        ->post($url, [
            'logo' => UploadedFile::fake()->image(
                'invasao.png',
                400,
                400
            ),
        ])
        ->assertNotFound();

    $this->withHeaders(empresaSpaHeaders())
        ->deleteJson($url)
        ->assertNotFound();

    expect($empresaB->fresh()->logo_url)->toBeNull();
});

test('logo exige permissao de configurar e valida imagem', function () {
    Storage::fake('local');

    $tenant = criarTenantEmpresa(
        'Tenant Logo Permissoes',
        'tenant-logo-permissoes'
    );

    $user = criarUsuarioEmpresa(
        'logo.leitura@frotapro.test',
        $tenant,
        'visualizar'
    );

    $empresa = criarEmpresaNoTenant(
        $tenant,
        'Empresa Somente Leitura',
        '500000018'
    );

    autenticarUsuarioEmpresa($this, $user);

    $url = "/api/empresas/{$empresa->id}/logo";

    $this->withHeaders(empresaSpaHeaders())
        ->post($url, [
            'logo' => UploadedFile::fake()->image(
                'logo.png',
                400,
                400
            ),
        ])
        ->assertForbidden();

    $this->withHeaders(empresaSpaHeaders())
        ->deleteJson($url)
        ->assertForbidden();

    expect($empresa->fresh()->logo_url)->toBeNull();
});

test('empresa nao permite definir logotipo por URL no cadastro ou edicao', function () {
    $tenant = criarTenantEmpresa(
        'Tenant URL Proibida',
        'tenant-url-logo-proibida'
    );

    $user = criarUsuarioEmpresa(
        'logo.url.proibida@frotapro.test',
        $tenant,
        'configurar'
    );

    autenticarUsuarioEmpresa($this, $user);

    $this->withHeaders(empresaSpaHeaders())
        ->postJson('/api/empresas', [
            'nome_empresa' => 'Empresa URL Maliciosa',
            'nif' => '500000018',
            'logo_url' => 'https://example.test/logo.png',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('logo_url');

    $this->assertDatabaseMissing('empresas', [
        'nome_empresa' => 'Empresa URL Maliciosa',
    ]);

    $empresa = criarEmpresaNoTenant(
        $tenant,
        'Empresa URL Protegida',
        '500000018'
    );

    $this->withHeaders(empresaSpaHeaders())
        ->patchJson("/api/empresas/{$empresa->id}", [
            'logo_url' => 'https://example.test/outro.png',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('logo_url');

    expect(
        $empresa->fresh()->getRawOriginal('logo_url')
    )->toBeNull();
});

test('upload do logotipo rejeita ficheiros que nao sao imagens', function () {
    Storage::fake('local');

    $tenant = criarTenantEmpresa(
        'Tenant Logo Invalido',
        'tenant-logo-invalido'
    );

    $user = criarUsuarioEmpresa(
        'logo.invalido@frotapro.test',
        $tenant,
        'configurar'
    );

    $empresa = criarEmpresaNoTenant(
        $tenant,
        'Empresa Logo Invalido',
        '500000018'
    );

    autenticarUsuarioEmpresa($this, $user);

    $this->withHeaders(empresaSpaHeaders())
        ->post("/api/empresas/{$empresa->id}/logo", [
            'logo' => UploadedFile::fake()->create(
                'ficheiro.pdf',
                100,
                'application/pdf'
            ),
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('logo');

    expect(
        $empresa->fresh()->getRawOriginal('logo_url')
    )->toBeNull();
});

test('5c2y5 empresa normaliza contacto RGPD', function () {
    $tenant = criarTenantEmpresa(
        'Tenant Contacto RGPD',
        'tenant-contacto-rgpd-5c2y5'
    );

    $user = criarUsuarioEmpresa(
        'rgpd.phone@frotapro.test',
        $tenant,
        'configurar'
    );

    autenticarUsuarioEmpresa($this, $user);

    $created = $this
        ->withHeaders(empresaSpaHeaders())
        ->postJson('/api/empresas', [
            'nome_empresa' => 'Empresa RGPD Teste',
            'nif' => '501234560',
            'privacidade_contacto_telefone' =>
                '00351 213 456 789',
        ])
        ->assertCreated()
        ->assertJsonPath(
            'data.privacidade_contacto_telefone',
            '+351213456789'
        );

    $id = $created->json('data.id');

    $this->assertDatabaseHas('empresas', [
        'id' => $id,
        'tenant_id' => $tenant->id,
        'privacidade_contacto_telefone' =>
            '+351213456789',
    ]);

    $this
        ->withHeaders(empresaSpaHeaders())
        ->patchJson("/api/empresas/{$id}", [
            'privacidade_contacto_telefone' =>
                '+34 612 345 678',
        ])
        ->assertOk()
        ->assertJsonPath(
            'data.privacidade_contacto_telefone',
            '+34612345678'
        );

    $this->assertDatabaseHas('empresas', [
        'id' => $id,
        'privacidade_contacto_telefone' =>
            '+34612345678',
    ]);
});

test('5c2y5 empresa rejeita contacto RGPD invalido', function () {
    $tenant = criarTenantEmpresa(
        'Tenant RGPD Invalido',
        'tenant-rgpd-invalido-5c2y5'
    );

    $user = criarUsuarioEmpresa(
        'rgpd.invalid@frotapro.test',
        $tenant,
        'configurar'
    );

    autenticarUsuarioEmpresa($this, $user);

    $this
        ->withHeaders(empresaSpaHeaders())
        ->postJson('/api/empresas', [
            'nome_empresa' => 'Empresa Rejeitada',
            'nif' => '501234560',
            'privacidade_contacto_telefone' => '+351123',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(
            'privacidade_contacto_telefone'
        );

    $this->assertDatabaseMissing('empresas', [
        'nome_empresa' => 'Empresa Rejeitada',
    ]);

    $created = $this
        ->withHeaders(empresaSpaHeaders())
        ->postJson('/api/empresas', [
            'nome_empresa' => 'Empresa Valida',
            'nif' => '501234560',
            'privacidade_contacto_telefone' =>
                '+351213456789',
        ])
        ->assertCreated();

    $id = $created->json('data.id');

    $this
        ->withHeaders(empresaSpaHeaders())
        ->patchJson("/api/empresas/{$id}", [
            'privacidade_contacto_telefone' => '+351123',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(
            'privacidade_contacto_telefone'
        );

    $this->assertDatabaseHas('empresas', [
        'id' => $id,
        'privacidade_contacto_telefone' =>
            '+351213456789',
    ]);
});

test('5c2y5 contacto RGPD opcional aceita null', function () {
    $tenant = criarTenantEmpresa(
        'Tenant RGPD Opcional',
        'tenant-rgpd-opcional-5c2y5'
    );

    $user = criarUsuarioEmpresa(
        'rgpd.optional@frotapro.test',
        $tenant,
        'configurar'
    );

    autenticarUsuarioEmpresa($this, $user);

    $created = $this
        ->withHeaders(empresaSpaHeaders())
        ->postJson('/api/empresas', [
            'nome_empresa' => 'Empresa Opcional',
            'nif' => '501234560',
            'privacidade_contacto_telefone' => null,
        ])
        ->assertCreated();

    $id = $created->json('data.id');

    $this->assertDatabaseHas('empresas', [
        'id' => $id,
        'privacidade_contacto_telefone' => null,
    ]);
});