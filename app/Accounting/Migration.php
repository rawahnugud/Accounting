<?php
declare(strict_types=1);
namespace App\Accounting;

use PDO;
use DomainException;
use Symfony\Component\Uid\Uuid;

/**
 * Moves accounts and entries in and out as CSV files that open in Excel. Reads three layouts: this system's
 * accounts and transactions templates, and the account statement the old system exports.
 * Files are checked in one transaction: a check always rolls back, and an import saves only when every row passes.
 */
final class Migration
{
    private ?array $ticketDocuments=null;
    public const ACCOUNTS=['type','name','currency','details'];
    public const TRANSACTIONS=['type','date','reference','customer','supplier','creditor','bank','side','amount','currency','cost','cost_currency','commission','rate','passenger','ticket','pnr','airline','route','service','note','customer_currency','supplier_currency','creditor_currency','bank_currency'];
    public const KINDS=['opening','opening_party','sale','receipt','supplier_payment','customer_refund','supplier_refund','liability','loan','repayment','fee','deposit','withdrawal'];
    private const DETAILS=['passenger','ticket','pnr','airline','route','service','note'];
    // Fixed so the same row always gets the same request key and a second import of a file is recognised.
    private const NAMESPACE='6f1c0e3a-8d2b-5b7e-9a41-3c5d2e7f9b10';
    private const CURRENCIES=['جنيه سوداني'=>'SDG','دولار امريكي'=>'USD','دولار امبريكي'=>'USD','دوالر امبريكي'=>'USD','دوالر امريكي'=>'USD','دولار'=>'USD','درهم اماراتي'=>'AED','درهم'=>'AED','ريال سعودي'=>'SAR','جنيه مصري'=>'EGP','يورو'=>'EUR'];
    private const SAMPLE_ACCOUNTS=[
        ['type'=>'customer','name'=>'Sample Customer','currency'=>'USD','details'=>'0900 000 000'],
        ['type'=>'supplier','name'=>'Sample Airline Agent','currency'=>'USD'],
        ['type'=>'creditor','name'=>'Owner loan','currency'=>'SDG'],
        ['type'=>'bank','name'=>'Bank of Khartoum SDG','currency'=>'SDG'],
        ['type'=>'safe','name'=>'Office safe USD','currency'=>'USD'],
    ];
    private const SAMPLE_TRANSACTIONS=[
        ['type'=>'opening_party','date'=>'2026-01-01','reference'=>'Opening balance','customer'=>'Sample Customer','side'=>'debit','amount'=>'980','currency'=>'USD'],
        ['type'=>'opening_party','date'=>'2026-01-01','reference'=>'Opening balance','supplier'=>'Sample Airline Agent','side'=>'credit','amount'=>'1554.89','currency'=>'USD'],
        ['type'=>'opening','date'=>'2026-01-01','reference'=>'Opening balance','bank'=>'Office safe USD','amount'=>'5000','currency'=>'USD'],
        ['type'=>'sale','date'=>'2026-01-05','reference'=>'0710000000001','customer'=>'Sample Customer','supplier'=>'Sample Airline Agent','amount'=>'600','currency'=>'USD','cost'=>'580','cost_currency'=>'USD',
            'passenger'=>'DOE/JOHN MR','ticket'=>'0710000000001','pnr'=>'ABC123','airline'=>'Tarco','route'=>'DEL-PZU','service'=>'Ticket'],
        ['type'=>'receipt','date'=>'2026-01-06','reference'=>'R-545','customer'=>'Sample Customer','bank'=>'Bank of Khartoum SDG','amount'=>'3390000','currency'=>'SDG','rate'=>'5650'],
        ['type'=>'supplier_payment','date'=>'2026-01-07','reference'=>'P-12','supplier'=>'Sample Airline Agent','bank'=>'Office safe USD','amount'=>'580','currency'=>'USD'],
    ];

    private Books $books;
    private array $seen=[];

    public function __construct(private PDO $db, private int $branch, private int $actor)
    {
        $this->books=new Books($db,$branch,$actor);
    }

    public static function template(string $sheet): string
    {
        return $sheet==='accounts' ? self::csv(self::ACCOUNTS,self::SAMPLE_ACCOUNTS) : self::csv(self::TRANSACTIONS,self::SAMPLE_TRANSACTIONS);
    }

    /** This branch's accounts or active entries in the template layout, so they can be checked in Excel or loaded elsewhere. */
    public function export(string $sheet): string
    {
        if ($sheet==='accounts') {
            return self::csv(self::ACCOUNTS,$this->books->rows("SELECT kind AS type,name,currency,detail AS details FROM parties WHERE branch_id=? AND id NOT IN (SELECT party_id FROM archived_parties)
                UNION ALL SELECT kind,name,currency,'' FROM cash_accounts WHERE branch_id=? ORDER BY 1,2",[$this->branch,$this->branch]));
        }
        $names=[];
        foreach ($this->books->rows("SELECT kind||':'||id AS k,name,currency FROM parties WHERE branch_id=? UNION ALL SELECT 'cash:'||id,name,currency FROM cash_accounts WHERE branch_id=?",[$this->branch,$this->branch]) as $r) {
            $names[$r['k']]=$r;
        }
        $rows=[];
        foreach ($this->books->rows("SELECT d.kind,d.day,d.reference,d.details,group_concat(e.account) AS accounts,
            MAX(CASE WHEN e.account LIKE 'creditor:%' THEN e.native_minor END) AS creditor_minor FROM documents d JOIN entries e ON e.document_id=d.id
            WHERE d.branch_id=? AND d.kind IN (".implode(',',array_fill(0,count(self::KINDS),'?')).") AND NOT EXISTS(SELECT 1 FROM documents x WHERE x.reversal_of=d.id)
            GROUP BY d.id ORDER BY d.day,d.id",[$this->branch,...self::KINDS]) as $d) {
            $m=json_decode($d['details'],true,512,JSON_THROW_ON_ERROR);
            if ($d['kind']==='opening_party' && $d['creditor_minor']!==null) {
                $m['side']=$d['creditor_minor']>0?'debit':'credit';
            }
            $row=['type'=>$d['kind'],'date'=>$d['day'],'reference'=>$d['reference'],'side'=>$m['side'] ?? '','amount'=>$m['amount'] ?? '','currency'=>$m['source'] ?? '',
                'cost'=>$m['cost'] ?? '','cost_currency'=>($m['cost'] ?? '')!=='' ? ($m['cost_currency'] ?? '') : '','commission'=>$m['commission'] ?? '','rate'=>$m['override'] ?? ''];
            foreach (explode(',',$d['accounts']) as $a) {
                if (isset($names[$a])) {
                    $type=str_starts_with($a,'cash:')?'bank':strtok($a,':');
                    $row[$type]=$names[$a]['name'];
                    $row[$type.'_currency']=$names[$a]['currency'];
                }
            }
            foreach (self::DETAILS as $k) { $row[$k]=$m[$k] ?? ''; }
            $rows[]=$row;
        }
        return self::csv(self::TRANSACTIONS,$rows);
    }

    /**
     * Checks, or with $save loads, uploaded files as one batch: [[file name, text], ...].
     * $kind (customer, supplier, creditor, bank or safe), $target (existing cash account) and $mode (history or balance) only apply to old-system statements.
     */
    public function load(array $files,bool $save,string $kind='customer',string $mode='history',int $target=0): array
    {
        if ($mode==='revision') { throw new DomainException('Choose the account type and what to import.'); }
        $jobs=[]; $this->seen=[]; $this->ticketDocuments=null;
        foreach ($files as [$name,$text]) {
            $rows=self::read($text);
            $header=array_map('strtolower',$rows[0] ?? []);
            $layout=!array_diff(['type','name'],$header) && !in_array('date',$header,true) ? 'accounts'
                : (!array_diff(['type','date','amount'],$header) ? 'transactions' : 'statement');
            if ($layout==='statement') { array_push($jobs,...$this->statement($name,$rows,$kind,$mode,$target,count($files))); continue; }
            foreach (array_slice($rows,1) as $i=>$r) {
                $r=array_combine($header,array_pad(array_slice($r,0,count($header)),count($header),''))+array_fill_keys([...self::ACCOUNTS,...self::TRANSACTIONS],'');
                if (!array_filter($r,'strlen')) { continue; }
                if ($layout==='accounts') { $jobs[]=["$name · ".($i+2),"$r[type] · $r[name]",fn()=>$this->account($r)]; continue; }
                [$key,$alias]=$this->key($r);
                $jobs[]=["$name · ".($i+2),"$r[type] · $r[date] · $r[amount] $r[currency]",fn()=>$this->transaction($r,$key,$alias)];
            }
        }
        if (!$jobs) { throw new DomainException('The file has no rows to import.'); }
        $results=[]; $documents=[]; $batch=null;
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $existingThrough=(int)$this->db->query('SELECT MAX(id) FROM documents')->fetchColumn();
            foreach ($jobs as [$line,$label,$run]) {
                $this->db->exec('SAVEPOINT import_row');
                try {
                    $outcome=$run();
                    [$message,$id]=$outcome;
                    if (isset($outcome['review'])) {
                        $this->db->exec('ROLLBACK TO import_row');
                        $this->db->exec('RELEASE import_row');
                        $results[]=compact('line','label','message')+['ok'=>false,'review'=>$outcome['review']];
                        continue;
                    }
                    $this->db->exec('RELEASE import_row');
                } catch (DomainException|\PDOException $e) {
                    $this->db->exec('ROLLBACK TO import_row');
                    $this->db->exec('RELEASE import_row');
                    $results[]=['line'=>$line,'label'=>$label,'ok'=>false,'message'=>$e instanceof DomainException ? $e->getMessage() : 'Check the selected records and duplicate values.'];
                    continue;
                }
                if ($id) { $documents[]=$id; }
                $results[]=compact('line','label')+['ok'=>true,'new'=>(bool)$id,
                    'skip'=>str_starts_with($message ?? '','Already imported as D-'),
                    'links'=>isset($outcome['ticket']) ? $this->ticketLinks($outcome['ticket'],$existingThrough) : null,
                    'message'=>$message ?? ($save ? "Saved as D-$id" : 'Ready')];
            }
            $ok=!array_filter($results,fn($r)=>!$r['ok']);
            if ($save && $ok) {
                $title=mb_substr(implode(', ',array_column($files,0)),0,200);
                $this->db->prepare('INSERT INTO imports(branch_id,user_id,name,documents) VALUES (?,?,?,?)')->execute([$this->branch,$this->actor,$title,json_encode($documents)]);
                $batch=(int)$this->db->lastInsertId();
                $this->db->prepare("INSERT INTO audit_events(user_id,action,detail) VALUES (?,'import',?)")->execute([$this->actor,"Import $batch · $title · ".count($documents).' documents']);
            }
            $this->db->exec($save && $ok ? 'COMMIT' : 'ROLLBACK');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
        return ['ok'=>$ok,'batch'=>$batch,'results'=>$results,'documents'=>count($documents)];
    }

    /** Cancels a finished import by reversing its documents, newest first, on their own dates. Accounts it added stay. */
    public function undo(int $batch): int
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $row=$this->books->rows('SELECT documents FROM imports WHERE id=? AND branch_id=? AND undone_by IS NULL',[$batch,$this->branch])[0]
                ?? throw new DomainException('This import is already cancelled.');
            $ids=array_reverse(json_decode($row['documents'],true,512,JSON_THROW_ON_ERROR));
            foreach ($ids as $id) {
                $day=$this->books->rows('SELECT day FROM documents WHERE id=?',[$id])[0]['day'];
                $this->books->postWithinTransaction(['kind'=>'reverse','related'=>(string)$id,'day'=>$day,'reference'=>"Cancel import $batch",
                    'note'=>"Cancel import $batch",'request_key'=>(string)Uuid::v4()]);
            }
            $this->db->prepare('UPDATE imports SET undone_by=? WHERE id=?')->execute([$this->actor,$batch]);
            $this->db->prepare("INSERT INTO audit_events(user_id,action,detail) VALUES (?,'cancel import',?)")->execute([$this->actor,"Import $batch · ".count($ids).' documents reversed']);
            $this->db->exec('COMMIT');
            return count($ids);
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    private static function csv(array $header,array $rows): string
    {
        $out=fopen('php://temp','r+');
        fputcsv($out,$header,',','"','');
        foreach ($rows as $row) {
            // A cell starting with = + @ or a non-numeric - would run as a formula in Excel.
            fputcsv($out,array_map(fn($h)=>(preg_match('/^[\s]*[=+@-]|^[\t\r\n]/',$v=(string)($row[$h] ?? '')) && !preg_match('/^-\d+(?:\.\d+)?$/D',$v))?"'".$v:$v,$header),',','"','');
        }
        rewind($out);
        return "\u{FEFF}".stream_get_contents($out);
    }

    /** Rows of a CSV upload, accepting Excel's byte order mark and semicolon-separated lists. */
    public static function csvEncoding(string $text): string
    {
        if (!mb_check_encoding($text,'UTF-8')) {
            // The old Arabic Windows export uses code page 1256, not UTF-8.
            $converted=function_exists('iconv') ? @iconv('CP1256','UTF-8',$text) : false;
            if ($converted===false || !str_contains(self::plain($converted),'كشفحساب') || !str_contains(self::plain($converted),'الرصيدالختامي')) {
                throw new DomainException('Save the file as CSV UTF-8 and upload it again.');
            }
            $text=$converted;
        }
        return $text;
    }

    private static function read(string $text): array
    {
        $text=self::csvEncoding($text);
        $text=preg_replace('/^\x{FEFF}/u','',$text);
        $first=strtok($text,"\n") ?: '';
        $in=fopen('php://temp','r+');
        fwrite($in,$text);
        rewind($in);
        $rows=[];
        while (($r=fgetcsv($in,0,substr_count($first,';')>substr_count($first,',')?';':',','"',''))!==false) {
            $rows[]=array_map(fn($v)=>preg_replace("/^'(?=[=+@\-])/",'',trim((string)$v)),$r);
        }
        return $rows;
    }

    private static function day(string $value): string
    {
        foreach (['Y-m-d','d/m/Y','j/n/Y','d-M-Y','d/M/Y','j-M-Y'] as $format) {
            $date=\DateTimeImmutable::createFromFormat('!'.$format,$value);
            if ($date && strcasecmp($date->format($format),$value)===0) { return $date->format('Y-m-d'); }
        }
        throw new DomainException("Enter the date as YYYY-MM-DD, not \"$value\".");
    }

    /**
     * One key per distinct row; identical rows in one file are told apart by how often they repeat.
     * A blank commission column (added later) keeps the identity older files had, so re-importing them still finds their postings.
     * The second key is the one the first commission release gave such a row, so files imported with it are recognised too.
     */
    private function key(array $row): array
    {
        // Preserve request keys for files made before account currencies were optional columns.
        foreach (['customer_currency','supplier_currency','creditor_currency','bank_currency'] as $field) {
            if (($row[$field] ?? '')==='') { unset($row[$field]); }
        }
        $with=$row;
        if (($row['commission'] ?? '')==='') { unset($row['commission']); }
        $sig=json_encode($row,JSON_THROW_ON_ERROR);
        $n=$this->seen[$sig]=($this->seen[$sig] ?? 0)+1;
        $id=fn(array $r)=>(string)Uuid::v5(Uuid::fromString(self::NAMESPACE),"$this->branch|".json_encode($r,JSON_THROW_ON_ERROR)."|$n");
        return [$id($row),$id($with)];
    }

    private function account(array $r): array
    {
        $type=strtolower($r['type']);
        $name=$r['name'];
        $currency=strtoupper($r['currency']);
        $table=in_array($type,['bank','safe'],true) ? 'cash_accounts' : (in_array($type,['customer','supplier','creditor','employee'],true) ? 'parties'
            : throw new DomainException('Type must be customer, supplier, creditor, employee, bank or safe.'));
        if ($name==='' || strlen($name)>200) { throw new DomainException('Enter the account name (up to 200 characters).'); }
        if (!$this->books->rows('SELECT code FROM currencies WHERE code=?',[$currency])) { throw new DomainException("Add the currency \"$currency\" in the control panel first."); }
        $old=$this->books->rows("SELECT id,currency FROM $table WHERE branch_id=? AND kind=? AND name=? AND currency=?",[$this->branch,$type,$name,$currency]);
        if ($old) {
            if ($table==='parties' && $this->books->rows('SELECT 1 FROM archived_parties WHERE party_id=?',[$old[0]['id']])) { throw new DomainException('This account is archived.'); }
            return ['Already exists',null];
        }
        if ($table==='parties') {
            $this->db->prepare('INSERT INTO parties(branch_id,kind,name,currency,detail) VALUES (?,?,?,?,?)')->execute([$this->branch,$type,$name,$currency,mb_substr($r['details'],0,500)]);
        } else {
            $this->db->prepare('INSERT INTO cash_accounts(company_id,branch_id,name,kind,currency) SELECT company_id,id,?,?,? FROM branches WHERE id=?')->execute([$name,$type,$currency,$this->branch]);
        }
        return ['New account',null];
    }

    /** Account edits record the old type and ID immutably in the admin audit trail.
     * Use these aliases to recognise the same legacy import after reclassification. */
    private function typeCorrections(): array
    {
        $out=[];
        foreach ($this->books->rows("SELECT detail FROM audit_events WHERE action='Edit account' ORDER BY id DESC",[]) as $event) {
            $edit=json_decode($event['detail'],true);
            $before=$edit['before'] ?? [];
            if (!empty($edit['replacements']) && isset($before['kind'],$edit['kind'],$before['id'],$before['branch_id'],$before['currency'])
                && $before['kind']!==$edit['kind'] && (int)$before['branch_id']===$this->branch
                && in_array($before['kind'],['customer','supplier','creditor'],true)) { $out[]=$edit; }
        }
        return $out;
    }

    private function statementCorrections(int $accountId,string $kind,string $currency): array
    {
        $previousKinds=$replacements=[];
        foreach ($this->typeCorrections() as $edit) {
            $before=$edit['before'];
            if ((int)$before['id']!==$accountId || $before['currency']!==$currency) { continue; }
            $replacements+=$edit['replacements'];
            if ($before['kind']!==$kind) { $previousKinds[]=$before['kind']; }
        }
        return [array_unique($previousKinds),$replacements];
    }

    private function correctedId(int $id,array $replacements): int
    {
        while (isset($replacements[$id]) && $replacements[$id]>$id) { $id=(int)$replacements[$id]; }
        return $id;
    }

    /** Keep matching legacy currency suffixes without adding them to new accounts. */
    private function statementPartyName(string $kind,string $name,string $currency): string
    {
        $qualified=$name.' ('.$currency.')';
        foreach ($this->typeCorrections() as $edit) {
            $before=$edit['before'];
            if ($before['currency']!==$currency || (!in_array($before['name'],[$name,$qualified],true) && !in_array($edit['name'],[$name,$qualified],true))) { continue; }
            $current=$this->books->rows('SELECT name,kind FROM parties WHERE branch_id=? AND id=? AND currency=?',[$this->branch,$before['id'],$currency])[0] ?? null;
            if (!$current) { continue; }
            if ($current['kind']===$kind) { return $current['name']; }
            if ($before['kind']===$kind) { throw new DomainException('This statement account was reclassified. Select its corrected account type.'); }
        }
        $find=fn($n)=>$this->books->rows('SELECT id FROM parties WHERE branch_id=? AND kind=? AND name=? AND currency=?',
            [$this->branch,$kind,$n,$currency]);
        return !$find($name) && $find($qualified) ? $qualified : $name;
    }

    private function transaction(array $r,string $key,string $alias): array
    {
        $kind=strtolower($r['type']);
        if (!in_array($kind,self::KINDS,true)) { throw new DomainException('Type must be one of: '.implode(', ',self::KINDS).'.'); }
        if ($old=$this->existingDocument(['request_key'=>$key],$alias)) { return ["Already imported as D-{$old['id']}",null]; }
        $f=['kind'=>$kind,'day'=>self::day($r['date']),'reference'=>$r['reference'],'request_key'=>$key,'side'=>strtolower($r['side']),'amount'=>$r['amount'],
            'currency'=>strtoupper($r['currency']),'cost'=>$r['cost'],'cost_currency'=>strtoupper($r['cost_currency']),'override'=>$r['rate']]+($r['commission']!=='' ? ['commission'=>$r['commission']] : []);
        foreach (self::DETAILS as $k) { $f[$k]=$r[$k]; }
        foreach (['customer','supplier','creditor','bank'] as $type) {
            if ($r[$type]==='') { continue; }
            // A payment may be in a different currency from the account being paid.
            $sql=$type==='bank' ? 'SELECT id FROM cash_accounts WHERE branch_id=? AND name=?'
                : "SELECT id FROM parties WHERE branch_id=? AND name=? AND kind='$type'";
            $params=[$this->branch,$r[$type]];
            $currency=strtoupper(trim($r[$type.'_currency']));
            if ($currency!=='') { $sql.=' AND currency=?'; $params[]=$currency; }
            $matches=$this->books->rows($sql,$params);
            if (count($matches)>1) { throw new DomainException("Multiple accounts match. Check {$type}_currency and the account name."); }
            $id=$matches[0]['id'] ?? throw new DomainException(ucfirst($type)." \"{$r[$type]}\" is not set up. Load it in the accounts file first.");
            $f[$type==='bank'?'cash':$type]=(string)$id;
        }
        return $this->post($f,$alias);
    }

    private function existingDocument(array $f,string $alias=''): ?array
    {
        $keys=array_values(array_unique([$f['request_key'],$alias ?: $f['request_key'],...($f['_type_aliases'] ?? [])]));
        return $this->books->rows('SELECT id FROM documents WHERE branch_id=? AND request_key IN ('.implode(',',array_fill(0,count($keys),'?')).') ORDER BY id LIMIT 1',[$this->branch,...$keys])[0] ?? null;
    }

    private function post(array $f,string $alias='',bool $statement=false): array
    {
        $old=$this->existingDocument($f,$alias);
        if ($old) { return ["Already imported as D-{$old['id']}",null]; }
        unset($f['_type_aliases']);
        if ($statement) {
            $r=$this->books->displayRate($f['currency'],$f['day']);
            $scaled=Amounts::parse($r['rate'],6);
            // Never silently backdate a later exchange rate or reuse the known legacy SDG-base placeholders.
            if (($r['effective'] ?? $f['day'])>$f['day'] ||
                ($r['base']==='USD' && (($f['currency']==='SDG' && $scaled===1000000) ||
                    ($f['currency']==='AED' && in_array($scaled,[367000000,3400000000],true))))) {
                throw new DomainException("Verify the historical exchange rate for {$f['currency']} on {$f['day']} before importing.");
            }
        }
        // Old books can list a ticket number twice (for example a resold seat), so imports skip the duplicate ticket check.
        return [null,$this->books->postWithinTransaction(array_filter($f,fn($v)=>$v!=='')+['duplicate_ok'=>'1'])['id']];
    }

    private static function plain(string $s): string
    {
        return strtr(str_replace(['ـ',' ',':'],'',$s),['أ'=>'ا','إ'=>'ا','آ'=>'ا','ى'=>'ي']);
    }

    /** Signed minor units from the old system's "1,234.50" or "( 1,234.50 )". */
    private static function money(string $value,int $places): int
    {
        $digits=trim($value,"() -\u{A0}");
        return $digits==='' ? 0 : (str_contains($value,'(') || str_starts_with(trim($value),'-') ? -1 : 1)*Amounts::parse($digits,$places);
    }

    /** Only the staged admin review can request a supplier revision. */
    public function reviseSupplier(array $files,?string $approved=null): array
    {
        if (count($files)!==1) { throw new DomainException('Upload one full supplier statement.'); }
        [[$name,$content]]=$files;
        $this->ticketDocuments=null;
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            if (!$this->books->rows('SELECT 1 FROM users WHERE id=? AND is_admin=1',[$this->actor])) {
                throw new DomainException('Administrator access required.');
            }
            $statement=$this->statement($name,self::read($content),'supplier','revision',0,1);
            $revision=new SupplierRevision($this->db,$this->branch,$this->actor);
            $result=$revision->run($statement,hash('sha256',$content),$approved,
                fn(array $form)=>$this->post($form,'',true),
                fn(string $ticket,int $through)=>$this->ticketLinks($ticket,$through));
            $this->db->exec($approved===null?'ROLLBACK':'COMMIT');
            return $result;
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            throw $e;
        }
    }

    /**
     * Jobs for one old-system account statement: the account, then either its opening balance and every line
     * (history) or one balance on the statement's last date (balance). Positive balances are debits, as in the old books.
     */
    private function statement(string $file,array $rows,string $kind,string $mode,int $target,int $fileCount): array
    {
        if (!in_array($kind,['customer','supplier','creditor','bank','safe'],true) || !in_array($mode,['history','balance','revision'],true)) { throw new DomainException('Choose the account type and what to import.'); }
        $at=function(string $label) use ($rows,$file):array {
            foreach ($rows as $y=>$r) { foreach ($r as $x=>$v) { if (self::plain($v)===self::plain($label)) { return [$y,$x]; } } }
            throw new DomainException("$file is not an accounts or transactions template or an account statement from the old system.");
        };
        $value=function(string $label) use ($rows,$at):string {
            [$y,$x]=$at($label);
            foreach ($rows[$y] as $i=>$v) { if ($i!==$x && !in_array($v,['',':'],true)) { return $v; } }
            return '';
        };
        [$y,$x]=$at('الحساب');
        $name='';
        for ($i=$x-1; $i>=0 && $name===''; $i--) { if (!in_array($rows[$y][$i],['',':'],true)) { $name=$rows[$y][$i]; } }
        $period=[];
        foreach ($rows[$y] as $v) { try { $period[]=self::day($v); } catch (DomainException) {} }
        $label=$value('العملة');
        $currency=preg_match('/^[A-Z]{3}$/',$label) ? $label : '';
        foreach (self::CURRENCIES as $word=>$code) { if ($currency==='' && self::plain($word)===self::plain($label)) { $currency=$code; } }
        $places=$this->books->rows('SELECT decimals FROM currencies WHERE code=?',[$currency])[0]['decimals'] ?? throw new DomainException("Add the currency \"$label\" in the control panel first.");
        $cash=in_array($kind,['bank','safe'],true);
        if ($cash && ($target<=0 || $fileCount!==1)) { throw new DomainException('Choose an existing bank or cash safe and upload one statement at a time.'); }
        if (!$cash && $target!==0) { throw new DomainException('Choose Bank or Cash safe for the selected destination account.'); }
        $sourceName=$name;
        $destination=$cash ? ($this->books->rows('SELECT id,name FROM cash_accounts WHERE branch_id=? AND kind=? AND id=? AND currency=?',[$this->branch,$kind,$target,$currency])[0]
            ?? throw new DomainException('The selected bank or cash safe must match the statement currency and account type.')) : null;
        if ($cash) { $name=$destination['name']; }
        $holder=$cash?'cash':$kind;
        $posting=$cash?'opening':'opening_party';
        $opening=self::money($value('الرصيد الافتتاحي'),(int)$places);
        $closing=self::money($value('الرصيد الختامي'),(int)$places);
        [$hy]=$at('التاريخ');
        $col=array_flip(array_map([self::class,'plain'],$rows[$hy]));
        $lines=[];
        $running=$opening;
        foreach (array_slice($rows,$hy+1,null,true) as $y=>$r) {
            $date='';
            foreach ($r as $v) { try { $date=self::day($v); break; } catch (DomainException) {} }
            if ($date==='') { continue; }
            $debit=self::money($r[$col['مدين']] ?? '',(int)$places);
            $credit=self::money($r[$col['دائن']] ?? '',(int)$places);
            if ($mode==='revision' && ($debit<0 || $credit<0 || ($debit && $credit))) {
                throw new DomainException('Check the supplier statement totals and dates.');
            }
            if ($cash && ($debit<0 || $credit<0 || ($debit && $credit))) { throw new DomainException('A bank or cash safe statement line must have one positive debit or credit.'); }
            $running+=$debit-$credit;
            $lines[]=['line'=>$y+1,'date'=>$date,'net'=>$debit-$credit,'balance'=>self::money($r[$col['الرصيد']] ?? '',(int)$places),'running'=>$running,
                'receipt'=>$r[$col['الايصال']] ?? '','text'=>$r[$col['البيان']] ?? $r[0]];
        }
        if (!$lines && $mode==='history') { throw new DomainException("$file has no dated lines."); }
        $shown=fn(int $minor)=>Amounts::display($minor,(int)$places)." $currency";
        // The account job runs inside the same transaction as the entries. Bind both
        // currency and ID there, including when two currencies are uploaded in one batch.
        $accountId=$cash?$target:0;
        $previousKinds=[]; $replacements=[];
        $accountKey=function() use ($holder,&$accountId): string {
            if (!$accountId) { throw new DomainException('The statement account could not be prepared.'); }
            return $holder.':'.$accountId;
        };
        $current=function() use ($accountKey):int {
            return (int)$this->books->rows('SELECT COALESCE(SUM(native_minor),0) AS b FROM ledger WHERE branch_id=? AND account=?',
                [$this->branch,$accountKey()])[0]['b'];
        };
        $entry=function(string $day,int $net,string $reference,string $note,array $extra=[]) use ($currency,$places,$holder,$posting,$accountKey,&$accountId,&$previousKinds):array {
            $accountKey();
            $f=['kind'=>$posting,'day'=>$day,'reference'=>mb_substr($reference,0,160),'side'=>$net>0?'debit':'credit','amount'=>Amounts::format(abs($net),(int)$places),
                'currency'=>$currency,'note'=>mb_substr($note,0,500),$holder=>(string)$accountId]+$extra;
            $keyFor=fn(array $form)=>(string)Uuid::v5(Uuid::fromString(self::NAMESPACE),json_encode([$this->branch,$form],JSON_THROW_ON_ERROR));
            $aliases=[];
            foreach ($previousKinds as $oldKind) {
                $oldForm=[];
                foreach ($f as $k=>$v) { $oldForm[$k===$holder?$oldKind:$k]=$v; }
                $aliases[]=$keyFor($oldForm);
            }
            $f['request_key']=$keyFor($f);
            $f['_type_aliases']=$aliases;
            return $f;
        };
        if ($mode==='revision') {
            $accountId=(int)($this->books->rows("SELECT p.id FROM parties p JOIN branches b ON b.id=p.branch_id
                JOIN companies c ON c.id=b.company_id WHERE p.branch_id=? AND p.kind='supplier' AND p.name=?
                AND p.currency=? AND p.currency=c.reporting_currency AND NOT EXISTS(SELECT 1 FROM archived_parties WHERE party_id=p.id)",
                [$this->branch,$name,$currency])[0]['id'] ?? 0);
            if (!$accountId || !$lines || $opening!==0 || $running!==$closing || count($period)!==2) {
                throw new DomainException('Use a complete base-currency statement for an existing supplier with zero opening balance.');
            }
            [$previousKinds,$replacements]=$this->statementCorrections($accountId,$kind,$currency);
            $forms=[];
            foreach ($lines as $l) {
                if ($l['running']!==$l['balance'] || $l['date']<min($period) || $l['date']>max($period) ||
                    !$l['net'] || $l['receipt']==='' || strlen($l['receipt'])>150 || $l['text']==='') {
                    throw new DomainException('Check the supplier statement totals and dates.');
                }
                $form=$entry($l['date'],$l['net'],'Old #'.$l['receipt'],$l['text'],self::ticket($l['text']));
                // An exact pre-correction import key can identify a later audited replacement.
                if ($replacements && ($prior=$this->existingDocument($form))) {
                    $id=$this->correctedId((int)$prior['id'],$replacements);
                    if ($id!==$prior['id']) {
                        $form['_replacement_id']=$id;
                    }
                }
                $forms[]=[$form,$l['net'],$l['line']];
            }
            return compact('forms','name','currency','accountId','closing','shown','file');
        }
        $where="$file · ";
        $jobs=[[$where.'account',$cash ? "$sourceName → $name · $currency" : "$kind · $name · $currency",
            function() use ($cash,$kind,$name,$currency,&$accountId,&$previousKinds,&$replacements) {
                if ($cash) { return ['Existing account',null]; }
                $resolved=$this->statementPartyName($kind,$name,$currency);
                [$message]=$this->account(['type'=>$kind,'name'=>$resolved,'currency'=>$currency,'details'=>'']);
                $id=$this->books->rows('SELECT id FROM parties WHERE branch_id=? AND kind=? AND name=? AND currency=?',
                    [$this->branch,$kind,$resolved,$currency])[0]['id'] ?? null;
                if (!$id) { throw new DomainException('The statement account could not be prepared.'); }
                $accountId=(int)$id;
                [$previousKinds,$replacements]=$this->statementCorrections($accountId,$kind,$currency);
                return [$resolved===$name?$message:$message.' · '.$resolved,null];
            }]];
        $last=end($lines)['running'] ?? $opening;
        if ($last!==$closing) {
            $jobs[]=[$where.'total',"Closing balance $name",fn()=>throw new DomainException('The lines add up to '.$shown($last).' but the statement closes at '.$shown($closing).'.')];
        }
        if ($mode==='balance') {
            foreach ($lines as $l) {
                if ($l['balance']!==$l['running']) {
                    $jobs[]=[$where.$l['line'],"{$l['date']} · ".$shown($l['net']),fn()=>throw new DomainException('The file shows a balance of '.$shown($l['balance']).' but the lines add up to '.$shown($l['running']).'.')];
                }
            }
            $day=$period[0] ?? end($lines)['date'] ?? throw new DomainException("$file has no statement date.");
            $jobs[]=[$where.'balance',"Balance $name · $day · ".$shown($closing),function() use ($entry,$day,$closing,$current,$cash) {
                if (!$closing) {
                    if ($cash && $current()!==0) { throw new DomainException('This account already has a balance in this system.'); }
                    return ['Zero balance, nothing to post',null];
                }
                $f=$entry($day,$closing,'Opening balance','Balance from the old system');
                if (!$this->existingDocument($f) && $current()!==0) {
                    throw new DomainException('This account already has a balance in this system.');
                }
                return $this->post($f,'',true);
            }];
            return $jobs;
        }
        if ($opening) {
            $day=$period[1] ?? $lines[0]['date'];
            $jobs[]=[$where.'opening',"Opening $name · $day · ".$shown($opening),function() use ($entry,$day,$opening,$current) {
                $f=$entry($day,$opening,'Opening balance','Opening balance from the old system');
                if ($this->existingDocument($f)) { return $this->post($f,'',true); }
                $now=$current();
                // A later statement continues an earlier one: its opening is already the balance here.
                if ($now===$opening) { return ['Opening matches the balance already here',null]; }
                if ($now!==0) { throw new DomainException('This account has a different balance here. Import the earlier statement first.'); }
                return $this->post($f,'',true);
            }];
        }
        $occurrences=[];
        // Snapshot each account before this file. A single receipt may contain several legitimate tickets.
        $history=null;
        $tickets=[];
        foreach ($lines as $l) {
            $receipt=$l['receipt']!=='' ? ' #'.$l['receipt'] : '';
            $jobs[]=[$where.$l['line'],"{$l['date']}$receipt · ".$shown($l['net'])." · ".(mb_strlen($l['text'])>60 ? mb_substr($l['text'],0,59).'…' : $l['text']),function() use ($l,$entry,$shown,$cash,$current,$accountKey,&$history,&$tickets,&$occurrences,&$replacements) {
                if ($l['balance']!==$l['running']) { throw new DomainException('The file shows a balance of '.$shown($l['balance']).' but the lines add up to '.$shown($l['running']).'.'); }
                if (!$l['net']) { return ['Zero amount, skipped',null]; }
                $f=$entry($l['date'],$l['net'],$l['receipt']!=='' ? 'Old #'.$l['receipt'] : 'Old system',$l['text'],self::ticket($l['text']));
                // One receipt can cover several tickets or debit and credit lines. Preserve distinct rows
                // within this statement, while blocking overlaps from another statement/format.
                $original=$f['request_key'];
                $n=$occurrences[$original]=($occurrences[$original] ?? 0)+1;
                if ($n>1) {
                    $repeat=fn(string $key)=>(string)Uuid::v5(Uuid::fromString(self::NAMESPACE),$key.'|statement-repeat|'.$n);
                    $f['request_key']=$repeat($original);
                    $f['_type_aliases']=array_map($repeat,$f['_type_aliases']);
                }
                if ($history===null) {
                    $history=[];
                    $rows=$this->books->rows("SELECT d.id,d.day,d.reference,e.native_minor,
                        json_extract(d.details,'$.ticket') AS ticket,json_extract(d.details,'$.pnr') AS pnr,
                        EXISTS(SELECT 1 FROM documents x WHERE x.reversal_of=d.id) AS reversed
                        FROM entries e JOIN documents d ON d.id=e.document_id
                        WHERE d.branch_id=? AND e.account=? AND e.currency=? AND d.reversal_of IS NULL",
                        [$this->branch,$accountKey(),$f['currency']]);
                    foreach ($rows as $row) {
                        $history[$row['day']][$row['reference']][]=$row;
                        if ($row['ticket'] && !$row['reversed']) { $tickets[$row['ticket']][]=$row; }
                    }
                }
                $prior=$history[$f['day']][$f['reference']] ?? [];
                $old=$this->existingDocument($f);
                // Follow the audited replacement chain when an account changed type.
                $match=$this->correctedId((int)($old['id'] ?? 0),$replacements);
                foreach ($prior as $row) {
                    if ((int)$row['id']===$match && !$row['reversed'] && (int)$row['native_minor']===$l['net']) {
                        return ["Already imported as D-{$row['id']}",null];
                    }
                }
                $ticket=$f['ticket'] ?? '';
                $related=$ticket!=='' ? ($tickets[$ticket] ?? []) : [];
                $sameSide=array_filter($related,fn($r)=>($r['native_minor']>0)===($l['net']>0));
                if ($old || $prior || $sameSide) {
                    $candidates=$prior ?: $sameSide;
                    $specific=array_filter($candidates,fn($r)=>$ticket!=='' && $ticket===$r['ticket']);
                    $review=[];
                    foreach (array_slice($specific ?: $candidates,0,8) as $r) {
                        $review[]="D-{$r['id']} · {$r['day']} · ".$shown((int)$r['native_minor']).' '.($r['ticket'] ?: $r['pnr']);
                    }
                    if (!$review && $old) { $review[]="D-{$old['id']}"; }
                    return ['Review existing entries before importing. Nothing was replaced.',null,'review'=>$review];
                }
                if ($cash && $current()!==$l['running']-$l['net']) {
                    throw new DomainException('The bank or cash safe balance does not match the previous statement line. Review earlier imports or existing entries.');
                }
                $result=$this->post($f,'',true);
                if ($ticket!=='' && !$cash) { $result['ticket']=$ticket; }
                return $result;
            }];
        }
        if ($cash && $last===$closing) {
            $jobs[]=[$where.'closing',"$name · ".$shown($closing),fn()=>['Statement closing balance verified',null]];
        }
        return $jobs;
    }

    /** Airline, booking, passenger and route from the old system's ticket sale and refund descriptions. */
    /** Show possible counterparts, never infer a settlement or expose temporary preview IDs. */
    private function ticketLinks(string $ticket,int $existingThrough): array
    {
        if ($this->ticketDocuments===null) {
            $this->ticketDocuments=[];
            $rows=$this->books->rows("SELECT d.id,json_extract(d.details,'$.ticket') AS ticket FROM documents d
                WHERE d.branch_id=? AND d.id<=? AND d.reversal_of IS NULL AND json_extract(d.details,'$.ticket')<>''
                AND NOT EXISTS(SELECT 1 FROM documents x WHERE x.reversal_of=d.id) ORDER BY d.id DESC",
                [$this->branch,$existingThrough]);
            foreach ($rows as $row) { $this->ticketDocuments[$row['ticket']][]=$row['id']; }
        }
        return array_slice($this->ticketDocuments[$ticket] ?? [],0,5);
    }

    private static function ticket(string $text): array
    {
        $t=str_replace('ـ','',$text);
        $get=fn(string $re)=>preg_match($re,$t,$m) ? trim($m[1],' -') : '';
        $booking=$get('/(?:حجز\/تذكرة رقم|تذكرةحجز رقم|حجز رقم)\s+(\S+)/u');
        return ['airline'=>$get('/(?:مبيعات تذاكر|تذاكر مسترده)\s+(.+?)\s+لحساب/u'),'passenger'=>$get('/(?:إسم المسافر|أسماء المسافرين|المسافر)\s+(.+?)(?:\s+الوجه[هة]|$)/u'),
            'route'=>$get('/الوجه[هة]\s*(.*)$/u'),'service'=>$booking!=='' ? 'Ticket' : ''] + (preg_match('/^\d{10,14}$/',$booking) ? ['ticket'=>$booking] : ['pnr'=>$booking]);
    }
}
