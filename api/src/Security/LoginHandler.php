<?php

namespace App\Security;

use App\Entity\User;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\Exception\TooManyLoginAttemptsAuthenticationException;
use Symfony\Component\Security\Http\Authentication\AuthenticationFailureHandlerInterface;
use Symfony\Component\Security\Http\Authentication\AuthenticationSuccessHandlerInterface;

/**
 * POST /api/login {email, password, remember} :
 *  - réussite → {"token": jeton d'accès} + cookie de renouvellement (voir TokenService) ;
 *  - échec → même message pour un mot de passe faux et pour une adresse inconnue (rien n'indique si le compte existe),
 *    429 après 5 essais ratés en 15 minutes (par adresse et par IP). Chaque échec est journalisé, sans le mot de passe.
 */
final readonly class LoginHandler implements AuthenticationSuccessHandlerInterface, AuthenticationFailureHandlerInterface
{
    public function __construct(private TokenService $tokens, private LoggerInterface $logger)
    {
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token): Response
    {
        $user = $token->getUser();
        \assert($user instanceof User);
        $body = json_decode($request->getContent(), true);
        $remember = !\is_array($body) || false !== ($body['remember'] ?? true);
        $response = new JsonResponse(['token' => $this->tokens->access($user)]);
        $response->headers->setCookie($this->tokens->start($user, $remember, $request));

        return $response;
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        $body = json_decode($request->getContent(), true);
        $email = \is_array($body) && \is_string($body['email'] ?? null) ? User::normalize($body['email']) : '';
        $this->logger->warning('Connexion refusée', ['email' => mb_substr($email, 0, 180), 'ip' => $request->getClientIp(), 'raison' => $exception::class]);

        return match (true) {
            $exception instanceof TooManyLoginAttemptsAuthenticationException => new JsonResponse(['error' => "Trop d'essais. Patientez 15 minutes avant de réessayer."], 429),
            $exception instanceof CustomUserMessageAccountStatusException => new JsonResponse(['error' => $exception->getMessageKey()], 401),
            default => new JsonResponse(['error' => 'Adresse e-mail ou mot de passe incorrect.'], 401),
        };
    }
}
