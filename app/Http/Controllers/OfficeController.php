<?php
declare(strict_types=1);
namespace App\Http\Controllers;

use App\Accounting\Amounts;
use App\Accounting\LegacyLedgerRates;
use App\Accounting\LedgerScope;
use App\Accounting\LedgerBreakdown;
use App\Accounting\WorkPanels;
use App\Accounting\Classification;
use App\Accounting\WorkspaceReadModel;
use App\Accounting\Corrections;
use App\Accounting\AccountStatement;
use App\Accounting\StatementOverview;
use App\Accounting\StatementFilename;
use App\Accounting\AccountTypeCorrection;
use App\Accounting\StaffPermissions;
use App\Language;
use App\Security\ImportStage;
use App\Accounting\Books;
use App\Accounting\Migration;
use App\Accounting\LegacyStatementPdf;
use App\Accounting\Reports;
use DomainException;
use PDO;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Uid\Uuid;

final class OfficeController extends AbstractController
{
    public function __construct(private PDO $db, private Language $language) {}

    /** A customer invoice as a PDF: every live sale saved under the same reference for the same customer, one line per passenger. */
    private function invoice(int $branch,array $doc,array $info,array $prec,Request $r): Response
    {
        $customer=$this->rows("SELECT p.id,p.name,p.currency FROM entries e JOIN parties p ON e.account='customer:'||p.id WHERE e.document_id=? LIMIT 1",[$doc['id']])[0] ?? throw $this->createNotFoundException();
        // Invoices must agree with the customer's native posted statement, not the
        // supplier currency, original quote, or a later reporting exchange rate.
        $account='customer:'.$customer['id']; $currency=$customer['currency']; $places=$prec[$currency] ?? 2;
        $lines=$this->rows("SELECT d.id,d.day,d.details,e.currency AS account_currency,SUM(e.native_minor) AS native
            FROM documents d JOIN entries e ON e.document_id=d.id AND e.account=?
            WHERE d.branch_id=? AND d.kind='sale' AND d.reference=?
            AND NOT EXISTS(SELECT 1 FROM documents x WHERE x.reversal_of=d.id)
            GROUP BY d.id,e.currency ORDER BY d.id",[$account,$branch,$doc['reference']]);
        $total=0;
        foreach ($lines as &$line) {
            if ($line['account_currency']!==$currency) {
                throw new HttpException(409,'The invoice contains an account currency mismatch. Review the posted entry before printing.');
            }
            $line+=json_decode($line['details'],true) ?: [];
            $minor=(int)$line['native']; $total+=$minor;
            $line['price']=Amounts::display($minor,$places);
        } unset($line);
        $totals=[$currency=>Amounts::display($total,$places)];
        // Customers pay on account; retain the existing oldest-first balance allocation.
        $owed=(int)$this->rows('SELECT COALESCE(SUM(native_minor),0) AS n FROM ledger WHERE branch_id=? AND account=? AND currency=?',[$branch,$account,$currency])[0]['n'];
        $left=max($owed,0); $open=0; $ids=array_column($lines,'id');
        foreach ($this->rows("SELECT d.id,e.native_minor AS n FROM entries e JOIN documents d ON d.id=e.document_id
            WHERE d.branch_id=? AND e.account=? AND e.currency=? AND e.native_minor>0
            AND d.reversal_of IS NULL AND NOT EXISTS(SELECT 1 FROM documents x WHERE x.reversal_of=d.id)
            ORDER BY d.day DESC,d.id DESC",[$branch,$account,$currency]) as $charge) {
            $part=min($left,(int)$charge['n']); $left-=$part;
            if (in_array($charge['id'],$ids)) { $open+=$part; }
        }
        $due=['paid'=>Amounts::display($total-$open,$places),'open'=>Amounts::display($open,$places),'settled'=>$open<=0,'currency'=>$currency];
        $account=['amount'=>Amounts::display(abs($owed),$places),'minor'=>$owed,'currency'=>$customer['currency']];
        $profile=$this->rows('SELECT p.* FROM company_profiles p JOIN branches b ON b.company_id=p.company_id WHERE b.id=?',[$branch])[0] ?? [];
        $rtl=$r->getLocale()==='ar';
        $pdf=$this->documentPdf();
        $pdf->SetDirectionality($rtl?'rtl':'ltr');
        $number=$doc['label'] ?: 'D-'.$doc['id'];
        $pdf->SetTitle($this->language->label('Invoice').' '.$number);
        $pdf->setFooter($this->pageFooter());
        $pdf->WriteHTML($this->renderView('invoice_pdf.html.twig',compact('info','doc','customer','lines','totals','due','account','profile','rtl','number')+[
            'logo'=>$this->getParameter('kernel.project_dir').'/public/assets/midnight-travel.png','today'=>date('Y-m-d')]));
        return new Response($pdf->Output('','S'),200,['Content-Type'=>'application/pdf','Content-Disposition'=>'inline; filename="invoice-'.$number.'.pdf"']);
    }

    /** Purpose-built, immutable document PDFs. Customer/supplier copies contain
     * only their posted native amount and necessary document/booking references.
     * Other document kinds are explicitly internal accounting vouchers. */
    private function voucher(int $branch,array $doc,array $info,array $prec,array $names,Request $r): Response
    {
        $active=!$doc['voided'] && !$doc['reversal_of'];
        $externalTypes=[
            'receipt'=>['customer','Payment receipt','Amount credited to customer'],
            'customer_refund'=>['customer','Customer refund voucher','Customer account movement'],
            'refund'=>['customer','Credit note','Credit to customer account'],
            'profit_share_credit'=>['customer','Profit share credit','Credit to customer account'],
            'reissue'=>['customer','Additional service invoice','Additional charge to customer'],
            'repayment'=>['creditor','Payment voucher','Amount paid on creditor account'],
            'supplier_payment'=>['supplier','Payment voucher','Amount paid on supplier account'],
            'supplier_refund'=>['supplier','Supplier refund receipt','Amount credited on supplier account'],
        ];
        $external=$active ? ($externalTypes[$doc['kind']] ?? null) : null;
        $movements=$doc['account_movements'];
        $recipient=null; $tender=null;
        if ($external) {
            foreach ($movements as $movement) {
                if ($movement['role']===$external[0]) { $recipient=$movement; }
                if ($movement['role']==='cash') { $tender=$movement; }
            }
            if (!$recipient) { $external=null; }
            else {
                $party=$this->rows("SELECT p.name FROM entries e JOIN parties p ON e.account=?||':'||p.id
                    WHERE e.document_id=? AND p.branch_id=? AND p.kind=? LIMIT 1",[$external[0],$doc['id'],$branch,$external[0]])[0] ?? null;
                if ($party) { $recipient['name']=$party['name']; }
            }
        }
        $title=$external ? $external[1] : 'Accounting voucher';
        $amountLabel=$external ? $external[2] : '';
        // Cash currency can differ from the customer's account. Show the actual
        // tender separately, without exposing the internal bank or safe name.
        $tenderLabel=in_array($doc['kind'],['receipt','supplier_refund'],true)?'Payment received':'Payment sent';
        $related=null;
        if ($external && $doc['related_id']) {
            $related=$this->rows('SELECT d.id,n.label FROM documents d LEFT JOIN document_numbers n ON n.document_id=d.id
                WHERE d.branch_id=? AND d.id=?',[$branch,$doc['related_id']])[0] ?? null;
        }
        $booking=[];
        if ($external && in_array($doc['kind'],['reissue','refund'],true)) {
            // Whitelist only customer-facing booking fields; never copy arbitrary
            // transaction notes, supplier names, rates, fees or internal staff IDs.
            foreach (['passenger'=>'Passenger name','ticket'=>'Ticket number','pnr'=>'Booking reference (PNR)',
                'service'=>'Service','airline'=>'Airline','route'=>'Route','hotel'=>'Hotel name','location'=>'Travel destination',
                'check_in'=>'Check-in date','check_out'=>'Check-out date'] as $key=>$label) {
                if (($value=trim((string)($doc['details'][$key] ?? '')))!=='') { $booking[]=['label'=>$label,'value'=>$value,'service'=>$key==='service']; }
            }
        }
        $journal=[];
        if (!$external) {
            foreach ($this->rows('SELECT account,currency,SUM(native_minor) AS native,SUM(base_minor) AS base FROM entries
                WHERE document_id=? GROUP BY account,currency ORDER BY account,currency',[$doc['id']]) as $entry) {
                $n=(int)$entry['native']; $b=(int)$entry['base'];
                $journal[]=['name'=>$names[$entry['account']] ?? $entry['account'],'currency'=>$entry['currency'],
                    'debit'=>$n>0?Amounts::display($n,$prec[$entry['currency']]):'',
                    'credit'=>$n<0?Amounts::display(-$n,$prec[$entry['currency']]):'',
                    'base'=>Amounts::display($b,$prec[$info['base']])];
            }
        }
        $profile=$this->rows('SELECT p.* FROM company_profiles p JOIN branches b ON b.company_id=p.company_id WHERE b.id=?',[$branch])[0] ?? [];
        $rtl=$r->getLocale()==='ar'; $pdf=$this->documentPdf(); $pdf->SetDirectionality($rtl?'rtl':'ltr');
        $number=$doc['label'] ?: 'D-'.$doc['id']; $pdf->SetTitle($this->language->label($title).' '.$number);
        $pdf->setFooter($this->pageFooter());
        $pdf->WriteHTML($this->renderView('voucher_pdf.html.twig',compact('info','doc','active','external','title','amountLabel','recipient','tender','tenderLabel','related','booking','journal','profile','rtl','number')+[
            'logo'=>$this->getParameter('kernel.project_dir').'/public/assets/midnight-travel.png','today'=>date('Y-m-d')]));
        $filename=preg_replace('/[^A-Za-z0-9._-]/','-',($external?strtolower(str_replace(' ','-',$title)):'accounting-voucher').'-'.$number).'.pdf';
        return new Response($pdf->Output('','S'),200,['Content-Type'=>'application/pdf','Content-Disposition'=>'inline; filename="'.$filename.'"']);
    }

    /** Stable, embedded sans-serif with Arabic shaping; no external font request or new dependency. */
    private function documentPdf(): \Mpdf\Mpdf
    {
        return new \Mpdf\Mpdf(['format'=>'A4','margin_left'=>14,'margin_right'=>14,'margin_top'=>13,'margin_bottom'=>16,
            'default_font'=>'dejavusans','autoScriptToLang'=>true,'autoLangToFont'=>false,'useSubstitutions'=>true,
            'backupSubsFont'=>['dejavusanscondensed','freesans','sun-exta'],
            'tempDir'=>$this->getParameter('kernel.cache_dir').'/mpdf']);
    }

    /** "Page 1 of 2" in words, so the counter reads the right way round in Arabic too. */
    private function pageFooter(): array
    {
        $words=$this->language->label('Page').' {PAGENO} '.$this->language->label('of').' {nbpg}';
        return ['odd'=>['C'=>['content'=>$words,'font-size'=>7.5,'color'=>'#6b6e72'],'line'=>0]];
    }

    private function saleBalance(int $branch,int $id): ?array
    {
        $sale=$this->rows("SELECT o.*,p.name,p.id AS customer,c.decimals,
            EXISTS(SELECT 1 FROM matches m WHERE m.debit_doc=o.id AND m.account=o.account) AS matched
            FROM open_items o JOIN parties p ON o.account='customer:'||p.id AND p.branch_id=o.branch_id
            JOIN currencies c ON c.code=o.currency
            WHERE o.branch_id=? AND o.id=? AND o.kind='sale'",[$branch,$id])[0] ?? null;
        if (!$sale) { return null; }
        $sale['payable']=$sale['outstanding_minor']>0 && !$sale['matched'];
        $sale['amount']=Amounts::format((int)$sale['outstanding_minor'],(int)$sale['decimals']);
        $sale['balance']=Amounts::display((int)$sale['outstanding_minor'],(int)$sale['decimals']);
        $sale['posted_charge']=Amounts::display((int)$sale['original_minor'],(int)$sale['decimals']);
        // Customers pay on account, so the saved sale shows what the whole account owes rather than this one sale.
        $sale['owed']=(int)$this->rows('SELECT COALESCE(SUM(native_minor),0) AS n FROM ledger WHERE branch_id=? AND account=? AND currency=?',[$branch,$sale['account'],$sale['currency']])[0]['n'];
        $sale['owed_display']=Amounts::display(abs($sale['owed']),(int)$sale['decimals']);
        return $sale;
    }

    /** The branch's earliest entry day, or today when the books are empty. */
    private function firstDay(int $branch): string
    {
        return min($this->rows('SELECT MIN(day) AS d FROM ledger WHERE branch_id=?',[$branch])[0]['d'] ?? date('Y-m-d'),date('Y-m-d'));
    }

    private function rows(string $sql,array $args=[]): array
    {
        $threshold=(int)($_SERVER['ACCOUNTING_SLOW_QUERY_MS'] ?? getenv('ACCOUNTING_SLOW_QUERY_MS') ?: 0);
        $start=$threshold>0 ? hrtime(true) : 0;
        $q=$this->db->prepare($sql);
        $q->execute($args);
        $rows=$q->fetchAll(PDO::FETCH_ASSOC);
        if ($start && ($ms=(hrtime(true)-$start)/1000000)>=$threshold) {
            error_log(sprintf('Accounting slow read %.0f ms query=%s', $ms, substr(hash('sha256',$sql),0,12)));
        }
        return $rows;
    }
    private function identity(): array
    {
        return $this->rows('SELECT id,is_admin FROM users WHERE email=?',[$this->getUser()->getUserIdentifier()])[0] ?? throw $this->createAccessDeniedException();
    }
    /** The branch a short address means: the user's Sudan branch, else their first one. */
    private function homeBranch(array $u): int
    {
        $rows=$u['is_admin'] ? $this->rows('SELECT id,name FROM branches ORDER BY id')
            : $this->rows('SELECT b.id,b.name FROM branches b JOIN branch_staff s ON s.branch_id=b.id WHERE s.user_id=? ORDER BY b.id',[$u['id']]);
        foreach ($rows as $row) { if (strcasecmp(trim($row['name']),'Sudan')===0) { return (int)$row['id']; } }
        return (int)($rows[0]['id'] ?? 0);
    }
    /** Sends old /branches/N/office/... and /control bookmarks to the short addresses. */
    public function legacy(Request $r,int $branch=0,string $section=''): Response
    {
        $q=$r->query->all();
        $status=$r->isMethod('POST')?308:301;
        if ($section==='') { return $this->redirect($this->generateUrl('control',$q),$status); }
        if ($branch!==$this->homeBranch($this->identity())) { $q['branch']=$branch; }
        foreach (['doc','amend'] as $k) { if (isset($q[$k]) && !ctype_digit((string)(is_array($q[$k])?'':$q[$k]))) { unset($q[$k]); } }
        $route='office';
        $task=is_string($q['task'] ?? null)?$q['task']:'';
        if ($section==='post' && isset($q['amend'])) { $q+=['section'=>'edit','doc'=>$q['amend']]; unset($q['amend']); }
        elseif ($section==='post' && isset(Books::TYPES[$task]) && $task!=='profit_share_credit') { $route='task'; $q['task']=str_replace('_','-',$task); }
        elseif ($section==='post') { $q['section']='new'; unset($q['task']); }
        elseif ($section==='report' && isset($q['doc'])) { $q['section']='d'; }
        elseif ($section==='report') { $q['section']=($q['view'] ?? '')==='statement'?'statement':'ledger'; unset($q['view']); }
        else { $q['section']=['statements'=>'reports'][$section] ?? $section; }
        return $this->redirect($this->generateUrl($route,$q),$status);
    }
    private function csrf(Request $r): void
    {
        if (!$this->isCsrfTokenValid('staff',$r->request->get('_token'))) { throw new HttpException(419,'Form expired.'); }
    }
    private function field(array $f,string $key): string
    {
        $v=trim($f[$key] ?? '');
        if ($v==='' || strlen($v)>200) { throw new DomainException("Check $key."); }
        return $v;
    }
    public function overview(): Response
    {
        if (!$this->identity()['is_admin']) { throw $this->createAccessDeniedException(); }
        $rows=$this->rows("SELECT c.name AS company,b.id,b.name,c.reporting_currency AS currency,v.decimals,
            COALESCE(SUM(CASE WHEN l.account='sales' THEN -l.base_minor ELSE 0 END),0) AS sales,
            COALESCE(SUM(CASE WHEN l.account LIKE 'cash:%' THEN l.base_minor ELSE 0 END),0) AS cash,
            COALESCE(SUM(CASE WHEN l.account IN ('sales','service_cost','commission','expense','salary_expense','depreciation_expense','fx') THEN -l.base_minor ELSE 0 END),0) AS profit
            FROM branches b JOIN companies c ON c.id=b.company_id JOIN currencies v ON v.code=c.reporting_currency
            LEFT JOIN ledger l ON l.branch_id=b.id GROUP BY b.id ORDER BY c.name,b.name");
        $totals=[];
        foreach ($rows as &$row) {
            $currency=$row['currency'];
            foreach (['sales','cash','profit'] as $col) {
                $totals[$currency][$col]=($totals[$currency][$col] ?? 0)+$row[$col];
                $row[$col]=Amounts::display($row[$col],$row['decimals']);
            }
            $totals[$currency]['precision']=$row['decimals'];
        } unset($row);
        foreach ($totals as &$group) {
            foreach (['sales','cash','profit'] as $col) { $group[$col]=Amounts::display($group[$col],$group['precision']); }
        } unset($group);
        return $this->render('overview.html.twig',compact('rows','totals'));
    }

    private static function quickKinds(string $page,string $scope=''): array
    {
        return match($page) {
            'banks'=>['bank'], 'cash-safe'=>['safe'], 'services'=>['customer','supplier','service'],
            'staff-salaries'=>['employee'],
            'statement','accounts'=>match($scope) {
                'bank','safe','customer','supplier'=>[$scope],
                'cash'=>['bank','safe'],
                'assets','current-assets'=>['customer','supplier','bank','safe'],
                'non-current-assets'=>['asset'],
                'liabilities','current-liabilities'=>['customer','supplier','creditor','employee'],
                'non-current-liabilities'=>[],
                ''=>['customer','supplier','bank','safe','creditor','employee'],
                default=>[],
            },
            default=>[],
        };
    }

    public function control(Request $r): Response
    {
        $u=$this->identity();
        if (!$u['is_admin']) { throw $this->createAccessDeniedException(); }
        if ($r->isMethod('POST')) {
            $this->csrf($r);
            $f=$r->request->all();
            if (array_filter($f,'is_array')) { throw new HttpException(422,'Invalid form fields.'); }
            $quick=($f['action'] ?? '')==='quick-add';
            $quickRoute=''; $quickParams=[]; $newId=null;
            if ($quick) {
                $page=(string)($f['quick_page'] ?? '');
                $scope=(string)($f['quick_scope'] ?? '');
                $kind=(string)($f['kind'] ?? '');
                $branch=(int)($f['branch'] ?? 0);
                if (!in_array($kind,self::quickKinds($page,$scope),true) || !$this->rows('SELECT id FROM branches WHERE id=?',[$branch])) {
                    throw new HttpException(422,'Check the selected record.');
                }
                $f['action']=match($kind) {'bank','safe'=>'cash','service'=>'service category','asset'=>'fixed asset',default=>'party'};
                $quickRoute=$page==='statement'?'office':'work_area';
                $quickParams=['branch'=>$this->homeBranch($u)===$branch ? 0 : $branch,'section'=>$page];
                if ($page==='statement') {
                    if ($scope!=='') { $quickParams['list']=$scope; }
                    foreach (['from','to'] as $date) {
                        if (!empty($f[$date])) {
                            try { $quickParams[$date]=Books::date((string)$f[$date]); } catch (DomainException) {}
                        }
                    }
                } elseif ($page==='accounts' && in_array($scope,['assets','liabilities','current-assets','current-liabilities','non-current-assets'],true)) {
                    $quickParams['category']=match($scope) {'current-assets'=>'Current assets','current-liabilities'=>'Current liabilities','non-current-assets'=>'Non-current assets',default=>ucfirst($scope)};
                } elseif (in_array($page,['banks','cash-safe'],true) && in_array($f['quick_view'] ?? '',['deposit','withdrawal','statement'],true)) {
                    $quickParams['action']=$f['quick_view'];
                }
            }
            if (($f['action'] ?? '')==='rerate') {
                // Each re-posted document runs in its own transaction inside Corrections.
                try {
                    $result=(new Corrections($this->db,(int)($f['branch'] ?? 0),(int)$u['id']))->rerate((string)($f['currency'] ?? ''),(string)($f['from'] ?? ''),
                        (string)($f['to'] ?? ''),(string)($f['rate'] ?? ''),trim((string)($f['reason'] ?? '')),(string)($f['account'] ?? ''));
                    $this->addFlash('message',sprintf('Re-rated %d entries.',count($result['done'])));
                    foreach ($result['skipped'] as $id=>$why) { $this->addFlash('error',"D-$id: ".$this->language->label($why)); }
                } catch (DomainException $e) { $this->addFlash('error',$e->getMessage()); }
                return $this->redirectToRoute('control',['setup'=>'rerate']);
            }
            $this->db->exec('BEGIN IMMEDIATE');
            try {
                $detail=$this->setup($f,(int)$u['id']);
                if ($quick && $quickRoute==='office') { $newId=$this->db->lastInsertId(); }
                $this->db->prepare('INSERT INTO audit_events(user_id,action,detail) VALUES (?,?,?)')->execute([$u['id'],$f['action'],$detail]);
                $this->db->exec('COMMIT');
                $this->addFlash('message','Saved.');
            } catch (\Throwable $e) {
                $this->db->exec('ROLLBACK');
                if (!$e instanceof DomainException && !$e instanceof \PDOException) { throw $e; }
                $newId=null;
                $directoryError=true;
                $this->addFlash('error',$e instanceof DomainException?$e->getMessage():'Check the selected records and duplicate values.');
                if ($quick) { $this->addFlash('quick_input',array_intersect_key($f,array_flip(['name','currency','kind','detail']))); }
            }
            if ($quick) {
                if ($newId!==null) { $quickParams['account']=($f['action']==='cash'?'cash':$f['kind']).':'.$newId; }
                return $this->redirectToRoute($quickRoute,$quickParams);
            }
            $setup=(string)$r->query->get('setup','');
            if ($r->query->get('directory')==='1') {
                $params=['directory'=>1];
                foreach (['kind','q','currency','archived'] as $key) {
                    $value=(string)$r->query->get($key,'');
                    if ($value!=='') { $params[$key]=$value; }
                }
                if (in_array($f['action'] ?? '',['Edit account','Archive mistaken account'],true) && ($f['directory'] ?? '')==='party') {
                    if (!empty($directoryError)) { $params['edit']='party:'.(int)($f['record'] ?? 0); }
                    elseif (!empty($f['account_kind']) && ($f['confirm_type'] ?? '')==='1') { $params['kind']=$f['account_kind']; }
                }
                return $this->redirectToRoute('control',$params);
            }
            return $this->redirectToRoute('control',$setup!=='' ? ['setup'=>$setup,'branch'=>(int)($f['branch'] ?? 0),'kind'=>($f['kind'] ?? 'customer')] : []);
        }
        return $this->render('control.html.twig',[
            'branches'=>$this->rows('SELECT b.*,c.name AS company,c.reporting_currency FROM branches b JOIN companies c ON c.id=b.company_id ORDER BY c.name,b.name'),
            'fixedAssets'=>$this->rows('SELECT a.*,b.name AS branch FROM fixed_assets a JOIN branches b ON b.id=a.branch_id ORDER BY a.name'),
            'companies'=>$this->rows('SELECT * FROM companies ORDER BY name'),'currencies'=>$this->rows('SELECT * FROM currencies ORDER BY code'),
            'employees'=>$this->rows("SELECT p.*,b.name AS branch,l.user_id AS login_id FROM parties p JOIN branches b ON b.id=p.branch_id LEFT JOIN employee_logins l ON l.employee_id=p.id WHERE kind='employee'"),
            'leave'=>$this->rows('SELECT l.*,p.name FROM staff_leave l JOIN parties p ON p.id=l.employee_id ORDER BY l.id DESC LIMIT 100'),
            'users'=>$this->rows('SELECT id,name,email,is_admin FROM users ORDER BY name'),
            'accessAssignments'=>$this->rows('SELECT s.user_id,s.branch_id,s.role,p.permissions FROM branch_staff s LEFT JOIN staff_permissions p ON p.user_id=s.user_id AND p.branch_id=s.branch_id'),
            'permissionModules'=>StaffPermissions::MODULES,
            'parties'=>$this->rows("SELECT p.*,EXISTS(SELECT 1 FROM archived_parties ap WHERE ap.party_id=p.id) AS archived,EXISTS(SELECT 1 FROM ledger l WHERE l.branch_id=p.branch_id AND l.account IN (p.kind||':'||p.id,'advance:'||p.id)) AS has_activity,(SELECT GROUP_CONCAT(DISTINCT e.currency) FROM entries a JOIN entries e ON e.document_id=a.document_id WHERE a.account=p.kind||':'||p.id) AS entry_currencies,b.name AS branch,t.job_title,t.salary_minor,k.limit_minor,a.fee,c.decimals FROM parties p JOIN branches b ON b.id=p.branch_id JOIN currencies c ON c.code=p.currency LEFT JOIN employee_terms t ON t.employee_id=p.id LEFT JOIN credit_limits k ON k.party_id=p.id LEFT JOIN supplier_fees a ON a.party_id=p.id ORDER BY b.name,p.name"),
            'profiles'=>$this->rows('SELECT p.*,c.name FROM company_profiles p JOIN companies c ON c.id=p.company_id'),
            'obligations'=>$this->rows("SELECT d.id,d.reference,b.name FROM documents d JOIN branches b ON b.id=d.branch_id WHERE kind IN ('liability','loan') AND NOT EXISTS(SELECT 1 FROM documents x WHERE x.reversal_of=d.id)"),
            'banks'=>$this->rows("SELECT a.*,b.name AS branch,EXISTS(SELECT 1 FROM ledger l WHERE l.branch_id=a.branch_id AND l.account='cash:'||a.id) AS has_activity FROM cash_accounts a JOIN branches b ON b.id=a.branch_id"),
            'limits'=>$this->rows('SELECT c.name,c.reporting_currency,v.decimals,l.limit_minor FROM companies c JOIN currencies v ON v.code=c.reporting_currency LEFT JOIN approval_limits l ON l.company_id=c.id ORDER BY c.name'),
            'rates'=>$this->latestRates(),
            'sdgHistory'=>$this->rows("SELECT b.id AS workspace,r.effective,r.rate FROM branches b
                JOIN branches source ON source.company_id=b.company_id JOIN rates r ON r.branch_id=source.id
                WHERE r.currency='SDG' ORDER BY r.branch_id<>b.id,r.effective DESC"),
            'ownerReset'=>\App\Security\SensitiveAction::owner($this->getUser()->getUserIdentifier()),
        ]);
    }
    /**
     * Today's rate of each currency against its company's reporting currency, and every cross rate between them,
     * so an admin can see what 1 AED is worth in SDG when both are set against USD.
     */
    private function latestRates(): array
    {
        $out=[];
        foreach ($this->rows('SELECT c.name,c.reporting_currency AS base,r.currency,r.rate,r.effective FROM rates r JOIN branches b ON b.id=r.branch_id
            JOIN companies c ON c.id=b.company_id WHERE r.effective<=? ORDER BY c.name,r.effective',[date('Y-m-d')]) as $r) {
            $out[$r['name']]??=['base'=>$r['base'],'rates'=>[$r['base']=>['rate'=>'1','effective'=>'']]];
            $out[$r['name']]['rates'][$r['currency']]=['rate'=>$r['rate'],'effective'=>$r['effective']];
        }
        $show=fn(float $v):string=>rtrim(rtrim(number_format($v,$v>=1?4:6,'.',','),'0'),'.');
        foreach ($out as &$company) {
            ksort($company['rates']);
            $company['rates']=[$company['base']=>$company['rates'][$company['base']]]+$company['rates']; // reporting currency first
            foreach ($company['rates'] as $from=>$a) {
                foreach ($company['rates'] as $to=>$b) { $company['cross'][$from][$to]=$show((float)$b['rate']/(float)$a['rate']); }
            }
        }
        return $out;
    }
    /** Who did what and when: every save, edit, delete, import, approval and settings change, newest first. */
    public function activity(Request $r): Response
    {
        if (!$this->identity()['is_admin']) { throw $this->createAccessDeniedException(); }
        $q=$r->query;
        $from=(string)$q->get('from',''); $to=(string)$q->get('to',''); $search=trim((string)$q->get('search',''));
        // Filter tabs: each groups audit actions; Settings is every action not in another tab.
        $tabs=['saved'=>['post'],'edited'=>['Amend document'],'deleted'=>['Delete document'],'approvals'=>['approval requested','approve','discard entry'],'imports'=>['import','cancel import']];
        $kind=(string)$q->get('kind','');
        $listed=array_merge(...array_values($tabs));
        $only=$tabs[$kind] ?? ($kind==='settings' ? $listed : []);
        $match=$only ? ' AND a.action '.($kind==='settings' ? 'NOT ' : '').'IN ('.implode(',',array_fill(0,count($only),'?')).')' : '';
        foreach ([$from,$to] as $day) { if ($day!=='' && !preg_match('/^\d{4}-\d{2}-\d{2}$/D',$day)) { throw $this->createNotFoundException(); } }
        $events=$this->rows("SELECT a.*,u.name FROM audit_events a JOIN users u ON u.id=a.user_id
            WHERE (CAST(? AS INTEGER)=0 OR a.user_id=?) AND (?='' OR substr(a.created_at,1,10)>=?) AND (?='' OR substr(a.created_at,1,10)<=?)
            AND (?='' OR a.action LIKE '%'||?||'%' OR a.detail LIKE '%'||?||'%') AND (CAST(? AS INTEGER)=0 OR a.id<CAST(? AS INTEGER))$match ORDER BY a.id DESC LIMIT 201",
            [$q->getInt('user'),$q->getInt('user'),$from,$from,$to,$to,$search,$search,$search,$q->getInt('before'),$q->getInt('before'),...$only]);
        $more=count($events)>200;
        $events=array_slice($events,0,200);
        // The first D-number in an event links to that document in its branch.
        $ids=[];
        foreach ($events as &$e) { $e['doc']=preg_match('/\bD-(\d+)/',$e['detail'],$m) ? (int)$m[1] : 0; $ids[]=$e['doc']; } unset($e);
        $branches=array_column($this->rows('SELECT id,branch_id FROM documents WHERE id IN ('.implode(',',array_map('intval',$ids ?: [0])).')'),'branch_id','id');
        // Saved entries show the task name, the customer or supplier and the amount instead of "D-12 supplier_payment".
        $docIds=implode(',',array_map('intval',$ids ?: [0]));
        $docs=array_column($this->rows("SELECT id,reference,details FROM documents WHERE id IN ($docIds)"),null,'id');
        $names=array_column($this->rows("SELECT e.document_id,MIN(p.name) AS name FROM entries e JOIN parties p ON e.account=p.kind||':'||p.id WHERE e.document_id IN ($docIds) GROUP BY 1"),'name','document_id');
        foreach ($events as &$e) {
            $e['branch']=$branches[$e['doc']] ?? null;
            $e['tab']=array_key_first(array_filter($tabs,fn($list)=>in_array($e['action'],$list,true))) ?? 'settings';
            if ($e['action']==='post' && preg_match('/^D-\d+ (\w+)$/',$e['detail'],$m) && isset(Books::TYPES[$m[1]]) && isset($docs[$e['doc']])) {
                $meta=json_decode($docs[$e['doc']]['details'],true) ?: [];
                $e['type']=Books::TYPES[$m[1]];
                $e['detail']=implode(' · ',array_filter([$names[$e['doc']] ?? '',trim($this->tidy((string)($meta['amount'] ?? '')).' '.($meta['source'] ?? '')),$docs[$e['doc']]['reference']]));
            }
        } unset($e);
        return $this->render('activity.html.twig',['events'=>$events,'more'=>$more,'users'=>$this->rows('SELECT id,name FROM users ORDER BY name')]);
    }
    /** An amount as typed on a form, shown with thousands separators when it parses. */
    private function tidy(string $amount): string
    {
        try { return Amounts::display(Amounts::parse($amount,2),2); } catch (DomainException) { return $amount; }
    }
    /** Moving from the old system: check uploaded CSV files, then import or cancel them, cancel a past import, or download data and templates. */
    public function migration(Request $r): Response
    {
        $u=$this->identity();
        if (!$u['is_admin']) { throw $this->createAccessDeniedException(); }
        $branches=$this->rows('SELECT b.id,b.name,c.name AS company FROM branches b JOIN companies c ON c.id=b.company_id ORDER BY c.name,b.name');
        $branch=(int)($r->request->get('branch') ?? $r->query->get('branch') ?? ($branches[0]['id'] ?? 0));
        if (!in_array($branch,array_map('intval',array_column($branches,'id')),true)) { throw $this->createNotFoundException(); }
        $m=new Migration($this->db,$branch,(int)$u['id']);
        $sheet=(string)$r->query->get('download','');
        if (in_array($sheet,['accounts','transactions'],true)) {
            $template=$r->query->getBoolean('template');
            return new Response($template ? Migration::template($sheet) : $m->export($sheet),200,
                ['Content-Type'=>'text/csv; charset=utf-8','Content-Disposition'=>'attachment; filename="'.$sheet.($template?'-template':'').'.csv"']);
        }
        // A checked upload waits here until Import or Cancel, so the same bytes that were checked are the ones saved.
        $stage=new ImportStage($this->getParameter('kernel.project_dir').'/storage/app/private/imports');
        $result=null; $token='';
        if ($r->isMethod('POST')) {
            $this->csrf($r);
            $mode=(string)$r->request->get('mode','');
            $token=(string)$r->request->get('token','');
            if ($token!=='' && !preg_match('/^[a-f0-9]{32}$/D',$token)) { throw new HttpException(422,'Invalid upload.'); }
            try {
                if ($mode==='undo') {
                    $m->undo($r->request->getInt('batch'));
                    $this->addFlash('message','Import cancelled. Its entries were reversed.');
                    return $this->redirectToRoute('migration',['branch'=>$branch]);
                }
                if ($mode==='cancel') {
                    if ($token!=='') { $stage->consume($token,$branch,(int)$u['id'],static fn()=>['ok'=>true]); }
                    $this->addFlash('message','Import cancelled. Nothing was saved.');
                    return $this->redirectToRoute('migration',['branch'=>$branch]);
                }
                if ($mode==='check') {
                    $files=[]; $total=0; $normalizedTotal=0;
                    $uploads=$r->files->all('files');
                    if (count($uploads)>20) { throw new DomainException('Upload at most 20 CSV or PDF files and 20 MB total.'); }
                    foreach ($uploads as $file) {
                        if (!$file instanceof \Symfony\Component\HttpFoundation\File\UploadedFile || !$file->isValid() || $file->getSize()>10000000) { throw new DomainException('Upload CSV or PDF files of up to 10 MB each.'); }
                        $total+=$file->getSize();
                        if ($total>20000000) { throw new DomainException('Upload at most 20 CSV or PDF files and 20 MB total.'); }
                        $content=file_get_contents($file->getPathname());
                        if ($content===false) { throw new DomainException('The checked files could not be saved. Try again.'); }
                        $name=$file->getClientOriginalName();
                        $extension=strtolower(pathinfo($name,PATHINFO_EXTENSION));
                        if ($extension==='pdf') {
                            if (!str_starts_with($content,'%PDF-')) { throw new DomainException('Unsupported or unreadable legacy PDF statement. Export a CSV or check the original PDF.'); }
                            $content=LegacyStatementPdf::convert($file->getPathname());
                        } elseif ($extension!=='csv' || str_starts_with($content,'%PDF-')) {
                            throw new DomainException('Choose one or more CSV or PDF files.');
                        }
                        $content=Migration::csvEncoding($content);
                        $normalizedTotal+=strlen($content);
                        if ($normalizedTotal>20000000) { throw new DomainException('Upload at most 20 CSV or PDF files and 20 MB total.'); }
                        $files[]=[$name,$content];
                    }
                    if (!$files) { throw new DomainException('Choose one or more CSV or PDF files.'); }
                    $kind=(string)$r->request->get('kind','customer'); $what=(string)$r->request->get('what','history');
                    $target=$r->request->getInt('target');
                    if ($what==='revision' && ($kind!=='supplier' || $target!==0)) {
                        throw new DomainException('Choose Supplier and leave the bank destination empty.');
                    }
                    $result=$what==='revision' ? $m->reviseSupplier($files) : $m->load($files,false,$kind,$what,$target);
                    $token='';
                    if ($result['ok'] && ($what!=='revision' || $result['results'])) {
                        $token=$stage->save($files,$branch,(int)$u['id'],$kind,$what,$target,$result['digest'] ?? null);
                    }
                } elseif ($mode==='import' || $mode==='revise') {
                    $result=$stage->consume($token,$branch,(int)$u['id'],static function($saved) use ($m,$mode,$r) {
                        if ($saved['what']==='revision' || $mode==='revise') {
                            if ($mode!=='revise' || $saved['what']!=='revision' || empty($saved['digest']) || !$r->request->getBoolean('reviewed')) {
                                throw new DomainException('Review and confirm the supplier changes first.');
                            }
                            return $m->reviseSupplier($saved['files'],$saved['digest']);
                        }
                        return $m->load($saved['files'],true,$saved['kind'],$saved['what'],$saved['target'] ?? 0);
                    });
                    if ($result['ok']) {
                        $this->addFlash('message',$mode==='revise'?'Supplier history updated. Backup and closing balance verified.':'Import saved.');
                        return $this->redirectToRoute('migration',['branch'=>$branch]);
                    }
                } else {
                    throw new HttpException(422,'Choose an import action.');
                }
            } catch (DomainException $e) {
                $this->addFlash('error',$e->getMessage());
                return $this->redirectToRoute('migration',['branch'=>$branch]);
            }
        }
        return $this->render('migration.html.twig',['branches'=>$branches,'branch'=>$branch,'result'=>$result,'token'=>$token,
            'cashAccounts'=>$this->rows('SELECT id,name,kind,currency FROM cash_accounts WHERE branch_id=? ORDER BY kind,name',[$branch]),
            'imports'=>$this->rows('SELECT i.*,u.name AS user,json_array_length(i.documents) AS count FROM imports i JOIN users u ON u.id=i.user_id WHERE i.branch_id=? ORDER BY i.id DESC LIMIT 50',[$branch])]);
    }
    /** Why a sales staff save must wait for an administrator: Edit, Delete, Overdraws bank or safe, or Above limit. Empty when it can save now or will fail its own checks. */
    private function approvalReason(Books $books,int $branch,array $f,string $mode): string
    {
        if (isset($f['amend'])) { return trim($f['reason'] ?? '')==='' ? '' : ($mode==='void' ? 'Delete' : 'Edit'); }
        if (($f['kind'] ?? '')==='reverse' && trim($f['note'] ?? '')==='') { return ''; }
        try { $lines=$books->transact($f,true)['lines']; } catch (DomainException) { return ''; }
        if (!$lines) { return ''; }
        if (($f['kind'] ?? '')==='reverse') { return 'Delete'; }
        if ($books->overdraws($lines,$f['day'] ?? '')) { return 'Overdraws bank or safe'; }
        $limit=(int)($this->rows('SELECT l.limit_minor FROM approval_limits l JOIN branches b ON b.company_id=l.company_id WHERE b.id=?',[$branch])[0]['limit_minor'] ?? 0);
        // The largest line is the entry's size: a sale's price, a payment's amount.
        return $limit && max(array_map(fn($l)=>abs((int)$l['base']),$lines))>$limit ? 'Above limit' : '';
    }
    /** Saves a waiting request as the staff member who entered it, and records the administrator who approved it. */
    private function approve(int $branch,int $id,int $admin): void
    {
        $this->db->exec('BEGIN IMMEDIATE');
        try {
            $req=$this->rows("SELECT * FROM requests WHERE branch_id=? AND id=? AND state='pending'",[$branch,$id])[0] ?? throw $this->createNotFoundException();
            $p=json_decode($req['payload'],true,512,JSON_THROW_ON_ERROR);
            $by=(int)$req['requested_by'];
            if (isset($p['amend'])) {
                $doc=(new Corrections($this->db,$branch,$by))->saveWithinTransaction((int)$p['amend'],$p,($p['mode'] ?? '')==='void');
            } else {
                unset($p['mode'],$p['why']);
                $doc=(new Books($this->db,$branch,$by))->transactWithinTransaction($p)['id'];
            }
            $this->db->prepare("UPDATE requests SET state='posted',decision_by=?,document_id=? WHERE id=?")->execute([$admin,$doc,$id]);
            $this->db->prepare("INSERT INTO audit_events(user_id,action,detail) VALUES (?,'approve',?)")->execute([$admin,"Request $id · D-$doc"]);
            $this->db->exec('COMMIT');
            $this->addFlash('message','Approved and saved.');
        } catch (\Throwable $e) {
            $this->db->exec('ROLLBACK');
            if (!$e instanceof DomainException) { throw $e; }
            $this->addFlash('error',$e->getMessage());
        }
    }
    private function protectResetOwner(int $actor,int $target): void
    {
        if ($actor!==$target && \App\Security\SensitiveAction::owner((string)($this->rows('SELECT email FROM users WHERE id=?',[$target])[0]['email'] ?? ''))) {
            throw new DomainException('Only the owner can change this account.');
        }
    }
    private function setup(array $f,int $actor): string
    {
        $act=$this->field($f,'action');
        $name=trim($f['name'] ?? '');
        $branch=(int)($f['branch'] ?? 0);
        $currency=$f['currency'] ?? '';
        $note=trim($f['detail'] ?? '');
        if (strlen($note)>500) { throw new DomainException('Use a shorter description.'); }
        $run=function(string $sql,array $args):void {
            $q=$this->db->prepare($sql); $q->execute($args);
            if (!$q->rowCount()) { throw new DomainException('Check the selected record.'); }
        };
        switch ($act) {
        case 'Edit account':
        case 'Delete unused account':
        case 'Archive mistaken account':
            $bank=($f['directory'] ?? '')==='bank';
            $table=$bank?'cash_accounts':'parties';
            $id=(int)($f['record'] ?? 0);
            $old=$this->rows("SELECT * FROM $table WHERE id=?",[$id])[0] ?? throw new DomainException('Check the selected record.');
            $reason=$this->field($f,'reason');
            $key=($bank?'cash':$old['kind']).':'.$id;
            if (!$bank && $this->rows('SELECT 1 FROM archived_parties WHERE party_id=?',[$id])) { throw new DomainException('This account is archived.'); }
            if ($act==='Archive mistaken account') {
                if ($bank || ($f['confirm_archive'] ?? '')!=='1') { throw new DomainException('Confirm removal of the mistaken account.'); }
                return json_encode((new AccountTypeCorrection($this->db,$actor))->change($old,$old['kind'],$old['name'],$old['detail'],$reason,true),JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
            }
            if ($act==='Edit account') {
                $new=$this->field($f,'name');
                $type=$f['account_kind'] ?? $old['kind'];
                $newCurrency=$f['account_currency'] ?? $old['currency'];
                if ($newCurrency!==$old['currency']) {
                    if (!$this->rows('SELECT code FROM currencies WHERE code=?',[$newCurrency])) { throw new DomainException('Check the selected record.'); }
                    if ($type!==$old['kind'] || $this->rows('SELECT 1 FROM ledger WHERE branch_id=? AND account IN (?,?) LIMIT 1',[$old['branch_id'],$key,$bank?$key:'advance:'.$id])
                        || $this->rows('SELECT 1 FROM statement_checks WHERE branch_id=? AND account=?',[$old['branch_id'],$key])) {
                        throw new DomainException('Currency cannot be changed after recorded activity.');
                    }
                    if (!$bank) {
                        foreach (['credit_limits'=>'party_id','supplier_fees'=>'party_id','employee_terms'=>'employee_id','employee_logins'=>'employee_id','supplier_checks'=>'party_id'] as $t=>$c) {
                            if ($this->rows("SELECT 1 FROM $t WHERE $c=? LIMIT 1",[$id])) { throw new DomainException('Currency cannot be changed after recorded activity.'); }
                        }
                    }
                    if ($this->rows("SELECT 1 FROM requests WHERE branch_id=? AND state='pending' LIMIT 1",[$old['branch_id']])) { throw new DomainException('Resolve unfinished entries before changing currency.'); }

                }
                if ($type!==$old['kind']) {
                    if ($bank || ($f['confirm_type'] ?? '')!=='1') { throw new DomainException('Confirm the account type correction.'); }
                    return json_encode((new AccountTypeCorrection($this->db,$actor))->change($old,$type,$new,$note,$reason),JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
                }
                if ($this->rows("SELECT id FROM $table WHERE branch_id=? AND kind=? AND name=? AND currency=? AND id<>?",[$old['branch_id'],$type,$new,$newCurrency,$id])) {
                    throw new DomainException('An account with this name, type and currency already exists.');
                }
                if ($bank) { $run('UPDATE cash_accounts SET name=?,currency=? WHERE id=?',[$new,$newCurrency,$id]); }
                else { $run('UPDATE parties SET name=?,detail=?,currency=? WHERE id=?',[$new,$note,$newCurrency,$id]); }
                return json_encode(['account'=>$key,'before'=>$old,'name'=>$new,'currency'=>$newCurrency,'detail'=>$bank?'':$note,'reason'=>$reason],JSON_UNESCAPED_UNICODE);
            }
            $keys=[$key,$old['kind']==='employee'?'advance:'.$id:$key];
            if ($this->rows('SELECT 1 FROM ledger WHERE branch_id=? AND account IN (?,?) LIMIT 1',[$old['branch_id'],...$keys])
                || $this->rows('SELECT 1 FROM statement_checks WHERE branch_id=? AND account IN (?,?) LIMIT 1',[$old['branch_id'],...$keys])) {
                throw new DomainException('This account has recorded activity.');
            }
            $fields=$bank?['cash','destination']:[$old['kind']];
            foreach ($this->rows("SELECT payload FROM requests WHERE branch_id=? AND state='pending'",[$old['branch_id']]) as $request) {
                $draft=json_decode($request['payload'],true);
                foreach ($fields as $field) { if ((int)($draft[$field] ?? 0)===$id) { throw new DomainException('This account has recorded activity.'); } }
            }
            if ($bank && $this->rows("SELECT 1 FROM sqlite_master WHERE type='table' AND name='imported_bank_details'")) {
                $old['import']=$this->rows('SELECT * FROM imported_bank_details WHERE cash_id=?',[$id]);
                $this->db->prepare('DELETE FROM imported_bank_details WHERE cash_id=?')->execute([$id]);
            }
            if (!$bank) {
                $this->db->prepare('DELETE FROM credit_limits WHERE party_id=?')->execute([$id]);
                $this->db->prepare('DELETE FROM supplier_fees WHERE party_id=?')->execute([$id]);
                $this->db->prepare('DELETE FROM employee_terms WHERE employee_id=?')->execute([$id]);
            }
            $run("DELETE FROM $table WHERE id=?",[$id]);
            return json_encode(['account'=>$key,'removed'=>$old,'reason'=>$reason],JSON_UNESCAPED_UNICODE);
        case 'company profile':
            $registration=trim($f['registration'] ?? '');
            if (strlen($registration)>200) { throw new DomainException('Check registration.'); }
            $payment=trim(str_replace("\r",'',$f['payment'] ?? ''));
            if (strlen($payment)>600) { throw new DomainException('Check payment details.'); }
            $extra = isset($f['statement_payment']) ? trim(str_replace("\r", '', $f['statement_payment'])) : null;
            if (strlen($extra ?? '') > 600) { throw new DomainException('Check payment details.'); }
            $run('INSERT INTO company_profiles(company_id,address,contact,registration,payment) VALUES (?,?,?,?,?) ON CONFLICT(company_id) DO UPDATE SET address=excluded.address,contact=excluded.contact,registration=excluded.registration,payment=excluded.payment',
                [$f['company'],$this->field($f,'address'),$this->field($f,'contact'),$registration,$payment]);
            if ($extra !== null) {
                $run('UPDATE company_profiles SET statement_payment=? WHERE company_id=?', [$extra,$f['company']]);
            }
            break;
        case 'numbering':
            $prefix=strtoupper($this->field($f,'prefix'));
            $next=filter_var($f['next'] ?? '',FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>999999999]]);
            if (!$next || !preg_match('/^[A-Z][A-Z0-9]{1,10}$/D',$prefix)) { throw new DomainException('Use a unique 2–11 character prefix and positive sequence.'); }
            $existing=$this->rows('SELECT MAX(CAST(substr(label,length(?)+2) AS INTEGER)) AS used FROM document_numbers WHERE substr(label,1,length(?)+1)=?||\'-\'',[$prefix,$prefix,$prefix])[0]['used'];
            if ($existing!==null && $next<=$existing) { throw new DomainException('Choose a sequence above the last issued number.'); }
            $run('INSERT INTO numbering VALUES (?,?,?) ON CONFLICT(branch_id) DO UPDATE SET prefix=excluded.prefix,next_number=excluded.next_number',[$branch,$prefix,$next]); break;
        case 'approval limit':
            $company=$this->rows('SELECT c.id,v.decimals FROM companies c JOIN currencies v ON v.code=c.reporting_currency WHERE c.id=?',[$f['company'] ?? 0])[0] ?? throw new DomainException('Check the selected record.');
            $amount=trim($f['amount'] ?? '');
            $run('INSERT INTO approval_limits VALUES (?,?) ON CONFLICT(company_id) DO UPDATE SET limit_minor=excluded.limit_minor',
                [$company['id'],$amount==='' || $amount==='0' ? 0 : Amounts::parse($amount,(int)$company['decimals'])]); break;
        case 'company name':
            $run('UPDATE companies SET name=? WHERE id=?',[$this->field($f,'name'),$f['company']]); break;
        case 'branch name':
            $run('UPDATE branches SET name=? WHERE id=?',[$this->field($f,'name'),$branch]); break;
        case 'service category':
            $run('INSERT INTO service_categories(name) VALUES (?)',[$this->field($f,'name')]); break;
        case 'credit limit':
        case 'supplier limit':
        case 'salary terms':
            $type=match($act) {'credit limit'=>'customer','supplier limit'=>'supplier',default=>'employee'};
            if (!in_array($type,['employee','customer','supplier'],true)) { throw new DomainException('Invalid account type.'); }
            $account=$this->rows('SELECT p.id,c.decimals FROM parties p JOIN currencies c ON c.code=p.currency WHERE p.id=? AND p.kind=? AND p.id NOT IN (SELECT party_id FROM archived_parties)',[$f['party'],$type])[0] ?? throw new DomainException('Choose an eligible account.');
            $minor=Amounts::parse($this->field($f,'amount'),$account['decimals']);
            if ($type==='employee') {
                $run('INSERT INTO employee_terms VALUES (?,?,?) ON CONFLICT(employee_id) DO UPDATE SET job_title=excluded.job_title,salary_minor=excluded.salary_minor',[$account['id'],$this->field($f,'title'),$minor]);
            } else {
                $run('INSERT INTO credit_limits VALUES (?,?) ON CONFLICT(party_id) DO UPDATE SET limit_minor=excluded.limit_minor',[$account['id'],$minor]);
            } break;
        case 'supplier fee':
            // The service fee an outside supplier adds to the system price: an amount in its currency or a percentage. Empty or zero removes it.
            $account=$this->rows("SELECT p.id,c.decimals FROM parties p JOIN currencies c ON c.code=p.currency WHERE p.id=? AND p.kind='supplier'",[$f['party'] ?? 0])[0] ?? throw new DomainException('Choose an eligible account.');
            $fee=str_replace('٪','%',Amounts::clean((string)($f['amount'] ?? '')));
            $percent=str_ends_with($fee,'%');
            $minor=$fee==='' ? 0 : ($percent ? Amounts::parse(substr($fee,0,-1),4) : Amounts::parse($fee,(int)$account['decimals']));
            if (!$minor) { $this->db->prepare('DELETE FROM supplier_fees WHERE party_id=?')->execute([$account['id']]); break; }
            $fee=$percent ? rtrim(rtrim(Amounts::format($minor,4),'0'),'.').'%' : Amounts::format($minor,(int)$account['decimals']);
            $run('INSERT INTO supplier_fees VALUES (?,?) ON CONFLICT(party_id) DO UPDATE SET fee=excluded.fee',[$account['id'],$fee]); break;
        case 'installment':
            $row=$this->rows("SELECT o.original_minor,c.decimals FROM open_items o JOIN currencies c ON c.code=o.currency WHERE id=? AND kind IN ('liability','loan')",[$f['document']])[0] ?? throw new DomainException('Choose an active obligation.');
            $minor=Amounts::parse($this->field($f,'amount'),$row['decimals']);
            $planned=$this->rows('SELECT COALESCE(SUM(amount_minor),0) AS planned FROM schedules WHERE document_id=?',[$f['document']])[0]['planned'];
            if ($minor+$planned>abs($row['original_minor'])) { throw new DomainException('Installments exceed original obligation.'); }
            $run('INSERT INTO schedules(document_id,due,amount_minor) VALUES (?,?,?)',[$f['document'],Books::date($this->field($f,'day')),$minor]); break;
        case 'company':
            $run('INSERT INTO companies(name,reporting_currency) VALUES (?,?)',[$this->field($f,'name'),$currency]); break;
        case 'branch':
            $run('INSERT INTO branches(company_id,name) VALUES (?,?)',[$this->field($f,'company'),$this->field($f,'name')]); break;
        case 'currency':
            if (!preg_match('/^[0-6]$/D',$f['precision'] ?? '')) { throw new DomainException('Use 0 to 6 decimal places.'); }
            $code=strtoupper($this->field($f,'code'));
            $run('INSERT INTO currencies VALUES (?,?)',[$code,$f['precision']]);
            if (trim($f['initial_rate'] ?? '')!=='') {
                $this->setup(['action'=>'rate','currency'=>$code,'branch'=>$branch,'rate'=>$f['initial_rate'],'day'=>date('Y-m-d')],$actor);
            }
            break;
        case 'rate':
            $company=$this->rows('SELECT c.reporting_currency FROM branches b JOIN companies c ON c.id=b.company_id WHERE b.id=?',[$branch])[0] ?? throw new DomainException('Check the selected record.');
            if ($currency===$company['reporting_currency']) { throw new DomainException('The reporting currency always uses a rate of 1. Choose a foreign currency.'); }
            $rate=Amounts::parse($this->field($f,'rate'),6);
            if (!$rate || $rate>1000000000000) { throw new DomainException('Rate must be positive and at most one million.'); }
            $day=Books::date($this->field($f,'day'));
            $stored=Amounts::clean($f['rate']);
            $basis=$f['rate_basis'] ?? 'base';
            if ($basis==='SDG') {
                if ($currency==='SDG' || $company['reporting_currency']==='SDG') { throw new DomainException('Choose a different currency for the SDG rate.'); }
                $anchor=(new Books($this->db,$branch,$actor))->displayRate('SDG',$day);
                if ($anchor['effective']>$day) { throw new DomainException('Set an SDG rate on or before the selected date first.'); }
                // SDG per reporting unit divided by SDG per chosen unit, rounded once to six places.
                $converted=Amounts::ratio(Amounts::parse($anchor['rate'],6),1000000,$rate);
                if (!$converted || $converted>1000000000000) { throw new DomainException('Rate must be positive and at most one million.'); }
                $stored=rtrim(rtrim(Amounts::format($converted,6),'0'),'.');
                $f['sdg_rate']=$anchor['rate'];
                $f['stored_rate']=$stored;
            } elseif ($basis!=='base') { throw new DomainException('Check the selected record.'); }
            // Saving a rate on a date that already has one corrects it.
            $run('INSERT OR REPLACE INTO rates VALUES (?,?,?,?)',[$branch,$currency,$day,$stored]); break;
        case 'cash':
            if ($this->rows('SELECT id FROM cash_accounts WHERE branch_id=? AND kind=? AND name=? AND currency=?',[$branch,$f['kind'],$this->field($f,'name'),$currency])) {
                throw new DomainException('An account with this name, type and currency already exists.');
            }
            $run('INSERT INTO cash_accounts(company_id,branch_id,name,kind,currency) SELECT company_id,id,?,?,? FROM branches WHERE id=?',
                [$this->field($f,'name'),$f['kind'],$currency,$branch]); break;
        case 'fixed asset':
            $run('INSERT INTO fixed_assets(branch_id,name) VALUES (?,?)',[$branch,$this->field($f,'name')]); break;
        case 'account maturity':
            $key=$this->field($f,'account');
            if (!Classification::eligible($key)) { throw new DomainException('Choose an eligible account, reporting date and classification reason.'); }
            [$kind,$id]=explode(':',$key,2);
            $record=$kind==='cash'
                ? $this->rows('SELECT currency FROM cash_accounts WHERE branch_id=? AND id=?',[$branch,$id])
                : $this->rows('SELECT currency FROM parties WHERE branch_id=? AND id=? AND kind=?',[$branch,$id,$kind==='advance'?'employee':$kind]);
            if (!$record) { throw new DomainException('Check the selected record.'); }
            (new Classification($this->db))->review($branch,$actor,$key,$record[0]['currency'],$this->field($f,'day'),$this->field($f,'amount'),$this->field($f,'reason'));
            return json_encode(['account'=>$key,'day'=>$f['day'],'noncurrent'=>$f['amount'],'reason'=>$f['reason']],JSON_UNESCAPED_UNICODE);
        case 'party':
            if ($this->rows('SELECT id FROM parties WHERE branch_id=? AND kind=? AND name=? AND currency=?',[$branch,$f['kind'],$this->field($f,'name'),$currency])) {
                throw new DomainException('An account with this name, type and currency already exists.');
            }
            $run('INSERT INTO parties(branch_id,kind,name,currency,detail) VALUES (?,?,?,?,?)',[$branch,$f['kind'],$this->field($f,'name'),$currency,$note]); break;
        case 'user':
            $email=$this->field($f,'email');
            $password=$f['password'] ?? '';
            if (!filter_var($email,FILTER_VALIDATE_EMAIL) || strlen($password)<12 || strlen($password)>72 || str_contains($password,"\0")) { throw new DomainException('Check the email and enter a 12 to 72 byte password.'); }
            $run('INSERT INTO users(name,email,password,created_at,updated_at) VALUES (?,?,?,CURRENT_TIMESTAMP,CURRENT_TIMESTAMP)',
                [$this->field($f,'name'),$email,password_hash($password,PASSWORD_BCRYPT)]);
            $f['user']=$this->db->lastInsertId();
            if (!empty($f['employee_id'])) {
                $employee=$this->rows("SELECT id FROM parties WHERE id=? AND branch_id=? AND kind='employee'",[$f['employee_id'],$branch])[0] ?? throw new DomainException('Choose an employee in this workspace.');
                $employeeId=$employee['id'];
            } else {
                $salaryCurrency=($f['salary_currency'] ?? '') ?: ($this->rows('SELECT c.reporting_currency FROM branches b JOIN companies c ON c.id=b.company_id WHERE b.id=?',[$branch])[0]['reporting_currency'] ?? '');
                $existing=$this->rows("SELECT id FROM parties WHERE branch_id=? AND kind='employee' AND name=? AND currency=?",[$branch,$name,$salaryCurrency]);
                if ($existing) { throw new DomainException('Select the existing employee profile for this login.'); }
                $run("INSERT INTO parties(branch_id,kind,name,currency) VALUES (?,'employee',?,?)",[$branch,$name,$salaryCurrency]);
                $employeeId=$this->db->lastInsertId();
            }
            $run('INSERT INTO employee_logins(user_id,employee_id) VALUES (?,?)',[$f['user'],$employeeId]);
            // Grant the initial branch assignment in the same transaction.
        case 'access':
            $this->protectResetOwner($actor,(int)($f['user'] ?? 0));
            $role=$f['role'] ?? '';
            if (!in_array($role,['admin','cashier','viewer','revoke'],true)) { throw new DomainException('Choose a role.'); }
            $target=(int)($f['user'] ?? 0);
            if ($role!=='admin' && $target===$actor) { throw new DomainException('You cannot remove your own administrator access.'); }
            // Administrator is a company-wide flag; Sales and Viewer are branch roles.
            $this->db->prepare('UPDATE users SET is_admin=? WHERE id=?')->execute([$role==='admin'?1:0,$target]);
            if ($role==='admin') { break; }
            if ($role==='revoke') {
                $run('DELETE FROM branch_staff WHERE user_id=? AND branch_id=?',[$f['user'],$branch]);
            } else {
                $run('INSERT INTO branch_staff(user_id,company_id,branch_id,role) SELECT ?,company_id,id,? FROM branches WHERE id=?
                    ON CONFLICT(user_id,branch_id) DO UPDATE SET role=excluded.role',[$f['user'],$f['role'],$branch]);
                StaffPermissions::save($this->db,$target,$branch,$f);
            }
            break;
        case 'staff password':
            $this->protectResetOwner($actor,(int)($f['user'] ?? 0));
            $password=$f['password'] ?? '';
            if (strlen($password)<12 || strlen($password)>72 || str_contains($password,"\0")) { throw new DomainException('Enter a 12 to 72 byte password.'); }
            $run('UPDATE users SET password=?,updated_at=CURRENT_TIMESTAMP WHERE id=?',[password_hash($password,PASSWORD_BCRYPT),(int)($f['user'] ?? 0)]);
            break;
        case 'leave':
            $start=Books::date($this->field($f,'start')); $end=Books::date($this->field($f,'end'));
            if ($end<$start) { throw new DomainException('End date precedes start date.'); }
            $run("INSERT INTO staff_leave(employee_id,starts,ends,reason) SELECT id,?,?,? FROM parties WHERE id=? AND kind='employee'",[$start,$end,$note,$f['employee']]); break;
        case 'leave decision':
            if (!in_array($f['state'],['approved','declined'],true)) { throw new DomainException('Invalid leave decision.'); }
            $run("UPDATE staff_leave SET state=? WHERE id=? AND state='pending'",[$f['state'],$f['leave_id']]); break;
        case 'close period':
            $date=Books::date($this->field($f,'day'));
            if ($date>date('Y-m-d')) { throw new DomainException('Choose today or an earlier date.'); }
            $run('INSERT INTO periods VALUES (?,?) ON CONFLICT(branch_id) DO UPDATE SET closed_through=excluded.closed_through WHERE excluded.closed_through>periods.closed_through',[$branch,$date]); break;
        case 'revalue':
            $ids=(new Books($this->db,$branch,$actor))->revalue($this->field($f,'day'));
            if (!$ids) { throw new DomainException('Foreign balances already match the rate on this date.'); }
            $f['documents']='D-'.implode(', D-',$ids); break;
        default: throw new DomainException('Unknown setup action.');
        }
        unset($f['password'],$f['_token'],$f['action']);
        return json_encode($f,JSON_THROW_ON_ERROR);
    }
    /** Same workspace access predicate as office(), including viewers. */
    private function permittedWorkspace(Request $r): array
    {
        $u=$this->identity(); $home=$this->homeBranch($u);
        $branch=$r->query->getInt('branch') ?: $home;
        $info=$this->rows("SELECT b.name,c.reporting_currency AS base,c.name AS company,
            CASE WHEN CAST(? AS INTEGER)=1 THEN 'admin' ELSE s.role END AS role FROM branches b JOIN companies c ON c.id=b.company_id
            LEFT JOIN branch_staff s ON s.branch_id=b.id AND s.user_id=? WHERE b.id=? AND (CAST(? AS INTEGER)=1 OR s.user_id IS NOT NULL)",
            [(int)$u['is_admin'],$u['id'],$branch,(int)$u['is_admin']])[0] ?? throw $this->createNotFoundException();
        $info['workspace_id']=$branch; $info['view']=$info['base'];
        $info['permissions']=StaffPermissions::read($this->db,(int)$u['id'],$branch,(bool)$u['is_admin']);
        return [$branch,$branch===$home?0:$branch,$info];
    }

    public function workspaceSearch(Request $r): Response
    {
        if (!$this->isCsrfTokenValid('staff',$r->request->get('_token'))) {
            return new JsonResponse(['error'=>'Form expired.'],419,['Cache-Control'=>'private, no-store']);
        }
        [$branch,$link,$info]=$this->permittedWorkspace($r);
        if (!StaffPermissions::allows($info['permissions'],'search')) { throw $this->createAccessDeniedException(); }
        $query=trim((string)$r->request->get('q',''));
        $results=(new WorkspaceReadModel($this->db))->search($branch,$query);
        $tr=[$this->language,'label']; $items=[];
        foreach ($results['accounts'] as $row) {
            $items[]=['group'=>'accounts','title'=>$row['name'],'detail'=>$tr(ucfirst($row['kind'])).' · '.$row['currency'],
                'url'=>$this->generateUrl('office',['branch'=>$link,'section'=>'statement','account'=>$row['account']])];
        }
        foreach ($results['documents'] as $row) {
            $label=$row['label'] ?: 'D-'.$row['id'];
            $detail=$tr(Books::TYPES[$row['kind']] ?? ucfirst(str_replace('_',' ',$row['kind']))).' · '.$row['day'];
            if ($row['voided']) { $detail.=' · '.$tr('Deleted'); }
            elseif ($row['reversal_of']) { $detail.=' · '.$tr('Reversal'); }
            $items[]=['group'=>'documents','title'=>$label.($row['reference']?' · '.$row['reference']:''),'detail'=>$detail,
                'url'=>$this->generateUrl('office',['branch'=>$link,'section'=>'d','doc'=>$row['id']])];
        }
        return new JsonResponse(['items'=>$items],200,['Cache-Control'=>'private, no-store']);
    }

    public function dailyReview(Request $r): Response
    {
        [$branch,$link,$info]=$this->permittedWorkspace($r);
        if (!StaffPermissions::allows($info['permissions'],'daily')) { throw $this->createAccessDeniedException(); }
        $today=date('Y-m-d');
        try {
            $day=Books::date($r->query->get('day') ?: $today);
            if ($day>$today) { throw new DomainException('Choose today or an earlier date.'); }
        } catch (DomainException $e) { throw new HttpException(422,$e->getMessage()); }
        $review=(new WorkspaceReadModel($this->db))->daily($branch,$day);
        foreach ($review['cash'] as &$row) {
            foreach (['opening','incoming','outgoing','closing'] as $key) { $row[$key]=Amounts::display($row[$key],(int)$row['decimals']); }
        } unset($row);
        foreach ($review['byCurrency'] as &$row) {
            foreach (['opening','incoming','outgoing','closing'] as $key) { $row[$key]=Amounts::display($row[$key],$row['decimals']); }
        } unset($row);
        return $this->render('daily_review.html.twig',['branch'=>$link]+compact('info','day','today','review'));
    }

    public function office(int $branch,string $section,Request $r): Response
    {
        $u=$this->identity();
        $home=$this->homeBranch($u);
        $branch=$branch ?: ($r->query->getInt('branch') ?: $home);
        $link=$branch===$home?0:$branch;
        // Short addresses carry the task or document in the path: /sale, /d/5, /edit/5, /statement.
        $slug=$section; $doc=(string)$r->attributes->get('doc','');
        $section=['new'=>'post','edit'=>'post','d'=>'report','ledger'=>'report','statement'=>'report','accounts'=>'report','reports'=>'statements'][$slug] ?? $slug;
        if ($r->attributes->get('_route')!=='work_area') { $r->attributes->set('section',$section); }
        if ($r->attributes->has('task')) { $r->query->set('task',str_replace('-','_',$r->attributes->get('task'))); }
        if ($section==='post' && $r->query->get('task')==='profit_share_credit') { throw $this->createNotFoundException(); }
        if ($slug==='edit') { $r->query->set('amend',$doc); } elseif ($doc!=='') { $r->query->set('doc',$doc); }
        if (in_array($slug,['statement','accounts'],true)) { $r->query->set('view','statement'); }
        $scope=$this->rows("SELECT b.name,c.reporting_currency AS base,c.name AS company,
            CASE WHEN CAST(? AS INTEGER)=1 THEN 'admin' ELSE s.role END AS role FROM branches b JOIN companies c ON c.id=b.company_id
            LEFT JOIN branch_staff s ON s.branch_id=b.id AND s.user_id=? WHERE b.id=? AND (CAST(? AS INTEGER)=1 OR s.user_id IS NOT NULL)",
            [(int)$u['is_admin'],$u['id'],$branch,(int)$u['is_admin']]);
        if (!$scope) { throw $this->createNotFoundException(); }
        $info=$scope[0];
        $info['workspace_id']=$branch;
        if ($u['is_admin']) { $info['role']='admin'; }
        $permissions=$info['permissions']=StaffPermissions::read($this->db,(int)$u['id'],$branch,(bool)$u['is_admin']);
        $can=fn(string $module)=>StaffPermissions::allows($permissions,$module);
        $canKind=fn(string $kind)=>StaffPermissions::operation($permissions,$kind);
        $docKind=fn(int $id)=>$this->rows('SELECT kind FROM documents WHERE branch_id=? AND id=?',[$branch,$id])[0]['kind'] ?? '';
        if ($section==='post') {
            $info['task_user']=(int)$u['id'];
            $info['task_codes']=array_values(array_filter(array_keys(Books::TYPES),fn($kind)=>
                $kind!=='profit_share_credit' && $canKind($kind) && ($u['is_admin'] || !in_array($kind,Books::ASSET_TYPES,true))));
        }
        if ($permissions!==null) {
            $allowed=match($section) {
                'dashboard'=>$can('dashboard'),
                'services'=>$can('sales') || $can('payments'),
                'banks','cash-safe'=>$can('treasury'),
                'staff-salaries'=>$can('staff'),
                'statements'=>$can('reports'),
                'export','workbook'=>$can('journal'),
                'report'=>$r->query->get('view')==='statement' ? $can('accounts') :
                    ($can('journal') || ($slug==='d' && $canKind($docKind($r->query->getInt('doc'))))),
                'post'=>$info['role']==='cashier',
                default=>false,
            };
            if (!$allowed) { throw $this->createAccessDeniedException(); }
            if ($section==='post') {
                $task=(string)$r->query->get('task','');
                if (($task!=='' && !$canKind($task)) || ($r->query->getInt('amend') && !$canKind($docKind($r->query->getInt('amend'))))) { throw $this->createAccessDeniedException(); }
                if ($r->isMethod('GET') && $task==='' && !$r->query->getInt('amend') && !$r->query->getInt('draft')) {
                    if (!$info['task_codes']) { throw $this->createAccessDeniedException(); }
                }
            }
        }
        $books=new Books($this->db,$branch,(int)$u['id']);
        $f=[]; $preview=null; $duplicate=false;
        $payment=null;
        if ($section==='post' && $r->query->get('task')==='receipt' && $r->query->has('sale')) {
            $payment=$this->saleBalance($branch,$r->query->getInt('sale'));
            if (!$payment) { throw $this->createNotFoundException(); }
            if ($r->isMethod('GET') && !$payment['payable']) {
                return $this->redirectToRoute('office',['branch'=>$link,'section'=>'d','doc'=>$payment['id']]);
            }
        }
        // Where Edit, Delete and Cancel return to: a path on this site, such as the statement the person came from.
        $back=(string)($r->request->get('back') ?? $r->query->get('back') ?? '');
        if (!preg_match('#^/(?!/)[A-Za-z0-9/_-]*(\?[^\s<>"\'\\\\]*)?$#D',$back)) { $back=''; }
        if ($section==='post' && ($info['role']==='viewer' || ($info['role']!=='admin' && in_array($r->query->get('task'),Books::ASSET_TYPES,true)))) { throw $this->createAccessDeniedException(); }
        if ($section==='post' && $r->isMethod('GET') && $r->query->getInt('amend')) {
            if ($info['role']==='viewer') { throw $this->createAccessDeniedException(); }
            try { $f=(new Corrections($this->db,$branch,(int)$u['id']))->form($r->query->getInt('amend')); }
            catch (DomainException $e) { throw $this->createNotFoundException(); }
            if ($info['role']!=='admin' && in_array($f['kind'],Books::ASSET_TYPES,true)) { throw $this->createAccessDeniedException(); }
            $f['back']=$back;
        }
        if ($section==='post' && $r->isMethod('GET') && $r->query->getInt('draft')) {
            $draft=$this->rows("SELECT payload FROM requests WHERE branch_id=? AND id=? AND state='pending'
                AND (requested_by=? OR CAST(? AS INTEGER)=1)",[$branch,$r->query->getInt('draft'),$u['id'],$u['is_admin']])[0] ?? throw $this->createNotFoundException();
            $f=json_decode($draft['payload'],true,512,JSON_THROW_ON_ERROR);
            if (!$canKind((string)($f['kind'] ?? (!empty($f['amend'])?$docKind((int)$f['amend']):''))) || (!empty($f['amend']) && !$canKind($docKind((int)$f['amend'])))) { throw $this->createAccessDeniedException(); }
        }
        // A statement's Record receipt or Pay supplier link opens the form with that account chosen, and Cancel returns to the statement.
        if ($section==='post' && $r->isMethod('GET') && !$f) {
            foreach (['customer','supplier','asset'] as $k) { if ($r->query->getInt($k)) { $f[$k]=(string)$r->query->getInt($k); } }
            $task=$r->query->get('task');
            if (in_array($task,['salary_payment','advance','recovery','payroll'],true) && $r->query->getInt('employee')) {
                $f['employee']=(string)$r->query->getInt('employee');
            }
            if ($task==='supplier_payment' && $canKind('repayment') && $r->query->getInt('creditor')) {
                $f['supplier']='creditor:'.$r->query->getInt('creditor');
            }
            $cashFields=$task==='transfer' ? ['cash','destination'] : (in_array($task,['receipt','supplier_payment','deposit','withdrawal','fee','asset_purchase'],true) ? ['cash'] : []);
            if (!in_array($task,Books::ADMIN_TYPES,true) || $info['role']==='admin') {
                foreach ($cashFields as $field) {
                    $id=$r->query->getInt($field);
                    if ($id && $this->rows('SELECT id FROM cash_accounts WHERE branch_id=? AND id=?',[$branch,$id])) { $f[$field]=(string)$id; }
                }
            }
            $from=(string)$r->query->get('from','');
            if (preg_match('/^(customer|supplier|creditor|employee):\d+$/D',$from)) { $f['from']=$from; }
            if ($back!=='') { $f['back']=$back; }
        }
        if ($r->isMethod('POST')) {
            if ($section!=='post' || $info['role']==='viewer') { throw $this->createAccessDeniedException(); }
            $this->csrf($r);
            $f=$r->request->all();
            if (($f['kind'] ?? '')==='profit_share_credit') { throw $this->createNotFoundException(); }
            if (array_filter($f,'is_array')) { throw new HttpException(422,'Invalid form fields.'); }
            if (!$u['is_admin'] && (in_array($f['kind'] ?? '',Books::ASSET_TYPES,true) || (!empty($f['amend']) && in_array(
                $this->rows('SELECT kind FROM documents WHERE branch_id=? AND id=?',[$branch,(int)$f['amend']])[0]['kind'] ?? '',Books::ASSET_TYPES,true)))) {
                throw $this->createAccessDeniedException();
            }
            $quote=$r->headers->get('X-Payment-Preview')==='1';
            if ($quote && ($payment || ($f['mode'] ?? '')!=='preview' || isset($f['amend']) || !in_array($f['kind'] ?? '',['supplier_payment','repayment'],true))) {
                throw new HttpException(422,'Invalid payment preview.');
            }
            if ($payment) {
                // The sale fixes the client and currency. Books rechecks the balance under its write lock.
                $f=array_intersect_key($f,array_flip(['request_key','cash','day','reference','amount','note']));
                $f+=['kind'=>'receipt','mode'=>'save','customer'=>(string)$payment['customer'],'related'=>(string)$payment['id']];
                if (!$this->rows('SELECT id FROM cash_accounts WHERE branch_id=? AND currency=? AND id=?',
                    [$branch,$payment['currency'],$f['cash'] ?? ''])) {
                    $f['cash']='';
                }
            }
            $mode=$f['mode'] ?? '';
            // Compare the payee's actual credit before committing a rounded or agreed-rate payment.
            if ($mode==='save' && in_array($f['kind'] ?? '',['supplier_payment','repayment'],true)
                && (!empty($f['round_payment']) || !empty($f['pair']))) {
                $mode=$f['mode']='preview';
            }
            if ($permissions!==null) {
                if ($mode==='discard') {
                    $draft=$this->rows('SELECT payload FROM requests WHERE branch_id=? AND id=? AND requested_by=?',[$branch,(int)($f['draft'] ?? 0),$u['id']])[0] ?? [];
                    $payload=json_decode($draft['payload'] ?? '{}',true);
                    if (!$canKind((string)($payload['kind'] ?? ''))) { throw $this->createAccessDeniedException(); }
                } elseif (!$canKind((string)($f['kind'] ?? (!empty($f['amend'])?$docKind((int)$f['amend']):''))) || (!empty($f['amend']) && !$canKind($docKind((int)$f['amend']))) ||
                    (($f['kind'] ?? '')==='reverse' && !$canKind($docKind((int)($f['related'] ?? 0))))) { throw $this->createAccessDeniedException(); }
            }
            if ($mode==='discard') {
                $q=$this->db->prepare("UPDATE requests SET state='discarded',decision_by=? WHERE branch_id=? AND id=? AND state='pending' AND (requested_by=? OR CAST(? AS INTEGER)=1)");
                $q->execute([$u['id'],$branch,(int)($f['draft'] ?? 0),$u['id'],(int)$u['is_admin']]);
                if ($q->rowCount()) {
                    $this->db->prepare("INSERT INTO audit_events(user_id,action,detail) VALUES (?,'discard entry',?)")->execute([$u['id'],'Request '.(int)$f['draft']]);
                    $this->addFlash('message','Unfinished entry discarded.');
                }
                return $this->redirectToRoute('office',['branch'=>$link,'section'=>'dashboard']);
            }
            if ($mode==='approve') {
                if (!$u['is_admin']) { throw $this->createAccessDeniedException(); }
                $this->approve($branch,(int)($f['draft'] ?? 0),(int)$u['id']);
                return $this->redirectToRoute('office',['branch'=>$link,'section'=>'dashboard']);
            }
            // Sales staff edits, deletes and entries above the approval limit wait on the dashboard for an administrator.
            if (!$u['is_admin'] && in_array($mode,['void','save','confirm'],true) && ($why=$this->approvalReason($books,$branch,$f,$mode))) {
                $f['request_key']=(string)($f['request_key'] ?? '') ?: (string)Uuid::v4();
                if (isset($f['amend']) && $this->rows("SELECT 1 FROM requests WHERE branch_id=? AND state='pending' AND json_extract(payload,'$.amend')=? AND request_key<>?",
                    [$branch,(string)$f['amend'],$f['request_key']])) {
                    $this->addFlash('error','A change to this entry is already waiting for approval.');
                } else {
                    unset($f['_token'],$f['back']);
                    $this->db->prepare("INSERT INTO requests(branch_id,requested_by,request_key,payload) VALUES (?,?,?,?)
                        ON CONFLICT(branch_id,request_key) DO UPDATE SET payload=excluded.payload WHERE requests.state='pending' AND requests.requested_by=excluded.requested_by")
                        ->execute([$branch,$u['id'],$f['request_key'],json_encode($f+['mode'=>$mode,'why'=>$why],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)]);
                    $this->db->prepare("INSERT INTO audit_events(user_id,action,detail) VALUES (?,'approval requested',?)")
                        ->execute([$u['id'],$why.' · '.(isset($f['amend']) ? 'D-'.(int)$f['amend'] : ($f['kind'] ?? '')).' · '.trim(($f['reason'] ?? '') ?: ($f['note'] ?? '') ?: ($f['reference'] ?? ''))]);
                    $this->addFlash('message','Sent to an administrator for approval.');
                }
                if ($back!=='') { return $this->redirect($r->getBasePath().$back); }
                return $this->redirectToRoute('office',['branch'=>$link,'section'=>'dashboard']);
            }
            // Check amounts and Edit details on an amendment use the normal preview below; Confirm posting saves the amendment.
            if (isset($f['amend']) && in_array($mode,['void','save','confirm'],true)) {
                if ($info['role']==='viewer') { throw $this->createAccessDeniedException(); }
                try {
                    $newId=(new Corrections($this->db,$branch,(int)$u['id']))->save((int)$f['amend'],$f,$mode==='void');
                    $this->addFlash('message',$mode==='void'?'Entry deleted.':'Correction recorded.');
                    // An edit replaces the document, so going back to the old document's page would show it as deleted.
                    $replaced=$mode!=='void' && preg_match('#^/d/'.(int)$f['amend'].'(\?|$)#',$back);
                    if ($back!=='' && !$replaced) { return $this->redirect($r->getBasePath().$back); }
                    return $this->redirectToRoute('office',['branch'=>$link,'section'=>'d','doc'=>$newId]);
                } catch (DomainException $e) {
                    $this->addFlash('error',$e->getMessage());
                    return $this->redirectToRoute('office',['branch'=>$link,'section'=>'d','doc'=>(int)$f['amend']]);
                }
            }
            if (isset($f['amend']) && $mode!=='preview' && $mode!=='edit') { throw new HttpException(422,'Invalid action.'); }
            if (!in_array($mode,['preview','confirm','edit','save'],true)) { throw new HttpException(422,'Choose a transaction action.'); }
            if ($mode!=='edit') {
                $isPreview=($f['mode'] ?? '')==='preview';
                try {
                    if (($f['kind'] ?? '')==='reverse' && trim($f['note'] ?? '')==='') { throw new DomainException('Enter a correction reason (maximum 500 bytes).'); }
                    $result=$isPreview && isset($f['amend'])
                        ? (new Corrections($this->db,$branch,(int)$u['id']))->preview((int)$f['amend'],$f)
                        : $books->transact($f,$isPreview,!$u['is_admin']);
                    if ($quote) {
                        $line=$result['lines'][0] ?? null;
                        if (!$line || $result['id']) { return $this->json([],422); }
                        $c=$line['currency'];
                        $places=(int)$this->rows('SELECT decimals FROM currencies WHERE code=?',[$c])[0]['decimals'];
                        $values=['received'=>Amounts::display($line['native'],$places).' '.$c,'adjustment'=>$line['rounding'] ?? ''];
                        if (str_starts_with($line['account'],'creditor:') && $can('accounts')) {
                            $before=(int)$this->rows('SELECT SUM(native_minor) AS n FROM ledger WHERE branch_id=? AND account=? AND currency=? AND day<=?',[$branch,$line['account'],$c,$f['day']])[0]['n'];
                            $values+=['before'=>Amounts::display($before,$places).' '.$c,'after'=>Amounts::display($before+$line['native'],$places).' '.$c];
                        }
                        return $this->json($values);
                    }
                    if (!$isPreview || $result['id']) {
                        $this->addFlash('message','Saved to the ledger.');
                        // Staff overdrafts wait for approval; an administrator saves and is warned.
                        if (!$isPreview && $u['is_admin'] && $books->overdraws($result['lines'],$f['day'],true)) {
                            $this->addFlash('error','This leaves a bank or safe below zero on that date.');
                        }
                        return $this->redirectToRoute('office',['branch'=>$link,'section'=>'d','doc'=>$result['id']]);
                    }
                    $preview=$result['lines'];
                } catch (DomainException $e) {
                    if ($quote) { return $this->json([],422); }
                    if ($e->getMessage()==='Administrator access required.') {
                        $this->db->prepare("INSERT INTO audit_events(user_id,action,detail) VALUES (?,'permission denied',?)")->execute([$u['id'],'Branch '.$branch.' · '.($f['kind'] ?? '')]);
                    }
                    $this->addFlash('error',$e->getMessage());
                    $duplicate=str_starts_with($e->getMessage(),'Ticket ');
                } catch (\PDOException $e) {
                    if ($quote) { return $this->json([],422); }
                    error_log('Ledger write failed: '.$e->getCode());
                    $this->addFlash('error','Save failed. Check the details and try again.');
                }
            }
        }
        $prec=array_column($this->rows('SELECT * FROM currencies'),'decimals','code');
        $panels=new WorkPanels($this->db,$books,$branch,$prec);
        $parties=$this->rows('SELECT p.*,s.fee,EXISTS(SELECT 1 FROM archived_parties ap WHERE ap.party_id=p.id) AS archived FROM parties p LEFT JOIN supplier_fees s ON s.party_id=p.id WHERE p.branch_id=? ORDER BY p.kind,p.name',[$branch]);
        $cash=$this->rows('SELECT * FROM cash_accounts WHERE branch_id=? ORDER BY name',[$branch]);
        $fixedAssets=$this->rows('SELECT * FROM fixed_assets WHERE branch_id=? ORDER BY name',[$branch]);
        foreach ($fixedAssets as &$asset) { $asset['currency']=$info['base']; } unset($asset);
        if ($section==='services') {
            return $this->render('work_area.html.twig',['branch'=>$link,'quickKinds'=>self::quickKinds($section)]+compact('section','info','prec'));
        }

        if (in_array($section,['banks','cash-safe','staff-salaries'],true)) {
            $kind=$section==='banks' ? 'bank' : 'safe';
            $directory=array_filter($cash,static fn($account)=>$account['kind']===$kind);
            $bankTotals=[]; $overdrawn=0; $asOf=date('Y-m-d');
            if ($section!=='staff-salaries') {
                $balances=array_column($this->rows("SELECT account,SUM(native_minor) AS balance FROM ledger WHERE branch_id=? AND account LIKE 'cash:%' AND day<=? GROUP BY account",[$branch,$asOf]),'balance','account');
                foreach ($directory as &$account) {
                    $n=(int)($balances['cash:'.$account['id']] ?? 0);
                    $account['balance']=Amounts::display($n,$prec[$account['currency']]);
                    $account['negative']=$n<0;
                    $account['balance_day']=$asOf;
                    if ($section==='banks') {
                        $unit=$account['currency'];
                        $bankTotals[$unit]=($bankTotals[$unit] ?? 0)+$n;
                        if ($n<0) { ++$overdrawn; }
                    }
                } unset($account);
            }
            foreach ($bankTotals as $unit=>$minor) {
                $bankTotals[$unit]=Amounts::display($minor,$prec[$unit]);
            }
            $payroll=$section==='staff-salaries' && ($info['role']==='admin' || ($permissions!==null && $can('staff') && $info['role']==='cashier'))
                ? $panels->payroll($parties,$r->query->get('month',''),$info['role']==='admin') : null;
            return $this->render('work_area.html.twig',['payroll'=>$payroll,'branch'=>$link,'quickKinds'=>self::quickKinds($section)]+compact('section','info','directory','prec','bankTotals','overdrawn','asOf'));
        }
        // Every screen shows totals in one chosen currency: the reporting currency or any currency with a rate.
        // ?in=SDG picks it and the session remembers it. Amounts already in that currency stay as they are;
        // others convert their booked reporting value at the rate on $asOf (today, or a report's end date). Nothing posted changes.
        $info['views']=array_values(array_unique([$info['base'],...array_column($this->rows('SELECT DISTINCT r.currency FROM rates r JOIN branches b ON b.id=r.branch_id
            JOIN branches me ON me.company_id=b.company_id WHERE me.id=? ORDER BY 1',[$branch]),'currency')]));
        $session=$r->hasSession() ? $r->getSession() : null;
        $pick=(string)$r->query->get('in',$session?->get('view_currency','') ?? '');
        $view=$info['view']=in_array($pick,$info['views'],true) ? $pick : $info['base'];
        if ($session && $r->query->has('in')) { $session->set('view_currency',$view); }
        $asOf=date('Y-m-d');
        $viewFailed=false;
        $inView=static function(string $currency,int $native,int $base) use ($books,$view,$info,&$asOf,&$viewFailed):int {
            if ($currency===$view) { return $native; }
            if ($view===$info['base']) { return $base; }
            try { return $books->fromBase($base,$view,$asOf,displayOnly:true); }
            catch (DomainException) {
                // Never render a partial report. Rebuild the entire screen in the reporting currency.
                $viewFailed=true;
                return 0;
            }
        };
        $retryView=function() use ($r,$info):Response {
            $this->addFlash('error','Unable to display these totals in the selected currency. Showing the reporting currency instead.');
            return $this->redirectToRoute($r->attributes->get('_route'),
                ['in'=>$info['base']]+$r->attributes->get('_route_params',[])+$r->query->all());
        };
        $names=['sales'=>'Sales revenue','service_cost'=>'Supplier costs','commission'=>'Airline commission','salary_expense'=>'Payroll expense','depreciation_expense'=>'Depreciation expense','expense'=>'Other expenses','equity'=>'Owner equity','fx'=>'Exchange differences'];
        $names=array_map([$this->language,'label'],$names);
        foreach ($cash as $a) { $names['cash:'.$a['id']]=$a['name']; }
        foreach ($parties as $a) {
            $names[$a['kind'].':'.$a['id']]=$a['name'].' ('.$this->language->label($a['kind']).')';
            if ($a['kind']==='employee') { $names['advance:'.$a['id']]=$a['name'].' ('.$this->language->label('Advance').')'; }
        }
        $parties=array_values(array_filter($parties,fn($p)=>!$p['archived'] || ($section==='report' && $r->query->get('view')==='statement' && $r->query->get('account')===$p['kind'].':'.$p['id'])));
        if (in_array($section,['report','export','workbook'],true)) {
            // Historical documents still name the account as it was before reclassification.
            foreach ($this->rows("SELECT detail FROM audit_events WHERE action='Edit account' ORDER BY id DESC",[]) as $event) {
                $edit=json_decode($event['detail'],true); $old=$edit['before'] ?? [];
                if (!empty($edit['replacements']) && (int)($old['branch_id'] ?? 0)===$branch && isset($edit['account'],$old['name'],$old['kind'])) {
                    $names[$edit['account']]??=$old['name'].' ('.$this->language->label($old['kind']).')';
                }
            }
        }
        foreach ($fixedAssets as $asset) {
            $names['asset:'.$asset['id']]=$asset['name'];
            $names['asset_depreciation:'.$asset['id']]=$asset['name'].' · '.$this->language->label('Accumulated depreciation');
        }
        $query=$r->query;
        if ($section==='report' && $query->get('view')==='statement') {
            $accounts=[];
            foreach ($parties as $party) {
                $accounts[$party['kind'].':'.$party['id']]=['group'=>ucfirst($party['kind']),'name'=>$party['name'],'currency'=>$party['currency']];
                if ($party['kind']==='employee') {
                    $accounts['advance:'.$party['id']]=['group'=>'Staff advances','name'=>$party['name'],'currency'=>$party['currency']];
                }
            }
            foreach ($cash as $a) {
                $accounts['cash:'.$a['id']]=['group'=>ucfirst($a['kind']),'name'=>$a['name'],'currency'=>$a['currency']];
            }
            // General accounts hold every currency since dual-currency posting; each currency gets its own statement (key "sales@SDG").
            $glCurrencies=[];
            foreach ($this->rows("SELECT DISTINCT account,currency FROM ledger WHERE branch_id=? AND instr(account,':')=0",[$branch]) as $row) { $glCurrencies[$row['account']][]=$row['currency']; }
            foreach ($names as $key=>$label) {
                if (str_contains($key,':')) { continue; }
                foreach (array_unique([$info['base'],...($glCurrencies[$key] ?? [])]) as $c) {
                    $accounts[$c===$info['base']?$key:"$key@$c"]=['group'=>'General ledger','name'=>$label,'currency'=>$c];
                }
            }
            foreach ($fixedAssets as $asset) {
                foreach (['asset','asset_depreciation'] as $kind) {
                    $key=$kind.':'.$asset['id'];
                    $accounts[$key]=['group'=>'Fixed assets','name'=>$names[$key],'currency'=>$info['base']];
                }
            }
            $chart=['Assets'=>['Current assets','Non-current assets'],'Liabilities'=>['Current liabilities','Non-current liabilities'],
                'Expenses'=>['service_cost','salary_expense','expense','depreciation_expense','fx'],'Revenue'=>['sales','commission','fx'],'Equity'=>['equity']];
            $today=date('Y-m-d');
            $from=$query->get('from') ?: substr($today,0,8).'01';
            $to=$query->get('to') ?: $today;
            $period=$query->get('period','');
            if (in_array($period,['month','last','year','all'],true)) {
                $month=new \DateTimeImmutable(substr($today,0,8).'01',new \DateTimeZone('UTC'));
                $from=match($period) {'month'=>$month->format('Y-m-d'),'last'=>$month->modify('-1 month')->format('Y-m-d'),'year'=>substr($today,0,4).'-01-01','all'=>$this->firstDay($branch)};
                $to=$period==='last'?$month->modify('-1 day')->format('Y-m-d'):$today;
            }
            $classified=(new Classification($this->db))->classify($branch,$slug==='accounts'?$today:$to);
            $sectionsFor=static fn($a,$key)=>Classification::sections($key,$classified[$key.'@'.$a['currency']] ?? null);
            $byCategory=static function($a,$key,$category) use ($chart,$sectionsFor):bool {
                if (isset(Classification::GROUPS[$category])) { return in_array($category,$sectionsFor($a,$key),true); }
                if (in_array($category,['Assets','Liabilities'],true)) {
                    return (bool)array_intersect($chart[$category],$sectionsFor($a,$key));
                }
                return in_array(preg_split('/[:@]/',$key,2)[0],$chart[$category],true);
            };
            $categoryList=array_merge(array_keys($chart),array_keys(Classification::GROUPS));
            $slugFor=static fn($category)=>strtolower(str_replace(' ','-',$category));
            if ($slug==='accounts') {
                $category=$query->get('category','');
                if (!in_array($category,$categoryList,true)) { $category='Assets'; }
                $directory=array_filter($accounts,static fn($a,$key)=>$byCategory($a,$key,$category),ARRAY_FILTER_USE_BOTH);
                $subgroups=[];
                foreach ($chart[$category] ?? [] as $group) {
                    if (isset(Classification::GROUPS[$group])) {
                        $subgroups[$group]=array_filter($directory,static fn($a,$key)=>$byCategory($a,$key,$group),ARRAY_FILTER_USE_BOTH);
                    }
                }
                if (isset(Classification::GROUPS[$category])) { $subgroups[$category]=$directory; }
                return $this->render('work_area.html.twig',['branch'=>$link,'section'=>'accounts','quickKinds'=>self::quickKinds('accounts',$slugFor($category))]+compact('info','chart','category','directory','prec','subgroups','classified','today','fixedAssets'));
            }
            $balanceList=$query->get('list','');
            $scopeGroups=['bank'=>['Bank','Bank accounts'],'safe'=>['Safe','Cash accounts'],
                'customer'=>['Customer','Customer balances'],'supplier'=>['Supplier','Supplier balances'],'creditor'=>['Creditor','Creditors']];
            $chartScopes=array_combine(array_map($slugFor,$categoryList),$categoryList);
            $scopeLabel='';
            $selected=$query->get('account','');
            if ($balanceList==='cash') {
                $scopeLabel='Banks and safes';
                $accounts=array_filter($accounts,static fn($a)=>in_array($a['group'],['Bank','Safe'],true));
            } elseif (isset($scopeGroups[$balanceList])) {
                [$scopeGroup,$scopeLabel]=$scopeGroups[$balanceList];
                $accounts=array_filter($accounts,static fn($a)=>$a['group']===$scopeGroup);
            } elseif (isset($chartScopes[$balanceList])) {
                $scopeLabel=$chartScopes[$balanceList];
                // Keep the selected statement accessible when a historical date changes its classification,
                // but never allow an unrelated account merely because it was supplied in the URL.
                $previous=$accounts[$selected] ?? null;
                $accounts=array_filter($accounts,static fn($a,$key)=>$byCategory($a,$key,$scopeLabel),ARRAY_FILTER_USE_BOTH);
                if ($previous && $to!==$today && !isset($accounts[$selected]) && (isset(Classification::GROUPS[$scopeLabel]) || in_array($scopeLabel,['Assets','Liabilities'],true))) {
                    $current=(new Classification($this->db))->classify($branch,$today)[$selected.'@'.$previous['currency']] ?? null;
                    $allowed=Classification::sections($selected,$current);
                    if (in_array($scopeLabel,$allowed,true) || (isset($chart[$scopeLabel]) && array_intersect($chart[$scopeLabel],$allowed))) { $accounts[$selected]=$previous; }
                }
            } else { $balanceList=''; }
            $groups=[];
            foreach ($accounts as $key=>$item) { $groups[$item['group']][$key]=$item; }
            if ($selected!=='' && !isset($accounts[$selected])) { throw $this->createNotFoundException(); }
            $statement=null; $error=null; $account=$accounts[$selected] ?? null; $balances=[];
            $filename = new StatementFilename($account['name'] ?? '', $from, $to, $r->getLocale()==='ar');
            $tab=$query->get('profit','');
            if ($tab!=='') {
                if (!$u['is_admin']) { throw $this->createAccessDeniedException(); }
                if (!in_array($tab,['detail','summary'],true) || ($account['group'] ?? '')!=='Customer') { throw $this->createNotFoundException(); }
                $service=trim($query->get('service',''));
                $download=$query->get('download','');
                $rtl=$r->getLocale()==='ar';
                $tr=[$this->language,'label'];
                $title=$tr($tab==='detail'?'Profitability statement':'Profitability summary');
                $params=['branch'=>$link,'section'=>'statement','account'=>$selected,'from'=>$from,'to'=>$to,'in'=>$view];
                $context=compact('info','account','selected','from','to','tab','service','params','title','rtl')+['branch'=>$link];
                try {
                    $result=(new \App\Accounting\CustomerProfit($books))->read($branch,$selected,$from,$to,$service,$view,$info['base'],$prec);
                } catch (DomainException $e) {
                    return $this->render('customer_profit.html.twig',$context+['error'=>$e->getMessage(),'services'=>[]]);
                }
                $headers=$tab==='detail'?['Date','Document','Service','Details']:['Service'];
                $headers=[...$headers,'Sales','Supplier cost','Airline commission','Gross profit','Profit margin'];
                if ($tab==='detail') { $headers[]='Running profit'; }
                $format=static fn($n)=>Amounts::display($n,$prec[$view]);
                $figures=static function(array $a) use ($format):array {
                    $margin=$a['sales']>0 ? ($a['profit']<0?'-':'').Amounts::format(Amounts::ratio(abs($a['profit']),10000,$a['sales']),2).'%' : '—';
                    return [...array_map($format,array_values($a)),$margin];
                };
                $lines=[];
                if ($tab==='summary') {
                    foreach ($result['groups'] as $name=>$a) {
                        $lines[]=['cells'=>[$tr($name),...$figures($a)],'service'=>(string)$name];
                    }
                } else {
                    foreach ($result['rows'] as $row) {
                        $m=$row['meta'];
                        $details=[$tr($row['operation']).($row['reversal']?' D-'.$row['reversal']:''),$row['reference']];
                        foreach (['passenger'=>'Passenger name','pnr'=>'Booking reference (PNR)','ticket'=>'Ticket number','airline'=>'Airline','route'=>'Route','hotel'=>'Hotel','location'=>'Location','visa_type'=>'Visa type','check_in'=>'Check-in','check_out'=>'Check-out','note'=>'Notes'] as $key=>$label) {
                            if (($m[$key] ?? '')!=='') { $details[]=$tr($label).' · '.$m[$key]; }
                        }
                        if ($row['reason']!=='') { $details[]=$tr('Reason for correction').' · '.$row['reason']; }
                        if ($row['supplier']!=='') { $details[]=$tr('Supplier').' · '.$row['supplier']; }
                        $details[]=$tr('Employee').' · '.$row['employee'];
                        if (isset($m['service_fee'])) { $details[]=$tr('Service fee').' · '.$m['service_fee'].' '.($m['cost_currency'] ?: $m['source']); }
                        if ($row['missing']) { $details[]=$tr('Supplier cost missing'); }
                        foreach (['sales'=>'Sales','service_cost'=>'Supplier cost','commission'=>'Airline commission'] as $k=>$label) {
                            if (isset($row['original'][$k]) && $row['values'][$k][0]!==$view) { $details[]=$tr($label).' · '.$row['original'][$k]; }
                        }
                        $lines[]=['doc'=>$row['id'],'cells'=>[$row['day'],'D-'.$row['id'],$tr($row['service']),implode("\n",$details),...$figures($row['amount']),$format($row['running'])]];
                    }
                }
                $offset=$tab==='detail'?4:1;
                $footer=[$tr('Total'),...array_fill(1,$offset-1,''),...$figures($result['total'])];
                if ($tab==='detail') { $footer[]=$format($result['total']['profit']); }
                $headers=array_map($tr,$headers);
                $caption=$tr('Internal use only').' · '.$info['company'].' · '.$account['name'].' ('.$account['currency'].') · '.$from.' – '.$to.' · '.$view.($service!==''?' · '.$tr($service):'');
                $notice=$tr('Opening balances and payments excluded.').($result['missing']?' '.$tr('Some sales have no recorded cost. Profit may be overstated.'):'');
                $context+=compact('headers','lines','footer','caption','notice','offset')+['services'=>$result['services']];
                if ($download==='excel') {
                    $xml='<?xml version="1.0" encoding="UTF-8"?><Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet" xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet"><Worksheet ss:Name="Profit"><Table>';
                    foreach ([[$title],[$caption],[$notice],$headers,...array_column($lines,'cells'),$footer] as $i=>$cells) {
                        $xml.='<Row>';
                        foreach ($cells as $j=>$cell) {
                            $numeric=$i>=4 && $j>=$offset && $j!==$offset+4;
                            $value=$numeric?str_replace(',','',$cell):$cell;
                            $xml.='<Cell><Data ss:Type="'.($numeric?'Number':'String').'">'.htmlspecialchars($value,ENT_XML1|ENT_QUOTES|ENT_DISALLOWED|ENT_SUBSTITUTE,'UTF-8').'</Data></Cell>';
                        }
                        $xml.='</Row>';
                    }
                    return new Response($xml.'</Table></Worksheet></Workbook>',200,['Content-Type'=>'application/vnd.ms-excel','Content-Disposition'=>$filename->disposition($tab, 'xml')]);
                }
                if ($download==='pdf') {
                    $pdf=$this->documentPdf();
                    $pdf->AddPage('L');
                    $pdf->SetDirectionality($rtl?'rtl':'ltr');
                    $pdf->SetTitle($title);
                    $pdf->setFooter($this->pageFooter());
                    $pdf->WriteHTML($this->renderView('customer_profit_table.html.twig',$context+['pdf'=>true]));
                    return new Response($pdf->Output('','S'),200,['Content-Type'=>'application/pdf','Content-Disposition'=>$filename->disposition($tab, 'pdf')]);
                }
                return $this->render('customer_profit.html.twig',$context+['error'=>null]);
            }
            $classificationParts=[];
            if ($account && ($row=$classified[$selected.'@'.$account['currency']] ?? null)) {
                $sign=$row['side']==='liabilities'?-1:1;
                foreach (Classification::sections($selected,$row) as $group) {
                    $n=str_starts_with($group,'Non-current')?$row['long_native']:$row['current_native'];
                    $classificationParts[$group]=Amounts::display($sign*$n,$prec[$account['currency']]);
                }
            }
            $overview=null;
            $directoryPanel=null;
            if (!$account && in_array($balanceList,['','customer','creditor'],true)) {
                try {
                    Books::date($from); Books::date($to);
                    if ($from>$to) { throw new DomainException('Start date is after end date.'); }
                } catch (DomainException $e) {
                    $error=$e->getMessage();
                    $from=substr($today,0,8).'01';
                    $to=$today;
                }
                if ($balanceList==='') {
                    $overview=(new StatementOverview($books))->read($branch,$accounts,$parties,$prec,$to,$view);
                } else {
                    $directoryPanel=$panels->directory($balanceList,$accounts,$parties,$from,$to,$view);
                    $directoryPanel['scope']=$branch.'-'.$u['id'];
                }
            } elseif (!$account && !isset($chartScopes[$balanceList])) {
                // With no account chosen, list who owes us, whom we owe and every bank or safe, each linking to its statement.
                $held=[]; $last=[]; $totals=[];
                foreach ($this->rows("SELECT account,SUM(native_minor) AS native,MAX(day) AS last FROM ledger WHERE branch_id=? AND day<=? AND (account LIKE 'customer:%' OR account LIKE 'supplier:%' OR account LIKE 'cash:%' OR account LIKE 'creditor:%') GROUP BY account",[$branch,$to]) as $row) { $held[$row['account']]=(int)$row['native']; $last[$row['account']]=$row['last']; }
                // Plain-language side of each balance, and each list's net total per currency (suppliers counted as what we owe).
                $labels=['customer'=>['Owes us','In credit'],'supplier'=>['Paid ahead','We owe'],'creditor'=>['Available','We owe'],'cash'=>['','Overdrawn']];
                foreach ($accounts as $key=>$item) {
                    $kind=explode(':',$key)[0]; $n=$held[$key] ?? 0;
                    if (!isset($labels[$kind]) || ($kind==='creditor' && $balanceList!=='creditor') || ($kind!=='cash' && $n===0)) { continue; }
                    $balances[$kind][]=$item+['key'=>$key,'minor'=>$n,'amount'=>Amounts::display($kind==='cash' ? $n : abs($n),$prec[$item['currency']]),'side'=>$n>0?'debit':($n<0?'credit':''),
                        'label'=>$n ? $labels[$kind][$n>0 ? 0 : 1] : '','last'=>$last[$key] ?? null];
                    $totals[$kind][$item['currency']]=($totals[$kind][$item['currency']] ?? 0)+($kind==='supplier' ? -$n : ($kind==='creditor'?max(0,$n):$n));
                }
                foreach ($totals as &$byCurrency) { foreach ($byCurrency as $c=>&$v) { $v=Amounts::display($v,$prec[$c]); } unset($v); } unset($byCurrency);
                foreach ($balances as &$list) { usort($list,static fn($a,$b)=>abs($b['minor'])<=>abs($a['minor'])); } unset($list);
            }
            try {
                Books::date($from); Books::date($to);
                if ($from>$to) { throw new DomainException('Start date is after end date.'); }
                if ($account) {
                    $statement=(new AccountStatement($this->db))->read($branch,explode('@',$selected)[0],$account['currency'],$prec[$account['currency']],$from,$to);
                }
            } catch (DomainException $e) {
                $error=$e->getMessage();
            }
            $profile=$this->rows('SELECT p.* FROM company_profiles p JOIN branches b ON b.company_id=p.company_id WHERE b.id=?',[$branch])[0] ?? [];
            if ($query->get('download')==='csv' && $statement) {
                $file=fopen('php://temp','w+');
                fwrite($file,"\xEF\xBB\xBF");
                $write=static function(array $cells) use ($file):void {
                    fputcsv($file,array_map(static fn($v)=>preg_match('/^[\\s]*[=+@-]/',(string)$v)?"'".$v:$v,$cells));
                };
                $tr=[$this->language,'label'];
                $write([$info['company'],$account['name'],$account['currency'],$from,$to]);
                $write(array_map($tr,['Date','Document','Operation','Reference','Passenger name','Booking reference (PNR)','Ticket number','Debit','Credit','Balance','Dr / Cr','Notes']));
                $write([$from,'',$tr('Opening balance'),'','','','','','',$statement['opening']['amount'],$tr($statement['opening']['side'])]);
                foreach ($statement['lines'] as $line) {
                    $write([$line['day'],$line['number'],$tr($line['operation']),$line['reference'],$line['passenger'],$line['pnr'],$line['ticket'],$line['debit'],$line['credit'],$line['balance']['amount'],$tr($line['balance']['side']),$line['note']]);
                }
                $write([$to,'',$tr('Closing balance'),'','','','',$statement['debits'],$statement['credits'],$statement['closing']['amount'],$tr($statement['closing']['side'])]);
                rewind($file);
                return new Response(stream_get_contents($file),200,['Content-Type'=>'text/csv; charset=utf-8','Content-Disposition'=>$filename->disposition($account['group']==='Supplier' ? 'supplier' : 'internal', 'csv')]);
            }
            // Customers owing money get an ageing strip on screen and in the PDF.
            $ageing=$statement && $account['group']==='Customer' && $statement['closing_minor']>0
                ? (new AccountStatement($this->db))->ageing($branch,explode('@',$selected)[0],$account['currency'],$prec[$account['currency']],$to,$statement['closing_minor']) : null;
            // A real PDF file, so phones can save or share the statement without the print dialog. mPDF shapes Arabic and needs no browser.
            if ($query->get('download')==='pdf' && $statement) {
                $rtl=$r->getLocale()==='ar';
                $pdf=$this->documentPdf();
                $pdf->SetDirectionality($rtl?'rtl':'ltr');
                $pdf->SetTitle($this->language->label('Account statement').' · '.$account['name']);
                $includeAnalysis=$query->getBoolean('analysis');
                $internal=$account['group']!=='Customer' || $includeAnalysis || $query->getBoolean('internal');
                $footer=$this->pageFooter();
                $footer['odd']['C']['content']=($internal ? $this->language->label('Internal only').' · ' : '').$statement['reference'].' · '.$footer['odd']['C']['content'];
                $pdf->setFooter($footer);
                $verification=null;
                if (!$internal && !\App\Security\SensitiveAction::sandbox() && !$this->isGranted('IS_IMPERSONATOR')) {
                    $verification=StatementVerificationController::issue($this->db,$branch,$selected,$account,$from,$to,$statement['reference']);
                }
                $pdf->WriteHTML($this->renderView('account_statement_pdf.html.twig',compact('info','account','from','to','today','statement','profile','rtl','ageing','classificationParts','includeAnalysis','internal','verification')+['logo'=>$this->getParameter('kernel.project_dir').'/public/assets/midnight-travel.png']));
                $kind = match (true) {
                    $includeAnalysis => 'analysis',
                    $account['group']==='Supplier' => 'supplier',
                    $internal => 'internal',
                    default => 'customer',
                };
                return new Response($pdf->Output('','S'),200,['Content-Type'=>'application/pdf','Content-Disposition'=>$filename->disposition($kind, 'pdf', (bool)$query->get('preview'))]);
            }
            $quickScope=$balanceList ?: (isset($scopeGroups[strtolower($account['group'] ?? '')]) ? strtolower($account['group']) : '');
            return $this->render('account_statement.html.twig',['directoryPanel'=>$directoryPanel,'branch'=>$link,'quickKinds'=>self::quickKinds('statement',$quickScope)]+compact('info','groups','account','selected','from','to','today','statement','profile','error','overview','balances','ageing','balanceList','scopeLabel','prec','quickScope','classificationParts')+['totals'=>$totals ?? []]);
        }
        if ($section==='statements') {
            try {
                $from=Books::date($query->get('from') ?: substr(date('Y-m-d'),0,4).'-01-01');
                $to=Books::date($query->get('to') ?: date('Y-m-d'));
                // A preset period replaces the dates: this or last month, quarter or year.
                $now=new \DateTimeImmutable(date('Y-m-01'));
                $quarter=$now->modify('-'.((((int)$now->format('n'))-1)%3).' months');
                [$from,$to]=match($query->get('period','')) {
                    'month'=>[$now->format('Y-m-d'),date('Y-m-d')],
                    'last'=>[$now->modify('-1 month')->format('Y-m-d'),$now->modify('-1 day')->format('Y-m-d')],
                    'quarter'=>[$quarter->format('Y-m-d'),date('Y-m-d')],
                    'lastquarter'=>[$quarter->modify('-3 months')->format('Y-m-d'),$quarter->modify('-1 day')->format('Y-m-d')],
                    'year'=>[date('Y').'-01-01',date('Y-m-d')],
                    'lastyear'=>[(date('Y')-1).'-01-01',(date('Y')-1).'-12-31'],
                    // From the first entry in the books, so imported history before the go-live shows too.
                    'all'=>[$this->firstDay($branch),date('Y-m-d')],
                    default=>[$from,$to]
                };
                if ($from>$to) { throw new DomainException('Start date is after end date.'); }
            } catch (DomainException $e) { throw new HttpException(422,$e->getMessage()); }
            $asOf=$to;
            $filter=(string)$query->get('account','');
            if ($filter!=='' && (!str_contains($filter,':') || !isset($names[$filter]))) { $filter=''; }
            $report=(new Reports($this->db))->statements($branch,$from,$to,$query->get('group','service'),$inView,$filter)+['today'=>date('Y-m-d')];
            if ($viewFailed) { return $retryView(); }
            $report['aging']=(new Reports($this->db))->aging($branch,$report['today']);
            $netProfit=Amounts::display(array_sum($report['profit']),$prec[$view]);
            // The total currency first, then the other currencies in use; ?cols[]= keeps only the ticked ones (none ticked: totals only).
            $currencies=array_values(array_unique([$view,...$report['currencies']]));
            $allCurrencies=$currencies;
            if ($query->has('cols')) { $currencies=array_values(array_intersect($currencies,(array)$query->all()['cols'])); }
            $sections=['profit','performance','sheet','aging','flows','exposure'];
            $shown=$query->has('show') ? array_values(array_intersect($sections,(array)$query->all()['show'])) : $sections;
            $focus=$query->get('focus','');
            if (in_array($focus,$sections,true)) { $shown=[$focus]; } else { $focus=''; }

            $netNative=[];
            foreach ($report['dual']['profit'] as $byCurrency) { foreach ($byCurrency as $c=>$v) { $netNative[$c]=($netNative[$c] ?? 0)+$v; } }
            $report['dual']['net']=['Net profit'=>$netNative];
            foreach ($report['dual'] as &$labels) {
                foreach ($labels as &$byCurrency) { foreach ($byCurrency as $c=>&$v) { $v=Amounts::display($v,$prec[$c]); } unset($v); } unset($byCurrency);
            } unset($labels);
            // Summary cards above the report: sales, net profit and margin, receivables, cash and supplier payables.
            $sales=$report['profit']['sales'] ?? 0; $net=array_sum($report['profit']);
            $salesTrend=$focus ? [] : $panels->salesTrend($from,$to,$filter,$inView,$view);
            if ($viewFailed) { return $retryView(); }
            $gross=$sales+($report['profit']['service_cost'] ?? 0)+($report['profit']['commission'] ?? 0);
            $cards=['gross'=>$gross,'expenses'=>$gross+($report['profit']['fx'] ?? 0)-$net,'sales'=>$sales,'net'=>$net,'receivables'=>$report['sheet']['Receivables'] ?? 0,'cash'=>$report['sheet']['Cash'] ?? 0,'payables'=>$report['sheet']['Supplier payables'] ?? 0];
            foreach ($cards as &$v) { $v=Amounts::display($v,$prec[$view]); } unset($v);
            $cards['margin']=$sales>0 ? round($net*100/$sales,1) : null;
            foreach (['profit','sheet'] as $part) {
                foreach ($report[$part] as &$v) { $v=Amounts::display($v,$prec[$view]); } unset($v);
            }
            $positiveSales=array_sum(array_map(static fn($row)=>max(0,$row['sales']),$report['performance']));
            foreach ($report['performance'] as &$row) {
                $row['share']=$positiveSales ? round(100*max(0,$row['sales'])/$positiveSales,1) : 0;
                $row['margin']=Amounts::display($row['sales']-$row['cost']+$row['commission'],$prec[$view]);
                foreach (['sales','cost','commission'] as $col) { $row[$col]=Amounts::display($row[$col],$prec[$view]); }
            } unset($row);
            foreach ($report['flows'] as &$v) { $v=Amounts::display((int)$v,$prec[$view]); } unset($v);
            foreach ($report['aging'] as &$row) {
                $row['name']=$names[$row['account']] ?? $row['account'];
                foreach ($row['buckets'] as &$v) { $v=Amounts::display($v,$prec[$row['currency']]); } unset($v);
                $row['total']=Amounts::display($row['total'],$prec[$row['currency']]);
            } unset($row);
            foreach ($report['exposure'] as &$row) {
                $row['native']=Amounts::display($row['native'],$prec[$row['currency']]);
                $row['base']=Amounts::display($row['base'],$prec[$view]);
            } unset($row);
            $profile=$this->rows('SELECT p.* FROM company_profiles p JOIN branches b ON b.company_id=p.company_id WHERE b.id=?',[$branch])[0] ?? [];
            return $this->render('statements.html.twig',compact('salesTrend','cards','report','profile','info','from','to','names','netProfit','currencies','allCurrencies','sections','shown','filter','focus')+['branch'=>$link]);
        }
        $where=['branch_id=?']; $args=[$branch];
        if ($section==='dashboard') { $where[]='day<=?'; $args[]=$asOf; }
        foreach (['from'=>'day>=?','to'=>'day<=?','account'=>'account=?','user'=>'user_id=?','doc'=>"number='D-'||?",'number'=>'number=?'] as $key=>$clause) {
            if (($value=$query->get($key,''))!=='') { $where[]=$clause; $args[]=$value; }
        }
        if (($term=trim($query->get('search','')))!=='') {
            // Details are saved with json_encode defaults, so Arabic and "/" are escaped (\u0623, \/).
            // Printed numbers (for example MT-000123) live in document_numbers.
            $where[]="(instr(lower(number),lower(?))>0 OR instr(lower(reference),lower(?))>0 OR number IN (SELECT 'D-'||id FROM documents WHERE branch_id=? AND (instr(lower(details),lower(?))>0 OR instr(lower(details),lower(?))>0))
                OR number IN (SELECT 'D-'||n.document_id FROM document_numbers n WHERE instr(lower(n.label),lower(?))>0))";
            array_push($args,$term,$term,$branch,$term,substr(json_encode($term),1,-1),$term);
        }
        $historyViews=[
            'sales'=>'Sales invoices','refunds'=>'Refund history','receipts'=>'Receipts','payments'=>'Payments','transfers'=>'Transfers',
            'safe-in'=>'Cash receipts','safe-out'=>'Cash payments',
            'bank-in'=>'Bank deposits','bank-out'=>'Bank withdrawals',
        ];
        if ($info['role']==='admin') { $historyViews['payroll']='Payroll history'; }
        $history=in_array($section,['report','export','workbook'],true) && $slug!=='d' ? $query->get('history','') : '';
        if (!isset($historyViews[$history])) { $history=''; }
        if (in_array($history,['sales','refunds','payroll','receipts','payments','transfers'],true)) {
            $kinds=match($history) {
                'receipts'=>['receipt','supplier_refund'],'payments'=>['supplier_payment','customer_refund','repayment'],
                'transfers'=>['transfer','balance_transfer'],'sales'=>['sale'], 'refunds'=>['refund','customer_refund'],
                'payroll'=>['payroll','salary_payment','advance','recovery'],
            };
            $where[]='kind IN ('.implode(',',array_fill(0,count($kinds),'?')).')';
            array_push($args,...$kinds);
        } elseif ($history!=='') {
            [$kind,$direction]=explode('-',$history,2);
            $comparison=$direction==='in' ? '>' : '<';
            // Choose documents by the cash-side movement, then retain every journal line for each match.
            $where[]="number IN (SELECT m.number FROM ledger m JOIN cash_accounts a ON m.account='cash:'||a.id AND a.branch_id=m.branch_id
                WHERE m.branch_id=? AND a.kind=? AND m.native_minor $comparison 0)";
            array_push($args,$branch,$kind);
        }
        $paging=$section==='report' && $slug!=='d' && !$query->getInt('doc');
        $ledgerScope='active';
        $breakdown=$excluded=null;
        $reviewRates=false;
        $booked=$query->get('basis')==='booked';
        if ($paging || in_array($section,['export','workbook'],true)) {
            $ledgerScope=match($query->get('ledger_scope')) {
                'audit'=>'audit', 'imports'=>'imports', default=>'active',
            };
            [$clause,$params]=LedgerScope::filter($this->db,$ledgerScope,$branch,$query->get('from') ?: '',$query->get('to') ?: '9999-12-31');
            $reviewRates=$info['base']==='USD' && !$booked && $query->getBoolean('review_rates');
            $where[]=$clause;
            array_push($args,...$params);
            if ($reviewRates) {
                // Same rate eligibility as the register, including original dates for reversals.
                $review=new LegacyLedgerRates($books,implode(' AND ',$where),$args,true);
                $where[]='number IN (SELECT value FROM json_each(?))';
                $args[]=json_encode(array_keys($review->pending),JSON_THROW_ON_ERROR);
            }
        }
        $condition=implode(' AND ',$where);
        // Forms need no totals, and only the ledger and its exports list lines.
        $totals=in_array($section,['post','export','workbook'],true) ? [] : $this->rows("SELECT account,currency,SUM(native_minor) AS native,SUM(base_minor) AS base FROM ledger WHERE $condition GROUP BY account,currency ORDER BY account",$args);
        // Page whole journal documents (never cut a document in half). Exports retain all filtered lines.
        $page=max(1,min(1000000,$query->getInt('page',1)));
        $pageSize=$paging && $query->getInt('per_page')===100?100:50;
        $truncated=false;
        $legacy=null; $pendingTotals=[];
        if ($info['base']==='USD' && ($paging || in_array($section,['export','workbook'],true))) {
            $legacy=$reviewRates?$review:new LegacyLedgerRates($books,$condition,$args);
            if (!$booked && $legacy->documents) {
                foreach ($totals as &$t) {
                    if ($t['currency']==='SDG') { $t['base']+=$legacy->accounts[$t['account']] ?? 0; }
                } unset($t);
                if ($legacy->pending) {
                    $pendingTotals=[Amounts::display($legacy->pendingDr,$prec['SDG']),Amounts::display($legacy->pendingCr,$prec['SDG'])];
                }
            }
        }
        $journalCards=$docTotals=[];
        if ($paging) {
            // Convert both sides from booked amounts at one display rate. Native values
            // stay in their own columns, including when the account currency matches the view.
            $ledgerValue=static function(int $base) use ($books,$info,$view,$asOf,&$viewFailed): int {
                try { return $books->currentEquivalent($base,$info['base'],$view,$asOf); }
                catch (DomainException) { $viewFailed=true; return 0; }
            };
            $counts=$this->rows("SELECT COUNT(DISTINCT number) AS documents,
                SUM(CASE WHEN base_minor>0 THEN base_minor ELSE 0 END) AS dr,
                SUM(CASE WHEN base_minor<0 THEN -base_minor ELSE 0 END) AS cr FROM ledger WHERE $condition",$args)[0];
            $dr=$ledgerValue((int)$counts['dr']+($booked?0:($legacy->debitDelta ?? 0)));
            $cr=$ledgerValue((int)$counts['cr']+($booked?0:($legacy->creditDelta ?? 0))); $places=$prec[$view];
            $journalCards=['Documents'=>$counts['documents'],'Total debits'=>Amounts::display($dr,$places),
                'Total credits'=>Amounts::display($cr,$places),'Difference'=>Amounts::display($dr-$cr,$places)];
            if ($query->getBoolean('explain') && !$reviewRates) {
                $format=static fn(int $amount)=>Amounts::display($ledgerValue($amount),$places);
                $breakdown=LedgerBreakdown::read($this->db,$condition,$args,$booked?null:$legacy,$format);
                if ($ledgerScope==='active') {
                    // Reuse the same filters and bindings, inverting only the verified-pair selection.
                    $where[array_key_last($where)]="NOT ($clause)";
                    $other=implode(' AND ',$where);
                    $rates=(!$booked && $info['base']==='USD') ? new LegacyLedgerRates($books,$other,$args) : null;
                    $excluded=LedgerBreakdown::read($this->db,$other,$args,$rates,$format);
                }
            }
            $offset=($page-1)*$pageSize;
            $limit=$pageSize+1;
            $lines=$this->rows("WITH journal_page AS (
                SELECT number FROM ledger WHERE $condition GROUP BY number
                ORDER BY MAX(day) DESC,number DESC LIMIT $limit OFFSET $offset
            ) SELECT * FROM ledger WHERE $condition AND number IN (SELECT number FROM journal_page)
                ORDER BY day DESC,number DESC,account,currency,native_minor,base_minor", [...$args,...$args]);
            $numbers=array_values(array_unique(array_column($lines,'number')));
            $truncated=count($numbers)>$pageSize;
            if ($truncated) {
                $extraNumber=end($numbers);
                $lines=array_values(array_filter($lines,static fn($line)=>$line['number']!==$extraNumber));
            }
        } else {
            $lines=in_array($section,['post','dashboard'],true) ? [] : $this->rows("SELECT * FROM ledger WHERE $condition ORDER BY day DESC,number DESC,account", $args);
        }
        if (!$booked && $legacy && $legacy->documents) {
            foreach ($lines as &$line) { $legacy->apply($line); } unset($line);
        }
        if ($paging) {
            foreach ($lines as $line) {
                $n=$line['number'];
                $docTotals[$n]??=['dr'=>0,'cr'=>0,'who'=>'','staff'=>'','booking'=>''];
                if ($line['base_minor']!==null) {
                    $docTotals[$n][$line['base_minor']>0?'dr':'cr']+=abs((int)$line['base_minor']);
                }
                if (str_contains($line['account'],':') && (!$docTotals[$n]['who'] || str_starts_with($line['account'],'customer:'))) {
                    $docTotals[$n]['who']=$names[$line['account']] ?? $line['account'];
                }
            }
            if ($docTotals) {
                $marks=implode(',',array_fill(0,count($docTotals),'?'));
                foreach ($this->rows("SELECT d.id,u.name,d.details FROM documents d LEFT JOIN users u ON u.id=d.user_id WHERE d.branch_id=? AND d.id IN ($marks)",
                    [$branch,...array_map(static fn($n)=>str_starts_with($n,'D-')?(int)substr($n,2):0,array_keys($docTotals))]) as $rDoc) {
                    $n='D-'.$rDoc['id']; $d=json_decode($rDoc['details'],true) ?: [];
                    $docTotals[$n]['staff']=$rDoc['name'];
                    $docTotals[$n]['booking']=implode(' · ',array_filter([$d['passenger'] ?? '',$d['pnr'] ?? '',$d['ticket'] ?? '',$d['route'] ?? ''],static fn($v)=>is_string($v) && $v!==''));
                }
            }
            foreach ($docTotals as &$row) {
                foreach (['dr','cr'] as $side) { $row[$side]=Amounts::display($ledgerValue($row[$side]),$places); }
            } unset($row);
        }
        foreach ($lines as &$l) {
            $l['name']=$names[$l['account']] ?? $l['account'];
            $l['amount']=Amounts::format($l['native_minor'],$prec[$l['currency']]);
            // CSV and Excel exports keep the booked reporting amounts; only the screen shows the chosen total currency.
            $l['report']=$l['base_minor']===null?'':Amounts::format($l['base_minor'],$prec[$info['base']]);
            // Screens show thousands separators like the totals; CSV and Excel keep the plain amounts above.
            if ($section==='report') {
                $l['shown']=Amounts::display($l['native_minor'],$prec[$l['currency']]);
                $l['shown_report']=$l['base_minor']===null?'—':Amounts::display($paging ? $ledgerValue((int)$l['base_minor']) : $inView($l['currency'],(int)$l['native_minor'],(int)$l['base_minor']),$prec[$view]);
            }
        } unset($l);
        $movementLabel=(!$booked && !empty($legacy->documents))?'Dated USD equivalent (blank if rate missing)':'Reporting movement';
        if ($section==='workbook') {
            $xml=static fn($s)=>htmlspecialchars((string)$s,ENT_XML1|ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
            $data='<?xml version="1.0" encoding="UTF-8"?><Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet" xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet"><Worksheet ss:Name="Ledger"><Table>';
            $write=static function(array $values,bool $numeric=false) use (&$data,$xml):void {
                $data.='<Row>';
                foreach ($values as $i=>$v) {
                    $type=$numeric && $i>=6 && $v!==''?'Number':'String';
                    $data.='<Cell><Data ss:Type="'.$type.'">'.$xml($v).'</Data></Cell>';
                }
                $data.='</Row>';
            };
            $write(array_map([$this->language,'label'],['Date','Document','Operation','Reference','Account','Currency','Native movement',$movementLabel]));
            foreach ($lines as $l) { $write([$l['day'],$l['number'],$this->language->label(Books::TYPES[$l['kind']] ?? ucfirst(str_replace('_',' ',$l['kind']))),$l['reference'],$l['name'],$l['currency'],$l['amount'],$l['report']],true); }
            return new Response($data.'</Table></Worksheet></Workbook>',200,['Content-Type'=>'application/vnd.ms-excel','Content-Disposition'=>'attachment; filename="accounting-ledger.xml"']);
        }
        if ($section==='export') {
            $file=fopen('php://temp','w+');
            fputcsv($file,array_map([$this->language,'label'],['Date','Document','Operation','Reference','Account','Currency','Account movement',$movementLabel]));
            foreach ($lines as $l) {
                $safe=static fn($v)=>preg_match('/^[\s]*[=+@-]/',$v)?"'".$v:$v;
                fputcsv($file,[$l['day'],$l['number'],$this->language->label(Books::TYPES[$l['kind']] ?? ucfirst(str_replace('_',' ',$l['kind']))),$safe($l['reference']),$safe($l['name']),$l['currency'],$l['amount'],$l['report']]);
            }
            rewind($file);
            return new Response(stream_get_contents($file),200,['Content-Type'=>'text/csv; charset=utf-8','Content-Disposition'=>'attachment; filename="ledger.csv"']);
        }
        $metrics=array_fill_keys(['Cash','Receivables','Supplier payables','Other obligations','Sales','Supplier costs','Gross profit','Net profit','Cash after obligations'],0);
        $board=$section==='dashboard';
        $missingRates=[]; $balanceGroups=[]; $creditorFunds=[];
        // Dashboard trends use booked values, with the same display-only conversion as balances.
        $conversionFailed=false;
        $bookView=static function(int $base) use ($books,$view,$info,$asOf,&$conversionFailed):int {
            if ($view===$info['base']) { return $base; }
            try { return $books->currentEquivalent($base,$info['base'],$view,$asOf); }
            catch (DomainException) {
                // Discard this entire view before rendering, including any partial totals.
                $conversionFailed=true;
                return 0;
            }
        };
        $balanceView=static function(string $currency,int $native) use ($books,$view,$asOf,&$missingRates):?int {
            try { return $books->currentEquivalent($native,$currency,$view,$asOf); }
            catch (DomainException) { $missingRates[$currency]=true; return null; }
        };
        $addBalance=static function(string $label,string $currency,int $native) use (&$balanceGroups):void {
            $balanceGroups[$label][$currency]=($balanceGroups[$label][$currency] ?? 0)+$native;
        };
        foreach ($totals as &$t) {
            $code=explode(':',$t['account'])[0]; $n=(int)$t['native']; $c=$t['currency'];
            $isBalance=in_array($code,['cash','customer','supplier','creditor','employee'],true);
            $equivalent=$board ? ($isBalance?$balanceView($c,$n):($code==='equity'?0:$bookView((int)$t['base']))) : ($paging ? $ledgerValue((int)$t['base']) : $inView($c,$n,(int)$t['base']));
            $v=$equivalent ?? 0;
            if ($board) {
                match($code) {
                    'cash'=>$addBalance('Cash',$c,$n),
                    'customer'=>[$addBalance('Receivables',$c,max(0,$n)),$addBalance('Other obligations',$c,max(0,-$n))],
                    'supplier'=>$addBalance('Supplier payables',$c,max(0,-$n)),
                    'creditor'=>[$addBalance('Creditors Balance',$c,max(0,$n)),$addBalance('Other obligations',$c,max(0,-$n))],
                    'employee'=>$addBalance('Other obligations',$c,max(0,-$n)),
                    default=>null
                };
            }
            switch ($code) {
            case 'cash': $metrics['Cash']+=$v; break;
            case 'customer':
                $metrics['Receivables']+=max(0,$v);
                $metrics['Other obligations']+=max(0,-$v); break;
            case 'supplier': $metrics['Supplier payables']+=max(0,-$v); break;
            case 'creditor': case 'employee': $metrics['Other obligations']+=max(0,-$v); break;
            case 'sales': $metrics['Sales']-=$v; break;
            case 'service_cost': case 'commission': $metrics['Supplier costs']+=$v; break;
            }
            if (in_array($code,['sales','service_cost','commission','salary_expense','expense','depreciation_expense','fx'],true)) { $metrics['Net profit']-=$v; }
            $t['amount']=Amounts::display($t['native'],$prec[$t['currency']]);
            $t['report']=($reviewRates || $equivalent===null)?'—':Amounts::display($v,$prec[$view]);
        } unset($t);
        if ($board) {
            $metrics['Creditors Balance']=0;
            // Round each native-currency subtotal once, not each individual transaction or account.
            foreach ($balanceGroups as $label=>$group) {
                $metrics[$label]=array_sum(array_map(fn($currency,$native)=>$balanceView($currency,$native) ?? 0,array_keys($group),$group));
            }
        }
        $metrics['Gross profit']=$metrics['Sales']-$metrics['Supplier costs'];
        $metrics['Cash after obligations']=$metrics['Cash']-$metrics['Supplier payables']-$metrics['Other obligations'];
        $dual=[]; $banks=[]; $pulse=[]; $rateContext=[]; $bookCash=null;
        if ($section==='dashboard') {
            $metrics['Total operational funds']=$metrics['Cash']+$metrics['Creditors Balance'];
            $partyNames=array_column($parties,'name','id');
            foreach ($totals as $row) {
                if (!str_starts_with($row['account'],'creditor:') || !(int)$row['native']) { continue; }
                $id=substr($row['account'],9);
                $creditorFunds[]=$row+['name'=>$partyNames[$id] ?? $names[$row['account']] ?? $row['account'],
                    'included'=>$row['native']>0 ? $row['report'] : Amounts::display(0,$prec[$view])];
            }
            $bookCash=Amounts::display(array_sum(array_column(array_filter($totals,fn($r)=>str_starts_with($r['account'],'cash:')),'base')),$prec[$info['base']]);
            // Show the exact saved units per base currency, including the actual effective date.
            foreach (array_unique([$view,...array_column($totals,'currency')]) as $currency) {
                if ($currency===$info['base']) { continue; }
                try { $rateContext[$currency]=$books->displayRate($currency,$asOf); } catch (DomainException) { /* Native amounts remain visible. */ }
            }
            $month=$this->rows("SELECT account,currency,SUM(native_minor) AS native,SUM(base_minor) AS base FROM ledger WHERE branch_id=? AND day BETWEEN ? AND ?
                AND account IN ('sales','service_cost','commission') GROUP BY account,currency",[$branch,date('Y-m-01'),date('Y-m-d')]);
            foreach ($month as &$m) { $m['base']=$bookView((int)$m['base']); } unset($m);
            $metrics['Sales this month']=-array_sum(array_column(array_filter($month,fn($r)=>$r['account']==='sales'),'base'));
            $metrics['Gross profit this month']=$metrics['Sales this month']-array_sum(array_column(array_filter($month,fn($r)=>$r['account']!=='sales'),'base'));
            // Dashboard cards: change against the same days of last month, sales count and margin.
            $lastStart=date('Y-m-01',strtotime('first day of last month'));
            $lastEnd=min(date('Y-m-t',strtotime($lastStart)),substr($lastStart,0,8).date('d'));
            $prior=-array_sum(array_map(fn($r)=>$bookView((int)$r['base']),$this->rows("SELECT currency,SUM(native_minor) AS native,SUM(base_minor) AS base
                FROM ledger WHERE branch_id=? AND day BETWEEN ? AND ? AND account='sales' GROUP BY currency",[$branch,$lastStart,$lastEnd])));
            $pulse=['change'=>$prior>0 ? (int)round(($metrics['Sales this month']-$prior)*100/$prior) : null,
                'margin'=>$metrics['Sales this month']>0 ? round($metrics['Gross profit this month']*100/$metrics['Sales this month'],1) : null,
                'count'=>(int)$this->rows("SELECT COUNT(*) AS n FROM documents d WHERE branch_id=? AND kind='sale' AND day BETWEEN ? AND ?
                    AND NOT EXISTS(SELECT 1 FROM documents x WHERE x.reversal_of=d.id)",[$branch,date('Y-m-01'),date('Y-m-d')])[0]['n']];
            // Each card also lists the real amount held or earned in every currency the branch uses.
            $used=array_values(array_unique([$view,...array_column($cash,'currency'),...array_column($parties,'currency')]));
            foreach (['Cash','Receivables','Supplier payables','Sales this month'] as $label) { $dual[$label]=array_fill_keys($used,0); }
            foreach ($totals as $t) {
                $n=(int)$t['native'];
                match(explode(':',$t['account'])[0]) {
                    'cash'=>$dual['Cash'][$t['currency']]=($dual['Cash'][$t['currency']] ?? 0)+$n,
                    'customer'=>$dual['Receivables'][$t['currency']]=($dual['Receivables'][$t['currency']] ?? 0)+max(0,$n),
                    'supplier'=>$dual['Supplier payables'][$t['currency']]=($dual['Supplier payables'][$t['currency']] ?? 0)+max(0,-$n),
                    default=>null
                };
            }
            foreach ($month as $r) { if ($r['account']==='sales') { $dual['Sales this month'][$r['currency']]=($dual['Sales this month'][$r['currency']] ?? 0)-(int)$r['native']; } }
            // The currency breakdown leaves out currencies with nothing in any column.
            $pulse['currencies']=array_values(array_filter(array_unique(array_merge(...array_values(array_map('array_keys',$dual)))),fn($c)=>array_filter(array_column($dual,$c))));
            foreach ($dual as &$byCurrency) { foreach ($byCurrency as $c=>&$v) { $v=Amounts::display($v,$prec[$c]); } unset($v); } unset($byCurrency);
            // One row per bank or safe, including ones with no movements yet.
            $byAccount=array_column($totals,null,'account');
            foreach ($cash as $a) {
                $t=$byAccount['cash:'.$a['id']] ?? null;
                $banks[]=$a+['balance'=>$t['amount'] ?? Amounts::display(0,$prec[$a['currency']]),'report'=>$t['report'] ?? Amounts::display(0,$prec[$view])];
            }
        }
        foreach ($metrics as $label=>&$v) {
            $v=$board && $missingRates && in_array($label,['Cash','Creditors Balance','Total operational funds','Receivables','Supplier payables','Other obligations','Cash after obligations'],true)?'—':Amounts::display($v,$prec[$view]);
        } unset($v);
        $doc=$query->getInt('doc') ? ($this->rows('SELECT d.*,EXISTS(SELECT 1 FROM documents x WHERE x.reversal_of=d.id) AS voided,u.name AS staff,n.label,cp.address,cp.contact,cp.registration FROM documents d JOIN users u ON u.id=d.user_id LEFT JOIN document_numbers n ON n.document_id=d.id JOIN branches b ON b.id=d.branch_id LEFT JOIN company_profiles cp ON cp.company_id=b.company_id WHERE d.branch_id=? AND d.id=?',[$branch,$query->getInt('doc')])[0] ?? null) : null;
        // Open items are costly to work out, so only the dashboard and operation forms read them.
        $board=$section==='dashboard';
        $recentFilter=($query->all()['recent'] ?? '')==='sales' ? 'sales' : 'all';
        $aging=[];
        if ($board) {
            $aging=$this->rows('SELECT * FROM open_items WHERE branch_id=? AND outstanding_minor<>0 ORDER BY due,id',[$branch]);
        } elseif ($section==='post' && !$preview && !$payment) {
            // The form's linked-document picker only uses these account types; sales and transfers do not need ageing.
            $openKind=match($f['kind'] ?? $r->query->get('task','')) {
                'receipt','customer_refund'=>'customer:', 'supplier_payment','supplier_refund'=>'supplier:',
                'salary_payment'=>'employee:', 'repayment'=>'creditor:', default=>null,
            };
            if (($f['kind'] ?? $r->query->get('task',''))==='supplier_payment' && $canKind('repayment')) {
                $aging=$this->rows("SELECT * FROM open_items WHERE branch_id=? AND (account LIKE 'supplier:%' OR account LIKE 'creditor:%') AND outstanding_minor<>0 ORDER BY due,id",[$branch]);
            } elseif ($openKind!==null) {
                $aging=$this->rows('SELECT * FROM open_items WHERE branch_id=? AND account LIKE ? AND outstanding_minor<>0 ORDER BY due,id',[$branch,$openKind.'%']);
            }
        }
        if ($board) {
            // Customers and suppliers pay on account, so the dashboard applies every payment and credit to the oldest unpaid items first.
            // Customers owe us on the debit side; suppliers, lenders and staff are owed on the credit side. Excess payments are not unpaid items.
            $side=fn(array $o):int=>str_starts_with($o['account'],'customer:') ? 1 : -1;
            $credit=[];
            foreach ($aging as $o) { $key=$o['account'].'|'.$o['currency']; if ((int)$o['outstanding_minor']*$side($o)<0) { $credit[$key]=($credit[$key] ?? 0)+abs((int)$o['outstanding_minor']); } }
            $unpaid=[];
            foreach ($aging as $o) {
                $key=$o['account'].'|'.$o['currency']; $sign=$side($o); $n=(int)$o['outstanding_minor']*$sign;
                if ($n<=0) { continue; }
                $used=min($n,$credit[$key] ?? 0); $credit[$key]=($credit[$key] ?? 0)-$used;
                if ($n>$used) { $unpaid[]=['outstanding_minor'=>($n-$used)*$sign]+$o; }
            }
            $aging=$unpaid;
        }
        foreach ($aging as &$item) { $item['amount']=Amounts::display($item['outstanding_minor'],$prec[$item['currency']]); } unset($item);
        $trend=[]; $owe=[]; $buckets=[];
        if ($board) {
            // Six months of sales and gross profit for the trend chart.
            for ($i=5;$i>=0;$i--) { $trend[date('Y-m',strtotime("first day of -$i month"))]=['sales'=>0,'profit'=>0]; }
            foreach ($this->rows("SELECT substr(day,1,7) AS m,account,currency,SUM(native_minor) AS native,SUM(base_minor) AS base FROM ledger
                WHERE branch_id=? AND day BETWEEN ? AND ? AND account IN ('sales','service_cost','commission') GROUP BY 1,2,3",[$branch,array_key_first($trend).'-01',date('Y-m-d')]) as $r) {
                $v=$bookView((int)$r['base']);
                if ($r['account']==='sales') { $trend[$r['m']]['sales']-=$v; }
                $trend[$r['m']]['profit']-=$v;
            }
            // Net posted movement in bank and safe accounts, including opening entries.
            foreach ($this->rows("SELECT substr(day,1,7) AS m,SUM(base_minor) AS net FROM ledger
                WHERE branch_id=? AND day BETWEEN ? AND ? AND account LIKE 'cash:%' GROUP BY 1",
                [$branch,array_key_first($trend).'-01',date('Y-m-d')]) as $row) {
                $trend[$row['m']]['net']=$bookView((int)$row['net']);
            }
            $top=max(1,...array_column($trend,'sales'));
            $scale=max(1,...array_map(static fn($t)=>max(abs($t['sales']),abs($t['net'] ?? 0)),array_values($trend)));
            $short=function(int $minor) use ($prec,$view):string {
                $n=$minor/10**$prec[$view];
                return abs($n)>=1e6 ? round($n/1e6,1).'M' : (abs($n)>=1e3 ? round($n/1e3,1).'K' : (string)round($n));
            };
            foreach ($trend as $m=>&$t) {
                $net=$t['net'] ?? 0;
                $t['netAmount']=Amounts::display($net,$prec[$view]);
                $t['salesWidth']=round(abs($t['sales'])*100/$scale,2);
                $t['netWidth']=round(abs($net)*100/$scale,2);
                $t+=['month'=>date('M',strtotime("$m-01")),'height'=>round(max(0,$t['sales'])*100/$top),'inner'=>round(max(0,min($t['sales'],$t['profit']))*100/$top),
                    'label'=>$short($t['sales']),'amount'=>Amounts::display($t['sales'],$prec[$view]),'gain'=>Amounts::display($t['profit'],$prec[$view])];
            } unset($t);
            // Who owes the most and whom we owe the most, with the oldest unpaid due date.
            $partyNames=[]; foreach ($parties as $p) { $partyNames[$p['kind'].':'.$p['id']]=$p['name']; }
            $oldest=[]; foreach ($aging as $o) { $oldest[$o['account']] ??= $o['due']; }
            $owe=['customer'=>[],'supplier'=>[]];
            foreach ($totals as $t) {
                $code=explode(':',$t['account'])[0];
                if (!isset($owe[$code]) || !(int)$t['native']) { continue; }
                $v=$balanceView($t['currency'],(int)$t['native']);
                if ($v===null) { continue; }
                $v=$code==='supplier' ? -$v : $v;
                if ($v<=0) { continue; }
                $due=$oldest[$t['account']] ?? null;
                $owe[$code][]=['account'=>$t['account'],'name'=>$partyNames[$t['account']] ?? $t['account'],'v'=>$v,'report'=>Amounts::display($v,$prec[$view]),
                    'amount'=>Amounts::display(abs((int)$t['native']),$prec[$t['currency']]),'currency'=>$t['currency'],
                    'late'=>$due && $due<date('Y-m-d') ? (int)((strtotime(date('Y-m-d'))-strtotime($due))/86400) : 0];
            }
            foreach ($owe as &$list) { usort($list,fn($a,$b)=>$b['v']<=>$a['v']); $list=array_slice($list,0,5); } unset($list);
            // Receivables by days past due, netted as in the aging report and converted at each account's balance rate.
            foreach (['Not yet due','1–30 days','31–60 days','61–90 days','Over 90 days'] as $label) { $buckets[$label]=['v'=>0]; }
            foreach ((new Reports($this->db))->aging($branch,date('Y-m-d')) as $row) {
                if (!str_starts_with($row['account'],'customer:') || $row['total']<=0) { continue; }
                foreach (array_keys($buckets) as $k=>$label) { $buckets[$label]['v']+=$balanceView($row['currency'],(int)$row['buckets'][$k]) ?? 0; }
            }
            $sum=max(1,array_sum(array_column($buckets,'v')));
            foreach ($buckets as &$b) { $b+=['share'=>round($b['v']*100/$sum,1),'amount'=>Amounts::display($b['v'],$prec[$view])]; } unset($b);
        }
        $schedule=!$board ? [] : $this->rows("SELECT s.*,p.name,p.currency FROM schedules s JOIN documents d ON d.id=s.document_id JOIN entries e ON e.document_id=d.id
            JOIN parties p ON e.account='creditor:'||p.id WHERE d.branch_id=? AND NOT EXISTS(SELECT 1 FROM documents x WHERE x.reversal_of=d.id) ORDER BY s.due",[$branch]);
        // Repayments settle installments in due order; only installments not yet covered stay on the list.
        $paid=!$board ? [] : array_column($this->rows("SELECT id,abs(original_minor)-abs(outstanding_minor) AS paid FROM open_items WHERE branch_id=? AND kind IN ('liability','loan')",[$branch]),'paid','id');
        $planned=[];
        foreach ($schedule as $i=>&$item) {
            $planned[$item['document_id']]=($planned[$item['document_id']] ?? 0)+$item['amount_minor'];
            if ($planned[$item['document_id']]<=($paid[$item['document_id']] ?? 0)) { unset($schedule[$i]); continue; }
            $item['amount']=Amounts::display($item['amount_minor'],$prec[$item['currency']]);
        } unset($item);
        $recentSales=$board && $recentFilter==='sales' ? $this->rows("SELECT d.id,d.kind,d.day,d.reference,n.label,
            MAX(p.name) AS customer,MAX(CASE WHEN p.id IS NOT NULL THEN e.currency END) AS customer_currency,
            SUM(CASE WHEN p.id IS NOT NULL THEN e.native_minor ELSE 0 END) AS customer_native,d.details,
            -SUM(CASE WHEN e.account='sales' THEN e.base_minor ELSE 0 END) AS revenue,
            SUM(CASE WHEN e.account IN ('service_cost','commission') THEN e.base_minor ELSE 0 END) AS cost
            FROM documents d JOIN entries e ON e.document_id=d.id
            LEFT JOIN document_numbers n ON n.document_id=d.id
            LEFT JOIN parties p ON p.id=CAST(substr(e.account,10) AS INTEGER) AND p.branch_id=d.branch_id AND e.account='customer:'||p.id
            WHERE d.id IN (SELECT s.id FROM documents s WHERE s.branch_id=? AND s.kind IN ('sale','reissue','refund')
            AND s.reversal_of IS NULL AND NOT EXISTS(SELECT 1 FROM documents x WHERE x.reversal_of=s.id) ORDER BY s.id DESC LIMIT 8)
            GROUP BY d.id ORDER BY d.id DESC",[$branch]) : [];
        // Historical profit uses the posted reporting value in every display currency.
        $saleIds=array_map('intval',array_column($recentSales,'id'));
        $saleValue=[];
        foreach ($saleIds ? $this->rows("SELECT document_id,account,currency,SUM(native_minor) AS native,SUM(base_minor) AS base FROM entries
            WHERE document_id IN (".implode(',',$saleIds).") AND account IN ('sales','service_cost','commission') GROUP BY 1,2,3") : [] as $e) {
            $saleValue[$e['document_id']][$e['account']]=($saleValue[$e['document_id']][$e['account']] ?? 0)+$bookView((int)$e['base']);
        }
        if ($board && $conversionFailed) {
            $this->addFlash('error','The selected currency could not be used for dashboard totals. Showing the reporting currency instead. Check the saved rate.');
            return $this->redirectToRoute('office',['branch'=>$link,'section'=>'dashboard','in'=>$info['base'],'recent'=>$recentFilter]);
        }
        foreach ($recentSales as &$sale) {
            $revenue=-($saleValue[$sale['id']]['sales'] ?? 0); $cost=($saleValue[$sale['id']]['service_cost'] ?? 0)+($saleValue[$sale['id']]['commission'] ?? 0);
            $sale['margin']=Amounts::display($revenue-$cost,$prec[$view]);
            $sale['total']=Amounts::display($revenue,$prec[$view]);
            $sale['price']=$sale['customer_currency'] ? Amounts::display((int)$sale['customer_native'],$prec[$sale['customer_currency']]).' '.$sale['customer_currency'] : '—';
        } unset($sale);
        // A compact branch-scoped register of active, recently recorded documents.
        // Use the printed document number; voids and reversals remain in the general ledger.
        $recentTransactions=$board && $recentFilter==='all' ? $this->rows("SELECT d.id,d.day,d.kind,d.reference,n.label,u.name AS staff
            FROM documents d JOIN users u ON u.id=d.user_id LEFT JOIN document_numbers n ON n.document_id=d.id
            WHERE d.branch_id=? AND d.reversal_of IS NULL
            AND NOT EXISTS(SELECT 1 FROM documents x WHERE x.reversal_of=d.id AND x.branch_id=d.branch_id)
            ORDER BY d.id DESC LIMIT 8",[$branch]) : [];
        if ($recentTransactions) {
            $ids=array_map('intval',array_column($recentTransactions,'id'));
            $movements=[];
            foreach ($this->rows("SELECT e.document_id,e.account,e.currency,e.native_minor FROM entries e
                JOIN documents d ON d.id=e.document_id WHERE d.branch_id=? AND e.document_id IN (".implode(',',$ids).")
                ORDER BY e.id",[$branch]) as $entry) {
                $movements[$entry['document_id']][]=$entry;
            }
            foreach ($recentTransactions as &$transaction) {
                // Show one identifiable posted account movement, not a sum of the two sides of a journal.
                $preferred=match($transaction['kind']) {
                    'sale','reissue','refund','receipt','customer_refund','profit_share_credit'=>['customer:'],
                    'supplier_payment','supplier_refund'=>['supplier:'],
                    'liability','loan','repayment'=>['creditor:'],
                    'payroll','salary_payment'=>['employee:'],
                    'advance','recovery'=>['advance:','employee:'],
                    'asset_opening','asset_purchase'=>['asset:'],
                    'asset_depreciation'=>['asset_depreciation:'],
                    'opening_party'=>['customer:','supplier:','creditor:'],
                    default=>['cash:'],
                };
                $row=null;
                foreach ($preferred as $prefix) {
                    foreach ($movements[$transaction['id']] ?? [] as $entry) {
                        if (str_starts_with($entry['account'],$prefix)
                            && ($transaction['kind']!=='transfer' || (int)$entry['native_minor']<0)) { $row=$entry; break 2; }
                    }
                }
                if (!$row && $transaction['kind']==='balance_transfer') {
                    foreach ($movements[$transaction['id']] ?? [] as $entry) {
                        if ((int)$entry['native_minor']<0 && isset($names[$entry['account']])) { $row=$entry; break; }
                    }
                }
                if ($row) {
                    $transaction['account_name']=$names[$row['account']] ?? $row['account'];
                    $transaction['movement']=Amounts::display(abs((int)$row['native_minor']),$prec[$row['currency']]);
                    $transaction['movement_currency']=$row['currency'];
                    $transaction['movement_side']=(int)$row['native_minor']<0?'Cr':'Dr';
                }
            } unset($transaction);
        }
        $pending=$section==='dashboard' && $info['role']!=='viewer' ? $this->rows("SELECT r.*,u.name FROM requests r JOIN users u ON u.id=r.requested_by
            WHERE r.branch_id=? AND r.state='pending' AND (r.requested_by=? OR CAST(? AS INTEGER)=1) ORDER BY r.id",[$branch,$u['id'],$u['is_admin']]) : [];
        foreach ($pending as &$req) { $req['values']=json_decode($req['payload'],true); } unset($req);
        $services=$this->rows('SELECT name FROM service_categories ORDER BY name');
        if ($doc && in_array($doc['kind'],Corrections::IMPORTS,true) ) {
            $entry=$this->rows('SELECT native_minor FROM entries WHERE document_id=? ORDER BY id LIMIT 1',[$doc['id']]);
            if ($entry) { $doc['import_amount']=Amounts::format(abs((int)$entry[0]['native_minor']),2); }
        }
        if ($doc) { $doc['details']=json_decode($doc['details'],true); }
        if ($doc) {
            $doc['profit_share_locked']=(bool)$this->rows('SELECT close_id FROM profit_share_allocations WHERE obligation_id=? UNION SELECT close_id FROM profit_share_dependencies s WHERE s.document_id=? AND NOT EXISTS(SELECT 1 FROM profit_share_cancellations c WHERE c.close_id=s.close_id)',[$doc['id'],$doc['id']]);
            $doc['account_movements']=[];
            foreach ($this->rows('SELECT account,currency,SUM(native_minor) AS native FROM entries WHERE document_id=? GROUP BY account,currency',[$doc['id']]) as $entry) {
                $role=explode(':',$entry['account'])[0];
                if (!in_array($role,['customer','supplier','cash','creditor','employee','advance','asset','asset_depreciation'],true)) { continue; }
                $doc['account_movements'][]=['role'=>$role,'name'=>$names[$entry['account']] ?? $entry['account'],'amount'=>Amounts::display(abs((int)$entry['native']),$prec[$entry['currency']]),'currency'=>$entry['currency'],'native'=>(int)$entry['native']];
            }
        }
        // Sales show their profit in the reporting currency: revenue less supplier cost on this document.
        if ($doc && in_array($doc['kind'],['sale','reissue','refund'],true)) {
            $show=function($v,$c) use ($prec) { try { return Amounts::display(Amounts::parse((string)$v,$prec[$c] ?? 2),$prec[$c] ?? 2); } catch (\DomainException) { return $v; } };
            // A refund with a penalty or agency fee shows the customer's net credit, never the fee.
            $doc['price']=$show(($doc['details']['credit'] ?? '') ?: ($doc['details']['amount'] ?? '0'),$doc['details']['source'] ?? '');
            $doc['cost']=$show(($doc['details']['cost'] ?? '') ?: '0',($doc['details']['cost_currency'] ?? '') ?: ($doc['details']['source'] ?? ''));
            $doc['posted_accounts']=[];
            foreach ($doc['account_movements'] as $movement) {
                if (in_array($movement['role'],['customer','supplier','creditor'],true)) { $doc['posted_accounts'][$movement['role']]=$movement; }
            }
            $doc['book_profit']=Amounts::display(-array_sum(array_map(fn($t)=>in_array($t['account'],['sales','service_cost','commission'],true) ? (int)$t['base'] : 0,$totals)),$prec[$info['base']]);
            $doc['profit']=Amounts::display(-array_sum(array_map(fn($t)=>in_array($t['account'],['sales','service_cost','commission'],true) ? $inView($t['currency'],(int)$t['native'],(int)$t['base']) : 0,$totals)),$prec[$view]);
        }
        if ($viewFailed) { return $retryView(); }
        if ($doc && in_array($query->get('download'),['invoice','document'],true)) {
            if ($doc['kind']==='sale' && !$doc['voided'] && !$doc['reversal_of']) { return $this->invoice($branch,$doc,$info,$prec,$r); }
            if ($query->get('download')==='invoice') { throw $this->createNotFoundException(); }
            return $this->voucher($branch,$doc,$info,$prec,$names,$r);
        }
        $sale=null;
        if ($doc && !$doc['voided'] && !$doc['reversal_of']) {
            if ($doc['kind']==='sale') { $sale=$this->saleBalance($branch,(int)$doc['id']); }
            if ($doc['kind']==='receipt' && $doc['related_id']) { $sale=$this->saleBalance($branch,(int)$doc['related_id']); }
        }
        $previewImpact=null;
        if ($preview && in_array($f['kind'] ?? '',['sale','reissue','refund'],true)) {
            $accountImpact=[]; $profit=0;
            foreach ($preview as $entry) {
                if (in_array($entry['account'],['sales','service_cost','commission'],true)) { $profit-=(int)$entry['base']; }
                $role=explode(':',$entry['account'])[0];
                if (!in_array($role,['customer','supplier','creditor'],true)) { continue; }
                $k=$entry['account'].'@'.$entry['currency'];
                $accountImpact[$k]??=['role'=>$role,'name'=>$names[$entry['account']] ?? $entry['account'],'currency'=>$entry['currency'],'native'=>0];
                $accountImpact[$k]['native']+=(int)$entry['native'];
            }
            foreach ($accountImpact as &$impact) { $impact['amount']=Amounts::display(abs($impact['native']),$prec[$impact['currency']]); } unset($impact);
            $previewImpact=['accounts'=>array_values($accountImpact),'profit'=>Amounts::display($profit,$prec[$info['base']]),'loss'=>$profit<0];
        }
        foreach ($preview ?? [] as $i=>$e) {
            $preview[$i]['native']=Amounts::display($e['native'],$prec[$e['currency']]);
            $preview[$i]['base']=Amounts::display($e['base'],$prec[$info['base']]);
        }
        return $this->render('office.html.twig',['branch'=>$link]+compact('pageSize','ledgerScope','breakdown','excluded','reviewRates','legacy','pendingTotals','booked','journalCards','docTotals','history','historyViews','sale','payment','section','info','metrics','dual','banks','parties','cash','fixedAssets','names','doc','lines','totals','prec','preview','previewImpact','f','aging','schedule','services','pending','back','duplicate')+['profile'=>$this->rows('SELECT p.* FROM company_profiles p JOIN branches b ON b.company_id=p.company_id WHERE b.id=?',[$branch])[0] ?? [],
            'creditorFunds'=>$creditorFunds,'rateContext'=>$rateContext,'bookCash'=>$bookCash,'missingRates'=>array_keys($missingRates),'recentFilter'=>$recentFilter,'recentSales'=>$recentSales,'recentTransactions'=>$recentTransactions,'pulse'=>$pulse,'trend'=>$trend,'owe'=>$owe,'buckets'=>$buckets,'adminTypes'=>Books::ADMIN_TYPES,'truncated'=>$truncated,'page'=>$page,'paging'=>$paging,'expenseCategories'=>Books::EXPENSE_CATEGORIES,
            // Reissues and refunds pick from ticket sales, tagged with their customer so the list narrows to the chosen one.
            'recentDocs'=>$section==='post' ? $this->rows('SELECT id,reference,day,json_extract(details,\'$.passenger\') AS passenger,json_extract(details,\'$.ticket\') AS ticket,(SELECT substr(e.account,10) FROM entries e WHERE e.document_id=d.id AND e.account LIKE \'customer:%\' LIMIT 1) AS customer
                FROM documents d WHERE branch_id=? AND reversal_of IS NULL AND NOT EXISTS(SELECT 1 FROM documents x WHERE x.reversal_of=d.id)'
                .(in_array($f['kind'] ?? $r->query->get('task'),['reissue','refund'],true) ? " AND kind IN ('sale','reissue')" : '').($permissions!==null ? ' AND kind IN ('.implode(',',array_map(fn($k)=>$this->db->quote($k),array_keys(array_filter(Books::TYPES,$canKind,ARRAY_FILTER_USE_KEY)))) . ')':'').' ORDER BY id DESC LIMIT 100',[$branch]) : [],
            'types'=>array_filter(Books::TYPES,$canKind,ARRAY_FILTER_USE_KEY),'key'=>(string)Uuid::v4(),'today'=>date('Y-m-d'),
            'staff'=>$section!=='report' ? [] : $this->rows('SELECT DISTINCT u.id,u.name FROM users u JOIN ledger l ON l.user_id=u.id WHERE branch_id=?',[$branch]),

        ]);
    }
}
