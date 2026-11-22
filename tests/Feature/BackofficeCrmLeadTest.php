<?php

use App\Models\CrmLead;
use App\Models\CrmPipelineStage;
use App\Models\Role;
use App\Models\User;
use App\Models\UserRole;
use Database\Seeders\CrmPipelineStageSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed([
        RoleSeeder::class,
        CrmPipelineStageSeeder::class,
    ]);
});

function crmLeadHeaders(): array
{
    return [
        'Origin' => 'http://localhost:8000',
        'Referer' => 'http://localhost:8000/',
        'Accept' => 'application/json',
    ];
}

function crmLeadAdmin(): User
{
    $user = User::factory()->create([
        'email' => 'crm.leads.admin@frotapro.test',
        'password' => Hash::make('SenhaTeste123!'),
        'ativo' => true,
    ]);

    $role = Role::query()
        ->where('codigo', 'super_admin')
        ->firstOrFail();

    UserRole::create([
        'user_id' => $user->id,
        'role_id' => $role->id,
        'tenant_id' => null,
    ]);

    return $user;
}

function crmLeadLogin($test, User $user): void
{
    $test
        ->postJson('/login', [
            'email' => $user->email,
            'password' => 'SenhaTeste123!',
        ])
        ->assertOk();
}

test('listagem de leads exige autenticação', function () {
    $this
        ->withHeaders(crmLeadHeaders())
        ->getJson('/api/backoffice/crm/leads')
        ->assertUnauthorized();
});

test('super admin cria lead manual na etapa inicial', function () {
    $admin = crmLeadAdmin();

    crmLeadLogin($this, $admin);

    $response = $this
        ->withHeaders(crmLeadHeaders())
        ->postJson('/api/backoffice/crm/leads', [
            'company_name' => 'Empresa Comercial Teste',
            'nif' => '509442013',
            'email' => 'comercial@example.test',
            'phone' => '910000000',
            'priority' => CrmLead::PRIORITY_HIGH,
            'source' => CrmLead::SOURCE_MANUAL,
        ])
        ->assertCreated()
        ->assertJsonPath(
            'message',
            'Lead criado com sucesso.'
        )
        ->assertJsonPath(
            'data.company_name',
            'Empresa Comercial Teste'
        )
        ->assertJsonPath(
            'data.nif',
            '509442013'
        )
        ->assertJsonPath(
            'data.priority',
            CrmLead::PRIORITY_HIGH
        )
        ->assertJsonPath(
            'data.stage.code',
            'new'
        );

    $leadId = $response->json('data.id');

    $this->assertDatabaseHas('crm_leads', [
        'id' => $leadId,
        'nif' => '509442013',
        'company_name' => 'Empresa Comercial Teste',
        'created_by_user_id' => $admin->id,
    ]);

    $this->assertDatabaseHas(
        'crm_lead_stage_histories',
        [
            'crm_lead_id' => $leadId,
            'from_stage_id' => null,
            'changed_by_user_id' => $admin->id,
        ]
    );
});

test('nif não pode pertencer a dois leads', function () {
    $stage = CrmPipelineStage::query()
        ->where('code', 'new')
        ->firstOrFail();

    CrmLead::create([
        'current_stage_id' => $stage->id,
        'nif' => '509442013',
        'company_name' => 'Primeiro Lead',
        'source' => CrmLead::SOURCE_MANUAL,
        'priority' => CrmLead::PRIORITY_NORMAL,
    ]);

    $admin = crmLeadAdmin();

    crmLeadLogin($this, $admin);

    $this
        ->withHeaders(crmLeadHeaders())
        ->postJson('/api/backoffice/crm/leads', [
            'company_name' => 'Lead Duplicado',
            'nif' => '509442013',
            'source' => CrmLead::SOURCE_MANUAL,
            'priority' => CrmLead::PRIORITY_NORMAL,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('nif');
});

test('super admin lista e filtra leads por prioridade', function () {
    $stage = CrmPipelineStage::query()
        ->where('code', 'new')
        ->firstOrFail();

    CrmLead::create([
        'current_stage_id' => $stage->id,
        'company_name' => 'Lead Normal',
        'source' => CrmLead::SOURCE_MANUAL,
        'priority' => CrmLead::PRIORITY_NORMAL,
    ]);

    CrmLead::create([
        'current_stage_id' => $stage->id,
        'company_name' => 'Lead Urgente',
        'source' => CrmLead::SOURCE_MANUAL,
        'priority' => CrmLead::PRIORITY_URGENT,
    ]);

    $admin = crmLeadAdmin();

    crmLeadLogin($this, $admin);

    $this
        ->withHeaders(crmLeadHeaders())
        ->getJson(
            '/api/backoffice/crm/leads?priority=urgent'
        )
        ->assertOk()
        ->assertJsonPath('meta.total', 1)
        ->assertJsonPath(
            'data.0.company_name',
            'Lead Urgente'
        )
        ->assertJsonPath(
            'data.0.priority',
            CrmLead::PRIORITY_URGENT
        );
});

test('5c2y4 crm normaliza NIF e telefone internacional', function () {
    $admin = crmLeadAdmin();
    crmLeadLogin($this, $admin);

    $this->withHeaders(crmLeadHeaders())
        ->postJson('/api/backoffice/crm/leads', [
            'company_name' => 'Empresa Internacional',
            'nif' => 'PT 509 442 013',
            'phone' => '00351 912 345 678',
            'source' => CrmLead::SOURCE_MANUAL,
            'priority' => CrmLead::PRIORITY_NORMAL,
        ])
        ->assertCreated()
        ->assertJsonPath('data.nif', '509442013')
        ->assertJsonPath('data.phone', '+351912345678');

    $this->assertDatabaseHas('crm_leads', [
        'nif' => '509442013',
        'phone' => '+351912345678',
    ]);
});

test('5c2y4 crm rejeita NIF e telefone invalidos', function () {
    $admin = crmLeadAdmin();
    crmLeadLogin($this, $admin);

    $this->withHeaders(crmLeadHeaders())
        ->postJson('/api/backoffice/crm/leads', [
            'company_name' => 'Empresa Invalida',
            'nif' => '509442011',
            'phone' => '+351123',
            'source' => CrmLead::SOURCE_MANUAL,
            'priority' => CrmLead::PRIORITY_NORMAL,
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors([
            'nif',
            'phone',
        ]);

    $this->assertDatabaseMissing('crm_leads', [
        'company_name' => 'Empresa Invalida',
    ]);
});

test('5c2y4 crm valida telefone tambem na edicao', function () {
    $admin = crmLeadAdmin();
    crmLeadLogin($this, $admin);

    $created = $this->withHeaders(crmLeadHeaders())
        ->postJson('/api/backoffice/crm/leads', [
            'company_name' => 'Empresa Editavel',
            'source' => CrmLead::SOURCE_MANUAL,
            'priority' => CrmLead::PRIORITY_NORMAL,
        ])
        ->assertCreated();

    $id = $created->json('data.id');

    $this->withHeaders(crmLeadHeaders())
        ->patchJson("/api/backoffice/crm/leads/{$id}", [
            'phone' => '+34 612 345 678',
        ])
        ->assertOk()
        ->assertJsonPath('data.phone', '+34612345678');

    $this->withHeaders(crmLeadHeaders())
        ->patchJson("/api/backoffice/crm/leads/{$id}", [
            'phone' => '+351123',
        ])
        ->assertUnprocessable()
        ->assertJsonValidationErrors('phone');

    $this->assertDatabaseHas('crm_leads', [
        'id' => $id,
        'phone' => '+34612345678',
    ]);
});