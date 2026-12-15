<?php

namespace App\Tests\Api;

use App\Http\SecurityHeaders;
use App\Tests\ApiTestCase;

/** En-têtes de sécurité HTTP, CORS fermé, erreurs neutres (15/12/2026). */
final class SecurityHeadersTest extends ApiTestCase
{
    public function testApiResponsesCarrySecurityHeaders(): void
    {
        $this->client->request('GET', '/api/health', server: ['HTTPS' => 'on']);
        $h = $this->client->getResponse()->headers;
        self::assertSame('nosniff', $h->get('X-Content-Type-Options'));
        self::assertSame('no-referrer', $h->get('Referrer-Policy'));
        self::assertSame('DENY', $h->get('X-Frame-Options'));
        self::assertSame(SecurityHeaders::API_CSP, $h->get('Content-Security-Policy'));
        self::assertSame('max-age=31536000', $h->get('Strict-Transport-Security'));
        self::assertStringContainsString('camera=()', (string) $h->get('Permissions-Policy'));
        self::assertStringContainsString('no-store', (string) $h->get('Cache-Control'), 'Données personnelles jamais en cache');
    }

    public function testNoCorsForOtherSites(): void
    {
        $this->client->request('OPTIONS', '/api/planning', server: ['HTTP_ORIGIN' => 'https://site-malveillant.example', 'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET']);
        self::assertNull($this->client->getResponse()->headers->get('Access-Control-Allow-Origin'));
        $this->client->request('GET', '/api/health', server: ['HTTP_ORIGIN' => 'https://site-malveillant.example']);
        self::assertNull($this->client->getResponse()->headers->get('Access-Control-Allow-Origin'));
    }

    public function testErrorsNeverLeakDetails(): void
    {
        $r = $this->api('GET', '/api/nexiste-pas');
        self::assertSame([404, ['error' => 'Adresse inconnue.']], [$this->httpStatus(), $r]);
        $r = $this->api('GET', '/api/planning');
        self::assertSame([401, 'Session expirée : reconnectez-vous.'], [$this->httpStatus(), $r['error'] ?? $r['message'] ?? null]);
        self::assertFalse(static::getContainer()->getParameter('kernel.debug') && 'prod' === static::getContainer()->getParameter('kernel.environment'));
    }

    public function testProductionFilesUseTheSameContentPolicy(): void
    {
        $htaccess = (string) file_get_contents(\dirname(__DIR__, 2).'/public/.htaccess');
        self::assertStringContainsString('Header always set Content-Security-Policy "'.SecurityHeaders::APP_CSP.'"', $htaccess, '.htaccess et SecurityHeaders::APP_CSP identiques');
        foreach (SecurityHeaders::common() as $name => $value) {
            self::assertStringContainsString("Header always set $name \"$value\"", $htaccess);
        }
        // Aucun script en ligne dans la page de l'application (sinon la politique « script-src 'self' » le bloquerait).
        $index = (string) file_get_contents(\dirname(__DIR__, 3).'/web/src/index.html');
        self::assertDoesNotMatchRegularExpression('/<script(?![^>]*\bsrc=)[^>]*>/i', $index);
        self::assertDoesNotMatchRegularExpression('/\son[a-z]+\s*=/i', $index, 'Aucun gestionnaire en ligne (onload, onclick…)');
        $angular = json_decode((string) file_get_contents(\dirname(__DIR__, 3).'/web/angular.json'), true);
        foreach ($angular['projects'] as $p) {
            self::assertFalse($p['architect']['build']['configurations']['production']['optimization']['styles']['inlineCritical'], 'Pas de script ajouté par Angular pour les styles');
        }
    }
}
