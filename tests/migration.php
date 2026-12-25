<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';
use App\Accounting\Migration;

$db=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$db->exec('PRAGMA foreign_keys=ON');
foreach (glob(dirname(__DIR__).'/database/*.sql') as $f) { $db->exec(file_get_contents($f)); }
$db->exec("INSERT INTO users(id,name,email,password,is_admin) VALUES (1,'Admin','local@test.invalid','unused',1);
INSERT INTO companies VALUES (1,'Test','USD'); INSERT INTO branches VALUES (1,1,'Sudan');
INSERT INTO rates VALUES (1,'SDG','2025-12-01','5650');");
function same($actual,$want): void { if ($actual!==$want) { throw new RuntimeException(json_encode([$actual,$want],JSON_UNESCAPED_UNICODE)); } }
function pass(string $what): void { echo "PASS $what\n"; }
$m=new Migration($db,1,1);
$count=fn()=>(int)$db->query('SELECT COUNT(*) FROM documents')->fetchColumn();
$balance=fn($a)=>(int)$db->query("SELECT COALESCE(SUM(native_minor),0) FROM ledger WHERE account=".$db->quote($a))->fetchColumn();

$accounts=Migration::template('accounts');
$transactions=Migration::template('transactions');
$check=$m->load([['transactions.csv',$transactions]],false);
same($check['ok'],false);
same(str_contains($check['results'][0]['message'],'is not set up'),true);
pass('a transaction naming a missing account fails the check');

$check=$m->load([['accounts.csv',$accounts],['transactions.csv',$transactions]],false);
same($check['ok'],true); same($count(),0); same((int)$db->query('SELECT COUNT(*) FROM parties')->fetchColumn(),0);
pass('a check saves nothing');

$saved=$m->load([['accounts.csv',$accounts],['transactions.csv',$transactions]],true);
same($saved['ok'],true); same($saved['documents'],6); same($count(),6);
same($balance('customer:1'),98000+60000-60000);
same($balance('supplier:2'),-155489-58000+58000);
pass('templates load accounts, openings with sides, a sale with ticket details, a receipt at an agreed rate and a payment');

same($m->load([['transactions.csv',$transactions]],true)['documents'],0); same($count(),6);
pass('loading the same file again is recognised and adds nothing');
// A file from before the commission column existed is recognised the same way.
$old=implode("\n",array_map(function(string $line) use ($transactions):string { $cells=str_getcsv($line); unset($cells[array_search('commission',str_getcsv(strtok(substr($transactions,3),"\n")),true)]); return implode(',',array_map(fn($c)=>'"'.str_replace('"','""',$c).'"',$cells)); },array_filter(explode("\n",substr($transactions,3)),'strlen')));
same(str_contains(strtok($old,"\n"),'commission'),false);
same($m->load([['transactions.csv',$old]],true)['documents'],0); same($count(),6);
pass('a file without the commission column is still recognised as already loaded');

$bad=str_replace('2026-01-07','2026-13-07',$transactions);
$result=$m->load([['transactions.csv',$bad]],true);
same($result['ok'],false); same($result['batch'],null); same($count(),6);
pass('one bad row stops the whole import');

$exported=$m->export('transactions');
$fresh=new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
foreach (glob(dirname(__DIR__).'/database/*.sql') as $f) { $fresh->exec(file_get_contents($f)); }
$fresh->exec("INSERT INTO users(id,name,email,password,is_admin) VALUES (1,'Admin','local@test.invalid','unused',1);
INSERT INTO companies VALUES (1,'Test','USD'); INSERT INTO branches VALUES (1,1,'Sudan'); INSERT INTO rates VALUES (1,'SDG','2025-12-01','5650');");
$copy=new Migration($fresh,1,1);
same($copy->load([['a.csv',$m->export('accounts')],['t.csv',$exported]],true)['documents'],6);
same($copy->export('transactions'),$exported);
pass('export loads into an empty system and exports the same file');

same($m->undo($saved['batch']),6);
same($balance('customer:1'),0); same($balance('supplier:2'),0);
try { $m->undo($saved['batch']); throw new RuntimeException('Expected rejection'); } catch (DomainException) {}
pass('a finished import can be cancelled once');

// The old system's statement export: header block, then description, rate, receipt, balance, credit, debit and date columns.
$row=fn(array $cells)=>implode(',',array_map(fn($v)=>'"'.$v.'"',array_replace(array_fill(0,23,''),$cells)));
$statement=implode("\n",[
    $row([0=>'Midnight Travel & Tourism']),
    $row([0=>'29/Nov/2026',3=>':',5=>'إلـى',6=>'01-Jan-2026',7=>':',9=>'في الفـتـرة مـن',11=>'Sample Customer',21=>':',22=>'الحـســـــاب']),
    $row([4=>'دولار امريكي',7=>':',9=>'الـعــمــلــة']),
    $row([0=>'100.00',17=>'الرصـيـد الإفـتـتـاحـي : ']),
    $row([0=>'الـبـيــان',8=>'سعر الصرف',10=>'الإيـصـال',12=>'الرصــيـــد',15=>'دائـــن',16=>'مــديــن',19=>'التـاريـخ']),
    $row([0=>' مبيعات تذاكـر Tarco Airline - USD لحساب Sample Customer -  - Tarco Airline - USD حجز/تذكرة رقم XYZ789 إسم المسافر AD Mr. JOHN DOE الوجهه KRT-JED',7=>'1.00',10=>'17',12=>'350.00',16=>'250.00',20=>'14-May-2026']),
    $row([0=>' إيداع بواسطة Sample Customer في حساب بنك الخرطوم',7=>'1.00',10=>'18',12=>'( 50.00 )',15=>'400.00',20=>'15-May-2026']),
    $row([15=>'400.00',16=>'250.00',19=>'الإجــمــالــي']),
    $row([0=>'( 50.00 )',18=>'الرصـيـد الختـامــي :']),
]);
$history=$m->load([['Statement.csv',$statement]],true,'customer','history');
same($history['ok'],true); same($history['documents'],3);
$ali=(int)$db->query("SELECT id FROM parties WHERE name='Sample Customer'")->fetchColumn();
same($balance("customer:$ali"),-5000);
$meta=json_decode($db->query("SELECT details FROM documents WHERE reference='Old #17'")->fetchColumn(),true);
same([$meta['pnr'],$meta['passenger'],$meta['route'],$meta['airline']],['XYZ789','AD Mr. JOHN DOE','KRT-JED','Tarco Airline - USD']);
pass('an old-system statement loads its opening balance and every line with ticket details, and the balance matches');

$mismatch=$m->load([['Statement.csv',str_replace('"( 50.00 )","","","","","",','"( 60.00 )","","","","","",',$statement)]],false,'customer','history');
same($mismatch['ok'],false);
// Arabic staff read the reason in Arabic, with the amounts kept.
$stack=new Symfony\Component\HttpFoundation\RequestStack();
$arabic=Symfony\Component\HttpFoundation\Request::create('/'); $arabic->setLocale('ar'); $stack->push($arabic);
$reasons=array_map(fn($x)=>(new App\Language($stack))->label($x['message']),array_filter($mismatch['results'],fn($x)=>!$x['ok']));
same($reasons!==[] && !array_filter($reasons,fn($t)=>preg_match('/[A-Za-z]{4,}/',preg_replace('/\d[\d,.]* [A-Z]{3}/','',$t))),true);
pass('a statement whose lines do not add up to its balances is rejected, with the reason in Arabic');

$m->undo($history['batch']);
$balanceOnly=$m->load([['Statement.csv',$statement]],true,'customer','balance');
same($balanceOnly['documents'],1); same($balance("customer:$ali"),-5000);
same((string)$db->query("SELECT day FROM documents ORDER BY id DESC LIMIT 1")->fetchColumn(),'2026-11-29');
pass('balance only posts the closing balance on the statement date');


// Synthetic extraction in the old report's layout and raw text order; do not commit customer PDFs.
$layout=<<<'TEXT'
      إلـى 23/Dec/2026 :         01-Jan-2026 :         في الفـتـرة مـن                                          DEMO :           الحـســـــاب
                                   :دوالر امبريكي          الـعــمــلــة
                                                                                                           0.00        الرصـيـد اإلفـتـتـاحـي :
                    الـبـيــان                      اإليـصـال سعر الصرف       الرصــيـــد     دائـــن       مــديــن            التـاريـخ
 مبيعات تذاكـر Demo Air لحساب DEMO
         حجز/تذكرة رقم XYZ789 إسم المسافر
                                                    4,200.00           32      1,377.00                    1,377.00          17-May-2026
                   TEST/PASSENGER MR
                          الوجهه CAI-AMS-CAI
     قيد رقم DEMO Refund - - 43                     4,820.00           43        909.00      468.00                           12-Jun-2026
                                                                                             468.00        1,377.00           اإلجــمــالــي
                                                                                                          909.00         الرصـيـد الختـامــي :
                                                                       1/1
TEXT;
$raw=<<<'TEXT'
اإليـصـال
DEMO لحساب Demo Air تذاكـر مبيعات
المسافر إسم XYZ789 رقم تذكرة/حجز
TEST/PASSENGER MR
CAI-AMS-CAI الوجهه
4,200.00 32 1,377.00 1,377.00 17-May-2026
DEMO Refund - - 43 رقم قيد 4,820.00 43 909.00 468.00 12-Jun-2026
اإلجــمــالــي
468.00 1,377.00
909.00 : الختـامــي الرصـيـد
1/1
TEXT;
$pdfRows=App\Accounting\LegacyStatementPdf::rows($layout,$raw);
same($pdfRows[0][2],'DEMO');
same($pdfRows[1][0],'USD');
same(array_slice($pdfRows[5],0,5),['17-May-2026','1,377.00','','1,377.00','32']);
same(array_slice($pdfRows[6],0,5),['12-Jun-2026','','468.00','909.00','43']);
$csv=implode("\n",array_map(fn($r)=>implode(',',array_map(fn($v)=>'"'.str_replace('"','""',$v).'"',$r)),$pdfRows));
$before=$count();
same($m->load([['demo.pdf',$csv]],false)['ok'],true);
same($count(),$before);
same($m->load([['demo.pdf',$csv]],true)['documents'],2);
$demo=(int)$db->query("SELECT id FROM parties WHERE name='DEMO'")->fetchColumn();
same($balance("customer:$demo"),90900);
same($m->load([['demo.pdf',$csv]],true)['documents'],0);
same($m->load([['same.csv',str_replace('DEMO Refund','Different refund note',$csv)]],true)['ok'],false);
same($balance("customer:$demo"),90900);
try { App\Accounting\LegacyStatementPdf::rows(str_replace('1,377.00           اإلج','1,378.00           اإلج',$layout),$raw); throw new RuntimeException('Expected rejection'); } catch (DomainException) {}
pass('legacy PDF rows preserve sides and wrapped descriptions, reconcile totals, preview without writes, and block duplicate format imports');

$legacyWindows=iconv('UTF-8','CP1256',"كشف حساب\n".$statement);
same(Migration::csvEncoding($legacyWindows),"كشف حساب\n".$statement);
same($m->load([['legacy.csv',$legacyWindows]],false,'customer','balance')['ok'],true);
pass('Arabic legacy Windows CSV is normalized before staging');

// A generated, non-customer PDF with the visual Arabic layout exercises the PHP decoder.
// This path does not run a system command, even when pdftotext is installed.
$sample=tempnam(sys_get_temp_dir(),'legacy-test-');
try {
    $pdf=base64_decode(file_get_contents(__DIR__.'/fixtures/legacy-php-demo.pdf.b64'),true);
    if ($pdf===false) { throw new RuntimeException('Invalid generated PDF fixture'); }
    file_put_contents($sample,$pdf);
    $native=App\Accounting\LegacyPhpPdf::read($sample);
    same($native[0][2],'DEMO-PDF');
    same($native[3][0],'100.00');
    same(array_slice($native[5],0,5),['17-May-2026','125.00','','125.00','32']);
    same(array_slice($native[6],0,5),['12-Jun-2026','','25.00','100.00','43']);
    $nativeCsv=App\Accounting\LegacyStatementPdf::convert($sample);
    $before=$count();
    same($m->load([['native.pdf',$nativeCsv]],false)['ok'],true);
    same($count(),$before);
    $import=$m->load([['native.pdf',$nativeCsv]],true);
    same($import['documents'],2);
    $id=(int)$db->query("SELECT id FROM parties WHERE name='DEMO-PDF'")->fetchColumn();
    same($balance("customer:$id"),10000);
    $details=json_decode($db->query("SELECT d.details FROM documents d JOIN entries e ON e.document_id=d.id WHERE d.reference='Old #32' AND e.account='customer:$id'")->fetchColumn(),true);
    same([$details['pnr'],$details['route'],$details['passenger']],['XYZ789','CAI-AMS-CAI','TEST/PASSENGER MR']);
    same($m->load([['native.pdf',$nativeCsv]],true)['documents'],0);
    same($m->undo($import['batch']),2);
    same($balance("customer:$id"),0);

    $config=new Smalot\PdfParser\Config();
    $cells=(new Smalot\PdfParser\Parser([],$config))->parseFile($sample)->getPages()[0]->getDataTm();
    foreach ($cells as &$cell) {
        if ($cell[1]==='25.00' && (float)$cell[0][5]>480) { $cell[1]='26.00'; break; }
    }
    unset($cell);
    try { App\Accounting\LegacyPhpPdf::rows([$cells]); throw new RuntimeException('Expected rejection'); } catch (DomainException) {}
    file_put_contents($sample,'%PDF-1.4 invalid');
    try { App\Accounting\LegacyStatementPdf::convert($sample); throw new RuntimeException('Expected rejection'); } catch (DomainException) {}
    pass('native PHP PDF import verifies bilingual text, exact balances, preview, repeat, reversal and malformed PDF rejection');
} finally { unlink($sample); }

// The old export continues without a heading and groups multiple movements under one receipt.
$sample=tempnam(sys_get_temp_dir(),'legacy-multipage-');
try {
    file_put_contents($sample,base64_decode(file_get_contents(__DIR__.'/fixtures/legacy-multipage-demo.pdf.b64'),true));
    $native=App\Accounting\LegacyPhpPdf::read($sample);
    same(count($native),10); same($native[3][0],'190.00');
    $csv=App\Accounting\LegacyStatementPdf::convert($sample);
    $before=$count();
    $result=$m->load([['multi.pdf',$csv]],false);
    same($result['ok'],true); same($result['documents'],5); same($count(),$before);
    $result=$m->load([['multi.pdf',$csv]],true);
    same($result['ok'],true); same($result['documents'],5);
    $id=(int)$db->query("SELECT id FROM parties WHERE name='DEMO-MULTI'")->fetchColumn();
    same($balance("customer:$id"),19000);
    same((int)$db->query("SELECT count(*) FROM documents d JOIN entries e ON e.document_id=d.id WHERE d.reference='Old #42' AND e.account='customer:$id'")->fetchColumn(),3);
    $repeat=$m->load([['multi.pdf',$csv]],true);
    same($repeat['ok'],true); same($repeat['documents'],0);
    same($m->load([['another.csv',str_replace('Demo other row','Other description',$csv)]],true)['ok'],false);
    same($balance("customer:$id"),19000);
    $decoded=(new Smalot\PdfParser\Parser())->parseFile($sample)->getPages();
    $cells=array_map(fn($p)=>$p->getDataTm(),$decoded);
    try { App\Accounting\LegacyPhpPdf::rows([$cells[1]]); throw new RuntimeException('Expected missing-heading rejection'); } catch (DomainException) {}
    try { App\Accounting\LegacyPhpPdf::rows([$cells[0]]); throw new RuntimeException('Expected missing-page rejection'); } catch (DomainException) {}
    same($m->undo($result['batch']),5);
    same($balance("customer:$id"),0);
    pass('headerless continuation pages, repeated receipt numbers, identical rows and exact re-import/cancellation');
} finally { unlink($sample); }

// Synthetic large-value bank statement; same positioned layout as the old export, no customer data.
$sample=tempnam(sys_get_temp_dir(),'legacy-wrap-');
try {
    file_put_contents($sample,base64_decode(file_get_contents(__DIR__.'/fixtures/legacy-php-demo.pdf.b64'),true));
    $cells=(new Smalot\PdfParser\Parser())->parseFile($sample)->getPages()[0]->getDataTm();
    $cells[5][1]='ينادوس هينج';
    $cells[21][1]='20,000,000.00';
    $cells[22][1]='20,000,000.0';
    $cells[27][1]='( 10,000,000.33';
    $cells[28][1]='30,000,000.3';
    $cells[31][1]='30,000,000.';
    $cells[32][1]='20,000,000.';
    $cells[33][1]='( 10,000,000.33 )';
    foreach ([32=>'00',31=>'33',28=>'3',27=>')',22=>'0'] as $i=>$tail) {
        $second=$cells[$i]; $second[1]=$tail;
        $cells[$i][0][5]=(float)$cells[$i][0][5]+5.75;
        $second[0][5]=(float)$second[0][5]-5.75;
        array_splice($cells,$i+1,0,[$second]);
    }
    $rows=App\Accounting\LegacyPhpPdf::rows([$cells]);
    same(array_slice($rows[5],1,3),['20,000,000.00','','20,000,000.00']);
    same(array_slice($rows[6],1,3),['','30,000,000.33','( 10,000,000.33)']);
    $csv=implode("\n",array_map(fn($r)=>implode(',',array_map(fn($v)=>'"'.str_replace('"','""',$v).'"',$r)),$rows));
    $db->exec("INSERT INTO cash_accounts(company_id,branch_id,name,kind,currency) VALUES
        (1,1,'Existing bank','bank','SDG'),(1,1,'Existing safe','safe','SDG'),(1,1,'Wrong currency bank','bank','USD')");
    $bank=(int)$db->query("SELECT id FROM cash_accounts WHERE name='Existing bank'")->fetchColumn();
    $safe=(int)$db->query("SELECT id FROM cash_accounts WHERE name='Existing safe'")->fetchColumn();
    $wrong=(int)$db->query("SELECT id FROM cash_accounts WHERE name='Wrong currency bank'")->fetchColumn();
    foreach ([['bank',0],['safe',$bank],['bank',$wrong],['customer',$bank]] as [$kind,$id]) {
        try { $m->load([['wrapped.pdf',$csv]],false,$kind,'history',$id); throw new RuntimeException('Expected destination rejection'); } catch (DomainException) {}
    }
    try { $m->load([['wrapped.pdf',$csv],['second.pdf',$csv]],false,'bank','history',$bank); throw new RuntimeException('Expected multiple-file rejection'); } catch (DomainException) {}
    $before=$count();
    same($m->load([['wrapped.pdf',$csv]],false,'bank','history',$bank)['ok'],true);
    same($count(),$before);
    $import=$m->load([['wrapped.pdf',$csv]],true,'bank','history',$bank);
    same($import['documents'],2); same($balance("cash:$bank"),-1000000033);
    same($m->load([['wrapped.pdf',$csv]],true,'bank','history',$bank)['documents'],0);
    same($m->load([['wrapped.pdf',$csv]],true,'bank','balance',$bank)['ok'],false);
    same($m->undo($import['batch']),2); same($balance("cash:$bank"),0);
    // A separate cash safe receives a balance-only import, not the same history again.
    $import=$m->load([['safe.csv',str_replace('DEMO-PDF','DEMO-SAFE',$csv)]],true,'safe','balance',$safe);
    same($import['documents'],1); same($balance("cash:$safe"),-1000000033);
    same($m->load([['safe.csv',$csv]],true,'safe','history',$safe)['ok'],false);
    same($m->undo($import['batch']),1); same($balance("cash:$safe"),0);
    pass('wrapped monetary PDF cells, negative bank history, explicit destinations, cash safe balance, duplicate protection and reversal');
} finally { unlink($sample); }

// Large legacy numbers can split before the decimal point, as well as across three lines.
// A totals-only final page is valid, but no source amount may be silently adjusted.
$sample=tempnam(sys_get_temp_dir(),'legacy-billion-');
try {
    file_put_contents($sample,base64_decode(file_get_contents(__DIR__.'/fixtures/legacy-php-demo.pdf.b64'),true));
    $cells=(new Smalot\PdfParser\Parser())->parseFile($sample)->getPages()[0]->getDataTm();
    $cells[21][1]='2,000,000,000.00';
    $cells[22][1]='2,000,000,00';
    $cells[27][1]='(';
    $cells[28][1]='3,234,567,89';
    $cells[31][1]='3,234,567,89';
    $cells[32][1]='2,000,000,00';
    $cells[33][1]='( 1,234,567,890.00 )';
    foreach ([32=>'0.00',31=>'0.00',28=>'0.00',22=>'0.00'] as $i=>$tail) {
        // Insert larger indices first, except the balance which is inserted separately below.
        if ($i===22) { continue; }
        $second=$cells[$i]; $second[1]=$tail;
        $cells[$i][0][5]=(float)$cells[$i][0][5]+5.75;
        $second[0][5]=(float)$second[0][5]-5.75;
        array_splice($cells,$i+1,0,[$second]);
    }
    $balanceCell=$cells[27]; $balanceCell[0][5]=496; $balanceCell[1]='1,234,567,890.00';
    $cells[27][0][5]=507.5;
    $close=$balanceCell; $close[0][5]=484.5; $close[1]=')';
    array_splice($cells,28,0,[$balanceCell,$close]);
    $second=$cells[22]; $second[1]='0.00'; $cells[22][0][5]=537.75; $second[0][5]=526.25;
    array_splice($cells,23,0,[$second]);
    // A numeric final fragment of a description can sit slightly inside the rate column.
    $fragment=$cells[19]; $fragment[0][4]=206.4; $fragment[0][5]=520.5; $fragment[1]='5';
    array_splice($cells,19,0,[$fragment]);
    $totalAt=array_search('يــلاــمــجلإا',array_column($cells,1),true);
    $footer=end($cells);
    $page1=array_slice($cells,0,$totalAt); $footer[1]='1/2'; $page1[]=$footer;
    $page2=array_slice($cells,$totalAt); $page2[count($page2)-1][1]='2/2';
    $rows=App\Accounting\LegacyPhpPdf::rows([$page1,$page2]);
    same(array_slice($rows[5],1,3),['2,000,000,000.00','','2,000,000,000.00']);
    same(array_slice($rows[6],1,3),['','3,234,567,890.00','(1,234,567,890.00)']);
    same(str_ends_with($rows[5][5],'5'),true);
    // Same visual report can clip a closing parenthesis when the opening one occupies its own line.
    foreach ($page1 as $i=>$cell) {
        if ($cell[1]===')') { unset($page1[$i]); break; }
    }
    foreach ($page1 as &$cell) {
        if (in_array($cell[1],['(','1,234,567,890.00'],true)) { $cell[0][5]=$cell[1]==='('?501.75:490.25; }
    }
    unset($cell);
    same(App\Accounting\LegacyPhpPdf::rows([array_values($page1),$page2]),$rows);
    foreach ($page2 as &$cell) { if ($cell[1]==='( 1,234,567,890.00 )') { $cell[1]='( 1,234,567,890.02 )'; } }
    unset($cell);
    try { App\Accounting\LegacyPhpPdf::rows([array_values($page1),$page2]); throw new RuntimeException('Expected closing mismatch rejection'); }
    catch (DomainException $e) { same($e->getMessage(),App\Accounting\LegacyPhpPdf::CLOSING_MISMATCH); }
    pass('billion-value wrapped PDF, clipped parenthesis, overflow description, totals-only final page and strict closing reconciliation');
} finally { unlink($sample); }

// One legacy party may have different currency ledgers and matching receipt references.
// The existing account stays untouched; the second currency gets a distinct ID and visible name.
$dual=fn(string $name,string $currency)=>implode("\n",[
    "23/Dec/2026,01-Jan-2026,$name,الحساب",
    "$currency,العملة",
    '0.00,الرصيد الافتتاحي',
    '2500.00,الرصيد الختامي',
    'التاريخ,مدين,دائن,الرصيد,الايصال,البيان,سعر الصرف',
    '2026-05-30,5000.00,,5000.00,1,Demo receipt,1.00',
    '2026-07-04,,2500.00,2500.00,83,Demo payment,1.00'
]);
$sdg=[['demo-sdg.csv',$dual('Dual demo','SDG')]];
$usd=[['demo-usd.csv',$dual('Dual demo','USD')]];
$before=$count();
same($m->load(array_merge($sdg,$usd),false,'customer','history')['ok'],true);
same($count(),$before);
same((int)$db->query("SELECT count(*) FROM parties WHERE name LIKE 'Dual demo%'")->fetchColumn(),0);
$savedSdg=$m->load($sdg,true,'customer','history');
same($savedSdg['documents'],2);
$sdgId=(int)$db->query("SELECT id FROM parties WHERE name='Dual demo' AND currency='SDG'")->fetchColumn();
$check=$m->load($usd,false,'customer','history');
same($check['ok'],true); same($check['results'][0]['message'],'New account · Dual demo (USD)');
same($balance("customer:$sdgId"),250000);
$savedUsd=$m->load($usd,true,'customer','history');
same($savedUsd['documents'],2);
$usdId=(int)$db->query("SELECT id FROM parties WHERE name='Dual demo (USD)' AND currency='USD'")->fetchColumn();
same($balance("customer:$usdId"),250000); same($balance("customer:$sdgId"),250000);
same($m->load($sdg,true,'customer','history')['documents'],0);
same($m->load($usd,true,'customer','history')['documents'],0);
same($m->load([['changed.csv',str_replace('Demo receipt','Changed receipt',$usd[0][1])]],true,'customer','history')['ok'],false);
same($m->undo($savedUsd['batch']),2);
same($balance("customer:$usdId"),0); same($balance("customer:$sdgId"),250000);
// A pre-existing qualified name using the wrong currency must fail without posting against either account.
$db->exec("INSERT INTO parties(branch_id,kind,name,currency) VALUES (1,'supplier','Conflict demo','SDG'),(1,'supplier','Conflict demo (USD)','AED')");
$before=$count();
$blocked=$m->load([['wrong.csv',$dual('Conflict demo','USD')]],true,'supplier','history');
same($blocked['ok'],false); same($count(),$before);
same((int)$db->query("SELECT COUNT(*) FROM parties WHERE name LIKE 'Conflict demo%'")->fetchColumn(),2);
pass('same-name currencies get separate ledger IDs; shared receipt references, batch preview, duplicate protection and independent reversal');

// The type correction of an imported account keeps the ID and historical rate,
// reverses originals, copies exact lines, and keeps import cancellation working.
$sample=[['type.csv',$dual('Type correction','SDG')]];
$batch=$m->load($sample,true,'customer','history');
same($batch['documents'],2);
$id=(int)$db->query("SELECT id FROM parties WHERE name='Type correction'")->fetchColumn();
$old=$db->query("SELECT * FROM parties WHERE id=$id")->fetch(PDO::FETCH_ASSOC);
$given=$db->query("SELECT e.document_id,e.currency,e.native_minor,e.base_minor,e.rate FROM entries e WHERE account='customer:$id' ORDER BY document_id")->fetchAll(PDO::FETCH_ASSOC);
$before=$count();
$db->exec('BEGIN IMMEDIATE');
$result=(new App\Accounting\AccountTypeCorrection($db,1))->change($old,'supplier','Type correction','Supplier','Wrong type');
$db->prepare("INSERT INTO audit_events(user_id,action,detail) VALUES(1,'Edit account',?)")->execute([json_encode($result,JSON_THROW_ON_ERROR)]);
$db->exec('COMMIT');
same($count(),$before+4);
same($balance("customer:$id"),0); same($balance("supplier:$id"),250000);
same($db->query("SELECT kind FROM parties WHERE id=$id")->fetchColumn(),'supplier');
foreach ($given as $e) {
    $replacement=$result['replacements'][$e['document_id']];
    $line=$db->query("SELECT currency,native_minor,base_minor,rate FROM entries WHERE document_id=$replacement AND account='supplier:$id'")->fetch(PDO::FETCH_ASSOC);
    unset($e['document_id']); same($line,$e);
}
same((int)$db->query("SELECT COUNT(*) FROM (SELECT document_id FROM entries GROUP BY document_id HAVING SUM(base_minor)<>0)")->fetchColumn(),0);
$before=$count();
same($m->load($sample,true,'supplier','history')['documents'],0);
same($m->load($sample,true,'customer','history')['ok'],false);
same($count(),$before);
same($m->undo($batch['batch']),2);
same($balance("supplier:$id"),0);
same($balance("customer:$id"),0);
pass('account type correction preserves exact foreign amounts, posting dates and audit; prevents duplicate statement import and keeps cancellation working');

// Linked/native live transaction must not allow type changes, even with a valid reason.
$db->exec("INSERT INTO parties(branch_id,kind,name,currency) VALUES(1,'customer','Live account','USD')");
$live=(int)$db->lastInsertId();
(new App\Accounting\Books($db,1,1))->transact(['kind'=>'opening_party','customer'=>(string)$live,'currency'=>'USD','amount'=>'50','day'=>'2026-01-01','reference'=>'Live balance','request_key'=>(string)Symfony\Component\Uid\Uuid::v4()]);
$before=$count(); $original=$db->query('SELECT * FROM parties WHERE id='.$live)->fetch(PDO::FETCH_ASSOC);
$db->exec('BEGIN IMMEDIATE');
try {
    (new App\Accounting\AccountTypeCorrection($db,1))->change($original,'supplier','No change','','Wrong type');
    throw new RuntimeException('Expected refusal for live activity');
} catch (DomainException $e) {
    $db->exec('ROLLBACK');
}
same($count(),$before);
same($db->query('SELECT kind FROM parties WHERE id='.$live)->fetchColumn(),'customer');
pass('account type correction rejects linked/live transactions without changing data');

// A failed correction must roll back every attempted posting and leave imports unchanged.
$lockedSample=[['locked.csv',$dual('Locked type','USD')]];
$lockedBatch=$m->load($lockedSample,true,'customer','history');
$lockedId=(int)$db->query("SELECT id FROM parties WHERE name='Locked type'")->fetchColumn();
$db->exec("INSERT INTO periods VALUES(1,'2026-06-01')");
$old=$db->query("SELECT * FROM parties WHERE id=$lockedId")->fetch(PDO::FETCH_ASSOC);
$before=$count();
$idsBefore=$db->query('SELECT documents FROM imports WHERE id='.$lockedBatch['batch'])->fetchColumn();
$db->exec('BEGIN IMMEDIATE');
try {
    (new App\Accounting\AccountTypeCorrection($db,1))->change($old,'supplier','Locked type','','Wrong type');
    throw new RuntimeException('Expected locked period refusal');
} catch (DomainException $e) { $db->exec('ROLLBACK'); }
same($count(),$before);
same($db->query("SELECT kind FROM parties WHERE id=$lockedId")->fetchColumn(),'customer');
same($db->query('SELECT documents FROM imports WHERE id='.$lockedBatch['batch'])->fetchColumn(),$idsBefore);
same($balance("customer:$lockedId"),250000);
pass('closed period correction rolls back all documents, account type and import batch');

$db->exec('DELETE FROM periods');
$sample=[['archive.csv',$dual('Mistaken archive','USD')],['keep.csv',$dual('Keep account','USD')]];
$batch=$m->load($sample,true,'customer','history');
same($batch['documents'],4);
$id=(int)$db->query("SELECT id FROM parties WHERE name='Mistaken archive'")->fetchColumn();
$old=$db->query("SELECT * FROM parties WHERE id=$id")->fetch(PDO::FETCH_ASSOC);
$before=$count();
$db->exec('BEGIN IMMEDIATE');
$result=(new App\Accounting\AccountTypeCorrection($db,1))->change($old,'customer',$old['name'],$old['detail'],'Mistaken import',true);
$db->exec('COMMIT');
same($count(),$before+2);
same($balance("customer:$id"),0);
same(count($result['reversals']),2);
same((int)$db->query("SELECT COUNT(*) FROM archived_parties WHERE party_id=$id")->fetchColumn(),1);
same($m->load([['archive.csv',$dual('Mistaken archive','USD')]],true,'customer','history')['ok'],false);
same($m->undo($batch['batch']),2);
same($balance("customer:$id"),0);
pass('archive reverses only the mistaken imported account, blocks reimport, keeps other batch entries cancellable');

// A later statement may contain a backdated ticket, exact repeats and a changed receipt.
$base=$dual('Incremental','USD');
$extra=str_replace('2500.00,الرصيد الختامي','2510.00,الرصيد الختامي',$base)
    ."\n2026-06-02,10.00,,2510.00,84,حجز/تذكرة رقم 1234567890123,1.00";
same($m->load([['first.csv',$base]],true,'supplier')['documents'],2);
$before=$count();
$changed=str_replace(['5000.00','2500.00,83','2510.00'],['5001.00','2501.00,83','2511.00'],$extra);
$preview=$m->load([['changed.csv',$changed]],true,'supplier');
same([$preview['ok'],$preview['documents'],$count()],[false,1,$before]);
same(str_contains($preview['results'][1]['review'][0],'5,000.00 USD'),true);
same($preview['results'][2]['skip'],true);
same($preview['results'][3]['links'],[]);
same($m->load([['next.csv',$extra]],false,'supplier')['documents'],1);
same($count(),$before);
same($m->load([['next.csv',$extra]],true,'supplier')['documents'],1);
same($m->load([['renamed.csv',$extra]],false,'supplier')['documents'],0);
$dup=str_replace('2026-06-02','2026-06-03',$extra);
same($m->load([['moved.csv',$dup]],true,'supplier')['ok'],false);
$refund=str_replace('2510.00,الرصيد الختامي','2500.00,الرصيد الختامي',$extra)
    ."\n2026-07-05,,10.00,2500.00,85,تذكرةحجز رقم 1234567890123,1.00";
$preview=$m->load([['refund.csv',$refund]],false,'supplier');
same([$preview['ok'],$preview['documents'],$preview['results'][4]['links']],[true,1,[(int)$db->query('SELECT MAX(id) FROM documents')->fetchColumn()]]);
same($count(),$before+1);
pass('incremental statements skip exact rows, block revisions atomically, detect moved tickets and show original refund candidates');

// The revision path uses a file database so the independent backup can be verified.
$dir=sys_get_temp_dir().'/supplier-'.bin2hex(random_bytes(8));
mkdir($dir,0700);
try {
    $local=new PDO('sqlite:'.$dir.'/test.sqlite');
    $local->exec('PRAGMA foreign_keys=ON');
    foreach (glob(dirname(__DIR__).'/database/*.sql') as $sql) { $local->exec(file_get_contents($sql)); }
    $local->exec("INSERT INTO users(id,name,email,password,is_admin) VALUES (1,'Admin','admin@test.invalid','unused',1),(2,'Staff','staff@test.invalid','unused',0);
        INSERT INTO companies VALUES (1,'Test','USD'); INSERT INTO branches VALUES (1,1,'Branch')");
    $admin=new Migration($local,1,1);
    $prior="25/Dec/2026,01-Jan-2026,Demo supplier,الحساب\nUSD,العملة\n0.00,الرصيد الافتتاحي\n-100.00,الرصيد الختامي\nالتاريخ,مدين,دائن,الرصيد,الايصال,البيان,سعر الصرف\n".
        "2026-10-05,,100.00,-100.00,54,حجز/تذكرة رقم 15 إسم المسافر TEST/NAME الوجهه JED,1.00";
    $first=$admin->load([['old.csv',$prior]],true,'supplier');
    same($first['documents'],1);
    $update=str_replace(['-100.00,الرصيد','100.00','رقم 15'],['-78.00,الرصيد','98.00','رقم 1234567890123'],$prior)
        ."\n2026-11-05,20.00,,-78.00,55,Payment,1.00";
    $file=[['new.pdf',$update]];
    $snapshot=fn()=>[$local->query('SELECT COUNT(*) FROM documents')->fetchColumn(),$local->query("SELECT SUM(native_minor) FROM ledger WHERE account='supplier:1'")->fetchColumn()];
    $reject=static function(callable $run) {
        try { $run(); throw new RuntimeException('Unsafe supplier revision accepted'); } catch (DomainException) {}
    };
    $reject(fn()=>(new Migration($local,1,2))->reviseSupplier($file));
    $reject(fn()=>$admin->reviseSupplier([['bad.csv',str_replace('TEST/NAME','OTHER',$update)]]));
    $reject(fn()=>$admin->reviseSupplier([['bad.csv',str_replace(',-78.00,55',',-75.00,55',$update)]]));
    $group=str_replace('1234567890123','607 1234567890-91-',$update);
    same($admin->reviseSupplier([['group.csv',$group]])['changes'],1);
    $reject(fn()=>$admin->reviseSupplier([['route.csv',str_replace('JED','CAI',$group)]]));
    $reject(fn()=>$admin->reviseSupplier([['partial.csv',str_replace('1234567890123','607 12345',$update)]]));
    $plan=$admin->reviseSupplier($file);
    same([$plan['changes'],$plan['documents'],$snapshot()],[1,1,[1,-10000]]);
    $reject(fn()=>$admin->reviseSupplier($file,'stale'));
    $_SERVER['ACCOUNTING_BACKUPS']='invalid-relative-directory';
    $reject(fn()=>$admin->reviseSupplier($file,$plan['digest']));
    $_SERVER['ACCOUNTING_BACKUPS']=$dir;
    $local->exec("INSERT INTO periods VALUES(1,'2026-10-31')");
    $reject(fn()=>$admin->reviseSupplier($file));
    $local->exec('DELETE FROM periods');
    same($snapshot(),[1,-10000]);
    $admin->reviseSupplier($file,$plan['digest']);
    same($snapshot(),[4,-7800]);
    $copies=glob($dir.'/pre-supplier-revision-*.sqlite');
    same(count($copies),1);
    same((new PDO('sqlite:'.$copies[0]))->query('SELECT COUNT(*) FROM documents')->fetchColumn(),1);
    same($local->query("SELECT COUNT(*) FROM audit_events WHERE action='Amend document'")->fetchColumn(),1);
    same($admin->reviseSupplier($file)['results'],[]);
    $reject(fn()=>$admin->reviseSupplier($file,$plan['digest']));
    same($admin->load($file,false,'supplier')['documents'],0);
    same($admin->undo($first['batch']),2);
    same($snapshot()[1],0);
    $original=str_replace('Demo supplier','Corrected partner',$update);
    $batch=$admin->load([['customer.csv',$original]],true,'customer');
    same($batch['documents'],2);
    $party=$local->query("SELECT * FROM parties WHERE name='Corrected partner'")->fetch(PDO::FETCH_ASSOC);
    $local->exec('BEGIN IMMEDIATE');
    $edit=(new App\Accounting\AccountTypeCorrection($local,1))->change($party,'supplier',$party['name'],'','Wrong type');
    $local->prepare("INSERT INTO audit_events(user_id,action,detail) VALUES(1,'Edit account',?)")->execute([json_encode($edit)]);
    $local->exec('COMMIT');
    $revised=[['revision.csv',str_replace(['98.00','78.00'],['97.00','77.00'],$original)]];
    $review=$admin->reviseSupplier($revised);
    same([$review['changes'],$review['unchanged'],$review['documents']],[1,1,0]);
    $admin->reviseSupplier($revised,$review['digest']);
    same($admin->reviseSupplier($revised)['results'],[]);
    same($admin->load($revised,false,'supplier')['documents'],0);
    same($admin->undo($batch['batch']),2);
    pass('supplier revision follows audited account type changes and preserves exact payments');
    pass('supplier revisions enforce admin, complete histories, verified backups, closed periods, stale checks, reversals and repeat safety');
} finally {
    unset($_SERVER['ACCOUNTING_BACKUPS']);
    foreach (glob($dir.'/*') as $path) { unlink($path); }
    rmdir($dir);
}
