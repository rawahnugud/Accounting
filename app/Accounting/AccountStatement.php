<?php
declare(strict_types=1);

namespace App\Accounting;

use PDO;

final class AccountStatement
{
    public function __construct(private PDO $db) {}

    /** One SQLite read snapshot covers the opening, movements and closing balance. A deleted entry and its reversal are left out when both fall in the period, since together they net to zero. */
    public function read(int $branch,string $account,string $currency,int $precision,string $from,string $to): array
    {
        // The document join takes the id out of the D-number so SQLite can look it up directly instead of scanning the branch.
        $query=$this->db->prepare("SELECT CASE WHEN l.day < :start THEN '' ELSE l.day END AS day,
            CASE WHEN l.day < :start THEN '' ELSE l.number END AS document,
            MAX(l.reference) AS reference,MAX(l.kind) AS kind,
            SUM(CASE WHEN l.native_minor>0 THEN l.native_minor ELSE 0 END) AS debit,
            SUM(CASE WHEN l.native_minor<0 THEN -l.native_minor ELSE 0 END) AS credit,
            MAX(CASE WHEN l.day>=:start THEN n.label END) AS label,
            MAX(CASE WHEN l.day>=:start THEN d.details END) AS details,
            MAX(CASE WHEN l.day>=:start THEN o.details END) AS related_details,
            MAX(CASE WHEN l.day>=:start THEN d.id END) AS doc_id,
            MAX(CASE WHEN l.day>=:start AND EXISTS(SELECT 1 FROM documents r WHERE r.reversal_of=d.id) THEN 1 ELSE 0 END) AS reversed
            FROM ledger l LEFT JOIN documents d ON d.id=CASE WHEN substr(l.number,1,2)='D-' THEN CAST(substr(l.number,3) AS INTEGER) END AND d.branch_id=l.branch_id
            LEFT JOIN document_numbers n ON n.document_id=d.id
            LEFT JOIN documents o ON o.id=d.related_id AND o.branch_id=d.branch_id
            WHERE l.branch_id=:branch AND l.account=:account AND l.currency=:currency AND l.day<=:end AND l.native_minor<>0
            AND NOT (l.day>=:start AND d.id IS NOT NULL AND (EXISTS(SELECT 1 FROM documents r WHERE r.reversal_of=d.id AND r.day<=:end)
                OR EXISTS(SELECT 1 FROM documents o WHERE o.id=d.reversal_of AND o.day>=:start)))
            GROUP BY 1,2 ORDER BY 1,substr(document,1,1),CAST(substr(document,3) AS INTEGER)");
        $query->execute(['branch'=>$branch,'account'=>$account,'currency'=>$currency,'start'=>$from,'end'=>$to]);
        $opening=$debits=$credits=$balance=0;
        $lines=$months=[];
        $format=static fn(int $value):string=>Amounts::display($value,$precision);
        $signed=static fn(int $value):array=>['amount'=>$format(abs($value)), 'side'=>$value>0?'Dr':($value<0?'Cr':'')];
        foreach ($query as $row) {
            $debit=(int)$row['debit']; $credit=(int)$row['credit'];
            $balance += $debit-$credit;
            if ($row['day']==='') { $opening=$balance; continue; }
            $debits+=$debit; $credits+=$credit;
            // Each month's totals and closing balance head its group on the screen.
            $month=&$months[substr($row['day'],0,7)];
            $month=['debit'=>($month['debit'] ?? 0)+$debit,'credit'=>($month['credit'] ?? 0)+$credit,'balance'=>$balance,'count'=>($month['count'] ?? 0)+1];
            unset($month);
            $details=json_decode($row['details'] ?? '{}',true) ?: [];
            // A receipt or payment linked to a sale shows that sale's PNR and ticket when it has none of its own.
            $related=json_decode($row['related_details'] ?? '{}',true) ?: [];
            // Only expose an itinerary, never a raw legacy description, on a customer copy.
            $route=($details['route'] ?? '') ?: ($related['route'] ?? '');
            if (!$route && $row['kind']==='opening_party') {
                preg_match('/(?:الوجه[هة]|route)\s*:?\s*([A-Z]{3}(?:\s*[-–]\s*[A-Z]{3}){1,10})(?![A-Z])/u',$details['note'] ?? '',$match);
                $route=$match[1] ?? '';
            }
            $lines[]=['kind'=>$row['kind'],'route'=>preg_match('/^[A-Z]{3}(?:\s*[-–]\s*[A-Z]{3}){1,10}$/Du',$route) ? preg_replace('/\s*[-–]\s*/u','–',$route) : '',
                'day'=>$row['day'],'number'=>$row['label'] ?: $row['document'],'reference'=>$row['reference'],
                'doc'=>$row['doc_id'] && !$row['reversed'] && !in_array($row['kind'],['reverse','allocation_fx','revaluation'],true) ? (int)$row['doc_id'] : 0,
                'operation'=>!empty($details['void']) ? 'Ticket void' : Books::TYPES[$row['kind']] ?? ucfirst(str_replace('_',' ',$row['kind'])),
                'pnr'=>($details['pnr'] ?? '') ?: ($related['pnr'] ?? ''), 'ticket'=>($details['ticket'] ?? '') ?: ($related['ticket'] ?? ''),
                'passenger'=>($details['passenger'] ?? '') ?: ($related['passenger'] ?? ''),
                'note'=>$details['note'] ?? '',
                'debit'=>$format($debit),'credit'=>$format($credit),'balance'=>$signed($balance)];
        }
        $months=array_map(static fn(array $m):array=>['debit'=>$format($m['debit']),'credit'=>$format($m['credit']),'balance'=>$signed($m['balance']),'count'=>$m['count']],$months);
        $ref='MT-'.str_replace('-','',$to).'-'.strtoupper(substr(hash('sha256',serialize([$branch,$account,$currency,$from,$to,$opening,$lines])),0,12));
        return ['reference'=>$ref,'lines'=>$lines,'months'=>$months,'opening'=>$signed($opening),'closing'=>$signed($balance),
            'closing_minor'=>$balance,'debits'=>$format($debits),'credits'=>$format($credits)];
    }

    /** How old the amount a customer owes is, oldest charges paid first: 0-30, 31-60, 61-90 and over 90 days before the closing date. */
    public function ageing(int $branch,string $account,string $currency,int $precision,string $to,int $closing): array
    {
        $buckets=[0,0,0,0];
        $query=$this->db->prepare('SELECT day,SUM(native_minor) AS n FROM ledger WHERE branch_id=? AND account=? AND currency=? AND day<=? AND native_minor>0 GROUP BY day ORDER BY day DESC');
        $query->execute([$branch,$account,$currency,$to]);
        $end=new \DateTimeImmutable($to);
        foreach ($query as $row) {
            if ($closing<=0) { break; }
            $part=min($closing,(int)$row['n']);
            $closing-=$part;
            $days=(int)(new \DateTimeImmutable($row['day']))->diff($end)->days;
            $buckets[$days>90?3:($days>60?2:($days>30?1:0))]+=$part;
        }
        return array_map(static fn(int $v):string=>Amounts::display($v,$precision),$buckets);
    }
}
