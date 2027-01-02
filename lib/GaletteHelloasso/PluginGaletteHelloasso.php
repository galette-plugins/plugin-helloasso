<?php

/**
 * This file is part of Galette Helloasso plugin (https://galette-plugins.github.io/plugin-helloasso).
 * SPDX-FileCopyrightText: Copyright © 2025-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteHelloasso;

use DI\Attribute\Inject;
use Galette\Access\AccessControl;
use Galette\Access\Permission;
use Galette\Core\Authentication;
use Galette\Core\Db;
use Galette\Core\Login;
use Galette\Core\Plugins\ContentSecurityPolicyProviderInterface;
use Galette\Core\Plugins\DashboardProviderInterface;
use Galette\Core\Plugins\MenuProviderInterface;
use Galette\Core\Plugins\PermissionsProviderInterface;
use Galette\Core\Plugins\PreferencesProviderInterface;
use Galette\Core\Plugins\PublicPagesProviderInterface;
use Galette\Core\Preferences;
use Galette\Core\PreferencesSchema;
use Galette\Core\GalettePlugin;
use Galette\Enums\PublicPageVisibility;
use Laminas\Db\Metadata\Source\Factory;

/**
 * Galette HelloAsso plugin
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 * @author Guillaume AGNIERAY <dev@agnieray.net>
 */

class PluginGaletteHelloasso extends GalettePlugin implements
    MenuProviderInterface,
    DashboardProviderInterface,
    PublicPagesProviderInterface,
    ContentSecurityPolicyProviderInterface,
    PermissionsProviderInterface,
    PreferencesProviderInterface
{
    #[Inject]
    private readonly Db $zdb; //@phpstan-ignore-line injected from DI

    #[Inject]
    private readonly Login $login; //@phpstan-ignore-line injected from DI

    #[Inject]
    private readonly Preferences $preferences; //@phpstan-ignore-line injected from DI

    #[Inject]
    private readonly AccessControl $accessControl; //@phpstan-ignore-line injected from DI

    /**
     * Get the permissions the plugin declares
     *
     * @return array<Permission>
     */
    public function getPermissions(): array
    {
        return [
            new Permission(
                name: 'helloasso:history',
                label: _T('See HelloAsso payments history', 'helloasso'),
                level: Authentication::ACCESS_STAFF,
                group: false
            ),
            new Permission(
                name: 'helloasso:configure',
                label: _T('Choose HelloAsso payment reasons', 'helloasso'),
                level: Authentication::ACCESS_STAFF,
                group: false
            ),
            new Permission(
                name: 'helloasso:keys',
                label: _T('Change HelloAsso organization, credentials and options', 'helloasso'),
                level: Authentication::ACCESS_ADMIN,
                group: false
            ),
        ];
    }

    /**
     * Get the preferences the plugin declares
     *
     * Only the secret: Galette stores sensitive preferences encrypted.
     *
     * @return array<string, array<string, mixed>>
     */
    public function getPreferences(): array
    {
        return [
            Helloasso::PREF_CLIENT_SECRET => [
                'type' => PreferencesSchema::TYPE_STRING,
                'default' => '',
                'sensitive' => true
            ]
        ];
    }

    /**
     * Get plugins menus
     *
     * @return array<string, string|array<string,mixed>>
     */
    public function getMenus(): array
    {
        $menus = [];

        if ($this->accessControl->can('helloasso:history')) {
            $menus['plugin_helloasso'] = [
                'title' => _T("Helloasso", "helloasso"),
                'icon' => 'helloasso',
                'items' => [
                    [
                        'label' => _T("Helloasso History", "helloasso"),
                        'route' => [
                            'name' => 'helloasso_history'
                        ]
                    ]
                ]
            ];
        }

        //settings go to the configuration menu, among other plugins ones
        if ($this->accessControl->can('helloasso:configure')) {
            $menus['configuration'] = [
                'title' => _T("Helloasso", "helloasso"),
                'items' => [
                    [
                        'label' => _T("Helloasso", "helloasso"),
                        'title' => _T("Helloasso Settings", "helloasso"),
                        'route' => [
                            'name' => 'helloasso_preferences'
                        ]
                    ]
                ]
            ];
        }

        return $menus;
    }

    /**
     * Get plugins public menus
     *
     * @return array<int, string|array<string,mixed>>
     */
    public function getPublicMenus(): array
    {
        return [
            [
                'label' => _T("HelloAsso payment form", "helloasso"),
                'route' => [
                    'name' => 'helloasso_form'
                ],
                'icon' => 'helloasso'
            ]
        ];
    }

    /**
     * Get the public pages the plugin declares
     *
     * @return array<string, array{routes: list<string>, default?: int}>
     */
    public function getPublicPages(): array
    {
        return [
            'form' => [
                'routes' => ['helloasso_form', 'helloasso_formCheckout'],
                //late members and donors must be able to pay
                'default' => PublicPageVisibility::Everyone->value
            ],
        ];
    }

    /**
     * Get the label of a declared public page
     *
     * @param string $id Page identifier
     */
    public function getPublicPageLabel(string $id): string
    {
        return _T("HelloAsso payment form", "helloasso");
    }

    /**
     * Get plugins dashboards
     *
     * @return array<int, string|array<string,mixed>>
     */
    public function getDashboards(): array
    {
        $contents = [];

        if ($this->preferences->showPublicPage($this->login, 'pref_helloasso_publicpages_visibility_form')) {
            $contents[] = [
                'label' => _T("HelloAsso payment form", "helloasso"),
                'route' => [
                    'name' => 'helloasso_form'
                ],
                'icon' => 'helloasso',
                //drawing displayed instead of the emoji, since Galette 2.0
                'image' => 'images/dashboard.svg'
            ];
        }
        return $contents;
    }

    /**
     * Get current logged-in user plugins dashboards
     *
     * @return array<int, string|array<string,mixed>>
     */
    public function getMyDashboards(): array
    {
        return [];
    }

    /**
     * Get the external sources the plugin pages need
     *
     * The payment form posts to Galette, which redirects to the HelloAsso
     * checkout page: browsers apply form-action to that redirection.
     *
     * @return array<string, list<string>>
     */
    public function getCspSources(): array
    {
        return [
            'form-action' => [
                'https://www.helloasso.com',
                'https://www.helloasso-sandbox.com',
            ],
        ];
    }

    /**
     * Is the plugin fully installed (including database, extra configuration, etc.)?
     */
    public function isInstalled(): bool
    {
        return
            $this->zdb->tableExists(HELLOASSO_PREFIX . Helloasso::TABLE)
            && $this->zdb->tableExists(HELLOASSO_PREFIX . Helloasso::TABLE_TOKENS)
            && $this->zdb->tableExists(HELLOASSO_PREFIX . HelloassoHistory::TABLE)
        ;
    }

    /**
     * Database version of tables installed before versions tracking
     *
     * Payer, member, method and receipt are history columns since 1.1.0.
     */
    public function getLegacyDbVersion(): ?float
    {
        $metadata = Factory::createSourceFromAdapter($this->zdb->db);
        $columns = $metadata->getColumnNames(PREFIX_DB . HELLOASSO_PREFIX . HelloassoHistory::TABLE);
        if (!in_array('payer_name', $columns, strict: true)) {
            return 1.0;
        }

        //1.1.0 kept client secret in clear among the settings of the plugin
        $select = $this->zdb->select(HELLOASSO_PREFIX . Helloasso::TABLE);
        $select->where(['nom_pref' => 'helloasso_client_secret']);
        return $this->zdb->execute($select)->count() > 0 ? 1.1 : null;
    }
}
