<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use App\Accounting\LedgerScope;

$db=new PDO('sqlite::memory:');
$db->exec("CREATE TABLE documents(id INTEGER PRIMARY KEY,branch_id INTEGER,day,kind,reversal_of);
CREATE TABLE entries(document_id INTEGER,account,currency,native_minor,base_minor);
CREATE TABLE imports(branch_id INTEGER,documents);
INSERT INTO imports VALUES(1,'[1]'),(2,'[3]');
INSERT INTO documents VALUES
(1,1,'2026-12-01','opening_party',NULL),(2,1,'2026-12-03','reverse',1),
(3,1,'2026-12-01','opening_party',NULL),(4,1,'2026-12-01','sale',NULL),
(5,1,'2026-12-03','reverse',4),(6,2,'2026-12-01','sale',NULL);
INSERT INTO entries SELECT id,'customer:1','USD',20000,20000 FROM documents WHERE reversal_of IS NULL;
INSERT INTO entries VALUES(2,'customer:1','USD',-20000,-20000),(5,'customer:1','USD',-20000,-19999);
INSERT INTO entries SELECT document_id,'equity','USD',-native_minor,-base_minor FROM entries;
CREATE VIEW ledger AS SELECT 'D-'||d.id number,branch_id,day FROM documents d JOIN entries e ON e.document_id=d.id
UNION ALL SELECT 'T-1',1,'2026-12-01';
PRAGMA query_only=ON");
$check=function(string $scope,string $expected,string $from='',string $to='9999-12-31') use ($db) {
    [$condition,$args]=LedgerScope::filter($db,$scope,1,$from,$to);
    $q=$db->prepare("SELECT DISTINCT number FROM ledger WHERE branch_id=1 AND day BETWEEN ? AND ? AND $condition ORDER BY number");
    $q->execute([$from,$to,...$args]);
    $actual=implode(',',$q->fetchAll(PDO::FETCH_COLUMN));
    if ($actual!==$expected) { throw new RuntimeException("$scope expected $expected got $actual"); }
};
$check('active','D-3,D-4,D-5,T-1');
$check('active','D-1,D-3,D-4,T-1','','2026-12-02');
$check('active','D-2,D-5','2026-12-03');
$check('imports','D-1,D-2');
$check('audit','D-1,D-2,D-3,D-4,D-5,T-1');
echo "PASS exact reversal pairs, date boundaries, same amounts, mismatched base, branch, imports and audit\n";
