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

namespace App\Menu;

use App\Controller\AdminController;
use App\Entity\SupportRequestRepository;
use App\Entity\User;
use App\Security\Voter\WebAuthnVoter;
use App\Support\SupportQueueAccess;
use Knp\Menu\FactoryInterface;
use Knp\Menu\ItemInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Logout\LogoutUrlGenerator;
use Symfony\Contracts\Translation\TranslatorInterface;

class MenuBuilder
{
    private string $username;

    public function __construct(private FactoryInterface $factory, TokenStorageInterface $tokenStorage, private TranslatorInterface $translator, private LogoutUrlGenerator $logoutUrlGenerator, private Security $security, private RequestStack $requestStack, private SupportQueueAccess $supportQueueAccess, private SupportRequestRepository $supportRequests)
    {
        if ($tokenStorage->getToken() && $tokenStorage->getToken()->getUser() instanceof User) {
            $this->username = $tokenStorage->getToken()->getUser()->getUsername();
        }
    }

    public function createUserMenu(): ItemInterface
    {
        $menu = $this->factory->createItem('root');
        $menu->setChildrenAttribute('class', 'list-unstyled');

        $this->addProfileMenu($menu);
        $menu->addChild('hr', [
            'label' => '<hr>',
            'labelAttributes' => ['class' => 'normal'],
            'extras' => ['safe_label' => true, 'translation_domain' => false],
        ]);
        $menu->addChild($this->translator->trans('menu.logout'), [
            'label' => '<span class="icon-off"></span>'.$this->translator->trans('menu.logout'),
            'uri' => $this->logoutUrlGenerator->getLogoutPath(),
            'attributes' => ['class' => 'menu-logout'],
            'extras' => ['safe_label' => true, 'translation_domain' => false],
        ]);

        return $menu;
    }

    public function createProfileMenu(): ItemInterface
    {
        $menu = $this->factory->createItem('root');
        $menu->setChildrenAttribute('class', 'nav nav-tabs flex-column');

        $this->addProfileMenu($menu);

        return $menu;
    }

    public function createAdminMenu(): ItemInterface
    {
        $menu = $this->factory->createItem('root');
        $menu->setChildrenAttribute('class', 'nav nav-tabs');

        if ($this->security->isGranted('ROLE_ADMIN_FILTER_LISTS')) {
            $menu->addChild('Filter lists', [
                'label' => '<span class="icon-archive"></span>Filter lists',
                'route' => 'admin_filter_lists',
                'extras' => ['safe_label' => true, 'translation_domain' => false],
            ]);
        }
        if ($this->security->isGranted('ROLE_ADMIN_SECURITY_ADVISORIES')) {
            $menu->addChild('Blocked advisories', [
                'label' => '<span class="icon-shield"></span>Blocked advisories',
                'route' => 'admin_security_advisories',
                'extras' => ['safe_label' => true, 'translation_domain' => false],
            ]);
        }
        if ($this->security->isGranted('ROLE_DISABLE_PACKAGES')) {
            $menu->addChild('Suspect packages', [
                'label' => '<span class="icon-traffic-cone"></span>Suspect packages',
                'route' => 'view_spam',
                'extras' => ['safe_label' => true, 'translation_domain' => false],
            ]);
        }
        if ($this->security->isGranted('ROLE_DISABLE_USERS')) {
            $menu->addChild('Users', [
                'label' => '<span class="icon-vcard"></span>Users',
                'route' => 'admin_users',
                'extras' => ['safe_label' => true, 'translation_domain' => false],
            ]);
            $menu->addChild('Frozen users', [
                'label' => '<span class="icon-lock"></span>Frozen users',
                'route' => 'admin_frozen_users',
                'extras' => ['safe_label' => true, 'translation_domain' => false],
            ]);
        }
        if ($this->security->isGranted('ROLE_ADMIN_ORGS')) {
            $menu->addChild('Organizations', [
                'label' => '<span class="icon-users"></span>Organizations',
                'route' => 'admin_organization_list',
                'extras' => [
                    'safe_label' => true,
                    'translation_domain' => false,
                    'routes' => [
                        ['route' => 'admin_organization_list'],
                        ['route' => 'admin_organization_create'],
                    ],
                ],
            ]);
        }
        $visibleSupportTypes = $this->supportQueueAccess->visibleTypes();
        if ($visibleSupportTypes !== []) {
            $openCount = $this->supportRequests->countOpen($visibleSupportTypes);
            $menu->addChild('Support', [
                'label' => '<span class="icon-megaphone"></span>Support'.($openCount > 0 ? ' <span class="badge bg-warning">'.$openCount.'</span>' : ''),
                'route' => 'admin_support_requests',
                'extras' => [
                    'safe_label' => true,
                    'translation_domain' => false,
                    'routes' => [
                        ['route' => 'admin_support_requests'],
                        ['route' => 'admin_support_request'],
                    ],
                ],
            ]);
        }
        if ($this->security->isGranted('ROLE_AUDITOR')) {
            $menu->addChild('Audit log', [
                'label' => '<span class="icon-back-in-time"></span>Audit log',
                'route' => 'admin_audit_log',
                'extras' => ['safe_label' => true, 'translation_domain' => false],
            ]);
        }

        return $menu;
    }

    public function createOrganizationMenu(): ItemInterface
    {
        $menu = $this->factory->createItem('root');
        $menu->setChildrenAttribute('class', 'nav nav-tabs flex-column');

        $slug = $this->requestStack->getCurrentRequest()?->attributes->get('organization');
        if (!\is_string($slug)) {
            return $menu;
        }

        $menu->addChild($this->translator->trans('menu.organization_overview'), [
            'label' => '<span class="icon-chart"></span>'.$this->translator->trans('menu.organization_overview'),
            'route' => 'organization_show',
            'routeParameters' => ['organization' => $slug],
            'extras' => ['safe_label' => true, 'translation_domain' => false],
        ]);
        $menu->addChild($this->translator->trans('menu.organization_teams'), [
            'label' => '<span class="icon-users"></span>'.$this->translator->trans('menu.organization_teams'),
            'route' => 'organization_teams',
            'routeParameters' => ['organization' => $slug],
            'extras' => [
                'safe_label' => true,
                'translation_domain' => false,
                'routes' => [
                    ['route' => 'organization_teams', 'parameters' => ['organization' => $slug]],
                    ['route' => 'organization_team_create', 'parameters' => ['organization' => $slug]],
                    ['route' => 'organization_team_rename', 'parameters' => ['organization' => $slug]],
                    ['route' => 'organization_team_delete', 'parameters' => ['organization' => $slug]],
                    ['route' => 'organization_team_member_add', 'parameters' => ['organization' => $slug]],
                    ['route' => 'organization_team_member_remove', 'parameters' => ['organization' => $slug]],
                ],
            ],
        ]);
        $menu->addChild($this->translator->trans('menu.organization_members'), [
            'label' => '<span class="icon-user"></span>'.$this->translator->trans('menu.organization_members'),
            'route' => 'organization_members',
            'routeParameters' => ['organization' => $slug],
            'extras' => [
                'safe_label' => true,
                'translation_domain' => false,
                'routes' => [
                    ['route' => 'organization_members', 'parameters' => ['organization' => $slug]],
                    ['route' => 'organization_member_remove', 'parameters' => ['organization' => $slug]],
                    ['route' => 'organization_member_leave', 'parameters' => ['organization' => $slug]],
                    ['route' => 'organization_invitation_create', 'parameters' => ['organization' => $slug]],
                    ['route' => 'organization_invitation_resend', 'parameters' => ['organization' => $slug]],
                    ['route' => 'organization_invitation_revoke', 'parameters' => ['organization' => $slug]],
                ],
            ],
        ]);
        $menu->addChild($this->translator->trans('menu.organization_settings'), [
            'label' => '<span class="icon-tools"></span>'.$this->translator->trans('menu.organization_settings'),
            'route' => 'organization_settings',
            'routeParameters' => ['organization' => $slug],
            'extras' => ['safe_label' => true, 'translation_domain' => false],
        ]);

        $menu->addChild($this->translator->trans('menu.organization_audit_log'), [
            'label' => '<span class="icon-back-in-time"></span>'.$this->translator->trans('menu.organization_audit_log'),
            'route' => 'organization_audit_log',
            'routeParameters' => ['organization' => $slug],
            'extras' => ['safe_label' => true, 'translation_domain' => false],
        ]);

        return $menu;
    }

    public function hasAdminAccess(): bool
    {
        foreach (AdminController::ADMIN_ROLES as $role) {
            if ($this->security->isGranted($role)) {
                return true;
            }
        }

        return false;
    }

    private function addProfileMenu(ItemInterface $menu): void
    {
        $menu->addChild($this->translator->trans('menu.profile'), [
            'label' => '<span class="icon-vcard"></span>'.$this->translator->trans('menu.profile'),
            'route' => 'my_profile',
            'extras' => ['safe_label' => true, 'translation_domain' => false],
        ]);
        $menu->addChild($this->translator->trans('menu.settings'), [
            'label' => '<span class="icon-tools"></span>'.$this->translator->trans('menu.settings'),
            'route' => 'edit_profile',
            'extras' => ['safe_label' => true, 'translation_domain' => false],
        ]);
        $this->addSecurityMenu($menu);
        $menu->addChild($this->translator->trans('menu.my_packages'), [
            'label' => '<span class="icon-box"></span>'.$this->translator->trans('menu.my_packages'),
            'route' => 'user_packages',
            'routeParameters' => ['name' => $this->username],
            'extras' => ['safe_label' => true, 'translation_domain' => false],
        ]);
        if ($this->security->isGranted('ROLE_BETA_ORGS')) {
            $menu->addChild($this->translator->trans('menu.my_organizations'), [
                'label' => '<span class="icon-users"></span>'.$this->translator->trans('menu.my_organizations'),
                'route' => 'organization_list',
                'extras' => ['safe_label' => true, 'translation_domain' => false],
            ]);
        }
        $menu->addChild($this->translator->trans('menu.my_favorites'), [
            'label' => '<span class="icon-star"></span>'.$this->translator->trans('menu.my_favorites'),
            'route' => 'user_favorites',
            'routeParameters' => ['name' => $this->username],
            'extras' => ['safe_label' => true, 'translation_domain' => false],
        ]);
        if ($this->hasAdminAccess()) {
            $menu->addChild('Admin', [
                'label' => '<span class="icon-cogs"></span>Admin',
                'route' => 'admin_index',
                'extras' => ['safe_label' => true, 'translation_domain' => false],
            ]);
        }
    }

    private function addSecurityMenu(ItemInterface $menu): void
    {
        $security = $menu->addChild($this->translator->trans('menu.security'), [
            'label' => '<span class="icon-lock"></span>'.$this->translator->trans('menu.security'),
            'route' => 'security_overview',
            'extras' => ['safe_label' => true, 'translation_domain' => false],
        ]);
        $security->addChild($this->translator->trans('menu.security_overview'), [
            'route' => 'security_overview',
            'extras' => ['translation_domain' => false],
        ]);
        $security->addChild($this->translator->trans('menu.change_password'), [
            'route' => 'change_password',
            'extras' => ['translation_domain' => false],
        ]);
        $security->addChild($this->translator->trans('menu.authenticator_app'), [
            'route' => 'security_authenticator',
            'extras' => ['translation_domain' => false, 'routes' => [
                ['route' => 'user_totp_enable'],
                ['route' => 'user_totp_confirm'],
                ['route' => 'user_totp_disable'],
                ['route' => 'user_verify_totp'],
            ]],
        ]);

        if ($this->security->isGranted(WebAuthnVoter::VIEW)) {
            $security->addChild($this->translator->trans('menu.passkeys_security_keys'), [
                'route' => 'user_webauthn_manage',
                'extras' => ['translation_domain' => false, 'routes' => [
                    ['route' => 'user_webauthn_edit'],
                    ['route' => 'user_webauthn_remove'],
                    ['route' => 'user_webauthn_register'],
                ]],
            ]);
        }

        $user = $this->security->getUser();
        if ($this->security->isGranted('ROLE_BETA_AAP') || ($user instanceof User && $user->hasAdvancedAccountProtection())) {
            $security->addChild($this->translator->trans('menu.advanced_account_protection'), [
                'route' => 'advanced_account_protection',
                'extras' => ['translation_domain' => false, 'routes' => [
                    ['route' => 'advanced_account_protection_confirm'],
                ]],
            ]);
        }

        $security->addChild($this->translator->trans('menu.security_audit_log'), [
            'route' => 'security_audit_log',
            'extras' => ['translation_domain' => false],
        ]);
    }
}
