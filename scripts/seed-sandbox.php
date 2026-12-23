<?php
declare(strict_types=1);
if (PHP_SAPI!=='cli') { http_response_code(404); exit(1); }
require dirname(__DIR__).'/bootstrap/runtime.php';
if (!App\Security\SensitiveAction::sandbox() || basename(dirname(__DIR__))!=='accounting-sandbox') {
    fwrite(STDERR,"This script only seeds an isolated sandbox.\n"); exit(1);
}
$db=App\Database::open();
$db->exec('BEGIN IMMEDIATE');
try {
    if ($db->query('SELECT 1 FROM users LIMIT 1')->fetchColumn() || $db->query('SELECT 1 FROM companies LIMIT 1')->fetchColumn()) {
        throw new RuntimeException('Sandbox must be empty.');
    }
    $admin=bin2hex(random_bytes(16)); $staff=bin2hex(random_bytes(16));
    $q=$db->prepare('INSERT INTO users(id,name,email,password,is_admin) VALUES (?,?,?,?,?)');
    $q->execute([1,'Sandbox Admin','sandbox-admin@example.test',password_hash($admin,PASSWORD_BCRYPT),1]);
    $q->execute([2,'Sandbox Staff','sandbox-staff@example.test',password_hash($staff,PASSWORD_BCRYPT),0]);
    $db->exec("INSERT INTO companies VALUES(1,'Sandbox — Test only','USD');
        INSERT INTO branches VALUES(1,1,'Training');
        INSERT INTO branch_staff VALUES(2,1,1,'cashier');
        INSERT INTO cash_accounts VALUES(1,1,1,'Test Bank','bank','USD'),(2,1,1,'Test Safe','safe','USD');
        INSERT INTO parties VALUES(1,1,'customer','Test Customer','USD',''),(2,1,'supplier','Test Supplier','USD',''),(3,1,'employee','Test Employee','USD','');
        INSERT INTO employee_logins VALUES(2,3);
        INSERT INTO numbering VALUES(1,'TEST',1)");
    $db->exec('COMMIT');
    echo "Sandbox administrator: sandbox-admin@example.test\nPassword: $admin\nSandbox staff: sandbox-staff@example.test\nPassword: $staff\nSave these credentials privately. No real financial data was copied.\n";
} catch (Throwable $e) { $db->exec('ROLLBACK'); fwrite(STDERR,$e->getMessage()."\n"); exit(1); }
