<?php

declare(strict_types=1);

namespace App\Service\ReleaseNote\Design;

/**
 * Couleurs des release notes (e-mail et Confluence), prises dans la palette du design system
 * Cardif Digital Platform v2.2 : vert 700 pour la marque, bleu, orange et rouge pour les états,
 * neutres pour la structure. L'aperçu web reprend les mêmes valeurs dans release-note.css.
 *
 * Contrastes ≥ 4,5:1 (WCAG AA) : texte « accent » sur fond « soft », blanc sur « primary » et « primaryStrong ».
 */
final class DesignSystem
{
    /** Marque et neutres. */
    public const BRAND = [
        'primary' => '#0D7D50',
        'primaryStrong' => '#005231',
        'primarySoft' => '#E7F2ED',
        'text' => '#1A1A1A',
        'muted' => '#4D4D4D',
        'border' => '#CCCCCC',
        'background' => '#E6E6E6',
    ];

    /** Catégories de tickets : accent (texte, filets) et fond doux. */
    public const CATEGORIES = [
        'feature' => ['accent' => '#0D7D50', 'soft' => '#E7F2ED'],
        'fix' => ['accent' => '#0C528D', 'soft' => '#E7F3FD'],
        'other' => ['accent' => '#994A00', 'soft' => '#FFF8F1'],
        'technical' => ['accent' => '#4D4D4D', 'soft' => '#E6E6E6'],
    ];

    /** États (encadrés). */
    public const STATES = [
        'info' => ['accent' => '#0C528D', 'soft' => '#E7F3FD'],
        'success' => ['accent' => '#0D7D50', 'soft' => '#E7F2ED'],
        'action' => ['accent' => '#994A00', 'soft' => '#FFF8F1'],
        'danger' => ['accent' => '#990000', 'soft' => '#FFE5E5'],
    ];

    /** @return array{brand: array<string, string>, categories: array<string, array<string, string>>, states: array<string, array<string, string>>} */
    public static function tokens(): array
    {
        return ['brand' => self::BRAND, 'categories' => self::CATEGORIES, 'states' => self::STATES];
    }
}
