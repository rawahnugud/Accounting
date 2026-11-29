<?php
// Times the menu pages on this server's real books, as an administrator, without a browser.
// Run from the app folder: php scripts/time-pages.php   It changes nothing in the books.
declare(strict_types=1);

use App\Kernel;
use App\Security\StaffProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

require dirname(__DIR__).'/bootstrap/runtime.php';
$db = App\Database::open();
$email = $db->query('SELECT email FROM users WHERE is_admin=1 ORDER BY id LIMIT 1')->fetchColumn();
if (!$email) { fwrite(STDERR, "No administrator found.\n"); exit(1); }
$user = (new StaffProvider($db))->loadUserByIdentifier($email);
$storage = ($_SERVER['LARAVEL_STORAGE_PATH'] ?? dirname(__DIR__).'/storage').'/framework/sessions';
session_save_path($storage);
session_name('mt_accounting_session');
session_start();
$_SESSION['_sf2_attributes'] = ['_security_main' => serialize(new UsernamePasswordToken($user, 'main', $user->getRoles()))];
$_SESSION['_sf2_meta'] = ['u' => time(), 'c' => time(), 'l' => 0];
$id = session_id();
session_write_close();

fprintf(STDOUT, "PHP %s, OPcache %s, database %.1f MB, %d documents, %d entries\n", PHP_VERSION,
    function_exists('opcache_get_status') && (opcache_get_status(false)['opcache_enabled'] ?? false) ? 'on' : 'off',
    filesize($db->query('PRAGMA database_list')->fetch()['file']) / 1048576,
    $db->query('SELECT COUNT(*) FROM documents')->fetchColumn(), $db->query('SELECT COUNT(*) FROM entries')->fetchColumn());
$paths = array_slice($argv, 1) ?: ['/dashboard', '/statement', '/sale', '/receipt', '/ledger', '/reports', '/settings'];
foreach ($paths as $path) {
    $kernel = new Kernel($_SERVER['APP_ENV'] ?? 'production', false);
    $request = Request::create($path, 'GET', [], ['mt_accounting_session' => $id]);
    $start = microtime(true);
    $response = $kernel->handle($request);
    fprintf(STDOUT, "%6.2f s  %5d KB  %d  %s\n", microtime(true) - $start, strlen((string)$response->getContent()) / 1024, $response->getStatusCode(), $path);
    $kernel->terminate($request, $response);
}
@unlink($storage.'/sess_'.$id);
