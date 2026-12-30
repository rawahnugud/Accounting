<?php
declare(strict_types=1);

namespace App;

use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/** Stops other sites framing the books (clickjacking) and keeps reset-link addresses out of Referer headers. */
final class SecurityHeaders implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::RESPONSE => 'add'];
    }

    public function add(ResponseEvent $event): void
    {
        $headers = $event->getResponse()->headers;
        $headers->set('X-Frame-Options', 'SAMEORIGIN');
        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('Referrer-Policy', preg_match('~^/(?:verify|reset-password)/~',$event->getRequest()->getPathInfo()) ? 'no-referrer' : 'same-origin');
        // Dynamic accounting pages, statements, exports and credentials must never be cached.
        $headers->set('Cache-Control','private, no-store, max-age=0');
        $headers->set('Pragma','no-cache');
        $headers->set('Content-Security-Policy',"frame-ancestors 'self'; base-uri 'self'; object-src 'none'; form-action 'self'");
        if ($event->getRequest()->isSecure()) { $headers->set('Strict-Transport-Security','max-age=31536000'); }
    }
}
