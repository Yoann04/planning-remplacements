<?php

/**
 * Serveur local qui imite la production : application compilée et API à la même adresse, service worker actif.
 * Sert à tester le mode hors connexion (arrêter ce serveur = plus de réseau pour l'application).
 *
 *   npm --prefix web run build
 *   php -S 127.0.0.1:8080 -t web/dist/web/browser scripts/serveur-local.php
 *
 * Développement uniquement : jamais utilisé sur le serveur (en production, c'est api/public/.htaccess).
 */
$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', \PHP_URL_PATH) ?: '/';

// Mêmes en-têtes de sécurité qu'en production (api/public/.htaccess), pour vérifier la politique de contenu en local.
require_once dirname(__DIR__).'/api/src/Http/SecurityHeaders.php';
if (!str_starts_with($path, '/api')) {
    header('Content-Security-Policy: '.App\Http\SecurityHeaders::APP_CSP);
    foreach (App\Http\SecurityHeaders::common() as $name => $value) {
        header("$name: $value");
    }
}

if (str_starts_with($path, '/api/') || '/api' === $path) {
    $public = dirname(__DIR__).'/api/public';
    $_SERVER['SCRIPT_FILENAME'] = $public.'/index.php';
    $_SERVER['SCRIPT_NAME'] = '/index.php';
    chdir($public);
    require $public.'/index.php';

    return true;
}

$root = realpath($_SERVER['DOCUMENT_ROOT']);
$file = realpath($root.$path);
// Fichiers servis ici (et non par le serveur de PHP, qui retirerait les en-têtes de sécurité ci-dessus).
$types = ['html' => 'text/html; charset=utf-8', 'js' => 'text/javascript', 'css' => 'text/css', 'json' => 'application/json',
    'webmanifest' => 'application/manifest+json', 'png' => 'image/png', 'svg' => 'image/svg+xml', 'ico' => 'image/x-icon', 'txt' => 'text/plain'];
if (!$file || !is_file($file) || !str_starts_with($file, $root.\DIRECTORY_SEPARATOR)) {
    $file = $root.'/index.html'; // toute autre adresse : l'application
}
header('Content-Type: '.($types[strtolower(pathinfo($file, \PATHINFO_EXTENSION))] ?? 'application/octet-stream'));
readfile($file);

return true;
