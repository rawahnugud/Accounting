<?php
declare(strict_types=1);

if (PHP_SAPI!=='cli') { http_response_code(404); exit(1); }
require dirname(__DIR__).'/bootstrap/runtime.php';

use App\Accounting\ImportedRateCorrection;
use App\Database;

try {
    $o=getopt('', ['branch:','actor:','rates:','apply:']);
    if (!isset($o['branch'],$o['actor'],$o['rates']) || !ctype_digit((string)$o['branch'])) {
        throw new RuntimeException('Usage: php scripts/correct-import-rates.php --branch=ID --actor=ADMIN_EMAIL --rates=PRIVATE_CSV [--apply=PREVIEW_DIGEST]');
    }
    $db=Database::open();
    $q=$db->prepare('SELECT id FROM users WHERE email=? AND is_admin=1'); $q->execute([$o['actor']]);
    $actor=(int)$q->fetchColumn(); $q->closeCursor();
    if (!$actor) { throw new RuntimeException('Administrator email required.'); }
    $f=fopen($o['rates'],'r');
    if (!$f || fgetcsv($f,0,',','"','')!==['day','currency','old_rate','new_rate','evidence']) { throw new RuntimeException('Expected CSV header: day,currency,old_rate,new_rate,evidence'); }
    $rules=[];
    while (($r=fgetcsv($f,0,',','"',''))!==false) {
        if ($r===[null]) { continue; }
        if (count($r)!==5) { throw new RuntimeException('Invalid rate CSV row.'); }
        $rules[]=array_map('trim',$r);
    }
    fclose($f);
    $repair=new ImportedRateCorrection($db,(int)$o['branch'],$actor);
    if (!isset($o['apply'])) {
        $db->exec('BEGIN');
        try { $review=$repair->inspect($rules); } finally { $db->exec('ROLLBACK'); }
        $totals=[];
        foreach ($review['plan'] as $p) {
            $c=$p['doc']['currency'];
            $totals[$c] ??= ['count'=>0,'old'=>0,'new'=>0];
            $totals[$c]['count']++; $totals[$c]['old']+=$p['old_base']; $totals[$c]['new']+=$p['new_base'];
        }
        echo "DRY RUN ONLY. Native balances will remain unchanged.\n";
        foreach ($totals as $c=>$t) {
            echo "$c: {$t['count']} selected documents; signed account-side reporting minor units {$t['old']} -> {$t['new']} {$review['base']} (minor units).\n";
        }
        foreach ($review['unmapped'] as $id=>$c) { echo "REVIEW D-$id ($c): no active import batch; untouched.\n"; }
        foreach ($review['blocked'] as $id=>$why) { echo "BLOCKED D-$id: $why\n"; }
        echo count($review['plan'])." selected; ".count($review['blocked'])." blocked; ".array_sum($review['unapproved'])." other imported foreign postings not selected.\n";
        echo "Preview digest: ".$review['digest']."\n";
        exit($review['blocked']?1:0);
    }
    $result=$repair->apply($rules,(string)$o['apply'],function():string {
        $mask=umask(0077);
        try {
            $home=$_SERVER['HOME'] ?? getenv('HOME');
            $root=dirname(__DIR__);
            $dir=basename($root)==='accounting-sandbox'?$root.'/sandbox-backups':(getenv('ACCOUNTING_BACKUPS') ?: ($home ? $home.'/accounting-backups' : ''));
            if (!$dir || !str_starts_with($dir,'/')) { throw new RuntimeException('Configure a private absolute backup directory.'); }
            if (!is_dir($dir) && !mkdir($dir,0700,true) && !is_dir($dir)) { throw new RuntimeException('Cannot create private backup directory.'); }
            $dir=realpath($dir); $public=realpath(dirname(__DIR__).'/public');
            if (!$dir || !$public || $dir===$public || str_starts_with($dir,$public.'/')) { throw new RuntimeException('Backup must be outside public/.'); }
            $file=$dir.'/pre-import-rate-correction-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(8)).'.sqlite';
            $source=Database::open(); $source->exec('VACUUM INTO '.$source->quote($file)); $source=null;
            chmod($file,0600);
            $copy=new PDO('sqlite:'.$file,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
            if ($copy->query('PRAGMA integrity_check')->fetchColumn()!=='ok' || $copy->query('PRAGMA foreign_key_check')->fetch()) {
                throw new RuntimeException('Backup integrity check failed.');
            }
            return $file;
        } finally { umask($mask); }
    });
    echo "Corrected ".$result['count']." documents. Native movements and balanced journals verified.\n";
    if ($result['backup']) { echo "Verified private backup: ".$result['backup']."\n"; }
} catch (Throwable $e) {
    fwrite(STDERR,"Correction aborted: ".$e->getMessage()."\n"); exit(1);
}
