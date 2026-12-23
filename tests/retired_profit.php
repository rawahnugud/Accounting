<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use App\Accounting\{Books,AccountStatement,Corrections};
use Symfony\Component\Uid\Uuid;
$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec('PRAGMA foreign_keys=ON');
foreach(glob(dirname(__DIR__).'/database/*.sql') as $file)$db->exec(file_get_contents($file));
$db->exec("INSERT INTO users(id,name,email,password,is_admin) VALUES(1,'Admin','admin@example.test','unused',1);
INSERT INTO companies VALUES(1,'Example','USD'); INSERT INTO branches VALUES(1,1,'Sudan');
INSERT INTO parties VALUES(1,1,'customer','Example customer','USD',''),(2,1,'supplier','Example supplier','USD','');
INSERT INTO cash_accounts VALUES(1,1,1,'Bank','bank','USD');");
$b=new Books($db,1,1);
$post=fn($kind,$f)=>$b->transact($f+['kind'=>$kind,'day'=>'2026-01-05','currency'=>'USD','reference'=>'EXAMPLE','request_key'=>(string)Uuid::v4()])['id'];
function same($a,$b){if($a!==$b)throw new RuntimeException(json_encode([$a,$b]));}
function denied($f){try{$f();}catch(DomainException $e){return;}throw new RuntimeException('Expected rejection');}
$sale=$post('sale',['customer'=>1,'supplier'=>2,'amount'=>'120','cost'=>'100','passenger'=>'Example','commission'=>'5']);
$before=(int)$db->query('SELECT COUNT(*) FROM documents')->fetchColumn();
denied(fn()=>$post('profit_share_credit',['customer'=>1,'amount'=>'10']));
same((int)$db->query('SELECT COUNT(*) FROM documents')->fetchColumn(),$before);
// Previously posted distribution credit remains legible and balanced, but cannot be edited or recreated.
$db->exec("INSERT INTO documents(id,branch_id,user_id,kind,day,due,reference,details,request_key,fingerprint) VALUES
(100,1,1,'profit_share_credit','2026-01-06','2026-01-06','PS-1','{}','legacy-credit','legacy');
INSERT INTO entries(document_id,account,currency,native_minor,base_minor,rate) VALUES(100,'expense','USD',1000,1000,'1'),(100,'customer:1','USD',-1000,-1000,'1');
INSERT INTO profit_share_closes(id,branch_id,account,account_name,month,currency,sales_minor,cost_minor,commission_minor,profit_minor,basis,distributable_minor,retained_minor,snapshot,created_by)
VALUES(1,1,'customer:1','Example customer','2026-01','USD',12000,10000,500,2500,'profit',1000,1500,'[]',1);
INSERT INTO profit_share_allocations VALUES(1,'customer:1','Example customer',4000,1000,1000,'USD',100);
INSERT INTO profit_share_dependencies VALUES(1,$sale);");
$st=(new AccountStatement($db))->read(1,'customer:1','USD',2,'2026-01-01','2026-01-31');
same($st['lines'][1]['operation'],'Profit share credit');same($st['credits'],'10.00');same($st['closing_minor'],11000);
denied(fn()=>$post('reverse',['related'=>100,'day'=>'2026-01-07']));
denied(fn()=>$post('reverse',['related'=>$sale,'day'=>'2026-01-07']));
denied(fn()=>(new Corrections($db,1,1))->form(100));
same((int)$db->query('SELECT SUM(base_minor) FROM entries')->fetchColumn(),0);
same((int)$db->query("SELECT SUM(base_minor) FROM ledger WHERE account='commission'")->fetchColumn(),-500);
echo "PASS no new profit credit; preserved historical native statements, locks, balanced books and normal airline commissions\n";
