<?php
declare(strict_types=1);
namespace App\Accounting;

use PDO;
use DomainException;
use Symfony\Component\Uid\Uuid;

/** Attribution is deliberately explicit. A bank balance or an unrelated payment is not proof that an invoice was paid. */
final class ProfitSettlement
{
    private const TRADING=['sale','reissue','refund'];
    private const CASH=['receipt','supplier_payment','customer_refund','supplier_refund'];
    public function __construct(private PDO $db,private int $branch) {}
    private function rows(string $sql,array $args=[]):array {
        $q=$this->db->prepare($sql);$q->execute($args);return $q->fetchAll(PDO::FETCH_ASSOC);
    }
    private function active(int $id):?array {
        return $this->rows("SELECT d.* FROM documents d WHERE d.id=? AND d.branch_id=? AND d.reversal_of IS NULL AND NOT EXISTS(SELECT 1 FROM documents x WHERE x.reversal_of=d.id)",[$id,$this->branch])[0]??null;
    }
    public function root(array $doc):int {
        $seen=[];
        while ($doc['related_id'] && in_array($doc['kind'],['refund','reissue'],true)) {
            if(isset($seen[$doc['id']])) return 0;
            $seen[$doc['id']]=true;
            $doc=$this->rows('SELECT * FROM documents WHERE branch_id=? AND id=?',[$this->branch,$doc['related_id']])[0]??[];
            if (!$doc) return 0;
        }
        return (int)($doc['id']??0);
    }
    private function partyLines(int $doc):array {
        return $this->rows("SELECT e.account,e.currency,SUM(e.native_minor) AS native,SUM(e.base_minor) AS base,c.decimals,p.name,p.currency AS account_currency
            FROM entries e JOIN currencies c ON c.code=e.currency JOIN parties p ON p.id=CAST(substr(e.account,instr(e.account,':')+1) AS INTEGER) AND e.account=p.kind||':'||p.id AND p.branch_id=?
            WHERE e.document_id=? AND p.kind IN ('customer','supplier') GROUP BY e.account,e.currency,c.decimals,p.name ORDER BY e.account",[$this->branch,$doc]);
    }
    private function cashKind(string $account,int $sign,string $kind):bool {
        if (str_starts_with($account,'customer:')) return $kind===($sign>0?'receipt':'customer_refund');
        return $kind===($sign<0?'supplier_payment':'supplier_refund');
    }
    private function fx(int $doc):int {
        return -(int)$this->rows("SELECT COALESCE(SUM(base_minor),0) AS n FROM entries WHERE document_id=? AND account='fx'",[$doc])[0]['n'];
    }
    private function linked(int $doc,string $account,string $to):array {
        return $this->rows("SELECT d.id,d.day,d.kind,SUM(e.native_minor) AS native,SUM(e.base_minor) AS base,
            -(SELECT COALESCE(SUM(f.base_minor),0) FROM entries f WHERE f.document_id=d.id AND f.account='fx') AS fx FROM documents d
            JOIN entries e ON e.document_id=d.id AND e.account=? WHERE d.branch_id=? AND d.related_id=? AND d.day<=?
            AND d.kind IN ('receipt','supplier_payment','customer_refund','supplier_refund') AND d.reversal_of IS NULL
            AND NOT EXISTS(SELECT 1 FROM documents x WHERE x.reversal_of=d.id) GROUP BY d.id ORDER BY d.day,d.id",[$account,$this->branch,$doc,$to]);
    }
    private function matches(int $doc,string $account):array {
        return $this->rows("SELECT m.*,d.day AS debit_day,c.day AS credit_day,f.day AS fx_day FROM matches m
            JOIN documents d ON d.id=m.debit_doc JOIN documents c ON c.id=m.credit_doc LEFT JOIN documents f ON f.id=m.fx_doc
            WHERE m.branch_id=? AND m.account=? AND (m.debit_doc=? OR m.credit_doc=?) ORDER BY m.id",[$this->branch,$account,$doc,$doc]);
    }
    /** Settle a single document at the cutoff, recording exact journal evidence and any related trade that must be settled with it. */
    public function inspect(array $doc,string $to):array {
        $id=(int)$doc['id'];$on=$doc['day'];$fx=0;$deps=[$id];$sides=[];$connected=[];$valid=true;
        foreach($this->partyLines($id) as $line) {
            $account=$line['account'];if($line['currency']!==$line['account_currency']){$valid=false;continue;}$original=(int)$line['native'];$remaining=$original;$sign=$original<=>0;
            if (!$sign) {if((int)$line['base']!==0)$valid=false;continue;}
            $evidence=[];
            foreach($this->linked($id,$account,$to) as $p) {
                if (!$this->cashKind($account,$sign,$p['kind']) || ((int)$p['native']<=>0)!==-$sign) {$valid=false;continue;}
                $remaining+=(int)$p['native'];$on=max($on,$p['day']);$delta=(int)$p['fx'];$fx+=$delta;$deps[]=(int)$p['id'];
                $evidence[]=['id'=>(int)$p['id'],'day'=>$p['day'],'native'=>(int)$p['native'],'fx'=>$delta];
            }
            foreach($this->matches($id,$account) as $match) {
                $day=$match['matched_day']?:($match['fx_day']?:max($match['debit_day'],$match['credit_day']));
                if ($day>$to) continue;
                $debit=(int)$match['debit_doc']===$id;$otherId=(int)$match[$debit?'credit_doc':'debit_doc'];$other=$this->active($otherId);
                if (!$other||$debit!==($sign>0)||$other['day']>$to||$day<max($match['debit_day'],$match['credit_day'])) {$valid=false;continue;}
                $otherLine=current(array_filter($this->partyLines($otherId),fn($v)=>$v['account']===$account&&$v['currency']===$line['currency']));
                if (!$otherLine||((int)$otherLine['native']<=>0)!==-$sign) {$valid=false;continue;}
                $trade=in_array($other['kind'],self::TRADING,true);
                if ($trade) {
                    // Only netting a refund against its own ticket family is safe for a distribution.
                    if (!$this->root($doc)||$this->root($doc)!==$this->root($other)) {$valid=false;continue;}
                    $connected[]=$otherId;
                } elseif (!$this->cashKind($account,$sign,$other['kind'])||$other['related_id']!==null) {$valid=false;continue;}
                $expected=(int)$match['credit_base']-(int)$match['debit_base'];
                $fxDoc=$match['fx_doc']?(int)$match['fx_doc']:null;
                if ($fxDoc) {
                    $actual=$this->active($fxDoc);
                    if (!$actual||$actual['kind']!=='allocation_fx'||$actual['day']>$to||$this->fx($fxDoc)!==$expected) {$valid=false;continue;}
                    $deps[]=$fxDoc;
                } elseif($expected!==0) {$valid=false;continue;}
                // A trade-to-trade match belongs to both documents, but its FX is counted once, on the later document.
                $delta=(!$trade||[$doc['day'],$id]>[$other['day'],$otherId])?$expected:0;
                $remaining-=$sign*(int)$match['amount_minor'];$on=max($on,$day);$fx+=$delta;$deps[]=$otherId;
                $evidence[]=['id'=>$otherId,'day'=>$day,'native'=>-$sign*(int)$match['amount_minor'],'fx'=>$delta,'match'=>(int)$match['id'],'fx_doc'=>$fxDoc];
            }
            if ($remaining!==0&&($remaining<=>0)!==$sign) $valid=false;
            $sides[]=['account'=>$account,'name'=>$line['name'],'currency'=>$line['currency'],'precision'=>(int)$line['decimals'],'remaining'=>$remaining,'evidence'=>$evidence];
        }
        if (!$sides) $valid=false;
        $settled=$valid&&count(array_filter($sides,fn($x)=>$x['remaining']!==0))===0;
        $deps=array_values(array_unique($deps));sort($deps,SORT_NUMERIC);
        $connected=array_values(array_unique($connected));sort($connected,SORT_NUMERIC);
        return compact('settled','valid','on','fx','deps','sides','connected');
    }
    private function outstanding(int $doc,string $account):?array {
        $o=$this->rows('SELECT * FROM open_items WHERE branch_id=? AND id=? AND account=?',[$this->branch,$doc,$account])[0]??null;
        if (!$o) return null;
        $base=(int)$o['original_base'];$latest=$o['day'];
        foreach($this->linked($doc,$account,'9999-12-31') as $p) {$base+=(int)$p['base'];$latest=max($latest,$p['day']);}
        foreach($this->matches($doc,$account) as $m) {
            $base+=(int)$m['debit_doc']===$doc?-(int)$m['debit_base']:(int)$m['credit_base'];
            $latest=max($latest,$m['matched_day']?:($m['fx_day']?:max($m['debit_day'],$m['credit_day'])));
        }
        return $o+['remaining_base'=>$base,'latest'=>$latest];
    }
    /** Return eligible unallocated cash payments and same-ticket credits, never guess which payment belongs to an invoice. */
    public function options(int $doc,string $account,string $to):array {
        $source=$this->active($doc);$a=$this->outstanding($doc,$account);
        if (!$source||!$a||!in_array($source['kind'],self::TRADING,true)||!$a['outstanding_minor']) return [];
        $sign=(int)$a['outstanding_minor']<=>0;$out=[];
        foreach($this->rows("SELECT o.*,d.related_id,n.label FROM open_items o JOIN documents d ON d.id=o.id LEFT JOIN document_numbers n ON n.document_id=o.id WHERE o.branch_id=? AND o.account=? AND o.id<>? AND o.day<=? AND o.outstanding_minor*CAST(? AS INTEGER)<0 ORDER BY o.day,o.id",[$this->branch,$account,$doc,$to,$sign]) as $b) {
            if ($b['currency']!==$a['currency']) continue;
            $other=$this->active((int)$b['id']);
            if (!$other) continue;
            if (!$this->cashKind($account,$sign,$b['kind'])||$other['related_id']!==null) {
                if (!in_array($other['kind'],self::TRADING,true)||!$this->root($source)||$this->root($source)!==$this->root($other)) continue;
            }
            $otherItem=$this->outstanding((int)$b['id'],$account);if(!$otherItem||max($a['latest'],$otherItem['latest'])>$to) continue;
            $out[]=$b+['max'=>min(abs((int)$a['outstanding_minor']),abs((int)$otherItem['outstanding_minor'])),'earliest'=>max($a['latest'],$otherItem['latest'])];
        }
        return $out;
    }
    private function locked(int $doc):bool {
        return (bool)$this->rows("SELECT 1 FROM profit_share_dependencies s WHERE s.document_id=? AND NOT EXISTS(SELECT 1 FROM profit_share_cancellations c WHERE c.close_id=s.close_id)",[$doc]);
    }
    public function match(int $source,int $other,string $account,int $minor,string $day,int $actor,string $key):void {
        Books::date($day);
        if($minor<=0||$day>date('Y-m-d')||!preg_match('/\A[a-f\d-]{36}\z/i',$key))throw new DomainException('Check the amount and date.');
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $access=$this->rows('SELECT u.is_admin,s.role,a.delegate_id FROM users u LEFT JOIN branch_staff s ON s.user_id=u.id AND s.branch_id=? LEFT JOIN profit_share_access a ON a.singleton=1 WHERE u.id=?',[$this->branch,$actor])[0]??null;
            if(!$access||(!$access['is_admin']&&($access['role']!=='cashier'||(int)$access['delegate_id']!==$actor)))throw new DomainException('Profit sharing access required.');
            $old=$this->rows('SELECT * FROM matches WHERE branch_id=? AND request_key=?',[$this->branch,$key])[0]??null;
            if($old) {if($old['account']!==$account||(int)$old['amount_minor']!==$minor||$old['matched_day']!==$day||!in_array($source,[(int)$old['debit_doc'],(int)$old['credit_doc']],true)||!in_array($other,[(int)$old['debit_doc'],(int)$old['credit_doc']],true))throw new DomainException('Request already used with different details.');$this->db->exec('COMMIT');return;}
            if($this->locked($source)||($this->locked($other)&&in_array(($this->active($other)['kind']??''),self::TRADING,true)))throw new DomainException('Reopen the related profit distribution before changing its settlements.');
            $closed=$this->rows('SELECT closed_through FROM periods WHERE branch_id=?',[$this->branch])[0]['closed_through']??'';
            if($day<=$closed)throw new DomainException('This period is closed.');
            $option=current(array_filter($this->options($source,$account,$day),fn($o)=>(int)$o['id']===$other));
            if(!$option||$minor>$option['max']||$day<$option['earliest'])throw new DomainException('Choose an available settlement and an amount within its outstanding balance.');
            $a=$this->outstanding($source,$account);$b=$this->outstanding($other,$account);
            $debit=(int)$a['outstanding_minor']>0?$a:$b;$credit=(int)$a['outstanding_minor']<0?$a:$b;
            if((int)$debit['remaining_base']<0||(int)$credit['remaining_base']>0)throw new DomainException('Review the carrying values of both documents first.');
            $dbase=Amounts::ratio((int)$debit['remaining_base'],$minor,(int)$debit['outstanding_minor']);
            $cbase=Amounts::ratio(abs((int)$credit['remaining_base']),$minor,abs((int)$credit['outstanding_minor']));
            $diff=$dbase-$cbase;$fxDoc=null;
            if($diff!==0) {
                $base=$this->rows('SELECT c.reporting_currency FROM branches b JOIN companies c ON c.id=b.company_id WHERE b.id=?',[$this->branch])[0]['reporting_currency'];
                $ref='Match D-'.$debit['id'].' / D-'.$credit['id'];$fxKey=(string)Uuid::v4();
                $this->db->prepare("INSERT INTO documents(branch_id,user_id,kind,day,due,reference,details,request_key,fingerprint) VALUES(?,?,'allocation_fx',?,?,?,?,?,?)")->execute([$this->branch,$actor,$day,$day,$ref,json_encode(['account'=>$account,'amount_minor'=>$minor]),$fxKey,hash('sha256',$fxKey)]);
                $fxDoc=(int)$this->db->lastInsertId();
                $entry=$this->db->prepare('INSERT INTO entries(document_id,account,currency,native_minor,base_minor,rate) VALUES(?,?,?,?,?,?)');
                $entry->execute([$fxDoc,$account,$a['currency'],0,-$diff,'1']);$entry->execute([$fxDoc,'fx',$base,$diff,$diff,'1']);
            }
            $this->db->prepare('INSERT INTO matches(branch_id,account,debit_doc,credit_doc,amount_minor,user_id,request_key,fx_doc,debit_base,credit_base,matched_day) VALUES(?,?,?,?,?,?,?,?,?,?,?)')->execute([$this->branch,$account,$debit['id'],$credit['id'],$minor,$actor,$key,$fxDoc,$dbase,$cbase,$day]);
            $this->db->prepare('INSERT INTO audit_events(user_id,action,detail) VALUES(?,?,?)')->execute([$actor,'Match profit settlement','D-'.$source.' / D-'.$other.' · '.$account.' · '.$day.' · '.$minor]);
            $this->db->exec('COMMIT');
        } catch(\Throwable $e){$this->db->exec('ROLLBACK');throw $e;}
    }
}
