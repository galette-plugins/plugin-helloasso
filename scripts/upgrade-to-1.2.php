<?php

/**
 * This file is part of Galette Helloasso plugin (https://galette-plugins.github.io/plugin-helloasso).
 * SPDX-FileCopyrightText: Copyright © 2025-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

namespace GaletteHelloasso\Updates;

use Galette\Core\Preferences\Storage;
use Galette\Core\SecretBox;
use Galette\Updater\AbstractUpdater;
use GaletteHelloasso\Helloasso;

/**
 * HelloAsso plugin 1.2 database upgrade: client secret becomes a core preference, stored encrypted
 *
 * @author Johan Cwiklinski <johan@x-tnd.be>
 */
class UpgradeTo12 extends AbstractUpdater
{
    protected ?string $db_version = '1.2';

    /**
     * Update instructions
     *
     * The plugin is disabled while it is updated, its preferences are not
     * declared: the secret is encrypted here, and written as it is. Nothing is
     * changed yet if it cannot be: encryption throws when there is no key.
     */
    protected function update(): bool
    {
        $select = $this->zdb->select(HELLOASSO_PREFIX . Helloasso::TABLE);
        $select->where(['nom_pref' => 'helloasso_client_secret']);
        $secret = (string)($this->zdb->execute($select)->current()->val_pref ?? '');

        if ($secret !== '') {
            $name = Helloasso::PREF_CLIENT_SECRET;
            $sealed = SecretBox::fromConfig()->seal($secret, Storage::encryptionContext($name));
            if (!$this->storePreference($name, $sealed)) {
                return false;
            }
        }

        $delete = $this->zdb->delete(HELLOASSO_PREFIX . Helloasso::TABLE);
        $delete->where(['nom_pref' => 'helloasso_client_secret']);
        $this->zdb->execute($delete);

        //tokens are in clear: HelloAsso is asked for new ones, that will be encrypted
        $update = $this->zdb->update(HELLOASSO_PREFIX . Helloasso::TABLE_TOKENS);
        $update->set(['value' => '', 'expiry' => null]);
        $this->zdb->execute($update);
        return true;
    }

    /**
     * Store a core preference, that may already exist
     *
     * @param string $name  Preference name
     * @param string $value Encrypted value
     */
    private function storePreference(string $name, string $value): bool
    {
        $storage = new Storage($this->zdb);
        $select = $this->zdb->select(Storage::TABLE);
        $select->where(['nom_pref' => $name]);

        return $this->zdb->execute($select)->count() > 0
            ? $storage->updateOne(name: $name, value: $value)
            : $storage->insertMissing(values: [$name => $value]);
    }
}
