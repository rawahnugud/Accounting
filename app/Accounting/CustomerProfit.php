<?php
declare(strict_types=1);
namespace App\Accounting;

/** Customer trading results from signed journal lines, including reversals on their posting date. */
final class CustomerProfit
{
    public function __construct(private Books $books) {}

    public function read(int $branch,string $account,string $from,string $to,string $service,string $view,string $base,array $precision): array
    {
        Books::date($from); Books::date($to);
        if ($from>$to) { throw new \DomainException('Start date is after end date.'); }
        if (!preg_match('/^customer:[1-9][0-9]*$/D',$account)) { throw new \DomainException('Choose an account'); }
        $entries=$this->books->rows("SELECT d.id,d.day,d.kind,d.reference,d.reversal_of,d.details,
            COALESCE(o.details,d.details) AS original,COALESCE(o.kind,d.kind) AS operation,
            u.name AS employee,e.account,e.currency,e.native_minor,e.base_minor,p.name AS supplier
            FROM documents d JOIN users u ON u.id=d.user_id
            LEFT JOIN documents o ON o.id=d.reversal_of AND o.branch_id=d.branch_id
            JOIN entries e ON e.document_id=d.id
            LEFT JOIN parties p ON (e.account LIKE 'supplier:%' OR e.account LIKE 'creditor:%') AND p.id=CAST(substr(e.account,10) AS INTEGER) AND p.branch_id=d.branch_id
            WHERE d.branch_id=? AND d.day BETWEEN ? AND ?
              AND COALESCE(o.kind,d.kind) IN ('sale','refund','reissue')
              AND d.id IN (SELECT document_id FROM entries WHERE account=?)
            ORDER BY d.day,d.id,e.id",[$branch,$from,$to,$account]);
        $docs=[]; $services=[];
        foreach ($entries as $e) {
            $id=$e['id'];
            if (!isset($docs[$id])) {
                $meta=json_decode($e['original'],true,512,JSON_THROW_ON_ERROR);
                $name=trim($meta['service'] ?? '') ?: 'Unspecified';
                $services[$name]=$name;
                $docs[$id]=['id'=>$id,'day'=>$e['day'],'reference'=>$e['reference'],'employee'=>$e['employee'],
                    'operation'=>Books::TYPES[$e['kind']] ?? $e['kind'],'service'=>$name,'supplier'=>'',
                    'meta'=>$meta,'reversal'=>$e['reversal_of'],'reason'=>$e['reversal_of']?(json_decode($e['details'],true)['note'] ?? ''):'',
                    'missing'=>$e['operation']==='sale','values'=>[]];
            }
            if ($e['supplier']!==null) { $docs[$id]['supplier']=$e['supplier']; }
            if (!in_array($e['account'],['sales','service_cost','commission'],true)) { continue; }
            if ($e['account']==='service_cost') { $docs[$id]['missing']=false; }
            $sign=$e['account']==='service_cost'?1:-1;
            $docs[$id]['values'][$e['account']]=[$e['currency'],$sign*$e['native_minor'],$sign*$e['base_minor']];
        }
        $zero=['sales'=>0,'service_cost'=>0,'commission'=>0,'profit'=>0];
        $total=$zero; $rows=[]; $groups=[]; $missing=false;
        foreach ($docs as $doc) {
            $name=$doc['service'];
            if ($service!=='' && $service!==$name) { continue; }
            $amount=$zero; $original=[];
            foreach ($doc['values'] as $key=>[$cur,$native,$booked]) {
                if ($cur===$view) { $amount[$key]=$native; }
                elseif ($view===$base) { $amount[$key]=$booked; }
                else {
                    if (($this->books->displayRate($view,$to)['effective'] ?? $to)>$to) { throw new \DomainException('No effective exchange rate for this date.'); }
                    $amount[$key]=$this->books->fromBase($booked,$view,$to);
                }
                $original[$key]=Amounts::display($native,$precision[$cur]).' '.$cur;
            }
            $amount['profit']=$amount['sales']-$amount['service_cost']+$amount['commission'];
            $groups[$name] ??= $zero;
            foreach ($amount as $key=>$n) { $total[$key]+=$n; $groups[$name][$key]+=$n; }
            $missing=$missing || $doc['missing'];
            $rows[]=$doc+['original'=>$original,'amount'=>$amount,'running'=>$total['profit']];
        }
        ksort($services); ksort($groups);
        return compact('services','groups','total','rows','missing');
    }
}
