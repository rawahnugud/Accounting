<?php
declare(strict_types=1);
namespace App\Accounting;

use DomainException;
use PDO;

/** A date-specific presentation of posted balances. No journals are changed. */
final class Classification
{
    public const GROUPS=[
        'Current assets'=>'Assets', 'Non-current assets'=>'Assets',
        'Current liabilities'=>'Liabilities', 'Non-current liabilities'=>'Liabilities',
    ];
    public function __construct(private PDO $db) {}

    private function rows(string $sql,array $args):array
    {
        $query=$this->db->prepare($sql); $query->execute($args);
        return $query->fetchAll(PDO::FETCH_ASSOC);
    }

    public static function kind(string $account):string
    {
        return explode(':',$account,2)[0];
    }

    public static function eligible(string $account):bool
    {
        return (bool)preg_match('/^(cash|customer|supplier|creditor|employee|advance):[1-9][0-9]*$/D',$account);
    }

    public function balances(int $branch,string $day):array
    {
        return $this->rows('SELECT account,currency,SUM(native_minor) AS native,SUM(base_minor) AS amount,COUNT(*) AS n
            FROM ledger WHERE branch_id=? AND day<=? GROUP BY account,currency',[$branch,$day]);
    }

    public function review(int $branch,int $actor,string $account,string $currency,string $day,string $noncurrent,string $reason):void
    {
        Books::date($day);
        if (!(int)($this->rows('SELECT is_admin FROM users WHERE id=?',[$actor])[0]['is_admin'] ?? 0)) { throw new DomainException('Administrator access required.'); }
        if (!self::eligible($account) || trim($reason)==='' || mb_strlen($reason)>500 || $day>date('Y-m-d')) {
            throw new DomainException('Choose an eligible account, reporting date and classification reason.');
        }
        $balance=null;
        foreach ($this->balances($branch,$day) as $row) {
            if ($row['account']===$account && $row['currency']===$currency) { $balance=$row; break; }
        }
        if (!$balance || !(int)$balance['native'] || ((int)$balance['native']<0)!==((int)$balance['amount']<0)) {
            throw new DomainException('Reconcile the account balance before reviewing its classification.');
        }
        $precision=(int)$this->rows('SELECT decimals FROM currencies WHERE code=?',[$currency])[0]['decimals'];
        $part=Amounts::parse($noncurrent,$precision);
        if ($part>abs((int)$balance['native'])) { throw new DomainException('The non-current amount cannot exceed the account balance.'); }
        $this->db->prepare('INSERT INTO account_maturity_reviews(branch_id,account,currency,day,native_balance,base_balance,line_count,noncurrent_minor,reason,user_id)
            VALUES(?,?,?,?,?,?,?,?,?,?)')->execute([$branch,$account,$currency,$day,$balance['native'],$balance['amount'],$balance['n'],$part,trim($reason),$actor]);
    }

    /** Split in original and booked currency. A changed historical ledger invalidates its review. */
    public function classify(int $branch,string $day,?array $balances=null):array
    {
        $reviews=[];
        foreach ($this->rows('SELECT r.* FROM account_maturity_reviews r WHERE branch_id=? AND day=? AND id=(SELECT MAX(x.id) FROM account_maturity_reviews x
            WHERE x.branch_id=r.branch_id AND x.day=r.day AND x.account=r.account AND x.currency=r.currency)',[$branch,$day]) as $review) {
            $reviews[$review['account'].'@'.$review['currency']]=$review;
        }
        $result=[];
        foreach ($balances ?? $this->balances($branch,$day) as $r) {
            $kind=self::kind($r['account']); $native=(int)$r['native']; $base=(int)$r['amount'];
            if (!self::eligible($r['account']) && !in_array($kind,['asset','asset_depreciation'],true)) { continue; }
            $key=$r['account'].'@'.$r['currency'];
            $fixed=in_array($kind,['asset','asset_depreciation'],true);
            $side=$fixed || ($native!==0?$native>0:$base>=0) ? 'assets' : 'liabilities';
            $review=$reviews[$key] ?? null;
            $valid=$review && (int)$review['native_balance']===$native && (int)$review['base_balance']===$base && (int)$review['line_count']===(int)$r['n'];
            $part=$fixed?abs($native):($valid?(int)$review['noncurrent_minor']:0);
            // A contra-asset remains an asset deduction; its sign is not a liability.
            $longNative=$fixed?$native:($native<0?-$part:$part);
            $longBase=$fixed?$base:($part && $native ? ($base<0?-1:1)*Amounts::ratio(abs($base),$part,abs($native)):0);
            $result[$key]=$r+[
                'side'=>$side,'current_native'=>$native-$longNative,'current_base'=>$base-$longBase,
                'long_native'=>$longNative,'long_base'=>$longBase,'fixed'=>$fixed,
                'reviewed'=>(bool)$valid,
                'needs_review'=>!$fixed && (($kind==='creditor' && ($native!==0 || $base!==0) && !$valid) || ($review && !$valid)
                    || ($native!==0 && (($native<0)!==($base<0))) || ($native===0 && $base!==0)),
            ];
        }
        return $result;
    }

    public static function sections(string $account,?array $row):array
    {
        $kind=self::kind($account);
        if (in_array($kind,['asset','asset_depreciation'],true)) { return ['Non-current assets']; }
        if (!self::eligible($account)) { return []; }
        if (!$row || (!$row['native'] && !$row['amount'])) {
            return match($kind) {
                'cash','advance'=>['Current assets'],
                'customer','supplier'=>['Current assets','Current liabilities'],
                default=>['Current liabilities'],
            };
        }
        $side=$row['side'];
        $groups=[];
        if ($row['current_native'] || $row['current_base']) { $groups[]='Current '.$side; }
        if ($row['long_native'] || $row['long_base']) { $groups[]='Non-current '.$side; }
        return $groups;
    }
}
