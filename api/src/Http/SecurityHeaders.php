<?php

namespace App\Http;

/**
 * En-têtes de sécurité HTTP, au même endroit pour les trois façons de servir l'application :
 *  - réponses de l'API (SecurityHeadersSubscriber) ;
 *  - fichiers de l'application en production (api/public/.htaccess, vérifié par SecurityHeadersTest) ;
 *  - serveur local qui imite la production (scripts/serveur-local.php).
 */
final class SecurityHeaders
{
    /**
     * Politique de contenu de l'application Angular : rien d'autre que ses propres fichiers, plus les polices Google.
     * style-src 'unsafe-inline' : Angular insère les styles de ses composants dans la page (pas de script en ligne permis).
     */
    public const APP_CSP = "default-src 'self'; script-src 'self'; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; "
        ."font-src 'self' https://fonts.gstatic.com; img-src 'self' data:; connect-src 'self' https://fonts.googleapis.com https://fonts.gstatic.com; "
        ."manifest-src 'self'; worker-src 'self'; object-src 'none'; base-uri 'self'; form-action 'self'; frame-ancestors 'none'";

    /** Réponses JSON de l'API : rien ne doit jamais s'y exécuter ni s'y afficher dans un cadre. */
    public const API_CSP = "default-src 'none'; frame-ancestors 'none'";

    /** @return array<string, string> */
    public static function common(): array
    {
        return [
            'X-Content-Type-Options' => 'nosniff',
            'Referrer-Policy' => 'no-referrer',
            'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=(), usb=(), interest-cohort=()',
            'X-Frame-Options' => 'DENY',
            'Cross-Origin-Opener-Policy' => 'same-origin',
        ];
    }

    /** HTTPS obligatoire pendant un an (envoyé seulement en HTTPS ; pas de « preload » : décision réversible). */
    public const HSTS = 'max-age=31536000';
}
