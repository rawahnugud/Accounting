<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use App\Accounting\Books;
use App\Accounting\MonthlyProfit;
use App\Accounting\ProfitSettlement;
use App\Accounting\AccountStatement;
use Symfony\Component\Uid\Uuid;
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec('PRAGMA foreign_keys=ON');
foreach(glob(dirname(__DIR__).'/database/*.sql') as $f)$db->exec(file_get_contents($f));
$db->exec("INSERT INTO users(id,name,email,password,is_admin) VALUES (1,'Admin','owner@example.test','unused',1),(2,'Mayssa','mayssa@example.test','unused',0),(3,'Staff','other@example.test','unused',0),(4,'Admin 2','admin2@example.test','unused',1);
INSERT INTO companies VALUES(1,'Test','USD'); INSERT INTO branches VALUES(1,1,'Sudan'),(2,1,'Other');
INSERT INTO branch_staff VALUES(2,1,1,'cashier'),(3,1,1,'cashier'); INSERT INTO profit_share_access VALUES(1,1,2);
INSERT INTO parties VALUES(1,1,'customer','Customer A','SDG',''),(2,1,'supplier','Supplier A','SDG',''),(3,1,'customer','Customer B','USD',''),(4,2,'customer','Other branch','USD',''),(5,1,'creditor','Mayssa payable','USD',''),(6,1,'customer','Partner customer','SDG',''),(7,1,'supplier','Supplier USD','USD',''),(8,1,'customer','Customer C','USD','');
INSERT INTO cash_accounts VALUES(1,1,1,'USD Bank','bank','USD'),(2,1,1,'SDG Bank','bank','SDG');
INSERT INTO rates VALUES(1,'SDG','2026-01-01','12000'),(1,'SDG','2026-02-01','13000');");
$b=new Books($db,1,1);$m=new MonthlyProfit($db,1);$match=new ProfitSettlement($db,1);
$post=fn($kind,$data)=>$b->transact($data+['kind'=>$kind,'day'=>'2026-01-05','currency'=>'USD','passenger'=>'Demo','request_key'=>(string)Uuid::v4(),'reference'=>'TEST'])['id'];
function same($actual,$expected){if($actual!==$expected)throw new RuntimeException(json_encode(['actual'=>$actual,'expected'=>$expected],JSON_UNESCAPED_UNICODE));}
function denied($f){try{$f();}catch(DomainException $e){return;}throw new RuntimeException('Expected rejection');}
$post('opening',['cash'=>1,'amount'=>'10000']);$post('opening',['cash'=>2,'amount'=>'100000000','currency'=>'SDG']);
$sale=$post('sale',['customer'=>1,'supplier'=>2,'currency'=>'SDG','amount'=>'1440000','cost'=>'100','cost_currency'=>'USD']);
$unpaid=$post('sale',['customer'=>1,'supplier'=>7,'currency'=>'SDG','amount'=>'2640000','cost'=>'200','cost_currency'=>'USD']);
$pending=$m->calculate('customer:1','2026-01');same(count($pending['rows']),0);same(count($pending['pending']),2);
$receipt=$post('receipt',['customer'=>1,'cash'=>2,'amount'=>'1440000','related'=>$sale,'day'=>'2026-02-02']);
$payment=$post('supplier_payment',['supplier'=>2,'cash'=>2,'amount'=>'1200000','day'=>'2026-02-03']);
$pending=$m->calculate('customer:1','2026-02');same(count($pending['rows']),0);
same(count($match->options($sale,'supplier:2','2026-02-28')),1);
denied(fn()=>$match->match($sale,$payment,'supplier:2',120000001,'2026-02-03',2,(string)Uuid::v4()));
denied(fn()=>$match->match($sale,$payment,'supplier:2',120000000,'2026-02-03',3,(string)Uuid::v4()));
$key=(string)Uuid::v4();$match->match($sale,$payment,'supplier:2',120000000,'2026-02-03',2,$key);
$match->match($sale,$payment,'supplier:2',120000000,'2026-02-03',2,$key);
same((int)$db->query('SELECT COUNT(*) FROM matches')->fetchColumn(),1);
same(count($m->calculate('customer:1','2026-01')['rows']),0);
same(count($m->calculate('customer:1','2026-02-01..2026-02-02')['rows']),0);
$p=$m->calculate('customer:1','2026-02-01..2026-02-10');
same($p['totals'],['sales'=>12000,'cost'=>10000,'commission'=>0,'fx'=>-154,'profit'=>1846]);same($p['rows'][0]['settled_on'],'2026-02-03');same($p['rows'][0]['carry_forward'],true);same(count($p['pending']),1);
same(count($m->calculate('customer:1','2026-03')['rows']),0);
same($m->calculate('customer:1','2026-03')['earlier'],1);
echo "PASS old sales carried forward, unpaid and unallocated payments withheld, actual customer FX loss and supplier FX gain, explicit idempotent matching, date cutoff\n";
$alloc=$m->allocationPreview($p,['creditor:5'=>'50','customer:6'=>'50'],2);
same($alloc['retained'],0);same($alloc['shares']['creditor:5']['amount'],923);same($alloc['shares']['customer:6']['native'],11999000);
$signature=$m->signature($p,$alloc);denied(fn()=>$m->close('customer:1',$p['month'],['creditor:5'=>'50','customer:6'=>'50'],$signature,3));
$cashBefore=(int)$db->query("SELECT SUM(base_minor) FROM ledger WHERE account LIKE 'cash:%'")->fetchColumn();
$id=$m->close('customer:1',$p['month'],['creditor:5'=>'50','customer:6'=>'50'],$signature,2);
$c=$m->existing('customer:1',$p['month']);same($c['policy'],'settled');same((int)$c['fx_minor'],-154);same((int)$c['retained_minor'],0);
same((int)$db->query("SELECT SUM(base_minor) FROM ledger WHERE account LIKE 'cash:%'")->fetchColumn(),$cashBefore);
$st=(new AccountStatement($db))->read(1,'customer:6','SDG',2,'2026-02-01','2026-02-10');same($st['lines'][0]['operation'],'Profit share credit');same($st['credits'],'119,990.00');
same(count($m->calculate('supplier:2','2026-02')['rows']),0);same(count($m->calculate('customer:1','2026-02')['rows']),0);
same($m->calculate('customer:1',$p['month'])['rows'],json_decode($c['snapshot'],true));
denied(fn()=>$post('reverse',['related'=>$receipt,'day'=>'2026-02-06']));
denied(fn()=>$post('reverse',['related'=>$payment,'day'=>'2026-02-06']));
denied(fn()=>$m->reopen('customer:1',$p['month'],'Delegate cannot reopen',2));
$m->reopen('customer:1',$p['month'],'Correction before use',4);
same($m->existing('customer:1',$p['month']),null);
same((int)$db->query("SELECT SUM(native_minor) FROM ledger WHERE account='customer:6'")->fetchColumn(),0);
$m->close('customer:1',$p['month'],['creditor:5'=>'50','customer:6'=>'50'],$signature,1);
$c=$m->existing('customer:1',$p['month']);$credit=(int)current(array_filter($c['allocations'],fn($a)=>$a['recipient']==='customer:6'))['obligation_id'];
$post('customer_refund',['customer'=>6,'cash'=>2,'related'=>$credit,'amount'=>'100','day'=>'2026-02-11']);
denied(fn()=>$m->reopen('customer:1',$p['month'],'Already partially used',1));
echo "PASS 100% split to USD payable and SDG customer credit, cross-account and overlap prevention, immutable settlement evidence, guarded payment reversals and authorized unused reopen\n";
// Refund credits may net the original sale, but only within its ticket family and both sides must settle.
$ticket=$post('sale',['customer'=>3,'supplier'=>7,'amount'=>'200','cost'=>'150','day'=>'2026-03-01']);
$refund=$post('refund',['customer'=>3,'supplier'=>7,'amount'=>'60','cost'=>'50','related'=>$ticket,'day'=>'2026-03-02']);
$match->match($ticket,$refund,'customer:3',6000,'2026-03-02',2,(string)Uuid::v4());
$match->match($ticket,$refund,'supplier:7',5000,'2026-03-02',2,(string)Uuid::v4());
same(count($m->calculate('customer:3','2026-03')['rows']),0);
$receipt2=$post('receipt',['customer'=>3,'cash'=>1,'amount'=>'140','day'=>'2026-03-03']);
$payment2=$post('supplier_payment',['supplier'=>7,'cash'=>1,'amount'=>'100','day'=>'2026-03-04']);
$match->match($ticket,$receipt2,'customer:3',14000,'2026-03-03',2,(string)Uuid::v4());
$match->match($ticket,$payment2,'supplier:7',10000,'2026-03-04',2,(string)Uuid::v4());
$p=$m->calculate('customer:3','2026-03');same(count($p['rows']),2);same($p['totals']['profit'],4000);
echo "PASS same-ticket refund netting, only when entire connected settlement is complete\n";
// Prior realized losses remain eligible; no negative distributions or loss paid by Midnight silently.
$loss=$post('sale',['customer'=>8,'supplier'=>7,'amount'=>'80','cost'=>'100','day'=>'2026-04-01']);
$post('receipt',['customer'=>8,'cash'=>1,'amount'=>'80','related'=>$loss,'day'=>'2026-04-02']);
$post('supplier_payment',['supplier'=>7,'cash'=>1,'amount'=>'100','related'=>$loss,'day'=>'2026-04-03']);
$p=$m->calculate('customer:8','2026-04');same($p['totals']['profit'],-2000);
denied(fn()=>$m->close('customer:8','2026-04',[],$m->signature($p,$m->allocationPreview($p,[],1)),1));
$gain=$post('sale',['customer'=>8,'supplier'=>7,'amount'=>'170','cost'=>'100','commission'=>'10','day'=>'2026-05-01']);
$post('receipt',['customer'=>8,'cash'=>1,'amount'=>'170','related'=>$gain,'day'=>'2026-05-02']);
$post('supplier_payment',['supplier'=>7,'cash'=>1,'amount'=>'90','related'=>$gain,'day'=>'2026-05-03']);
$p=$m->calculate('customer:8','2026-05');same(count($p['rows']),2);same($p['totals']['profit'],6000);
same($m->calculate('customer:8','2026-05','commission')['distributable'],1000);
echo "PASS loss carry-forward, commission-only capped at realized trading profit\n";
same((int)$db->query('SELECT COUNT(*) FROM (SELECT document_id FROM entries GROUP BY document_id HAVING SUM(base_minor)<>0)')->fetchColumn(),0);
echo "PASS all journal documents balance exactly\n";

// A known refund that is not yet paid must hold the original even if the original was fully settled.
$x=$post('sale',['customer'=>3,'supplier'=>7,'amount'=>'100','cost'=>'50','day'=>'2026-06-01']);
$post('receipt',['customer'=>3,'cash'=>1,'related'=>$x,'amount'=>'100','day'=>'2026-06-02']);
$post('supplier_payment',['supplier'=>7,'cash'=>1,'related'=>$x,'amount'=>'50','day'=>'2026-06-02']);
$y=$post('refund',['customer'=>3,'supplier'=>7,'related'=>$x,'amount'=>'20','cost'=>'10','day'=>'2026-06-03']);
same(count($m->calculate('customer:3','2026-06')['rows']),0);
$post('customer_refund',['customer'=>3,'cash'=>1,'related'=>$y,'amount'=>'20','day'=>'2026-06-04']);
$post('supplier_refund',['supplier'=>7,'cash'=>1,'related'=>$y,'amount'=>'10','day'=>'2026-06-04']);
same($m->calculate('customer:3','2026-06')['totals']['profit'],4000);
echo "PASS known unsettled refund holds original ticket profit; settled refund reduces it
";
// A shared cash payment can settle different invoices in different closes without changing prior allocations.
$a=$post('sale',['customer'=>3,'amount'=>'30','day'=>'2026-07-01']);
$z=$post('sale',['customer'=>8,'amount'=>'70','day'=>'2026-07-02']);
$cash=$post('receipt',['customer'=>3,'cash'=>1,'amount'=>'100','day'=>'2026-07-02']);
$match->match($a,$cash,'customer:3',3000,'2026-07-02',2,(string)Uuid::v4());
$p=$m->calculate('customer:3','2026-07');$alloc=$m->allocationPreview($p,['creditor:5'=>'100'],1);
$m->close('customer:3','2026-07',['creditor:5'=>'100'],$m->signature($p,$alloc),1);
$a2=$post('sale',['customer'=>3,'amount'=>'70','day'=>'2026-08-01']);
$match->match($a2,$cash,'customer:3',7000,'2026-08-01',2,(string)Uuid::v4());
same($m->calculate('customer:3','2026-08')['totals']['profit'],7000);
denied(fn()=>$post('reverse',['related'=>$cash,'day'=>'2026-08-02']));
echo "PASS residual of already matched bank receipt allocates later without altering prior closed share
";
// Old accrual closes keep their historical amounts; the new settled basis never redistributes their sources.
$p=$m->calculate('customer:8','2026-05');$al=$m->allocationPreview($p,['creditor:5'=>'100'],1);$m->close('customer:8','2026-05',['creditor:5'=>'100'],$m->signature($p,$al),1);
$old=$post('sale',['customer'=>8,'amount'=>'15','day'=>'2026-09-01']);
$db->exec("INSERT INTO profit_share_closes(branch_id,account,account_name,month,currency,sales_minor,cost_minor,commission_minor,profit_minor,basis,distributable_minor,retained_minor,snapshot,created_by) VALUES (1,'customer:8','Customer C','2026-09','USD',1500,0,0,1500,'profit',1500,0,'[]',1)");
$oldClose=(int)$db->lastInsertId();$db->prepare('INSERT INTO profit_share_sources VALUES(?,?)')->execute([$oldClose,$old]);
$post('receipt',['customer'=>8,'cash'=>1,'related'=>$old,'amount'=>'15','day'=>'2026-10-01']);
same($m->existing('customer:8','2026-09')['policy'],'booked');
same(count($m->calculate('customer:8','2026-10')['rows']),0);
echo "PASS historical accrual close preserved and not redistributed
";
