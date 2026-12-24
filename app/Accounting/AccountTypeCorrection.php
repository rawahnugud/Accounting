<?php
declare(strict_types=1);
namespace App\Accounting;

use DomainException;
use PDO;
use Symfony\Component\Uid\Uuid;

/** Called only inside the admin control panel's BEGIN IMMEDIATE transaction. */
final class AccountTypeCorrection
{
    private const TYPES=['customer','supplier','creditor','employee'];
    private const BLOCK='This account has linked or non-imported activity. Review it before changing its type.';

    public function __construct(private PDO $db,private int $actor) {}

    public function change(array $old,string $type,string $name,string $detail,string $reason,bool $archive=false): array
    {
        $id=(int)$old['id']; $branch=(int)$old['branch_id'];
        $books=new Books($this->db,$branch,$this->actor);
        $rows=fn(string $sql,array $args)=>$books->rows($sql,$args);
        if (!$rows('SELECT 1 FROM users WHERE id=? AND is_admin=1',[$this->actor])) { throw new DomainException('Administrator access required.'); }
        if ($rows('SELECT 1 FROM archived_parties WHERE party_id=?',[$id])) { throw new DomainException('This account is archived.'); }
        if (!in_array($type,self::TYPES,true) || !in_array($old['kind'],self::TYPES,true) || ($archive && $old['kind']==='employee')) {
            throw new DomainException('Invalid account type.');
        }
        if (!$archive && $rows('SELECT id FROM parties WHERE branch_id=? AND kind=? AND name=? AND id<>?',[$branch,$type,$name,$id])) {
            throw new DomainException('An account with this name and type already exists. Review it before changing the account type.');
        }
        $from=$old['kind'].':'.$id; $to=$type.':'.$id;
        foreach (['credit_limits'=>'party_id','supplier_fees'=>'party_id','employee_terms'=>'employee_id','employee_logins'=>'employee_id','staff_leave'=>'employee_id','supplier_checks'=>'party_id'] as $table=>$column) {
            if ($rows("SELECT 1 FROM $table WHERE $column=? LIMIT 1",[$id])) { throw new DomainException(self::BLOCK); }
        }
        foreach (['statement_checks','account_maturity_reviews','matches','match_history'] as $table) {
            if ($rows("SELECT 1 FROM $table WHERE branch_id=? AND account IN (?,?,?) LIMIT 1",[$branch,$from,$to,'advance:'.$id])) { throw new DomainException(self::BLOCK); }
        }
        foreach ($rows("SELECT payload FROM requests WHERE branch_id=? AND state='pending'",[$branch]) as $request) {
            $draft=json_decode($request['payload'],true) ?: [];
            foreach (self::TYPES as $kind) {
                if ((int)($draft[$kind] ?? 0)===$id) { throw new DomainException(self::BLOCK); }
            }
            foreach (['from','to'] as $key) {
                if (in_array($draft[$key] ?? '',[$from,$to,'advance:'.$id],true)) { throw new DomainException(self::BLOCK); }
            }
        }
        if ($rows('SELECT 1 FROM ledger WHERE branch_id=? AND account=? LIMIT 1',[$branch,'advance:'.$id]) || (!$archive && $rows('SELECT 1 FROM ledger WHERE branch_id=? AND account=? LIMIT 1',[$branch,$to]))) { throw new DomainException(self::BLOCK); }
        $active=$rows("SELECT d.* FROM documents d WHERE d.branch_id=? AND d.reversal_of IS NULL
            AND NOT EXISTS(SELECT 1 FROM documents x WHERE x.reversal_of=d.id)
            AND EXISTS(SELECT 1 FROM entries e WHERE e.document_id=d.id AND e.account=?) ORDER BY d.day,d.id",[$branch,$from]);
        if (!$archive && !$active && $rows('SELECT 1 FROM ledger WHERE branch_id=? AND account=? LIMIT 1',[$branch,$from])) { throw new DomainException(self::BLOCK); }
        $batches=$rows('SELECT id,documents FROM imports WHERE branch_id=? AND undone_by IS NULL',[$branch]);
        $owners=[];
        foreach ($batches as &$batch) {
            $batch['ids']=json_decode($batch['documents'],true,512,JSON_THROW_ON_ERROR);
            foreach ($batch['ids'] as $docId) { $owners[(int)$docId][]=(int)$batch['id']; }
        } unset($batch);
        $native=0; $base=0; $lines=[];
        foreach ($active as $doc) {
            $docId=(int)$doc['id'];
            if ($doc['kind']!=='opening_party' || $doc['related_id']!==null || count($owners[$docId] ?? [])!==1
                || $type==='employee' || $old['kind']==='employee'
                || $rows('SELECT 1 FROM documents WHERE related_id=? AND reversal_of IS NULL LIMIT 1',[$docId])) {
                throw new DomainException(self::BLOCK);
            }
            $entry=$rows('SELECT account,currency,native_minor,base_minor,rate FROM entries WHERE document_id=? ORDER BY id',[$docId]);
            if (count($entry)!==2 || array_sum(array_column($entry,'base_minor'))!==0) { throw new DomainException(self::BLOCK); }
            $party=array_values(array_filter($entry,fn($e)=>$e['account']===$from && $e['currency']===$old['currency']));
            $equity=array_values(array_filter($entry,fn($e)=>$e['account']==='equity'));
            if (count($party)!==1 || count($equity)!==1) { throw new DomainException(self::BLOCK); }
            $native+=(int)$party[0]['native_minor']; $base+=(int)$party[0]['base_minor'];
            $lines[$docId]=$entry;
        }
        $balance=$rows('SELECT COALESCE(SUM(native_minor),0) AS n,COALESCE(SUM(base_minor),0) AS b FROM ledger WHERE branch_id=? AND account=?',[$branch,$from])[0];
        if ((int)$balance['n']!==$native || (int)$balance['b']!==$base) { throw new DomainException(self::BLOCK); }
        // Reverse using the existing journal safeguards, then copy the exact stored values
        // (not today's rates) into a replacement under the corrected account type.
        $replacement=[]; $reversed=[];
        $insert=$this->db->prepare('INSERT INTO documents(branch_id,user_id,kind,day,due,reference,details,request_key,fingerprint) VALUES(?,?,?,?,?,?,?,?,?)');
        $entryInsert=$this->db->prepare('INSERT INTO entries(document_id,account,currency,native_minor,base_minor,rate) VALUES(?,?,?,?,?,?)');
        foreach ($active as $doc) {
            $docId=(int)$doc['id'];
            $reversed[$docId]=$books->postWithinTransaction(['kind'=>'reverse','day'=>$doc['day'],'related'=>(string)$docId,
                'reference'=>($archive?'Archive mistaken account D-':'Account type correction D-').$docId,'note'=>$reason,'request_key'=>(string)Uuid::v4()])['id'];
            if ($archive) { continue; }
            $key=(string)Uuid::v4();
            $meta=json_decode($doc['details'],true,512,JSON_THROW_ON_ERROR);
            $meta['account_type_original']=$docId;
            $meta['account_type_reason']=$reason;
            $insert->execute([$branch,$this->actor,$doc['kind'],$doc['day'],$doc['due'],$doc['reference'],
                json_encode($meta,JSON_THROW_ON_ERROR),$key,hash('sha256',$key)]);
            $newId=(int)$this->db->lastInsertId();
            foreach ($lines[$docId] as $e) {
                $entryInsert->execute([$newId,$e['account']===$from?$to:$e['account'],$e['currency'],$e['native_minor'],$e['base_minor'],$e['rate']]);
            }
            $replacement[$docId]=$newId;
        }
        foreach ($batches as $batch) {
            $ids=$archive?array_values(array_filter($batch['ids'],fn($n)=>!isset($reversed[(int)$n]))):array_map(fn($n)=>$replacement[(int)$n] ?? $n,$batch['ids']);
            if ($ids!==$batch['ids']) {
                $this->db->prepare('UPDATE imports SET documents=?,undone_by=CASE WHEN ?=0 THEN ? ELSE undone_by END WHERE id=?')->execute([json_encode($ids,JSON_THROW_ON_ERROR),count($ids),$this->actor,$batch['id']]);
            }
        }
        foreach (($archive?[$from=>[0,0]]:[$from=>[0,0],$to=>[$native,$base]]) as $account=>$expected) {
            $after=$rows('SELECT COALESCE(SUM(native_minor),0) AS n,COALESCE(SUM(base_minor),0) AS b FROM ledger WHERE branch_id=? AND account=?',[$branch,$account])[0];
            if ([(int)$after['n'],(int)$after['b']]!==$expected) { throw new DomainException('Unbalanced document.'); }
        }
        if ($archive) { $this->db->prepare('INSERT INTO archived_parties(party_id,actor_id,reason) VALUES (?,?,?)')->execute([$id,$this->actor,$reason]); }
        else { $this->db->prepare('UPDATE parties SET kind=?,name=?,detail=? WHERE id=?')->execute([$type,$name,$detail,$id]); }
        return ['account'=>$from,'before'=>$old,'kind'=>$type,'name'=>$name,'detail'=>$detail,'reason'=>$reason,
            'reversals'=>$reversed,'replacements'=>$replacement,'native_minor'=>$native,'base_minor'=>$base];
    }
}
