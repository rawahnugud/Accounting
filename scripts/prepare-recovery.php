<?php
declare(strict_types=1);
use App\Security\Snapshots;

if (PHP_SAPI !== 'cli') exit(1);
require dirname(__DIR__).'/bootstrap/runtime.php';
umask(0077);
$name = $argv[1] ?? '';
if (!isset(Snapshots::history()[$name]) || ($argv[2]??'') !== '--prepare-copy') {
    throw new InvalidArgumentException("Choose a local snapshot filename and confirm with --prepare-copy. No live file will be replaced.\n");
}
$dir = Snapshots::directory();
$target = tempnam($dir, 'recovery-');
if (!$target) throw new RuntimeException('Cannot create recovery copy');
try {
    if (!copy($dir.'/'.$name, $target)) throw new RuntimeException('Copy failed');
    Snapshots::verify($target);
    $db=new PDO('sqlite:'.$target);
    $db->exec('DELETE FROM staff_sessions; DELETE FROM password_reset_tokens; DELETE FROM sessions');
    $db=null;
    Snapshots::verify($target);
    echo "Checked isolated recovery copy: $target\nNo live data was changed. Reconcile before switching.\n";
} catch (Throwable $e) {
    unlink($target);
    throw $e;
}
