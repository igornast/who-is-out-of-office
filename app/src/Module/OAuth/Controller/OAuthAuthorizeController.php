<?php

declare(strict_types=1);

namespace App\Module\OAuth\Controller;

use App\Infrastructure\Doctrine\Entity\User;
use App\Module\OAuth\DTO\AuthorizationRequestDTO;
use App\Module\OAuth\DTO\OAuthConsentDTO;
use App\Module\OAuth\Exception\OAuthErrorException;
use App\Module\OAuth\Form\OAuthConsentFormType;
use App\Module\OAuth\Service\AuthorizationRequestValidator;
use App\Module\OAuth\Service\OAuthPageHeaders;
use App\Module\OAuth\Service\OAuthServerConfig;
use App\Module\OAuth\Service\PendingAuthorizationStore;
use App\Module\OAuth\Service\RedirectUriValidator;
use App\Shared\Facade\AppSettingsFacadeInterface;
use App\Shared\Facade\OAuthFacadeInterface;
use App\Shared\Facade\UserFacadeInterface;
use App\Shared\Exception\OAuthServerMisconfiguredException;
use App\Shared\Handler\OAuth\Command\IssueAuthorizationCodeCommand;
use Psr\Log\LoggerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[IsGranted('ROLE_USER')]
class OAuthAuthorizeController extends AbstractController
{
    public function __construct(
        private readonly AuthorizationRequestValidator $requestValidator,
        private readonly RedirectUriValidator $redirectUriValidator,
        private readonly PendingAuthorizationStore $pendingAuthorizationStore,
        private readonly OAuthFacadeInterface $oauthFacade,
        private readonly OAuthServerConfig $serverConfig,
        private readonly OAuthPageHeaders $pageHeaders,
        private readonly AppSettingsFacadeInterface $appSettingsFacade,
        private readonly UserFacadeInterface $userFacade,
        private readonly LoggerInterface $logger,
        #[Target('oauth_authorize_decision')]
        private readonly RateLimiterFactoryInterface $limiter,
    ) {
    }

    #[Route('/oauth/authorize', name: 'oauth_authorize', methods: ['GET', 'POST'])]
    public function __invoke(Request $request): Response
    {
        try {
            $this->serverConfig->assertUsable();
            $user = $this->getEligibleUser();
            if (Request::METHOD_POST === $request->getMethod()) {
                if (!$this->isSameOrigin($request)) {
                    return $this->errorPage('invalid_request', Response::HTTP_BAD_REQUEST);
                }

                return $this->handleDecision($request);
            }

            $authorization = $this->requestValidator->validate($request->query->all(), $user->id->toString());
            $requestId = $this->pendingAuthorizationStore->put($request->getSession(), $authorization);
            $form = $this->createForm(OAuthConsentFormType::class, new OAuthConsentDTO($requestId));

            $response = $this->render('@AppOAuth/consent.html.twig', [
                'form' => $form,
                'authorization' => $authorization,
                'user' => $user,
                'organization_name' => $this->appSettingsFacade->organizationName(),
                'redirect_host' => (string) parse_url($authorization->redirectUri, PHP_URL_HOST),
                'redirect_is_loopback' => $this->redirectUriValidator->isLoopbackRedirect($authorization->redirectUri),
            ]);

            return $this->pageHeaders->add($response);
        } catch (OAuthErrorException $exception) {
            return $this->handleOAuthError($request, $exception);
        } catch (OAuthServerMisconfiguredException $exception) {
            $this->logger->error('[OAUTH][CONFIG]', ['exception' => $exception->getMessage()]);

            return $this->errorPage('server_error', Response::HTTP_SERVICE_UNAVAILABLE);
        }
    }

    private function handleDecision(Request $request): Response
    {
        $user = $this->getEligibleUser();
        $limit = $this->limiter->create($user->id->toString())->consume();
        if (!$limit->isAccepted()) {
            $response = $this->errorPage('rate_limited', Response::HTTP_TOO_MANY_REQUESTS);
            $response->headers->set('Retry-After', (string) max(1, $limit->getRetryAfter()->getTimestamp() - time()));

            return $response;
        }

        $form = $this->createForm(OAuthConsentFormType::class, new OAuthConsentDTO());
        $form->handleRequest($request);
        if (!$form->isSubmitted() || !$form->isValid()) {
            return $this->errorPage('invalid_request', Response::HTTP_BAD_REQUEST);
        }

        /** @var OAuthConsentDTO $consent */
        $consent = $form->getData();
        $authorization = $this->pendingAuthorizationStore->take($request->getSession(), $consent->requestId);
        if (null === $authorization) {
            return $this->errorPage('invalid_request', Response::HTTP_BAD_REQUEST);
        }

        $this->logger->info('[OAUTH][CONSENT]', [
            'decision' => $consent->decision,
            'client_id' => $authorization->clientId,
            'user_id' => $user->id->toString(),
        ]);

        if (OAuthConsentDTO::DECISION_DENY === $consent->decision) {
            return $this->redirectWith($authorization, ['error' => 'access_denied']);
        }

        $code = $this->oauthFacade->issueAuthorizationCode(new IssueAuthorizationCodeCommand(
            userId: $user->id->toString(),
            clientId: $authorization->clientId,
            clientName: $authorization->clientName,
            redirectUri: $authorization->redirectUri,
            codeChallenge: $authorization->codeChallenge,
            scopes: $authorization->scopes,
            resource: $authorization->resource,
        ));

        return $this->redirectWith($authorization, ['code' => $code]);
    }

    private function handleOAuthError(Request $request, OAuthErrorException $exception): Response
    {
        if ($exception->redirectable && null !== $exception->redirectUri) {
            $authorization = new AuthorizationRequestDTO(
                clientId: '',
                clientName: '',
                redirectUri: $exception->redirectUri,
                codeChallenge: '',
                scopes: [],
                resource: $this->serverConfig->resource(),
                state: $exception->state,
            );

            return $this->redirectWith($authorization, [
                'error' => $exception->error,
                'error_description' => $exception->description,
            ]);
        }

        $response = $this->errorPage($exception->error, $exception->httpStatus);
        if (null !== $exception->retryAfter) {
            $response->headers->set('Retry-After', (string) $exception->retryAfter);
        }

        return $response;
    }

    /** @param array<string, string> $parameters */
    private function redirectWith(AuthorizationRequestDTO $authorization, array $parameters): RedirectResponse
    {
        $parameters['iss'] = $this->serverConfig->issuer();
        if (null !== $authorization->state) {
            $parameters['state'] = $authorization->state;
        }
        $separator = str_contains($authorization->redirectUri, '?') ? '&' : '?';

        return new RedirectResponse($authorization->redirectUri.$separator.http_build_query($parameters, '', '&', PHP_QUERY_RFC3986));
    }

    private function errorPage(string $errorCode, int $status): Response
    {
        return $this->pageHeaders->add($this->render('@AppOAuth/error.html.twig', ['error_code' => $errorCode], new Response('', $status)));
    }

    private function isSameOrigin(Request $request): bool
    {
        if ($request->headers->has('Sec-Fetch-Site')) {
            return 'same-origin' === $request->headers->get('Sec-Fetch-Site');
        }

        $origin = $request->headers->get('Origin');
        if (null === $origin || 'null' === $origin) {
            $referer = $request->headers->get('Referer');
            if (null === $referer) {
                return true;
            }
            $origin = sprintf('%s://%s', parse_url($referer, PHP_URL_SCHEME), parse_url($referer, PHP_URL_HOST).(null !== parse_url($referer, PHP_URL_PORT) ? ':'.parse_url($referer, PHP_URL_PORT) : ''));
        }

        return rtrim($origin, '/') === $request->getSchemeAndHttpHost();
    }

    private function getEligibleUser(): User
    {
        $user = $this->getUser();
        if (!$user instanceof User || !$user->isActive || $this->userFacade->hasPendingInvitation($user->id->toString())) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }
}
