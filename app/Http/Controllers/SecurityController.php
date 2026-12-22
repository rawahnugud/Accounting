<?php
declare(strict_types=1);
namespace App\Http\Controllers;

use App\Security\{StaffSecurity,Snapshots};
use PDO;
use PragmaRX\Google2FA\Google2FA;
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
        $q=$this->db->prepare('SELECT 1 FROM admin_factors f JOIN users u ON u.id=f.user_id WHERE u.email=?');
        $q->execute([$email]);
        $enabled=(bool)$q->fetchColumn();
        if ($session->get('factor_expires',0)<time()) $session->remove('pending_factor');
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
                } elseif ($action==='setup' && !$enabled && function_exists('sodium_crypto_secretbox')) {
                    $session->set('factor_expires',time()+600);
                    $session->set('pending_factor',(new Google2FA())->generateSecretKey(32));
                    $ok=true;
                } elseif ($action==='enable' && !$enabled && $session->has('pending_factor')) {
                    $q=$this->db->prepare("SELECT COUNT(*) FROM security_log WHERE actor=? AND event='enable failed' AND at>?");
                    $q->execute([$email,time()-600]);
                    if ($q->fetchColumn()<5 && password_verify($data->getString('password'),$this->getUser()->getPassword())) {
                        $this->db->beginTransaction();
                        $ok=$this->security->enroll($email,$session->get('pending_factor'),$data->getString('otp'));
                        if ($ok) {
                            $this->db->prepare('DELETE FROM staff_sessions WHERE email=?')->execute([$email]);
                            $session->remove('pending_factor');
                        }
                        $this->db->commit();
                    }
                } else {
                    $action='invalid';
                }
            } catch (\Throwable $e) {
                if ($this->db->inTransaction()) $this->db->rollBack();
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
            'sodium'=>function_exists('sodium_crypto_secretbox'),'enabled'=>$enabled,'secret'=>$enabled?null:$session->get('pending_factor'),
            'result'=>$session->remove('security_result'),'available'=>$available,
            'history'=>array_slice($history,0,10,true),'markers'=>$markers,'now'=>time(),
            'sessions'=>$q->fetchAll(),'events'=>$this->db->query('SELECT * FROM security_log ORDER BY id DESC LIMIT 30')->fetchAll(),
        ]);
        $response->headers->set('Cache-Control','private, no-store');
        return $response;
    }
}
