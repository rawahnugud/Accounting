<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use App\Accounting\{Books,Classification,Reports};
use Symfony\Component\Uid\Uuid;

$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec('PRAGMA foreign_keys=ON');
foreach (glob(dirname(__DIR__).'/database/*.sql') as $f) {
    if (str_contains($f,'015_')) { continue; }
    $db->exec(file_get_contents($f));
}
$db->exec("INSERT INTO users(id,name,email,password,is_admin) VALUES(1,'Admin','admin@example.test','x',1),(2,'Staff','staff@example.test','x',0);
INSERT INTO companies VALUES (1,'Example','USD'); INSERT INTO branches VALUES (1,1,'One'),(2,1,'Other');
INSERT INTO branch_staff VALUES(2,1,1,'cashier');
INSERT INTO cash_accounts VALUES(1,1,1,'USD Bank','bank','USD'),(2,1,1,'SDG Bank','bank','SDG');
INSERT INTO parties VALUES(1,1,'creditor','Creditor','USD',''),(2,1,'customer','Customer','USD',''),(3,1,'supplier','Supplier','USD',''),(4,1,'employee','Employee','USD','');
INSERT INTO rates VALUES(1,'SDG','2026-01-01','2500');");
$book=new Books($db,1,1);
function form(string $kind,array $data=[]): array {
    return $data+['kind'=>$kind,'day'=>'2026-01-05','request_key'=>(string)Uuid::v4(),'currency'=>'USD','reference'=>'DEMO'];
}
function same($got,$expected):void { if ($got!==$expected) { throw new RuntimeException(json_encode([$got,$expected])); } }
function denied(callable $fn):void { try { $fn(); } catch (DomainException $e) { return; } throw new RuntimeException('Expected rejection'); }
$post=fn($kind,$data)=>$book->transact(form($kind,$data))['id'];
$post('opening',['cash'=>1,'amount'=>'2000']);
$loan=$post('loan',['cash'=>1,'creditor'=>1,'amount'=>'1000']);
$post('payroll',['employee'=>4,'amount'=>'200']);
$post('opening_party',['customer'=>2,'amount'=>'100']);
$post('opening_party',['supplier'=>3,'side'=>'debit','amount'=>'50']);
$before=$db->query('SELECT * FROM entries ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$db->exec(file_get_contents(dirname(__DIR__).'/database/015_account_classification.sql'));
same($db->query('SELECT * FROM entries ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),$before);
$class=new Classification($db); $date='2026-01-31';
$report=fn(string $when)=>(new Reports($db))->statements(1,'2026-01-01',$when,'service');
$old=$report($date);
same($old['sheet']['Creditor obligations'],100000);
same($old['sheet']['Payroll payable'],20000);
same($old['profit']['salary_expense'],-20000);
same($old['sheet']['Total assets'],$old['sheet']['Total liabilities and equity']);
same($old['reviewRequired'],['creditor:1']);
$class->review(1,1,'creditor:1','USD',$date,'700','Contract allows deferral; current installments 300.');
$class->review(1,1,'customer:2','USD',$date,'40','Long-term receivable outside normal operating cycle.');
$after=$report($date);
same($after['sheet']['Long-term obligations'],70000);
same($after['sheet']['Creditor obligations'],30000);
same($after['sheet']['Other non-current assets'],4000);
same($after['sheet']['Receivables'],6000);
same($after['sheet']['Total assets'],$old['sheet']['Total assets']);
same($after['sheet']['Total liabilities and equity'],$old['sheet']['Total liabilities and equity']);
same($after['reviewRequired'],[]);
same($db->query('SELECT * FROM entries ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),$before);
$c=$class->classify(1,$date);
same(Classification::sections('creditor:1',$c['creditor:1@USD']),['Current liabilities','Non-current liabilities']);
same(Classification::sections('customer:2',$c['customer:2@USD']),['Current assets','Non-current assets']);
same($report('2026-02-01')['sheet']['Long-term obligations'],0);
denied(fn()=>$class->review(1,1,'creditor:1','USD',$date,'1001','Too much'));
denied(fn()=>$class->review(2,1,'creditor:1','USD',$date,'10','Other branch'));
$post('repayment',['creditor'=>1,'cash'=>1,'amount'=>'100','related'=>$loan,'day'=>'2026-01-10']);
$changed=$report($date);
same($changed['sheet']['Long-term obligations'],0);
same($changed['sheet']['Creditor obligations'],90000);
same($changed['reviewRequired'],['creditor:1']);
$class->review(1,1,'creditor:1','USD',$date,'600','Reviewed after repayment');
same($report($date)['sheet']['Long-term obligations'],60000);
$post('salary_payment',['employee'=>4,'cash'=>1,'amount'=>'200','day'=>'2026-01-12']);
$paid=$report($date);
same($paid['sheet']['Payroll payable'],0);
same($paid['profit']['salary_expense'],-20000); // salary payment must not create a second expense.
$db->exec("INSERT INTO fixed_assets VALUES (1,1,'Laptop'),(2,2,'Other equipment')");
$purchase=$post('asset_purchase',['asset'=>1,'cash'=>1,'amount'=>'500','day'=>'2026-01-15']);
$dep=$post('asset_depreciation',['asset'=>1,'amount'=>'40','day'=>'2026-01-30']);
$r=$report($date);
same($r['sheet']['Fixed assets'],50000);
same($r['sheet']['Accumulated depreciation'],-4000);
same($r['sheet']['Total non-current assets'],50000); // 460 net fixed + 40 long receivable.
same($r['profit']['depreciation_expense'],-4000);
same($r['sheet']['Total assets'],$r['sheet']['Total liabilities and equity']);
denied(fn()=>$post('asset_depreciation',['asset'=>1,'amount'=>'461','day'=>'2026-01-30']));
denied(fn()=>$post('asset_depreciation',['asset'=>1,'amount'=>'1','day'=>'2026-01-01']));
denied(fn()=>$post('reverse',['related'=>$purchase,'day'=>'2026-01-31']));
denied(fn()=>$post('asset_opening',['asset'=>2,'amount'=>'1']));
denied(fn()=>(new Books($db,1,2))->transact(form('asset_opening',['asset'=>1,'amount'=>'10'])));
$post('reverse',['related'=>$dep,'day'=>'2026-01-31']);
$post('reverse',['related'=>$purchase,'day'=>'2026-01-31']);
same($report($date)['sheet']['Fixed assets'],0);
same($report($date)['sheet']['Accumulated depreciation'],0);
echo "PASS preserved legacy entries; current/non-current splits, expiry and stale review, salary accrual/payment, fixed asset purchase and depreciation, reversal and branch permissions.\n";
