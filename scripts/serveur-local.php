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
if ($file && is_file($file) && str_starts_with($file, $root.\DIRECTORY_SEPARATOR)) {
    return false; // fichier de l'application : servi tel quel
}

header('Content-Type: text/html; charset=utf-8');
readfile($root.'/index.html');

return true;
