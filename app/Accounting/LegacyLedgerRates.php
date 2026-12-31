<?php
declare(strict_types=1);
namespace App\Accounting;

use DomainException;

/** Read-only reporting overlay. Never replace a posted amount or change a native balance. */
final class LegacyLedgerRates
{
    public array $documents=[];
    public array $pending=[];
    public array $pendingAccounts=[];
    public array $accounts=[];
    public int $debitDelta=0;
    public int $creditDelta=0;
    public int $pendingDr=0;
    public int $pendingCr=0;
    public array $dates=[];

    public function __construct(Books $books,string $condition,array $args,bool $missingOnly=false)
    {
        // SQLite CROSS JOIN keeps the filtered lines first so both document lookups use primary keys.
        // Inspect the entire document even when a ledger filter selects only one leg.
        // Only two-sided SDG openings at the old 1:1 placeholder qualify.
        $rows=$books->rows("WITH selected AS (SELECT number,account,native_minor,branch_id FROM ledger
                WHERE ($condition) AND currency='SDG' AND base_minor=native_minor AND native_minor<>0
                AND kind IN ('opening','opening_party','reverse'))
            SELECT s.number,s.account,s.native_minor,original.day
            FROM selected s CROSS JOIN documents d ON d.id=CAST(substr(s.number,3) AS INTEGER) AND d.branch_id=s.branch_id
            CROSS JOIN documents original ON original.id=COALESCE(d.reversal_of,d.id) AND original.branch_id=d.branch_id
            WHERE original.kind IN ('opening','opening_party')
            AND (SELECT COUNT(*)=2 AND SUM(native_minor)=0 AND SUM(account='equity')=1
                AND MIN(currency='SDG' AND native_minor=base_minor AND CAST(rate AS REAL)=1)=1
                FROM entries WHERE document_id=d.id)
            ORDER BY original.day,s.number",$args);
        $unavailable=[];
        foreach ($rows as $r) {
            $id=$r['number']; $day=$r['day']; $n=(int)$r['native_minor'];
            if (!isset($this->documents[$id])) {
                // An absent or placeholder rate applies to every document on this day.
                // A conversion error can be amount-specific and must not mark the day.
                if (!isset($unavailable[$day])) {
                    try {
                        $rate=$books->displayRate('SDG',$day);
                        if (!$rate['effective'] || $rate['effective']>$day || Amounts::parse($rate['rate'],6)<=1000000) {
                            $unavailable[$day]=true;
                        }
                    } catch (DomainException) { $unavailable[$day]=true; }
                }
                if (!isset($unavailable[$day])) {
                    try {
                        $value=$books->currentEquivalent(abs($n),'SDG','USD',$day);
                        $this->documents[$id]=['value'=>$value,'rate'=>$rate['rate'],'effective'=>$rate['effective']];
                    } catch (DomainException) { /* Report this document as pending below. */ }
                }
                if (!isset($this->documents[$id])) {
                    $this->documents[$id]=['value'=>null,'rate'=>null,'effective'=>null];
                    $this->pending[$id]=true;
                    $this->dates[$day]=($this->dates[$day] ?? 0)+1;
                }
            }
            if ($missingOnly && !isset($this->pending[$id])) { continue; }
            $delta=($this->documents[$id]['value'] ?? 0)-abs($n);
            if ($n>0) { $this->debitDelta+=$delta; } else { $this->creditDelta+=$delta; }
            $k=$r['account'];
            $this->accounts[$k]=($this->accounts[$k] ?? 0)+($n>0?$delta:-$delta);
            if (isset($this->pending[$id])) {
                $this->pendingAccounts[$k]=true;
                if ($n>0) { $this->pendingDr+=$n; } else { $this->pendingCr-=$n; }
            }
        }
        if ($missingOnly) { $this->documents=array_intersect_key($this->documents,$this->pending); }
    }

    public function apply(array &$line): void
    {
        $doc=$this->documents[$line['number']] ?? null;
        if (!$doc) { return; }
        $line['base_minor']=$doc['value']===null ? null : ($line['native_minor']<0 ? -1 : 1)*$doc['value'];
    }
}
