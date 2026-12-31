<?php
declare(strict_types=1);
namespace App\Accounting;

use DomainException;

/** Closing balances for the statement directory. All rows keep their account currency. */
final class StatementOverview
{
    public function __construct(private Books $books) {}

    public function read(int $branch,array $accounts,array $parties,array $precision,string $day,string $view): array
    {
        $activity=[];
        foreach ($this->books->rows("SELECT account,currency,SUM(native_minor) AS amount,MAX(day) AS last
            FROM ledger WHERE branch_id=? AND day<=? GROUP BY account,currency",[$branch,$day]) as $row) {
            $activity[$row['account']][$row['currency']]=$row;
        }
        $codes=[];
        foreach ($parties as $party) {
            $code=trim($party['detail']);
            if (preg_match('/^[A-Z0-9]{2,3}$/D',$code)) { $codes[$party['kind'].':'.$party['id']]=$code; }
        }
        $labels=['customer'=>['Owes us','In credit'],'supplier'=>['Paid ahead','We owe'],
            'creditor'=>['Available','We owe'],'cash'=>['Available','Overdrawn'],
            'employee'=>['Owes us','We owe'],'advance'=>['Owes us','We owe']];
        $native=array_fill_keys(['customer','credit','supplier','creditor','cash'],[]);
        $rows=$currencies=$statuses=[];
        foreach ($accounts as $key=>$a) {
            $kind=explode(':',$key)[0];
            if (!isset($labels[$kind])) { continue; }
            $c=$a['currency'];
            $record=$activity[$key][$c] ?? [];
            if ($kind==='advance' && !$record) { continue; }
            $n=(int)($record['amount'] ?? 0);
            $bucket=match ($kind) {
                'customer'=>$n<0?'credit':'customer',
                'supplier'=>$n<0?'supplier':null,
                'creditor'=>$n>0?'creditor':null,
                'cash'=>'cash',
                default=>null,
            };
            if ($bucket && $n) {
                $native[$bucket][$c]=($native[$bucket][$c] ?? 0)+($kind==='cash'?$n:abs($n));
            }
            $status=$n ? $labels[$kind][$n>0?0:1] : 'Zero balance';
            $statuses[$status]=true;
            $currencies[$c]=true;
            $amount=$kind==='cash'?$n:abs($n);
            $rows[]=$a+['key'=>$key,'kind'=>$kind==='cash'?strtolower($a['group']):($kind==='advance'?'employee':$kind),
                'code'=>$codes[$key] ?? '', 'last'=>$record['last'] ?? '', 'status'=>$status,
                'amount'=>Amounts::display($amount,$precision[$c]),'native'=>$amount,'zero'=>$n===0,
                'sort'=>$this->convert($amount,$c,$view,$day)];
        }
        $cards=[];
        foreach ($native as $bucket=>$values) {
            $sum=0; $parts=[];
            ksort($values);
            foreach ($values as $currency=>$value) {
                $parts[$currency]=Amounts::display($value,$precision[$currency]);
                $converted=$this->convert($value,$currency,$view,$day);
                $sum=$sum===null || $converted===null ? null : $sum+$converted;
            }
            // Never publish a partial equivalent when a quote is missing or outside display limits.
            $cards[$bucket]=['total'=>is_int($sum)?Amounts::display($sum,$precision[$view]):null,'parts'=>$parts];
        }
        usort($rows,static fn($a,$b)=>strcmp($b['last'],$a['last']) ?: strcasecmp($a['name'],$b['name']) ?: strcmp($a['currency'],$b['currency']));
        ksort($currencies);
        return compact('cards','rows','currencies','statuses');
    }

    private function convert(int $amount,string $currency,string $view,string $day): ?int
    {
        try { return $this->books->currentEquivalent($amount,$currency,$view,$day); }
        catch (DomainException) { return null; }
    }
}
