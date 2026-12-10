<?php

return [
    // Desliga todos os cabecalhos de seguranca (rede de seguranca).
    'enabled' => env('SECURITY_HEADERS_ENABLED', true) === true,

    // Segundos. 0 desativa o HSTS. Comecar baixo (1 dia) e subir depois de
    // confirmar que tudo funciona em HTTPS. O host e partilhado com outros sistemas.
    'hsts_max_age' => (int) env('SECURITY_HSTS_MAX_AGE', 86400),

    // off | report-only | enforce
    'csp_mode' => env('SECURITY_CSP_MODE', 'report-only'),

    'permissions_policy' => 'camera=(self), microphone=(self), geolocation=(), payment=(), usb=()',
];