<?php

namespace App\Web;

use App\Device\Address;
use App\Device\Addresses;
use App\Device\Device;
use App\Device\DeviceAccess;
use App\Device\DeviceQueries;
use App\Device\DeviceRules;
use App\Device\Devices;
use App\Member\Actor;
use App\Member\Denied;
use App\Member\NotFound;
use App\Node\Node;
use App\Node\NodeAccess;
use App\Node\NodeRules;
use App\Node\Rejected;
use App\Security\MemberIdentity;
use Doctrine\DBAL\Exception as DatabaseException;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use Symfony\Component\Security\Csrf\CsrfToken;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Twig\Environment;

/**
 * `?section=devices`, `?section=ip6` and `?section=v642` for logged-in members: the devices and IPv6 addresses of a
 * node the member manages (owner or Tech-C). GET only reads; delete shows a confirmation form on GET. Every write is a
 * POST with a CSRF token. Input errors give 422 with the form, failed preconditions 409, missing rights 403.
 */
final readonly class DevicePages
{
    private const TEXT_FIELDS = ['name', 'antenna', 'hardware', 'ssid', 'mac', 'ip6', 'ids', 'id_ips'];

    public function __construct(
        private Environment $twig,
        private CsrfTokenManagerInterface $csrf,
        private LoggerInterface $logger,
        private NodeAccess $nodes,
        private DeviceAccess $access,
        private DeviceQueries $queries,
        private Devices $devices,
        private Addresses $addresses,
    ) {
    }

    public function handle(Request $request, MemberIdentity $identity, string $section): Response
    {
        $actor = Actor::from($identity);
        $action = (string) $request->query->get('action', '');

        try {
            return match ([$section, $action]) {
                ['devices', ''], ['ip6', ''], ['v642', ''] => $this->overview($request, $actor),
                ['devices', 'insert'], ['devices', 'update'] => $this->deviceForm($request, $actor, $action),
                ['ip6', 'insert'], ['ip6', 'update'] => $this->addressForm($request, $actor, $action),
                ['v642', 'insert'], ['v642', 'update'] => $this->v642Form($request, $actor, $action),
                ['devices', 'delete'], ['ip6', 'delete'], ['v642', 'delete'] => $this->delete($request, $actor, $section),
                ['devices', 'move'], ['devices', 'move6'] => $this->move($request, $actor, 'move' === $action ? 'device' : 'ip6'),
                default => throw new NotFoundHttpException(),
            };
        } catch (Denied) {
            throw new AccessDeniedHttpException();
        } catch (NotFound) {
            throw new NotFoundHttpException();
        } catch (Rejected $rejected) {
            return $this->result(null, 'rejected', [$rejected->getMessage()], Response::HTTP_CONFLICT);
        } catch (DatabaseException $exception) {
            $this->logger->error('Device database failure: {message}', ['message' => $exception->getMessage()]);

            return $this->result(null, 'failed', ['Die Datenbank hat die Anfrage nicht ausgeführt. Es wurde nichts geändert.'], Response::HTTP_BAD_GATEWAY);
        }
    }

    private function overview(Request $request, Actor $actor): Response
    {
        $this->assertMethod($request, ['GET', 'HEAD']);
        $node = $this->nodes->managed($actor, $this->id($request, 'id_nodes'));

        return $this->page('device/list.html.twig', [
            'node' => $node,
            'devices' => $this->queries->devices($node->id),
            'addresses' => $this->queries->addresses($node->id),
            'movable' => count($this->queries->managedNodes($actor->effectiveId)) > 1,
            'may_add_v642' => $this->devices->mayAddV642($actor, $node->id),
        ]);
    }

    private function deviceForm(Request $request, Actor $actor, string $action): Response
    {
        [$device, $node] = 'insert' === $action
            ? [null, $this->nodes->managed($actor, $this->id($request, 'id_nodes'))]
            : $this->access->device($actor, $this->id($request, 'id'), false);
        // Renders the form with the given values and the errors of a rejected post.
        $render = fn (array $values, ?Rejected $rejected = null): Response => $this->form('device', $node, $device, $values, $rejected);
        if (!$request->isMethod('POST')) {
            $this->assertMethod($request, ['GET', 'HEAD']);

            return $render(null === $device ? ['smokeping' => true] : self::deviceValues($device));
        }

        $this->assertToken($request, 'device_'.$action);
        $post = $request->request->all();
        try {
            null === $device ? $this->devices->create($actor, $node->id, $post) : $this->devices->update($actor, $device->id, $post);
        } catch (Rejected $rejected) {
            return [] === $rejected->errors ? throw $rejected : $render(self::submitted($post), $rejected);
        }

        return $this->result($node, 'done', [sprintf(null === $device ? 'Das Device "%s" wurde angelegt.' : 'Das Device "%s" wurde geändert.', self::submitted($post)['name'])]);
    }

    private function addressForm(Request $request, Actor $actor, string $action): Response
    {
        [$address, $node] = 'insert' === $action
            ? [null, $this->nodes->managed($actor, $this->id($request, 'id_nodes'))]
            : $this->addresses->editable($actor, $this->id($request, 'id'));
        // Renders the form with the given values and the errors of a rejected post.
        $render = fn (array $values, ?Rejected $rejected = null): Response => $this->form('ip6', $node, $address, $values, $rejected, [
            'devices' => $this->queries->mainDevices($node->id) + (null === $address?->deviceId ? [] : [$address->deviceId => (string) $address->name]),
        ]);
        if (!$request->isMethod('POST')) {
            $this->assertMethod($request, ['GET', 'HEAD']);

            return $render(null === $address
                ? ['smokeping' => true, 'dns_forward' => true, 'dns_reverse' => true, 'ids' => '']
                : self::addressValues($address));
        }

        $this->assertToken($request, 'ip6_'.$action);
        $post = $request->request->all();
        try {
            null === $address ? $this->addresses->create($actor, $node->id, $post) : $this->addresses->update($actor, $address->id, $post);
        } catch (Rejected $rejected) {
            return [] === $rejected->errors ? throw $rejected : $render(self::submitted($post), $rejected);
        }

        return $this->result($node, 'done', [null === $address ? 'Die IPv6-Adresse wurde angelegt.' : sprintf('Die IPv6-Adresse %s wurde geändert.', $address->ip6)]);
    }

    private function v642Form(Request $request, Actor $actor, string $action): Response
    {
        [$device, $node] = 'insert' === $action
            ? [null, $this->nodes->managed($actor, $this->id($request, 'id_nodes'))]
            : $this->access->device($actor, $this->id($request, 'id'), true);
        if (null === $device && !$this->devices->mayAddV642($actor, $node->id)) {
            throw new Rejected('Dieser Node hat bereits die maximale Anzahl an v642-Adresse angelegt.');
        }
        // Renders the form with the given values and the errors of a rejected post.
        $render = fn (array $values, ?Rejected $rejected = null): Response => $this->form('v642', $node, $device, $values, $rejected, [
            'current' => null === $device?->ipsId ? [] : [$device->ipsId => (string) $device->ip],
            'free' => $this->queries->freeV642(),
        ]);
        if (!$request->isMethod('POST')) {
            $this->assertMethod($request, ['GET', 'HEAD']);

            return $render(null === $device
                ? ['smokeping' => true, 'dns_forward' => true, 'dns_reverse' => true, 'id_ips' => '']
                : ['id_ips' => (string) $device->ipsId] + self::deviceValues($device) + $this->queries->v642Flags($device->id));
        }

        $this->assertToken($request, 'v642_'.$action);
        $post = $request->request->all();
        try {
            if (null === $device) {
                $this->devices->createV642($actor, $node->id, $post);
                $message = 'Das v642-Device "%s" wurde angelegt.';
            } else {
                $newId = $this->devices->updateV642($actor, $device->id, $post);
                $message = $newId === $device->id ? 'Das v642-Device "%s" wurde geändert.' : 'Das v642-Device "%s" hat eine neue IPv4-Adresse und wurde dafür neu angelegt.';
            }
        } catch (Rejected $rejected) {
            return [] === $rejected->errors ? throw $rejected : $render(self::submitted($post), $rejected);
        }

        return $this->result($node, 'done', [sprintf($message, self::submitted($post)['name'])]);
    }

    private function delete(Request $request, Actor $actor, string $section): Response
    {
        $id = $this->id($request, 'id');
        [$subject, $node] = 'ip6' === $section ? $this->addresses->editable($actor, $id) : $this->access->device($actor, $id, 'v642' === $section);
        if (!$request->isMethod('POST')) {
            $this->assertMethod($request, ['GET', 'HEAD']);

            return $this->page('device/confirm.html.twig', ['section' => $section, 'subject' => $subject, 'node' => $node]);
        }

        $this->assertToken($request, ['devices' => 'device', 'ip6' => 'ip6', 'v642' => 'v642'][$section].'_delete');
        $deleted = match ($section) {
            'devices' => $this->devices->delete($actor, $id),
            'v642' => $this->devices->deleteV642($actor, $id),
            default => $this->addresses->delete($actor, $id),
        };

        return $this->result($node, 'done', [$deleted instanceof Address
            ? sprintf('Die IPv6-Adresse %s wurde gelöscht.', $deleted->ip6)
            : sprintf('Das Device "%s" wurde gelöscht.', $deleted->name)]);
    }

    private function move(Request $request, Actor $actor, string $kind): Response
    {
        $id = $this->id($request, 'id');
        [$subject, $node] = 'device' === $kind ? $this->access->device($actor, $id, false) : $this->addresses->editable($actor, $id);
        if ($subject instanceof Address && !DeviceRules::movable($subject->ip6)) {
            throw new Rejected('Adressen aus dem Userblock eines Nodes bleiben auf diesem Node.');
        }
        // Renders the move form with the chosen target and the errors.
        $render = fn (?string $target, ?Rejected $rejected = null): Response => $this->page('device/move.html.twig', [
            'kind' => $kind, 'subject' => $subject, 'node' => $node, 'targets' => $this->queries->managedNodes($actor->effectiveId),
            'target' => $target ?? (string) $node->id, 'errors' => $rejected->errors ?? [], 'message' => $rejected?->getMessage(),
        ], null === $rejected ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY);
        if (!$request->isMethod('POST')) {
            $this->assertMethod($request, ['GET', 'HEAD']);

            return $render(null);
        }

        $this->assertToken($request, $kind.'_move');
        $post = $request->request->all();
        try {
            [, $target] = 'device' === $kind ? $this->devices->move($actor, $id, $post) : $this->addresses->move($actor, $id, $post);
        } catch (Rejected $rejected) {
            return [] === $rejected->errors ? throw $rejected : $render(DeviceRules::text($post, 'id_nodes'), $rejected);
        }

        return $this->result($node, 'done', [sprintf(
            $subject instanceof Device ? 'Das Device "%s" ist jetzt auf dem Node "%s".' : 'Die IPv6-Adresse %s ist jetzt auf dem Node "%s".',
            $subject instanceof Device ? $subject->name : $subject->ip6,
            $target->name,
        )]);
    }

    /**
     * @param array<string, mixed> $values the form values
     * @param array<string, mixed> $extra  more parameters of the template
     */
    private function form(string $kind, Node $node, Device|Address|null $subject, array $values, ?Rejected $rejected, array $extra = []): Response
    {
        return $this->page('device/form.html.twig', [
            'kind' => $kind, 'node' => $node, 'subject' => $subject, 'values' => $values,
            'errors' => $rejected->errors ?? [], 'message' => $rejected?->getMessage(),
        ] + $extra, null === $rejected ? Response::HTTP_OK : Response::HTTP_UNPROCESSABLE_ENTITY);
    }

    /** @param list<string> $messages */
    private function result(?Node $node, string $status, array $messages, int $code = Response::HTTP_OK): Response
    {
        return $this->page('device/result.html.twig', ['node' => $node, 'status' => $status, 'messages' => $messages], $code);
    }

    /** @param array<string, mixed> $parameters */
    private function page(string $template, array $parameters, int $status = Response::HTTP_OK): Response
    {
        return new Response($this->twig->render($template, $parameters), $status, ['Cache-Control' => 'private, no-store']);
    }

    /** @return array<string, string|bool> */
    private static function deviceValues(Device $device): array
    {
        return [
            'name' => $device->name, 'antenna' => (string) $device->antenna, 'hardware' => (string) $device->hardware, 'ssid' => (string) $device->ssid,
            'mac' => (string) $device->mac, 'smokeping' => $device->smokeping, 'nodemaster' => $device->nodemaster,
        ];
    }

    /** @return array<string, string|bool> */
    private static function addressValues(Address $address): array
    {
        return [
            'ids' => $address->assignment(), 'name' => (string) $address->name, 'ip6' => $address->ip6, 'mac' => (string) $address->mac,
            'antenna' => (string) $address->antenna, 'hardware' => (string) $address->hardware, 'ssid' => (string) $address->ssid,
            'smokeping' => $address->smokeping, 'dns_forward' => $address->dnsForward, 'dns_reverse' => $address->dnsReverse, 'nodemaster' => $address->nodemaster,
        ];
    }

    /**
     * @param array<string, mixed> $post
     *
     * @return array<string, string|bool> the form values to show again
     */
    private static function submitted(array $post): array
    {
        $values = [];
        foreach (self::TEXT_FIELDS as $field) {
            $values[$field] = is_string($post[$field] ?? null) ? trim($post[$field]) : '';
        }
        foreach (['smokeping', 'dns_forward', 'dns_reverse', 'nodemaster'] as $field) {
            $values[$field] = NodeRules::checked($post[$field] ?? null);
        }

        return $values;
    }

    /** A positive id from the query; a node id below 1 is a proposal row or no node. */
    private function id(Request $request, string $parameter): int
    {
        return DeviceRules::id($request->query->all(), $parameter) ?? throw new NotFoundHttpException();
    }

    private function assertToken(Request $request, string $id): void
    {
        $token = $request->request->all()['_csrf_token'] ?? null;
        if (!is_string($token) || !$this->csrf->isTokenValid(new CsrfToken($id, $token))) {
            throw new AccessDeniedHttpException('Invalid CSRF token.');
        }
    }

    /** @param list<string> $allowed */
    private function assertMethod(Request $request, array $allowed): void
    {
        if (!in_array($request->getMethod(), $allowed, true)) {
            throw new MethodNotAllowedHttpException($allowed);
        }
    }
}
