<?php

declare(strict_types=1);

namespace App\Enum;

/** Place du composant Jira dans le regroupement automatique des tickets d'un projet. */
enum ComponentGrouping: string
{
    case None = 'none';
    case Fallback = 'fallback';
    case Primary = 'primary';

    public function label(): string
    {
        return match ($this) {
            self::None => 'Non utilisé',
            self::Fallback => 'Utilisé à défaut d\'étiquette',
            self::Primary => 'Catégorie principale (étiquette en catégorie secondaire)',
        };
    }
}
