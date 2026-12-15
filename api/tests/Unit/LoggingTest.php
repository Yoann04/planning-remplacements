<?php

namespace App\Tests\Unit;

use App\Logging\RedactProcessor;
use App\Security\LoginHandler;
use App\Security\TokenService;
use Monolog\Handler\TestHandler;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\Exception\BadCredentialsException;

/** Journaux : utiles (connexions refusées…) mais sans mot de passe, jeton ni contenu saisi. */
final class LoggingTest extends TestCase
{
    public function testFailedLoginIsLoggedWithoutThePassword(): void
    {
        $handler = new TestHandler();
        $logger = new Logger('app', [$handler], [new RedactProcessor()]);
        $login = new LoginHandler((new \ReflectionClass(TokenService::class))->newInstanceWithoutConstructor(), $logger);
        $request = Request::create('/api/login', 'POST', server: ['REMOTE_ADDR' => '203.0.113.7'], content: json_encode(['email' => ' Infirmiere@Exemple.fr', 'password' => 'mon-secret-tres-long']));
        $login->onAuthenticationFailure($request, new BadCredentialsException());

        $record = $handler->getRecords()[0];
        self::assertSame('Connexion refusée', $record->message);
        self::assertSame('infirmiere@exemple.fr', $record->context['email']);
        self::assertSame('203.0.113.7', $record->context['ip']);
        self::assertStringNotContainsString('mon-secret-tres-long', json_encode($handler->getRecords()));
    }

    public function testSensitiveContextIsMasked(): void
    {
        $handler = new TestHandler();
        $logger = new Logger('app', [$handler], [new RedactProcessor()]);
        $logger->error('Erreur', ['password' => 'x', 'nested' => ['refreshToken' => 'y', 'Authorization' => 'Bearer z', 'text' => 'Mme Martin, diabète'], 'user' => 'id-123']);
        $c = $handler->getRecords()[0]->context;
        self::assertSame(['password' => '[masqué]', 'nested' => ['refreshToken' => '[masqué]', 'Authorization' => '[masqué]', 'text' => '[masqué]'], 'user' => 'id-123'], $c);
    }
}
