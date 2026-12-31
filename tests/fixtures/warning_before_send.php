<?php
// A router script for `php -S`, run by CacheHostTest. A warning appears after the safe headers are
// set and before the response is sent. It must not reach the body and must not remove a header.
declare(strict_types=1);

require __DIR__ . '/../../src/autoload.php';

use OfCors\Respond;

Respond::begin();
echo $undefined['x'];                       // a warning, printed into the output buffer
trigger_error('injected', E_USER_WARNING);
Respond::send(Respond::plain(500, 'Error.'));
