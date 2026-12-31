<?php
declare(strict_types=1);
namespace App\Accounting;

/** Shared by the ledger, its totals and both exports. Does not alter postings. */
final class LedgerScope
{
    public static function filter(\PDO $db, string $scope, int $branch, string $from, string $to): array
    {
        if ($scope==='audit') { return ['1=1',[]]; }
        if ($scope==='imports') {
            // Use batch membership, not the opening kind. Include undo documents.
            return self::numbers($db,false,"
                WITH imported AS (
                    SELECT CAST(j.value AS INTEGER) AS id FROM imports i, json_each(i.documents) j
                    WHERE i.branch_id=? AND j.type IN ('integer','text')
                )
                SELECT 'D-'||id FROM imported
                UNION ALL SELECT 'D-'||id FROM documents WHERE branch_id=? AND reversal_of IN (SELECT id FROM imported)
            ",[$branch,$branch]);
        }

        // Only suppress a linked pair within this date range. Compare the full
        // multiset of postings, so equal totals alone cannot hide a discrepancy.
        return self::numbers($db,true,"
            WITH pairs AS (
                SELECT o.id original,r.id undo FROM documents r
                JOIN documents o ON o.id=r.reversal_of AND o.branch_id=r.branch_id
                WHERE r.branch_id=? AND r.kind='reverse' AND o.reversal_of IS NULL
                AND o.day BETWEEN ? AND ? AND r.day BETWEEN ? AND ?
            ), mismatches AS (
                SELECT p.original FROM pairs p JOIN entries e ON e.document_id IN (p.original,p.undo)
                GROUP BY p.original,e.account,e.currency,
                    CASE WHEN e.document_id=p.original THEN e.native_minor ELSE -e.native_minor END,
                    CASE WHEN e.document_id=p.original THEN e.base_minor ELSE -e.base_minor END
                HAVING SUM(CASE WHEN e.document_id=p.original THEN 1 ELSE -1 END)<>0
            ), verified AS (
                SELECT * FROM pairs WHERE original NOT IN (SELECT original FROM mismatches)
            )
            SELECT 'D-'||original FROM verified UNION ALL SELECT 'D-'||undo FROM verified
        ",[$branch,$from,$to,$from,$to]);
    }

    // Calculate membership once per request, then bind the same list for counts,
    // rate checks, account totals and paging. Never cache it across staff or requests.
    private static function numbers(\PDO $db,bool $exclude,string $sql,array $args): array
    {
        $query=$db->prepare($sql);
        $query->execute($args);
        $ids=$query->fetchAll(\PDO::FETCH_COLUMN);
        if (!$ids) { return [$exclude?'1=1':'0=1',[]]; }
        return ['number '.($exclude?'NOT ':'').'IN (SELECT value FROM json_each(?))',[json_encode($ids,JSON_THROW_ON_ERROR)]];
    }
}
