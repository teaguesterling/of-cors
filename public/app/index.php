<?php
declare(strict_types=1);

require __DIR__ . '/../../src/autoload.php';

use OfCors\App\AppHandler;
use OfCors\Config;
use OfCors\PdoNonceStore;
use OfCors\Token;

ob_start();
try {
    $path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
    $https = ($_SERVER['HTTPS'] ?? '') !== '' && strtolower((string) $_SERVER['HTTPS']) !== 'off';
    if ($path === '/token' && $https) {
        // Only this route uses the database, and only after the cheap checks in the handler can be reached.
        Token::useStore(new PdoNonceStore(new PDO((string) Config::get('NONCE_DSN'), (string) Config::get('NONCE_USER'), (string) Config::get('NONCE_PASS'))));
    }
    $r = AppHandler::handle($_SERVER, $_GET, $_POST, time());
} catch (Throwable) {
    $r = ['status' => 500, 'headers' => ['Content-Type' => 'text/plain; charset=utf-8', 'X-Content-Type-Options' => 'nosniff'], 'body' => 'Error.'];
}
while (ob_get_level() > 0) {
    ob_end_clean();
}
http_response_code($r['status']);
foreach ($r['headers'] as $name => $value) {
    header("$name: $value");
}
header_remove('Set-Cookie');
echo $r['body'];
