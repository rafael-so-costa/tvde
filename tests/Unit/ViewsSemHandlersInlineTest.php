<?php

it('as views nao usam handlers inline (CSP)', function () {
    $dir = dirname(__DIR__, 2).'/resources/views';
    $it = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir)
    );
    $achados = [];
    foreach ($it as $f) {
        if (! $f->isFile()) {
            continue;
        }
        if (! str_ends_with($f->getFilename(), '.php')) {
            continue;
        }
        $txt = file_get_contents($f->getPathname());
        if (preg_match('/<[a-z][^>]*\son[a-z]+\s*=/i', $txt)) {
            $achados[] = $f->getPathname();
        }
    }
    expect($achados)->toBe([]);
});