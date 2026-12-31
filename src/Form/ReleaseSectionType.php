<?php

declare(strict_types=1);

namespace App\Form;

use App\Entity\ReleaseSection;
use App\Enum\SectionCategory;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\TextareaType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * Wording éditorial d'une section. Les champs sont regroupés par format dans le template.
 */
final class ReleaseSectionType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $text = static fn (string $label, int $rows = 4, ?string $help = null) => [
            'label' => $label,
            'required' => false,
            'help' => $help,
            'attr' => ['rows' => $rows, 'data-preview-source' => '1'],
        ];

        $builder
            // Commun
            ->add('title', TextType::class, ['label' => 'Titre'])
            ->add('category', EnumType::class, [
                'class' => SectionCategory::class,
                'label' => 'Catégorie',
                'choice_label' => static fn (SectionCategory $c) => $c->label(),
            ])
            ->add('groupTitle', TextType::class, [
                'label' => 'Catégorie principale',
                'required' => false,
                'help' => 'Facultatif (ex. un composant) : les sections de même catégorie principale sont présentées ensemble, sous ce titre.',
            ])
            ->add('description', TextareaType::class, $text('Descriptif commun', 3, 'Utilisé dans le format Fonctionnel si son texte est vide.'))
            ->add('impact', TextareaType::class, $text('Impact utilisateur / métier', 3))
            ->add('actionRequired', TextareaType::class, $text('Action à effectuer', 2, 'Repris dans l\'encadré « Actions à prévoir ».'))
            ->add('audience', TextType::class, ['label' => 'Audience / parcours concernés', 'required' => false])
            ->add('links', TextareaType::class, $text('Liens utiles', 2, 'Un lien par ligne : « Libellé | https://… ».'))
            // Liste des tickets
            ->add('itContent', TextareaType::class, $text('Complément technique', 4, 'Facultatif : ajouté sous les listes de tickets.'))
            ->add('risks', TextareaType::class, $text('Risques et points de vigilance', 3, 'Affiché uniquement s\'il est renseigné.'))
            ->add('validation', TextareaType::class, $text('Tests et validations réalisés', 3, 'Affiché uniquement s\'il est renseigné.'))
            // Fonctionnel
            ->add('functionalTitle', TextType::class, ['label' => 'Titre fonctionnel', 'required' => false])
            ->add('functionalContent', TextareaType::class, $text('Wording fonctionnel', 6, 'Parcours, règles de gestion, impacts métier…'))
            ->add('functionalShowTickets', CheckboxType::class, ['label' => 'Ajouter les résumés des tickets (sans clé Jira)', 'required' => false, 'help' => 'Toujours affichés si aucun texte n\'est rédigé.'])
            ->add('deliveryConfirmed', CheckboxType::class, [
                'label' => 'Livraison confirmée',
                'required' => false,
                'help' => 'Sans confirmation, la livraison est signalée comme non confirmée tant que tous les tickets ne sont pas terminés.',
            ])
            // Visibilité
            ->add('visibleIt', CheckboxType::class, ['label' => 'Visible dans la liste des tickets', 'required' => false])
            ->add('visibleFunctional', CheckboxType::class, ['label' => 'Visible en Fonctionnel', 'required' => false]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => ReleaseSection::class]);
    }
}
