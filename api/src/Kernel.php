<?php

namespace App;

use Symfony\Bundle\FrameworkBundle\Kernel\MicroKernelTrait;
use Symfony\Component\HttpKernel\Kernel as BaseKernel;

class Kernel extends BaseKernel
{
    use MicroKernelTrait;

    /**
     * Les heures enregistrées en base (sans fuseau) sont toujours en UTC, quel que soit le réglage de PHP sur le serveur :
     * indispensable pour comparer l'heure d'une modification faite sur l'appareil à celle du serveur.
     * « Aujourd'hui » reste calculé dans le fuseau de l'utilisatrice (voir Service\Today).
     */
    public function boot(): void
    {
        date_default_timezone_set('UTC');
        parent::boot();
    }
}
