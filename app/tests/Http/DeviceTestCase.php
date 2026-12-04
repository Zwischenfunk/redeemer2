<?php

namespace App\Tests\Http;

use Symfony\Contracts\HttpClient\ResponseInterface;

/**
 * Seed (docs/teststack.md, 02-seed.sql): node alpha 1 (owner and Tech-C testuser 3) has the main device alpha-r1 1
 * (10.12.0.1, NodeMaster, EUI-64 address ip6 2) and the v642 device alpha-v642 4 (185.194.20.1, pair ip6 4 and 5) plus
 * the node address alpha-6 (ip6 1). Node beta 2 (owner testowner2 4, Tech-C testtech 5) has beta-r1 2 and beta-6
 * (ip6 3). Node gamma 3 (owner testuser 3, Tech-C testowner2 4) has gamma-r1 3. Node delta 4 (testtech 5) is empty.
 * Free pools: main 10.12.0.4-23 (ids 101-120, first in text order 10.12.0.10 = 107), v642 185.194.20.2-21 (201-220).
 * testfriend 8 manages no node and is the foreign member.
 */
abstract class DeviceTestCase extends HttpStackTestCase
{
    /** devices, ips and ip6 with all columns, to prove that a request wrote nothing */
    private const STATE = <<<'SQL'
        SELECT (SELECT json_agg(t ORDER BY id) FROM devices t)::text
            || (SELECT json_agg(t ORDER BY id) FROM ips t)::text
            || (SELECT json_agg(t ORDER BY id) FROM ip6 t)::text
            || (SELECT json_agg(t ORDER BY id) FROM nodes t)::text
        SQL;

    /** @param array<string, int|string> $query */
    protected static function path(string $section, array $query = []): string
    {
        return '/?'.http_build_query(['section' => $section] + $query);
    }

    protected function state(): string
    {
        return (string) $this->db()->fetchOne(self::STATE);
    }

    /** @return array<string, mixed>|null a device with its IPv4 address (ip, ips_id, usage) */
    protected function device(int $id): ?array
    {
        $row = $this->db()->fetchAssociative(
            'SELECT d.*, i.id AS ips_id, i.ip, i.usage FROM devices d LEFT JOIN ips i ON i.id_devices = d.id WHERE d.id = ?',
            [$id],
        );

        return false === $row ? null : $row;
    }

    /** @return array<string, mixed>|null */
    protected function address(int $id): ?array
    {
        $row = $this->db()->fetchAssociative('SELECT * FROM ip6 WHERE id = ?', [$id]);

        return false === $row ? null : $row;
    }

    /** @return array<string, mixed>|null */
    protected function addressAt(string $ip6): ?array
    {
        $row = $this->db()->fetchAssociative('SELECT * FROM ip6 WHERE ip6 = ?', [$ip6]);

        return false === $row ? null : $row;
    }

    /** @return array<string, mixed>|null the ips row */
    protected function ip(int $id): ?array
    {
        $row = $this->db()->fetchAssociative('SELECT * FROM ips WHERE id = ?', [$id]);

        return false === $row ? null : $row;
    }

    /**
     * Opens the form, takes its CSRF token and posts the fields, as a member does.
     *
     * @param array<string, string> $fields
     */
    protected function submit(Browser $browser, string $path, string $form, array $fields): ResponseInterface
    {
        return $browser->post($path, $fields + ['_csrf_token' => $browser->tokenFrom($path, $form)]);
    }

    /**
     * Posts to $path with a valid token of the form $form taken from $tokenPath (an object the actor may change), so
     * a 403 proves the missing right and not a bad token.
     *
     * @param array<string, string> $fields
     */
    protected function submitWithTokenFrom(Browser $browser, string $tokenPath, string $form, string $path, array $fields = []): ResponseInterface
    {
        return $browser->post($path, $fields + ['_csrf_token' => $browser->tokenFrom($tokenPath, $form)]);
    }

    /**
     * The named columns of a row, in the given order.
     *
     * @param array<string, mixed>|null $row
     *
     * @return array<string, mixed>
     */
    protected static function pick(?array $row, string ...$keys): array
    {
        $picked = [];
        foreach ($keys as $key) {
            $picked[$key] = $row[$key] ?? null;
        }

        return $picked;
    }

    /** One table of the device overview. */
    protected static function table(string $html, string $name): string
    {
        return 1 === preg_match('/<table data-section="'.preg_quote($name, '/').'">.*?<\/table>/s', $html, $match) ? $match[0] : '';
    }

    /** One row of a table of the device overview, by data-device-id or data-ip6-id. */
    protected static function tableRow(string $html, string $table, string $key, int $id): string
    {
        return 1 === preg_match('/<tr data-'.$key.'-id="'.$id.'"[^>]*>.*?<\/tr>/s', self::table($html, $table), $match) ? $match[0] : '';
    }
}
