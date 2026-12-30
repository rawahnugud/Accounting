<?php
declare(strict_types=1);
require dirname(__DIR__).'/vendor/autoload.php';

use Symfony\Component\HttpFoundation\{Request,RequestStack};

$db=new PDO('sqlite::memory:');
$db->exec("CREATE TABLE ledger(branch_id INTEGER,account,currency,day,number,kind,reference,native_minor);
    CREATE TABLE documents(id,branch_id,details,related_id,reversal_of,day);
    CREATE TABLE document_numbers(document_id,label);
    INSERT INTO ledger VALUES (1,'customer:1','USD','2026-12-05','D-1','opening_party','Old #581',777000),
        (1,'customer:1','USD','2026-12-23','D-2','balance_transfer','MT-ABCD1234',-84000);
    INSERT INTO documents VALUES(1,1,'{\"passenger\":\"Example Passenger\",\"ticket\":\"0775224699625\",\"note\":\"Private supplier 12,650.00 الوجهه JFC-JIB-CAI\"}',NULL,NULL,'2026-12-05'),
        (2,1,'{\"note\":\"Tickets payment\"}',NULL,NULL,'2026-12-23')");
$from='2026-12-01'; $to=$today='2026-12-30';
$statement=(new App\Accounting\AccountStatement($db))->read(1,'customer:1','USD',2,$from,$to);
$account=['name'=>'Example','group'=>'Customer','currency'=>'USD'];
$info=['company'=>'Example']; $profile=[]; $includeAnalysis=false; $logo='logo.png';
foreach (['en','ar'] as $locale) {
    $rtl=$locale==='ar';
    $stack=new RequestStack();
    $request=Request::create('/');
    $request->setLocale($locale);
    $stack->push($request);
    $twig=new Twig\Environment(new Twig\Loader\FilesystemLoader(dirname(__DIR__).'/templates'),['strict_variables'=>true]);
    $twig->addExtension(new App\Language($stack));
    $standard=$statement;
    foreach ([false,true] as $internal) {
        $html=$twig->render('account_statement_pdf.html.twig',compact('account','statement','from','to','today','info','profile','includeAnalysis','logo','rtl','internal'));
        foreach (['Example Passenger','0775224699625','MT-ABCD1234','6,930.00',$statement['reference']] as $expected) {
            if (!str_contains($html,$expected)) { throw new RuntimeException("Missing $expected"); }
        }
        foreach (['Private supplier','12,650.00','Old #581','D-1'] as $private) {
            if (str_contains($html,$private)!==$internal) { throw new RuntimeException("Wrong copy for $private"); }
        }
        if (!$internal && (!str_contains($html,'JFC–JIB–CAI') || !str_contains($html,$rtl?'دفعة تذاكر':'Ticket payment'))) {
            throw new RuntimeException('Missing customer description');
        }
        // A long register may have small entries but billion-unit closing totals.
        if (substr_count($html,'class="num" style="width:13%"')!==2) {
            throw new RuntimeException('Ordinary statements lost their details space');
        }
        $statement['debits']='1,422,192,083.92';
        $statement['credits']='1,902,428,544.97';
        $statement['closing']=['side'=>'Cr','amount'=>'480,236,461.05'];
        $statement['closing_minor']=-48023646105;
        $wide=$twig->render('account_statement_pdf.html.twig',compact('account','statement','from','to','today','info','profile','includeAnalysis','logo','rtl','internal'));
        if (substr_count($wide,'class="num" style="width:17%"')!==2 || !str_contains($wide,'width:20%')
            || !str_contains($wide,'480,236,461.05') || (!$rtl && !str_contains($wide,"<br>In credit"))) {
            throw new RuntimeException('Wide closing amounts must have room for both decimals and the credit label');
        }
        $statement=$standard;
    }
}
echo "PASS bilingual statement copies and legacy route privacy\n";
