<?php

namespace App\Controller;

use App\Mailbox\MailboxChecker;
use App\Mailbox\MailboxStatus;
use App\Mailbox\SessionShortTermState;
use App\Security\MemberIdentity;
use Psr\Clock\ClockInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * JSON endpoint of the mailbox status (PAR-MAIL-01). It only translates the request into a call of `MailboxChecker`.
 * Every logged-in member may ask about any address, as in the legacy script. The short-term memory is the member's own session.
 */
final class MailboxController extends AbstractController
{
    #[Route('/mailbox-status', name: 'app_mailbox_status', methods: ['POST'])]
    public function status(Request $request, MailboxChecker $checker, ClockInterface $clock): JsonResponse
    {
        if (!$this->getUser() instanceof MemberIdentity) {
            return $this->reply(['error' => 'login required'], Response::HTTP_UNAUTHORIZED);
        }
        $form = $request->request->all();
        $token = $form['_csrf_token'] ?? null;
        if (!is_string($token) || !$this->isCsrfTokenValid('mailbox_status', $token)) {
            return $this->reply(['error' => 'invalid csrf token'], Response::HTTP_FORBIDDEN);
        }
        $address = $form['m'] ?? null;
        if (!is_string($address) || '' === $address) {
            return $this->reply(['error' => 'missing address'], Response::HTTP_BAD_REQUEST);
        }
        $id = $form['i'] ?? '';

        $status = $checker->check($address, is_string($id) ? $id : '', false, new SessionShortTermState($request->getSession(), $clock));

        return $this->reply($status->toArray());
    }

    /** @param array<string, mixed> $body */
    private function reply(array $body, int $status = Response::HTTP_OK): JsonResponse
    {
        return new JsonResponse($body, $status, ['Cache-Control' => 'private, no-store', MailboxStatus::CONTRACT_HEADER => MailboxStatus::CONTRACT_VERSION]);
    }
}
