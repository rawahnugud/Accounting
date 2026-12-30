<?php
declare(strict_types=1);
namespace App\Http\Controllers;

use App\Accounting\{AccountStatement,Amounts,StatementQr};
use App\Security\SensitiveAction;
use PDO;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request,Response};

final class StatementVerificationController extends AbstractController
{
    public function __construct(private PDO $db) {}

    public static function issue(PDO $db,int $branch,string $selected,array $account,string $from,string $to,string $reference): array
    {
        if ($account['group']!=='Customer' || !preg_match('/^customer:(\d+)$/D',$selected,$m)) {
            throw new \LogicException('Customer statement required');
        }
        // Reprinting the same version must not reset its attempt budget.
        $identity=[$branch,$m[1],$reference,hash('sha256',$account['name'])];
        $q=$db->prepare('INSERT INTO customer_statement_links(branch_id,customer_id,reference,name_hash,currency,start_day,end_day,token)
            VALUES (?,?,?,?,?,?,?,?) ON CONFLICT(branch_id,customer_id,reference,name_hash) DO NOTHING');
        $q->execute([...$identity,$account['currency'],$from,$to,bin2hex(random_bytes(16))]);
        $q=$db->prepare('SELECT token FROM customer_statement_links WHERE branch_id=? AND customer_id=? AND reference=? AND name_hash=?');
        $q->execute($identity);
        $token=$q->fetchColumn();
        if (!$token) throw new \RuntimeException('Cannot issue statement link');
        // Always use the agency domain, independent of the incoming Host header.
        $url='https://accounts.midnighttravel.net/verify/'.$token;
        return ['url'=>$url,'image'=>'data:image/png;base64,'.base64_encode(StatementQr::png($url))];
    }

    public function check(Request $r,string $token): Response
    {
        $ar=$r->getLocale()==='ar';
        $page=function(string $state,int $code=200,array $details=[]) use($ar):Response {
            $res=$this->render('verify_statement.html.twig',compact('ar','state','details'));
            $res->setStatusCode($code);
            $res->headers->set('X-Robots-Tag','noindex, nofollow, noarchive');
            if ($code===429) $res->headers->set('Retry-After','900');
            return $res;
        };
        if (SensitiveAction::sandbox()) return $page('invalid',404);
        $q=$this->db->prepare("SELECT v.*,p.name,c.decimals FROM customer_statement_links v
            JOIN parties p ON p.id=v.customer_id AND p.branch_id=v.branch_id AND p.currency=v.currency AND p.kind='customer'
            JOIN currencies c ON c.code=v.currency
            WHERE v.token=? AND NOT EXISTS(SELECT 1 FROM archived_parties a WHERE a.party_id=p.id)");
        $q->execute([$token]);
        $v=$q->fetch(PDO::FETCH_ASSOC);
        if (!$v) return $page('invalid',404);
        if (!$r->isMethod('POST')) return $page('form');
        $data=$r->request->all();
        if (!is_string($data['_token']??null) || !$this->isCsrfTokenValid('verify-balance',$data['_token'])) return $page('expired',403);
        $raw=$data['amount']??null;
        $side=$data['side']??null;
        if (!is_string($raw) || strlen($raw)>64 || !in_array($side,['due','credit'],true)) return $page('format',422);
        $normalized=strtr(trim($raw),['٫'=>'.','٬'=>',']);
        if (!preg_match('/^(?:[0-9٠-٩]+|[0-9٠-٩]{1,3}(?:,[0-9٠-٩]{3})+)(?:\.[0-9٠-٩]+)?$/uD',$normalized)) return $page('format',422);
        $digits=Amounts::clean($normalized);
        $parts=explode('.',$digits);
        $places=(int)$v['decimals'];
        if (strlen($parts[1]??'')>$places) return $page('format',422);
        $minor=ltrim($parts[0].str_pad($parts[1]??'',$places,'0',STR_PAD_RIGHT),'0') ?: '0';
        // Reserve atomically, including across devices. No entered amounts or client identifiers are stored.
        $now=time();
        $reserve=$this->db->prepare('UPDATE customer_statement_links SET
            attempts=CASE WHEN retry_at<=? THEN 1 ELSE attempts+1 END,
            retry_at=CASE WHEN retry_at<=? THEN ? ELSE retry_at END
            WHERE token=? AND (retry_at<=? OR attempts<5)');
        $reserve->execute([$now,$now,$now+900,$token,$now]);
        if (!$reserve->rowCount()) return $page('locked',429);
        $current=(new AccountStatement($this->db))->read((int)$v['branch_id'],'customer:'.$v['customer_id'],$v['currency'],$places,$v['start_day'],$v['end_day']);
        if ($current['reference']!==$v['reference'] || hash('sha256',$v['name'])!==$v['name_hash']) return $page('updated');
        $entered=($side==='credit' && $minor!=='0'?'-':'').$minor;
        if ($entered!==(string)$current['closing_minor']) return $page('mismatch');
        return $page('verified',200,[
            'initial'=>mb_substr(trim($v['name']),0,1).'•••','reference'=>$v['reference'],
            'period'=>$v['start_day'].' – '.$v['end_day'],'currency'=>$v['currency']
        ]);
    }
}
