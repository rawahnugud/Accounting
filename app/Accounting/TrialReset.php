<?php
declare(strict_types=1);
namespace App\Accounting;

use App\Database;
use DomainException;
use PDO;
use RuntimeException;

final class TrialReset
{
    private const CLEAR=[
        'profit_share_dependencies','profit_share_sources','profit_share_allocations','profit_share_cancellations','profit_share_closes',
        'matches','match_history','schedules','document_numbers','requests','imports','statement_checks','supplier_checks',
        'reconciliations','account_maturity_reviews','entries','documents','treasury_transfers','periods',
    ];
    private const KEEP=[
        'users','currencies','companies','branches','cash_accounts','branch_staff','parties','rates','staff_leave',
        'credit_limits','employee_terms','service_categories','company_profiles','numbering','employee_logins','approval_limits',
        'supplier_fees','fixed_assets','archived_parties','staff_permissions','profit_share_access','password_reset_attempts','password_reset_tokens','sessions','migrations',
    ];
    // Preserve settings/security history. Trial document references must not point at newly reused IDs.
    private const AUDIT_WHERE="action IN ('post','Amend document','Delete document','approval requested','approve','discard entry','import','cancel import',
        'Archive mistaken account','Correct import rate','Match profit settlement','Close profit sharing','Reopen profit sharing','installment','account maturity','close period','revalue')
        OR detail GLOB '*D-[0-9]*' OR detail GLOB '*T-[0-9]*'";
    

    public function __construct(private PDO $db) {}

    /** Called under the caller's read/write transaction. */
    private function inspect(): array
    {
        $db=$this->db;
        // Fail closed on future schema changes rather than silently retain unknown financial tables.
        $tables=$db->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
        $unknown=array_diff($tables,[...self::CLEAR,...self::KEEP,'audit_events']);
        $missing=array_diff([...self::CLEAR,...self::KEEP,'audit_events'],$tables);
        if ($unknown || $missing) { throw new RuntimeException('Unexpected schema; run the normal update and review this reset before proceeding.'); }
        $counts=[];
        foreach (self::CLEAR as $table) { $counts[$table]=(int)$db->query('SELECT COUNT(*) FROM '.$table)->fetchColumn(); }
        $counts['financial audit events']=(int)$db->query('SELECT COUNT(*) FROM audit_events WHERE '.self::AUDIT_WHERE)->fetchColumn();
        // Hash every disposable row rather than counts alone, so same-count edits invalidate a preview.
        $hash=hash_init('sha256');
        foreach ([...self::CLEAR,'audit_events'] as $table) {
            hash_update($hash,$table."\n");
            $q=$db->query('SELECT * FROM '.$table.($table==='audit_events'?' WHERE '.self::AUDIT_WHERE:'').' ORDER BY rowid');
            while (($row=$q->fetch(PDO::FETCH_ASSOC))!==false) { hash_update($hash,serialize($row)); }
        }
        return ['counts'=>$counts,'digest'=>hash_final($hash)];
    }

    public function preview(): array
    {
        $this->db->exec('BEGIN');
        try { return $this->inspect(); }
        finally { $this->db->exec('ROLLBACK'); }
    }

    /** CLI is trusted server access; web callers must pass current password and an exact reviewed digest. */
    public function apply(string $email,?string $digest=null,?string $password=null): array
    {
        $db=$this->db;
        $db->exec('BEGIN IMMEDIATE');
        $mask=umask(0077);
        try {
            $actor=$db->prepare('SELECT id,password FROM users WHERE email=? AND is_admin=1');
            $actor->execute([$email]); $user=$actor->fetch(PDO::FETCH_ASSOC); $actor->closeCursor();
            if (!$user || ($digest!==null && ($password===null || strlen($password)>72 || str_contains($password,"\0") || !password_verify($password,$user['password'])))) {
                throw new DomainException('Password confirmation failed.');
            }
            $id=(int)$user['id'];
            $review=$this->inspect(); $counts=$review['counts'];
            if ($digest!==null && !hash_equals($review['digest'],$digest)) { throw new DomainException('Financial data changed. Review the new preview before resetting.'); }
            if (!array_sum($counts)) { $db->exec('ROLLBACK'); return ['counts'=>$counts,'backup'=>null]; }
            $channel=$digest===null?'CLI':'Owner';
            // Pending previews can contain trial transactions. Never let them be committed after cutover.
            $stageDir=dirname(__DIR__,2).'/storage/app/private/imports';
            foreach (glob($stageDir.'/*.json') ?: [] as $file) {
                if (filemtime($file)>=time()-3600) { throw new RuntimeException('Cancel pending CSV imports or wait for their one-hour expiry before reset.'); }
            }
        
            // Hold the writer lock while taking a consistent backup on a separate read connection.
            $home=$_SERVER['HOME'] ?? getenv('HOME');
            $root=dirname(__DIR__,2);
            if (!$home && basename(dirname($root))==='apps') { $home=dirname($root,2); }
            $dir=$_SERVER['ACCOUNTING_BACKUPS'] ?? (getenv('ACCOUNTING_BACKUPS') ?: ($home ? $home.'/accounting-backups' : ''));
            if ($dir==='' || !str_starts_with($dir,'/')) { throw new RuntimeException('Configure an absolute private backup directory.'); }
            if (!is_dir($dir) && !mkdir($dir,0700,true) && !is_dir($dir)) { throw new RuntimeException('Cannot create backup directory.'); }
            $dir=realpath($dir); $public=realpath(dirname(__DIR__,2).'/public');
            if (!$dir || !$public || $dir===$public || str_starts_with($dir,$public.'/')) { throw new RuntimeException('Keep backups outside public/.'); }
            $backup=$dir.'/pre-live-reset-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(8)).'.sqlite';
            $fp=fopen($backup,'xb'); if (!$fp) { throw new RuntimeException('Cannot reserve backup file.'); } fclose($fp);
            chmod($backup,0600);
            $source=Database::open();
            $source->exec('VACUUM INTO '.$source->quote($backup));
            $source=null;
            $copy=new PDO('sqlite:'.$backup,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
            if ($copy->query('PRAGMA integrity_check')->fetchColumn()!=='ok' || $copy->query('PRAGMA foreign_key_check')->fetch()) {
                throw new RuntimeException('Snapshot integrity verification failed.');
            }
            foreach (self::CLEAR as $table) {
                if ((int)$copy->query('SELECT COUNT(*) FROM '.$table)->fetchColumn()!==$counts[$table]) { throw new RuntimeException('Backup does not match trial records.'); }
            }
            if ((int)$copy->query('SELECT COUNT(*) FROM audit_events WHERE '.self::AUDIT_WHERE)->fetchColumn()!==$counts['financial audit events']) {
                throw new RuntimeException('Backup audit count mismatch.');
            }
            $copy=null;
            // Only the deletion guards on cleared tables are temporarily suspended. All original SQL is restored in the same transaction.
            $triggers=$db->query("SELECT name,tbl_name,sql FROM sqlite_master WHERE type='trigger' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
            $guards=['documents_no_delete','entries_no_delete','transfers_no_delete','audit_events_no_delete','reconciliations_no_delete',
                'maturity_no_delete','profit_share_closes_no_delete','profit_share_sources_no_delete','profit_share_allocations_no_delete',
                'profit_share_cancellations_no_delete','profit_share_dependencies_no_delete'];
            $dropped=[];
            foreach ($triggers as $trigger) {
                if (in_array($trigger['name'],$guards,true) && in_array($trigger['tbl_name'],[...self::CLEAR,'audit_events'],true) &&
                    preg_match('/\bBEFORE\s+DELETE\b/i',$trigger['sql'])) {
                    $db->exec('DROP TRIGGER "'.str_replace('"','""',$trigger['name']).'"');
                    $dropped[]=$trigger['sql'];
                }
            }
            if (count($dropped)!==count($guards)) { throw new RuntimeException('Expected immutable-record guards not found.'); }
            // Deferred foreign keys handle documents referencing earlier documents and their own reversals.
            $db->exec('PRAGMA defer_foreign_keys=ON');
            foreach (self::CLEAR as $table) { $db->exec('DELETE FROM '.$table); }
            $db->exec('DELETE FROM audit_events WHERE '.self::AUDIT_WHERE);
            foreach ($dropped as $sql) { $db->exec($sql); }
        
            // Keep the running numbering sequence; do not reuse printed financial references.
            $detail=$channel.' trial cutover; archived '.array_sum($counts).' records; verified backup '.basename($backup);
            $db->prepare("INSERT INTO audit_events(user_id,action,detail) VALUES (?,'Trial reset',?)")->execute([$id,$detail]);
            foreach (self::CLEAR as $table) {
                if ((int)$db->query('SELECT COUNT(*) FROM '.$table)->fetchColumn()!==0) { throw new RuntimeException('Trial records remain.'); }
            }
            if ($db->query('PRAGMA foreign_key_check')->fetch() || $db->query('PRAGMA integrity_check')->fetchColumn()!=='ok' ||
                (int)$db->query('SELECT COUNT(*) FROM ledger')->fetchColumn()!==0 ||
                $db->query("SELECT name,tbl_name,sql FROM sqlite_master WHERE type='trigger' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC)!==$triggers) {
                throw new RuntimeException('Post-reset validation failed.');
            }
            $db->exec('COMMIT');
            return ['counts'=>$counts,'backup'=>$backup];
        } catch (\Throwable $e) {
            $db->exec('ROLLBACK');
            throw $e;
        } finally { umask($mask); }
    }
}
