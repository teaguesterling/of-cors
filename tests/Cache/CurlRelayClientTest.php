<?php
declare(strict_types=1);

namespace OfCors\Tests\Cache;

use OfCors\Cache\CurlRelayClient;
use PHPUnit\Framework\TestCase;

final class CurlRelayClientTest extends TestCase
{
    /** @return iterable<string,array{string}> */
    public static function badUrls(): iterable
    {
        foreach (['http://127.0.0.1.evil.example', 'http://127.0.0.1.evil.example:80/x', 'http://127.0.0.1@evil.example/', 'http://127.0.0.1:80@evil.example/',
                  'http://127.0.0.1:99999', 'http://localhost', 'http://relay.example', 'ftp://relay.example', 'https://', 'https:///x', 'relay.example',
                  'https:// relay.example', "https://relay.example\n", "https://relay.example/\tx", 'https://relay.example/ x', 'https://relay.example/#frag', 'https://relay.example/base?x=1', 'https://relay.example?x=1'] as $u) {
            yield $u => [$u];
        }
    }

    /** @dataProvider badUrls */
    #[\PHPUnit\Framework\Attributes\DataProvider('badUrls')]
    public function test_the_relay_url_must_be_https_or_the_loopback_address_itself(string $url): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new CurlRelayClient($url, 't');
    }

    public function test_accepted_urls(): void
    {
        foreach (['https://relay.example', 'https://relay.example:8443/base', 'http://127.0.0.1', 'http://127.0.0.1:8080', 'http://127.0.0.1:8080/base'] as $u) {
            $this->assertInstanceOf(CurlRelayClient::class, new CurlRelayClient($u, 't'), $u);
        }
    }

    public function test_a_real_request_raises_no_deprecation(): void
    {
        // curl_close() is deprecated since PHP 8.5. PHPUnit counts a deprecation without failing, so catch it here.
        $raised = [];
        set_error_handler(function (int $no, string $msg) use (&$raised): bool { $raised[] = $msg; return true; }, E_DEPRECATED | E_USER_DEPRECATED | E_WARNING | E_NOTICE);
        $port = random_int(20000, 40000);
        $router = sys_get_temp_dir() . '/ofc-relay-' . bin2hex(random_bytes(4)) . '.php';
        file_put_contents($router, '<?php header("Content-Type: application/json"); echo json_encode(["ok" => true]);');
        $proc = proc_open(['php', '-S', "127.0.0.1:$port", $router], [1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        $this->assertIsResource($proc);
        try {
            $client = new CurlRelayClient("http://127.0.0.1:$port", 't');
            $r = ['status' => 0, 'json' => null];
            for ($i = 0; $i < 50 && $r['status'] === 0; $i++) {
                usleep(100000);
                $r = $client->request('GET', '/x');
            }
            $this->assertSame(200, $r['status']);
            $this->assertSame(['ok' => true], $r['json']);
            $this->assertSame([], $raised, 'the client raised a deprecation or warning');
        } finally {
            restore_error_handler();
            proc_terminate($proc);
            proc_close($proc);
            @unlink($router);
        }
    }
}
