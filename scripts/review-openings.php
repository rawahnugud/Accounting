<?php
declare(strict_types=1);

use App\Accounting\Amounts;
use App\Database;

if (PHP_SAPI!=='cli') { http_response_code(404); exit(1); }
require dirname(__DIR__).'/bootstrap/runtime.php';

if ($argc!==3 || !ctype_digit($argv[1]) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D',$argv[2],$date)
    || !checkdate((int)$date[2],(int)$date[3],(int)$date[1])) {
    exit("Usage: php scripts/review-openings.php BRANCH YYYY-MM-DD\n");
}
$db=Database::open();
$db->exec('PRAGMA query_only=ON');
// Reconcile in native minor units. Keep different accounts and currencies separate.
$q=$db->prepare("WITH balances AS (
    SELECT account,currency,SUM(CASE WHEN day<:day THEN native_minor ELSE 0 END) prior,
        SUM(native_minor) closing
    FROM ledger WHERE branch_id=:branch AND day<=:day GROUP BY account,currency
), openings AS (
    SELECT e.account,e.currency,d.id,e.native_minor,
        COUNT(*) OVER (PARTITION BY e.account,e.currency) AS copies
    FROM documents d JOIN entries e ON e.document_id=d.id
    WHERE d.branch_id=:branch AND d.day=:day AND d.kind IN ('opening','opening_party')
      AND e.account<>'equity' AND NOT EXISTS (SELECT 1 FROM documents r WHERE r.reversal_of=d.id AND r.day<=:day)
)
SELECT o.*,b.prior,b.closing,c.decimals,COALESCE(p.name,k.name,'') name
FROM openings o JOIN balances b USING(account,currency) JOIN currencies c ON c.code=o.currency
LEFT JOIN parties p ON p.branch_id=:branch AND p.kind||':'||p.id=o.account
LEFT JOIN cash_accounts k ON k.branch_id=:branch AND 'cash:'||k.id=o.account
ORDER BY o.account,o.currency,o.id");
$q->execute(['branch'=>(int)$argv[1],'day'=>$argv[2]]);
echo "Document | Account | Currency | Prior close | Opening entry | Day close (all activity) | Review\n";
$count=0;
foreach ($q as $r) {
    $show=static fn(int $n)=>Amounts::display(abs($n),(int)$r['decimals']).($n<0?' Cr':($n>0?' Dr':''));
    $flags=[];
    if ($r['prior']!=0) { $flags[]='prior balance exists'; }
    if ($r['copies']>1) { $flags[]='multiple openings'; }
    if (str_starts_with($r['account'],'creditor:')) { $flags[]=$r['native_minor']>0?'prepaid':'we owe'; }
    echo implode(' | ',['D-'.$r['id'],$r['account'].' '.preg_replace('/[[:cntrl:]]/',' ', $r['name']),$r['currency'],
        $show((int)$r['prior']),$show((int)$r['native_minor']),$show((int)$r['closing']),implode(', ',$flags)])."\n";
    ++$count;
}
echo "$count active opening lines as of $argv[2]. Check against source statements. No changes made.\n";
