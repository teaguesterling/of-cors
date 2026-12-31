<?php
declare(strict_types=1);

namespace OfCors\Tests;

use PHPUnit\Framework\TestCase;

/**
 * The repo is public. No tracked or new file, and no commit message, may carry
 * an internal address, session link or private name.
 *
 * Generic patterns live here and always run. Private names do NOT live in the
 * repo: set OF_CORS_PRIVATE_WORDS to a file outside the repo, one word per line,
 * to run the private part. Unset: that part is skipped, and says so. Set to a
 * path that does not exist: it FAILS.
 */
final class PublicSafeTest extends TestCase
{
    /** @var array<string,string> label => regex */
    private const GENERIC = [
        'session link' => '#claude\.ai/code#',
        'session id' => '#\bsession_[0-9A-Za-z]#',
        'session trailer' => '#Claude-Sess[i]on#i',
        'home path' => '#/home/[A-Za-z0-9._-]+#',
        'workspace path' => '#/srv/logic[a]l#',
        'screen file name' => '#-screen-\d{4}-\d{2}-\d{2}#',
        'IPv6 address' => '#(?<![0-9A-Za-z:])(?:[0-9A-Fa-f]{1,4}:){3,7}[0-9A-Fa-f]{1,4}(?![0-9A-Za-z:])#',
    ];
    private const IPV4 = '/\b\d{1,3}(?:\.\d{1,3}){3}\b/';
    /** Compressed IPv6 forms, with the :: in the middle, at the end or at the start. Filtered further in scanText(). */
    private const IPV6_COMPRESSED = '#(?<![0-9A-Za-z:])(?:(?:[0-9A-Fa-f]{1,4}:){1,7}:(?:[0-9A-Fa-f]{1,4}(?::[0-9A-Fa-f]{1,4}){0,6})?|:(?::[0-9A-Fa-f]{1,4}){1,7})(?![0-9A-Za-z:])#';

    /** @return list<string> hits, each "<label>: <what>" */
    private function scanText(string $label, string $text, array $words): array
    {
        $hits = [];
        foreach (self::GENERIC as $what => $re) {
            if (preg_match($re, $text)) {
                $hits[] = "$label: $what";
            }
        }
        if (preg_match_all(self::IPV4, $text, $m)) {
            foreach ($m[0] as $ip) {
                if ($ip !== '127.0.0.1') {
                    $hits[] = "$label: address $ip";
                }
            }
        }
        if (preg_match_all(self::IPV6_COMPRESSED, $text, $m)) {
            foreach ($m[0] as $ip) {
                // Needs a digit, so a PHP call such as Dec::add is not an address. ::1 is loopback.
                if ($ip !== '::1' && preg_match('/[0-9]/', $ip)) {
                    $hits[] = "$label: IPv6 address (compressed)";
                }
            }
        }
        foreach ($words as $w) {
            if (stripos($text, $w) !== false) {
                $hits[] = "$label: private word";
            }
        }
        return $hits;
    }

    /** @return list<string> */
    private function files(string $root): array
    {
        $cmd = 'git -C ' . escapeshellarg($root) . ' ls-files --cached --others --exclude-standard -z 2>&1';
        $files = array_values(array_filter(explode("\0", (string) shell_exec($cmd))));
        $this->assertNotEmpty($files, 'git ls-files returned nothing');
        return $files;
    }

    /**
     * @param list<string> $files
     * @return list<string>
     */
    private function scanFiles(string $root, array $files, array $words): array
    {
        $hits = [];
        $scanned = 0;
        foreach ($files as $rel) {
            $path = $root . '/' . $rel;
            if (!is_file($path)) {
                continue;
            }
            $text = (string) file_get_contents($path);
            if (str_contains($text, "\0")) {
                continue; // binary
            }
            $scanned++;
            array_push($hits, ...$this->scanText($rel, $text, $words));
        }
        $this->assertGreaterThan(0, $scanned, 'scanned no files');
        return $hits;
    }

    /** @return list<string> */
    private function scanCommitMessages(string $root, array $words): array
    {
        $out = (string) shell_exec('git -C ' . escapeshellarg($root) . ' log --format=%H%x1f%B%x1e 2>&1');
        $records = array_values(array_filter(explode("\x1e", $out), fn ($r) => trim($r) !== ''));
        $this->assertNotEmpty($records, 'git log returned no commits: ' . substr($out, 0, 200));
        $hits = [];
        foreach ($records as $r) {
            [$sha, $msg] = array_pad(explode("\x1f", $r, 2), 2, '');
            array_push($hits, ...$this->scanText('commit ' . substr(trim($sha), 0, 7), $msg, $words));
        }
        return $hits;
    }

    /** @return list<string> */
    private function readWords(string $file): array
    {
        $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        return array_values(array_filter(array_map('trim', $lines), fn ($l) => $l !== '' && $l[0] !== '#'));
    }

    /**
     * null when the variable is unset or empty (skip). A set path that is not a file is an error.
     */
    private function wordsFile(string|false $env): ?string
    {
        if ($env === false || $env === '') {
            return null;
        }
        if (!is_file($env)) {
            throw new \RuntimeException('OF_CORS_PRIVATE_WORDS is set but is not a file: the private-word part cannot run');
        }
        return $env;
    }

    public function test_no_internal_strings(): void
    {
        $root = dirname(__DIR__);
        $this->assertSame([], $this->scanFiles($root, $this->files($root), []));
    }

    public function test_commit_messages_have_no_internal_strings(): void
    {
        $this->assertSame([], $this->scanCommitMessages(dirname(__DIR__), []));
    }

    public function test_no_private_words(): void
    {
        $file = $this->wordsFile(getenv('OF_CORS_PRIVATE_WORDS'));
        if ($file === null) {
            $this->markTestSkipped('OF_CORS_PRIVATE_WORDS is not set: the private-word part did NOT run.');
        }
        $words = $this->readWords($file);
        $this->assertNotEmpty($words, 'the private word file is empty: the part would pass on nothing');
        $root = dirname(__DIR__);
        $this->assertSame([], $this->scanFiles($root, $this->files($root), $words));
        $this->assertSame([], $this->scanCommitMessages($root, $words));
    }

    public function test_a_set_but_missing_words_file_fails(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->wordsFile('/nonexistent/' . bin2hex(random_bytes(4)));
    }

    public function test_an_unset_or_empty_words_variable_means_skip(): void
    {
        $this->assertNull($this->wordsFile(false));
        $this->assertNull($this->wordsFile(''));
    }

    public function test_scan_catches_a_planted_word_and_each_generic_pattern(): void
    {
        $dir = sys_get_temp_dir() . '/ofc-plant-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $throwaway = 'zq' . bin2hex(random_bytes(4));
        $wordFile = "$dir/words.txt";
        file_put_contents($wordFile, "$throwaway\n");

        // Built at run time so this file does not trip its own scan.
        $bad = [
            'private word' => "host $throwaway here",
            'address ' . implode('.', [10, 1, 2, 3]) => 'at ' . implode('.', [10, 1, 2, 3]),
            'IPv6 address' => 'at ' . implode(':', ['fe80', 0, 0, 0, 1, 2, 3, 4]),
            'IPv6 address (compressed)' => 'at ' . implode('::', ['fe80', '1:2']),
            'IPv6 address (compressed) b' => 'at ' . implode('::', ['2001:db8', '1']),
            'IPv6 address (compressed) c' => 'at ' . implode('::', ['1', '']),
            'IPv6 address (compressed) d' => 'at ' . '::' . '1:2',
            'home path' => 'in ' . '/' . 'home' . '/someone/x',
            'workspace path' => 'in ' . '/srv' . '/logical/x',
            'session link' => 'see claude' . '.ai/' . 'code/abc',
            'session id' => 'id ' . 'session' . '_01ABC',
            'session trailer' => 'Claude-' . 'Session: x',
            'screen file name' => 'file a-' . 'screen' . '-2026-12-31.md',
        ];
        $words = $this->readWords($wordFile);
        foreach ($bad as $expect => $text) {
            $expect = preg_replace('/ [bcd]$/', '', $expect);
            $hits = $this->scanText('t', $text, $words);
            $this->assertContains("t: $expect", $hits, "not caught: $expect");
        }

        $clean = [
            'loopback v4' => 'bind 127.0.0.1 only',
            'loopback v6' => 'bind ' . '::' . '1 only',
            'static call' => 'Config' . '::get() and self' . '::DEFAULTS and Dec' . '::add()',
            'version' => 'php 8.5.14 and 1.2.3',
            'plain prose' => 'a LAN device with an API',
        ];
        foreach ($clean as $name => $text) {
            $this->assertSame([], $this->scanText('t', $text, $words), "false positive: $name");
        }
    }

    public function test_commit_message_scan_catches_a_planted_trailer(): void
    {
        $dir = sys_get_temp_dir() . '/ofc-git-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $run = fn (string $c) => shell_exec("cd " . escapeshellarg($dir) . " && $c 2>&1");
        $run('git init -q . && git -c user.name=t -c user.email=t@example.invalid commit -q --allow-empty -m ' . escapeshellarg("ok\n\nClaude-" . 'Session: abc'));
        $hits = $this->scanCommitMessages($dir, []);
        $this->assertCount(1, $hits);
        $this->assertStringContainsString('session trailer', $hits[0]);
    }
}
