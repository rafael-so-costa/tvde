<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\View;
use Illuminate\Support\Facades\Vite;
use Symfony\Component\HttpFoundation\Response;

class SecurityHeaders
{
    public function handle(Request $request, Closure $next): Response
    {
        if (config('security_headers.enabled') !== true) {
            return $next($request);
        }

        $nonce = base64_encode(random_bytes(16));

        Vite::useCspNonce($nonce);
        View::share('cspNonce', $nonce);

        $response = $next($request);

        if (! headers_sent()) {
            header_remove('X-Powered-By');
        }

        $this->definir($response, 'X-Content-Type-Options', 'nosniff');
        $this->definir($response, 'X-Frame-Options', 'SAMEORIGIN');
        $this->definir($response, 'Referrer-Policy', 'strict-origin-when-cross-origin');
        $this->definir($response, 'Permissions-Policy', (string) config('security_headers.permissions_policy'));

        $hsts = (int) config('security_headers.hsts_max_age');

        if ($hsts > 0 && $request->isSecure()) {
            $this->definir($response, 'Strict-Transport-Security', 'max-age='.$hsts);
        }

        $modo = config('security_headers.csp_mode');

        if (
            in_array($modo, ['report-only', 'enforce'], true)
            && ! $response->headers->has('Content-Security-Policy')
        ) {
            $nome = $modo === 'enforce'
                ? 'Content-Security-Policy'
                : 'Content-Security-Policy-Report-Only';

            $this->definir($response, $nome, $this->politicaCsp($nonce));
        }

        return $response;
    }

    private function definir(Response $response, string $nome, string $valor): void
    {
        if ($valor !== '' && ! $response->headers->has($nome)) {
            $response->headers->set($nome, $valor);
        }
    }

    private function politicaCsp(string $nonce): string
    {
        return implode('; ', [
            "default-src 'self'",
            "script-src 'self' 'nonce-{$nonce}'",
            "style-src 'self' 'unsafe-inline'",
            "img-src 'self' data: blob: https:",
            "font-src 'self' data:",
            "connect-src 'self'",
            "media-src 'self' blob:",
            "frame-src 'self' blob: https://www.youtube.com https://www.youtube-nocookie.com",
            "object-src 'none'",
            "base-uri 'self'",
            "form-action 'self'",
            "frame-ancestors 'self'",
        ]);
    }
}