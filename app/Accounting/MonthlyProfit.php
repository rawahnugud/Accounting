<?php
declare(strict_types=1);
namespace App\Accounting;

use PDO;
use DomainException;

/** A monthly partner calculation derives from immutable posted entries, never the ticket form's quoted amount. */
final class MonthlyProfit
{
    public function __construct(private PDO $db,private int $branch) {}
    private function rows(string $sql,array $args=[]): array
    {
        $q=$this->db->prepare($sql);$q->execute($args);return $q->fetchAll(PDO::FETCH_ASSOC);
    }
    public function month(string $month): array
    {
        if (preg_match('/\A(\d{4}-\d{2}-\d{2})\.\.(\d{4}-\d{2}-\d{2})\z/D',$month,$m)) {
            $from=Books::date($m[1]);$to=Books::date($m[2]);
            if ($from>$to) throw new DomainException('Choose a valid date range.');
            return [$from,$to];
        }
        if (!preg_match('/\A\d{4}-(0[1-9]|1[0-2])\z/D',$month)) {throw new DomainException('Choose a valid date range.');}
        $from=Books::date($month.'-01');
        $to=(new \DateTimeImmutable($from))->format('Y-m-t');
        return [$from,$to];
    }
    /** Canonicalize full months so existing monthly closes remain the same record. */
    public function periodKey(string $from,string $to):string
    {
        $from=Books::date($from);$to=Books::date($to);
        if ($from>$to) throw new DomainException('Choose a valid date range.');
        $month=substr($from,0,7);
        if ($this->month($month)===[$from,$to]) return $month;
        return $from.'..'.$to;
    }
    public function calculate(string $account,string $month,string $basis='profit'): array
    {
        if (!in_array($basis,['profit','commission'],true)) throw new DomainException('Choose a distribution basis.');
        if (!preg_match('/\A(customer|supplier):([1-9]\d*)\z/D',$account,$m)) {throw new DomainException('Choose a customer or supplier account.');}
        $party=$this->rows('SELECT p.*,c.reporting_currency AS base,v.decimals AS precision FROM parties p
            JOIN branches b ON b.id=p.branch_id JOIN companies c ON c.id=b.company_id
            JOIN currencies v ON v.code=c.reporting_currency WHERE p.branch_id=? AND p.kind=? AND p.id=?',[$this->branch,$m[1],$m[2]])[0]
            ?? throw new DomainException('Choose a customer or supplier account.');
        [$from,$to]=$this->month($month);$month=$this->periodKey($from,$to);
        $current=$this->existing($account,$month);
        // Preserve historical accrual closes; new closings only consume actually settled source documents.
        $currentId=($current&&$current['policy']==='settled')?(int)$current['id']:0;
        $candidates=$this->rows("SELECT d.id,d.day,d.kind,d.reference,d.related_id,n.label,d.reversal_of,
            COALESCE(SUM(CASE WHEN e.account='sales' THEN -e.base_minor ELSE 0 END),0) AS sales,
            COALESCE(SUM(CASE WHEN e.account='service_cost' THEN e.base_minor ELSE 0 END),0) AS cost,
            COALESCE(SUM(CASE WHEN e.account='commission' THEN -e.base_minor ELSE 0 END),0) AS commission,
            (SELECT s.close_id FROM profit_share_sources s WHERE s.document_id=d.id AND NOT EXISTS(SELECT 1 FROM profit_share_cancellations x WHERE x.close_id=s.close_id) LIMIT 1) AS allocated_close
            FROM documents d JOIN entries e ON e.document_id=d.id LEFT JOIN document_numbers n ON n.document_id=d.id
            WHERE d.branch_id=? AND d.day<=? AND d.reversal_of IS NULL AND NOT EXISTS(SELECT 1 FROM documents x WHERE x.reversal_of=d.id)
            AND d.kind IN ('sale','reissue','refund','legacy_ticket_cost','legacy_ticket_refund')
            AND e.account IN ('sales','service_cost','commission')
            AND EXISTS(SELECT 1 FROM entries a WHERE a.document_id=d.id AND a.account=?)
            GROUP BY d.id ORDER BY d.day,d.id",[$this->branch,$to,$account]);
        $settlement=new ProfitSettlement($this->db,$this->branch);
        $all=[];$families=[];$rows=[];$pending=[];$earlier=0;$earliest=null;$alreadyAllocated=0;
        foreach($candidates as $row) {
            $id=(int)$row['id'];$row['id']=$id;
            foreach(['sales','cost','commission'] as $k)$row[$k]=(int)$row[$k];
            $row['allocated_close']=(int)$row['allocated_close'];
            $row['settlement']=$settlement->inspect($row,$to);
            if(str_starts_with($row['kind'],'legacy_')){$row['settlement']['valid']=false;$row['settlement']['settled']=false;}
            $row['fx']=$row['settlement']['fx'];$row['profit']=$row['sales']-$row['cost']+$row['commission']+$row['fx'];
            $row['family']=$settlement->root($row);
            $all[$id]=$row;
            if($row['family']&&($row['allocated_close']===0||$row['allocated_close']===$currentId))$families[$row['family']][]=$id;
        }
        // Do not distribute a settled original if a known, unallocated refund/reissue on that ticket is still open.
        // A supplier-facing close cannot silently omit an unallocated related operation with a different supplier;
        // that complete ticket family is available from the customer's account instead.
        $outside=[];
        if(str_starts_with($account,'supplier:'))foreach($families as $root=>$ids) {
            $family=$this->rows("WITH RECURSIVE chain(id) AS (
                SELECT ? UNION SELECT d.id FROM documents d JOIN chain c ON d.related_id=c.id
                WHERE d.branch_id=? AND d.kind IN ('reissue','refund') AND d.day<=?
            ) SELECT d.id FROM chain c JOIN documents d ON d.id=c.id WHERE d.day<=? AND d.reversal_of IS NULL
                AND NOT EXISTS(SELECT 1 FROM documents x WHERE x.reversal_of=d.id)
                AND NOT EXISTS(SELECT 1 FROM profit_share_sources s WHERE s.document_id=d.id AND s.close_id<>? AND NOT EXISTS(SELECT 1 FROM profit_share_cancellations x WHERE x.close_id=s.close_id))",[$root,$this->branch,$to,$to,$currentId]);
            foreach($family as $f)if(!isset($all[(int)$f['id']])){$outside[$root]=true;break;}
        }
        $visited=[];
        foreach($all as $id=>$row) {
            if(isset($visited[$id]))continue;
            $stack=[$id];$group=[];$valid=true;$settled=true;$allocated=false;$on='';$net=0;$containsCurrent=false;
            while($stack) {
                $next=array_pop($stack);
                if(isset($visited[$next]))continue;
                $visited[$next]=true;
                if(!isset($all[$next])){$valid=false;continue;}
                $r=$all[$next];$group[$next]=$r;$valid=$valid&&$r['settlement']['valid']&&!isset($outside[$r['family']]);$settled=$settled&&$r['settlement']['settled'];
                $allocated=$allocated||($r['allocated_close']!==0&&$r['allocated_close']!==$currentId);
                $containsCurrent=$containsCurrent||($currentId!==0&&$r['allocated_close']===$currentId);
                $on=max($on,$r['settlement']['on']);$net+=$r['profit'];
                foreach($r['settlement']['connected'] as $other){if(!isset($all[$other])||($all[$other]['allocated_close']!==0&&$all[$other]['allocated_close']!==$currentId))$valid=false;$stack[]=$other;}
                if($r['allocated_close']===0||$r['allocated_close']===$currentId)foreach($families[$r['family']]??[] as $other)$stack[]=$other;
            }
            if($allocated){$alreadyAllocated+=count($group);continue;}
            if(!$valid||!$settled) {
                foreach($group as $r){$r['settlement']['valid']=$valid&&$r['settlement']['valid'];$pending[]=$r;}
                continue;
            }
            // Settlement date controls inclusion, including old sales paid during this period.
            // Previously unallocated loss/negative adjustments continue to offset later gains.
            if($on<$from&&!$containsCurrent&&$net>=0){$earlier+=count($group);$earliest=$earliest===null?$on:min($earliest,$on);continue;}
            foreach($group as $r){$r['settled_on']=$on;$r['carry_forward']=$on<$from||$r['day']<$from;unset($r['allocated_close']);$rows[]=$r;}
        }
        usort($rows,static fn($a,$b)=>[$a['settled_on'],$a['id']]<=>[$b['settled_on'],$b['id']]);
        $totals=['sales'=>0,'cost'=>0,'commission'=>0,'fx'=>0,'profit'=>0];
        foreach($rows as $row)foreach(array_keys($totals) as $k)$totals[$k]+=$row[$k];
        // Commission-only distributions must never exceed the actual realized trading profit.
        $distributable=$basis==='commission'?min($totals['commission'],$totals['profit']):$totals['profit'];
        return compact('party','account','month','from','to','rows','totals','basis','distributable','pending','earlier','earliest','alreadyAllocated');
    }
    /** Deterministic minor-unit rounding. Company receives the undistributed fraction and any tie-breaking remainder. */
    public function split(int $profit,array $percentages): array
    {
        if ($profit<0) {throw new DomainException('A loss cannot be distributed.');}
        if (count($percentages)>20) {throw new DomainException('Choose at most 20 beneficiaries.');}
        $total=0;$shares=[];$given=0;
        foreach($percentages as $beneficiary=>$percent) {
            $bp=Amounts::parse((string)$percent,2);
            if ($bp<=0||$bp>10000||$total+$bp>10000) {throw new DomainException('Share percentages must be positive and total no more than 100%.');}
            $total+=$bp;
            // Cumulative targets ensure that total shares never exceed the exact distributable amount, even when rounded.
            $target=Amounts::ratio($profit,$total,10000);
            $shares[$beneficiary]=['basis_points'=>$bp,'amount'=>$target-$given];$given=$target;
        }
        return ['shares'=>$shares,'retained'=>$profit-$given,'allocated'=>$given,'allocated_basis_points'=>$total];
    }
    public function existing(string $account,string $month): ?array
    {
        $month=$this->periodKey(...$this->month($month));
        $close=$this->rows('SELECT c.*,u.name AS creator FROM profit_share_closes c JOIN users u ON u.id=c.created_by WHERE c.branch_id=? AND c.account=? AND c.month=? AND NOT EXISTS(SELECT 1 FROM profit_share_cancellations x WHERE x.close_id=c.id)',[$this->branch,$account,$month])[0]??null;
        if (!$close) return null;
        $close['allocations']=$this->rows("SELECT a.*,o.outstanding_minor FROM profit_share_allocations a
            LEFT JOIN open_items o ON o.id=a.obligation_id AND o.account=a.recipient WHERE close_id=? ORDER BY a.recipient",[$close['id']]);
        foreach ($close['allocations'] as &$a) {
            // A reversed obligation is not a payment; expose it for review rather than silently reporting paid.
            $a['reversed']=$a['obligation_id']&&(bool)$this->rows('SELECT id FROM documents WHERE reversal_of=?',[$a['obligation_id']]);
            $a['outstanding_minor']=$a['outstanding_minor']===null?0:abs((int)$a['outstanding_minor']);
        }
        unset($a);
        return $close;
    }
    public function allocationPreview(array $calc,array $percentages,int $actor):array
    {
        $profit=(int)$calc['distributable'];
        foreach ($calc['rows'] as $row) {
            if (str_starts_with($row['kind'],'legacy_')) throw new DomainException('Imported profit entries require reconciliation before distribution.');
        }
        // Zero or negative months are closed without allocating a loss to people.
        if ($profit<=0) {
            if ($percentages) throw new DomainException('A non-positive month cannot be distributed.');
            return ['shares'=>[],'retained'=>0,'allocated'=>0,'allocated_basis_points'=>0];
        }
        if (!$percentages) throw new DomainException('Choose recipients and allocate 100% of the profit.');
        $split=$this->split($profit,$percentages);
        if ($split['allocated_basis_points']!==10000) throw new DomainException('The selected percentages must total exactly 100%.');
        $book=new Books($this->db,$this->branch,$actor);
        $retained=0;
        foreach ($split['shares'] as $key=>&$share) {
            if ($key==='midnight') {
                $retained=$share['amount'];
                $share+=['recipient'=>'midnight','name'=>'Midnight retained profit','currency'=>$calc['party']['base'],'precision'=>(int)$calc['party']['precision'],'native'=>$share['amount']];
                continue;
            }
            if (!preg_match('/\A(creditor|customer):([1-9]\d*)\z/D',(string)$key,$m)) throw new DomainException('Choose a customer or commission payable account.');
            $party=$this->rows("SELECT p.id,p.name,p.currency,c.decimals FROM parties p JOIN currencies c ON c.code=p.currency WHERE p.branch_id=? AND p.kind=? AND p.id=?",[$this->branch,$m[1],$m[2]])[0]??null;
            if (!$party) throw new DomainException('Choose a customer or commission payable account.');
            $native=$book->fromBase($share['amount'],$party['currency'],$calc['to']);
            if ($share['amount']>0 && $native===0) throw new DomainException('One share is too small in the recipient currency.');
            if ($party['currency']!==$calc['party']['base'] && !$this->rows('SELECT r.rate FROM rates r JOIN branches b ON b.id=r.branch_id JOIN branches me ON me.company_id=b.company_id WHERE me.id=? AND r.currency=? AND r.effective<=? LIMIT 1',[$this->branch,$party['currency'],$calc['to']])) {
                throw new DomainException('Set an exchange rate on or before the month end for the recipient currency.');
            }
            $share+=['recipient'=>$key,'name'=>$party['name'],'currency'=>$party['currency'],'precision'=>(int)$party['decimals'],'native'=>$native,'id'=>(int)$party['id'],'kind'=>$m[1]];
        }
        unset($share);
        $split['retained']=$retained;$split['allocated']=$profit-$retained;
        return $split;
    }
    public function signature(array $calc,array $allocation):string
    {
        return hash('sha256',json_encode([$calc['account'],$calc['month'],$calc['party']['base'],$calc['basis'],$calc['distributable'],$calc['rows'],$calc['totals'],$allocation],JSON_THROW_ON_ERROR));
    }
    /** Reopen an unpaid close by posting reversals, never by deleting history or modifying allocations. */
    public function reopen(string $account,string $month,string $reason,int $actor):void
    {
        if (trim($reason)===''||mb_strlen($reason)>500) throw new DomainException('Enter a correction reason (maximum 500 bytes).');
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $a=$this->rows('SELECT a.delegate_id,u.is_admin,s.role FROM users u LEFT JOIN profit_share_access a ON a.singleton=1 LEFT JOIN branch_staff s ON s.user_id=u.id AND s.branch_id=? WHERE u.id=?',[$this->branch,$actor])[0]??null;
            if (!$a||!$a['is_admin']) throw new DomainException('Only an administrator can reopen a profit close.');
            $c=$this->existing($account,$month)??throw new DomainException('Choose a closed month.');
            [, $to]=$this->month($month);
            $closed=$this->rows('SELECT closed_through FROM periods WHERE branch_id=?',[$this->branch])[0]['closed_through']??'';
            if ($to<=$closed) throw new DomainException('The fiscal period is already closed. Record an authorized adjustment instead.');
            $book=new Books($this->db,$this->branch,$actor);$reversals=[];
            foreach ($c['allocations'] as $share) {
                if (!$share['obligation_id']) continue;
                if ($share['reversed']||$share['outstanding_minor']!==(int)$share['native_minor']) throw new DomainException('A paid or modified distribution cannot be reopened. Review an adjustment instead.');
                $reversals[]=$book->postProfitShareWithinTransaction(['kind'=>'reverse','related'=>(int)$share['obligation_id'],'day'=>$to,'reference'=>'Reopen PS-'.$c['id'],'note'=>$reason,'request_key'=>(string)\Symfony\Component\Uid\Uuid::v4()])['id'];
            }
            $this->db->prepare('INSERT INTO profit_share_cancellations(close_id,reversed_documents,reason,created_by) VALUES (?,?,?,?)')->execute([$c['id'],json_encode($reversals,JSON_THROW_ON_ERROR),$reason,$actor]);
            $this->db->prepare('INSERT INTO audit_events(user_id,action,detail) VALUES(?,?,?)')->execute([$actor,'Reopen profit sharing','PS-'.$c['id'].' · '.$reason]);
            $this->db->exec('COMMIT');
        }catch(\Throwable $e){$this->db->exec('ROLLBACK');throw $e;}
    }
    /** Compute again under the SQLite lock, then create all commission liabilities and the immutable close together. */
    public function close(string $account,string $month,array $percentages,string $signature,int $actor,string $basis='profit'):int
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $access=$this->rows('SELECT a.delegate_id,u.is_admin,s.role FROM users u LEFT JOIN profit_share_access a ON a.singleton=1 LEFT JOIN branch_staff s ON s.user_id=u.id AND s.branch_id=? WHERE u.id=?',[$this->branch,$actor])[0]??null;
            if (!$access||(!$access['is_admin']&&((int)$access['delegate_id']!==$actor||$access['role']!=='cashier'))) throw new DomainException('Profit sharing access required.');
            $month=$this->periodKey(...$this->month($month));
            $already=$this->existing($account,$month);
            if ($already) throw new DomainException('This account and month are already closed.');
            $calc=$this->calculate($account,$month,$basis);
            if ($calc['to']>=date('Y-m-d')) throw new DomainException('The closing date must be before today.');
            if (!$calc['rows']) throw new DomainException('No fully settled transactions in this period.');
            if ($calc['distributable']<=0) throw new DomainException('No positive settled profit to distribute. Losses remain available to offset future profits.');
            $allocation=$this->allocationPreview($calc,$percentages,$actor);
            if (!hash_equals($this->signature($calc,$allocation),$signature)) throw new DomainException('The figures changed. Review the calculated shares again.');
            // Never distribute the same posted sale twice via a customer close and a supplier close.
            foreach ($calc['rows'] as $row) {
                if ($this->rows('SELECT close_id FROM profit_share_sources s WHERE document_id=? AND NOT EXISTS(SELECT 1 FROM profit_share_cancellations x WHERE x.close_id=s.close_id)',[$row['id']])) throw new DomainException('Some entries are already included in another profit close.');
            }
            $closed=$this->rows('SELECT closed_through FROM periods WHERE branch_id=?',[$this->branch])[0]['closed_through']??'';
            if ($calc['to']<=$closed) throw new DomainException('The fiscal period is already closed. Record an authorized adjustment instead.');
            $t=$calc['totals'];$base=$calc['party']['base'];
            $this->db->prepare('INSERT INTO profit_share_closes(branch_id,account,account_name,month,currency,sales_minor,cost_minor,commission_minor,profit_minor,basis,distributable_minor,retained_minor,snapshot,created_by,policy,fx_minor) VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)')
                ->execute([$this->branch,$account,$calc['party']['name'],$month,$base,$t['sales'],$t['cost'],$t['commission'],$t['profit'],$basis,$calc['distributable'],$allocation['retained'],json_encode($calc['rows'],JSON_THROW_ON_ERROR),$actor,'settled',$t['fx']]);
            $id=(int)$this->db->lastInsertId();
            $source=$this->db->prepare('INSERT INTO profit_share_sources VALUES(?,?)');
            $dependencies=$this->db->prepare('INSERT OR IGNORE INTO profit_share_dependencies VALUES(?,?)');
            foreach ($calc['rows'] as $row) {
                $source->execute([$id,$row['id']]);
                foreach($row['settlement']['deps'] as $dependency)$dependencies->execute([$id,$dependency]);
            }
            $book=new Books($this->db,$this->branch,$actor);
            $insert=$this->db->prepare('INSERT INTO profit_share_allocations(close_id,recipient,recipient_name,basis_points,base_minor,native_minor,currency,obligation_id) VALUES (?,?,?,?,?,?,?,?)');
            foreach ($allocation['shares'] as $share) {
                $doc=null;
                if ($share['recipient']!=='midnight'&&$share['amount']>0) {
                    $doc=$book->postProfitShareWithinTransaction(['kind'=>$share['kind']==='customer'?'profit_share_credit':'liability',$share['kind']=>$share['id'],'amount'=>Amounts::format($share['amount'],(int)$calc['party']['precision']),
                        'currency'=>$base,'day'=>$calc['to'],'reference'=>'PS-'.$id,'category'=>'Profit-sharing commissions','request_key'=>(string)\Symfony\Component\Uid\Uuid::v4()])['id'];
                    $native=$this->rows('SELECT native_minor FROM entries WHERE document_id=? AND account=?',[$doc,$share['recipient']])[0]['native_minor']??null;
                    if ($native===null||-(int)$native!==$share['native']) throw new DomainException('Recipient conversion changed. Review the shares again.');
                }
                $insert->execute([$id,$share['recipient'],$share['name'],$share['basis_points'],$share['amount'],$share['native'],$share['currency'],$doc]);
            }
            $this->db->prepare('INSERT INTO audit_events(user_id,action,detail) VALUES(?,?,?)')->execute([$actor,'Close profit sharing','PS-'.$id.' · '.$month]);
            $this->db->exec('COMMIT');return $id;
        } catch (\Throwable $e) {$this->db->exec('ROLLBACK');throw $e;}
    }
}
