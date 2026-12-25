<?php
declare(strict_types=1);
namespace App\Accounting;

use DomainException;
use PDO;
use Symfony\Component\Uid\Uuid;

/** Reconcile only historical supplier/equity postings. Migration owns the write lock. */
final class SupplierRevision
{
    private const BLOCK='This supplier has missing, linked or ambiguous entries. No changes were made.';
    private Books $books;

    public function __construct(private PDO $db, private int $branch, private int $actor)
    {
        $this->books=new Books($db,$branch,$actor);
    }

    private function active(string $account): array
    {
        return $this->books->rows("SELECT d.id,d.day,d.reference,d.request_key,d.kind,d.details,e.native_minor,e.currency,e.base_minor,
            (SELECT COUNT(*) FROM entries WHERE document_id=d.id) AS legs,
            (SELECT base_minor FROM entries WHERE document_id=d.id AND account='equity') AS equity
            FROM entries e JOIN documents d ON d.id=e.document_id
            WHERE d.branch_id=? AND e.account=? AND d.reversal_of IS NULL
            AND NOT EXISTS(SELECT 1 FROM documents x WHERE x.reversal_of=d.id) ORDER BY d.id",[$this->branch,$account]);
    }

    private function candidate(array $old,array $f,int $amount): bool
    {
        if (($old['native_minor']>0)!==($amount>0)) { return false; }
        $meta=json_decode($old['details'],true,512,JSON_THROW_ON_ERROR);
        if (empty($f['passenger']) || ($meta['passenger'] ?? '')!==$f['passenger']) { return false; }
        if (!empty($meta['ticket'])) { return $meta['ticket']===($f['ticket'] ?? ''); }
        if (!empty($f['pnr']) && ($meta['pnr'] ?? '')===$f['pnr'] && ($meta['note'] ?? '')===$f['note']) {
            return true;
        }
        // Legacy placeholders may be replaced only when the entire surrounding description agrees.
        $pnr=$meta['pnr'] ?? '';
        if (!preg_match('/^[0-9]{1,2}$/D',$pnr)) { return false; }
        $pattern='~(حجز/تذكرةرقم)%s(?=إسمالمسافر|أسماءالمسافرين)~u';
        [$prior,$next]=preg_replace('/[\sـ]+/u','',[$meta['note'] ?? '',$f['note']]);
        $prior=preg_replace(sprintf($pattern,$pnr),'$1#',$prior,-1,$oldCount);
        $next=preg_replace(sprintf($pattern,'[0-9]{13}(?:-[0-9]{2})*-?'),'$1#',$next,-1,$newCount);
        return $oldCount===1 && $newCount===1 && $prior===$next;
    }

    public function run(array $source,string $hash,?string $approved,callable $post,callable $links): array
    {
        $account='supplier:'.$source['accountId'];
        $show=$source['shown'];
        $original=$this->active($account);
        if (!$original) { throw new DomainException(self::BLOCK); }
        $available=$byKey=$byReceipt=$batches=[];
        foreach ($original as $doc) {
            if ($doc['kind']!=='opening_party' || $doc['currency']!==$source['currency'] || $doc['legs']!==2 ||
                $doc['native_minor']!==$doc['base_minor'] || $doc['equity']!==-$doc['base_minor']) {
                throw new DomainException(self::BLOCK);
            }
            $available[$doc['id']]=$doc;
            $byKey[$doc['request_key']]=$doc;
            $byReceipt[$doc['day']][$doc['reference']][]=$doc;
        }
        foreach ($this->books->rows('SELECT id,documents FROM imports WHERE branch_id=? AND undone_by IS NULL',[$this->branch]) as $batch) {
            foreach (json_decode($batch['documents'],true,512,JSON_THROW_ON_ERROR) as $id) {
                if (isset($available[$id])) { $batches[$batch['id']]=$batch['documents']; }
            }
        }
        if (count($batches)!==1) { throw new DomainException(self::BLOCK); }
        $batchId=array_key_first($batches);
        $ids=json_decode($batches[$batchId],true,512,JSON_THROW_ON_ERROR);
        if (count($ids)!==count($available) || array_diff(array_keys($available),$ids)) { throw new DomainException(self::BLOCK); }
        $before=array_sum(array_column($original,'native_minor'));
        $through=(int)$this->db->query('SELECT MAX(id) FROM documents')->fetchColumn();
        $digest=hash('sha256',json_encode([$this->branch,$this->actor,$account,$hash,$through,$batches,$original],JSON_THROW_ON_ERROR));
        if ($approved!==null && !hash_equals($digest,$approved)) {
            throw new DomainException('The records changed. Check the statement again.');
        }
        $results=$work=$seen=$ticketSides=[];
        $changes=$new=0;
        foreach ($source['forms'] as [$f,$net,$line]) {
            if (isset($f['_replacement_id'])) {
                $current=$available[$f['_replacement_id']] ?? null;
                if (!$current || $current['day']!==$f['day'] || $current['reference']!==$f['reference'] ||
                    $current['native_minor']!==$net || json_decode($current['details'],true)['note']!==$f['note']) {
                    throw new DomainException("Check supplier statement row $line. No changes were made.");
                }
                // Only use the existing active key for an exact skip, never for posting.
                $f['request_key']=$current['request_key'];
            }
            $key=$f['request_key'];
            $ticket=$f['ticket'] ?? '';
            $side=$ticket.'|'.$f['side'];
            if (isset($seen[$key])) { throw new DomainException("Check supplier statement row $line. No changes were made."); }
            $seen[$key]=true;
            $doc=$byKey[$key] ?? null;
            $skip=$doc!==null;
            if (!$skip) {
                $group=$byReceipt[$f['day']][$f['reference']] ?? [];
                if ($group) {
                    $matches=array_values(array_filter($group,fn($row)=>$this->candidate($row,$f,$net)));
                    if (count($matches)!==1) { throw new DomainException("Check supplier statement row $line. No changes were made."); }
                    $doc=$matches[0];
                    $changes++;
                } else { $new++; }
                if ($ticket!=='' && isset($ticketSides[$side])) { throw new DomainException("Check supplier statement row $line. No changes were made."); }
                $work[]=[$doc,$f];
            }
            if ($doc) {
                if (!isset($available[$doc['id']]) || ($skip && $doc['native_minor']!==$net)) { throw new DomainException("Check supplier statement row $line. No changes were made."); }
                unset($available[$doc['id']]);
            }
            if ($ticket!=='') {
                if (isset($ticketSides[$side]) && !$ticketSides[$side]) { throw new DomainException("Check supplier statement row $line. No changes were made."); }
                $ticketSides[$side]=$skip;
            }
            if (!$skip) {
                $results[]=['line'=>$line,'ok'=>true,'new'=>!$doc,'label'=>$f['day'].' · '.$f['reference'].' · '.$show($net).' · '.$f['note'],
                    'message'=>$doc?'Reverse and replace':'New document',
                    'review'=>$doc?['D-'.$doc['id'].' · '.$show($doc['native_minor']).' · '.json_decode($doc['details'],true)['note']]:[],
                    'links'=>$ticket!==''?$links($ticket,$through):null];
            }
        }
        if ($available) {
            throw new DomainException('Statement missing document D-'.array_key_first($available).'. No changes were made.');
        }
        $summary=['revision'=>true,'ok'=>true,'name'=>$source['name'],'before'=>$show($before),'after'=>$show($source['closing']),
            'documents'=>$new,'changes'=>$changes,'unchanged'=>count($original)-$changes,'results'=>$results,'digest'=>$digest];
        if (!$work) { return $summary; }
        $backup=$approved===null ? null : $this->backup();
        $replace=$added=[];
        foreach ($work as [$doc,$form]) {
            if ($doc) {
                $id=$doc['id'];
                if ($this->books->rows('SELECT 1 FROM matches WHERE debit_doc=? OR credit_doc=? OR fx_doc=?',[$id,$id,$id]) ||
                    $this->books->rows('SELECT 1 FROM schedules WHERE document_id=?',[$id])) { throw new DomainException(self::BLOCK); }
                $reverse=$this->books->postWithinTransaction(['kind'=>'reverse','related'=>(string)$id,'day'=>$doc['day'],
                    'reference'=>"Supplier revision D-$id",'note'=>'Revised supplier statement '.$hash,'request_key'=>(string)Uuid::v4()])['id'];
            }
            [, $next]=$post($form);
            if (!$next) { throw new DomainException(self::BLOCK); }
            if ($doc) {
                $replace[$id]=$next;
                $this->db->prepare("INSERT INTO audit_events(user_id,action,detail) VALUES(?,'Amend document',?)")
                    ->execute([$this->actor,"D-$id; reversal D-$reverse; replacement D-$next · ".$hash]);
            } else { $added[]=$next; }
        }
        $updated=array_merge(array_map(fn($n)=>$replace[$n] ?? $n,$ids),$added);
        $this->db->prepare('UPDATE imports SET documents=? WHERE id=? AND branch_id=?')->execute([json_encode($updated),$batchId,$this->branch]);
        $after=$this->active($account);
        $balance=$this->books->rows('SELECT SUM(native_minor) AS amount FROM ledger WHERE account=? AND branch_id=?',[$account,$this->branch])[0]['amount'];
        if ($balance!==$source['closing'] || count($after)!==count($seen) || array_diff(array_keys($seen),array_column($after,'request_key')) ||
            $this->books->rows("SELECT document_id FROM entries WHERE document_id>? GROUP BY document_id
                HAVING COUNT(*)<>2 OR SUM(base_minor)<>0 OR SUM(native_minor)<>0 OR SUM(account=?)<>1 OR SUM(account='equity')<>1",[$through,$account])) {
            throw new DomainException(self::BLOCK);
        }
        if ($backup) {
            $this->db->prepare("INSERT INTO audit_events(user_id,action,detail) VALUES(?,'import',?)")->execute([$this->actor,
                json_encode(['revision'=>$batchId,'source'=>$hash,'backup'=>basename($backup),'before'=>$before,
                    'after'=>$balance,'new'=>$added,'replacements'=>$replace],JSON_THROW_ON_ERROR)]);
        }
        return $summary;
    }

    private function backup(): string
    {
        try {
            $path=$this->db->query('PRAGMA database_list')->fetch(PDO::FETCH_ASSOC)['file'];
            if (!$path) { throw new DomainException(self::BLOCK); }
            [$file,$copy]=PrivateSnapshot::create($path,'supplier-revision');
            if ($copy->query('SELECT COUNT(*) FROM documents')->fetchColumn()!==$this->db->query('SELECT COUNT(*) FROM documents')->fetchColumn()) {
                throw new DomainException(self::BLOCK);
            }
            return $file;
        } catch (\Throwable $e) {
            throw new DomainException('Backup verification failed. Nothing was saved.',0,$e);
        }
    }
}
