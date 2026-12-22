<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';

use App\Accounting\{Books,WorkspaceReadModel};
use Symfony\Component\Uid\Uuid;
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec('PRAGMA foreign_keys=ON');
foreach (glob(dirname(__DIR__).'/database/*.sql') as $file) { $db->exec(file_get_contents($file)); }
$db->exec("INSERT INTO users(id,name,email,password,is_admin) VALUES(1,'Admin','admin@example.test','x',1);
INSERT INTO companies VALUES(1,'Demo','USD'); INSERT INTO branches VALUES(1,1,'Local'),(2,1,'Other');
INSERT INTO cash_accounts VALUES(1,1,1,'USD Bank','bank','USD'),(2,1,1,'خزينة محلية','safe','SDG'),(3,1,2,'Other bank','bank','USD');
INSERT INTO parties VALUES(1,1,'customer','عميل تجريبي','USD',''),(2,2,'customer','Other private client','USD','');
INSERT INTO fixed_assets VALUES(1,1,'Demo equipment');
INSERT INTO rates VALUES(1,'SDG','2026-01-01','12000');
INSERT INTO numbering VALUES(1,'MT',1)");
$b=new Books($db,1,1);$day='2026-01-02';
$post=function($kind,$v)use($b,$day){return $b->transact($v+['kind'=>$kind,'day'=>$day,'currency'=>'USD','reference'=>'DEMO','request_key'=>(string)Uuid::v4()])['id'];};
$post('opening',['cash'=>1,'amount'=>'1000','day'=>'2026-01-01']);
$post('opening',['cash'=>2,'amount'=>'120000','day'=>'2026-01-01','currency'=>'SDG']);
$sale=$post('sale',['customer'=>1,'amount'=>'200','passenger'=>'Demo Passenger','pnr'=>'AAA123','ticket'=>'9988123','reference'=>'ABC-REF']);
$post('receipt',['cash'=>1,'customer'=>1,'amount'=>'100','reference'=>'Receipt']);
$fee=$post('fee',['cash'=>1,'amount'=>'20','reference'=>'Fee']);
$post('reverse',['related'=>$fee,'day'=>'2026-01-03','reference'=>'Reverse fee','note'=>'Demo correction']);
$post('transfer',['cash'=>1,'destination'=>2,'amount'=>'50']);
$before=$db->query('SELECT * FROM entries ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$m=new WorkspaceReadModel($db);
function eq($a,$b):void {if ($a!==$b) throw new RuntimeException(json_encode([$a,$b]));}
eq($m->search(1,'عميل')['accounts'][0]['account'],'customer:1');
eq($m->search(1,'خزينة')['accounts'][0]['account'],'cash:2');
eq($m->search(1,'equipment')['accounts'][0]['account'],'asset:1');
eq($m->search(1,'private client')['accounts'],[]);
foreach (['AAA123','9988123','ABC-REF','MT-000003','Demo Passenger','D-'.$sale] as $term) { eq((int)$m->search(1,$term)['documents'][0]['id'],$sale); }
eq($m->search(2,'ABC-REF')['documents'],[]);
eq($m->search(1,'%_')['documents'],[]);
eq($m->search(1,'a'),['accounts'=>[],'documents'=>[]]);
$review=$m->daily(1,$day);
$usd=$review['byCurrency']['USD']; $sdg=$review['byCurrency']['SDG'];
eq($usd['opening'],100000);eq($usd['incoming'],10000);eq($usd['outgoing'],7000);eq($usd['closing'],103000);
eq($sdg['opening'],12000000);eq($sdg['incoming'],60000000);eq($sdg['closing'],72000000);
eq($review['entries'],4);eq($review['unbalanced'],0);eq($review['negative'],0);
$next=$m->daily(1,'2026-01-03');eq($next['byCurrency']['USD']['opening'],103000);eq($next['byCurrency']['USD']['closing'],105000);eq($next['corrections'],1);
eq($db->query('SELECT * FROM entries ORDER BY id')->fetchAll(PDO::FETCH_ASSOC),$before);
echo "PASS Arabic and English account/document search, scoped data, exact printed number, native-currency roll-forward, linked reversal, immutable ledger.\n";
