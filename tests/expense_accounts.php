<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use App\Accounting\{Books,Migration,Reports};
use Symfony\Component\Uid\Uuid;

function check(bool $ok): void { if (!$ok) throw new RuntimeException('Unexpected expense import or posting result'); }
$db=new PDO('sqlite::memory:');
$db->exec('PRAGMA foreign_keys=ON');
foreach (glob(dirname(__DIR__).'/database/*.sql') as $f) $db->exec(file_get_contents($f));
$db->exec("INSERT INTO users(id,name,email,password,is_admin) VALUES(1,'Admin','test@example.invalid','unused',1);
    INSERT INTO companies VALUES (1,'Company','USD');
    INSERT INTO branches VALUES (1,1,'Main'),(2,1,'Second');
    INSERT INTO rates VALUES (1,'SDG','2026-01-01','1000');");
$m=new Migration($db,1,1);
$text="type,name,currency,details\nsafe,Main,SDG,\nsafe,Other,USD,\nexpense,اختبار,SDG,0012\n";
$files=[['accounts.csv',$text]];
$books=new Books($db,1,1);
check($m->load($files,false)['ok'] && !$books->expenseAccounts());
check(!$m->load([['bad.csv',$text."expense,Other,USD,0012\n"]],true)['ok']);
check(!$books->expenseAccounts());
check($m->load($files,true)['ok']);
check($books->expenseAccounts()===['0012 · اختبار'=>'SDG']);
check(!(new Books($db,2,1))->expenseAccounts());
check(array_unique(array_column($m->load([['again.csv',$m->export('accounts')]],true)['results'],'message'))===['Already exists']);
check(!(int)$db->query('SELECT COUNT(*) FROM entries')->fetchColumn());
$form=['kind'=>'fee','category'=>'0012 · اختبار','request_key'=>(string)Uuid::v4(),'day'=>'2026-01-01','reference'=>'Test','amount'=>'1000'];
try {
    $books->transact($form+['cash'=>2,'currency'=>'USD']);
    throw new RuntimeException('Expected rejection for USD safe');
} catch (DomainException $e) { check(str_contains($e->getMessage(),'transaction currency')); }
$books->transact($form+['cash'=>1,'currency'=>'SDG']);
$profit=(new Reports($db))->statements(1,'2026-01-01','2026-01-31','service')['profit'];
check($profit['0012 · اختبار']===-100);
echo "PASS expense code, preview, rollback, branch, currency, repeat import, export and profit report\n";
