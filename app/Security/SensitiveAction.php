<?php
declare(strict_types=1);
namespace App\Security;

use PDO;

final class SensitiveAction
{
    public static function ownerEmail(): string
    {
        return trim((string)($_SERVER['ACCOUNTING_RESET_OWNER_EMAIL'] ?? ''));
    }

    public static function owner(string $email): bool
    {
        $owner=self::ownerEmail();
        return $owner!=='' && hash_equals($owner,$email);
    }

    /** Account-wide five attempts per five-minute window, independent of browser session. */
    public static function allow(PDO $db,string $purpose,int $user): bool
    {
        $window=intdiv(time(),300);
        $db->prepare('DELETE FROM password_reset_attempts WHERE window_id<?')->execute([$window-1]);
        $q=$db->prepare('INSERT INTO password_reset_attempts(ip_hash,window_id,attempts) VALUES (?,?,1)
            ON CONFLICT(ip_hash,window_id) DO UPDATE SET attempts=attempts+1 WHERE attempts<5');
        $q->execute([hash('sha256',$purpose.':'.$user),$window]);
        return $q->rowCount()===1;
    }

    public static function sandbox(): bool
    {
        return ($_SERVER['ACCOUNTING_SANDBOX'] ?? '')==='1';
    }
}
