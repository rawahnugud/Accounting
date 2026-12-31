<?php
declare(strict_types=1);
use App\Accounting\Amounts;
use App\Accounting\Corrections;
use App\Database;

if (PHP_SAPI!=='cli') { exit(1); }
require dirname(__DIR__).'/bootstrap/runtime.php';
// Only for a standalone, rounded creditor payment by the named administrator.
if (!in_array($argc,[11,12],true) || ($argc===12 && $argv[11]!=='--apply')) {
    exit("Usage: php scripts/reconcile-credit.php ID REFERENCE ADMIN_NAME CREDITOR_NAME UNIT OLD NEW BANK_UNIT BANK_AMOUNT PAIR [--apply]\n");
}
[, $id,$ref,$admin,$name,$unit,$old,$new,$bankUnit,$paid,$pair]=$argv;
$db=Database::open();
$db->exec('BEGIN IMMEDIATE');
try {
    $query=function(string $sql,array $params) use ($db) {
        $q=$db->prepare($sql);
        $q->execute($params);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    };
    $doc=$query("SELECT d.branch_id,d.user_id FROM documents d JOIN users u ON u.id=d.user_id
        WHERE d.id=? AND d.reference=? AND u.name=? COLLATE NOCASE AND u.is_admin=1
        AND d.kind='repayment' AND d.related_id IS NULL AND NOT EXISTS
        (SELECT 1 FROM periods p WHERE p.branch_id=d.branch_id AND p.closed_through>=d.day)",[$id,$ref,$admin])[0] ?? null;
    if (!$doc) { throw new RuntimeException('Check the document, posting administrator and open period.'); }
    $service=new Corrections($db,(int)$doc['branch_id'],(int)$doc['user_id']);
    $f=$service->form((int)$id);
    $party='creditor:'.$f['creditor'];
    $bank='cash:'.$f['cash'];
    $lines=function($number) use ($query) {
        return array_column($query('SELECT account,currency,native_minor,base_minor,rate FROM entries WHERE document_id=?',[$number]),null,'account');
    };
    $before=$lines($id);
    if (!$query("SELECT 1 FROM parties WHERE id=? AND branch_id=? AND name=? COLLATE NOCASE AND currency=? AND kind='creditor'",[$f['creditor'],$doc['branch_id'],$name,$unit])
        || ($f['pair'] ?? '')!==$pair || empty($f['round_payment']) || $before[$bank]['currency']!==$bankUnit
        || $before[$bank]['native_minor']!=-Amounts::parse($paid,2) || $before[$party]['currency']!==$unit
        || $before[$party]['native_minor']!=Amounts::parse($old,2) || Amounts::parse($old,2)===Amounts::parse($new,2)) {
        throw new RuntimeException('Payment details do not match.');
    }
    $f['round_payment']='exact';
    $f['credited_amount']=$new;
    $f['reason']="Provider statement reconciliation via CLI: $old to $new $unit";
    $replacement=$service->saveWithinTransaction((int)$id,$f,false);
    $after=$lines($replacement);
    if ($before[$bank]!==$after[$bank] || $after[$party]['native_minor']!=Amounts::parse($new,2)
        || $after[$party]['currency']!==$unit || $before[$party]['rate']!=$after[$party]['rate']
        || $query('SELECT SUM(base_minor) AS diff FROM entries WHERE document_id=?',[$replacement])[0]['diff']!=0) {
        throw new RuntimeException('Bank, rate, credit or journal verification failed.');
    }
    $apply=$argc===12;
    $db->exec($apply?'COMMIT':'ROLLBACK');
    echo ($apply?"SAVED D-$replacement":"PREVIEW ONLY")." | D-$id | $name $old to $new $unit | bank unchanged $paid $bankUnit\n";
} catch (Throwable $error) {
    $db->exec('ROLLBACK');
    fwrite(STDERR,"Stopped without changes: ".$error->getMessage()."\n");
    exit(1);
}
