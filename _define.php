<?php

/**
 * This file is part of Galette Helloasso plugin (https://galette-plugins.github.io/plugin-helloasso).
 * SPDX-FileCopyrightText: Copyright © 2025-2026 The Galette Team
 * SPDX-License-Identifier: GPL-3.0-or-later
 */

declare(strict_types=1);

use Galette\Core\Plugins\PluginDefinition;

return new PluginDefinition(
    name: 'Galette Helloasso',     //Name
    desc: 'Helloasso integration', //Short description
    author: 'Guillaume AGNIERAY',  //Author
    version: '1.1.0',              //Version
    compver: '1.4.0',              //Galette compatible version
    route: 'helloasso',            //Routing name and translation domain
    date: '2026-10-08',            //Release date
    acls: [                        //Permissions needed
        'helloasso_preferences'        => 'staff',
        'store_helloasso_preferences'  => 'staff',
        'helloasso_history'            => 'staff',
        'filter_helloasso_history'     => 'staff'
    ],
    dbver: 1.10                    //DB version
);
