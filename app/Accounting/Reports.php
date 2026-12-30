<?php
declare(strict_types=1);
namespace App\Accounting;

use PDO;

final class Reports
{
    public function __construct(private PDO $db) {}

    /**
     * Period performance and cash flows use movements. The balance sheet is cumulative through the end date.
     * $value(currency,native,base) gives the amount shown in the chosen total currency; by default the booked reporting amount.
     * $account limits profit, profitability and cash movements to documents that touch that account (for example customer:4).
     */
    public function statements(int $branch,string $from,string $to,string $group,?callable $value=null,string $account=''): array
    {
        $value ??= static fn(string $currency,int $native,int $base):int=>$base;
        $only=$account==='' ? '' : ' AND number IN (SELECT \'D-\'||document_id FROM entries WHERE account=?)';
        $onlyDoc=$account==='' ? '' : ' AND d.id IN (SELECT document_id FROM entries WHERE account=?)';
        $extra=$account==='' ? [] : [$account];
        $dimensions=[
            'service'=>'COALESCE(original.details,d.details)',
            'airline'=>'COALESCE(original.details,d.details)',
            'employee'=>'u.name',
            'supplier'=>"(SELECT GROUP_CONCAT(p.name,', ') FROM entries a JOIN parties p ON p.id=CAST(substr(a.account,10) AS INTEGER) AND a.account IN ('supplier:'||p.id,'creditor:'||p.id) WHERE a.document_id=COALESCE(d.reversal_of,d.id))",
            'customer'=>"(SELECT GROUP_CONCAT(p.name,', ') FROM entries a JOIN parties p ON p.id=CAST(substr(a.account,10) AS INTEGER) AND a.account='customer:'||p.id WHERE a.document_id=COALESCE(d.reversal_of,d.id))"
        ];
        $group=isset($dimensions[$group])?$group:'service';
        $dimension=$dimensions[$group];
        $rows=function(string $sql,array $args):array {
            $q=$this->db->prepare($sql); $q->execute($args); return $q->fetchAll(PDO::FETCH_ASSOC);
        };
        // Every figure is kept twice: per currency in native amounts (dual), and as the total in the chosen currency.
        $dual=['profit'=>[],'sheet'=>[],'flows'=>[]];
        $currencies=[];
        $add=function(string $part,string $label,string $currency,int $native) use (&$dual,&$currencies):void {
            $currencies[$currency]=true;
            $dual[$part][$label][$currency]=($dual[$part][$label][$currency] ?? 0)+$native;
        };
        $profit=[];
        foreach ($rows("SELECT account,currency,SUM(native_minor) AS native,SUM(base_minor) AS amount FROM ledger WHERE branch_id=? AND day BETWEEN ? AND ?
            AND account IN ('sales','service_cost','commission','salary_expense','depreciation_expense','fx')$only GROUP BY account,currency",[$branch,$from,$to,...$extra]) as $r) {
            $profit[$r['account']]=($profit[$r['account']] ?? 0)-$value($r['currency'],(int)$r['native'],(int)$r['amount']);
            $add('profit',$r['account'],$r['currency'],-(int)$r['native']);
        }
        // Split other expenses by the category saved on fee and creditor obligation documents; a reversal uses its original's category.
        foreach ($rows("SELECT COALESCE(o.details,d.details) AS details,e.currency,SUM(e.native_minor) AS native,SUM(e.base_minor) AS amount FROM entries e JOIN documents d ON d.id=e.document_id
            LEFT JOIN documents o ON o.id=d.reversal_of WHERE d.branch_id=? AND d.day BETWEEN ? AND ? AND e.account='expense'$onlyDoc GROUP BY 1,2",[$branch,$from,$to,...$extra]) as $r) {
            $label=(json_decode($r['details'],true)['category'] ?? '') ?: 'expense';
            $profit[$label]=($profit[$label] ?? 0)-$value($r['currency'],(int)$r['native'],(int)$r['amount']);
            $add('profit',$label,$r['currency'],-(int)$r['native']);
        }
        $classification=new Classification($this->db);
        $balances=$classification->balances($branch,$to);
        $classified=$classification->classify($branch,$to,$balances);
        $sections=[
            'Current assets'=>['Cash','Receivables','Staff advances','Supplier prepayments','Other receivables'],
            'Non-current assets'=>['Fixed assets','Accumulated depreciation','Other non-current assets'],
            'Current liabilities'=>['Customer deposits','Supplier payables','Creditor obligations','Payroll payable','Overdrawn cash accounts','Other current liabilities'],
            'Non-current liabilities'=>['Long-term obligations'],
            'Equity'=>['Owner equity','Accumulated earnings'],
        ];
        $sheet=array_fill_keys(array_merge(...array_values($sections)),0);
        $reviewRequired=[];
        $put=function(string $label,string $currency,int $native,int $shown) use (&$sheet,$add):void {
            $sheet[$label]+=$shown;
            if ($native) { $add('sheet',$label,$currency,$native); }
        };
        foreach ($balances as $r) {
            $native=(int)$r['native']; $amount=$value($r['currency'],$native,(int)$r['amount']);
            $kind=Classification::kind($r['account']);
            $c=$classified[$r['account'].'@'.$r['currency']] ?? null;
            if (!$c) {
                $put($kind==='equity'?'Owner equity':'Accumulated earnings',$r['currency'],-$native,-$amount);
                continue;
            }
            $sign=$c['side']==='assets'?1:-1;
            if ($c['needs_review']) { $reviewRequired[]=$r['account']; }
            if ($c['fixed']) {
                $put($kind==='asset'?'Fixed assets':'Accumulated depreciation',$r['currency'],$native,$amount);
                continue;
            }
            $long=$value($r['currency'],$c['long_native'],$c['long_base']);
            if ($c['long_native'] || $c['long_base']) {
                $put($sign===1?'Other non-current assets':'Long-term obligations',$r['currency'],$sign*$c['long_native'],$sign*$long);
            }
            $label=$sign===1 ? match($kind) {
                'cash'=>'Cash','customer'=>'Receivables','supplier'=>'Supplier prepayments','advance'=>'Staff advances',default=>'Other receivables'
            } : match($kind) {
                'cash'=>'Overdrawn cash accounts','customer'=>'Customer deposits','supplier'=>'Supplier payables','creditor'=>'Creditor obligations',
                'employee'=>'Payroll payable',default=>'Other current liabilities'
            };
            $put($label,$r['currency'],$sign*$c['current_native'],$sign*($amount-$long));
        }
        // Sum only the actual leaf accounts; never count subtotals twice.
        $ordered=[]; $sectionTotals=[];
        foreach ($sections as $section=>$labels) {
            $sectionTotal=0;
            foreach ($labels as $label) { $ordered[$label]=$sheet[$label]; $sectionTotal+=$sheet[$label]; }
            $sectionTotals[$section]=$sectionTotal;
            $ordered['Total '.strtolower($section)]=$sectionTotal;
            if ($section==='Non-current assets') { $ordered['Total assets']=$sectionTotals['Current assets']+$sectionTotal; }
        }
        $assets=$ordered['Total assets'];
        $ordered['Total liabilities']=$sectionTotals['Current liabilities']+$sectionTotals['Non-current liabilities'];
        $claims=$ordered['Total liabilities']+$sectionTotals['Equity'];
        $ordered['Total liabilities and equity']=$claims;
        if ($assets!==$claims) { $ordered['Unbalanced difference']=$assets-$claims; }
        $sheet=$ordered;
        $reviewRequired=array_values(array_unique($reviewRequired));
        $flows=[];
        foreach ($rows("SELECT kind,currency,SUM(native_minor) AS native,SUM(base_minor) AS amount FROM ledger WHERE branch_id=? AND day BETWEEN ? AND ? AND account LIKE 'cash:%'$only GROUP BY kind,currency",[$branch,$from,$to,...$extra]) as $r) {
            $flows[$r['kind']]=($flows[$r['kind']] ?? 0)+$value($r['currency'],(int)$r['native'],(int)$r['amount']);
            $add('flows',$r['kind'],$r['currency'],(int)$r['native']);
        }
        $currencies=array_keys($currencies);
        sort($currencies);
        $grouped=[];
        foreach ($rows("SELECT COALESCE(NULLIF($dimension,''),'Unspecified') AS label,e.account,e.currency,SUM(e.native_minor) AS native,SUM(e.base_minor) AS base
            FROM documents d JOIN entries e ON e.document_id=d.id JOIN users u ON u.id=d.user_id
            LEFT JOIN documents original ON original.id=d.reversal_of
            WHERE d.branch_id=? AND d.day BETWEEN ? AND ? AND e.account IN ('sales','service_cost','commission')$onlyDoc GROUP BY label,e.account,e.currency",[$branch,$from,$to,...$extra]) as $r) {
            $label=in_array($group,['service','airline'],true) ? ((json_decode($r['label'],true)[$group] ?? '') ?: 'Unspecified') : $r['label'];
            $grouped[$label] ??= ['label'=>$label,'sales'=>0,'cost'=>0,'commission'=>0];
            $v=$value($r['currency'],(int)$r['native'],(int)$r['base']);
            if ($r['account']==='service_cost') { $grouped[$label]['cost']+=$v; } else { $grouped[$label][$r['account']]-=$v; }
        }
        ksort($grouped);
        $performance=array_values($grouped);
        $exposure=$rows('SELECT currency,SUM(native_minor) AS native,SUM(base_minor) AS base FROM ledger WHERE branch_id=? AND day<=? AND instr(account,\':\')>0 GROUP BY currency',[$branch,$to]);
        foreach ($exposure as &$r) { $r['base']=$value($r['currency'],(int)$r['native'],(int)$r['base']); } unset($r);
        return compact('group','profit','sheet','flows','performance','exposure','dual','currencies','sections','reviewRequired');
    }

    /** Open customer and supplier items by days past due. Supplier amounts are shown as positive payables. */
    public function aging(int $branch,string $today): array
    {
        $q=$this->db->prepare("SELECT account,currency,due,outstanding_minor FROM open_items WHERE branch_id=? AND outstanding_minor<>0
            AND (account LIKE 'customer:%' OR account LIKE 'supplier:%') ORDER BY account");
        $q->execute([$branch]);
        $now=new \DateTimeImmutable($today);
        $aging=[];
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $gap=(new \DateTimeImmutable($r['due']))->diff($now);
            $days=$gap->invert ? -$gap->days : $gap->days;
            $bucket=match(true) {$days<=0=>0,$days<=30=>1,$days<=60=>2,$days<=90=>3,default=>4};
            $amount=(str_starts_with($r['account'],'supplier:') ? -1 : 1)*(int)$r['outstanding_minor'];
            $aging[$r['account']] ??= ['account'=>$r['account'],'currency'=>$r['currency'],'buckets'=>[0,0,0,0,0],'total'=>0,'unapplied'=>0];
            if ($amount>0) { $aging[$r['account']]['buckets'][$bucket]+=$amount; } else { $aging[$r['account']]['unapplied']-=$amount; }
            $aging[$r['account']]['total']+=$amount;
        }
        // Payments and credits not yet matched settle the oldest amounts first; any excess shows as a credit in the first column.
        foreach ($aging as &$row) {
            for ($i=4; $i>=0 && $row['unapplied']>0; $i--) {
                $used=min($row['buckets'][$i],$row['unapplied']);
                $row['buckets'][$i]-=$used;
                $row['unapplied']-=$used;
            }
            $row['buckets'][0]-=$row['unapplied'];
            unset($row['unapplied']);
        } unset($row);
        return array_values($aging);
    }
}
