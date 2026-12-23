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
        if ((bool)$u['is_admin']) return ['allowed'=>true,'setup'=>true];
        $delegated=$a&&$a['delegate_id']!==null&&(int)$a['delegate_id']===(int)$u['id'];
        $q=$this->db->prepare("SELECT 1 FROM branch_staff WHERE user_id=? AND role='cashier' LIMIT 1");$q->execute([$u['id']]);
        return ['allowed'=>(bool)($delegated&&$q->fetchColumn()),'setup'=>false];
    }
}
