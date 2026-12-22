<?php
declare(strict_types=1);
namespace App\Security;

use PDO;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Http\Event\{LoginFailureEvent,LoginSuccessEvent,LogoutEvent};

final class StaffSecurity implements EventSubscriberInterface
{
    public const IDLE = 7200;

    public function __construct(private PDO $db, private RequestStack $requests, private TokenStorageInterface $tokens) {}

    public static function getSubscribedEvents(): array
    {
        return [
            LoginSuccessEvent::class => 'login',
            LoginFailureEvent::class => 'failure',
            LogoutEvent::class => ['logout', 100],
            RequestEvent::class => ['guard', 5],
        ];
    }

    public function log(string $actor, string $event, string $subject = ''): void
    {
        $this->db->prepare('INSERT INTO security_log(at,actor,event,subject) VALUES(?,?,?,?)')
            ->execute([time(),substr($actor,0,254),$event,$subject]);
    }

    public function login(LoginSuccessEvent $event): void
    {
        $email = $event->getUser()->getUserIdentifier();
        $session = $event->getRequest()->getSession();
        $this->forget();
        $key = bin2hex(random_bytes(32));
        $session->set('staff_key',$key);
        $this->db->prepare('DELETE FROM staff_sessions WHERE last_seen<=?')->execute([time()-self::IDLE]);
        $this->db->prepare('INSERT INTO staff_sessions VALUES (?,?,?)')->execute([hash('sha256',$key),$email,time()]);
        $this->log($email,'Signed in');
    }

    public function failure(LoginFailureEvent $event): void
    {
        $email = $event->getRequest()->request->all()['email'] ?? '';
        $this->log(is_string($email)?$email:'','Sign-in failed');
    }

    public function sessionHash(): string
    {
        return hash('sha256',$this->requests->getSession()->get('staff_key',''));
    }

    private function forget(): void
    {
        $this->db->prepare('DELETE FROM staff_sessions WHERE token_hash=?')->execute([$this->sessionHash()]);
    }

    public function logout(LogoutEvent $event): void
    {
        $this->forget();
        if ($token=$event->getToken()) $this->log($token->getUserIdentifier(),'Signed out');
    }

    public function guard(RequestEvent $event): void
    {
        if (!$event->isMainRequest() || !($token=$this->tokens->getToken()) || !$token->getUser()) return;
        $email = $token->getUserIdentifier();
        $q = $this->db->prepare('UPDATE staff_sessions SET last_seen=? WHERE token_hash=? AND email=? AND last_seen>?');
        $q->execute([time(),$this->sessionHash(),$email,time()-self::IDLE]);
        if ($q->rowCount()) return;
        $this->tokens->setToken(null);
        $event->getRequest()->getSession()->invalidate();
        $event->setResponse(new RedirectResponse($event->getRequest()->getBaseUrl().'/login',303));
    }
}
