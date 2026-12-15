<?php

namespace App\Security;

/** Pas de session valide sur cet appareil (cookie absent, expiré, révoqué ou réutilisé) : il faut se reconnecter. */
final class SessionEnded extends \RuntimeException
{
}
