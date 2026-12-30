<?php
declare(strict_types=1);

// One-time setup. The bank details stay in the company profile, outside source control.
if (PHP_SAPI !== 'cli' || $argc !== 3 || !preg_match('/^[0-9]{5,30}$/D', $argv[1])) {
    exit("Supply the existing account number and one quoted bank record.\n");
}
require dirname(__DIR__).'/bootstrap/runtime.php';
$record = trim($argv[2]);
$fields = array_map('trim', explode('|', $record));
if (count($fields)!==5 || in_array('', $fields, true) || strlen($record)>600
    || !preg_match('/^[0-9]+$/D',$fields[2]) || !preg_match('/^[A-Z]{3}$/D',$fields[3])
    || !preg_match('/^[A-Z]{2}[0-9]{2}[A-Z0-9]{11,30}$/D',$fields[4])) {
    throw new InvalidArgumentException('Check the bank, holder, account, currency and IBAN.');
}
$db=App\Database::open();
$db->beginTransaction();
$matches=[];
foreach ($db->query('SELECT company_id,payment,statement_payment FROM company_profiles') as $p) {
    if (preg_match('/^\s*Bank of Khartoum\s*,\s*'. $argv[1] .'\s*-/i', $p['payment'])) {
        $matches[]=$p;
    }
}
if (count($matches)!==1) {
    throw new RuntimeException('Expected one matching Bank of Khartoum profile. Nothing was changed.');
}
$profile=$matches[0];
if ($profile['statement_payment']===$record) {
    $db->rollBack();
    echo "Statement bank already configured.\n";
    exit(0);
}
if (trim($profile['statement_payment'])!=='') {
    throw new RuntimeException('Additional statement details already exist. Review Company details.');
}
$update=$db->prepare('UPDATE company_profiles SET statement_payment=? WHERE company_id=?');
$update->execute([$record,$profile['company_id']]);
$db->commit();
echo "Additional statement bank saved.\n";
