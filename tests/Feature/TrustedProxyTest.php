<?php

namespace Tests\Feature;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class TrustedProxyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Route::get('/api/__ip', fn (Request $request) => response($request->ip()));
    }

    public function test_usa_o_ip_do_cabecalho_quando_o_proxy_local_e_de_confianca(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeaders(['X-Forwarded-For' => '203.0.113.7'])
            ->get('/api/__ip')
            ->assertOk()
            ->assertSeeText('203.0.113.7');
    }

    public function test_ignora_o_cabecalho_quando_a_origem_nao_e_de_confianca(): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])
            ->withHeaders(['X-Forwarded-For' => '203.0.113.7'])
            ->get('/api/__ip')
            ->assertOk()
            ->assertSeeText('198.51.100.9');
    }
}