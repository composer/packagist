<?php declare(strict_types=1);

/*
 * This file is part of Packagist.
 *
 * (c) Jordi Boggiano <j.boggiano@seld.be>
 *     Nils Adermann <naderman@naderman.de>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Form\Type;

use App\Form\Model\TransferPackageRequest;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\CheckboxType;
use Symfony\Component\Form\Extension\Core\Type\CollectionType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;

/**
 * @extends AbstractType<TransferPackageRequest>
 */
class TransferPackageRequestType extends AbstractType
{
    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $builder->add('maintainers', CollectionType::class, [
            'entry_type' => MaintainerType::class,
            'entry_options' => [
                'label' => false,
            ],
            'allow_add' => true,
            'allow_delete' => true,
            'delete_empty' => true,
            'prototype' => true,
            'prototype_name' => '__name__',
            'label' => 'New Maintainers',
            'attr' => [
                'class' => 'maintainers-collection',
            ],
        ]);

        if ($options['allow_immediate_removal']) {
            $builder->add('removeCurrentMaintainersNow', CheckboxType::class, [
                'required' => false,
                'label' => 'Remove current maintainers now',
                'help' => 'Admin only. Without this, current maintainers who are not in the list are removed when the first invited user accepts. With this, they are removed now, and the package can have no maintainer until then.',
            ]);
        }
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setDefaults([
            'data_class' => TransferPackageRequest::class,
            'allow_immediate_removal' => false,
        ]);
        $resolver->setAllowedTypes('allow_immediate_removal', 'bool');
    }

    public function getBlockPrefix(): string
    {
        return 'transfer_package_form';
    }
}
