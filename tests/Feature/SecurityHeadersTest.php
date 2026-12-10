<?php

use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;

uses(RefreshDatabase::class);

test('b03 respostas levam os cabecalhos de seguranca', function (): void {
    $r = $this->get('/up');

    $r->assertHeader('X-Content-Type-Options', 'nosniff')
        ->assertHeader('X-Frame-Options', 'SAMEORIGIN')
        ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin');

    expect($r->headers->get('Permissions-Policy'))->toContain('geolocation=()');
});

test('b03 HSTS so e enviado em HTTPS', function (): void {
    config(['security_headers.hsts_max_age' => 86400]);

    $this->get('http://localhost/up')->assertHeaderMissing('Strict-Transport-Security');
    $this->get('https://localhost/up')->assertHeader('Strict-Transport-Security', 'max-age=86400');
});

test('b03 CSP em report-only com nonce igual ao do HTML', function (): void {
    $this->withoutVite();
    config(['security_headers.csp_mode' => 'report-only']);

    $r = $this->get('/login');

    $r->assertOk()->assertHeaderMissing('Content-Security-Policy');

    $csp = (string) $r->headers->get('Content-Security-Policy-Report-Only');

    expect($csp)->toContain("default-src 'self'")->toContain("frame-ancestors 'self'");

    preg_match("/'nonce-([^']+)'/", $csp, $m);

    expect($m[1] ?? null)->not->toBeNull();
    expect($r->getContent())->toContain('nonce="'.$m[1].'"');
});

test('b03 modo enforce usa o cabecalho que bloqueia', function (): void {
    config(['security_headers.csp_mode' => 'enforce']);

    $r = $this->get('/up');

    expect($r->headers->get('Content-Security-Policy'))->toContain("default-src 'self'");
    $r->assertHeaderMissing('Content-Security-Policy-Report-Only');
});

test('b03 nao substitui um CSP que a resposta ja tenha', function (): void {
    config(['security_headers.csp_mode' => 'enforce']);

    $resposta = (new SecurityHeaders())->handle(
        Request::create('/qualquer'),
        fn () => response('x', 200, [
            'Content-Security-Policy' => "default-src 'none'; sandbox",
        ]),
    );

    expect($resposta->headers->get('Content-Security-Policy'))->toBe("default-src 'none'; sandbox");
    expect($resposta->headers->has('Content-Security-Policy-Report-Only'))->toBeFalse();
});

test('b03 pode ser desativado por configuracao', function (): void {
    config(['security_headers.enabled' => false]);

    $this->get('/up')
        ->assertHeaderMissing('X-Frame-Options')
        ->assertHeaderMissing('Content-Security-Policy-Report-Only');
});