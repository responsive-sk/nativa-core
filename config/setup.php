<?php

declare(strict_types = 1);

/**
 * The module set the first-run wizard proposes.
 *
 * This file owns a deployment's default modules, the way `config/deploy.php`
 * owns its identity. It proposes and never authorises: the wizard filters every
 * name here to catalogued and not installed, so a name this tree does not carry
 * renders no tick and installs nothing.
 *
 * `Users` is named beside `Cardboard` on purpose. The account step closes onto
 * `/login`, that route lives in `Users`, and `Cardboard` does not require it, so
 * a set of `['Cardboard']` would close the wizard onto a 404.
 *
 * A tree without this file renders the catalogue with nothing ticked, which is
 * exactly right for a site that wants only the kernel's own surfaces.
 */

return [
    'modules' => ['Cardboard', 'Users'],
];
