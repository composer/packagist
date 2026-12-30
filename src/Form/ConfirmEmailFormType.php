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

namespace App\Form;

use App\Entity\User;
use App\Form\Type\InvisibleRecaptchaType;
use Symfony\Component\Form\AbstractType;
use Symfony\Component\Form\Extension\Core\Type\PasswordType;
use Symfony\Component\Form\FormBuilderInterface;
use Symfony\Component\OptionsResolver\OptionsResolver;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Security\Core\Validator\Constraints\UserPassword;
use Symfony\Component\Validator\Constraints\Callback;
use Symfony\Component\Validator\Context\ExecutionContextInterface;

/**
 * Asks for the password of an account that is not logged in, to confirm its email address
 *
 * @extends AbstractType<null>
 */
class ConfirmEmailFormType extends AbstractType
{
    public function __construct(private readonly UserPasswordHasherInterface $passwordHasher)
    {
    }

    public function buildForm(FormBuilderInterface $builder, array $options): void
    {
        $user = $options['user'];

        $builder
            ->add('password', PasswordType::class, [
                'constraints' => [
                    new Callback(function (?string $password, ExecutionContextInterface $context) use ($user): void {
                        if ($password === null || !$this->passwordHasher->isPasswordValid($user, $password)) {
                            // FormInvalidPasswordSubscriber counts failed attempts by this code
                            $context->buildViolation('Invalid password.')
                                ->setCode(UserPassword::INVALID_PASSWORD_ERROR)
                                ->addViolation();
                        }
                    }),
                ],
                'attr' => ['autocomplete' => 'current-password'],
            ])
            ->add('captcha', InvisibleRecaptchaType::class, ['only_show_after_increment_trigger' => true])
        ;
    }

    public function configureOptions(OptionsResolver $resolver): void
    {
        $resolver->setRequired('user');
        $resolver->setAllowedTypes('user', User::class);
    }
}
