<?php

declare(strict_types=1);

namespace App\Form;

use App\Entity\LabelMapping;
use App\Entity\Project;
use App\Enum\MappingSource;
use App\Enum\SectionCategory;
use Symfony\Bridge\Doctrine\Form\Type\EntityType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\EnumType;
use Symfony\Component\Form\Extension\Core\Type\IntegerType;
use Symfony\Component\Form\Extension\Core\Type\TextType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

final class LabelMappingType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder
            ->add('project', EntityType::class, [
                'class' => Project::class,
                'label' => 'Périmètre',
                'required' => false,
                'placeholder' => 'Tous les projets (règle globale)',
                'choice_label' => 'name',
            ])
            ->add('source', EnumType::class, [
                'class' => MappingSource::class,
                'label' => 'Champ Jira',
                'choice_label' => static fn (MappingSource $s) => $s->label(),
                'help' => 'Une règle de composant ne sert qu\'aux projets qui utilisent le composant (réglage du projet).',
            ])
            ->add('label', TextType::class, [
                'label' => 'Valeur dans Jira',
                'help' => 'Telle qu\'elle apparaît dans les tickets, ex. gestion-client. Casse ignorée.',
            ])
            ->add('title', TextType::class, [
                'label' => 'Phrase lisible (titre de la section)',
                'required' => false,
                'help' => 'Ex. « Évolutions de la gestion des clients ». Reste modifiable ensuite dans chaque release.',
            ])
            ->add('category', EnumType::class, [
                'class' => SectionCategory::class,
                'label' => 'Catégorie (badge)',
                'required' => false,
                'placeholder' => 'Automatique (type majoritaire des tickets)',
                'choice_label' => static fn (SectionCategory $c) => $c->label(),
            ])
            ->add('position', IntegerType::class, [
                'label' => 'Priorité / ordre',
                'help' => 'Plus petit = prioritaire quand un ticket porte plusieurs étiquettes, et section affichée plus haut. Les composants d\'un ticket sont tous repris, dans cet ordre.',
            ])
            ->add('ignored', CheckboxType::class, [
                'label' => 'Ignorer cette valeur pour le regroupement',
                'required' => false,
                'help' => 'Pour les valeurs techniques (ex. release, sprint-12) qui ne doivent pas créer de section.',
            ]);
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults(['data_class' => LabelMapping::class]);
    }
}
