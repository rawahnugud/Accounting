<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use App\Accounting\Books;
use Symfony\Component\Uid\Uuid;

$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec('PRAGMA foreign_keys=ON');
foreach (glob(dirname(__DIR__).'/database/*.sql') as $f) { $db->exec(file_get_contents($f)); }
$db->exec("INSERT INTO users(id,name,email,password,is_admin) VALUES (1,'Admin','local@test.invalid','unused',1),(2,'Viewer','reader@test.invalid','unused',0);

INSERT INTO companies VALUES (1,'Test','USD'); INSERT INTO branches VALUES (1,1,'Sudan'),(2,1,'Other');
INSERT INTO cash_accounts VALUES (1,1,1,'USD bank','bank','USD'),(2,1,1,'SDG safe','safe','SDG');
INSERT INTO parties VALUES (1,1,'customer','C','USD',''),(2,1,'supplier','S','USD',''),(3,1,'employee','E','USD',''),(4,1,'creditor','L','USD','');
INSERT INTO rates VALUES (1,'SDG','2026-01-01','3000'),(1,'SDG','2026-02-01','4000');");
$book=new Books($db,1,1);
function form(string $kind,array $v=[]): array {
    return $v+['kind'=>$kind,'request_key'=>(string)Uuid::v4(),'reference'=>'TEST','day'=>'2026-01-05','currency'=>'USD']+($kind==='sale'?['passenger'=>'Test passenger']:[]);
}
function same($actual,$want): void { if ($actual!==$want) { throw new RuntimeException(json_encode([$actual,$want])); } }
function denied(callable $fn):void { try { $fn(); } catch (DomainException $e) { return; } throw new RuntimeException('Expected rejection'); }
$post=fn($k,$v)=>$book->transact(form($k,$v))['id'];
$balance=fn($a)=>(int)$db->query('SELECT COALESCE(SUM(native_minor),0) FROM ledger WHERE account='.$db->quote($a))->fetchColumn();
$opening=['creditor'=>4,'amount'=>'4238.94','day'=>'2027-01-01'];
denied(fn()=>$post('opening_party',$opening));
$id=$post('opening_party',$opening+['side'=>'credit']);
same($balance('creditor:4'),-423894);
$edit=new App\Accounting\Corrections($db,1,1);
$f=$edit->form($id);
same($f['side'],'credit');
$f['side']='debit';
$f['reason']='Opening funds prepaid';
$edit->preview($id,$f);
same($balance('creditor:4'),-423894);
$replacement=$edit->save($id,$f,false);
same($edit->form($replacement)['side'],'debit');
same($balance('creditor:4'),423894);
same($balance('equity'),-423894);
same($balance('cash:1'),0);
same((int)$db->query("SELECT COUNT(*) FROM audit_events WHERE action='Amend document'")->fetchColumn(),1);
$statement=new App\Accounting\AccountStatement($db);
$read=fn($date)=>$statement->read(1,'creditor:4','USD',2,$date,$date);
same($read('2026-12-31')['closing_minor'],0);
same($read('2027-01-01')['closing_minor'],423894);
same($read('2027-01-02')['opening'],['amount'=>'4,238.94','side'=>'Dr']);
same(str_contains((new App\Accounting\Migration($db,1,1))->export('transactions'),'debit'),true);
echo "PASS creditor opening direction, correction, statement, carry-forward and export\n";
// Existing entries can predate explicit direction metadata.
$db->exec("INSERT INTO documents(branch_id,user_id,kind,day,due,reference,details,request_key,fingerprint)
 VALUES(1,1,'opening_party','2027-01-03','2027-01-03','Legacy','{}','old','old')");
$old=(int)$db->lastInsertId();
$db->exec("INSERT INTO entries(document_id,account,currency,native_minor,base_minor,rate)
 VALUES($old,'creditor:4','USD',-100,-100,'1'),($old,'equity','USD',100,100,'1')");
same($edit->form($old)['side'],'credit');
same(str_contains((new App\Accounting\Migration($db,1,1))->export('transactions'),'credit,'),true);
same($read('2027-01-03')['opening'],['amount'=>'4,238.94','side'=>'Dr']);
same($read('2027-01-03')['closing_minor'],423794);
