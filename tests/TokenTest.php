<?php
declare(strict_types=1);

namespace OfCors\Tests;

use OfCors\Config;
use OfCors\MemoryNonceStore;
use OfCors\Token;
use PHPUnit\Framework\TestCase;

final class TokenTest extends TestCase
{
    private const ECHO = 'echo.example';
    private string $cfg = '';

    protected function setUp(): void
    {
        // Each test makes its own secret. No real secret is in the repo.
        $this->cfg = tempnam(sys_get_temp_dir(), 'ofc');
        file_put_contents($this->cfg, "<?php return ['TOKEN_SECRET' => '" . bin2hex(random_bytes(16)) . "'];");
        Config::load($this->cfg);
        Token::useStore(new MemoryNonceStore());
    }

    protected function tearDown(): void
    {
        @unlink($this->cfg);
        Config::reset();
    }

    public function test_valid_once(): void
    {
        $t = Token::mint(self::ECHO, 1000);
        $this->assertTrue(Token::verify($t, self::ECHO, 1000));
    }

    public function test_second_use_refused(): void
    {
        $t = Token::mint(self::ECHO, 1000);
        $this->assertTrue(Token::verify($t, self::ECHO, 1001));
        $this->assertFalse(Token::verify($t, self::ECHO, 1002));
    }

    public function test_expired_at_61_seconds(): void
    {
        $t = Token::mint(self::ECHO, 1000);
        $this->assertFalse(Token::verify($t, self::ECHO, 1061));
    }

    public function test_valid_at_59_seconds(): void
    {
        $t = Token::mint(self::ECHO, 1000);
        $this->assertTrue(Token::verify($t, self::ECHO, 1059));
    }

    public function test_valid_at_exactly_60_seconds_refused_at_61_only(): void
    {
        $t = Token::mint(self::ECHO, 1000);
        $this->assertTrue(Token::verify($t, self::ECHO, 1060));
    }

    public function test_token_from_the_future_refused(): void
    {
        $t = Token::mint(self::ECHO, 1000);
        $this->assertFalse(Token::verify($t, self::ECHO, 999));
    }

    public function test_other_echo_host_refused(): void
    {
        $t = Token::mint(self::ECHO, 1000);
        $this->assertFalse(Token::verify($t, 'other.example', 1000));
        // a refused host does not burn the nonce
        $this->assertTrue(Token::verify($t, self::ECHO, 1000));
    }

    public function test_tampered_signature_refused_and_does_not_burn_the_nonce(): void
    {
        $t = Token::mint(self::ECHO, 1000);
        // Change the FIRST character of the signature. The last base64 character of a 32-byte value
        // carries two unused bits, so changing only those leaves the same bytes (a 1-in-16 flake).
        [$payload, $sig] = explode('.', $t, 2);
        $sig[0] = $sig[0] === 'A' ? 'B' : 'A';
        $bad = $payload . '.' . $sig;
        $this->assertFalse(Token::verify($bad, self::ECHO, 1000));
        $this->assertTrue(Token::verify($t, self::ECHO, 1000));
    }

    public function test_tampered_payload_refused(): void
    {
        $t = Token::mint(self::ECHO, 1000);
        [$payload, $sig] = explode('.', $t, 2);
        $forged = rtrim(strtr(base64_encode(str_replace('1000', '9999', (string) base64_decode(strtr($payload, '-_', '+/')))), '+/', '-_'), '=');
        $this->assertFalse(Token::verify($forged . '.' . $sig, self::ECHO, 1000));
    }

    public function test_garbage_refused(): void
    {
        foreach (['', '.', 'a.b', 'nodot', str_repeat('a', 5000), "a.b\0"] as $g) {
            $this->assertFalse(Token::verify($g, self::ECHO, 1000), $g);
        }
    }

    public function test_token_signed_with_another_secret_refused(): void
    {
        $t = Token::mint(self::ECHO, 1000);
        file_put_contents($this->cfg, "<?php return ['TOKEN_SECRET' => '" . bin2hex(random_bytes(16)) . "'];");
        Config::load($this->cfg);
        $this->assertFalse(Token::verify($t, self::ECHO, 1000));
    }

    public function test_two_tokens_have_different_nonces(): void
    {
        $this->assertNotSame(Token::mint(self::ECHO, 1000), Token::mint(self::ECHO, 1000));
    }

    public function test_a_31_byte_secret_is_an_error(): void
    {
        file_put_contents($this->cfg, "<?php return ['TOKEN_SECRET' => '" . str_repeat('a', 31) . "'];");
        Config::load($this->cfg);
        $this->expectException(\RuntimeException::class);
        Token::mint(self::ECHO, 1000);
    }

    public function test_no_secret_is_an_error_not_a_weak_token(): void
    {
        file_put_contents($this->cfg, "<?php return [];");
        Config::load($this->cfg);
        $this->expectException(\RuntimeException::class);
        Token::mint(self::ECHO, 1000);
    }

    public function test_check_does_not_use_the_token_up(): void
    {
        $t = Token::mint(self::ECHO, 1000);
        $this->assertNotNull(Token::check($t, self::ECHO, 1000));
        $this->assertNotNull(Token::check($t, self::ECHO, 1001), 'still valid after a check');
        $this->assertTrue(Token::verify($t, self::ECHO, 1002));
        $this->assertFalse(Token::verify($t, self::ECHO, 1003));
    }

    public function test_check_refuses_what_verify_refuses(): void
    {
        $t = Token::mint(self::ECHO, 1000);
        $this->assertNull(Token::check($t, 'other.example', 1000));
        $this->assertNull(Token::check($t, self::ECHO, 1061));
        $this->assertNull(Token::check('junk', self::ECHO, 1000));
    }

    public function test_check_never_touches_the_store(): void
    {
        $t = Token::mint(self::ECHO, 1000);
        Token::useStore(new class implements \OfCors\NonceStore {
            public function consume(string $nonce, int $expires): bool { throw new \RuntimeException('database down'); }
        });
        $this->assertNotNull(Token::check($t, self::ECHO, 1000));
        $this->assertNull(Token::check('junk', self::ECHO, 1000));
    }
}

