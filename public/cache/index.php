<?php
declare(strict_types=1);

require __DIR__ . '/../../src/autoload.php';

use OfCors\Cache\CacheHandler;
use OfCors\Cache\CurlRelayClient;
use OfCors\Cache\UtotePageStore;
use OfCors\Config;
use OfCors\Respond;

Respond::begin();
try {
    $enabled = Config::get('CACHE_ENABLED') === true;
    $store = null;
    if ($enabled) {
        $store = new UtotePageStore(
            new CurlRelayClient((string) Config::get('UTOTE_URL'), (string) Config::get('UTOTE_TOKEN')),
            (string) Config::get('UTOTE_NS'),
            fn () => time(),
        );
    }
    Respond::send(CacheHandler::handle($_SERVER, $store, $enabled));
} catch (Throwable) {
    Respond::send(Respond::plain(500, 'Error.'));
}
