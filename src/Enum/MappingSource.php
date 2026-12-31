<?php

declare(strict_types=1);

namespace App\Enum;

/** Champ Jira auquel s'applique une règle de la table de conversion. */
enum MappingSource: string
{
    case Label = 'label';
    case Component = 'component';

    public function label(): string
    {
        return match ($this) {
            self::Label => 'Étiquette',
            self::Component => 'Composant',
        };
    }
}
