<?php
declare(strict_types=1);
namespace App\Accounting;

use PDO;

/** Read a filtered register only on request. Sum in base minor units before converting. */
final class LedgerBreakdown
{
    public static function read(PDO $db,string $condition,array $args,?LegacyLedgerRates $rates,callable $format): array
    {
        $q=$db->prepare("SELECT number,kind,day,native_minor,base_minor FROM ledger WHERE $condition ORDER BY number");
        $q->execute($args);
        $groups=$largest=[];
        $last=null;
        $missing=0;
        $total=['dr'=>0,'cr'=>0,'count'=>0];
        while ($line=$q->fetch(PDO::FETCH_ASSOC)) {
            $rates?->apply($line);
            $id=$line['number'];
            $first=$last!==$id;
            $last=$id;
            if ($line['base_minor']===null) {
                if ($first) { ++$missing; }
                continue;
            }
            $kind=$line['kind'];
            $groups[$kind]??=['dr'=>0,'cr'=>0,'count'=>0];
            if ($first) {
                ++$groups[$kind]['count'];
                ++$total['count'];
                $largest[$id]=['day'=>$line['day'],'kind'=>$kind,'dr'=>0,'cr'=>0];
            }
            $amount=(int)$line['base_minor'];
            $side=$amount<0?'cr':'dr';
            $total[$side]+=abs($amount);
            $groups[$kind][$side]+=abs($amount);
            $largest[$id][$side]+=abs($amount);
        }
        $order=static fn($a,$b)=>max($b['dr'],$b['cr'])<=>max($a['dr'],$a['cr']);
        uasort($groups,$order);
        uasort($largest,$order);
        $render=static function(array $row) use ($format): array {
            $row['dr']=$format($row['dr']);
            $row['cr']=$format($row['cr']);
            return $row;
        };
        return ['groups'=>array_map($render,$groups),'largest'=>array_map($render,array_slice($largest,0,8,true)),
            'total'=>$render($total),'missing'=>$missing];
    }
}
