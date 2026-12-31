<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Service\ReleaseNote\PreviewPasteConverter;
use PHPUnit\Framework\TestCase;

final class PreviewPasteConverterTest extends TestCase
{
    public function testColoredBlocksBecomeTables(): void
    {
        $html = (new PreviewPasteConverter())->convert(<<<'HTML'
            <article class="rn-doc">
                <header class="rn-hero"><div class="rn-kicker">Liste · Été</div><h1>Contrats &amp; cie</h1>
                    <div class="rn-chips"><span class="rn-chip">Version 3.0</span> <span class="rn-chip">9 ticket(s)</span></div></header>
                <section class="rn-summary"><div class="rn-summary-item rn-cat-fix"><strong>3</strong> corrections</div></section>
                <section class="rn-group"><h2 class="rn-group-title">Espace client</h2>
                    <div class="rn-card"><h3>Paiement</h3><div class="rn-text"><p>Texte <strong>gras</strong> <a href="https://x/?a=1&amp;b=2" target="_blank">lien</a></p></div>
                        <div class="rn-boxes"><div class="rn-box rn-box-info"><div class="rn-box-title">Impacts</div><p>Aucun</p></div></div></div>
                    <div class="rn-card"><ul><li>Résumé</li></ul></div></section>
                <table class="rn-table"><tr><th>Statut</th></tr><tr><td><span class="rn-status is-done">Terminé</span></td></tr></table>
                <footer class="rn-footer">
                    Contrats
                </footer>
            </article>
            HTML);

        self::assertDoesNotMatchRegularExpression('/<(div|section|article|header|footer)\b|class=|target=/', $html);
        self::assertMatchesRegularExpression('/<td data-highlight-colour="#0D7D50" data-cell-background="#0D7D50" style="background-color:#0D7D50;[^"]*" colspan="2">/', $html);
        self::assertStringContainsString('<h1><span style="color:#FFFFFF;">Contrats &amp; cie</span></h1>', $html);
        self::assertStringContainsString('<p><span style="color:#0C528D;"><strong>3</strong> corrections</span></p>', $html);
        self::assertStringContainsString('Texte <strong>gras</strong> <a href="https://x/?a=1&amp;b=2">lien</a>', $html);
        self::assertStringContainsString('>TERMINÉ</span>', $html);
        self::assertStringContainsString('<span style="color:#FFFFFF;">Contrats</span>', $html);
        self::assertStringContainsString("</table><p>\u{00A0}</p><table", $html);

        $document = new \DOMDocument();
        $document->loadHTML('<?xml encoding="UTF-8">' . $html);
        $xpath = new \DOMXPath($document);
        self::assertSame(0.0, $xpath->evaluate('count(//table//table)'), 'Aucun tableau imbriqué');
        self::assertSame(2.0, $xpath->evaluate('count(//table[.//h3]//tr)'), "L'encadré est une ligne de la carte");
    }
}
