<?php
declare(strict_types=1);
namespace App;

use PDO;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

final class ProfitShareAccess extends AbstractExtension
{
    public function __construct(private PDO $db) {}
    public function getFunctions():array {return [new TwigFunction('profit_share_access',[$this,'forEmail'])];}
    public function forEmail(?string $email):array
    {
        if (!$email) return ['allowed'=>false,'setup'=>false];
        $q=$this->db->prepare('SELECT id,is_admin FROM users WHERE email=?');$q->execute([$email]);$u=$q->fetch(PDO::FETCH_ASSOC);
        if (!$u) return ['allowed'=>false,'setup'=>false];
        if (!$this->db->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='profit_share_access'")->fetchColumn()) return ['allowed'=>false,'setup'=>false];
        $a=$this->db->query('SELECT * FROM profit_share_access WHERE singleton=1')->fetch(PDO::FETCH_ASSOC);
        if (!$a) return ['allowed'=>false,'setup'=>false];
        $owner=(int)$a['owner_id']===(int)$u['id'];
        return ['allowed'=>$owner||($a['delegate_id']!==null&&(int)$a['delegate_id']===(int)$u['id']),'setup'=>$owner&&(bool)$u['is_admin']];
    }
}
