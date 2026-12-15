<?php

namespace App\Logging;

use Monolog\Attribute\AsMonologProcessor;
use Monolog\LogRecord;
use Monolog\Processor\ProcessorInterface;

/**
 * Journaux : jamais de mot de passe, de jeton, ni de contenu saisi (pense-bêtes, textes). Toute donnée de contexte dont
 * le nom ressemble à l'un d'eux est remplacée par « [masqué] », à n'importe quelle profondeur.
 */
#[AsMonologProcessor]
final class RedactProcessor implements ProcessorInterface
{
    private const SENSITIVE = '/pass|token|jeton|secret|authorization|cookie|refresh|^text$|^label$|^note|^data$|^body$|^content$/i';

    public function __invoke(LogRecord $record): LogRecord
    {
        return $record->with(context: self::clean($record->context), extra: self::clean($record->extra));
    }

    private static function clean(array $values): array
    {
        foreach ($values as $k => $v) {
            if (\is_string($k) && preg_match(self::SENSITIVE, $k)) {
                $values[$k] = '[masqué]';
            } elseif (\is_array($v)) {
                $values[$k] = self::clean($v);
            }
        }

        return $values;
    }
}
