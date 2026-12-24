<?php
declare(strict_types=1);
namespace App\Accounting;

use DomainException;
use PDO;
use Symfony\Component\Uid\Uuid;

/** Reprice simple migrated opening documents without changing any native-currency movement. */
final class ImportedRateCorrection
{
    private Books $books;

    public function __construct(private PDO $db,private int $branch,private int $actor)
    {
        $this->books=new Books($db,$branch,$actor);
    }

    /** Each approved row is [day or '*', currency, recorded rate, approved rate, evidence]. */
    public function inspect(array $rates): array
    {
        $rows=$this->books->rows(...);
        if (!$rows('SELECT id FROM users WHERE id=? AND is_admin=1',[$this->actor])) { throw new DomainException('Administrator access required.'); }
        $base=$rows('SELECT c.reporting_currency AS code,n.decimals FROM branches b JOIN companies c ON c.id=b.company_id JOIN currencies n ON n.code=c.reporting_currency WHERE b.id=?',[$this->branch])[0] ?? throw new DomainException('Unknown branch.');
        $rules=[];
        foreach ($rates as [$day,$currency,$old,$new,$evidence]) {
            if ($day!=='*') { Books::date($day); }
            if (!preg_match('/^[A-Z]{3}$/D',$currency) || $currency===$base['code'] || !$rows('SELECT 1 FROM currencies WHERE code=?',[$currency])) { throw new DomainException('Choose an existing foreign currency.'); }
            $a=Amounts::parse($old,6); $b=Amounts::parse($new,6);
            if (!$a || !$b || $a===$b || max($a,$b)>1000000000000 || trim($evidence)==='' || strlen($evidence)>500) { throw new DomainException('Specify distinct positive rates and source evidence.'); }
            if ($day==='*' && $currency!=='AED') { throw new DomainException('Use a separately approved rate on each historical date.'); }
            $key="$day|$currency|$a";
            if (isset($rules[$key])) { throw new DomainException('Duplicate rate rule.'); }
            $rules[$key]=['rate'=>Amounts::format($b,6),'scaled'=>$b,'evidence'=>trim($evidence)];
        }
        if (!$rules) { throw new DomainException('Supply approved rate rules.'); }
        $batches=$rows('SELECT id,documents FROM imports WHERE branch_id=? AND undone_by IS NULL ORDER BY id',[$this->branch]);
        $owners=[];
        foreach ($batches as $batch) {
            foreach (json_decode($batch['documents'],true,512,JSON_THROW_ON_ERROR) as $id) { $owners[(int)$id][]=(int)$batch['id']; }
        }
        $closed=$rows('SELECT closed_through FROM periods WHERE branch_id=?',[$this->branch])[0]['closed_through'] ?? '';
        $plan=[]; $blocked=[]; $notApproved=[]; $unmapped=[]; $activityCache=[];
        $docs=$rows("SELECT d.*,e.account,e.currency,e.native_minor,e.base_minor,e.rate,n.decimals AS places
            FROM documents d JOIN entries e ON e.document_id=d.id AND e.account<>'equity'
            JOIN currencies n ON n.code=e.currency
            WHERE d.branch_id=? AND d.kind IN ('opening','opening_party') AND d.reversal_of IS NULL
              AND NOT EXISTS(SELECT 1 FROM documents x WHERE x.reversal_of=d.id) AND e.currency<>?
            ORDER BY d.day,d.id,e.id",[$this->branch,$base['code']]);
        foreach ($docs as $doc) {
            $id=(int)$doc['id']; $batch=$owners[$id] ?? [];
            $currency=$doc['currency']; $old=Amounts::parse($doc['rate'],6);
            $rule=$rules[$doc['day']."|$currency|$old"] ?? $rules["*|$currency|$old"] ?? null;
            if (!$batch) { if ($rule) { $unmapped[$id]=$currency; } continue; } // Non-imported entries require separate review.
            if (!$rule) {
                // Report the still-unapproved rate/date combinations without claiming that all are wrong.
                $key=$doc['day']."|$currency|".$doc['rate'];
                $notApproved[$key]=($notApproved[$key] ?? 0)+1;
                continue;
            }
            if (isset($plan[$id]) || count($batch)!==1 || $doc['day']<=$closed || $doc['related_id']!==null ||
                !preg_match('/^(cash|customer|supplier|creditor):[1-9][0-9]*$/D',$doc['account'])) {
                $blocked[$id]='Ambiguous import, account or closed period'; continue;
            }
            $lines=$rows('SELECT account,currency,native_minor,base_minor,rate FROM entries WHERE document_id=? ORDER BY id',[$id]);
            $native=(int)$doc['native_minor']; $oldBase=(int)$doc['base_minor'];
            if (count($lines)!==2 || count(array_filter($lines,fn($e)=>$e['account']==='equity'))!==1 ||
                array_sum(array_column($lines,'native_minor'))!==0 || array_sum(array_column($lines,'base_minor'))!==0 ||
                !$native || array_filter($lines,fn($e)=>$e['currency']!==$currency || Amounts::parse($e['rate'],6)!==$old)) {
                $blocked[$id]='Not a simple balanced same-currency opening'; continue;
            }
            if ($rows('SELECT 1 FROM documents WHERE related_id=? AND reversal_of IS NULL LIMIT 1',[$id]) ||
                $rows('SELECT 1 FROM matches WHERE debit_doc=? OR credit_doc=? OR fx_doc=? LIMIT 1',[$id,$id,$id]) ||
                $rows('SELECT 1 FROM schedules WHERE document_id=? LIMIT 1',[$id]) ||
                $rows('SELECT 1 FROM profit_share_dependencies WHERE document_id=? LIMIT 1',[$id]) ||
                $rows('SELECT 1 FROM profit_share_sources WHERE document_id=? LIMIT 1',[$id])) {
                $blocked[$id]='Linked document or settlement'; continue;
            }
            // A later ordinary posting could have consumed an incorrect carrying value.
            $activity=$activityCache[$doc['account']] ??= $rows("SELECT DISTINCT d.id FROM documents d JOIN entries e ON e.document_id=d.id
                WHERE d.branch_id=? AND e.account=? AND d.reversal_of IS NULL
                  AND NOT EXISTS(SELECT 1 FROM documents x WHERE x.reversal_of=d.id)",[$this->branch,$doc['account']]);
            if (array_filter($activity,fn($a)=>!isset($owners[(int)$a['id']]))) {
                $blocked[$id]='Account has non-imported activity; review carrying values manually'; continue;
            }
            $newBase=($native<0?-1:1)*Amounts::ratio(abs($native),10**(6+(int)$base['decimals']-(int)$doc['places']),$rule['scaled']);
            $plan[$id]=['doc'=>$doc,'lines'=>$lines,'batch'=>$batch[0],'native'=>$native,'old_base'=>$oldBase,'new_base'=>$newBase,'rule'=>$rule];
        }
        $digest=hash('sha256',json_encode([$this->branch,$this->actor,$plan,$blocked,$notApproved,$unmapped],JSON_THROW_ON_ERROR));
        return ['plan'=>$plan,'blocked'=>$blocked,'unapproved'=>$notApproved,'unmapped'=>$unmapped,'digest'=>$digest,'base'=>$base['code']];
    }

    /** Caller supplies a verified private snapshot operation. The writer lock protects preview and backup. */
    public function apply(array $rates,string $digest,callable $backup): array
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $review=$this->inspect($rates);
            if (!hash_equals($review['digest'],$digest)) { throw new DomainException('Ledger changed. Review a fresh preview.'); }
            if ($review['blocked']) { throw new DomainException('Selected documents require review; no corrections saved.'); }
            if (!$review['plan']) { $this->db->exec('ROLLBACK'); return ['count'=>0,'backup'=>null]; }
            $snapshot=$backup();
            if (!is_string($snapshot) || $snapshot==='') { throw new DomainException('Verified backup required.'); }
            $balances=fn()=> $this->books->rows('SELECT account,currency,SUM(native_minor) AS native FROM ledger WHERE branch_id=? GROUP BY account,currency ORDER BY account,currency',[$this->branch]);
            $before=$balances();
            $insert=$this->db->prepare('INSERT INTO documents(branch_id,user_id,kind,day,due,reference,details,request_key,fingerprint) VALUES(?,?,?,?,?,?,?,?,?)');
            $lineInsert=$this->db->prepare('INSERT INTO entries(document_id,account,currency,native_minor,base_minor,rate) VALUES(?,?,?,?,?,?)');
            $replacement=[];
            foreach ($review['plan'] as $id=>$p) {
                $doc=$p['doc']; $rule=$p['rule']; $reason='Imported currency rate correction: '.$doc['rate'].' to '.$rule['rate'].'; '.$rule['evidence'];
                $rev=$this->books->postWithinTransaction(['kind'=>'reverse','related'=>(string)$id,'day'=>$doc['day'],'reference'=>"Imported FX correction D-$id",
                    'note'=>mb_substr($reason,0,500),'request_key'=>(string)Uuid::v4()])['id'];
                $meta=json_decode($doc['details'],true,512,JSON_THROW_ON_ERROR);
                $meta['source_rate']=$meta['override']=$rule['rate'];
                $meta['override_by']=$this->actor;
                $meta['rate_correction']=['original'=>$id,'reversal'=>$rev,'old_rate'=>$doc['rate'],'evidence'=>$rule['evidence']];
                $key=(string)Uuid::v4();
                $insert->execute([$this->branch,$this->actor,$doc['kind'],$doc['day'],$doc['due'],$doc['reference'],json_encode($meta,JSON_THROW_ON_ERROR),$key,hash('sha256',$key)]);
                $new=(int)$this->db->lastInsertId();
                foreach ($p['lines'] as $line) {
                    $lineInsert->execute([$new,$line['account'],$line['currency'],$line['native_minor'],$line['account']==='equity'?-$p['new_base']:$p['new_base'],$rule['rate']]);
                }
                $replacement[$id]=$new;
                $detail=['original'=>$id,'reversal'=>$rev,'replacement'=>$new,'batch'=>$p['batch'],'currency'=>$doc['currency'],
                    'native_minor'=>$p['native'],'old_base_minor'=>$p['old_base'],'new_base_minor'=>$p['new_base'],'old_rate'=>$doc['rate'],'new_rate'=>$rule['rate'],'evidence'=>$rule['evidence']];
                $this->db->prepare("INSERT INTO audit_events(user_id,action,detail) VALUES(?,'Correct import rate',?)")->execute([$this->actor,json_encode($detail,JSON_THROW_ON_ERROR)]);
            }
            foreach ($this->books->rows('SELECT id,documents FROM imports WHERE branch_id=? AND undone_by IS NULL',[$this->branch]) as $batch) {
                $ids=json_decode($batch['documents'],true,512,JSON_THROW_ON_ERROR);
                $newIds=array_map(fn($n)=>$replacement[(int)$n] ?? $n,$ids);
                if ($ids!==$newIds) { $this->db->prepare('UPDATE imports SET documents=? WHERE id=?')->execute([json_encode($newIds,JSON_THROW_ON_ERROR),$batch['id']]); }
            }
            if ($before!==$balances() || $this->db->query('SELECT 1 FROM entries GROUP BY document_id HAVING SUM(base_minor)<>0 LIMIT 1')->fetchColumn() ||
                $this->db->query('PRAGMA foreign_key_check')->fetch()) { throw new DomainException('Financial invariant failed. All corrections rolled back.'); }
            $this->db->exec('COMMIT');
            return ['count'=>count($replacement),'backup'=>$snapshot];
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK'); throw $e;
        }
    }
}
