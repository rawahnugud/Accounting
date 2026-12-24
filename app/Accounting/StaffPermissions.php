<?php
declare(strict_types=1);
namespace App\Accounting;

use PDO;
use DomainException;

/** Null means the existing branch role defaults; explicit lists are deny-by-default. */
final class StaffPermissions
{
    public const MODULES = [
        'dashboard'=>'Dashboard (all workspace totals)',
        'sales'=>'Ticket sales and credits',
        'payments'=>'Customer receipts and supplier payments',
        'accounts'=>'Account directory and statements (all accounts)',
        'journal'=>'Journal, documents and exports (all entries)',
        'treasury'=>'Banks and cash safes',
        'staff'=>'Staff and salaries',
        'reports'=>'Management reports (all accounts)',
        'daily'=>'Daily review (all cash accounts)',
        'search'=>'Workspace search (all accounts and documents)',
    ];
    public static function read(PDO $db,int $user,int $branch,bool $admin=false): ?array
    {
        if ($admin) { return null; }
        $q=$db->prepare('SELECT permissions FROM staff_permissions WHERE user_id=? AND branch_id=?');
        $q->execute([$user,$branch]); $value=$q->fetchColumn();
        if ($value===false) { return null; }
        $list=json_decode((string)$value,true);
        return is_array($list)?array_values(array_intersect(array_keys(self::MODULES),$list)):[];
    }
    public static function allows(?array $permissions,string $module): bool
    {
        return $permissions===null || in_array($module,$permissions,true);
    }
    public static function module(string $kind): string
    {
        return match($kind) {
            'sale','reissue','refund'=>'sales',
            'receipt','customer_refund','supplier_payment','supplier_refund'=>'payments',
            'opening','deposit','withdrawal','transfer','fee'=>'treasury',
            'payroll','salary_payment','advance','recovery'=>'staff',
            'liability','loan','repayment','opening_party','balance_transfer','reverse'=>'journal',
            default=>'admin-only'
        };
    }
    public static function operation(?array $permissions,string $kind): bool
    {
        return $permissions===null || self::allows($permissions,self::module($kind));
    }
    public static function save(PDO $db,int $user,int $branch,array $form): void
    {
        $mode=$form['permission_mode'] ?? null;
        if ($mode===null) { return; }
        if ($mode==='default') {
            $db->prepare('DELETE FROM staff_permissions WHERE user_id=? AND branch_id=?')->execute([$user,$branch]);
            return;
        }
        if ($mode!=='custom') { throw new DomainException('Choose an access mode.'); }
        $modules=array_values(array_filter(array_keys(self::MODULES),fn($k)=>($form['perm_'.$k] ?? '')==='1'));
        if (!array_diff($modules,['search'])) { throw new DomainException('Select at least one access permission.'); }
        $db->prepare('INSERT INTO staff_permissions VALUES (?,?,?) ON CONFLICT(user_id,branch_id) DO UPDATE SET permissions=excluded.permissions')
            ->execute([$user,$branch,json_encode($modules,JSON_THROW_ON_ERROR)]);
    }
    public static function landing(?array $permissions): array
    {
        foreach (['dashboard'=>'dashboard','sales'=>'services','payments'=>'services','accounts'=>'statement','journal'=>'ledger',
            'treasury'=>'banks','staff'=>'staff-salaries','reports'=>'reports','daily'=>'daily_review','search'=>'search'] as $module=>$section) {
            if (!self::allows($permissions,$module)) { continue; }
            if ($section==='daily_review') { return ['daily_review',[]]; }
            if ($section==='search') { continue; } // search is a dialog, not a standalone landing page
            return [in_array($section,['services','banks','staff-salaries'],true)?'work_area':'office',['section'=>$section]];
        }
        return ['home',[]];
    }
}
