<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\ReleaseNote\ConfluencePasteConverter;
use PHPUnit\Framework\TestCase;

final class ConfluencePasteConverterTest extends TestCase
{
    public function testMacrosBecomePlainHtml(): void
    {
        $status = '<ac:structured-macro ac:name="status"><ac:parameter ac:name="colour">Green</ac:parameter><ac:parameter ac:name="title">Terminé</ac:parameter></ac:structured-macro>';
        $html = (new ConfluencePasteConverter())->convert(
            '<ac:structured-macro ac:name="toc"><ac:parameter ac:name="maxLevel">2</ac:parameter></ac:structured-macro>'
            . '<ac:structured-macro ac:name="info"><ac:parameter ac:name="title">Impacts &amp; suites</ac:parameter><ac:rich-text-body><p>Texte ' . $status . '</p></ac:rich-text-body></ac:structured-macro>'
            . '<p><ac:emoticon ac:name="tick" /> <a href="https://x/?a=1&amp;b=2">Accepté</a></p><table><tbody><tr><td></td></tr></tbody></table>'
        );

        self::assertStringNotContainsString('ac:', $html);
        self::assertStringNotContainsString('maxLevel', $html);
        self::assertStringContainsString('Impacts &amp; suites', $html);
        self::assertMatchesRegularExpression('#<td style="background-color:\#E7F3FD;"><p>Texte <strong><span style="color:\#0D7D50;">\[Terminé\]</span></strong></p></td>#', $html);
        self::assertStringContainsString('<a href="https://x/?a=1&amp;b=2">', $html);
        self::assertStringContainsString('<td></td>', $html, 'Cellule vide conservée (pas de balise auto-fermée)');
    }
}
