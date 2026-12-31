<?php
declare(strict_types=1);

require __DIR__ . '/../../src/autoload.php';

use OfCors\Config;
use OfCors\EchoHandler;
use OfCors\PdoNonceStore;
use OfCors\Respond;
use OfCors\Token;

Respond::begin();
try {
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    if ($path !== '/serve') {
        Respond::send(Respond::plain(404, 'Not found.'));
        exit;
    }
    // The connection opens on first use, after every check that needs no database has passed.
    Token::useStore(new PdoNonceStore(fn () => new PDO(
        (string) Config::get('NONCE_DSN'),
        (string) Config::get('NONCE_USER'),
        (string) Config::get('NONCE_PASS'),
    )));
    Respond::send(EchoHandler::handle($_SERVER, $_POST, time()));
} catch (Throwable) {
    Respond::send(Respond::plain(500, 'Error.'));
}
