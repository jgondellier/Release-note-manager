<?php

declare(strict_types=1);

namespace App\Enum;

enum PublicationFormat: string
{
    /** Liste des tickets par catégorie. */
    case It = 'it';
    /** Texte rédigé, par catégorie. */
    case Functional = 'functional';
    /** Ancien format, réuni avec le format fonctionnel : conservé pour lire les publications déjà enregistrées. */
    case Communication = 'communication';
    /** Procès-verbal de recette de la version (publié avec les release notes). */
    case AcceptanceReport = 'acceptance';

    /** @return list<self> les deux formats de release note (hors PV de recette) */
    public static function releaseNoteFormats(): array
    {
        return [self::It, self::Functional];
    }

    public function isReleaseNote(): bool
    {
        return self::AcceptanceReport !== $this;
    }

    public function label(): string
    {
        return match ($this) {
            self::It => 'Liste des tickets',
            self::Functional => 'Fonctionnel',
            self::Communication => 'Communication (ancien format)',
            self::AcceptanceReport => 'PV de recette',
        };
    }

    public function audience(): string
    {
        return match ($this) {
            self::It => 'Équipes projet, exploitation et support',
            self::Functional => 'Métiers, utilisateurs, support fonctionnel',
            self::Communication => 'Utilisateurs opérationnels',
            self::AcceptanceReport => 'Recette, Product Owner, responsables de livraison',
        };
    }

    /** Suffixe de titre de page Confluence (unicité du titre par espace). */
    public function pageSuffix(): string
    {
        return match ($this) {
            self::It => 'Liste des tickets',
            self::Functional => 'Release note fonctionnelle',
            self::Communication => 'Nouveautés',
            self::AcceptanceReport => 'PV de recette',
        };
    }
}
