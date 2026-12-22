<?php
declare(strict_types=1);
namespace App\Security;

use PDO;
use RuntimeException;

final class Snapshots
{
    public static function directory(): string
    {
        $root = dirname(__DIR__, 2);
        $path = $_SERVER['ACCOUNTING_BACKUPS'] ?? (getenv('ACCOUNTING_BACKUPS') ?: dirname($root, 2).'/accounting-backups');
        if (!str_starts_with($path, '/') || (!is_dir($path) && !mkdir($path, 0700, true))) {
            throw new RuntimeException('Backup directory unavailable');
        }
        $dir = realpath($path);
        if (!$dir || str_starts_with($dir.'/', $root.'/') || (fileperms($dir) & 0077)) {
            throw new RuntimeException('Use a private directory outside the application with mode 700');
        }
        return $dir;
    }

    public static function verify(string $path, bool $requireBooks = true): void
    {
        if (!is_file($path) || !filesize($path)) {
            throw new RuntimeException('Empty or missing snapshot');
        }
        $copy = new PDO('sqlite:'.$path);
        $copy->exec('PRAGMA query_only=ON');
        if ($copy->query('PRAGMA integrity_check')->fetchColumn() !== 'ok' ||
            $copy->query('PRAGMA foreign_key_check')->fetch()) {
            throw new RuntimeException('SQLite checks failed');
        }
        if ($requireBooks || $copy->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='entries'")->fetchColumn()) {
            $copy->query('SELECT id FROM users LIMIT 1');
            if ($copy->query('SELECT document_id FROM entries GROUP BY document_id HAVING SUM(base_minor) <> 0 LIMIT 1')->fetch()) {
                throw new RuntimeException('Unbalanced documents');
            }
        }
    }

    public static function create(PDO $db, string $kind): string
    {
        if (!preg_match('/^[a-z][a-z0-9-]{0,30}$/D', $kind)) {
            throw new RuntimeException('Invalid snapshot name');
        }
        $dir = self::directory();
        $file = $dir.'/'.$kind.'-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(6)).'.sqlite';
        $tmp = $file.'.part';
        try {
            if (!touch($tmp) || !chmod($tmp,0600)) {
                throw new RuntimeException('Cannot protect snapshot');
            }
            $db->exec('VACUUM INTO '.$db->quote($tmp));
            self::verify($tmp, $kind !== 'pre-office');
            if (!rename($tmp,$file)) {
                throw new RuntimeException('Cannot publish snapshot');
            }
            return $file;
        } finally {
            if (is_file($tmp)) unlink($tmp);
        }
    }

    public static function history(): array
    {
        $files = glob(self::directory().'/*.sqlite');
        if ($files === false) throw new RuntimeException('Cannot read snapshots');
        $dates = [];
        foreach ($files as $file) {
            if (!is_link($file) && is_file($file) && filesize($file)) $dates[basename($file)] = filemtime($file);
        }
        arsort($dates);
        return $dates;
    }

    // Always restore to a disposable private file. The live connection is never used.
    public static function drill(string $prefix = ""): string
    {
        $dir = self::directory();
        $name = null;
        foreach (self::history() as $candidate => $time) {
            if (str_starts_with($candidate, $prefix)) {
                $name = $candidate;
                break;
            }
        }
        if (!$name) throw new RuntimeException('No snapshot');
        $tmp = tempnam($dir, '.drill-');
        if (!$tmp) throw new RuntimeException('No space');
        try {
            if (!copy($dir.'/'.$name, $tmp)) throw new RuntimeException('Copy failed');
            self::verify($tmp);
            if (!file_put_contents($dir.'/.tested', $name, LOCK_EX)) throw new RuntimeException('Cannot record test');
        } finally {
            unlink($tmp);
        }
        return $dir.'/'.$name;
    }
}
