<?php
declare(strict_types=1);
namespace App\Accounting;

use DomainException;

/** Convert the text-based legacy statement to the same rows the CSV importer verifies. */
final class LegacyStatementPdf
{
    private const BAD='Unsupported or unreadable legacy PDF statement. Export a CSV or check the original PDF.';
    private const MONEY='(?:\( *[\d,]+(?:\.\d+)? *\)|-?[\d,]+(?:\.\d+)?)';
    private const DATE='\d{1,2}[-/][A-Za-z]{3}[-/]\d{4}|\d{4}-\d{2}-\d{2}';

    public static function convert(string $path): string
    {
        // PHP is available on shared hosting even when external commands are disabled.
        // Keep the existing Poppler option for layouts it can read on hosts where it is installed.
        try { $rows=LegacyPhpPdf::read($path); }
        catch (DomainException $native) {
            if ($native->getMessage()===LegacyPhpPdf::CLOSING_MISMATCH || !function_exists('proc_open')) { throw $native; }
            try { $rows=self::rows(self::extract($path,'-layout'),self::extract($path,'-raw')); }
            catch (DomainException) { throw $native; }
        }
        $out=fopen('php://temp','r+');
        foreach ($rows as $row) { fputcsv($out,$row,',','"',''); }
        rewind($out);
        $csv=stream_get_contents($out);
        fclose($out);
        return $csv;
    }

    private static function extract(string $path,string $mode): string
    {
        // Limit work to 101 pages; the parser rejects statements over 100.
        $process=@proc_open(['pdftotext',$mode,'-enc','UTF-8','-f','1','-l','101',$path,'-'],
            [0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
        if (!is_resource($process)) { throw new DomainException('PDF import requires pdftotext on this hosting account.'); }
        fclose($pipes[0]); stream_set_blocking($pipes[1],false); stream_set_blocking($pipes[2],false);
        $text=''; $deadline=microtime(true)+12; $exit=-1;
        try {
            do {
                $text.=stream_get_contents($pipes[1]); stream_get_contents($pipes[2]);
                if (strlen($text)>4000000 || microtime(true)>$deadline) { proc_terminate($process,9); throw new DomainException(self::BAD); }
                $state=proc_get_status($process);
                if (!$state['running']) { $exit=$state['exitcode']; $text.=stream_get_contents($pipes[1]); break; }
                usleep(10000);
            } while (true);
        } finally {
            fclose($pipes[1]); fclose($pipes[2]); proc_close($process);
        }
        if ($exit===127) { throw new DomainException('PDF import requires pdftotext on this hosting account.'); }
        if ($exit!==0 || trim($text)==='' || strlen($text)>4000000 || !mb_check_encoding($text,'UTF-8')) { throw new DomainException(self::BAD); }
        return $text;
    }

    private static function clean(string $text): string
    {
        return preg_replace('/[\x{200e}\x{200f}\x{202a}-\x{202e}\x{2066}-\x{2069}]/u','',$text);
    }

    private static function plain(string $text): string
    {
        return strtr(str_replace(['ـ',' ',':'],'',$text),['أ'=>'ا','إ'=>'ا','آ'=>'ا','ى'=>'ي']);
    }

    private static function pages(string $text): array
    {
        return array_values(array_filter(explode("\f",self::clean($text)),fn($p)=>trim($p)!==''));
    }

    /** Poppler layout preserves columns; raw order identifies which wrapped description belongs to each dated row. */
    public static function rows(string $layout,string $raw): array
    {
        $pages=self::pages($layout); $rawPages=self::pages($raw);
        if (!$pages || count($pages)>100 || count($pages)!==count($rawPages)) { throw new DomainException(self::BAD); }
        $name=$currency=$opening=$closing=$totals=null; $period=[]; $records=[];
        $m=self::MONEY; $d=self::DATE;
        $tail='~(?<rate>'.$m.')\h{2,}(?<receipt>\d+)\h{2,}(?<balance>'.$m.')\h{2,}(?<one>'.$m.')(?:\h{2,}(?<two>'.$m.'))?\h{2,}(?<date>'.$d.')\h*$~u';
        $rawTail='~(?:^|\h)(?<rate>'.$m.')\h+(?<receipt>\d+)\h+(?<balance>'.$m.')\h+(?<one>'.$m.')(?:\h+(?<two>'.$m.'))?\h+(?<date>'.$d.')\h*$~u';
        foreach ($pages as $pageIndex=>$page) {
            $header=false; $descriptions=[]; $pageRows=[]; $boundary=0;
            foreach (explode("\n",$page) as $line) {
                $plain=self::plain($line);
                if (!$header) {
                    if (str_contains($plain,'الحساب') && preg_match_all('~'.$d.'~',$line,$dates)===2) {
                        if (!preg_match('/([^\s:](?:.*?[^\s:])?)\s*:\s{2,}الح[ـ]*س[ـ]*ا[ـ]*ب\s*$/u',$line,$a)) { throw new DomainException(self::BAD); }
                        $parts=preg_split('/\s{2,}/u',trim($a[1])); $account=trim(end($parts));
                        if ($name!==null && $name!==$account) { throw new DomainException(self::BAD); }
                        $name=$account;
                        $period=[$dates[0][0],$dates[0][1]];
                    }
                    if (str_contains($plain,'العملة') && preg_match('/(.*?)\s{2,}ال[ـ]*ع[ـ]*م[ـ]*ل[ـ]*ة/u',$line,$a)) {
                        $parts=preg_split('/\s{2,}/u',trim($a[1])); $label=trim(end($parts)," :");
                        $key=self::plain($label);
                        $code=['دوالرامبريكي'=>'USD','دولارامبريكي'=>'USD','دوالرامريكي'=>'USD','دولارامريكي'=>'USD','دولار'=>'USD','جنيهسوداني'=>'SDG','درهماماراتي'=>'AED','درهم'=>'AED','ريالسعودي'=>'SAR','جنيهمصري'=>'EGP','يورو'=>'EUR'][$key] ?? $label;
                        if ($currency!==null && $currency!==$code) { throw new DomainException(self::BAD); }
                        $currency=$code;
                    }
                    if (preg_match('/الرصيد(?:االفتتاحي|الافتتاحي)/u',$plain) && preg_match('~^\h*('.$m.')\h+~u',$line,$a)) { $opening ??= $a[1]; }
                    if (str_contains($plain,'التاريخ') && str_contains($plain,'البيان')) {
                        if (!preg_match('/د[ـ]*ا[ـ]*ئ[ـ]*ن/u',$line,$c,PREG_OFFSET_CAPTURE) || !preg_match('/م[ـ]*د[ـ]*ي[ـ]*ن/u',$line,$b,PREG_OFFSET_CAPTURE)) { throw new DomainException(self::BAD); }
                        $end=fn($v)=>mb_strlen(substr($line,0,$v[1]+strlen($v[0])));
                        $boundary=($end($c[0])+$end($b[0]))/2;
                        $header=true;
                    }
                    continue;
                }
                if (preg_match('/الرصيدالختامي/u',$plain) && preg_match('~^\h*('.$m.')\h+~u',$line,$a)) { $closing=$a[1]; continue; }
                if (preg_match('/ا?الاجمالي|االجمالي/u',$plain)) {
                    $totals=['',''];
                    preg_match_all('~'.$m.'~u',$line,$values,PREG_OFFSET_CAPTURE);
                    foreach ($values[0] as [$value,$pos]) {
                        $end=mb_strlen(substr($line,0,$pos+strlen($value)));
                        $side=$end<$boundary ? 1 : 0;
                        if ($totals[$side]!=='') { throw new DomainException(self::BAD); }
                        $totals[$side]=$value;
                    }
                    continue;
                }
                if (trim($line)==='' || preg_match('~^\s*\d+/\d+\s*$~',$line)) { continue; }
                if (preg_match($tail,$line,$match,PREG_OFFSET_CAPTURE|PREG_UNMATCHED_AS_NULL)) {
                    $description=trim(substr($line,0,$match[0][1]));
                    if ($description!=='') { $descriptions[]=$description; }
                    $credit=$debit='';
                    foreach (['one','two'] as $field) {
                        if ($match[$field][0]===null) { continue; }
                        $end=mb_strlen(substr($line,0,$match[$field][1]+strlen($match[$field][0])));
                        if ($end<$boundary) { if ($credit!=='') { throw new DomainException(self::BAD); } $credit=$match[$field][0]; }
                        else { if ($debit!=='') { throw new DomainException(self::BAD); } $debit=$match[$field][0]; }
                    }
                    $pageRows[]=[$match['date'][0],$debit,$credit,$match['balance'][0],$match['receipt'][0],'',$match['rate'][0]];
                } else {
                    if (preg_match('~'.$d.'~',$line)) { throw new DomainException(self::BAD); }
                    $descriptions[]=trim($line);
                }
            }
            if (!$header) { throw new DomainException(self::BAD); }
            $inTable=false; $size=0; $i=0; $offset=0;
            foreach (explode("\n",$rawPages[$pageIndex]) as $line) {
                $line=trim($line); $plain=self::plain($line);
                if (!$inTable) {
                    if (in_array($plain,['الايصال','االيصال'],true)) { $inTable=true; }
                    continue;
                }
                if (preg_match('/^(?:ا?الاجمالي|االجمالي)$/u',$plain) || preg_match('~^\d+/\d+$~',$line)) { break; }
                if ($line==='') { continue; }
                if (preg_match($rawTail,$line,$a,PREG_OFFSET_CAPTURE)) {
                    if (trim(substr($line,0,$a[0][1]))!=='') { $size++; }
                    if (!isset($pageRows[$i]) || [$a['date'][0],$a['balance'][0],$a['receipt'][0],$a['rate'][0]]!==[$pageRows[$i][0],$pageRows[$i][3],$pageRows[$i][4],$pageRows[$i][6]] || !$size) { throw new DomainException(self::BAD); }
                    $desc=implode(' ',array_slice($descriptions,$offset,$size));
                    // Poppler sometimes removes the space at an Arabic/Latin direction boundary.
                    $desc=preg_replace('/(?<=[A-Za-z0-9])(?=\p{Arabic})|(?<=\p{Arabic})(?=[A-Za-z0-9])/u',' ',$desc);
                    $desc=preg_replace('/\s+/u',' ',$desc);
                    $desc=preg_replace('/-(\w+) Exchange\b/u','$1-Exchange',$desc);
                    $desc=preg_replace('/الوجه[هة] -([A-Z]{3}(?:-[A-Z]{3})+) ([A-Z]{3})$/u','الوجهه $1-$2',$desc);
                    $pageRows[$i][5]='سعر الصرف التاريخي: '.$pageRows[$i][6].' | '.$desc;
                    $offset+=$size; $size=0; $i++;
                } else { $size++; }
            }
            if ($i!==count($pageRows) || $offset!==count($descriptions)) { throw new DomainException(self::BAD); }
            array_push($records,...$pageRows);
        }
        if (!$name || !$currency || $opening===null || $closing===null || count($period)!==2 || !$records || $totals===null) { throw new DomainException(self::BAD); }
        $minor=fn($v)=>$v==='' ? 0 : Amounts::parse($v,2);
        foreach ([1,2] as $column) {
            $sum=0; foreach ($records as $row) { $sum+=$minor($row[$column]); }
            if ($sum!==$minor($totals[$column-1])) { throw new DomainException(self::BAD); }
        }
        return [[$period[0],$period[1],$name,'الحساب'],[$currency,'العملة'],[$opening,'الرصيد الافتتاحي'],[$closing,'الرصيد الختامي'],
            ['التاريخ','مدين','دائن','الرصيد','الايصال','البيان','سعر الصرف'],...$records];
    }
}
