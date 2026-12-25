<?php
declare(strict_types=1);
namespace App\Accounting;

use PDO;
use RuntimeException;

final class PrivateSnapshot
{
    /** Caller holds BEGIN IMMEDIATE. Read the committed database on a separate connection. */
    public static function create(string $path,string $purpose): array
    {
        $mask=umask(0077);
        try {
            if (!$path || !is_file($path) || !in_array($purpose,['live-reset','supplier-revision'],true)) {
                throw new RuntimeException('Missing database or backup purpose.');
            }
            $home=$_SERVER['HOME'] ?? getenv('HOME');
            $root=dirname(__DIR__,2);
            if (!$home && basename(dirname($root))==='apps') { $home=dirname($root,2); }
            $dir=$_SERVER['ACCOUNTING_BACKUPS'] ?? (getenv('ACCOUNTING_BACKUPS') ?: ($home ? $home.'/accounting-backups' : ''));
            if ($dir==='' || !str_starts_with($dir,'/')) { throw new RuntimeException('Configure an absolute private backup directory.'); }
            if (!is_dir($dir) && !mkdir($dir,0700,true) && !is_dir($dir)) { throw new RuntimeException('Cannot create backup directory.'); }
            $dir=realpath($dir); $public=realpath(dirname(__DIR__,2).'/public');
            if (!$dir || !$public || $dir===$public || str_starts_with($dir,$public.'/')) { throw new RuntimeException('Keep backups outside public/.'); }
            $backup=$dir.'/pre-'.$purpose.'-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(8)).'.sqlite';
            $fp=fopen($backup,'xb'); if (!$fp) { throw new RuntimeException('Cannot reserve backup file.'); } fclose($fp);
            chmod($backup,0600);
            $source=new PDO('sqlite:'.$path,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
            $source->exec('VACUUM INTO '.$source->quote($backup));
            $source=null;
            $copy=new PDO('sqlite:'.$backup,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
            if ($copy->query('PRAGMA integrity_check')->fetchColumn()!=='ok' || $copy->query('PRAGMA foreign_key_check')->fetch()) {
                throw new RuntimeException('Snapshot integrity verification failed.');
            }
            return [$backup,$copy];
        } finally { umask($mask); }
    }
}
