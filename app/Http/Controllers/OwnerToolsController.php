<?php
declare(strict_types=1);
namespace App\Http\Controllers;

use App\Accounting\TrialReset;
use App\Security\SensitiveAction;
use App\Security\StaffProvider;
use DomainException;
use PDO;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;

final class OwnerToolsController extends AbstractController
{
    public function __construct(private PDO $db,private TokenStorageInterface $tokens,private StaffProvider $staff) {}

    private function administrator(): array
    {
        if ($this->tokens->getToken() instanceof SwitchUserToken || !$this->isGranted('ROLE_ADMIN')) { throw $this->createNotFoundException(); }
        $q=$this->db->prepare('SELECT id,email,password,is_admin FROM users WHERE email=? AND is_admin=1');
        $q->execute([$this->getUser()->getUserIdentifier()]);
        return $q->fetch(PDO::FETCH_ASSOC) ?: throw $this->createNotFoundException();
    }

    private function csrf(Request $r,string $purpose): void
    {
        if (!$this->isCsrfTokenValid($purpose,$r->request->get('_token'))) { throw new HttpException(419,'Form expired.'); }
    }

    private function reauthenticate(Request $r,array $actor,string $purpose): bool
    {
        if (!SensitiveAction::allow($this->db,$purpose,(int)$actor['id'])) {
            $this->addFlash('error','Too many confirmation attempts. Try again in five minutes.'); return false;
        }
        $password=(string)$r->request->get('password','');
        if (strlen($password)>72 || str_contains($password,"\0") || !password_verify($password,$actor['password'])) {
            $this->addFlash('error','Password confirmation failed.'); return false;
        }
        return true;
    }

    public function backup(Request $r): Response
    {
        $actor=$this->administrator();
        if (!$r->isSecure() && !(($_SERVER['APP_ENV'] ?? '')==='local' && PHP_SAPI==='cli-server' && $r->getClientIp()==='127.0.0.1')) {
            throw $this->createNotFoundException();
        }
        if (!$this->isCsrfTokenValid('accounting-backup',$r->request->get('backup_token'))) {
            throw new HttpException(419,'Form expired.');
        }
        if (!$this->reauthenticate($r,$actor,'accounting-backup')) {
            return $this->redirectToRoute('control');
        }

        // Use the private database directory. Refuse tempnam's fallback to a shared directory.
        $file=null;
        try {
            $source=$this->db->query('PRAGMA database_list')->fetch(PDO::FETCH_ASSOC);
            $dir=dirname($source['file']);
            $file=tempnam($dir,'.accounting-backup-');
            if (!$file || dirname($file)!==$dir) { throw new \RuntimeException(); }
            $this->db->exec('VACUUM main INTO '.$this->db->quote($file));
            $copy=new PDO('sqlite:'.$file);
            if ($copy->query('PRAGMA integrity_check')->fetchColumn()!=='ok') {
                throw new \RuntimeException();
            }
            unset($copy);
            clearstatcache(true,$file);
            $length=filesize($file);
            $stream=fopen($file,'rb');
            // On the Linux host only the open handle remains, even if the download is cancelled.
            if (!$length || !$stream || !unlink($file)) { throw new \RuntimeException(); }
            $file=null;
            $name=(SensitiveAction::sandbox()?'Sandbox-':'').'Midnight-Accounting-'.gmdate('Y-m-d-His').'-UTC.sqlite';
            $this->db->prepare("INSERT INTO audit_events(user_id,action,detail) VALUES (?,'Database backup',?)")
                ->execute([$actor['id'],$name]);
            return new \Symfony\Component\HttpFoundation\StreamedResponse(static function () use ($stream): void {
                try { fpassthru($stream); } finally { fclose($stream); }
            },200,[
                'Content-Type'=>'application/octet-stream',
                'Content-Length'=>(string)$length,
                'Content-Disposition'=>'attachment; filename="'.$name.'"',
                'Cache-Control'=>'private, no-store',
                'X-Content-Type-Options'=>'nosniff',
            ]);
        } catch (\Throwable $error) {
            error_log('Accounting database backup failed: '.get_class($error).' '.$error->getCode());
            $this->addFlash('error',$r->getLocale()==='ar'?'تعذر إنشاء نسخة احتياطية سليمة. تحقق من مساحة التخزين وحاول مجدداً.':'Could not create a verified backup. Check available disk space and try again.');
            return $this->redirectToRoute('control');
        } finally {
            if ($file && is_file($file)) { unlink($file); }
        }
    }

    public function reset(Request $r): Response
    {
        $actor=$this->administrator();
        if (!SensitiveAction::owner($actor['email'])) { throw $this->createNotFoundException(); }
        if (!$r->isSecure() && !(($_SERVER['APP_ENV'] ?? '')==='local' && PHP_SAPI==='cli-server' && $r->getClientIp()==='127.0.0.1')) { throw $this->createNotFoundException(); }
        $reset=new TrialReset($this->db);
        $session=$r->getSession();
        if ($r->isMethod('POST')) {
            $this->csrf($r,'owner-reset');
            // One-use, expiring, session-bound preview. Never accept an arbitrary client digest.
            $preview=$session->remove('owner_reset_preview');
            if (!is_array($preview) || $preview['expires']<time() ||
                $preview['owner']!==(int)$actor['id'] || !hash_equals($preview['nonce'],(string)$r->request->get('preview','')) ||
                $r->request->get('confirmation')!=='RESET-TRIAL-ENTRIES' || $r->request->get('staff_stopped')!=='yes') {
                $this->addFlash('error','Review the records and enter the exact confirmation phrase.'); return $this->redirectToRoute('owner_reset');
            }
            if (!$this->reauthenticate($r,$actor,'owner-reset')) { return $this->redirectToRoute('owner_reset'); }
            try {
                $result=$reset->apply($actor['email'],$preview['digest'],(string)$r->request->get('password'));
                $this->addFlash('message',$result['backup']?'Financial reset verified. All ledger balances are zero.':'Nothing to reset.');
            } catch (DomainException $e) { $this->addFlash('error',$e->getMessage()); }
            catch (\Throwable $e) { error_log('Accounting owner reset failed: '.get_class($e)); $this->addFlash('error','Reset aborted. No financial records were changed. Verify server backup settings or use cPanel.'); }
            return $this->redirectToRoute('owner_reset');
        }
        try { $review=$reset->preview(); }
        catch (\Throwable $e) { throw new HttpException(503,'Reset unavailable. Check the database schema from cPanel.'); }
        $nonce=bin2hex(random_bytes(24));
        $session->set('owner_reset_preview',['nonce'=>$nonce,'expires'=>time()+300,'owner'=>(int)$actor['id'],'digest'=>$review['digest']]);
        return $this->render('owner_reset.html.twig',['counts'=>$review['counts'],'nonce'=>$nonce]);
    }

    public function impersonate(Request $r): Response
    {
        $actor=$this->administrator();
        if (!$r->isSecure() && !(($_SERVER['APP_ENV'] ?? '')==='local' && PHP_SAPI==='cli-server' && $r->getClientIp()==='127.0.0.1')) { throw $this->createNotFoundException(); }
        if ($r->isMethod('POST')) {
            $this->csrf($r,'staff-view');
            if (!$this->reauthenticate($r,$actor,'staff-view')) { return $this->redirectToRoute('staff_view'); }
            $q=$this->db->prepare('SELECT id,email FROM users WHERE id=? AND is_admin=0');
            $q->execute([$r->request->getInt('staff')]);
            $target=$q->fetch(PDO::FETCH_ASSOC);
            if (!$target) { throw $this->createNotFoundException(); }
            $user=$this->staff->loadUserByIdentifier($target['email']);
            $original=$this->tokens->getToken();
            $this->db->prepare("INSERT INTO audit_events(user_id,action,detail) VALUES (?,'Staff view started',?)")
                ->execute([$actor['id'],'Staff ID '.$target['id'].(SensitiveAction::sandbox()?' · sandbox':' · read-only')]);
            $r->getSession()->remove('owner_reset_preview');
            $r->getSession()->migrate(true);
            $r->getSession()->set('staff_view_expires',time()+1800);
            $this->tokens->setToken(new SwitchUserToken($user,'main',$user->getRoles(),$original));
            return $this->redirectToRoute('home');
        }
        return $this->render('staff_view.html.twig',['staff'=>$this->db->query('SELECT id,name,email FROM users WHERE is_admin=0 ORDER BY name')->fetchAll(PDO::FETCH_ASSOC),'sandbox'=>SensitiveAction::sandbox()]);
    }

    public function leave(Request $r): Response
    {
        $this->csrf($r,'staff-view-exit');
        $token=$this->tokens->getToken();
        if (!$token instanceof SwitchUserToken) { throw $this->createNotFoundException(); }
        $original=$token->getOriginalToken();
        $email=$original->getUserIdentifier();
        $q=$this->db->prepare('SELECT id,password,is_admin FROM users WHERE email=?');
        $q->execute([$email]); $actor=$q->fetch(PDO::FETCH_ASSOC);
        if ($actor) {
            $this->db->prepare("INSERT INTO audit_events(user_id,action,detail) VALUES (?,'Staff view ended',?)")
                ->execute([$actor['id'],'Staff view session ended']);
        }
        // Re-authenticate the administrator after leaving; stale credentials cannot restore privilege.
        $this->tokens->setToken(null);
        $r->getSession()->invalidate();
        return $this->redirectToRoute('login');
    }
}
