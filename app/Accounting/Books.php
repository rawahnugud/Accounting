<?php
declare(strict_types=1);
namespace App\Accounting;

use PDO;
use DomainException;
use Symfony\Component\Uid\Uuid;

final class Books
{
    public const ADMIN_TYPES = ['opening','opening_party','reverse','deposit','withdrawal','payroll','advance','recovery','salary_payment','liability','loan'];
    public const ASSET_TYPES=['asset_opening','asset_purchase','asset_depreciation'];
    public const EXPENSE_CATEGORIES = ['Rent','Utilities','Staff costs','Visa and government fees','Bank charges','Office supplies','Marketing','Transport','Communication','Maintenance'];
    public const TYPES = [
        'sale'=>'Service sale', 'reissue'=>'Ticket reissue (incremental amounts)', 'refund'=>'Customer and supplier credit',
        'receipt'=>'Customer receipt', 'supplier_payment'=>'Supplier payment', 'customer_refund'=>'Pay customer refund',
        'supplier_refund'=>'Receive supplier refund', 'liability'=>'Record creditor obligation', 'profit_share_credit'=>'Profit share credit', 'loan'=>'Receive a creditor loan', 'repayment'=>'Repay creditor',
        'payroll'=>'Accrue salary', 'salary_payment'=>'Pay salary', 'advance'=>'Employee advance', 'recovery'=>'Recover advance from salary',
        'opening_party'=>'Opening customer or supplier balance', 'opening'=>'Opening cash balance', 'deposit'=>'Owner contribution', 'withdrawal'=>'Owner withdrawal',
        'fee'=>'Bank fee or expense', 'transfer'=>'Bank or safe transfer',
        'balance_transfer'=>'Journal transfer', 'asset_opening'=>'Enter opening fixed asset value', 'asset_purchase'=>'Record fixed asset purchase',
        'asset_depreciation'=>'Record depreciation', 'reverse'=>'Reverse or delete document'
    ];
    public function __construct(private PDO $db, private int $branch, private int $actor) {}
    public function rows(string $sql, array $args=[]): array
    {
        $q=$this->db->prepare($sql);
        $q->execute($args);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }
    private function one(string $sql, array $args): array
    {
        return $this->rows($sql,$args)[0] ?? throw new DomainException('The selected record is unavailable.');
    }
    public static function date(string $value): string
    {
        $date=\DateTimeImmutable::createFromFormat('!Y-m-d',$value);
        if (!$date || $date->format('Y-m-d') !== $value) { throw new DomainException('Enter a valid date.'); }
        return $value;
    }
    private array $overrides=[];
    private array $viewRates=[];
    private function rate(string $currency,string $day,bool $forView=false): array
    {
        $row=$this->one('SELECT c.reporting_currency AS base, n.decimals AS places, r.decimals AS base_places
            FROM branches b JOIN companies c ON c.id=b.company_id JOIN currencies r ON r.code=c.reporting_currency
            JOIN currencies n ON n.code=? WHERE b.id=?',[$currency,$this->branch]);
        // Latest rate on or before the day, preferring this branch over the company's other branches; otherwise the first later rate.
        if ($currency===$row['base']) { return $row+['rate'=>'1','effective'=>null]; }
        if (!$forView && isset($this->overrides[$currency])) { return $row+['rate'=>$this->overrides[$currency],'effective'=>null]; }
        $rate=$this->rows('SELECT r.rate,r.effective FROM rates r JOIN branches b ON b.id=r.branch_id
            JOIN branches me ON me.id=? AND me.company_id=b.company_id WHERE r.currency=?
            ORDER BY r.effective>?, r.branch_id<>me.id, CASE WHEN r.effective<=? THEN r.effective END DESC, r.effective LIMIT 1',
            [$this->branch,$currency,$day,$day])[0] ?? throw new DomainException("No exchange rate for $currency yet. An administrator can add one in the control panel under Set exchange rate.");
        return $row+$rate;
    }
    private function convert(int $amount,array $rate,bool $toBase,bool $displayOnly=false): int
    {
        $scaled=Amounts::parse($rate['rate'],6);
        if (!$scaled || $scaled>1000000000000) { throw new DomainException('Rate must be positive and at most one million.'); }
        $factor=10**(6+$rate['base_places']-$rate['places']);
        return $toBase ? Amounts::ratio($amount,$factor,$scaled) : Amounts::ratio($amount,$scaled,$factor,$displayOnly);
    }
    /** A reporting-currency amount shown in another currency at the rate on the day. Read only; nothing is posted. */
    public function fromBase(int $base,string $currency,string $day,bool $displayOnly=false): int
    {
        if (!$base) { return 0; }
        return ($base<0?-1:1)*$this->convert(abs($base),$this->displayRate($currency,$day),false,$displayOnly);
    }

    /** Saved rate used for display, not a transaction-level override. */
    public function displayRate(string $currency,string $day): array
    {
        return $this->viewRates[$currency.'|'.$day] ??= $this->rate($currency,$day,true);
    }

    /** Current equivalent of a signed native balance, converting directly between
     * native currencies through the base rate. Round once, in the target minor unit. */
    public function currentEquivalent(int $native,string $from,string $to,string $day): int
    {
        if (!$native || $from===$to) { return $native; }
        $source=$this->displayRate($from,$day); $target=$this->displayRate($to,$day);
        if (($source['effective'] ?? $day)>$day || ($target['effective'] ?? $day)>$day) { throw new DomainException('No effective exchange rate for this date.'); }
        $a=Amounts::parse($source['rate'],6); $b=Amounts::parse($target['rate'],6);
        if (!$a || !$b || max($a,$b)>1000000000000) { throw new DomainException('Rate must be positive and at most one million.'); }
        $delta=$target['places']-$source['places'];
        if ($delta>0) { $b*=10**$delta; } elseif ($delta<0) { $a*=10**(-$delta); }
        return ($native<0?-1:1)*Amounts::ratio(abs($native),$b,$a,displayOnly:true);
    }

    /**
     * True when a payment line leaves its bank or safe below zero on the day.
     * $posted says the lines are already in the ledger, so they are not added again.
     */
    public function overdraws(array $lines,string $day,bool $posted=false): bool
    {
        foreach ($lines as $l) {
            if (!str_starts_with($l['account'],'cash:') || $l['native']>=0) { continue; }
            $held=(int)$this->rows('SELECT COALESCE(SUM(native_minor),0) AS n FROM ledger WHERE branch_id=? AND account=? AND day<=?',[$this->branch,$l['account'],$day])[0]['n'];
            if ($held+($posted?0:$l['native'])<0) { return true; }
        }
        return false;
    }
    /**
     * Restate foreign-currency balances at the day's rate and post the difference to exchange differences.
     * The adjustment reverses the next day, so later settlements still book FX against historical carrying values.
     * Runs inside the caller's write transaction. Returns the new document ids, or none when nothing changes.
     */
    public function revalue(string $day): array
    {
        $day=self::date($day);
        if (!$this->one('SELECT is_admin FROM users WHERE id=?',[$this->actor])['is_admin']) { throw new DomainException('Administrator access required.'); }
        $closed=$this->rows('SELECT closed_through FROM periods WHERE branch_id=?',[$this->branch]);
        if ($closed && $day<=$closed[0]['closed_through']) { throw new DomainException('This period is closed.'); }
        $base=$this->one('SELECT c.reporting_currency AS base FROM branches b JOIN companies c ON c.id=b.company_id WHERE b.id=?',[$this->branch])['base'];
        $this->overrides=[];
        $lines=[]; $rates=[];
        foreach ($this->rows("SELECT account,currency,SUM(native_minor) AS native,SUM(base_minor) AS base FROM ledger
            WHERE branch_id=? AND day<=? AND instr(account,':')>0 AND currency<>? GROUP BY account,currency",[$this->branch,$day,$base]) as $r) {
            $rate=$this->rate($r['currency'],$day);
            $native=(int)$r['native'];
            $target=$native ? ($native<0?-1:1)*$this->convert(abs($native),$rate,true) : 0;
            if ($difference=$target-(int)$r['base']) { $lines[]=[$r['account'],$r['currency'],$difference,$rate['rate']]; $rates[$r['currency']]=$rate['rate']; }
        }
        if (!$lines) { return []; }
        $lines[]=['fx',$base,-array_sum(array_column($lines,2)),'1'];
        $ids=[];
        foreach ([[$day,1,'Revaluation'],[(new \DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d'),-1,'Revaluation reversal']] as [$date,$sign,$label]) {
            $key=(string)Uuid::v4();
            $this->db->prepare("INSERT INTO documents(branch_id,user_id,kind,day,due,reference,details,related_id,request_key,fingerprint) VALUES (?,?,'revaluation',?,?,?,?,?,?,?)")
                ->execute([$this->branch,$this->actor,$date,$date,"$label $day",json_encode(['rates'=>$rates],JSON_THROW_ON_ERROR),$ids[0] ?? null,$key,hash('sha256',$key)]);
            $ids[]=$id=(int)$this->db->lastInsertId();
            $insert=$this->db->prepare('INSERT INTO entries(document_id,account,currency,native_minor,base_minor,rate) VALUES (?,?,?,?,?,?)');
            foreach ($lines as [$account,$currency,$amount,$rate]) { $insert->execute([$id,$account,$currency,$account==='fx'?$sign*$amount:0,$sign*$amount,$rate]); }
        }
        return $ids;
    }
    /** $guard refuses an entry that overdraws a bank or safe, checked under the write lock so two saves cannot both pass. */
    public function transact(array $f, bool $preview=false, bool $guard=false): array
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $result=$this->transactWithinTransaction($f,$preview,$guard);
            $this->db->exec($preview ? 'ROLLBACK' : 'COMMIT');
            return $result;
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }
    /** Caller owns the write transaction, including approval state and audit. */
    public function transactWithinTransaction(array $f,bool $preview=false,bool $guard=false): array
    {
        $result=$this->build($f,$preview,$guard);
        // A booking with several passengers saves one sale per passenger, all under the first one's reference, so each ticket can be refunded on its own.
        foreach ($this->morePassengers($f) as $more) {
            $next=$this->build($more,$preview,$guard);
            $result['lines']=[...$result['lines'],...$next['lines']];
            $result['ids'][]=$next['id'];
        }
        return $result;
    }
    /** The sale form's extra passenger rows (passenger2, ticket2, amount2, cost2, ...) as one sale form each; a blank price or cost repeats the first passenger's. */
    private function morePassengers(array $f): array
    {
        if (($f['kind'] ?? '')!=='sale' || isset($f['amend'])) { return []; }
        $shared=array_filter($f,fn($k)=>!preg_match('/^(passenger|ticket|amount|cost)\d+$/',(string)$k),ARRAY_FILTER_USE_KEY);
        $shared['reference']=trim($f['reference'] ?? '') ?: 'MT-'.strtoupper(substr((string)($f['request_key'] ?? ''),0,8));
        $forms=[];
        for ($i=2; $i<=99; $i++) {
            $name=trim((string)($f['passenger'.$i] ?? ''));
            if ($name==='') { continue; }
            $row=['passenger'=>$name,'ticket'=>$f['ticket'.$i] ?? '','request_key'=>Uuid::v5(Uuid::fromString((string)$f['request_key']),'passenger'.$i)->toRfc4122()]+$shared;
            if (trim((string)($f['cost'.$i] ?? ''))!=='') { $row['cost']=$f['cost'.$i]; }
            // An own price drops the first passenger's converted amount but keeps the rate it implied, saved by the first build.
            if (trim((string)($f['amount'.$i] ?? ''))!=='') {
                $row['amount']=$f['amount'.$i]; unset($row['converted']);
                $source=($f['currency'] ?? '') ?: '';
                if (trim($f['override'] ?? '')==='' && isset($this->overrides[$source])) { $row['override']=$this->overrides[$source]; }
            }
            $forms[]=$row;
        }
        return $forms;
    }
    /** Used when an allocation cancellation already owns the SQLite write transaction. */
    public function postWithinTransaction(array $form): array
    {
        return $this->build($form,false);
    }
    private function build(array $f,bool $preview,bool $guard=false,bool $allowMatchFx=false): array
    {
        $access=$this->one("SELECT u.is_admin, s.role FROM users u LEFT JOIN branch_staff s ON s.user_id=u.id AND s.branch_id=? WHERE u.id=?",[$this->branch,$this->actor]);
        $admin=(bool)$access['is_admin'];
        if (!$admin && $access['role']!=='cashier') { throw new DomainException('Posting permission required.'); }
        $kind=$f['kind'] ?? '';
        // Use the existing repayment rules, including journal access and linked obligation checks.
        if ($kind==='supplier_payment' && preg_match('/^creditor:([1-9][0-9]*)$/D',(string)($f['supplier'] ?? ''),$payee)) {
            $kind=$f['kind']='repayment';
            $f['creditor']=$payee[1];
            unset($f['supplier']);
        }
        if ($kind==='profit_share_credit') throw new DomainException('This historical profit-sharing entry is locked.');
        if (!$admin && !StaffPermissions::operation(StaffPermissions::read($this->db,$this->actor,$this->branch),$kind==='reverse'?($this->rows('SELECT kind FROM documents WHERE branch_id=? AND id=?',[$this->branch,(int)($f['related'] ?? 0)])[0]['kind'] ?? ''):$kind)) { throw new DomainException('Posting permission required.'); }
        if (!isset(self::TYPES[$kind])) { throw new DomainException('Choose an operation.'); }
        if (in_array($kind,self::ASSET_TYPES,true) && !$admin) { throw new DomainException('Administrator access required.'); }
        // Sales staff (the cashier branch role) record every operation; only the control panel stays with administrators.
        $day=self::date($f['day'] ?? '');
        $due=self::date(($f['due'] ?? '') ?: $day);
        $ref=trim($f['reference'] ?? '');
        $key=$f['request_key'] ?? '';
        if ($ref==='') { $ref='MT-'.strtoupper(substr($key,0,8)); }
        if (strlen($ref)>160 || !preg_match('/\A[a-f\d-]{36}\z/i',$key)) { throw new DomainException('Enter a reference and reopen the form if it expired.'); }
        unset($f['_token'],$f['mode']); ksort($f);
        $fingerprint=hash('sha256',json_encode([$this->actor,$f],JSON_THROW_ON_ERROR));
        $old=$this->rows('SELECT id,fingerprint FROM documents WHERE branch_id=? AND request_key=?',[$this->branch,$key]);
        if ($old) {
            if ($old[0]['fingerprint']!==$fingerprint) { throw new DomainException('Request already used with different details.'); }
            return ['id'=>$old[0]['id'],'lines'=>[]];
        }
        $draft=$this->rows('SELECT id,state,requested_by FROM requests WHERE branch_id=? AND request_key=?',[$this->branch,$key])[0] ?? null;
        if ($draft && ($draft['state']!=='pending' || (!$admin && (int)$draft['requested_by']!==$this->actor))) {
            throw new DomainException('This unfinished entry is no longer available.');
        }
        $closed=$this->rows('SELECT closed_through FROM periods WHERE branch_id=?',[$this->branch]);
        if ($closed && $day<=$closed[0]['closed_through']) { throw new DomainException('This period is closed.'); }
        $branch=$this->one('SELECT c.reporting_currency AS base FROM branches b JOIN companies c ON c.id=b.company_id WHERE b.id=?',[$this->branch]);
        $base=$branch['base'];
        $cash=function(string $field) use ($f):array {
            if (empty($f[$field])) { throw new DomainException($field==='destination'?'Choose the destination bank or safe.':'Choose the bank or safe.'); }
            $a=$this->one('SELECT id,currency FROM cash_accounts WHERE branch_id=? AND id=?',[$this->branch,$f[$field]]);
            return ['cash:'.$a['id'],$a['currency']];
        };
        // Preserve existing numeric supplier IDs. Tagged payments were normalized above.
        $costKind='supplier';
        if (in_array($kind,['sale','reissue','refund'],true) && preg_match('/^creditor:([1-9][0-9]*|new)$/D',(string)($f['supplier'] ?? ''),$choice)) {
            $costKind='creditor';
            $f['creditor']=$choice[1];
            $f['new_creditor']=$f['new_supplier'] ?? '';
        }
        if ($kind==='sale') {
            foreach (['customer'=>'currency',$costKind=>'cost_currency'] as $type=>$currencyField) {
                if (($f[$type] ?? '')!=='new') { continue; }
                $name=trim($f['new_'.$type] ?? '');
                if ($name==='' || strlen($name)>200) { throw new DomainException('Enter the new account name.'); }
                $currency=($f[$currencyField] ?? '') ?: $base;
                $this->one('SELECT code FROM currencies WHERE code=?',[$currency]);
                $this->db->prepare('INSERT INTO parties(branch_id,kind,name,currency) VALUES (?,?,?,?)
                    ON CONFLICT(branch_id,kind,name,currency) DO NOTHING')->execute([$this->branch,$type,$name,$currency]);
                $record=$this->one('SELECT id,currency FROM parties WHERE branch_id=? AND kind=? AND name=? AND currency=? AND id NOT IN (SELECT party_id FROM archived_parties)',[$this->branch,$type,$name,$currency]);
                $f[$type]=(string)$record['id'];
            }
        }
        // A refund or void starts from the original ticket: a blank price (and no converted amount) is the full original price, a void also returns the full
        // supplier cost, and the supplier defaults to the original one.
        if ($kind==='refund' && ($was=$this->rows('SELECT details FROM documents WHERE branch_id=? AND id=?',[$this->branch,(int)($f['related'] ?? 0)])[0] ?? null)) {
            $was=json_decode($was['details'],true) ?: [];
            if (trim((string)($f['amount'] ?? ''))==='' && trim((string)($f['converted'] ?? ''))==='' && ($was['amount'] ?? '')!=='') { $f['amount']=$was['amount']; $f['currency']=$was['source'] ?? ''; }
            if (!empty($f['void']) && trim((string)($f['cost'] ?? ''))==='' && ($was['cost'] ?? '')!=='') { $f['cost']=$was['cost']; $f['cost_currency']=$was['cost_currency'] ?? ''; }
            // A void returns the original commission too, whether or not staff typed the supplier cost.
            if (!empty($f['void']) && trim((string)($f['commission'] ?? ''))==='' && ($was['commission'] ?? '')!=='') { $f['commission']=$was['commission']; }
            if (empty($f['supplier']) && trim((string)($f['cost'] ?? ''))!=='') {
                $originalCost=$this->rows("SELECT account FROM entries WHERE document_id=? AND (account LIKE 'supplier:%' OR account LIKE 'creditor:%')",[(int)$f['related']])[0]['account'] ?? '';
                if ($originalCost!=='') {
                    [$costKind,$costId]=explode(':',$originalCost,2);
                    $f[$costKind]=$costId;
                }
            }
        }
        // Outside suppliers (such as Air Royal) charge the system price plus their service fee; the customer pays that total plus our service fee.
        // A blank supplier cost or selling price is worked out from these parts. Only staff see the parts: printouts show the totals.
        $priced=[];
        if (in_array($kind,['sale','reissue'],true)) {
            $currency=($f['cost_currency'] ?? '') ?: (($f['currency'] ?? '') ?: $base);
            // Only the currency's decimals are needed here; the exchange rate (or the document's override) is resolved later.
            $places=(int)$this->one('SELECT decimals FROM currencies WHERE code=?',[$currency])['decimals'];
            // A fee is an amount in the cost currency, or a percentage of what it is added to.
            $fee=function(string $value,int $of) use ($places):int {
                $value=str_replace('٪','%',Amounts::clean($value));
                return str_ends_with($value,'%') ? Amounts::ratio($of,Amounts::parse(substr($value,0,-1),4),1000000) : Amounts::parse($value,$places);
            };
            $system=trim((string)($f['system_price'] ?? ''));
            if ($system!=='') {
                $minor=Amounts::parse($system,$places);
                // A blank supplier fee uses the one saved for the supplier. The parts are kept for staff even when the totals are typed in.
                $saved=trim((string)($f['supplier_fee'] ?? ''))!=='' ? (string)$f['supplier_fee']
                    : ($this->rows('SELECT s.fee FROM supplier_fees s JOIN parties p ON p.id=s.party_id WHERE p.branch_id=? AND p.id=?',[$this->branch,(int)($f['supplier'] ?? 0)])[0]['fee'] ?? '0');
                $charged=$fee($saved,$minor);
                $priced=['system_price'=>Amounts::format($minor,$places),'supplier_fee'=>Amounts::format($charged,$places)];
                if (trim((string)($f['cost'] ?? ''))==='') { $f['cost']=Amounts::format($minor+$charged,$places); $f['cost_currency']=$currency; }
            }
            $ours=trim((string)($f['service_fee'] ?? ''));
            if ($ours!=='' && trim((string)($f['cost'] ?? ''))!=='') {
                $total=Amounts::parse((string)$f['cost'],$places);
                $added=$fee($ours,$total);
                $priced['service_fee']=Amounts::format($added,$places);
                if (trim((string)($f['amount'] ?? ''))==='' && trim((string)($f['converted'] ?? ''))==='') { $f['amount']=Amounts::format($total+$added,$places); $f['currency']=$currency; }
            }
        }
        $asset=function(string $prefix='asset') use ($f,$base):array {
            $a=$this->one('SELECT id FROM fixed_assets WHERE branch_id=? AND id=?',[$this->branch,$f['asset'] ?? 0]);
            return [$prefix.':'.$a['id'],$base];
        };
        $party=function(string $type) use ($f):array {
            $a=$this->one('SELECT id,currency FROM parties WHERE branch_id=? AND kind=? AND id=? AND id NOT IN (SELECT party_id FROM archived_parties)',[$this->branch,$type,$f[$type] ?? 0]);
            return [$type.':'.$a['id'],$a['currency']];
        };
        // A balance transfer names each account as "kind:id", so a creditor can pass a balance to another creditor.
        $any=function(string $field) use ($f):array {
            [$type,$id]=array_pad(explode(':',(string)($f[$field] ?? ''),2),2,'');
            if (!in_array($type,['customer','supplier','creditor','employee'],true)) { throw new DomainException('Choose the From and To accounts.'); }
            $a=$this->one('SELECT id,currency FROM parties WHERE branch_id=? AND kind=? AND id=? AND id NOT IN (SELECT party_id FROM archived_parties)',[$this->branch,$type,$id]);
            return [$type.':'.$a['id'],$a['currency']];
        };
        $lines=[];
        $line=function(array $account,int $native,int $report,string $rate) use (&$lines):void {
            $lines[]=['account'=>$account[0],'currency'=>$account[1],'native'=>$native,'base'=>$report,'rate'=>$rate];
        };
        $cross=[];
        $pair=function(array $debit,array $credit,string $input,string $source) use ($day,$line,&$cross):void {
            $rate=$this->rate($source,$day);
            $minor=Amounts::parse($input,$rate['places']);
            $report=$this->convert($minor,$rate,true);
            if (!$minor || !$report) { throw new DomainException('Amount must round to a positive reporting amount.'); }
            foreach ([[$debit,1],[$credit,-1]] as [$account,$sign]) {
                $target=$this->rate($account[1],$day);
                // An agreed rate between two foreign currencies charges the account exactly that rate, not a rounded trip through the reporting currency.
                $native=$account[1]===$source ? $minor : (isset($cross[$source][$account[1]])
                    ? Amounts::ratio($minor,$cross[$source][$account[1]][0]*10**$target['places'],$cross[$source][$account[1]][1]*10**$rate['places']) : $this->convert($report,$target,false));
                if (!$native) { throw new DomainException('Amount rounds to zero in account currency.'); }
                $line($account,$sign*$native,$sign*$report,$target['rate']);
            }
        };
        $amount=$f['amount'] ?? '';
        $related=(int)($f['related'] ?? 0);
        $original=$related ? $this->one('SELECT * FROM documents WHERE branch_id=? AND id=?',[$this->branch,$related]) : null;
        if ($related && !in_array($kind,['reverse','reissue','refund','receipt','supplier_payment','salary_payment','repayment','customer_refund','supplier_refund'],true)) {
            throw new DomainException('This transaction cannot link an original document.');
        }
        if ($kind==='reverse' && $original && $this->rows("SELECT 1 FROM sqlite_master WHERE type='table' AND name='profit_share_dependencies'") && $this->rows('SELECT 1 FROM profit_share_dependencies s WHERE s.document_id=? AND NOT EXISTS(SELECT 1 FROM profit_share_cancellations c WHERE c.close_id=s.close_id)',[$related])) throw new DomainException('This settlement belongs to a historical profit distribution and is locked.');
        if ($kind==='reverse' && $original && ($original['kind']==='profit_share_credit' || ($this->rows("SELECT 1 FROM sqlite_master WHERE type='table' AND name='profit_share_allocations'") && $this->rows('SELECT close_id FROM profit_share_allocations WHERE obligation_id=?',[$related])))) throw new DomainException('This historical profit-sharing entry is locked.');
        if ($original && in_array($original['kind'],self::ASSET_TYPES,true) && !$admin) { throw new DomainException('Administrator access required.'); }
        if ($kind==='reverse'&&$original&&$original['kind']==='allocation_fx'&&!$allowMatchFx) throw new DomainException('Reverse the matched payment or ticket instead.');
        if ($original && $original['kind']==='revaluation') { throw new DomainException('A revaluation cannot be linked or reversed. Run a new revaluation instead.'); }
        if ($original && ($day<$original['day'] || $original['reversal_of'] || $this->rows('SELECT id FROM documents WHERE reversal_of=?',[$related]))) {
            throw new DomainException('Choose an active original document dated on or before this operation.');
        }
        $source=($f['currency'] ?? '') ?: $base;
        $holder=array_values(array_filter(['customer','supplier','creditor'],fn($t)=>!empty($f[$t])));
        if ($kind==='opening_party' && count($holder)>1) {
            throw new DomainException('Choose one opening balance account.');
        }
        // Creditor accounts can hold prepaid funds or debt. Never guess between them.
        $side=$f['side'] ?? '';
        if ($kind==='opening_party' && !empty($f['creditor']) && $side==='') {
            throw new DomainException('Choose whether we have prepaid funds or owe the creditor.');
        }
        if (in_array($kind,['opening','opening_party'],true) && !in_array($side,['','debit','credit'],true)) { throw new DomainException('Choose debit or credit.'); }
        $costSource=($f['cost_currency'] ?? '') ?: $source;
        $cost=$f['cost'] ?? '';
        $this->overrides=[];
        $override=trim($f['override'] ?? '');
        // The override applies to the operation's foreign currency: the amount currency for sales, otherwise the account side that is not in the reporting currency.
        $applyOverride=function(string $currency) use ($override,$admin,$base):void {
            if ($override==='') { return; }
            // Staff set the agreed rate while recording a cross-currency operation; the document keeps who set it.
            if ($currency===$base || !Amounts::parse($override,6) || Amounts::parse($override,6)>1000000000000) {
                throw new DomainException('Enter a positive exchange rate up to one million, for an operation that involves a foreign currency.');
            }
            $this->overrides[$currency]=Amounts::clean($override);
        };
        // "1 AED = ? SDG": an agreed rate between two foreign currencies. The second currency's rate for this document follows from the first's.
        $agreed=trim($f['pair'] ?? '');
        $applyPair=function(string $from,string $to) use ($agreed,$base,$day,&$cross):void {
            if ($agreed==='') { return; }
            $scaled=Amounts::parse($agreed,6);
            if ($from===$base || $to===$base || $from===$to || !$scaled || $scaled>1000000000000) {
                throw new DomainException('Enter a positive agreed rate between two different foreign currencies.');
            }
            // Native amounts multiply by numerator/denominator, so both directions stay exact.
            $cross[$from][$to]=[$scaled,1000000]; $cross[$to][$from]=[1000000,$scaled];
            // Keep a rate that is already fixed for this document (an explicit override or a converted amount) and derive the other side from it.
            if (isset($this->overrides[$to]) && !isset($this->overrides[$from])) {
                $this->overrides[$from]=Amounts::format(Amounts::ratio(Amounts::parse($this->overrides[$to],6),1000000,$scaled),6);
            } else {
                $this->overrides[$to]=Amounts::format(Amounts::ratio(Amounts::parse($this->rate($from,$day)['rate'],6),$scaled,1000000),6);
            }
        };
        if (in_array($kind,['sale','reissue','refund'],true)) {
            // The rate covers whichever side is foreign: the price, the client account or the supplier account.
            $sides=[$source,$costSource];
            foreach (['customer',$costKind] as $type) {
                $sides[]=$this->rows('SELECT currency FROM parties WHERE branch_id=? AND kind=? AND id=?',[$this->branch,$type,$f[$type] ?? 0])[0]['currency'] ?? $base;
            }
            $applyOverride(current(array_filter($sides,fn($c)=>$c!==$base)) ?: $base);
        }
        $converted=trim($f['converted'] ?? '');
        if ($converted!=='' && in_array($kind,['sale','reissue','refund'],true)) {
            $r=$this->rate($source,$day);
            $baseAmount=Amounts::parse($converted,$r['base_places']);
            if ($amount==='') {
                $amount=Amounts::format($this->convert($baseAmount,$r,false),$r['places']);
            } elseif ($source!==$base && $override==='' && $baseAmount>0) {
                $scaled=Amounts::ratio(Amounts::parse($amount,$r['places']),10**(6+$r['base_places']-$r['places']),$baseAmount);
                $this->overrides[$source]=Amounts::format($scaled,6);
            }
            if ($this->convert(Amounts::parse($amount,$r['places']),$this->rate($source,$day),true)!==$baseAmount) {
                throw new DomainException('Converted amount and exchange rate disagree.');
            }
        }
        // The pair follows the converted amount, which can fix the price currency's rate.
        if (in_array($kind,['sale','reissue','refund'],true)) { $applyPair($source,$this->rows('SELECT currency FROM parties WHERE branch_id=? AND kind=? AND id=?',[$this->branch,'customer',$f['customer'] ?? 0])[0]['currency'] ?? $base); }
        $meta=['override_by'=>$this->overrides?$this->actor:null];

        $category=trim($f['category'] ?? '');
        if ($category!=='' && (!in_array($kind,['fee','liability'],true) || !in_array($category,self::EXPENSE_CATEGORIES,true))) {
            throw new DomainException('Choose an expense category from the list.');
        }
        $inherited=$original && in_array($kind,['reissue','refund'],true) ? json_decode($original['details'],true) : [];
        foreach (['service','passenger','pnr','ticket','airline','route','hotel','location','visa_type','check_in','check_out','note','category'] as $field) {
            $meta[$field]=trim($f[$field] ?? '');
            // Reissues and refunds keep the original ticket's details unless staff enter new ones.
            if ($meta[$field]==='' && !in_array($field,['note','category'],true)) { $meta[$field]=(string)($inherited[$field] ?? ''); }
            if (mb_strlen($meta[$field])>500) { throw new DomainException('Detail exceeds 500 characters.'); }
        }
        foreach (['check_in','check_out'] as $field) {
            if ($meta[$field]!=='' && !preg_match('/^\d{4}-\d{2}-\d{2}$/',$meta[$field])) { throw new DomainException('Enter dates as YYYY-MM-DD.'); }
        }
        if ($meta['check_in']!=='' && $meta['check_out']!=='' && $meta['check_out']<$meta['check_in']) { throw new DomainException('The end date is before the start date.'); }
        // Every ticket operation names its passenger; reissues and refunds may take it from the original sale.
        if (in_array($kind,['sale','reissue','refund'],true) && $meta['passenger']==='') { throw new DomainException('Enter the passenger name.'); }
        // A ticket number already on a live sale is usually a typing slip; staff tick a box when it really is sold again.
        if ($kind==='sale' && $meta['ticket']!=='' && empty($f['duplicate_ok'])) {
            $twin=$this->rows("SELECT id FROM documents d WHERE branch_id=? AND kind IN ('sale','legacy_ticket_cost') AND json_extract(details,'$.ticket')=?
                AND NOT EXISTS(SELECT 1 FROM documents x WHERE x.reversal_of=d.id) LIMIT 1",[$this->branch,$meta['ticket']]);
            if ($twin) { throw new DomainException("Ticket {$meta['ticket']} is already on sale D-{$twin[0]['id']}."); }
        }
        if ($kind==='payroll') {
            $r=$this->rate($source,$day);
            $allowance=Amounts::parse(($f['allowance'] ?? '') ?: '0',$r['places']);
            $deduction=Amounts::parse(($f['deduction'] ?? '') ?: '0',$r['places']);
            if ($amount==='') {
                $terms=$this->one("SELECT t.salary_minor,p.currency FROM employee_terms t JOIN parties p ON p.id=t.employee_id WHERE p.branch_id=? AND p.id=?",[$this->branch,$f['employee']]);
                if ($terms['currency']!==$source) { throw new DomainException('Select the salary currency.'); }
                $amount=Amounts::format($terms['salary_minor'],$r['places']);
            }
            $net=Amounts::parse($amount,$r['places'])+$allowance-$deduction;
            if ($net<=0) { throw new DomainException('Net pay must be positive.'); }
            $meta+=['salary'=>$amount,'allowance'=>$f['allowance'] ?? '','deduction'=>$f['deduction'] ?? ''];
            $amount=Amounts::format($net,$r['places']);
        }
        if (!empty($f['employee']) && $kind==='recovery') {
            $meta['employee_id']=$f['employee'];
        }
        $meta+=['amount'=>$amount,'source'=>$source,'cost'=>$cost,'cost_currency'=>$costSource];
        $meta+=$priced;
        if (in_array($kind,['sale','reissue','refund'],true)) {
            $client=$party('customer');
            if ($kind!=='sale' && (!$original || !in_array($original['kind'],['sale','reissue'],true) ||
                !$this->rows('SELECT id FROM entries WHERE document_id=? AND account=?',[$related,$client[0]]))) {
                throw new DomainException('Choose the original sale for this customer.');
            }
            if ($kind==='sale' && $original) { throw new DomainException('Use reissue or refund to link an original ticket.'); }
            // Dual currency: revenue and cost keep the currency they were agreed in; base_minor still carries the USD value.
            $income=['sales',$source]; $expense=['service_cost',$costSource];
            $credit=$kind==='refund';
            $charged=$amount;
            if ($credit) {
                // The airline penalty and the agency fee stay out of the customer's credit. The agency fee is kept in sales and
                // only staff see it: statements, invoices and printouts show the net credit.
                $places=$this->rate($source,$day)['places'];
                $less=0;
                foreach (['penalty','agency_fee'] as $k) {
                    if (trim($f[$k] ?? '')==='') { continue; }
                    $less+=$minor=Amounts::parse($f[$k],$places);
                    $meta[$k]=Amounts::format($minor,$places);
                }
                $net=Amounts::parse((string)$amount,$places)-$less;
                if ($net<=0) { throw new DomainException('The penalty and agency fee use up the whole refund.'); }
                $charged=Amounts::format($net,$places);
                if ($less) { $meta['credit']=$charged; }
                if (!empty($f['void'])) { $meta['void']='1'; }
            }
            $pair($credit?$income:$client,$credit?$client:$income,$charged,$source);
            $meta['source_rate']=$this->rate($source,$day)['rate'];
            if ($cost!=='' && Amounts::parse($cost,$this->rate($costSource,$day)['places'])>0) {
                if (empty($f[$costKind])) { throw new DomainException('Select a supplier or creditor for the cost.'); }
                $supplier=$party($costKind);
                $pair($credit?$supplier:$expense,$credit?$expense:$supplier,$cost,$costSource);
                $meta['cost_rate']=$this->rate($costSource,$day)['rate'];
            } elseif ($kind==='sale' && (in_array($meta['service'],['','Ticket'],true) || $meta['ticket']!=='')) {
                if (empty($f[$costKind])) { throw new DomainException('Select a supplier or creditor for this ticket.'); }
                // Preserve the validated selection for later edits without creating a zero-value payable.
                $party($costKind);
                $meta['supplier']=($costKind==='creditor'?'creditor:':'').$f[$costKind];
            }
            // Airline commission earned on the ticket: an amount or a percentage of the supplier cost, in the cost currency.
            // It reduces what the supplier is owed and is booked as commission income, so the sale keeps one supplier amount.
            $commission=str_replace('٪','%',Amounts::clean((string)($f['commission'] ?? '')));
            if ($commission!=='') {
                if (!isset($supplier)) { throw new DomainException('Enter the supplier cost to record airline commission.'); }
                $places=$this->rate($costSource,$day)['places'];
                $gross=Amounts::parse((string)$cost,$places);
                $minor=str_ends_with($commission,'%') ? Amounts::ratio($gross,Amounts::parse(substr($commission,0,-1),4),1000000) : Amounts::parse($commission,$places);
                if (!$minor || $minor>=$gross) { throw new DomainException('Airline commission must be more than zero and less than the supplier cost.'); }
                $meta['commission']=Amounts::format($minor,$places);
                $earned=['commission',$costSource];
                $pair($credit?$earned:$supplier,$credit?$supplier:$earned,$meta['commission'],$costSource);
                [$first,$second]=array_keys(array_filter($lines,fn($l)=>$l['account']===$supplier[0]));
                $lines[$first]['native']+=$lines[$second]['native']; $lines[$first]['base']+=$lines[$second]['base'];
                unset($lines[$second]); $lines=array_values($lines);
            }
            if ($kind==='refund') {
                foreach ($lines as $entry) {
                    if (!str_contains($entry['account'],':')) { continue; }
                    $open=$this->one('SELECT original_minor FROM open_items WHERE id=? AND account=?',[$related,$entry['account']]);
                    $credited=$this->rows("SELECT COALESCE(SUM(e.native_minor),0) AS prior FROM entries e JOIN documents d ON d.id=e.document_id
                        WHERE d.related_id=? AND d.kind='refund' AND e.account=? AND NOT EXISTS(SELECT 1 FROM documents x WHERE x.reversal_of=d.id)",[$related,$entry['account']])[0]['prior'];
                    if (abs($credited+$entry['native'])>abs($open['original_minor'])) { throw new DomainException('Credit exceeds the original amount.'); }
                }
            }
        } elseif ($kind==='reverse') {
            // Matching is retired; an old allocation on this document is removed first and its exchange difference reversed.
            foreach ($this->rows('SELECT * FROM matches WHERE debit_doc=? OR credit_doc=? OR fx_doc=?',[$related,$related,$related]) as $m) {
                $this->db->prepare('INSERT INTO match_history(branch_id,account,debit_doc,credit_doc,amount_minor,user_id,request_key,fx_doc,removed_by)
                    SELECT branch_id,account,debit_doc,credit_doc,amount_minor,user_id,request_key,fx_doc,? FROM matches WHERE id=?')->execute([$this->actor,$m['id']]);
                $this->db->prepare('DELETE FROM matches WHERE id=?')->execute([$m['id']]);
                if ($m['fx_doc'] && (int)$m['fx_doc']!==$related) {
                    $fxDay=max($day,$this->one('SELECT day FROM documents WHERE id=?',[$m['fx_doc']])['day']);
                    $this->build(['kind'=>'reverse','day'=>$fxDay,'reference'=>'Cancel allocation '.$m['id'],
                        'related'=>(string)$m['fx_doc'],'request_key'=>(string)Uuid::v4()],false,false,true);
                }
            }
            if (!$original || $this->rows('SELECT d.id FROM documents d WHERE d.related_id=? AND NOT EXISTS (SELECT 1 FROM documents x WHERE x.reversal_of=d.id)',[$related])) {
                throw new DomainException('Reverse linked payments or credits before the original document.');
            }
            foreach ($this->rows('SELECT * FROM entries WHERE document_id=?',[$related]) as $e) {
                $line([$e['account'],$e['currency']],-$e['native_minor'],-$e['base_minor'],$e['rate']);
            }
        } else {
            $accounts=match($kind) {
                'receipt'=>[$cash('cash'),$party('customer')], 'customer_refund'=>[$party('customer'),$cash('cash')],
                'supplier_payment'=>[$party('supplier'),$cash('cash')], 'supplier_refund'=>[$cash('cash'),$party('supplier')],
                'liability'=>[['expense',$base],$party('creditor')], 'loan'=>[$cash('cash'),$party('creditor')], 'repayment'=>[$party('creditor'),$cash('cash')],
                'payroll'=>[['salary_expense',$base],$party('employee')], 'salary_payment'=>[$party('employee'),$cash('cash')],
                'advance'=>[['advance:'.explode(':',$party('employee')[0])[1],$party('employee')[1]],$cash('cash')],
                'recovery'=>[$party('employee'),['advance:'.explode(':',$party('employee')[0])[1],$party('employee')[1]]],
                'opening_party'=>($side ?: (($holder[0] ?? '')==='customer'?'debit':'credit'))==='debit' ? [$party($holder[0] ?? 'supplier'),['equity',$base]] : [['equity',$base],$party($holder[0] ?? 'supplier')],
                'opening'=>$side==='credit' ? [['equity',$base],$cash('cash')] : [$cash('cash'),['equity',$base]],
                'deposit'=>[$cash('cash'),['equity',$base]], 'withdrawal'=>[['equity',$base],$cash('cash')],
                'asset_opening'=>[$asset(),['equity',$base]], 'asset_purchase'=>[$asset(),$cash('cash')],
                'asset_depreciation'=>[['depreciation_expense',$base],$asset('asset_depreciation')],
                'fee'=>[['expense',$base],$cash('cash')], 'transfer'=>[$cash('destination'),$cash('cash')],
                // Money moves from the From account (credited) to the To account (debited).
                'balance_transfer'=>[$any('to'),$any('from')]
            };
            if ($accounts[0]===$accounts[1]) { throw new DomainException('Choose two different accounts.'); }
            if (in_array($kind,['asset_opening','asset_depreciation'],true)) { $source=$base; }
            foreach ($accounts as [$code,$currency]) { if (str_starts_with($code,'cash:')) { $source=$currency; } }
            if ($kind==='transfer' || $kind==='balance_transfer') { $source=$accounts[1][1]; }
            foreach ($accounts as &$account) { if (in_array($account[0],['expense','equity'],true)) { $account[1]=$source; } } unset($account);
            $applyOverride($source!==$base ? $source : ($accounts[0][1]!==$base ? $accounts[0][1] : $accounts[1][1]));
            // For a payment, the agreed rate reads from the account's currency to the bank or safe's: 1 AED owed = ? SDG paid.
            if ($agreed!=='') {
                $cashSide=str_starts_with($accounts[0][0],'cash:') ? 0 : 1;
                if (!str_starts_with($accounts[$cashSide][0],'cash:') || str_starts_with($accounts[1-$cashSide][0],'cash:')) { throw new DomainException('Enter a positive agreed rate between two different foreign currencies.'); }
                $applyPair($accounts[1-$cashSide][1],$accounts[$cashSide][1]);
            }
            $pair($accounts[0],$accounts[1],$amount,$source);
            if (in_array($kind,['supplier_payment','repayment'],true) && !empty($f['round_payment'])) {
                // Only the payee rounds. Keep the actual tender and the agreed rate intact.
                $currency=$lines[0]['currency'];
                $target=$this->rate($currency,$day);
                $places=$target['places'];
                $unit=10**$places;
                $before=$lines[0]['native'];
                $mode=(string)$f['round_payment'];
                $rounded=match($mode) {
                    'exact'=>Amounts::parse((string)($f['credited_amount'] ?? ''),$places),
                    'down'=>intdiv($before,$unit)*$unit,
                    'up'=>intdiv($before+$unit-1,$unit)*$unit,
                    '1','nearest'=>Amounts::ratio($before,1,$unit)*$unit,
                    default=>throw new DomainException('Choose a valid rounding method.')
                };
                $meta['round_direction']=$mode==='1'?'nearest':$mode;
                if ($mode==='exact') {
                    if (!$rounded) { throw new DomainException('Enter a positive credited amount.'); }
                    $meta['credited_amount']=Amounts::format($rounded,$places);
                }
                if (!$rounded) { throw new DomainException('Rounding would reduce the payment to zero. Turn off rounding.'); }
                $delta=$rounded-$before;
                $adjustment=Amounts::display($before,$places).' '.$currency.' → '.Amounts::display($rounded,$places).' '.$currency
                    .' ('.($delta>0?'+':'').Amounts::display($delta,$places).' '.$currency.')';
                $meta['round_payment']=$lines[0]['rounding']=$adjustment;
                if ($delta) {
                    $lines[0]['native']=$rounded;
                    $change=$this->convert($rounded,$target,true)-$lines[0]['base'];
                    $lines[0]['base']+=$change;
                    if ($change) { $line(['fx',$base],-$change,-$change,'1'); }
                }
            }
            $meta['source']=$source;
            $meta['source_rate']=$this->rate($source,$day)['rate'];
            if (in_array($kind,['opening','opening_party'],true) && $side!=='') { $meta['side']=$side; }
            if ($kind==='balance_transfer') {
                $meta+=['from'=>$f['from'],'to'=>$f['to'],'to_amount'=>trim($f['to_amount'] ?? '')];
                if ($meta['to_amount']!=='') {
                    // The agreed To amount replaces the converted one at the same reporting value, so the books stay balanced.
                    if ($accounts[0][1]===$source) { throw new DomainException('The To amount is only used between accounts in different currencies.'); }
                    $to=$this->rate($accounts[0][1],$day);
                    $native=Amounts::parse($meta['to_amount'],$to['places']);
                    if (!$native) { throw new DomainException('Amount must round to a positive reporting amount.'); }
                    $implied=fn(int $minor,array $r,int $value)=>rtrim(rtrim(Amounts::format(Amounts::ratio($minor,10**(6+$r['base_places']-$r['places']),$value),6),'0'),'.');
                    if ($accounts[0][1]===$base) {
                        // A reporting-currency To account keeps native and reporting values equal, so the agreed amount sets the From side's value.
                        $lines[0]=array_replace($lines[0],['native'=>$native,'base'=>$native,'rate'=>'1']);
                        $lines[1]=array_replace($lines[1],['base'=>-$native,'rate'=>$implied(-$lines[1]['native'],$this->rate($source,$day),$native)]);
                    } else {
                        $lines[0]=array_replace($lines[0],['native'=>$native,'rate'=>$implied($native,$to,$lines[0]['base'])]);
                    }
                }
            }
            if ($original) {
                $map=['receipt'=>'customer','supplier_payment'=>'supplier','salary_payment'=>'employee','repayment'=>'creditor',
                    'customer_refund'=>'customer','supplier_refund'=>'supplier'];
                if (!isset($map[$kind])) { throw new DomainException('This operation cannot allocate to another document.'); }
                $account=$party($map[$kind])[0];
                $validKinds=match($kind) {
                    'receipt','supplier_payment'=>['sale','reissue','opening_party'],
                    'salary_payment'=>['payroll'], 'repayment'=>['liability','loan','sale','reissue'],
                    'customer_refund'=>['refund','profit_share_credit'], 'supplier_refund'=>['refund']
                };
                if (!in_array($original['kind'],$validKinds,true)) { throw new DomainException('Choose a matching invoice or obligation.'); }
                $matched=$this->rows('SELECT id FROM matches WHERE account=? AND (debit_doc=? OR credit_doc=?)',[$account,$related,$related]);
                if ($matched) { throw new DomainException('Post this payment on account and use Match open items for the remaining balance.'); }
                $out=$this->one("SELECT SUM(e.native_minor) AS native,SUM(e.base_minor) AS base FROM entries e JOIN documents d ON d.id=e.document_id
                    WHERE e.account=? AND (d.id=? OR (d.related_id=? AND d.kind IN ('receipt','supplier_payment','salary_payment','repayment','customer_refund','supplier_refund') AND NOT EXISTS (SELECT 1 FROM documents x WHERE x.reversal_of=d.id)))",[$account,$related,$related]);
                if (!$out['native']) { throw new DomainException('Choose an open invoice for this account.'); }
                foreach ($lines as &$entry) {
                    if ($entry['account']!==$account) { continue; }
                    if (!$out['native'] || ($out['native']>0)===($entry['native']>0) || abs($entry['native'])>abs($out['native'])) {
                        throw new DomainException('Allocation exceeds the outstanding document balance.');
                    }
                    $carrying=Amounts::ratio(abs($out['base']),abs($entry['native']),abs($out['native']))*($entry['native']<0?-1:1);
                    $difference=$entry['base']-$carrying;
                    $entry['base']=$carrying;
                    if ($difference) { $line(['fx',$base],$difference,$difference,'1'); }
                    break;
                }
                unset($entry);
            }
        }
        if ($kind==='sale' || $kind==='reissue') {
            $partyId=explode(':',$client[0])[1];
            $limit=$this->rows('SELECT limit_minor FROM credit_limits WHERE party_id=?',[$partyId]);
            $balance=$this->rows('SELECT COALESCE(SUM(native_minor),0) AS balance FROM ledger WHERE branch_id=? AND account=?',[$this->branch,$client[0]])[0]['balance'];
            if ($limit && $balance+$lines[0]['native']>$limit[0]['limit_minor']) { throw new DomainException('Customer credit limit exceeded.'); }
        }
        if (in_array($kind,['sale','reissue'],true) && isset($supplier)) {
            $limit=$this->rows('SELECT limit_minor FROM credit_limits WHERE party_id=?',[explode(':',$supplier[0])[1]]);
            $owed=$this->rows('SELECT -COALESCE(SUM(native_minor),0) AS owed FROM ledger WHERE branch_id=? AND account=?',[$this->branch,$supplier[0]])[0]['owed'];
            $supplierLine=current(array_filter($lines,fn($l)=>$l['account']===$supplier[0]));
            if ($limit && $owed-$supplierLine['native']>$limit[0]['limit_minor']) { throw new DomainException('Supplier credit limit exceeded.'); }
        }
        if ($kind==='recovery') {
            foreach ($lines as $entry) {
                $balance=$this->rows('SELECT COALESCE(SUM(native_minor),0) AS amount FROM ledger WHERE branch_id=? AND account=?',[$this->branch,$entry['account']])[0]['amount'];
                if (($entry['native']>0 && -$balance<$entry['native']) || ($entry['native']<0 && $balance<-$entry['native'])) {
                    throw new DomainException('Recovery exceeds accrued salary or outstanding advances.');
                }
            }
        }
        if ($kind==='recovery') {
            // Relieve the advance at its carrying value so a fully recovered advance leaves no reporting-currency balance.
            foreach ($lines as &$entry) {
                if (!str_starts_with($entry['account'],'advance:')) { continue; }
                $held=$this->one('SELECT COALESCE(SUM(native_minor),0) AS native,COALESCE(SUM(base_minor),0) AS base FROM ledger WHERE branch_id=? AND account=?',[$this->branch,$entry['account']]);
                if ($held['native']>0 && $held['base']>0) {
                    $carrying=-Amounts::ratio((int)$held['base'],-$entry['native'],(int)$held['native']);
                    $difference=$entry['base']-$carrying;
                    $entry['base']=$carrying;
                    if ($difference) { $line(['fx',$base],$difference,$difference,'1'); }
                }
                break;
            }
            unset($entry);
        }
        $meta['override_by']=$this->overrides?$this->actor:null;
        if ($this->overrides && $override!=='') { $meta['override']=Amounts::clean($override); }
        if ($cross) { $meta['pair']=Amounts::clean($agreed); }
        $assetChanges=[];
        foreach ($lines as $entry) {
            if (!preg_match('/^(asset|asset_depreciation):(\d+)$/D',$entry['account'],$m)) { continue; }
            $assetChanges[$m[2]][$m[1]]=($assetChanges[$m[2]][$m[1]] ?? 0)+$entry['base'];
        }
        foreach ($assetChanges as $id=>$change) {
            $cost=$change['asset'] ?? 0; $depreciation=$change['asset_depreciation'] ?? 0;
            $history=$this->rows("SELECT day, SUM(CASE WHEN account=? THEN base_minor ELSE 0 END) AS cost,
                SUM(CASE WHEN account=? THEN base_minor ELSE 0 END) AS depreciation FROM ledger
                WHERE branch_id=? AND account IN (?,?) GROUP BY day ORDER BY day",["asset:$id","asset_depreciation:$id",$this->branch,"asset:$id","asset_depreciation:$id"]);
            $runningCost=0; $runningDepreciation=0; $applied=false;
            foreach (array_merge($history,[['day'=>'9999-12-31','cost'=>0,'depreciation'=>0]]) as $point) {
                if (!$applied && $point['day']>=$day) {
                    $runningCost+=$cost; $runningDepreciation+=$depreciation; $applied=true;
                    if ($point['day']>$day && ($runningCost<0 || $runningDepreciation>0 || $runningCost+$runningDepreciation<0)) {
                        throw new DomainException('Fixed asset carrying value cannot be negative. Reverse dependent depreciation first.');
                    }
                }
                $runningCost+=(int)$point['cost']; $runningDepreciation+=(int)$point['depreciation'];
                if ($applied && ($runningCost<0 || $runningDepreciation>0 || $runningCost+$runningDepreciation<0)) {
                    throw new DomainException('Fixed asset carrying value cannot be negative. Reverse dependent depreciation first.');
                }
            }
        }
        if (!$lines || array_sum(array_column($lines,'base'))!==0) { throw new DomainException('Unbalanced document.'); }
        if ($preview) { return ['id'=>null,'lines'=>$lines]; }
        if ($guard) {
            $limit=(int)($this->rows('SELECT l.limit_minor FROM approval_limits l JOIN branches b ON b.company_id=l.company_id WHERE b.id=?',[$this->branch])[0]['limit_minor'] ?? 0);
            if ($limit && max(array_map(fn($l)=>abs((int)$l['base']),$lines))>$limit) { throw new DomainException('This is now above the approval limit. Save it again to send it for approval.'); }
        }
        if ($guard && $this->overdraws($lines,$day)) { throw new DomainException('This now leaves the bank or safe below zero. Save it again to send it for approval.'); }
        $this->db->prepare('INSERT INTO documents(branch_id,user_id,kind,day,due,reference,details,related_id,reversal_of,request_key,fingerprint) VALUES (?,?,?,?,?,?,?,?,?,?,?)')
            ->execute([$this->branch,$this->actor,$kind,$day,$due,$ref,json_encode($meta,JSON_THROW_ON_ERROR),$related?:null,$kind==='reverse'?$related:null,$key,$fingerprint]);
        $id=(int)$this->db->lastInsertId();
        $insert=$this->db->prepare('INSERT INTO entries(document_id,account,currency,native_minor,base_minor,rate) VALUES (?,?,?,?,?,?)');
        foreach ($lines as $e) { $insert->execute([$id,$e['account'],$e['currency'],$e['native'],$e['base'],$e['rate']]); }
        $auditDetail="D-$id $kind";
        if ($kind==='reverse') { $auditDetail.=" · D-$related · ".$meta['note']; }
        $this->db->prepare("INSERT INTO audit_events(user_id,action,detail) VALUES (?,'post',?)")->execute([$this->actor,$auditDetail]);
        if ($draft) {
            $this->db->prepare("UPDATE requests SET state='posted', decision_by=?, document_id=? WHERE id=? AND state='pending'")
                ->execute([$this->actor, $id, $draft['id']]);
        }
        return ['id'=>$id,'lines'=>$lines];
    }
}
