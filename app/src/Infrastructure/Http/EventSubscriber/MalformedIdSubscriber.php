<?php

declare(strict_types=1);

namespace App\Infrastructure\Http\EventSubscriber;

use App\Shared\Exception\MalformedIdException;
use EasyCorp\Bundle\EasyAdminBundle\Config\Option\EA;
use Ramsey\Uuid\Uuid;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ControllerArgumentsEvent;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Environment;

class MalformedIdSubscriber implements EventSubscriberInterface
{
    private const array ID_PARAMETERS = ['entityId', 'id', 'userId'];

    public function __construct(
        private readonly Environment $twig,
        private readonly TranslatorInterface $translator,
    ) {
    }

    public static function getSubscribedEvents(): array
    {
        return [
            KernelEvents::REQUEST => ['onKernelRequest', 2],
            KernelEvents::CONTROLLER_ARGUMENTS => ['onKernelControllerArguments', -10001],
            KernelEvents::EXCEPTION => ['onKernelException', 10],
        ];
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        $request = $event->getRequest();

        if (!$request->attributes->getBoolean(EA::ROUTE_CREATED_BY_EASYADMIN)) {
            return;
        }

        $this->rejectMalformedIds($request);
    }

    public function onKernelControllerArguments(ControllerArgumentsEvent $event): void
    {
        $this->rejectMalformedIds($event->getRequest());
    }

    public function onKernelException(ExceptionEvent $event): void
    {
        if (!$event->getThrowable() instanceof MalformedIdException) {
            return;
        }

        $event->setResponse($this->createResponse($event->getRequest()));
    }

    private function rejectMalformedIds(Request $request): void
    {
        foreach (self::ID_PARAMETERS as $name) {
            $value = $request->attributes->get($name);

            if (is_string($value) && !Uuid::isValid($value)) {
                throw new MalformedIdException();
            }
        }
    }

    private function createResponse(Request $request): Response
    {
        if (str_starts_with($request->getPathInfo(), '/api/') || 'json' === $request->getPreferredFormat()) {
            return new JsonResponse(
                ['success' => false, 'message' => $this->translator->trans('error.malformed_id.description')],
                Response::HTTP_BAD_REQUEST,
            );
        }

        return new Response($this->twig->render('error/malformed_id.html.twig'), Response::HTTP_BAD_REQUEST);
    }
}
