<?php

namespace App\Web;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Twig\Environment;

/**
 * Request checks and page rendering that all member pages (`MemberPages`, `NodePages`, `DevicePages`) share.
 * Keep the CSRF check in this one place, so that each page checks a write in the same way.
 */
final readonly class HtmlPages
{
    public function __construct(
        private Environment $twig,
        private CsrfTokenManagerInterface $csrf,
    ) {
    }

    /**
     * Renders a Twig template as a page. The page shows member data, so no shared cache may keep it.
     *
     * @param array<string, mixed> $parameters
     */
    public function render(string $template, array $parameters, int $status = Response::HTTP_OK): Response
    {
        return new Response($this->twig->render($template, $parameters), $status, ['Cache-Control' => 'private, no-store']);
    }

    /**
     * Stops a write that has no valid CSRF token for the form `$id` in the POST field `_csrf_token`.
     *
     * @throws AccessDeniedHttpException 403 when the token is missing or invalid
     */
    public function assertToken(Request $request, string $id): void
    {
        $token = $request->request->all()['_csrf_token'] ?? null;
        if (!is_string($token) || !$this->csrf->isTokenValid(new CsrfToken($id, $token))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }
    }

    /**
     * @param list<string> $allowed the HTTP methods that the page accepts
     *
     * @throws MethodNotAllowedHttpException 405 with an `Allow` header for all other methods
     */
    public function assertMethod(Request $request, array $allowed): void
    {
        if (!in_array($request->getMethod(), $allowed, true)) {
            throw new MethodNotAllowedHttpException($allowed);
        }
    }
}
