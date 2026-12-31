<?php
declare(strict_types=1);
namespace App\Accounting;

use DomainException;
use PDO;

/** Read-only projections. Native balances stay in each account's own currency. */
final class WorkPanels
{
    public function __construct(private PDO $db, private Books $books, private int $branch, private array $prec) {}

    private function show(int $n,string $c): string
    {
        return Amounts::display($n,$this->prec[$c]);
    }

    private function equivalent(array $parts,string $view,string $to): ?string
    {
        $sum=0;
        try {
            foreach ($parts as $c=>$n) {
                if ($n) { $sum+=$this->books->currentEquivalent($n,$c,$view,$to); }
            }
        } catch (DomainException) { return null; }
        return $this->show($sum,$view);
    }

    // Match the account statement closing balance, but count only unreversed activity in period metrics.
    private function activity(string $kind,string $from,string $to): array
    {
        return $this->books->rows("SELECT e.account,e.currency,e.native_minor AS n,d.day,d.kind,d.id,CASE WHEN d.kind='payroll' THEN d.details END AS details
            FROM entries e JOIN documents d ON d.id=e.document_id
            WHERE d.branch_id=? AND e.account LIKE ? AND d.day BETWEEN ? AND ?
            AND d.reversal_of IS NULL AND NOT EXISTS(SELECT 1 FROM documents x WHERE x.reversal_of=d.id AND x.day<=?)
            ORDER BY d.day DESC,d.id DESC",[$this->branch,$kind.':%',$from,$to,$to]);
    }

    public function directory(string $kind,array $accounts,array $parties,string $from,string $to,string $view): array
    {
        $data=(new StatementOverview($this->books))->read($this->branch,$accounts,$parties,$this->prec,$to,$view);
        $clients=$kind==='customer';
        $net=$opening=$moves=$recent=$due=$bands=$totals=[];
        // Open items are a current snapshot, never apply today's allocations to a historical closing.
        $aging=$clients && $to===date('Y-m-d');
        if ($aging) {
            foreach ((new Reports($this->db))->aging($this->branch,$to) as $a) {
                if (!isset($accounts[$a['account']])) { continue; }
                $due[$a['account']]=array_sum(array_slice($a['buckets'],1));
                foreach ($a['buckets'] as $i=>$v) {
                    $c=$a['currency'];
                    $bands[$i][$c]=($bands[$i][$c] ?? 0)+max(0,$v);
                }
            }
        }
        if (!$clients) {
            foreach ($this->books->rows("SELECT account,SUM(native_minor) AS n FROM ledger WHERE branch_id=? AND account LIKE 'creditor:%' AND day<? GROUP BY account",[$this->branch,$from]) as $r) {
                $opening[$r['account']]=(int)$r['n'];
            }
        }
        foreach ($this->activity($kind,$from,$to) as $r) {
            $k=$r['account']; $c=$r['currency']; $n=(int)$r['n'];
            if (!isset($accounts[$k]) || $accounts[$k]['currency']!==$c) { continue; }
            if ($clients && $r['kind']==='receipt') {
                $totals['in'][$c]=($totals['in'][$c] ?? 0)-$n;
                if (count($recent)<5) { $recent[]=['name'=>$accounts[$k]['name'],'day'=>$r['day'],'id'=>$r['id'],'amount'=>$this->show(-$n,$c).' '.$c,'key'=>$k]; }
            } elseif (!$clients) {
                $slot=match($r['kind']) {
                    'repayment'=>'in','sale','reissue','refund'=>'used',default=>null
                };
                if ($slot) { $moves[$k][$slot]=($moves[$k][$slot] ?? 0)+($slot==='in'?$n:-$n); }
            }
        }
        foreach ($data['rows'] as &$row) {
            $k=$row['key']; $c=$row['currency'];
            $net[$c]=($net[$c] ?? 0)+($row['status']==='In credit'?-1:1)*$row['native'];
            $row['late']=($due[$k] ?? 0)>0;
            $row['places']=$this->prec[$c];
            foreach (['opening'=>$opening[$k] ?? 0,'in'=>$moves[$k]['in'] ?? 0,'used'=>$moves[$k]['used'] ?? 0,'due'=>$due[$k] ?? 0] as $key=>$value) {
                $row[$key]=$this->show($value,$c);
                if (!$clients || $key==='due') { $totals[$key][$c]=($totals[$key][$c] ?? 0)+$value; }
            }
        } unset($row);
        $metrics=[];
        foreach (['due','in','used'] as $key) { $metrics[$key]=$this->equivalent($totals[$key] ?? [],$view,$to); }
        $bars=[];
        if ($aging) {
            foreach (['Current','1–30 days','31–60 days','61–90 days','Over 90 days'] as $i=>$label) {
                $bars[$label]=$this->equivalent($bands[$i] ?? [],$view,$to);
            }
        }
        foreach ($net as $c=>$v) { $net[$c]=$this->show($v,$c); }
        return $data+compact('net','recent','metrics','aging','bars');
    }

    public function payroll(array $parties,string $month,bool $admin): array
    {
        if (!preg_match('/^[1-9]\d{3}-(0[1-9]|1[0-2])$/D',$month)) { $month=date('Y-m'); }
        $from=$month.'-01'; $to=(new \DateTimeImmutable($from))->format('Y-m-t');
        $terms=array_column($this->books->rows('SELECT t.* FROM employee_terms t JOIN parties p ON p.id=t.employee_id WHERE p.branch_id=?',[$this->branch]),null,'employee_id');
        $balance=array_column($this->books->rows("SELECT account,SUM(native_minor) AS n FROM ledger WHERE branch_id=? AND day<=? AND (account LIKE 'employee:%' OR account LIKE 'advance:%') GROUP BY account",[$this->branch,$to]),'n','account');
        $moves=$receipts=$rows=$totals=[];
        $leave=$admin ? $this->books->rows("SELECT p.name,l.starts,l.ends,l.state FROM staff_leave l JOIN parties p ON p.id=l.employee_id
            WHERE p.branch_id=? AND l.starts<=? AND l.ends>=? ORDER BY l.starts",[$this->branch,$to,$from]) : [];
        foreach ($this->activity('employee',$from,$to) as $r) {
            $k=$r['account']; $type=$r['kind'];
            if (!in_array($type,['payroll','recovery','salary_payment'],true)) { continue; }
            $moves[$k][$type]=($moves[$k][$type] ?? 0)+(int)$r['n'];
            if ($type==='payroll') {
                // The payroll entry is net of ordinary deductions. Restore those in the original salary currency only.
                $details=json_decode($r['details'] ?? '{}',true) ?: [];
                $source=$details['source'] ?? $r['currency'];
                $gross=-(int)$r['n'];
                if (isset($this->prec[$source],$details['salary'])) {
                    try {
                        $gross=Amounts::parse((string)$details['salary'],$this->prec[$source])
                            +Amounts::parse(($details['allowance'] ?? '') ?: '0',$this->prec[$source]);
                    } catch (DomainException) { $source=$r['currency']; }
                } else { $source=$r['currency']; }
                $totals['gross'][$source]=($totals['gross'][$source] ?? 0)+$gross;
            }
            if ($type==='salary_payment') { $receipts[$k]??=$r['id']; }
        }
        $paid=$posted=0;
        foreach ($parties as $p) {
            if ($p['kind']!=='employee') { continue; }
            $id=$p['id']; $k='employee:'.$id; $c=$p['currency'];
            $owe=max(0,-($balance[$k] ?? 0)); $advance=$balance['advance:'.$id] ?? 0;
            if ($p['archived'] && !$owe && !$advance && !isset($moves[$k])) { continue; }
            $totals['gross'][$c]??=0;
            $salary=-($moves[$k]['payroll'] ?? 0); $recovery=$moves[$k]['recovery'] ?? 0;
            $payment=$moves[$k]['salary_payment'] ?? 0;
            if ($salary>0) { $posted++; if (!$owe) { $paid++; } }
            $row=['id'=>$id,'name'=>$p['name'],'currency'=>$c,'job'=>$terms[$id]['job_title'] ?? '',
                'receipt'=>$receipts[$k] ?? null,'archived'=>$p['archived'],'status'=>$owe?'Pending':($salary || $payment?'Settled':'No accrual')];
            foreach (['salary'=>$salary,'recovery'=>$recovery,'paid'=>$payment,'net'=>$salary-$recovery,'due'=>$owe,'advance'=>$advance] as $key=>$n) {
                $row[$key]=$this->show($n,$c);
                $totals[$key][$c]=($totals[$key][$c] ?? 0)+$n;
            }
            $rows[]=$row;
        }
        foreach ($totals as &$values) { foreach ($values as $c=>&$v) { $v=$this->show($v,$c); } unset($v); } unset($values);
        return compact('leave','month','rows','totals','paid','posted','to');
    }

    public function salesTrend(string $from,string $to,string $filter,callable $convert,string $view): array
    {
        $months=[];
        $end=new \DateTimeImmutable(substr($to,0,7).'-01');
        for ($i=5;$i>=0;$i--) {
            $key=$end->modify("-$i months")->format('Y-m');
            if ($key>=substr($from,0,7)) { $months[$key]=0; }
        }
        $only=$filter===''?'':" AND number IN (SELECT 'D-'||document_id FROM entries WHERE account=?)";
        foreach ($this->books->rows("SELECT substr(day,1,7) AS m,currency,SUM(native_minor) AS n,SUM(base_minor) AS b FROM ledger
            WHERE branch_id=? AND day BETWEEN ? AND ? AND account='sales'$only GROUP BY m,currency",
            [$this->branch,max($from,array_key_first($months).'-01'),$to,...($filter===''?[]:[$filter])]) as $r) {
            $months[$r['m']]-=$convert($r['currency'],(int)$r['n'],(int)$r['b']);
        }
        $peak=max(1,...array_values(array_map('abs',$months)));
        foreach ($months as &$n) { $n=['amount'=>$this->show($n,$view),'height'=>round(abs($n)*100/$peak),'negative'=>$n<0]; }
        return $months;
    }
}
