<?php
declare(strict_types=1);

// Explicit cPanel-only cutover. Never invoked by a migration, HTTP route or update script.
if (PHP_SAPI!=='cli') { http_response_code(404); exit(1); }
require dirname(__DIR__).'/bootstrap/runtime.php';

$clear=[
    'profit_share_dependencies','profit_share_sources','profit_share_allocations','profit_share_cancellations','profit_share_closes',
    'matches','match_history','schedules','document_numbers','requests','imports','statement_checks','supplier_checks',
    'reconciliations','account_maturity_reviews','entries','documents','treasury_transfers','periods',
];
$keep=[
    'users','currencies','companies','branches','cash_accounts','branch_staff','parties','rates','staff_leave',
    'credit_limits','employee_terms','service_categories','company_profiles','numbering','employee_logins','approval_limits',
    'supplier_fees','fixed_assets','profit_share_access','password_reset_attempts','password_reset_tokens','sessions','migrations',
];
// Preserve settings/security history. Trial document references must not point at newly reused IDs.
$auditWhere="action IN ('post','Amend document','Delete document','approval requested','approve','discard entry','import','cancel import',
    'Match profit settlement','Close profit sharing','Reopen profit sharing','installment','account maturity','close period','revalue')
    OR detail GLOB '*D-[0-9]*' OR detail GLOB '*T-[0-9]*'";

$opts=getopt('', ['apply','confirm:','actor:']);
$apply=isset($opts['apply']);
if ($apply && (($opts['confirm'] ?? '')!=='RESET-TRIAL-ENTRIES' || !is_string($opts['actor'] ?? null))) {
    fwrite(STDERR,"For live cutover supply --apply --confirm=RESET-TRIAL-ENTRIES --actor=ADMIN_EMAIL. Stop all staff posting first.\n"); exit(1);
}
$db=App\Database::open();
$inTransaction=false; $backup=null;
try {
    // Fail closed on future schema changes rather than silently retain unknown financial tables.
    $tables=$db->query("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name")->fetchAll(PDO::FETCH_COLUMN);
    $unknown=array_diff($tables,[...$clear,...$keep,'audit_events']);
    $missing=array_diff([...$clear,...$keep,'audit_events'],$tables);
    if ($unknown || $missing) { throw new RuntimeException('Unexpected schema; run the normal update and review this reset before proceeding.'); }
    $counts=[];
    $db->exec($apply?'BEGIN IMMEDIATE':'BEGIN');
    $inTransaction=true;
    foreach ($clear as $table) { $counts[$table]=(int)$db->query('SELECT COUNT(*) FROM '.$table)->fetchColumn(); }
    $counts['financial audit events']=(int)$db->query('SELECT COUNT(*) FROM audit_events WHERE '.$auditWhere)->fetchColumn();
    echo "Trial records to clear (all branches):\n";
    foreach ($counts as $name=>$count) { printf("  %-27s %d\n",$name,$count); }
    echo "Retained: users, accounts, rates, settings, staff leave, numbering, and non-transaction audit history.\n";
    if (!$apply || !array_sum($counts)) {
        $db->exec('ROLLBACK'); $inTransaction=false;
        echo $apply?"Nothing to reset.\n":"Dry run only; no changes made.\n"; exit(0);
    }
    $actor=$db->prepare('SELECT id FROM users WHERE email=? AND is_admin=1');
    $actor->execute([$opts['actor']]); $id=$actor->fetchColumn(); $actor->closeCursor();
    if (!$id) { throw new RuntimeException('Specify an existing administrator email.'); }
    // Pending previews can contain trial transactions. Never let them be committed after cutover.
    $stageDir=dirname(__DIR__).'/storage/app/private/imports';
    foreach (glob($stageDir.'/*.json') ?: [] as $file) {
        if (filemtime($file)>=time()-3600) { throw new RuntimeException('Cancel pending CSV imports or wait for their one-hour expiry before reset.'); }
    }

    // Hold the writer lock while taking a consistent backup on a separate read connection.
    $dir=getenv('ACCOUNTING_BACKUPS') ?: (getenv('HOME').'/accounting-backups');
    umask(0077);
    if (!is_dir($dir) && !mkdir($dir,0700,true) && !is_dir($dir)) { throw new RuntimeException('Cannot create backup directory.'); }
    $dir=realpath($dir); $public=realpath(dirname(__DIR__).'/public');
    if (!$dir || !$public || $dir===$public || str_starts_with($dir,$public.'/')) { throw new RuntimeException('Keep backups outside public/.'); }
    $backup=$dir.'/pre-live-reset-'.gmdate('Ymd-His').'-'.bin2hex(random_bytes(8)).'.sqlite';
    $fp=fopen($backup,'xb'); if (!$fp) { throw new RuntimeException('Cannot reserve backup file.'); } fclose($fp);
    chmod($backup,0600);
    $source=App\Database::open();
    $source->exec('VACUUM INTO '.$source->quote($backup));
    $source=null;
    $copy=new PDO('sqlite:'.$backup,null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    if ($copy->query('PRAGMA integrity_check')->fetchColumn()!=='ok' || $copy->query('PRAGMA foreign_key_check')->fetch()) {
        throw new RuntimeException('Snapshot integrity verification failed.');
    }
    foreach ($clear as $table) {
        if ((int)$copy->query('SELECT COUNT(*) FROM '.$table)->fetchColumn()!==$counts[$table]) { throw new RuntimeException('Backup does not match trial records.'); }
    }
    if ((int)$copy->query('SELECT COUNT(*) FROM audit_events WHERE '.$auditWhere)->fetchColumn()!==$counts['financial audit events']) {
        throw new RuntimeException('Backup audit count mismatch.');
    }
    $copy=null;
    echo "Verified private backup: ".$backup."\n";

    // Only the deletion guards on cleared tables are temporarily suspended. All original SQL is restored in the same transaction.
    $triggers=$db->query("SELECT name,tbl_name,sql FROM sqlite_master WHERE type='trigger' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC);
    $guards=['documents_no_delete','entries_no_delete','transfers_no_delete','audit_events_no_delete','reconciliations_no_delete',
        'maturity_no_delete','profit_share_closes_no_delete','profit_share_sources_no_delete','profit_share_allocations_no_delete',
        'profit_share_cancellations_no_delete','profit_share_dependencies_no_delete'];
    $dropped=[];
    foreach ($triggers as $trigger) {
        if (in_array($trigger['name'],$guards,true) && in_array($trigger['tbl_name'],[...$clear,'audit_events'],true) &&
            preg_match('/\bBEFORE\s+DELETE\b/i',$trigger['sql'])) {
            $db->exec('DROP TRIGGER "'.str_replace('"','""',$trigger['name']).'"');
            $dropped[]=$trigger['sql'];
        }
    }
    if (count($dropped)!==count($guards)) { throw new RuntimeException('Expected immutable-record guards not found.'); }
    // Deferred foreign keys handle documents referencing earlier documents and their own reversals.
    $db->exec('PRAGMA defer_foreign_keys=ON');
    foreach ($clear as $table) { $db->exec('DELETE FROM '.$table); }
    $db->exec('DELETE FROM audit_events WHERE '.$auditWhere);
    foreach ($dropped as $sql) { $db->exec($sql); }

    // Keep the running numbering sequence; do not reuse printed financial references.
    $detail='CLI trial cutover; archived '.array_sum($counts).' records; verified backup '.basename($backup);
    $db->prepare("INSERT INTO audit_events(user_id,action,detail) VALUES (?,'Trial reset',?)")->execute([$id,$detail]);
    foreach ($clear as $table) {
        if ((int)$db->query('SELECT COUNT(*) FROM '.$table)->fetchColumn()!==0) { throw new RuntimeException('Trial records remain.'); }
    }
    if ($db->query('PRAGMA foreign_key_check')->fetch() || $db->query('PRAGMA integrity_check')->fetchColumn()!=='ok' ||
        (int)$db->query('SELECT COUNT(*) FROM ledger')->fetchColumn()!==0 ||
        $db->query("SELECT name,tbl_name,sql FROM sqlite_master WHERE type='trigger' ORDER BY name")->fetchAll(PDO::FETCH_ASSOC)!==$triggers) {
        throw new RuntimeException('Post-reset validation failed.');
    }
    $db->exec('COMMIT'); $inTransaction=false;
    echo "Trial reset verified. All ledger balances are zero. Enter actual opening balances before live posting.\n";
} catch (Throwable $e) {
    if ($inTransaction) { $db->exec('ROLLBACK'); }
    fwrite(STDERR,"Reset aborted: ".$e->getMessage()."\n");
    exit(1);
}
