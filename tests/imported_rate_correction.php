<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';

use App\Accounting\Books;
use App\Accounting\ImportedRateCorrection;
use App\Accounting\Migration;
use Symfony\Component\Uid\Uuid;

function same($actual,$want): void { if ($actual!==$want) { throw new RuntimeException(json_encode([$actual,$want])); } }
function fails(callable $f): void { try { $f(); } catch (DomainException) { return; } throw new RuntimeException('Expected rejection'); }
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION,PDO::ATTR_DEFAULT_FETCH_MODE=>PDO::FETCH_ASSOC]);
$db->exec('PRAGMA foreign_keys=ON');
foreach (glob(dirname(__DIR__).'/database/*.sql') as $f) { $db->exec(file_get_contents($f)); }
$db->exec("INSERT INTO users(id,name,email,password,is_admin) VALUES(1,'Admin','admin@example.invalid','unused',1),(2,'Staff','staff@example.invalid','unused',0);
INSERT INTO companies VALUES(1,'Test','USD'); INSERT INTO branches VALUES(1,1,'Sudan');
INSERT INTO rates VALUES(1,'AED','2026-01-01','3400'),(1,'SDG','2026-01-01','1'),(1,'AED','2026-12-24','3.6725');
INSERT INTO cash_accounts VALUES(1,1,1,'AED safe','safe','AED'),(2,1,1,'SDG bank','bank','SDG');
INSERT INTO parties VALUES(1,1,'supplier','AED supplier','AED','');");
$book=new Books($db,1,1);
$post=fn($data)=>$book->transact($data+['day'=>'2026-05-10','request_key'=>(string)Uuid::v4(),'reference'=>'Old #1'])['id'];
$a=$post(['kind'=>'opening','cash'=>'1','currency'=>'AED','amount'=>'3672.50']);
$b=$post(['kind'=>'opening','cash'=>'1','currency'=>'AED','side'=>'credit','amount'=>'100.01']);
$c=$post(['kind'=>'opening_party','supplier'=>'1','currency'=>'AED','side'=>'credit','amount'=>'734.50']);
$d=$post(['kind'=>'opening','cash'=>'2','currency'=>'SDG','amount'=>'13100']);
$db->prepare("INSERT INTO imports(branch_id,user_id,name,documents) VALUES(1,1,'synthetic',?)")->execute([json_encode([$a,$b,$c,$d])]);
$rules=[['*','AED','3400','3.6725','Approved official USD/AED rate']];
$repair=new ImportedRateCorrection($db,1,1);
$review=$repair->inspect($rules);
same(count($review['plan']),3); same(array_sum($review['unapproved']),1); same($review['blocked'],[]);
same($review['plan'][$a]['new_base'],100000); same($review['plan'][$b]['new_base'],-2723); same($review['plan'][$c]['new_base'],-20000);
same((int)$db->query('SELECT count(*) FROM documents')->fetchColumn(),4);
fails(fn()=>$repair->apply($rules,'stale',fn()=>throw new RuntimeException('Backup should not run')));
fails(fn()=>(new ImportedRateCorrection($db,1,2))->inspect($rules));
fails(fn()=>$repair->inspect([['*','SDG','1','13100','Not approved for past dates']]));
$before=$db->query('SELECT account,currency,sum(native_minor) FROM ledger GROUP BY account,currency ORDER BY account,currency')->fetchAll();
$result=$repair->apply($rules,$review['digest'],fn()=>'verified test snapshot');
same($result['count'],3);
same($db->query('SELECT account,currency,sum(native_minor) FROM ledger GROUP BY account,currency ORDER BY account,currency')->fetchAll(),$before);
same((int)$db->query("SELECT sum(base_minor) FROM ledger WHERE account='cash:1'")->fetchColumn(),97277);
same((int)$db->query("SELECT sum(base_minor) FROM ledger WHERE account='cash:2'")->fetchColumn(),1310000);
same((int)$db->query("SELECT count(*) FROM audit_events WHERE action='Correct import rate'")->fetchColumn(),3);
same(count($repair->inspect($rules)['plan']),0);
same((int)$db->query('SELECT count(*) FROM documents WHERE reversal_of IS NOT NULL')->fetchColumn(),3);
$new=json_decode($db->query('SELECT documents FROM imports')->fetchColumn(),true);
same($new[3],$d); same(count(array_intersect([$a,$b,$c],$new)),0);
same((new Migration($db,1,1))->undo(1),4);
same((int)$db->query("SELECT count(*) FROM (SELECT account,currency FROM ledger GROUP BY account,currency HAVING sum(native_minor)<>0 OR sum(base_minor)<>0)")->fetchColumn(),0);
echo "PASS exact correction, signs, native preservation, audited reversals, import cancellation, idempotency and authorization\n";

// A closed period must not be rewritten, even with an approved historical rate.
$e=$post(['kind'=>'opening','cash'=>'1','currency'=>'AED','amount'=>'3672.50']);
$db->prepare("INSERT INTO imports(branch_id,user_id,name,documents) VALUES(1,1,'closed',?)")->execute([json_encode([$e])]);
$db->exec("INSERT INTO periods VALUES(1,'2026-05-31')");
$closed=$repair->inspect($rules);
same(count($closed['blocked']),1);
fails(fn()=>$repair->apply($rules,$closed['digest'],fn()=>throw new RuntimeException('No backup for blocked plan')));
echo "PASS closed period and blocked plan cannot change ledger\n";

// A legacy statement's SDG-base "1" and AED-to-SDG rate are not USD exchange rates.
$statement=fn($cur,$day)=>"2026-05-31,2026-05-01,Legacy safe,الحساب\n$cur,العملة\n0,الرصيد الافتتاحي\n100,الرصيد الختامي\nالتاريخ,مدين,دائن,الرصيد,الايصال,البيان,سعر الصرف\n$day,100,,100,999,Old note,1\n";
$db->exec("DELETE FROM periods; INSERT INTO cash_accounts VALUES(3,1,1,'SAR safe','safe','SAR'),(4,1,1,'Other AED safe','safe','AED'); INSERT INTO rates VALUES(1,'SAR','2026-12-24','3.75');");
$m=new Migration($db,1,1);
foreach ([['SDG',2],['AED',4],['SAR',3]] as [$cur,$target]) {
    $before=(int)$db->query('SELECT count(*) FROM documents')->fetchColumn();
    $r=$m->load([['source.csv',$statement($cur,'2026-05-10')]],true,$target===2?'bank':'safe','history',$target);
    same($r['ok'],false);
    same(str_contains(implode(' ',array_column($r['results'],'message')),'Verify the historical exchange rate'),true);
    same((int)$db->query('SELECT count(*) FROM documents')->fetchColumn(),$before);
}
echo "PASS legacy statements reject future rates and known wrong currency-base rates without saving any entry\n";
