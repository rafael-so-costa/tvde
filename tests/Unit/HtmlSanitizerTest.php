<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\HtmlSanitizer;
use PHPUnit\Framework\TestCase;

final class HtmlSanitizerTest extends TestCase
{
    public function test_removes_scripts_and_event_handlers(): void
    {
        $this->assertSame('<p>Olá</p>', HtmlSanitizer::clean('<p>Olá</p><script>alert(1)</script>'));
        $this->assertSame(
            '<img src="https://exemplo.pt/a.jpg" alt="ok">',
            HtmlSanitizer::clean('<img src="https://exemplo.pt/a.jpg" onerror="alert(1)" alt="ok">')
        );
    }

    public function test_blocks_dangerous_url_schemes(): void
    {
        $this->assertSame('<a>x</a>', HtmlSanitizer::clean('<a href="javascript:alert(1)">x</a>'));
        $this->assertSame('<a>x</a>', HtmlSanitizer::clean("<a href=\"java\tscript:alert(1)\">x</a>"));
        $this->assertSame('<a>x</a>', HtmlSanitizer::clean('<a href="&#106;avascript:alert(1)">x</a>'));
        $this->assertSame('<a>x</a>', HtmlSanitizer::clean('<a href="data:text/html;base64,PHNjcmlwdD4=">x</a>'));
        $this->assertSame('<img>', HtmlSanitizer::clean('<img src="data:image/svg+xml;base64,AAAA">'));
    }

    public function test_removes_embedded_and_active_elements(): void
    {
        $this->assertSame('<p>a</p>', HtmlSanitizer::clean('<p>a</p><iframe src="https://exemplo.pt"></iframe>'));
        $this->assertSame('<p>b</p>', HtmlSanitizer::clean('<svg onload="alert(1)"><circle/></svg><p>b</p>'));
        $this->assertSame('<p>c</p>', HtmlSanitizer::clean('<p style="background:url(javascript:alert(1))">c</p>'));
    }

    public function test_keeps_editor_formatting(): void
    {
        $this->assertSame(
            '<p style="text-align: center">ok</p>',
            HtmlSanitizer::clean('<p style="text-align: center">ok</p>')
        );
        $this->assertSame(
            '<h2>Gestão de frotas — Açores &amp; Ñ</h2><ul><li>ção</li></ul>',
            HtmlSanitizer::clean('<h2>Gestão de frotas — Açores & Ñ</h2><ul><li>ção</li></ul>')
        );
        $this->assertSame(
            '<a href="mailto:a@b.pt">m</a>',
            HtmlSanitizer::clean('<a href="mailto:a@b.pt">m</a>')
        );
    }

    public function test_external_links_get_safe_rel(): void
    {
        $this->assertSame(
            '<a href="https://exemplo.pt" target="_blank" rel="noopener noreferrer">l</a>',
            HtmlSanitizer::clean('<a href="https://exemplo.pt" target="_blank">l</a>')
        );
    }

    public function test_handles_empty_values(): void
    {
        $this->assertSame('', HtmlSanitizer::clean(null));
        $this->assertSame('', HtmlSanitizer::clean('   '));
    }
}
