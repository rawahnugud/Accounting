<?php
declare(strict_types=1);
namespace App\Http\Controllers;

use App\Security\{StaffSecurity,Snapshots};
use PDO;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\{Request,Response};

final class SecurityController extends AbstractController
{
    public function __construct(private PDO $db, private StaffSecurity $security) {}

    public function panel(Request $request): Response
    {
        $this->denyAccessUnlessGranted('ROLE_ADMIN');
        $email=$this->getUser()->getUserIdentifier();
        $session=$request->getSession();
        if ($request->isMethod('POST')) {
            $data=$request->request;
            if (!$this->isCsrfTokenValid('security',$data->getString('_token'))) throw $this->createAccessDeniedException();
            $action=$data->getString('action');
            $ok=false;
            try {
                if ($action==='snapshot') {
                    Snapshots::create($this->db,'manual');
                    $ok=true;
                } elseif ($action==='test') {
                    Snapshots::drill();
                    $ok=true;
                } elseif ($action==='revoke') {
                    $target=$data->getString('email');
                    $q=$this->db->prepare('DELETE FROM staff_sessions WHERE email=? AND token_hash<>?');
                    $q->execute([$target,$this->security->sessionHash()]);
                    $ok=$q->rowCount()>0;
                } else {
                    $action='invalid';
                }
            } catch (\Throwable $e) {
                error_log('Security action failed: '.get_class($e));
                $ok=false;
            }
            $this->security->log($email,$action.($ok?' ok':' failed'),$target??'');
            $session->set('security_result',$ok);
            return $this->redirectToRoute('security_panel',[],303);
        }
        $history=[];
        $markers=[];
        $available=false;
        try {
            $history=Snapshots::history();
            foreach (['tested','uploaded','scheduled','failed'] as $key) {
                $file=Snapshots::directory().'/.'.$key;
                if (is_file($file)) $markers[$key]=filemtime($file);
            }
            $available=true;
        } catch (\Throwable) {}
        $q=$this->db->prepare('SELECT email,MAX(last_seen) AS seen FROM staff_sessions WHERE last_seen>? AND token_hash<>? GROUP BY email ORDER BY seen DESC');
        $q->execute([time()-StaffSecurity::IDLE,$this->security->sessionHash()]);
        $response=$this->render('security.html.twig',[
            'result'=>$session->remove('security_result'),'available'=>$available,
            'history'=>array_slice($history,0,10,true),'markers'=>$markers,'now'=>time(),
            'sessions'=>$q->fetchAll(),'events'=>$this->db->query('SELECT * FROM security_log ORDER BY id DESC LIMIT 30')->fetchAll(),
        ]);
        $response->headers->set('Cache-Control','private, no-store');
        return $response;
    }
}
