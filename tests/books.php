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
$sale=form('sale',['customer'=>1,'supplier'=>2,'amount'=>'3000000','currency'=>'SDG','cost'=>'1000','cost_currency'=>'USD']);
$book->transact($sale,true);
denied(fn()=>$book->transact(['passenger'=>'']+$sale,true));
$book->transact(['note'=>str_repeat('ب',500)]+$sale,true); denied(fn()=>$book->transact(['note'=>str_repeat('ب',501)]+$sale,true));
same($balance('customer:1'),0);
$id=$book->transact($sale)['id'];
same($book->transact($sale)['id'],$id);
same($balance('customer:1'),100000); same($balance('supplier:2'),-100000);
$post('receipt',['cash'=>1,'customer'=>1,'amount'=>'400','related'=>$id]);
same($balance('customer:1'),60000); same($balance('cash:1'),40000);
$post('supplier_payment',['cash'=>2,'supplier'=>2,'amount'=>'3000000','related'=>$id]);
same($balance('supplier:2'),0); same($balance('cash:2'),-300000000);
$post('transfer',['cash'=>1,'destination'=>2,'amount'=>'100']);
same($balance('sales'),-300000000);
same((int)$db->query("SELECT SUM(base_minor) FROM ledger WHERE account='sales' AND currency='SDG'")->fetchColumn(),-100000);
$fx=$post('receipt',['cash'=>2,'customer'=>1,'amount'=>'2400000','related'=>$id,'day'=>'2026-02-10']);
same($balance('customer:1'),0);
$post('reverse',['related'=>$fx,'day'=>'2026-02-11']);
same($balance('customer:1'),60000);
denied(fn()=>$post('reverse',['related'=>$id]));
denied(fn()=>$post('receipt',['customer'=>1,'cash'=>1,'amount'=>'601','related'=>$id]));
$liability=$post('liability',['creditor'=>4,'amount'=>'20000']);
$post('repayment',['creditor'=>4,'cash'=>1,'amount'=>'250','related'=>$liability]);
same($balance('creditor:4'),-1975000);
$post('payroll',['employee'=>3,'amount'=>'1000','allowance'=>'50','deduction'=>'25']);
$post('advance',['employee'=>3,'cash'=>1,'amount'=>'100']);
$post('recovery',['employee'=>3,'amount'=>'100']);
same($balance('advance:3'),0); same($balance('employee:3'),-92500);
$reissue=$post('reissue',['customer'=>1,'amount'=>'20','related'=>$id]);
$post('reverse',['related'=>$reissue]);
$credit=$post('refund',['customer'=>1,'amount'=>'20','related'=>$id]);
$post('customer_refund',['customer'=>1,'amount'=>'20','cash'=>1,'related'=>$credit]);
$foreign=$post('sale',['customer'=>1,'currency'=>'SDG','amount'=>'2000','converted'=>'1']);
same($db->query("SELECT SUM(base_minor) FROM entries WHERE document_id=$foreign AND account='sales'")->fetchColumn(),-100);
denied(fn()=>(new Books($db,2,1))->transact(form('receipt',['cash'=>1,'customer'=>1,'amount'=>'1'])));
denied(fn()=>(new Books($db,1,2))->transact($sale));
$draft=form('sale',['customer'=>'1','amount'=>'576','cost'=>'500','currency'=>'USD','cost_currency'=>'USD']);
$db->prepare("INSERT INTO requests(branch_id,requested_by,request_key,payload) VALUES (1,1,?,?)")->execute([$draft['request_key'],json_encode($draft)]);
denied(fn()=>$book->transact($draft));
same($db->query('SELECT state FROM requests')->fetchColumn(),'pending');
$draft['supplier']='new';
$draft['new_supplier']='Synthetic supplier';
$document=$book->transact($draft)['id'];
same($book->transact($draft)['id'],$document);
same((int)$db->query("SELECT document_id FROM requests WHERE state='posted'")->fetchColumn(),$document);
same((int)$db->query("SELECT -SUM(base_minor) FROM entries WHERE document_id=$document AND account IN ('sales','service_cost')")->fetchColumn(),7600);
echo "PASS unfinished USD 576 sale, missing supplier recovery, single posting and USD 76 margin\n";
$statements=new App\Accounting\AccountStatement($db);
$before=$statements->read(1,'customer:1','USD',2,'2026-03-01','2026-03-31');
$expected=(int)$db->query("SELECT COALESCE(SUM(native_minor),0) FROM ledger WHERE branch_id=1 AND account='customer:1' AND day<='2026-03-31'")->fetchColumn();
same($before['closing_minor'],$expected);
same($before['lines'],[]);
$supplier=$statements->read(1,'supplier:2','USD',2,'2026-01-01','2026-01-31');
same($supplier['closing_minor'],0);
same($supplier['debits'],'1,000.00'); same($supplier['credits'],'1,000.00');
same((int)$db->query("SELECT COUNT(*) FROM currencies WHERE code IN ('USD','SDG','AED','SAR')")->fetchColumn(),4);
echo "PASS statement balances, supplier debit/credit, inactive period and standard currencies\n";
$loan=$post('loan',['creditor'=>4,'cash'=>1,'amount'=>'300','day'=>'2026-03-02']);
$post('repayment',['creditor'=>4,'cash'=>1,'amount'=>'100','related'=>$loan,'day'=>'2026-03-03']);
same((int)$db->query("SELECT COUNT(*) FROM entries WHERE document_id=$loan AND account='expense'")->fetchColumn(),0);
$post('fee',['cash'=>1,'amount'=>'40','category'=>'Rent','day'=>'2026-03-04']);
$post('fee',['cash'=>1,'amount'=>'5','day'=>'2026-03-04']);
denied(fn()=>$post('fee',['cash'=>1,'amount'=>'5','category'=>'Unknown']));
denied(fn()=>$post('receipt',['cash'=>1,'customer'=>1,'amount'=>'5','category'=>'Rent']));
$reports=new App\Accounting\Reports($db);
$march=$reports->statements(1,'2026-03-01','2026-03-31','service');
$profit=$march['profit']; ksort($profit); same($profit,['Rent'=>-4000,'expense'=>-500]);
same($march['sheet']['Total assets'],$march['sheet']['Total liabilities and equity']);
same(isset($march['sheet']['Unbalanced difference']),false);
$aged=array_column($reports->aging(1,'2026-03-31'),null,'account');
foreach ($aged as $row) { same(array_sum($row['buckets']),$row['total']); }
$db->exec("INSERT INTO parties VALUES (7,1,'customer','Aging','USD','')");
$post('sale',['customer'=>7,'amount'=>'100','day'=>'2026-01-05']);
$post('receipt',['customer'=>7,'cash'=>1,'amount'=>'40','day'=>'2026-03-30']);
same(array_column($reports->aging(1,'2026-03-31'),null,'account')['customer:7']['buckets'],[0,0,0,6000,0]);
denied(fn()=>$post('receipt',['customer'=>7,'cash'=>1,'amount'=>'1','related'=>$loan]));
$db->exec("INSERT INTO cash_accounts VALUES (3,1,2,'Other SDG safe','safe','SDG'),(4,1,1,'AED safe','safe','AED')");
$other=(new Books($db,2,1))->transact(form('deposit',['cash'=>3,'amount'=>'3000','day'=>'2026-01-05']))['id'];
same((int)$db->query("SELECT base_minor FROM entries WHERE document_id=$other AND account='cash:3'")->fetchColumn(),100);
$early=$post('deposit',['cash'=>2,'amount'=>'3000','day'=>'2025-12-01']);
same((int)$db->query("SELECT base_minor FROM entries WHERE document_id=$early AND account='cash:2'")->fetchColumn(),100);
try { $post('deposit',['cash'=>4,'amount'=>'1']); throw new RuntimeException('AED needs a rate'); }
catch (DomainException $e) { same(str_starts_with($e->getMessage(),'No exchange rate for AED yet.'),true); }
echo "PASS creditor loan and repayment, expense categories, balance sheet totals, aging buckets and company-wide rate fallback\n";
$rent=(int)$db->query("SELECT id FROM documents WHERE kind='fee' AND details LIKE '%Rent%'")->fetchColumn();
$db->exec("INSERT INTO periods VALUES (1,'2026-03-31')");
$void=(new App\Accounting\Corrections($db,1,1))->save($rent,['reason'=>'Closed period test'],true);
same($db->query("SELECT day FROM documents WHERE id=$void")->fetchColumn(),date('Y-m-d'));
echo "PASS void in a closed period posts the reversal on today's date\n";
$db->exec("INSERT OR REPLACE INTO periods VALUES (1,'2026-12-31')");
denied(fn()=>$post('opening',['cash'=>1,'amount'=>'100']));
same((int)$db->query('SELECT COUNT(*) FROM (SELECT document_id FROM entries GROUP BY document_id HAVING SUM(base_minor)<>0)')->fetchColumn(),0);
echo "PASS posting preview, exact FX, immutable balanced books, allocation, repeat submission, transfer, liability, payroll, ticket history, access and closed period\n";
$db->exec("INSERT INTO rates VALUES (1,'SDG','2027-01-10','5000'); INSERT INTO parties VALUES (8,1,'customer','SDG client','SDG',''),(9,1,'employee','SDG staff','SDG','')");
$exchange=$post('transfer',['cash'=>1,'destination'=>2,'amount'=>'100','override'=>'4550','day'=>'2027-01-04']);
same((int)$db->query("SELECT native_minor FROM entries WHERE document_id=$exchange AND account='cash:2'")->fetchColumn(),45500000);
same((new App\Accounting\Corrections($db,1,1))->form($exchange)['override'],'4550');
$db->exec("INSERT INTO branch_staff VALUES (2,1,1,'cashier')");
// Staff set the agreed rate while recording; the document records who set it.
$cashierRate=(new Books($db,1,2))->transact(form('transfer',['cash'=>1,'destination'=>2,'amount'=>'1','override'=>'4600','day'=>'2027-01-04']))['id'];
same(json_decode($db->query("SELECT details FROM documents WHERE id=$cashierRate")->fetchColumn(),true)['override_by'],2);
same((int)$db->query("SELECT native_minor FROM entries WHERE document_id=$cashierRate AND account='cash:2'")->fetchColumn(),460000);
$db->exec('DELETE FROM branch_staff WHERE user_id=2');
$invoice=$post('sale',['customer'=>8,'currency'=>'SDG','amount'=>'400000','day'=>'2027-01-05','pnr'=>'QA1','service'=>'Ticket']);
$post('receipt',['cash'=>1,'customer'=>8,'amount'=>'100','related'=>$invoice,'override'=>'4000','day'=>'2027-01-12']);
same($balance('customer:8'),0);
$credit=$post('refund',['customer'=>8,'currency'=>'SDG','amount'=>'50000','related'=>$invoice,'day'=>'2027-01-12']);
same(json_decode($db->query("SELECT details FROM documents WHERE id=$credit")->fetchColumn(),true)['pnr'],'QA1');
$post('advance',['employee'=>9,'cash'=>2,'amount'=>'400000','day'=>'2027-01-05']);
$post('payroll',['employee'=>9,'currency'=>'SDG','amount'=>'800000','day'=>'2027-01-10']);
$recovery=$post('recovery',['employee'=>9,'currency'=>'SDG','amount'=>'400000','day'=>'2027-01-12']);
same((int)$db->query("SELECT SUM(base_minor) FROM ledger WHERE account='advance:9'")->fetchColumn(),0);
same((int)$db->query("SELECT base_minor FROM entries WHERE document_id=$recovery AND account='fx'")->fetchColumn(),2000);
same((int)$db->query('SELECT COUNT(*) FROM (SELECT document_id FROM entries GROUP BY document_id HAVING SUM(base_minor)<>0)')->fetchColumn(),0);
$usdSale=$post('sale',['customer'=>8,'currency'=>'USD','amount'=>'10','override'=>'6000','day'=>'2027-01-12']);
same((int)$db->query("SELECT native_minor FROM entries WHERE document_id=$usdSale AND account='customer:8'")->fetchColumn(),6000000);
same($db->query("SELECT currency||':'||native_minor FROM entries WHERE document_id=$usdSale AND account='sales'")->fetchColumn(),'USD:-1000');
$sdgFee=$post('fee',['cash'=>2,'amount'=>'5000','day'=>'2027-01-12']);
same($db->query("SELECT currency||':'||native_minor FROM entries WHERE document_id=$sdgFee AND account='expense'")->fetchColumn(),'SDG:500000');
$dual=(new App\Accounting\Reports($db))->statements(1,'2027-01-12','2027-01-12','service')['dual'];
same([$dual['profit']['sales']['USD'],$dual['profit']['expense']['SDG']],[1000,-500000]);
// Totals in SDG: SDG amounts stay as booked, USD converts its reporting value at the end date's rate (5000).
$inSdg=fn(string $c,int $native,int $base):int=>$c==='SDG' ? $native : $book->fromBase($base,'SDG','2027-01-12');
$sdgReport=(new App\Accounting\Reports($db))->statements(1,'2027-01-12','2027-01-12','service',$inSdg);
$sdgSales=$sdgReport['dual']['profit']['sales']['SDG']+$sdgReport['dual']['profit']['sales']['USD']*5000;
same([$sdgReport['profit']['sales'],$sdgReport['profit']['expense']],[$sdgSales,-500000]);
same(array_sum(array_column($sdgReport['performance'],'sales')),$sdgSales);
// A customer filter keeps only that customer's documents in profit.
same(array_keys((new App\Accounting\Reports($db))->statements(1,'2027-01-12','2027-01-12','service',null,'customer:8')['profit']),['sales']);
// An agreed rate between two foreign currencies charges exactly that pair: 1,000 AED at 163.5 is 163,500 SDG, and 16,350 SDG settles 100 AED.
$db->exec("INSERT OR IGNORE INTO currencies(code,decimals) VALUES ('AED',2); INSERT INTO rates VALUES (1,'AED','2026-01-01','3.6725');
INSERT INTO parties VALUES (90,1,'customer','Pair SDG client','SDG',''),(91,1,'customer','Pair AED client','AED','');");
$places=fn($c)=>(int)$db->query("SELECT decimals FROM currencies WHERE code='$c'")->fetchColumn();
$post('sale',['customer'=>90,'currency'=>'AED','amount'=>'1000','pair'=>'163.5','day'=>'2027-01-12']);
same($balance('customer:90'),App\Accounting\Amounts::parse('163500',$places('SDG')));
$before=$balance('customer:91');
$paid=$post('receipt',['cash'=>2,'customer'=>91,'amount'=>'16350','pair'=>'163.5','day'=>'2027-01-12']);
same($balance('customer:91')-$before,-App\Accounting\Amounts::parse('100',$places('AED')));
same((new App\Accounting\Corrections($db,1,1))->form($paid)['pair'],'163.5');
same($db->query("SELECT rate FROM rates WHERE currency='SDG' ORDER BY effective DESC LIMIT 1")->fetchColumn(),'5000');
denied(fn()=>$post('sale',['customer'=>1,'currency'=>'AED','amount'=>'10','pair'=>'163.5','day'=>'2027-01-12']));
// A converted amount fixes the AED rate first, so a matching SDG cost carries the same USD value and leaves no false profit.
$db->exec("INSERT INTO parties VALUES (92,1,'supplier','Pair SDG supplier','SDG','')");
$fixed=$post('sale',['customer'=>90,'supplier'=>92,'currency'=>'AED','amount'=>'100','pair'=>'100','converted'=>'50','cost'=>'10000','cost_currency'=>'SDG','day'=>'2027-01-12']);
same((int)$db->query("SELECT SUM(base_minor) FROM entries WHERE document_id=$fixed AND account IN ('sales','service_cost')")->fetchColumn(),0);
// An explicit rate on the bank or safe side is kept; the account side is derived from it.
$usd=fn($id)=>(int)$db->query("SELECT base_minor FROM entries WHERE document_id=$id AND account='cash:2'")->fetchColumn();
$plain=$post('receipt',['cash'=>2,'customer'=>91,'amount'=>'1000','pair'=>'100','day'=>'2027-01-12']);
$rated=$post('receipt',['cash'=>2,'customer'=>91,'amount'=>'1000','pair'=>'100','override'=>'2000','day'=>'2027-01-12']);
same($usd($rated),50); same($usd($plain)!==$usd($rated),true);
// Refund with an airline penalty and a hidden agency fee; a void returns the full price and cost.
$lifeDay=['day'=>'2027-01-20','currency'=>'USD'];
$ticket=$post('sale',$lifeDay+['customer'=>1,'supplier'=>2,'amount'=>'500','cost'=>'450','cost_currency'=>'USD','passenger'=>'Life cycle']);
[$c0,$s0]=[$balance('customer:1'),$balance('supplier:2')];
denied(fn()=>$post('refund',$lifeDay+['customer'=>1,'related'=>$ticket,'penalty'=>'400','agency_fee'=>'100']));
$back=$post('refund',$lifeDay+['customer'=>1,'related'=>$ticket,'amount'=>'','penalty'=>'50','agency_fee'=>'20','cost'=>'400','cost_currency'=>'USD']);
same($balance('customer:1')-$c0,-43000); same($balance('supplier:2')-$s0,40000);
$meta=json_decode($db->query("SELECT details FROM documents WHERE id=$back")->fetchColumn(),true);
same([$meta['credit'],$meta['penalty'],$meta['agency_fee']],['430.00','50.00','20.00']);
$part=$post('refund',$lifeDay+['customer'=>1,'related'=>$ticket,'amount'=>'','converted'=>'10']);
same((int)$db->query("SELECT native_minor FROM entries WHERE document_id=$part AND account='customer:1'")->fetchColumn(),-1000);
$voided=$post('sale',$lifeDay+['customer'=>1,'supplier'=>2,'amount'=>'300','cost'=>'280','cost_currency'=>'USD','passenger'=>'Void me']);
[$c0,$s0]=[$balance('customer:1'),$balance('supplier:2')];
$void=$post('refund',$lifeDay+['customer'=>1,'related'=>$voided,'void'=>'1','amount'=>'']);
same($balance('customer:1')-$c0,-30000); same($balance('supplier:2')-$s0,28000);
same(json_decode($db->query("SELECT details FROM documents WHERE id=$void")->fetchColumn(),true)['void'],'1');
same(in_array('Ticket void',array_column((new App\Accounting\AccountStatement($db))->read(1,'customer:1','USD',2,'2027-01-20','2027-01-20')['lines'],'operation'),true),true);
echo "PASS refund penalty, hidden agency fee and void\n";
echo "PASS exchange-rate override on transfers and receipts, refunds keep ticket details, advances recovered at carrying value, dual-currency postings and report columns\n";
$sdgCash=fn()=>$db->query("SELECT SUM(native_minor),SUM(base_minor) FROM ledger WHERE account='cash:2' AND day<='2027-01-31'")->fetch(PDO::FETCH_NUM);
[$native]=$sdgCash();
$restated=$book->revalue('2027-01-31');
same(count($restated),2);
same((int)$sdgCash()[1],intdiv((int)$native,5000));
same((int)$db->query("SELECT SUM(base_minor) FROM ledger WHERE account LIKE 'customer:%' AND currency='SDG' AND day<='2027-01-31'")->fetchColumn(),
    (int)round($db->query("SELECT SUM(native_minor) FROM ledger WHERE account LIKE 'customer:%' AND currency='SDG'")->fetchColumn()/5000));
same((int)$db->query("SELECT COALESCE(SUM(base_minor),0) FROM entries WHERE document_id IN ($restated[0],$restated[1])")->fetchColumn(),0);
same((int)$db->query("SELECT SUM(e.base_minor) FROM entries e WHERE e.document_id IN ($restated[0],$restated[1]) AND e.account<>'fx'")->fetchColumn(),0);
same($book->revalue('2027-01-31'),[]);
denied(fn()=>$post('reverse',['related'=>$restated[0],'day'=>'2027-02-02']));
denied(fn()=>(new Books($db,1,2))->revalue('2027-01-31'));
same((int)$db->query('SELECT COUNT(*) FROM (SELECT document_id FROM entries GROUP BY document_id HAVING SUM(base_minor)<>0)')->fetchColumn(),0);
echo "PASS month-end revaluation restates foreign balances, reverses next day, repeats as a no-op and cannot be reversed\n";
$db->exec("INSERT INTO parties VALUES (20,1,'customer','Rerate client','SDG','')");
$plain=$post('sale',['customer'=>20,'currency'=>'SDG','amount'=>'100000','day'=>'2027-02-05']);
$paid=$post('sale',['customer'=>20,'currency'=>'SDG','amount'=>'50000','day'=>'2027-02-05']);
$post('receipt',['customer'=>20,'cash'=>2,'amount'=>'10000','related'=>$paid,'day'=>'2027-02-06']);
$rerate=(new App\Accounting\Corrections($db,1,1))->rerate('SDG','2027-02-05','2027-02-05','4000','Agreed rate','customer:20');
same(array_keys($rerate['skipped']),[$paid]);
same((int)$db->query("SELECT base_minor FROM entries WHERE document_id=".$rerate['done'][$plain]." AND account='customer:20'")->fetchColumn(),2500);
same((new App\Accounting\Corrections($db,1,1))->rerate('SDG','2027-02-05','2027-02-05','4000','Again','customer:20')['done'],[]);
// Deleted entries and their reversals drop out of the statement; the reposted entry stays and keeps an Edit link.
$lines=(new App\Accounting\AccountStatement($db))->read(1,'customer:20','SDG',2,'2027-02-01','2027-02-28')['lines'];
same(count($lines),(int)$db->query("SELECT COUNT(DISTINCT d.id) FROM documents d JOIN entries e ON e.document_id=d.id WHERE e.account='customer:20' AND d.day BETWEEN '2027-02-01' AND '2027-02-28' AND d.reversal_of IS NULL AND NOT EXISTS(SELECT 1 FROM documents r WHERE r.reversal_of=d.id)")->fetchColumn());
same(in_array($rerate['done'][$plain],array_column($lines,'doc'),true),true);
// Sales staff (cashier role) may post administrator operations and void entries.
$db->exec("INSERT INTO branch_staff VALUES (2,1,1,'cashier')");
$sales=new Books($db,1,2);
$deposit=$sales->transact(form('deposit',['cash'=>1,'amount'=>'5','day'=>'2027-02-07']))['id'];
(new App\Accounting\Corrections($db,1,2))->save($deposit,['reason'=>'Sales void test'],true);
same((int)$db->query("SELECT COUNT(*) FROM documents WHERE reversal_of=$deposit")->fetchColumn(),1);
echo "PASS bulk re-rate by date range and account skips paid invoices, sales staff post and void\n";
// Matching is retired: deleting a document with an old allocation removes it and reverses its exchange difference.
$inv=$post('sale',['customer'=>1,'amount'=>'10','day'=>'2027-02-08']);
$rec=$post('receipt',['cash'=>1,'customer'=>1,'amount'=>'10','day'=>'2027-02-08']);
$db->exec("INSERT INTO documents(branch_id,user_id,kind,day,due,reference,details,request_key,fingerprint) VALUES (1,1,'allocation_fx','2027-02-08','2027-02-08','Match','{}','fx-test','f')");
$fx=(int)$db->lastInsertId();
$db->exec("INSERT INTO entries(document_id,account,currency,native_minor,base_minor,rate) VALUES ($fx,'customer:1','USD',0,7,'historical'),($fx,'fx','USD',-7,-7,'1')");
$db->exec("INSERT INTO matches(branch_id,account,debit_doc,credit_doc,amount_minor,user_id,request_key,fx_doc,debit_base,credit_base) VALUES (1,'customer:1',$inv,$rec,1000,1,'m-test',$fx,1000,1000)");
(new App\Accounting\Corrections($db,1,1))->save($rec,['reason'=>'Old allocation'],true);
same((int)$db->query("SELECT COUNT(*) FROM matches")->fetchColumn(),0);
same((int)$db->query("SELECT COUNT(*) FROM documents WHERE reversal_of IN ($fx,$rec)")->fetchColumn(),2);
same((int)$db->query("SELECT outstanding_minor FROM open_items WHERE id=$inv")->fetchColumn(),1000);
echo "PASS deleting a document removes its old allocation and reverses the exchange difference\n";
// Balance transfers move money between any two parties, across currencies, and can be edited or deleted like other documents.
$db->exec("INSERT INTO parties VALUES (21,1,'creditor','SDG lender','SDG','')");
$move=$post('balance_transfer',['from'=>'customer:1','to'=>'creditor:21','amount'=>'10','day'=>'2027-02-10']);
$moved=fn($doc)=>$db->query("SELECT account||':'||native_minor||':'||base_minor FROM entries WHERE document_id=$doc ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
same($moved($move),['creditor:21:5000000:1000','customer:1:-1000:-1000']);
$agreed=$post('balance_transfer',['from'=>'creditor:4','to'=>'creditor:21','amount'=>'10','to_amount'=>'48000','day'=>'2027-02-10']);
same($moved($agreed),['creditor:21:4800000:1000','creditor:4:-1000:-1000']);
same($db->query("SELECT rate FROM entries WHERE document_id=$agreed AND account='creditor:21'")->fetchColumn(),'4800');
$fix=new App\Accounting\Corrections($db,1,1);
$edit=$fix->form($agreed);
same([$edit['from'],$edit['to'],$edit['to_amount']],['creditor:4','creditor:21','48000']);
$replaced=$fix->save($agreed,['to_amount'=>'49000','reason'=>'Agreed rate changed']+$edit,false);
same($moved($replaced),['creditor:21:4900000:1000','creditor:4:-1000:-1000']);
$fix->save($replaced,['reason'=>'Entered twice'],true);
same((int)$db->query("SELECT COUNT(*) FROM documents WHERE reversal_of=$replaced")->fetchColumn(),1);
denied(fn()=>$post('balance_transfer',['from'=>'creditor:4','to'=>'creditor:4','amount'=>'1','day'=>'2027-02-10']));
denied(fn()=>$post('balance_transfer',['from'=>'customer:1','to'=>'creditor:4','amount'=>'1','to_amount'=>'2','day'=>'2027-02-10']));
denied(fn()=>$post('balance_transfer',['from'=>'cash:1','to'=>'creditor:4','amount'=>'1','day'=>'2027-02-10']));
same((int)$db->query('SELECT COUNT(*) FROM (SELECT document_id FROM entries GROUP BY document_id HAVING SUM(base_minor)<>0)')->fetchColumn(),0);
echo "PASS balance transfers between parties across currencies, agreed To amount, edit and delete\n";
// An agreed USD To amount keeps the USD account's native and reporting values equal.
$usd=$post('balance_transfer',['from'=>'creditor:21','to'=>'creditor:4','amount'=>'50000','to_amount'=>'12','day'=>'2027-02-10']);
same($moved($usd),['creditor:4:1200:1200','creditor:21:-5000000:-1200']);
same($db->query("SELECT rate FROM entries WHERE document_id=$usd AND account='creditor:21'")->fetchColumn(),'4166.666667');
same((int)$db->query('SELECT COUNT(*) FROM (SELECT document_id FROM entries GROUP BY document_id HAVING SUM(base_minor)<>0)')->fetchColumn(),0);
echo "PASS agreed reporting-currency To amount keeps native and reporting values equal\n";
// The supplier credit limit reads the supplier's own line, wherever it sits in the entry.
$db->exec("INSERT INTO parties VALUES (900,1,'customer','Limit C','USD',''),(901,1,'supplier','Limit S','USD','');
INSERT INTO credit_limits VALUES (901,50000)");
$limited=fn($cost)=>form('sale',['customer'=>900,'supplier'=>901,'amount'=>'700','cost'=>$cost,'cost_currency'=>'USD','day'=>'2027-03-01']);
$book->transact($limited('500'),true);
denied(fn()=>$book->transact($limited('500.01'),true));
echo "PASS supplier credit limit checks the supplier line\n";
// A payment that would take a bank or safe below zero on its date is flagged; deposits never are.
$db->exec("INSERT INTO cash_accounts VALUES (900,1,1,'Limit safe','safe','USD')");
$post('opening',['cash'=>900,'amount'=>'100','day'=>'2027-03-01']);
$pay=fn($amount,$day='2027-03-02')=>$book->transact(form('supplier_payment',['cash'=>900,'supplier'=>901,'amount'=>$amount,'day'=>$day]),true)['lines'];
same($book->overdraws($pay('100'),'2027-03-02'),false);
same($book->overdraws($pay('100.01'),'2027-03-02'),true);
same($book->overdraws($pay('50','2027-02-28'),'2027-02-28'),true);
$paid=$book->transact(form('supplier_payment',['cash'=>900,'supplier'=>901,'amount'=>'100','day'=>'2027-03-02']))['lines'];
same($book->overdraws($paid,'2027-03-02',true),false);
same($book->overdraws($book->transact(form('deposit',['cash'=>900,'amount'=>'5','day'=>'2027-02-28']),true)['lines'],'2027-02-28'),false);
echo "PASS overdraft check flags payments that leave a bank or safe below zero\n";
// Under the write lock, a guarded save is refused once an earlier save has used up the balance.
$post('deposit',['cash'=>900,'amount'=>'5','day'=>'2027-03-03']);
$book->transact(form('supplier_payment',['cash'=>900,'supplier'=>901,'amount'=>'5','day'=>'2027-03-03']),false,true);
denied(fn()=>$book->transact(form('supplier_payment',['cash'=>900,'supplier'=>901,'amount'=>'0.01','day'=>'2027-03-03']),false,true));
echo "PASS a guarded save rechecks the balance when it posts\n";

// One booking with three passengers saves three sales under one reference; blank prices repeat the first passenger's.
$group=form('sale',['customer'=>1,'amount'=>'100','reference'=>'','passenger'=>'A','ticket'=>'T-1','passenger2'=>'B','ticket2'=>'T-2','passenger3'=>'C','amount3'=>'80','passenger4'=>'','day'=>'2030-01-02']);
$before=$balance('customer:1');
same(count($book->transact($group,true)['lines']),6);
same($balance('customer:1'),$before);
$saved=$book->transact($group);
same(count($saved['ids']),2);
same($book->transact($group)['id'],$saved['id']);
same($balance('customer:1')-$before,28000);
$refs=$db->query('SELECT DISTINCT reference FROM documents WHERE id IN ('.implode(',',[$saved['id'],...$saved['ids']]).')')->fetchAll(PDO::FETCH_COLUMN);
same(count($refs),1); same($refs[0],'MT-'.strtoupper(substr($group['request_key'],0,8)));
denied(fn()=>$book->transact(form('sale',['customer'=>1,'amount'=>'1','ticket'=>'T-9','passenger2'=>'D','ticket2'=>'T-9','day'=>'2030-01-02'])));
echo "PASS a booking with several passengers saves one sale each\n";
// A converted amount sets the agreed rate for every passenger, whether a row changes only its cost or its price too.
$fx=form('sale',['customer'=>1,'supplier'=>2,'amount'=>'3000','currency'=>'SDG','converted'=>'2','cost'=>'1','cost_currency'=>'USD','day'=>'2030-01-03',
    'passenger2'=>'B','cost2'=>'0.5','passenger3'=>'C','amount3'=>'1500']);
$before=$balance('customer:1');
$book->transact($fx);
same($balance('customer:1')-$before,500);
echo "PASS extra passengers keep the agreed rate from a converted amount\n";
// A hotel sale keeps its own booking details, and its dates must run forward.
$hotel=$post('sale',['customer'=>1,'amount'=>'10','service'=>'Hotel','hotel'=>'Hilton','location'=>'Jeddah','check_in'=>'2030-02-01','check_out'=>'2030-02-04','pnr'=>'H77','day'=>'2030-01-04']);
$details=json_decode($db->query("SELECT details FROM documents WHERE id=$hotel")->fetchColumn(),true);
same([$details['service'],$details['hotel'],$details['location'],$details['check_in'],$details['check_out'],$details['pnr']],['Hotel','Hilton','Jeddah','2030-02-01','2030-02-04','H77']);
denied(fn()=>$book->transact(form('sale',['customer'=>1,'amount'=>'10','service'=>'Hotel','check_in'=>'2030-02-04','check_out'=>'2030-02-01','day'=>'2030-01-04'])));
denied(fn()=>$book->transact(form('sale',['customer'=>1,'amount'=>'10','service'=>'Visa','check_in'=>'1/2/2030','day'=>'2030-01-04'])));
echo "PASS a hotel sale saves its hotel, city and stay dates\n";
// Airline commission lowers the supplier's balance on the same sale and is booked as commission income; a void returns it.
$db->exec("INSERT INTO parties VALUES (920,1,'customer','Retail','USD',''),(921,1,'supplier','Airline','USD',''),(922,1,'customer','Sub agent','USD','')");
$entry=fn($doc,$a)=>(int)$db->query("SELECT COALESCE(SUM(native_minor),0) FROM entries WHERE document_id=$doc AND account=".$db->quote($a))->fetchColumn();
$ticket=$post('sale',['customer'=>920,'supplier'=>921,'amount'=>'550','cost'=>'500','commission'=>'7%','day'=>'2030-01-05']);
same([$entry($ticket,'supplier:921'),$entry($ticket,'commission'),$entry($ticket,'service_cost')],[-46500,-3500,50000]);
same((int)$db->query("SELECT COUNT(*) FROM entries WHERE document_id=$ticket AND account='supplier:921'")->fetchColumn(),1);
same($post('sale',['customer'=>920,'supplier'=>921,'amount'=>'550','cost'=>'500','commission'=>'20','day'=>'2030-01-05']) > 0,true);
same($balance('commission'),-5500);
denied(fn()=>$book->transact(form('sale',['customer'=>920,'amount'=>'550','commission'=>'20','day'=>'2030-01-05'])));
denied(fn()=>$book->transact(form('sale',['customer'=>920,'supplier'=>921,'amount'=>'550','cost'=>'500','commission'=>'500','day'=>'2030-01-05'])));
$void=$post('refund',['customer'=>920,'related'=>$ticket,'void'=>'1','day'=>'2030-01-06']);
same([$entry($void,'supplier:921'),$entry($void,'commission')],[46500,3500]);
$typed=$post('sale',['customer'=>920,'supplier'=>921,'amount'=>'550','cost'=>'500','commission'=>'35','day'=>'2030-01-05']);
$voided=$post('refund',['customer'=>920,'related'=>$typed,'void'=>'1','cost'=>'500','day'=>'2030-01-06']);
same([$entry($voided,'supplier:921'),$entry($voided,'commission')],[46500,3500]);
// A foreign-currency sale with an agreed rate and no saved rate still saves.
$book->transact(form('sale',['customer'=>920,'amount'=>'100','currency'=>'AED','override'=>'3.67','day'=>'2030-01-05']),true);
echo "PASS airline commission reduces the supplier balance and a void returns it\n";
// An outside supplier's cost is the system price plus its saved fee; the customer's price is that cost plus our fee. Typed totals win.
$db->exec("INSERT INTO supplier_fees VALUES (921,'15')");
$outside=$post('sale',['customer'=>920,'supplier'=>921,'amount'=>'','system_price'=>'400','service_fee'=>'25','day'=>'2030-01-07','passenger2'=>'B','reference'=>'OUT-1']);
same([$entry($outside,'supplier:921'),$entry($outside,'customer:920')],[-41500,44000]);
$parts=json_decode($db->query("SELECT details FROM documents WHERE id=$outside")->fetchColumn(),true);
same([$parts['system_price'],$parts['supplier_fee'],$parts['service_fee'],$parts['cost'],$parts['amount']],['400.00','15.00','25.00','415.00','440.00']);
same((int)$db->query("SELECT SUM(e.native_minor) FROM entries e JOIN documents d ON d.id=e.document_id WHERE d.reference='OUT-1' AND e.account='customer:920'")->fetchColumn(),88000);
same($entry($post('sale',['customer'=>920,'supplier'=>921,'amount'=>'','system_price'=>'400','supplier_fee'=>'2%','service_fee'=>'10%','day'=>'2030-01-07']),'customer:920'),44880);
same($entry($post('sale',['customer'=>920,'supplier'=>921,'amount'=>'500','system_price'=>'400','service_fee'=>'25','day'=>'2030-01-07']),'customer:920'),50000);
echo "PASS an outside supplier's fee and our service fee build the cost and the price\n";

// A USD selling quote to an SDG customer uses the agreed rate on the customer
// ledger; USD supplier cost is never copied to the customer's statement.
$db->exec("INSERT INTO parties VALUES (991,1,'customer','SDG quote customer','SDG',''),(992,1,'supplier','USD quote supplier','USD','')");
$quote=form('sale',['customer'=>991,'supplier'=>992,'amount'=>'100','currency'=>'USD','cost'=>'100','cost_currency'=>'USD','override'=>'13100','reference'=>'USD-QUOTE-SDG-CUSTOMER','day'=>'2031-01-01']);
$before=(int)$db->query('SELECT COUNT(*) FROM documents')->fetchColumn();
$quotePreview=$book->transact($quote,true)['lines'];
same((int)$db->query('SELECT COUNT(*) FROM documents')->fetchColumn(),$before);
$customerPreview=array_values(array_filter($quotePreview,fn($e)=>$e['account']==='customer:991'))[0];
$supplierPreview=array_values(array_filter($quotePreview,fn($e)=>$e['account']==='supplier:992'))[0];
same([$customerPreview['native'],$customerPreview['currency'],$supplierPreview['native'],$supplierPreview['currency']],[131000000,'SDG',-10000,'USD']);
$book->transact($quote);
$sdgStatement=(new App\Accounting\AccountStatement($db))->read(1,'customer:991','SDG',2,'2031-01-01','2031-01-01');
same($sdgStatement['debits'],'1,310,000.00');
same($sdgStatement['closing_minor'],131000000);
$usdStatement=(new App\Accounting\AccountStatement($db))->read(1,'supplier:992','USD',2,'2031-01-01','2031-01-01');
same($usdStatement['credits'],'100.00');
// An intentionally SDG-quoted sale must remain in SDG, not be multiplied a second time.
$book->transact(form('sale',['customer'=>991,'supplier'=>992,'amount'=>'1310000','currency'=>'SDG','cost'=>'100','cost_currency'=>'USD','override'=>'13100','day'=>'2031-01-01']));
same($balance('customer:991'),262000000);
echo "PASS USD quote converts to SDG statement at 13,100; supplier remains USD; explicit SDG quote is not converted twice.\n";

// Review an existing ticket as an amendment, not a second sale. The rollback
// must leave its original entries, audit trail and document numbering untouched.
$db->exec("INSERT INTO parties VALUES (993,1,'customer','Amend SDG customer','SDG','')");
$oldId=$post('sale',['customer'=>993,'supplier'=>992,'amount'=>'100','currency'=>'SDG','cost'=>'100','cost_currency'=>'USD',
    'override'=>'13100','day'=>'2031-01-02','ticket'=>'QA-AMEND-1','reference'=>'QA-AMEND-1']);
$corrections=new App\Accounting\Corrections($db,1,1);
$edit=['currency'=>'USD','amount'=>'100','reason'=>'Correct quote currency','override'=>'13100']+$corrections->form($oldId);
$snapshot=fn()=>[
    (int)$db->query('SELECT COUNT(*) FROM documents')->fetchColumn(),
    (int)$db->query('SELECT COUNT(*) FROM entries')->fetchColumn(),
    (int)$db->query('SELECT COUNT(*) FROM audit_events')->fetchColumn(),
    (int)$db->query('SELECT COUNT(*) FROM document_numbers')->fetchColumn(),
    $balance('customer:993')
];
$before=$snapshot();
$review=$corrections->preview($oldId,$edit);
same($review['id'],null);
same($snapshot(),$before);
$client=array_values(array_filter($review['lines'],fn($e)=>$e['account']==='customer:993'))[0];
same([$client['native'],$client['currency']],[131000000,'SDG']);
$newId=$corrections->save($oldId,$edit,false);
same($balance('customer:993'),131000000);
same((int)$db->query("SELECT COUNT(*) FROM documents WHERE reversal_of=$oldId")->fetchColumn(),1);
same((int)$db->query("SELECT COUNT(*) FROM documents d WHERE d.kind='sale' AND json_extract(d.details,'$.ticket')='QA-AMEND-1' AND NOT EXISTS(SELECT 1 FROM documents x WHERE x.reversal_of=d.id)")->fetchColumn(),1);
$other=$post('sale',['customer'=>993,'amount'=>'10','currency'=>'USD','day'=>'2031-01-02','ticket'=>'QA-AMEND-2']);
$before=$snapshot();
denied(fn()=>$corrections->preview($newId,['ticket'=>'QA-AMEND-2','reason'=>'Genuine duplicate']+$corrections->form($newId)));
same($snapshot(),$before);
denied(fn()=>$corrections->preview($oldId,$edit)); // superseded original cannot be edited again
echo "PASS amendment preview rolls back, keeps the same ticket, posts the corrected native charge, and still rejects another active ticket.\n";

// Dashboard equivalents are based on native balances and saved rates, not old booked USD.
$db->exec("INSERT INTO companies VALUES(99,'FX view test','USD'); INSERT INTO branches VALUES(99,99,'FX');
INSERT INTO rates VALUES(99,'SDG','2026-01-01','1'),(99,'SDG','2026-02-01','13000'),(99,'SDG','2026-04-01','15000'),(99,'AED','2026-01-01','3.67'),(99,'SAR','2026-01-01','3.75')");
$fxView=new Books($db,99,1);
$native=['USD'=>25000,'SDG'=>130000000,'AED'=>367000];
$day='2026-03-01';
foreach (['USD'=>135000,'SDG'=>1755000000,'AED'=>495450,'SAR'=>506250] as $currency=>$expected) {
    $total=0;
    foreach ($native as $source=>$amount) { $total+=$fxView->currentEquivalent($amount,$source,$currency,$day); }
    same($total,$expected);
}
same($fxView->currentEquivalent(-130000000,'SDG','USD',$day),-10000);
same($fxView->currentEquivalent(130000000,'SDG','SDG',$day),130000000);
same($fxView->currentEquivalent(130000000,'SDG','USD','2026-01-10'),130000000);
same($fxView->displayRate('SDG',$day)['effective'],'2026-02-01');
denied(fn()=>$fxView->currentEquivalent(100,'SDG','USD','2025-12-31'));
same($fxView->fromBase(-10000,'SDG',$day),-130000000);
$db->exec("INSERT INTO currencies VALUES('JPY',0),('KWD',3); INSERT INTO rates VALUES(99,'JPY','2026-01-01','150'),(99,'KWD','2026-01-01','0.3')");
same($fxView->currentEquivalent(150,'JPY','KWD',$day),300);
same($fxView->currentEquivalent(300,'KWD','JPY',$day),150);
echo "PASS current native balance equivalents across USD, SDG, AED and SAR; dates, signed amounts and different minor units.\n";
