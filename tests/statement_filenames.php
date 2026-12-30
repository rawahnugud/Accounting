<?php
declare(strict_types=1);

use App\Accounting\StatementFilename;

require_once dirname(__DIR__).'/vendor/autoload.php';
require_once dirname(__DIR__).'/app/Accounting/StatementFilename.php';

$dec = new StatementFilename('Ali Zia', '2026-12-01', '2026-12-30', false);
$multi = new StatementFilename('Ali Zia', '2026-11-01', '2026-12-30', false);
$ar = new StatementFilename('علي زيا', '2026-12-01', '2026-12-30', true);
$year = new StatementFilename('Agency', '2025-12-31', '2026-01-01', false);
$single = new StatementFilename('ABC', '2026-12-30', '2026-12-30', false);
foreach ([
    [$dec, 'customer', 'pdf', 'Ali Zia - Account Statement - 01-30 Dec 2026.pdf'],
    [$dec, 'internal', 'csv', 'Ali Zia - Internal Statement - 01-30 Dec 2026.csv'],
    [$ar, 'customer', 'pdf', 'علي زيا - كشف حساب - 01-30 ديسمبر 2026.pdf'],
    [$multi, 'analysis', 'pdf', 'Ali Zia - Internal Statement with Analysis - 01 Nov - 30 Dec 2026.pdf'],
    [$multi, 'customer', 'pdf', 'Ali Zia - Account Statement - 01 Nov - 30 Dec 2026.pdf'],
    [$year, 'supplier', 'pdf', 'Agency - Internal Supplier Statement - 31 Dec 2025 - 01 Jan 2026.pdf'],
    [$single, 'detail', 'pdf', 'ABC - Internal Profitability Statement - 30 Dec 2026.pdf'],
    [$single, 'summary', 'xml', 'ABC - Internal Profitability Summary - 30 Dec 2026.xml'],
] as [$file, $kind, $ext, $expected]) {
    foreach ([false, true] as $preview) {
        $header = $file->disposition($kind, $ext, $preview);
        $prefix = $preview ? 'inline; ' : 'attachment; ';
        $parts = explode("filename*=utf-8''", $header);
        $name = isset($parts[1]) ? rawurldecode($parts[1]) : trim(substr($header, strlen($prefix.'filename=')), '"');
        if (!str_starts_with($header, $prefix) || $name !== $expected) {
            throw new RuntimeException($header);
        }
    }
}
$unsafe = new StatementFilename("A/B\\C:\r\n\"?\u{202E}".str_repeat('ع',200), '2026-12-01', '2026-12-02', true);
$header = $unsafe->disposition('internal', 'pdf');
$name = rawurldecode(explode("filename*=utf-8''", $header)[1]);
if (!str_starts_with($name, 'A B C ') || strlen($name)>255 || !preg_match('//u',$name) || preg_match('/\p{C}/u',$name)) {
    throw new RuntimeException($header);
}
echo "Statement filenames passed\n";
