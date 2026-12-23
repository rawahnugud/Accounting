<?php
declare(strict_types=1);
namespace App\Accounting;

use DomainException;
use Smalot\PdfParser\Config;
use Smalot\PdfParser\Parser;

/** Read the old Arabic DevExpress report using its positioned text cells, no server executable. */
final class LegacyPhpPdf
{
    public const CLOSING_MISMATCH='The PDF closing balance does not match its transaction totals. Correct the source statement before importing.';
    private const BAD='Unsupported or unreadable legacy PDF statement. Export a CSV or check the original PDF.';
    private const DATE='/^(?:\d{1,2}[-\/]\p{L}{3}[-\/]\d{4}|\d{4}-\d{2}-\d{2})$/uD';
    private const MONEY='/^(?:\(\s*[\d,]+(?:\.\d+)?\s*\)|-?[\d,]+(?:\.\d+)?)$/D';

    public static function read(string $path): array
    {
        if (!is_file($path) || filesize($path)>10000000) { throw new DomainException(self::BAD); }
        try {
            $config=new Config();
            $config->setRetainImageContent(false);
            $config->setDecodeMemoryLimit(16*1024*1024);
            $config->setMaxNestingDepth(256);
            $pages=(new Parser([], $config))->parseFile($path)->getPages();
            if (!$pages || count($pages)>100) { throw new DomainException(self::BAD); }
            $positioned=[]; $count=0;
            foreach ($pages as $page) {
                $cells=$page->getDataTm();
                $count+=count($cells);
                if (count($cells)>1500 || $count>50000) { throw new DomainException(self::BAD); }
                $positioned[]=$cells;
            }
            return self::rows($positioned);
        } catch (\Throwable $e) {
            if ($e instanceof DomainException && $e->getMessage()===self::CLOSING_MISMATCH) { throw $e; }
            throw new DomainException(self::BAD,0,$e);
        }
    }

    private static function logical(string $text): string
    {
        $text=trim(preg_replace('/[\x{200e}\x{200f}\x{202a}-\x{202e}\x{2066}-\x{2069}]/u','',$text));
        if (!preg_match('/\p{Arabic}/u',$text)) { return $text; }
        // The old report stores Arabic in visual order, but Latin numbers and words are already left-to-right.
        $runs=preg_split('/(\p{Arabic}+(?:\h+\p{Arabic}+)*)/u',$text,-1,PREG_SPLIT_DELIM_CAPTURE|PREG_SPLIT_NO_EMPTY);
        $logical=[];
        foreach (array_reverse($runs) as $run) {
            if (preg_match('/^\p{Arabic}/u',$run)) { $run=implode('',array_reverse(preg_split('//u',$run,-1,PREG_SPLIT_NO_EMPTY))); }
            if (trim($run)!=='') { $logical[]=trim($run); }
        }
        return implode(' ',$logical);
    }

    private static function plain(string $text): string
    {
        return strtr(str_replace(['ـ',' ',':'],'',$text),['أ'=>'ا','إ'=>'ا','آ'=>'ا','ى'=>'ي']);
    }

    private static function left(array $cells,array $label): string
    {
        $candidates=array_filter($cells,fn($c)=>abs($c['y']-$label['y'])<=2 && $c['x']<$label['x'] && $c['text']!==':');
        usort($candidates,fn($a,$b)=>$b['x']<=>$a['x']);
        if (!$candidates) { throw new DomainException(self::BAD); }
        return $candidates[0]['text'];
    }

    /** DevExpress wraps large amounts inside one cell, including the closing parenthesis. */
    private static function joinCell(array $parts,float $center,bool $wrap): string
    {
        if (!$parts) { return ''; }
        if (count($parts)===1) {
            if (abs($parts[0]['y']-$center)>2.5) { throw new DomainException(self::BAD); }
            return $parts[0]['text'];
        }
        if (!$wrap || count($parts)>3) { throw new DomainException(self::BAD); }
        foreach ($parts as $i=>$part) {
            if (abs($part['y']-$center)>12 ||
                ($i && ($parts[$i-1]['y']-$part['y']<8 || $parts[$i-1]['y']-$part['y']>14)) ||
                !preg_match('/^[\d,.() -]+$/D',$part['text'])) { throw new DomainException(self::BAD); }
        }
        $joined=implode('',array_column($parts,'text'));
        // Large negative balances can have the opening parenthesis on the first line
        // and the closing glyph clipped by the report cell; the negative sign is still explicit.
        if ($parts[0]['text']==='(' && count($parts)===2 && preg_match('/^\([\d,]+\.\d{2}$/D',$joined)) { $joined.=')'; }
        if (!preg_match('/^(?:\(\s*(?:\d+|\d{1,3}(?:,\d{3})+)\.\d{2}\s*\)|-?(?:\d+|\d{1,3}(?:,\d{3})+)\.\d{2})$/D',$joined)) {
            throw new DomainException(self::BAD);
        }
        // A full amount must not be joined to another complete amount.
        if (preg_match(self::MONEY,$parts[0]['text']) && !preg_match('/\.\d$/D',$parts[0]['text']) &&
            !preg_match('/,\d{1,2}$/D',$parts[0]['text'])) { throw new DomainException(self::BAD); }
        return $joined;
    }

    /** Convert positioned text to the existing CSV statement schema. All amounts are reconciled in integer minor units. */
    public static function rows(array $pages): array
    {
        if (!$pages || count($pages)>100) { throw new DomainException(self::BAD); }
        $name=$currency=$opening=$closing=$total=null; $period=[]; $records=[]; $headers=null;
        $aliases=['االيصال'=>'الايصال','االفتتاحي'=>'الافتتاحي','الرصيداالفتتاحي'=>'الرصيدالافتتاحي','االجمالي'=>'الاجمالي'];
        $columns=['البيان','سعرالصرف','الايصال','الرصيد','دائن','مدين','التاريخ'];
        $money=fn($v)=>preg_match(self::MONEY,$v)===1;
        $minor=fn($v)=>$v==='' ? 0 : (str_starts_with($v,'(')||str_starts_with($v,'-')?-1:1)*Amounts::parse(trim($v,'() -'),2);
        foreach ($pages as $pageIndex=>$page) {
            if (count($page)>1500) { throw new DomainException(self::BAD); }
            $cells=[]; $labels=[];
            foreach ($page as $i=>$part) {
                if (!isset($part[0][4],$part[0][5],$part[1]) || !is_numeric($part[0][4]) || !is_numeric($part[0][5])) { throw new DomainException(self::BAD); }
                $text=self::logical($part[1]);
                if ($text==='') { continue; }
                $plain=self::plain($text); $plain=$aliases[$plain] ?? $plain;
                $cell=['i'=>$i,'x'=>(float)$part[0][4],'y'=>(float)$part[0][5],'text'=>$text,'plain'=>$plain];
                $cells[]=$cell;
                if (in_array($plain,[...$columns,'الحساب','العملة','الرصيدالافتتاحي','الرصيدالختامي','الاجمالي'],true)) {
                    if (isset($labels[$plain])) { throw new DomainException(self::BAD); }
                    $labels[$plain]=$cell;
                }
            }
            foreach (['الحساب'=>'name','العملة'=>'currency','الرصيدالافتتاحي'=>'opening','الرصيدالختامي'=>'closing'] as $label=>$key) {
                if (!isset($labels[$label])) { continue; }
                $value=self::left($cells,$labels[$label]);
                if ($key==='closing') { $closing=$value; }
                elseif ($$key!==null && $$key!==$value) { throw new DomainException(self::BAD); }
                else { $$key=$value; }
            }
            if (isset($labels['الحساب'])) {
                $dates=array_values(array_filter($cells,fn($c)=>abs($c['y']-$labels['الحساب']['y'])<=2 && preg_match(self::DATE,$c['text'])));
                usort($dates,fn($a,$b)=>$a['x']<=>$b['x']);
                if (count($dates)!==2) { throw new DomainException(self::BAD); }
                $newPeriod=array_column($dates,'text');
                if ($period && $period!==$newPeriod) { throw new DomainException(self::BAD); }
                $period=$newPeriod;
            }
            $present=array_intersect($columns,array_keys($labels));
            if (count($present)===count($columns)) {
                $headers=array_map(fn($l)=>$labels[$l],$columns);
                $y=$headers[0]['y']; $start=max(array_column($headers,'i'));
                for ($j=1;$j<count($headers);$j++) {
                    if ($headers[$j]['x']<=$headers[$j-1]['x'] || abs($headers[$j]['y']-$y)>2) { throw new DomainException(self::BAD); }
                }
            } elseif (!$present && $headers!==null) {
                // Continuation pages of this report omit the column headings.
                $y=INF; $start=-1;
            } else { throw new DomainException(self::BAD); }
            $footers=array_values(array_filter($cells,fn($c)=>preg_match('~^\d+/\d+$~D',$c['text'])));
            if (count($footers)!==1 || $footers[0]['text']!==($pageIndex+1).'/'.count($pages)) { throw new DomainException(self::BAD); }
            // Values are left-origin coordinates. Require unique, reconciled column assignments rather than guessing.
            $edge=$headers[1]['x']-20;
            $column=function(float $x) use ($headers,$edge): int {
                if ($x<$edge) { return 0; }
                for ($j=1;$j<6;$j++) { if ($x<($headers[$j]['x']+$headers[$j+1]['x'])/2) { return $j; } }
                return 6;
            };
            $bottom=$labels['الاجمالي']['y'] ?? -INF;
            $table=array_values(array_filter($cells,fn($c)=>$c['y']<$y-2 && $c['i']<($labels['الاجمالي']['i'] ?? PHP_INT_MAX) && $c['i']>$start && !preg_match('~^\d+/\d+$~D',$c['text'])));
            $dates=array_values(array_filter($table,fn($c)=>$column($c['x'])===6 && preg_match(self::DATE,$c['text'])));
            // A long report can place its totals and closing balance on a separate final page.
            if (!$dates && ($table || $pageIndex!==count($pages)-1 || !$records || !isset($labels['الاجمالي'],$labels['الرصيدالختامي']))) { throw new DomainException(self::BAD); }
            $used=[]; $previous=$start; $lastY=$y;
            foreach ($dates as $date) {
                if ($date['y']>=$lastY) { throw new DomainException(self::BAD); }
                $lastY=$date['y']; $values=array_fill(0,7,''); $desc=[];
                $parts=array_fill(0,7,[]);
                foreach ($table as $cell) {
                    if ($cell['i']<=$previous || $cell['i']>$date['i']) { continue; }
                    $col=$column($cell['x']);
                    if ($col===0) { $desc[]=$cell['text']; }
                    else { $parts[$col][]=$cell; }
                    $used[$cell['i']]=true;
                }
                // A final one-character description line may extend a few points into the rate
                // column. Only the centered rate is data; the preceding off-center text belongs to the description.
                if (count($parts[1])===2 && $parts[1][0]['x']<$headers[1]['x']-10 &&
                    abs($parts[1][0]['y']-$date['y'])>2.5 && abs($parts[1][1]['y']-$date['y'])<=2.5) {
                    $desc[]=$parts[1][0]['text']; array_shift($parts[1]);
                }
                for ($col=1;$col<7;$col++) {
                    $values[$col]=self::joinCell($parts[$col],$date['y'],in_array($col,[3,4,5],true));
                }
                $previous=$date['i'];
                if (!$desc || !$money($values[1]) || !preg_match('/^\d+$/D',$values[2]) || !$money($values[3]) ||
                    ($values[4]==='' && $values[5]==='') || ($values[4]!==''&&!$money($values[4])) || ($values[5]!==''&&!$money($values[5])) || $values[6]!==$date['text']) {
                    throw new DomainException(self::BAD);
                }
                $note=implode(' ',$desc);
                $note=preg_replace('/\s+/u',' ',$note);
                $note=preg_replace('~حجز\s*/\s*تذكرة~u','حجز/تذكرة',$note);
                $note=preg_replace('/-(\w+) Exchange\b/u','$1-Exchange',$note);
                $note=preg_replace('/الوجه[هة] -([A-Z]{3}(?:-[A-Z]{3})*) ([A-Z]{3}(?:-[A-Z]{3})*)$/u','الوجهه $1-$2',$note);
                $records[]=[$values[6],$values[5],$values[4],$values[3],$values[2],'سعر الصرف التاريخي: '.$values[1].' | '.$note,$values[1]];
            }
            // Unassigned text or a transaction not associated with a date must never disappear silently.
            if (count($used)!==count($table)) { throw new DomainException(self::BAD); }
            if (isset($labels['الاجمالي'])) {
                $parts=[4=>[],5=>[]];
                foreach ($cells as $cell) {
                    if ($cell['i']<=$labels['الاجمالي']['i'] || abs($cell['y']-$bottom)>12) { continue; }
                    $col=$column($cell['x']);
                    if (!isset($parts[$col])) { throw new DomainException(self::BAD); }
                    $parts[$col][]=$cell;
                }
                $total=[self::joinCell($parts[5],$bottom,true),self::joinCell($parts[4],$bottom,true)];
                if (!$money($total[0]) || !$money($total[1])) { throw new DomainException(self::BAD); }
            }
        }
        if (!$name || !$currency || !$period || $opening===null || $closing===null || $total===null || !$money($opening) || !$money($closing) || !$records) { throw new DomainException(self::BAD); }
        $balance=$minor($opening); $sums=[0,0];
        foreach ($records as $r) {
            $debit=$minor($r[1]); $credit=$minor($r[2]);
            $balance+=$debit-$credit; $sums[0]+=$debit; $sums[1]+=$credit;
            if ($balance!==$minor($r[3])) { throw new DomainException(self::BAD); }
        }
        if ($sums!==array_map($minor,$total)) { throw new DomainException(self::BAD); }
        if ($balance!==$minor($closing)) { throw new DomainException(self::CLOSING_MISMATCH); }
        return [[$period[0],$period[1],$name,'الحساب'],[$currency,'العملة'],[$opening,'الرصيد الافتتاحي'],[$closing,'الرصيد الختامي'],
            ['التاريخ','مدين','دائن','الرصيد','الايصال','البيان','سعر الصرف'],...$records];
    }
}
