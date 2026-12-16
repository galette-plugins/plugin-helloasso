<?php

/**
 * This file is part of Galette Helloasso plugin (https://galette-plugins.github.io/plugin-helloasso).
 * SPDX-FileCopyrightText: Copyright © 2025-2027 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteHelloasso\tests\units;

use Galette\Tests\GaletteTestCase;

/**
 * Helloasso plugin tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 * @author Guillaume AGNIERAY <dev@agnieray.net>
 */
class PluginGaletteHelloasso extends GaletteTestCase
{
    protected int $seed = 20260928091512;

    /**
     * Cleanup after each test method
     */
    public function tearDown(): void
    {
        $this->login->logout();
        parent::tearDown();
    }

    /**
     * Get menu items routes
     *
     * @param string $menu Menu key
     *
     * @return array<string>
     */
    private function getMenuRoutes(string $menu): array
    {
        $plugin = $this->container->get(\GaletteHelloasso\PluginGaletteHelloasso::class);
        $menus = $plugin->getMenus();
        return array_map(
            fn($item) => $item['route']['name'],
            $menus[$menu]['items'] ?? []
        );
    }

    /**
     * Test menus by profile
     */
    public function testGetMenus(): void
    {
        $this->logSuperAdmin();
        $this->assertSame(['helloasso_history'], $this->getMenuRoutes('plugin_helloasso'));
        //settings are in the configuration menu
        $this->assertSame(['helloasso_preferences'], $this->getMenuRoutes('configuration'));
        $this->login->logout();

        $member = $this->getMemberOne();
        $mdata = $this->dataAdherentOne();
        $this->assertTrue($this->login->login($mdata['login_adh'], $mdata['mdp_adh']));
        $this->assertSame($mdata['login_adh'], $member->login);
        $this->assertSame([], $this->getMenuRoutes('plugin_helloasso'));
        $this->assertSame([], $this->getMenuRoutes('configuration'));
    }

    /**
     * Permissions are declared in the plugin domain
     */
    public function testGetPermissions(): void
    {
        $permissions = $this->getPlugin()->getPermissions();
        $this->assertSame(
            ['helloasso:history', 'helloasso:configure', 'helloasso:keys'],
            array_map(fn($permission) => $permission->name, $permissions)
        );
        $this->assertSame(
            [
                \Galette\Core\Authentication::ACCESS_STAFF,
                \Galette\Core\Authentication::ACCESS_STAFF,
                \Galette\Core\Authentication::ACCESS_ADMIN
            ],
            array_map(fn($permission) => $permission->level, $permissions)
        );
    }

    /**
     * HelloAsso checkout is allowed as a form target
     */
    public function testGetCspSources(): void
    {
        $this->assertSame(
            ['form-action' => ['https://www.helloasso.com', 'https://www.helloasso-sandbox.com']],
            $this->getPlugin()->getCspSources()
        );
    }

    /**
     * The public form is declared to the core, with a visibility of its own
     */
    public function testPublicPage(): void
    {
        $name = 'pref_helloasso_publicpages_visibility_form';
        $plugin = $this->container->get(\GaletteHelloasso\PluginGaletteHelloasso::class);

        $this->assertSame(
            [
                'form' => [
                    'routes' => ['helloasso_form', 'helloasso_formCheckout'],
                    'default' => \Galette\Enums\PublicPageVisibility::Everyone->value
                ]
            ],
            $plugin->getPublicPages()
        );
        $this->assertSame('HelloAsso payment form', $plugin->getPublicPageLabel('helloasso_form'));
        $this->assertTrue(\Galette\Core\PreferencesSchema::isPublicPage($name));
        $this->assertSame($name, \Galette\Core\PreferencesSchema::getPublicPageRight('helloasso_form'));
        $this->assertSame($name, \Galette\Core\PreferencesSchema::getPublicPageRight('helloasso_formCheckout'));
        $this->assertSame(
            \Galette\Enums\PublicPageVisibility::Everyone->value,
            \Galette\Core\PreferencesSchema::get($name)['default']
        );

        //the public menu entry follows it, not the default visibility
        $this->setRawPreference('pref_bool_publicpages', value: true);
        $this->setRawPreference(
            'pref_publicpages_visibility_generic',
            \Galette\Enums\PublicPageVisibility::Hidden->value
        );
        $this->setRawPreference($name, \Galette\Enums\PublicPageVisibility::Everyone->value);
        $this->assertSame(['helloasso_form'], array_map(
            fn($item) => $item['route']['name'],
            $plugin->getPublicMenuItems($this->preferences, $this->login)
        ));

        $this->setRawPreference($name, \Galette\Enums\PublicPageVisibility::Inherit->value);
        $this->assertSame([], $plugin->getPublicMenuItems($this->preferences, $this->login));
    }

    /**
     * Current tables are not legacy ones
     */
    public function testLegacyDbVersion(): void
    {
        $plugin = $this->container->get(\GaletteHelloasso\PluginGaletteHelloasso::class);
        $this->assertNull($plugin->getLegacyDbVersion());
    }

    /**
     * Get the plugin instance
     */
    private function getPlugin(): \GaletteHelloasso\PluginGaletteHelloasso
    {
        return $this->container->get(\GaletteHelloasso\PluginGaletteHelloasso::class);
    }
}
