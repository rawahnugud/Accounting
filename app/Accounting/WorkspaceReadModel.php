<?php
declare(strict_types=1);
namespace App\Accounting;

use PDO;

/** Read-only workspace utilities; no ledger entries or accounting configuration are changed. */
final class WorkspaceReadModel
{
    public function __construct(private PDO $db) {}

    private function rows(string $sql,array $args):array
    {
        $q=$this->db->prepare($sql); $q->execute($args);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    }

    public function search(int $branch,string $query):array
    {
        $term=mb_strtolower(trim($query),'UTF-8');
        if (mb_strlen($term)<2 || mb_strlen($term)>80) { return ['accounts'=>[],'documents'=>[]]; }
        $accounts=$this->rows("SELECT account,name,kind,currency FROM (
            SELECT kind||':'||id AS account,name,kind,currency FROM parties WHERE branch_id=? AND id NOT IN (SELECT party_id FROM archived_parties)
            UNION ALL SELECT 'cash:'||id,name,kind,currency FROM cash_accounts WHERE branch_id=?
            UNION ALL SELECT 'asset:'||a.id,a.name,'fixed asset',c.reporting_currency FROM fixed_assets a
                JOIN branches b ON b.id=a.branch_id JOIN companies c ON c.id=b.company_id WHERE a.branch_id=?
        ) WHERE instr(lower(name),?)>0 ORDER BY CASE WHEN lower(name)=? THEN 0 WHEN instr(lower(name),?)=1 THEN 1 ELSE 2 END,name LIMIT 12",
            [$branch,$branch,$branch,$term,$term,$term]);

        // The search returns identifiers and labels only. Staff open the normal document page for details.
        // Use instr, not LIKE, so '%' and '_' are treated literally.
        $documents=$this->rows("SELECT d.id,d.reference,d.kind,d.day,n.label,
            EXISTS(SELECT 1 FROM documents r WHERE r.reversal_of=d.id) AS voided,
            d.reversal_of
            FROM documents d LEFT JOIN document_numbers n ON n.document_id=d.id
            WHERE d.branch_id=? AND (
                instr(lower('D-'||d.id),?)>0 OR instr(lower(COALESCE(n.label,'')),?)>0 OR instr(lower(d.reference),?)>0
                OR instr(lower(CASE WHEN json_valid(d.details) THEN COALESCE(json_extract(d.details,'$.ticket'),'') ELSE '' END),?)>0
                OR instr(lower(CASE WHEN json_valid(d.details) THEN COALESCE(json_extract(d.details,'$.pnr'),'') ELSE '' END),?)>0
                OR instr(lower(CASE WHEN json_valid(d.details) THEN COALESCE(json_extract(d.details,'$.passenger'),'') ELSE '' END),?)>0
            ) ORDER BY CASE WHEN lower('D-'||d.id)=? OR lower(COALESCE(n.label,''))=? OR lower(d.reference)=? THEN 0 ELSE 1 END,d.day DESC,d.id DESC LIMIT 12",
            [$branch,$term,$term,$term,$term,$term,$term,$term,$term,$term]);
        return compact('accounts','documents');
    }

    public function daily(int $branch,string $day):array
    {
        Books::date($day);
        // Native currency only: a USD safe must never be summed with a SDG bank.
        $cash=$this->rows("SELECT a.id,a.name,a.kind,a.currency,c.decimals,
            COALESCE(SUM(CASE WHEN l.day<? THEN l.native_minor ELSE 0 END),0) AS opening,
            COALESCE(SUM(CASE WHEN l.day=? AND l.native_minor>0 THEN l.native_minor ELSE 0 END),0) AS incoming,
            COALESCE(SUM(CASE WHEN l.day=? AND l.native_minor<0 THEN -l.native_minor ELSE 0 END),0) AS outgoing,
            COALESCE(SUM(l.native_minor),0) AS closing
            FROM cash_accounts a JOIN currencies c ON c.code=a.currency
            LEFT JOIN ledger l ON l.branch_id=a.branch_id AND l.account='cash:'||a.id AND l.currency=a.currency AND l.day<=?
            WHERE a.branch_id=? GROUP BY a.id,a.name,a.kind,a.currency,c.decimals ORDER BY a.kind,a.name",
            [$day,$day,$day,$day,$branch]);
        $byCurrency=[]; $negative=0;
        foreach ($cash as &$row) {
            foreach (['opening','incoming','outgoing','closing'] as $key) {
                $row[$key]=(int)$row[$key];
                $byCurrency[$row['currency']][$key]=($byCurrency[$row['currency']][$key] ?? 0)+$row[$key];
            }
            $row['negative']=$row['closing']<0;
            if ($row['negative']) { $negative++; }
            $byCurrency[$row['currency']]['decimals']=(int)$row['decimals'];
        } unset($row);
        $j=$this->rows("SELECT COUNT(*) AS count,COALESCE(SUM(CASE WHEN amount<>0 THEN 1 ELSE 0 END),0) AS unbalanced
            FROM (SELECT number,SUM(base_minor) AS amount FROM ledger WHERE branch_id=? AND day=? GROUP BY number)",[$branch,$day])[0];
        $corrections=(int)$this->rows('SELECT COUNT(*) AS n FROM documents WHERE branch_id=? AND day=? AND reversal_of IS NOT NULL',[$branch,$day])[0]['n'];
        return ['cash'=>$cash,'byCurrency'=>$byCurrency,'negative'=>$negative,'entries'=>(int)$j['count'],'unbalanced'=>(int)$j['unbalanced'],'corrections'=>$corrections];
    }
}
