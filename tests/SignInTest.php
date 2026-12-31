<?php
declare(strict_types=1);

namespace OfCors\Tests;

use OfCors\App\SignIn;
use OfCors\Config;
use PHPUnit\Framework\TestCase;

final class SignInTest extends TestCase
{
    private string $cfg = '';

    protected function setUp(): void
    {
        $this->cfg = tempnam(sys_get_temp_dir(), 'ofc');
        file_put_contents($this->cfg, "<?php return ['TOKEN_SECRET' => '" . bin2hex(random_bytes(16)) . "'];");
        Config::load($this->cfg);
    }

    protected function tearDown(): void
    {
        @unlink($this->cfg);
        Config::reset();
    }

    private function value(string $setCookie): string
    {
        preg_match('/^__Host-of-cors=([^;]+);/', $setCookie, $m);
        return $m[1] ?? '';
    }

    public function test_cookie_has_the_host_prefix_and_every_required_attribute(): void
    {
        $c = SignIn::cookie('alice', 1000);
        $this->assertStringStartsWith('__Host-of-cors=', $c);
        $this->assertStringContainsString('; Secure', $c);
        $this->assertStringContainsString('; HttpOnly', $c);
        $this->assertStringContainsString('; Path=/', $c);
        $this->assertStringContainsString('; SameSite=Lax', $c);
        $this->assertStringNotContainsString('Domain', $c, '__Host- forbids a Domain attribute');
    }

    public function test_round_trip_and_expiry(): void
    {
        $v = $this->value(SignIn::cookie('alice', 1000));
        $this->assertSame('alice', SignIn::account('__Host-of-cors=' . $v, 1000));
        $this->assertSame('alice', SignIn::account('a=b; __Host-of-cors=' . $v . '; c=d', 1000 + SignIn::LIFETIME));
        $this->assertNull(SignIn::account('__Host-of-cors=' . $v, 1000 + SignIn::LIFETIME + 1));
        $this->assertNull(SignIn::account('__Host-of-cors=' . $v, 999), 'issued in the future');
    }

    public function test_tampered_or_foreign_values_are_refused(): void
    {
        $v = $this->value(SignIn::cookie('alice', 1000));
        [$payload, $sig] = explode('.', $v, 2);
        $sig[0] = $sig[0] === 'A' ? 'B' : 'A';
        $this->assertNull(SignIn::account('__Host-of-cors=' . $payload . '.' . $sig, 1000));
        $forged = rtrim(strtr(base64_encode('v1|mallory|9999999999'), '+/', '-_'), '=');
        $this->assertNull(SignIn::account('__Host-of-cors=' . $forged . '.' . $sig, 1000));
        foreach (['', 'x', '.', 'a.b', str_repeat('a', 3000), 'of-cors=' . $v] as $junk) {
            $this->assertNull(SignIn::account($junk, 1000), $junk);
        }
        $this->assertNull(SignIn::account('of-cors=' . $v, 1000), 'a cookie without the prefix is not read');
    }

    public function test_a_session_is_not_a_token(): void
    {
        $v = $this->value(SignIn::cookie('alice', 1000));
        $this->assertFalse(\OfCors\Token::verify($v, 'of-cors-echo.koowee.org', 1000));
    }

    public function test_account_names_are_limited(): void
    {
        foreach (['', "a|b", "a\nb", str_repeat('a', 129)] as $bad) {
            try {
                SignIn::cookie($bad, 1000);
                $this->fail('accepted ' . json_encode($bad));
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
