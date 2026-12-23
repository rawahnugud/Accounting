<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use App\Security\ImportStage;

function verify(bool $ok):void { if (!$ok) { throw new RuntimeException('Security regression failed'); } }
function rejected(callable $operation):void {
    try { $operation(); } catch (DomainException $e) { return; }
    throw new RuntimeException('Unauthorized import stage accepted.');
}

$dir=sys_get_temp_dir().'/accounting-security-'.bin2hex(random_bytes(8));
try {
    $stage=new ImportStage($dir);
    $files=[['accounts.csv',"type,name,currency\ncustomer,Example,USD"]];
    $token=$stage->save($files,1,11,'customer','history');
    $path=$dir.'/'.$token.'.json';
    verify((fileperms($path)&0777)===0600);
    $called=false;
    $read=static function($data) use (&$called,$files):array { $called=true; verify($data['files']===$files); return ['ok'=>true]; };
    rejected(fn()=>$stage->consume($token,2,11,$read));
    rejected(fn()=>$stage->consume($token,1,12,$read));
    rejected(fn()=>$stage->consume('../not-a-token',1,11,$read));
    verify(!$called && is_file($path));
    verify($stage->consume($token,1,11,static fn()=>['ok'=>false])===['ok'=>false]);
    verify(is_file($path));
    verify($stage->consume($token,1,11,$read)===['ok'=>true] && $called && !is_file($path));
    rejected(fn()=>$stage->consume($token,1,11,$read));
    $expired=$stage->save($files,1,11,'customer','history');
    touch($dir.'/'.$expired.'.json',time()-3700);
    rejected(fn()=>$stage->consume($expired,1,11,$read));
    $fresh=$stage->save($files,1,11,'customer','history');
    verify(!is_file($dir.'/'.$expired.'.json'));
    echo "PASS private import staging, owner/branch isolation, retry, replay, expiry, cleanup and restricted permissions\n";
} finally {
    foreach (glob($dir.'/*.json') ?: [] as $path) { unlink($path); }
    if (is_dir($dir)) { rmdir($dir); }
}

$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
foreach (glob(dirname(__DIR__).'/database/*.sql') as $file) { $db->exec(file_get_contents($file)); }
$db->exec("INSERT INTO users(id,name,email,password) VALUES(1,'One','one@example.test','before'),(2,'Two','two@example.test','before');
INSERT INTO password_reset_tokens VALUES('one@example.test','hash-one',CURRENT_TIMESTAMP),('two@example.test','hash-two',CURRENT_TIMESTAMP)");
$db->exec("UPDATE users SET password='after' WHERE id=1");
verify((int)$db->query("SELECT COUNT(*) FROM password_reset_tokens WHERE email='one@example.test'")->fetchColumn()===0);
verify((int)$db->query("SELECT COUNT(*) FROM password_reset_tokens WHERE email='two@example.test'")->fetchColumn()===1);
echo "PASS any password change revokes only that user's reset tokens\n";

$db->exec("INSERT INTO companies VALUES (1,'Test','USD'); INSERT INTO branches VALUES (1,1,'Test');
INSERT INTO branch_staff(company_id,branch_id,user_id,role) VALUES (1,1,1,'cashier');
INSERT INTO parties VALUES (1,1,'customer','Test customer','USD','');
INSERT INTO approval_limits VALUES (1,100)");
$book=new App\Accounting\Books($db,1,1);
$form=['kind'=>'sale','request_key'=>(string)Symfony\Component\Uid\Uuid::v4(),'reference'=>'SEC','day'=>'2026-01-05','currency'=>'USD','customer'=>1,'amount'=>'2','passenger'=>'Test passenger'];
$book->transact($form,true);
rejected(fn()=>$book->transact($form,false,true));
verify((int)$db->query('SELECT COUNT(*) FROM documents')->fetchColumn()===0);
$db->exec('BEGIN IMMEDIATE');
$book->transactWithinTransaction($form);
$db->exec('ROLLBACK');
verify((int)$db->query('SELECT COUNT(*) FROM documents')->fetchColumn()===0);
echo "PASS approval threshold under lock and caller-owned rollback\n";
