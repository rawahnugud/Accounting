<?php
declare(strict_types=1);

namespace App\Accounting;

use DomainException;
use InvalidArgumentException;
use PDO;

final class Treasury
{
    public function __construct(private PDO $db)
    {
        $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $db->exec('PRAGMA foreign_keys = ON');
        $db->exec('PRAGMA recursive_triggers = ON');
        $db->exec('PRAGMA busy_timeout = 5000');
        if (!(int) $db->query('PRAGMA foreign_keys')->fetchColumn()) {
            throw new DomainException('Enable SQLite foreign keys before starting a transaction.');
        }
    }

    /** Called by a trusted adapter after authentication and branch authorization. */
    public function transfer(int $company, int $branch, int $source, int $destination,
        string $currency, string $amount, string $key, string $actor): int
    {
        return $this->post($company, $branch, $source, $destination, $currency, $amount, $key, $actor, null);
    }

    public function transferForStaff(int $userId, int $company, int $branch, int $source,
        int $destination, string $currency, string $amount, string $key): int
    {
        return $this->post($company, $branch, $source, $destination, $currency, $amount, $key,
            'staff:'.$userId, $userId);
    }

    private function post(int $company, int $branch, int $source, int $destination,
        string $currency, string $amount, string $key, string $actor, ?int $userId): int
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            if ($userId !== null) {
                $allowed = $this->db->prepare("SELECT 1 FROM branch_staff
                    WHERE user_id = ? AND branch_id = ? AND company_id = ? AND role = 'cashier'");
                $allowed->execute([$userId, $branch, $company]);
                if (!$allowed->fetchColumn() || !StaffPermissions::allows(StaffPermissions::read($this->db,$userId,$branch),'treasury')) {
                    throw new BranchAccessDenied('Transfer permission required.');
                }
            }
            $minor = $this->minorUnits($currency, $amount);
            $postedAt=date('Y-m-d H:i:s');
            // Staff requests check the balance atomically, on the same local day used by the ledger.
            // A legitimate retry must still resolve to its original immutable transfer.
            if ($userId!==null) {
                $existing=$this->db->prepare('SELECT 1 FROM treasury_transfers WHERE company_id=? AND request_key=?');
                $existing->execute([$company,$key]);
                if (!$existing->fetchColumn() && (new Books($this->db,$branch,$userId))->overdraws(
                    [['account'=>"cash:$source",'native'=>-$minor]],substr($postedAt,0,10))) {
                    throw new DomainException('This leaves the bank or safe below zero. Record it under New entry so an administrator can approve it.');
                }
            }
            $id = $this->record([$company, $branch, $source, $destination, $currency, $minor, $key, $actor],$postedAt);
            $this->db->exec('COMMIT');
            return $id;
        } catch (\Throwable $error) {
            $this->db->exec('ROLLBACK');
            throw $error;
        }
    }

    private function minorUnits(string $currency, string $amount): int
    {
        $precision = $this->db->prepare('SELECT decimals FROM currencies WHERE code = ?');
        $precision->execute([$currency]);
        $decimals = $precision->fetchColumn();
        $precision->closeCursor();
        if ($decimals === false || !preg_match('/\A([0-9]+)(?:\.([0-9]+))?\z/', $amount, $match)) {
            throw new InvalidArgumentException('Enter a known currency and a positive decimal amount.');
        }
        $fraction = $match[2] ?? '';
        if (strlen($fraction) > (int) $decimals) {
            throw new InvalidArgumentException(sprintf('Use at most %d decimal places.', $decimals));
        }
        $digits = ltrim($match[1] . str_pad($fraction, (int) $decimals, '0'), '0');
        if ($digits === '' || (string)(int)$digits !== $digits) {
            throw new InvalidArgumentException('Amount outside the supported range.');
        }
        return (int)$digits;
    }

    private function record(array $values,string $postedAt): int
    {
        $insert = $this->db->prepare('INSERT INTO treasury_transfers
            (company_id, branch_id, source_id, destination_id, currency, amount_minor, request_key, actor, posted_at)
            VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?) ON CONFLICT(company_id, request_key) DO NOTHING');
        // Local time, so the ledger day and period-close check match the office's date.
        $insert->execute([...$values,$postedAt]);

        // Both a fresh submission and an identical retry resolve to the same immutable row.
        $find = $this->db->prepare('SELECT id FROM treasury_transfers WHERE company_id = ?
            AND branch_id = ? AND source_id = ? AND destination_id = ? AND currency = ?
            AND amount_minor = ? AND request_key = ? AND actor = ?');
        $find->execute($values);
        $id = $find->fetchColumn();
        if ($id === false) {
            throw new DomainException('Request key already used with different transfer details.');
        }
        return (int)$id;
    }
}
