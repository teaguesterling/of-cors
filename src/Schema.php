<?php
declare(strict_types=1);

namespace OfCors;

final class Schema
{
    /** Runs each statement of a .sql file. The files hold no semicolon inside a string. */
    public static function apply(\PDO $pdo, string $file): void
    {
        $sql = (string) file_get_contents($file);
        $sql = preg_replace('/^\s*--.*$/m', '', $sql) ?? '';
        foreach (array_filter(array_map('trim', explode(';', $sql))) as $statement) {
            $pdo->exec($statement);
        }
    }
}
