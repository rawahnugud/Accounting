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
$read=fn($service='',$view='USD',$branch=1)=>(new App\Accounting\CustomerProfit($book))->read($branch,'customer:1','2026-01-01','2026-01-31',$service,$view,'USD',['USD'=>2,'SDG'=>2]);
$post('opening_party',['customer'=>1,'amount'=>'888']);
$post('receipt',['customer'=>1,'cash'=>1,'amount'=>'33']);
$id=$post('sale',['service'=>'Ticket','customer'=>1,'supplier'=>2,'amount'=>'500','cost'=>'450','commission'=>'10','note'=>'note','service_fee'=>'50']);
$post('refund',['related'=>$id,'customer'=>1,'supplier'=>2,'amount'=>'100','cost'=>'90','commission'=>'2']);
$hotel=$post('sale',['service'=>'Hotel','customer'=>1,'supplier'=>2,'amount'=>'300000','currency'=>'SDG','cost_currency'=>'USD','cost'=>'80']);
same($read()['total'],['sales'=>50000,'service_cost'=>44000,'commission'=>800,'profit'=>6800]);
same($read('Ticket')['total']['profit'],4800);
same($read('Hotel','SDG')['total']['profit'],6000000);
same($read()['rows'][0]['meta']['note'],'note');
same($read()['rows'][2]['running'],6800);
same($read('','USD',2)['rows'],[]);
$post('reverse',['related'=>$hotel]);
same($read('Hotel')['total']['profit'],0);
same(count($read()['rows']),4);
same($read()['rows'][3]['running'],4800);
same($read()['missing'],false);
echo "PASS customer profit, commission, original currencies, refund, branch, reversal, fees and excluded openings/payments\n";
