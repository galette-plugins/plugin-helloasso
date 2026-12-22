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
    compver: '2.0.0',              //Galette compatible version
    route: 'helloasso',            //Routing name and translation domain
    date: '2026-10-08',            //Release date
    acls: [                        //Permissions needed
        //exact names: Galette catches every route containing "preferences" or "history" in a regular expression
        'helloasso_preferences'        => 'helloasso:configure',
        'store_helloasso_preferences'  => 'helloasso:configure',
        'helloasso_history'            => 'helloasso:history',
        'filter_helloasso_history'     => 'helloasso:history'
    ],
    dbver: 1.10                    //DB version
);
