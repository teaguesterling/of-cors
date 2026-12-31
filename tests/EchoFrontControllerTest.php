<?php
declare(strict_types=1);

namespace OfCors\Tests;

use OfCors\Config;
use OfCors\MemoryNonceStore;
use OfCors\Token;
use PHPUnit\Framework\TestCase;

/** Runs public/echo/index.php under `php -S`, so headers, output buffering and exit paths are real. */
final class EchoFrontControllerTest extends TestCase
{
    private const SAFE = [
        'Content-Security-Policy: sandbox allow-scripts allow-forms allow-popups',
        'X-Content-Type-Options: nosniff',
        'Referrer-Policy: no-referrer',
    ];
    private const APP = 'https://of-cors.koowee.org';

    /** @var resource|null */
    private $proc = null;
    private int $port = 0;
    private string $dir = '';
    private string $cfg = '';

    protected function tearDown(): void
    {
        if ($this->proc !== null) {
            proc_terminate($this->proc);
            proc_close($this->proc);
            $this->proc = null;
        }
        Config::reset();
    }

    /** @param string $dsn the nonce store database */
    private function start(string $dsn): void
    {
        $this->dir = sys_get_temp_dir() . '/ofc-echo-' . bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->cfg = $this->dir . '/config.php';
        file_put_contents($this->cfg, '<?php return ' . var_export([
            'TOKEN_SECRET' => bin2hex(random_bytes(16)), 'NONCE_DSN' => $dsn, 'NONCE_USER' => '', 'NONCE_PASS' => '',
        ], true) . ';');
        Config::load($this->cfg);
        Token::useStore(new MemoryNonceStore());   // only so this process can mint

        $router = __DIR__ . '/fixtures/echo_router.php';
        for ($try = 0; $try < 5 && $this->proc === null; $try++) {
            $this->port = random_int(20000, 32000);
            $proc = proc_open(
                ['php', '-d', 'display_errors=0', '-S', "127.0.0.1:{$this->port}", $router],
                [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']],
                $pipes,
                null,
                ['OF_CORS_TEST_CONFIG' => $this->cfg, 'PATH' => (string) getenv('PATH')],
            );
            $up = false;
            for ($i = 0; $i < 50 && !$up; $i++) {
                usleep(100000);
                $up = @fsockopen('127.0.0.1', $this->port) !== false;
            }
            if ($up && is_resource($proc)) {
                $this->proc = $proc;
            } elseif (is_resource($proc)) {
                proc_terminate($proc);
                proc_close($proc);
            }
        }
        $this->assertNotNull($this->proc, 'the test server did not start');
    }

    private function sqliteDsn(): string
    {
        $file = sys_get_temp_dir() . '/ofc-nonce-' . bin2hex(random_bytes(4)) . '.sqlite';
        $pdo = new \PDO("sqlite:$file");
        $pdo->exec('CREATE TABLE of_cors_nonce (nonce CHAR(32) NOT NULL PRIMARY KEY, expires INT NOT NULL)');
        return "sqlite:$file";
    }

    /** @return array{status:int,headers:list<string>,body:string} */
    private function send(string $method, string $path, array $post = [], array $headers = []): array
    {
        $h = $headers;
        $opts = ['method' => $method, 'ignore_errors' => true, 'header' => []];
        if ($post !== []) {
            $opts['content'] = http_build_query($post);
            $h['Content-Type'] = 'application/x-www-form-urlencoded';
        }
        foreach ($h as $k => $v) {
            $opts['header'][] = "$k: $v";
        }
        $body = file_get_contents("http://127.0.0.1:{$this->port}$path", false, stream_context_create(['http' => $opts]));
        $resp = $http_response_header ?? [];
        preg_match('#\s(\d{3})\s#', $resp[0] ?? '', $m);
        return ['status' => (int) ($m[1] ?? 0), 'headers' => $resp, 'body' => (string) $body];
    }

    private function assertSafe(array $r, string $why): void
    {
        foreach (self::SAFE as $line) {
            $this->assertContains($line, $r['headers'], "$why: $line");
        }
        foreach ($r['headers'] as $line) {
            $this->assertStringStartsNotWith('Set-Cookie', $line, $why);
        }
    }

    private function token(): string
    {
        return Token::mint((string) Config::get('ECHO_HOST'), time());
    }

    public function test_get_serve_with_the_database_down_is_405_not_500(): void
    {
        $this->start('mysql:host=127.0.0.1;port=1;dbname=x');
        $r = $this->send('GET', '/serve');
        $this->assertSame(405, $r['status']);
        $this->assertSafe($r, 'GET /serve');
    }

    public function test_every_refusal_that_needs_no_database_works_with_it_down(): void
    {
        $this->start('mysql:host=127.0.0.1;port=1;dbname=x');
        $cases = [
            'no token' => [403, $this->send('POST', '/serve', ['body' => 'x'], ['Origin' => self::APP])],
            'junk token' => [403, $this->send('POST', '/serve', ['token' => 'junk', 'body' => 'x'], ['Origin' => self::APP])],
            'origin null' => [403, $this->send('POST', '/serve', ['token' => $this->token(), 'body' => 'x'], ['Origin' => 'null'])],
            'no origin' => [403, $this->send('POST', '/serve', ['token' => $this->token(), 'body' => 'x'])],
            'bad header' => [400, $this->send('POST', '/serve', ['token' => $this->token(), 'body' => 'x', 'cors' => ['Set-Cookie' => 'a=b']], ['Origin' => self::APP])],
            'bad type' => [400, $this->send('POST', '/serve', ['token' => $this->token(), 'body' => 'x', 'type' => 'application/pdf'], ['Origin' => self::APP])],
            'other path' => [404, $this->send('POST', '/other', ['token' => $this->token()], ['Origin' => self::APP])],
            'root' => [404, $this->send('GET', '/')],
        ];
        foreach ($cases as $name => [$status, $r]) {
            $this->assertSame($status, $r['status'], $name);
            $this->assertSafe($r, $name);
        }
    }

    public function test_a_good_request_with_the_database_down_is_a_500_that_still_has_the_headers(): void
    {
        $this->start('mysql:host=127.0.0.1;port=1;dbname=x');
        $r = $this->send('POST', '/serve', ['token' => $this->token(), 'body' => '<p>x</p>'], ['Origin' => self::APP]);
        $this->assertSame(500, $r['status']);
        $this->assertSame('Error.', $r['body']);
        $this->assertSafe($r, '500');
    }

    public function test_a_400_then_a_good_request_with_the_same_token(): void
    {
        $this->start($this->sqliteDsn());
        $token = $this->token();
        $h = ['Origin' => self::APP];

        $bad = $this->send('POST', '/serve', ['token' => $token, 'body' => '<p>x</p>', 'cors' => ['Set-Cookie' => 'a=b']], $h);
        $this->assertSame(400, $bad['status']);
        $this->assertSafe($bad, '400');

        $good = $this->send('POST', '/serve', ['token' => $token, 'body' => '<p>x</p>', 'cors' => ['Access-Control-Allow-Origin' => 'https://b.example']], $h);
        $this->assertSame(200, $good['status'], 'the 400 did not use the token up');
        $this->assertSame('<p>x</p>', $good['body']);
        $this->assertContains('Access-Control-Allow-Origin: https://b.example', $good['headers']);
        $this->assertSafe($good, '200');

        $replay = $this->send('POST', '/serve', ['token' => $token, 'body' => '<p>x</p>'], $h);
        $this->assertSame(403, $replay['status']);
        $this->assertSafe($replay, 'replay');
    }

    public function test_front_controller_clears_stray_output_and_never_sets_a_cookie(): void
    {
        $this->start($this->sqliteDsn());
        $r = $this->send('POST', '/serve', ['token' => $this->token(), 'body' => 'plain'], ['Origin' => self::APP, 'Cookie' => 'a=b']);
        $this->assertSame(200, $r['status']);
        $this->assertSame('plain', $r['body']);
        $this->assertSafe($r, 'cookie request');
    }
}
