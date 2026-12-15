<?php

namespace App\EventSubscriber;

use App\Http\SecurityHeaders;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/** En-têtes de sécurité sur toutes les réponses de Symfony (voir App\Http\SecurityHeaders). */
final class SecurityHeadersSubscriber implements EventSubscriberInterface
{
    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::RESPONSE => ['onResponse', -10]];
    }

    public function onResponse(ResponseEvent $event): void
    {
        $headers = $event->getResponse()->headers;
        foreach (SecurityHeaders::common() as $name => $value) {
            $headers->set($name, $value);
        }
        $headers->set('Content-Security-Policy', SecurityHeaders::API_CSP);
        if ($event->getRequest()->isSecure()) {
            $headers->set('Strict-Transport-Security', SecurityHeaders::HSTS);
        }
        if (str_starts_with($event->getRequest()->getPathInfo(), '/api')) {
            $headers->set('Cache-Control', 'no-store'); // données personnelles : jamais gardées par un cache intermédiaire
        }
    }
}
