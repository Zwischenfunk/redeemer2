<?php

namespace App\Device;

use App\Node\NodeRules;
use App\Node\Rejected;
use Doctrine\DBAL\Exception as DatabaseException;
use Doctrine\DBAL\Exception\DriverException;

/**
 * The input rules of the legacy device, IPv6 and v642 forms (index.php, js/main.js, Misc.php), enforced on the server.
 * The rules also map the known errors of the database routines to messages for the member.
 */
final class DeviceRules
{
    /** Legacy client check (js/main.js); colons or hyphens. */
    private const MAC = '/^([0-9a-f]{2}[:-]?){5}[0-9a-f]{2}$/i';
    /** Length of the varchar(255) text columns antenna, hardware and ssid. */
    private const TEXT_LENGTH = 255;
    /** Prefixes that checkIp6Range (Misc.php) accepts in mode 0, the only mode that legacy calls. */
    private const RANGES = ['2a02:61:0:ff:', '2a02:61:0:ee:0:', '2a02:61:0:ee:1:'];

    /**
     * Name, antenna, hardware, ssid, MAC and the smokeping flag of a device or an IPv6 address.
     * Empty optional text becomes NULL, as the legacy escape did.
     *
     * @param array<string, mixed> $input
     *
     * @return array{name: string, antenna: string|null, hardware: string|null, ssid: string|null, mac: string|null, smokeping: bool}
     *
     * @throws Rejected
     */
    public static function device(array $input): array
    {
        $errors = [];
        $values = ['name' => self::text($input, 'name') ?? '', 'smokeping' => NodeRules::checked($input['smokeping'] ?? null)];
        $nameError = self::nameError($values['name']);
        if (null !== $nameError) {
            $errors['name'] = $nameError;
        }
        foreach (['antenna', 'hardware', 'ssid'] as $field) {
            $values[$field] = self::text($input, $field);
            if (mb_strlen($values[$field] ?? '') > self::TEXT_LENGTH) {
                $errors[$field] = sprintf('Höchstens %d Zeichen.', self::TEXT_LENGTH);
            }
        }
        $values['mac'] = self::text($input, 'mac');
        if (null !== $values['mac']) {
            if (1 === preg_match(self::MAC, $values['mac'])) {
                $values['mac'] = implode(':', str_split(strtolower(str_replace([':', '-'], '', $values['mac'])), 2));
            } else {
                $errors['mac'] = 'MAC-Adresse im Format aa:bb:cc:dd:ee:ff oder aa-bb-cc-dd-ee-ff.';
            }
        }

        return [] === $errors ? $values : throw Rejected::fields($errors);
    }

    /** The error text for a device name that NodeRules::NAME does not allow, else NULL. */
    public static function nameError(string $name): ?string
    {
        return 1 === preg_match(NodeRules::NAME, $name) ? null : 'Name: 1 bis 25 Zeichen aus a-z, 0-9 und Bindestrich, nicht am Anfang oder Ende.';
    }

    /**
     * The trimmed text of a field, or NULL if it is empty or not text.
     *
     * @param array<string, mixed> $input
     */
    public static function text(array $input, string $field): ?string
    {
        $value = is_string($input[$field] ?? null) ? trim($input[$field]) : '';

        return '' === $value ? null : $value;
    }

    /**
     * A positive id from a form field or a query parameter, else NULL.
     *
     * @param array<string, mixed> $input
     */
    public static function id(array $input, string $field): ?int
    {
        $raw = $input[$field] ?? null;
        $id = is_string($raw) || is_int($raw) ? filter_var($raw, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) : false;

        return false === $id ? null : $id;
    }

    /**
     * The address in the short form of PHP and PostgreSQL abbrev(), if it is a valid IPv6 address.
     */
    public static function ip6(string $address): ?string
    {
        $binary = false === filter_var($address, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) ? false : inet_pton($address);
        $text = false === $binary ? false : inet_ntop($binary);

        return false === $text ? null : strtolower($text);
    }

    /**
     * checkIp6Range($ip6, 0, $nodeId) of the legacy code: EUI-64, the v642 ranges or the user block of the node.
     *
     * @return string|null the legacy error text, or NULL if the address is allowed
     */
    public static function rangeError(string $address, int $nodeId): ?string
    {
        foreach ([...self::RANGES, sprintf('2a02:61:%x:', $nodeId)] as $prefix) {
            if (str_starts_with($address, $prefix)) {
                return null;
            }
        }

        return sprintf('IPv6-Adresse (%s | %d) nicht erlaubt', $address, $nodeId);
    }

    /**
     * The target node of a move: a real node other than the source.
     *
     * @param array<string, mixed> $input
     *
     * @throws Rejected
     */
    public static function target(array $input, int $sourceId): int
    {
        $targetId = self::id($input, 'id_nodes');
        if (null === $targetId) {
            throw Rejected::fields(['id_nodes' => 'Bitte einen Node wählen.']);
        }

        return $targetId === $sourceId ? throw Rejected::fields(['id_nodes' => 'Der Eintrag ist schon auf diesem Node. Bitte einen anderen Node wählen.']) : $targetId;
    }

    /** A boolean argument as PostgreSQL text; an untyped PHP false binds as an empty string. */
    public static function flag(bool $value): string
    {
        return $value ? 't' : 'f';
    }

    /** A user block address of a node stays on its node; only addresses from 2a02:61:0: may move (legacy list). */
    public static function movable(string $address): bool
    {
        return 1 === preg_match('/^2a02:61:0:/i', $address);
    }

    /**
     * The message for a known error of a routine or a constraint, or NULL for any other database error.
     */
    public static function rejection(DatabaseException $exception): ?Rejected
    {
        $message = $exception->getMessage();
        foreach (['devices_unique1' => 'name', 'devices_unique_ci' => 'name', 'devices_unique2' => 'mac', 'ip6_unique6' => 'ip6'] as $constraint => $field) {
            if (str_contains($message, '"'.$constraint.'"')) {
                return Rejected::fields([$field => match ($field) {
                    'name' => 'Diesen Namen hat schon ein Device dieses Nodes.',
                    'mac' => 'Diese MAC-Adresse ist schon eingetragen.',
                    default => 'Diese IPv6-Adresse ist schon eingetragen.',
                }]);
            }
        }
        if ($exception instanceof DriverException && 'P0001' === $exception->getSQLState()) {
            if (str_contains($message, 'no free IPs')) {
                return new Rejected('Keine freie IPv4-Adresse im Pool.');
            }
            if (str_contains($message, 'requested IP not available')) {
                return new Rejected('Die gewählte IP ist nicht mehr frei.');
            }
        }

        return null;
    }
}
