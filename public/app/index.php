<?php
declare(strict_types=1);

require __DIR__ . '/../../src/autoload.php';

use OfCors\App\AppHandler;

ob_start();
try {
    $r = AppHandler::handle($_SERVER, $_GET, $_POST, time());
} catch (Throwable) {
    $r = ['status' => 500, 'headers' => ['Content-Type' => 'text/plain; charset=utf-8', 'X-Content-Type-Options' => 'nosniff',
        'Content-Security-Policy' => "default-src 'none'; frame-ancestors 'none'", 'Cross-Origin-Opener-Policy' => 'same-origin', 'Referrer-Policy' => 'no-referrer'], 'body' => 'Error.'];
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
