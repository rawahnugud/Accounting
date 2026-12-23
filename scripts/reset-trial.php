<?php
declare(strict_types=1);

// Explicit CLI-only wrapper. Never invoked automatically by migrations or update.
if (PHP_SAPI!=='cli') { http_response_code(404); exit(1); }
require dirname(__DIR__).'/bootstrap/runtime.php';

$opts=getopt('', ['apply','confirm:','actor:']);
$apply=isset($opts['apply']);
if ($apply && (($opts['confirm'] ?? '')!=='RESET-TRIAL-ENTRIES' || !is_string($opts['actor'] ?? null))) {
    fwrite(STDERR,"For live cutover supply --apply --confirm=RESET-TRIAL-ENTRIES --actor=ADMIN_EMAIL. Stop all staff posting first.\n"); exit(1);
}
try {
    $reset=new App\Accounting\TrialReset(App\Database::open());
    $result=$apply?$reset->apply($opts['actor']):$reset->preview();
    echo "Trial records to clear (all branches):\n";
    foreach ($result['counts'] as $name=>$count) { printf("  %-27s %d\n",$name,$count); }
    echo "Retained: users, accounts, rates, settings, staff leave, numbering, and non-transaction audit history.\n";
    if (!$apply) { echo "Dry run only; no changes made.\n"; exit(0); }
    if (!$result['backup']) { echo "Nothing to reset.\n"; exit(0); }
    echo "Verified private backup: ".$result['backup']."\n";
    echo "Trial reset verified. All ledger balances are zero. Enter actual opening balances before live posting.\n";
} catch (Throwable $e) {
    fwrite(STDERR,"Reset aborted: ".$e->getMessage()."\n"); exit(1);
}
