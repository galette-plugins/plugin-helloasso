<?php

/**
 * This file is part of Galette Helloasso plugin (https://galette-plugins.github.io/plugin-helloasso).
 * SPDX-FileCopyrightText: Copyright © 2025-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteHelloasso\tests\units;

use Analog\Analog;
use Galette\Core\PluginInstall;
use Galette\Core\Preferences;
use Galette\Core\Preferences\Storage;
use Galette\Core\SecretBox;
use Galette\Tests\GaletteTestCase;
use GaletteHelloasso\Updates\UpgradeTo12;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;

use function Safe\json_encode;
use function Safe\unlink;

/**
 * Helloasso tests
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 * @author Guillaume AGNIERAY <dev@agnieray.net>
 */
class Helloasso extends GaletteTestCase
{
    protected int $seed = 20250723111237;
    protected bool $load_plugins = true;

    /**
     * Cleanup after each test method
     */
    public function tearDown(): void
    {
        $delete = $this->zdb->delete(HELLOASSO_PREFIX . \GaletteHelloasso\Helloasso::TABLE);
        $this->zdb->execute($delete);
        parent::tearDown();
    }

    /**
     * Test empty
     */
    public function testEmpty(): void
    {
        $helloasso = new \GaletteHelloasso\Helloasso($this->zdb, $this->preferences, $this->routeparser);
        $this->assertFalse($helloasso->getTestMode());
        $this->assertSame('', $helloasso->getOrganizationSlug());
        $this->assertSame('', $helloasso->getClientId());
        $this->assertSame('', $helloasso->getClientSecret());

        $amounts = $helloasso->getAmounts($this->login);
        $this->assertCount(0, $amounts);
        $this->assertCount(7, $helloasso->getAllAmounts());
        $this->assertTrue($helloasso->areAmountsLoaded());
        $this->assertTrue($helloasso->isLoaded());
    }

    /**
     * Read a core preference as it is stored
     *
     * @param string $name Preference name
     */
    private function getStoredPref(string $name): string
    {
        $select = $this->zdb->select(Preferences::TABLE);
        $select->where(['nom_pref' => $name]);
        return $this->zdb->execute($select)->current()->val_pref;
    }

    /**
     * Store a core preference as it is, then load preferences
     *
     * @param string $name  Preference name
     * @param string $value Stored value
     */
    private function setStoredPref(string $name, string $value): void
    {
        $update = $this->zdb->update(Preferences::TABLE);
        $update->set(['val_pref' => $value])->where(['nom_pref' => $name]);
        $this->zdb->execute($update);
        $this->preferences->load();
    }

    /**
     * Encrypt a value with another key than the one in use
     *
     * @param string $value   Value
     * @param string $context Encryption context
     */
    private function sealWithAnotherKey(string $value, string $context): string
    {
        $key_file = GALETTE_TEMPIMAGES_PATH . 'another-encryption.key';
        try {
            return (new SecretBox($key_file))->seal($value, $context);
        } finally {
            unlink($key_file);
        }
    }

    /**
     * Run something while there is no encryption key, and none can be created
     *
     * @param callable $callback What to run
     */
    private function withoutKey(callable $callback): void
    {
        $class = new \ReflectionClass(SecretBox::class);
        $previous = $class->getStaticPropertyValue('instances');
        $missing = new SecretBox(GALETTE_CONFIG_PATH . 'missing-directory/encryption.key');
        $class->setStaticPropertyValue('instances', [GALETTE_CONFIG_PATH . SecretBox::KEY_FILE => $missing]);
        try {
            $callback();
        } finally {
            $class->setStaticPropertyValue('instances', $previous);
        }
    }

    /**
     * Read a plugin setting as it is stored
     *
     * @param string $name Setting name
     *
     * @return ?string null if it does not exist
     */
    private function getStoredSetting(string $name): ?string
    {
        $select = $this->zdb->select(HELLOASSO_PREFIX . \GaletteHelloasso\Helloasso::TABLE);
        $select->where(['nom_pref' => $name]);
        return $this->zdb->execute($select)->current()->val_pref ?? null;
    }

    /**
     * Add a setting the way previous versions did
     *
     * @param string $name  Setting name
     * @param string $value Value
     */
    private function addLegacySetting(string $name, string $value): void
    {
        $insert = $this->zdb->insert(HELLOASSO_PREFIX . \GaletteHelloasso\Helloasso::TABLE);
        $insert->values(['nom_pref' => $name, 'val_pref' => $value]);
        $this->zdb->execute($insert);
    }

    /**
     * Read a token as it is stored
     *
     * @param string $type Token type
     *
     * @return array{value: string, expiry: ?string}
     */
    private function getStoredToken(string $type): array
    {
        $select = $this->zdb->select(HELLOASSO_PREFIX . \GaletteHelloasso\Helloasso::TABLE_TOKENS);
        $select->where(['type' => $type]);
        $row = $this->zdb->execute($select)->current();
        return ['value' => $row->value, 'expiry' => $row->expiry];
    }

    /**
     * Store a token as it is, valid for an hour
     *
     * @param string $type  Token type
     * @param string $value Stored value
     */
    private function setStoredToken(string $type, string $value): void
    {
        $update = $this->zdb->update(HELLOASSO_PREFIX . \GaletteHelloasso\Helloasso::TABLE_TOKENS);
        $update->set(['value' => $value, 'expiry' => date('Y-m-d H:i:s', time() + 3600)])->where(['type' => $type]);
        $this->zdb->execute($update);
    }

    /**
     * Get an instance whose API calls get tokens as a response
     */
    private function getHelloassoWithApi(): \GaletteHelloasso\Helloasso
    {
        $handler = new MockHandler([
            new Response(200, [], json_encode([
                'access_token' => 'access-for-tests',
                'expires_in' => 1800,
                'refresh_token' => 'refresh-for-tests'
            ]))
        ]);
        return new \GaletteHelloasso\Helloasso(
            zdb: $this->zdb,
            preferences: $this->preferences,
            routeparser: $this->routeparser,
            client: new Client(['handler' => HandlerStack::create($handler)])
        );
    }

    /**
     * Run the upgrade to 1.2
     */
    private function runUpgrade(): void
    {
        require_once __DIR__ . '/../../../../scripts/upgrade-to-1.2.php';
        (new UpgradeTo12())->run($this->zdb, new PluginInstall());
        $this->preferences->load();
    }

    /**
     * Client secret is stored encrypted, and read back
     */
    public function testSecretIsEncrypted(): void
    {
        $this->logSuperAdmin();
        $helloasso = new \GaletteHelloasso\Helloasso($this->zdb, $this->preferences, $this->routeparser);
        $helloasso->setClientSecret('secret-for-tests');
        $this->assertTrue($helloasso->store($this->login));
        $this->assertTrue(SecretBox::isSealed($this->getStoredPref(\GaletteHelloasso\Helloasso::PREF_CLIENT_SECRET)));

        $this->preferences->load();
        $helloasso = new \GaletteHelloasso\Helloasso($this->zdb, $this->preferences, $this->routeparser);
        $this->assertSame('secret-for-tests', $helloasso->getClientSecret());
    }

    /**
     * Saving other settings keeps a secret that cannot be decrypted: its key may be restored
     */
    public function testUnreadableSecretIsKept(): void
    {
        $name = \GaletteHelloasso\Helloasso::PREF_CLIENT_SECRET;
        $stored = $this->sealWithAnotherKey('secret-for-tests', Storage::encryptionContext($name));
        $this->setStoredPref($name, $stored);
        $this->expectLogEntry(Analog::ERROR, 'cannot be decrypted');

        $this->logSuperAdmin();
        $helloasso = new \GaletteHelloasso\Helloasso($this->zdb, $this->preferences, $this->routeparser);
        $this->assertSame('', $helloasso->getClientSecret());
        $helloasso->setOrganizationSlug('galette-tests');
        $this->assertTrue($helloasso->store($this->login));
        $this->assertSame($stored, $this->getStoredPref($name));
    }

    /**
     * Tokens are stored encrypted, and read back instead of asking for new ones
     */
    public function testTokensAreEncrypted(): void
    {
        $tokens = $this->getHelloassoWithApi()->getTokens();
        $this->assertSame('access-for-tests', $tokens['access_token']);
        $this->assertTrue(SecretBox::isSealed($this->getStoredToken('access_token')['value']));
        $this->assertTrue(SecretBox::isSealed($this->getStoredToken('refresh_token')['value']));

        $helloasso = new \GaletteHelloasso\Helloasso($this->zdb, $this->preferences, $this->routeparser);
        $tokens = $helloasso->getTokens();
        $this->assertSame('access-for-tests', $tokens['access_token']);
        $this->assertSame('refresh-for-tests', $tokens['refresh_token']);
    }

    /**
     * Tokens that cannot be decrypted are expired: new ones are asked for
     */
    public function testUnreadableTokensAreExpired(): void
    {
        foreach (['access_token', 'refresh_token'] as $type) {
            $this->setStoredToken($type, $this->sealWithAnotherKey('old-token', 'helloasso/' . $type));
        }

        $helloasso = $this->getHelloassoWithApi();
        $this->expectLogEntry(Analog::ERROR, 'helloasso/access_token cannot be decrypted');
        $this->expectLogEntry(Analog::ERROR, 'helloasso/refresh_token cannot be decrypted');
        $this->assertTrue($helloasso->isAccessTokenExpired());
        $this->assertTrue($helloasso->isRefreshTokenExpired());
        $this->assertSame('access-for-tests', $helloasso->getTokens()['access_token']);
    }

    /**
     * Without an encryption key, tokens are used but never stored in clear
     */
    public function testTokensWithoutKey(): void
    {
        $this->withoutKey(function (): void {
            $this->assertSame('access-for-tests', $this->getHelloassoWithApi()->getTokens()['access_token']);
        });
        $this->expectLogEntry(Analog::WARNING, 'Helloasso tokens cannot be stored');
        $this->assertSame(['value' => '', 'expiry' => null], $this->getStoredToken('access_token'));
        $this->assertSame(['value' => '', 'expiry' => null], $this->getStoredToken('refresh_token'));
    }

    /**
     * Client secret stored in clear by previous versions is encrypted on upgrade, and tokens are dropped
     */
    public function testUpgrade(): void
    {
        $this->addLegacySetting('helloasso_client_secret', 'secret-for-tests');
        $this->setStoredToken('access_token', 'old-access');
        $this->setStoredToken('refresh_token', 'old-refresh');
        $this->assertSame(1.1, $this->getPlugin()->getLegacyDbVersion());

        $this->runUpgrade();

        $this->assertTrue(SecretBox::isSealed($this->getStoredPref(\GaletteHelloasso\Helloasso::PREF_CLIENT_SECRET)));
        $this->assertNull($this->getStoredSetting('helloasso_client_secret'));
        $this->assertSame(['value' => '', 'expiry' => null], $this->getStoredToken('access_token'));
        $this->assertSame(['value' => '', 'expiry' => null], $this->getStoredToken('refresh_token'));
        $this->assertNull($this->getPlugin()->getLegacyDbVersion());

        $helloasso = new \GaletteHelloasso\Helloasso($this->zdb, $this->preferences, $this->routeparser);
        $this->assertSame('secret-for-tests', $helloasso->getClientSecret());
    }

    /**
     * Without an encryption key, upgrade fails and nothing is lost: it can be run again
     */
    public function testUpgradeWithoutKey(): void
    {
        $this->addLegacySetting('helloasso_client_secret', 'secret-for-tests');
        $this->withoutKey(function (): void {
            try {
                $this->runUpgrade();
                $this->fail('Upgrade should have failed');
            } catch (\RuntimeException $e) {
                $this->assertStringContainsString('encryption key', $e->getMessage());
            }
        });
        $this->assertSame('secret-for-tests', $this->getStoredSetting('helloasso_client_secret'));
        $this->assertSame('', $this->getStoredPref(\GaletteHelloasso\Helloasso::PREF_CLIENT_SECRET));
    }

    /**
     * Get plugin instance
     */
    private function getPlugin(): \GaletteHelloasso\PluginGaletteHelloasso
    {
        return $this->container->get(\GaletteHelloasso\PluginGaletteHelloasso::class);
    }
}
