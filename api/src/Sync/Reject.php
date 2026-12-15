<?php

namespace App\Sync;

/** Opération refusée (règle du planning ou donnée invalide) : message en français, affiché dans « Modifications à revoir ». */
final class Reject extends \RuntimeException
{
}
