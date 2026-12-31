<?php
// A router script for `php -S`, run by CacheHostTest. It loads the test's config, then runs the real cache front controller.
declare(strict_types=1);

require __DIR__ . '/../../src/autoload.php';

\OfCors\Config::load((string) getenv('OF_CORS_TEST_CONFIG'));
require __DIR__ . '/../../public/cache/index.php';
