<?php
declare(strict_types=1);
namespace App\Security;

use PDO;
use PragmaRX\Google2FA\Google2FA;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;
use Symfony\Component\Security\Http\Event\{CheckPassportEvent,LoginFailureEvent,LoginSuccessEvent,LogoutEvent};

final class StaffSecurity implements EventSubscriberInterface
{
    public const IDLE = 1800;

    public function __construct(private PDO $db, private RequestStack $requests, private TokenStorageInterface $tokens) {}

    public static function getSubscribedEvents(): array
    {
        return [
            CheckPassportEvent::class => ['secondFactor', -100],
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

    private function key(): string
    {
        $key = $_SERVER['APP_KEY'] ?? $_ENV['APP_KEY'] ?? '';
        if (strlen($key)<32) throw new \RuntimeException('A private application key is required');
        return hash_hkdf('sha256',$key,32,'accounting-admin-factor-v1');
    }

    public function enroll(string $email, string $secret, string $code): bool
    {
        if (!preg_match('/^[0-9]{6}$/D',$code)) return false;
        $step = (new Google2FA())->verifyKeyNewer($secret,$code,0,1);
        if (!$step) return false;
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);
        $sealed = base64_encode($nonce.sodium_crypto_secretbox($secret,$nonce,$this->key()));
        $q = $this->db->prepare('INSERT INTO admin_factors(user_id,secret,last_step) SELECT id,?,? FROM users WHERE email=? AND is_admin=1');
        $q->execute([$sealed,$step,$email]);
        return $q->rowCount() === 1;
    }

    public function secondFactor(CheckPassportEvent $event): void
    {
        $user = $event->getPassport()->getUser();
        if (!in_array('ROLE_ADMIN',$user->getRoles(),true)) return;
        $q = $this->db->prepare('SELECT f.* FROM admin_factors f JOIN users u ON u.id=f.user_id WHERE u.email=?');
        $q->execute([$user->getUserIdentifier()]);
        if (!$factor=$q->fetch()) return;
        $code = $this->requests->getCurrentRequest()->request->getString('otp');
        if (!preg_match('/^[0-9]{6}$/D',$code)) throw new BadCredentialsException();
        $sealed = base64_decode($factor['secret'],true);
        $n = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES;
        $secret = sodium_crypto_secretbox_open(substr($sealed,$n),substr($sealed,0,$n),$this->key());
        if (!$secret || !($step=(new Google2FA())->verifyKeyNewer($secret,$code,(int)$factor['last_step'],1))) {
            throw new BadCredentialsException();
        }
        $q = $this->db->prepare('UPDATE admin_factors SET last_step=? WHERE user_id=? AND last_step<? AND secret=?');
        $q->execute([$step,$factor['user_id'],$step,$factor['secret']]);
        if (!$q->rowCount()) throw new BadCredentialsException();
    }

    public function login(LoginSuccessEvent $event): void
    {
        $email = $event->getUser()->getUserIdentifier();
        $session = $event->getRequest()->getSession();
        $this->forget();
        $key = bin2hex(random_bytes(32));
        $session->set('staff_key',$key);
        $session->remove('pending_factor');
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
