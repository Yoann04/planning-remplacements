<?php

/** Outils communs à bin/backup et bin/restore : lecture de DATABASE_URL et identifiants passés par fichier temporaire. */

use Symfony\Component\Dotenv\Dotenv;

require dirname(__DIR__).'/vendor/autoload.php';
date_default_timezone_set('Europe/Paris'); // noms de fichiers à l'heure de Paris
(new Dotenv())->bootEnv(dirname(__DIR__).'/.env');

/** @return array{host: string, port: int, user: string, pass: string, name: string} */
function database(): array
{
    $u = parse_url((string) ($_SERVER['DATABASE_URL'] ?? $_ENV['DATABASE_URL'] ?? ''));
    if (!$u || !in_array($u['scheme'] ?? '', ['mysql', 'mariadb', 'pdo-mysql'], true)) {
        fwrite(STDERR, "DATABASE_URL doit désigner une base MySQL ou MariaDB.\n");
        exit(1);
    }

    return ['host' => $u['host'] ?? '127.0.0.1', 'port' => (int) ($u['port'] ?? 3306), 'user' => urldecode($u['user'] ?? ''),
        'pass' => urldecode($u['pass'] ?? ''), 'name' => ltrim($u['path'] ?? '', '/')];
}

/** Appelle $fn avec un fichier d'identifiants MySQL temporaire (droits 600), toujours effacé ensuite. */
function with_credentials(array $db, callable $fn): void
{
    $cnf = tempnam(sys_get_temp_dir(), 'planning-db-');
    chmod($cnf, 0600);
    $esc = static fn (string $v) => '"'.addcslashes($v, "\\\"").'"';
    file_put_contents($cnf, "[client]\nhost={$esc($db['host'])}\nport={$db['port']}\nuser={$esc($db['user'])}\npassword={$esc($db['pass'])}\n");
    try {
        $fn($cnf);
    } finally {
        @unlink($cnf);
    }
}
