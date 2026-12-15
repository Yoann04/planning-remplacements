<?php

namespace App\EventSubscriber;

use App\Doctrine\OwnerFilter;
use App\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/** Active le filtre de propriétaire (OwnerFilter) pour le compte connecté, avant chaque contrôleur de l'API. */
final readonly class OwnerFilterSubscriber implements EventSubscriberInterface
{
    public function __construct(private EntityManagerInterface $em, private Security $security)
    {
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::CONTROLLER => 'onController', KernelEvents::FINISH_REQUEST => 'onFinish'];
    }

    /** Fin de la requête : filtre désactivé (rien ne doit rester filtré pour une autre requête ou une commande). */
    public function onFinish(): void
    {
        if ($this->em->getFilters()->isEnabled(OwnerFilter::NAME)) {
            $this->em->getFilters()->disable(OwnerFilter::NAME);
        }
    }

    public function onController(ControllerEvent $event): void
    {
        $user = $this->security->getUser();
        $filters = $this->em->getFilters();
        if (!$user instanceof User) {
            if ($filters->isEnabled(OwnerFilter::NAME)) {
                $filters->disable(OwnerFilter::NAME);
            }

            return;
        }
        $filters->enable(OwnerFilter::NAME)->setParameter('owner', bin2hex($user->getId()->toBinary()));
    }
}
