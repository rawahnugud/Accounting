<?php
declare(strict_types=1);
namespace App\Security;

use PDO;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\SwitchUserToken;

final class StaffViewGuard implements EventSubscriberInterface
{
    public function __construct(private TokenStorageInterface $tokens,private PDO $db) {}
    public static function getSubscribedEvents(): array { return [KernelEvents::CONTROLLER=>'check']; }

    public function check(ControllerEvent $event): void
    {
        $token=$this->tokens->getToken();
        if (!$token instanceof SwitchUserToken) { return; }
        $r=$event->getRequest();
        $route=$r->attributes->get('_route');
        if ($route==='staff_view_exit') { return; }
        $q=$this->db->prepare('SELECT id,is_admin FROM users WHERE email=?');
        $q->execute([$token->getOriginalToken()->getUserIdentifier()]);
        $actor=$q->fetch(PDO::FETCH_ASSOC);
        $q->execute([$token->getUserIdentifier()]);
        $target=$q->fetch(PDO::FETCH_ASSOC);
        if (!$target || $target['is_admin'] || !$actor || !$actor['is_admin'] || (int)$r->getSession()->get('staff_view_expires',0)<time()) {
            throw new AccessDeniedHttpException('Staff view expired. Exit staff view and sign in again.');
        }
        // No impersonated live mutations, not even by crafting a direct POST.
        // The workspace search is a read-only POST, allowed explicitly.
        if (!$r->isMethodSafe() && $route!=='workspace_search') {
            if (!SensitiveAction::sandbox()) { throw new AccessDeniedHttpException('Staff view is read-only.'); }
            $this->db->prepare("INSERT INTO audit_events(user_id,action,detail) VALUES (?,'Sandbox staff operation',?)")
                ->execute([$actor['id'],'As '.$token->getUserIdentifier().' · '.$route]);
        }
        if (in_array($route,['owner_reset','staff_view'],true)) { throw new NotFoundHttpException(); }
        if (in_array($route,['forgot_password','reset_password'],true)) { throw new AccessDeniedHttpException('Exit staff view first.'); }
    }
}
