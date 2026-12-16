<?php

/**
 * This file is part of Galette Helloasso plugin (https://galette-plugins.github.io/plugin-helloasso).
 * SPDX-FileCopyrightText: Copyright © 2025-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteHelloasso;

use DI\Attribute\Inject;
use Galette\Core\Db;
use Galette\Core\Login;
use Galette\Core\Plugins\ContentSecurityPolicyProviderInterface;
use Galette\Core\Plugins\DashboardProviderInterface;
use Galette\Core\Plugins\MenuProviderInterface;
use Galette\Core\Plugins\PublicPagesProviderInterface;
use Galette\Core\Preferences;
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
    ContentSecurityPolicyProviderInterface
{
    #[Inject]
    private readonly Db $zdb; //@phpstan-ignore-line injected from DI

    #[Inject]
    private readonly Login $login; //@phpstan-ignore-line injected from DI

    #[Inject]
    private readonly Preferences $preferences; //@phpstan-ignore-line injected from DI

    /**
     * Get plugins menus
     *
     * @return array<string, string|array<string,mixed>>
     */
    public function getMenus(): array
    {
        $content = [
            'title' => _T("Helloasso", "helloasso"),
            'icon' => 'helloasso'
        ];
        $content['items'] = [];

        if ($this->login->isAdmin() || $this->login->isStaff()) {
            $content['items'] = [
                [
                    'label' => _T("Helloasso History", "helloasso"),
                    'route' => [
                        'name' => 'helloasso_history'
                    ]
                ],
                [
                    'label' => _T("Settings"),
                    'route' => [
                        'name' => 'helloasso_preferences'
                    ]
                ]
            ];
        }

        $menus['plugin_helloasso'] = $content;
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
                'icon' => 'helloasso'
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
        return in_array('payer_name', $columns, strict: true) ? null : 1.0;
    }
}
