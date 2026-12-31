<?php
declare(strict_types=1);

namespace OfCors\Tests;

use PHPUnit\Framework\TestCase;

/**
 * The repo is public. No tracked or new file may carry an internal address,
 * session link or private name.
 *
 * Generic patterns live here and always run. Private names do NOT live in the
 * repo: set OF_CORS_PRIVATE_WORDS to a file outside the repo, one word per line,
 * to run the private part. Without it that part is skipped, and says so.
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
     * @param list<string> $words
     * @return list<string> hits as "file: what"
     */
    private function scan(string $root, array $files, array $words): array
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
            foreach (self::GENERIC as $label => $re) {
                if (preg_match($re, $text)) {
                    $hits[] = "$rel: $label";
                }
            }
            if (preg_match_all(self::IPV4, $text, $m)) {
                foreach ($m[0] as $ip) {
                    if ($ip !== '127.0.0.1') {
                        $hits[] = "$rel: address $ip";
                    }
                }
            }
            foreach ($words as $w) {
                if (stripos($text, $w) !== false) {
                    $hits[] = "$rel: private word";
                }
            }
        }
        $this->assertGreaterThan(0, $scanned, 'scanned no files');
        return $hits;
    }

    /** @return list<string> */
    private function readWords(string $file): array
    {
        $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        return array_values(array_filter(array_map('trim', $lines), fn ($l) => $l !== '' && $l[0] !== '#'));
    }

    public function test_no_internal_strings(): void
    {
        $root = dirname(__DIR__);
        $this->assertSame([], $this->scan($root, $this->files($root), []));
    }

    public function test_no_private_words(): void
    {
        $file = getenv('OF_CORS_PRIVATE_WORDS');
        if ($file === false || $file === '' || !is_file($file)) {
            $this->markTestSkipped('OF_CORS_PRIVATE_WORDS is not set to an existing file: the private-word part did NOT run.');
        }
        $words = $this->readWords($file);
        $this->assertNotEmpty($words, 'the private word file is empty: the part would pass on nothing');
        $root = dirname(__DIR__);
        $this->assertSame([], $this->scan($root, $this->files($root), $words));
    }

    public function test_scan_catches_a_planted_word_and_address(): void
    {
        $dir = sys_get_temp_dir() . '/ofc-plant-' . bin2hex(random_bytes(4));
        mkdir($dir);
        $throwaway = 'zq' . bin2hex(random_bytes(4));
        $wordFile = "$dir/words.txt";
        file_put_contents($wordFile, "$throwaway\n");
        file_put_contents("$dir/a.md", "host $throwaway here\n");
        // Built at run time so this file does not trip its own scan.
        $v4 = implode('.', [10, 1, 2, 3]);
        $v6 = implode(':', ['fe80', 0, 0, 0, 1, 2, 3, 4]);
        $home = '/' . 'home' . '/someone/x';
        file_put_contents("$dir/b.md", "at $v4 and $v6 and $home\n");
        file_put_contents("$dir/c.md", "clean text 127.0.0.1\n");

        $hits = $this->scan($dir, ['a.md', 'b.md', 'c.md'], $this->readWords($wordFile));

        $this->assertContains('a.md: private word', $hits);
        $this->assertContains('b.md: address ' . $v4, $hits);
        $this->assertContains('b.md: IPv6 address', $hits);
        $this->assertContains('b.md: home path', $hits);
        $this->assertNotContains('c.md: private word', $hits);
        $this->assertCount(4, $hits);
    }
}
