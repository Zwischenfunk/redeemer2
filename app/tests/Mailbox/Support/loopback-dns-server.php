<?php

/*
 * A DNS server on 127.0.0.1 for the tests of NetDnsLookup. It never forwards a question: it answers from the zone
 * given as JSON in the first argument and says NXDOMAIN for every other name. It prints its UDP port on one line,
 * then answers until it has been idle for 10 s or the test ends the process.
 *
 * Zone keys are "TYPE name." with TYPE MX, A or AAAA. MX values are [preference, target]; A and AAAA values are
 * address literals. The key "truncate" set to true marks every answer as truncated (TC bit) and sends no records.
 */

declare(strict_types=1);

/** @var array<string, mixed> $zone */
$zone = json_decode($argv[1] ?? '{}', true, 8, JSON_THROW_ON_ERROR);
$truncate = true === ($zone['truncate'] ?? false);

$socket = stream_socket_server('udp://127.0.0.1:0', $errno, $error, STREAM_SERVER_BIND);
if (false === $socket) {
    fwrite(STDERR, "bind failed: $error\n");
    exit(1);
}
echo substr((string) strrchr((string) stream_socket_get_name($socket, false), ':'), 1), "\n";

/** Encodes a host name as DNS labels. */
$encodeName = static function (string $name): string { // labels with length prefix, then the root label
    $wire = '';
    foreach (explode('.', rtrim($name, '.')) as $label) {
        $wire .= chr(strlen($label)).$label;
    }

    return $wire."\0";
};

$types = [1 => 'A', 15 => 'MX', 28 => 'AAAA'];
while (true) {
    $read = [$socket];
    $write = null;
    $except = null;
    if (1 !== stream_select($read, $write, $except, 10)) {
        exit(0);
    }
    $query = stream_socket_recvfrom($socket, 512, 0, $peer);
    if (strlen($query) < 17) {
        continue;
    }

    $offset = 12;
    $labels = [];
    while (($length = ord($query[$offset])) > 0) {
        $labels[] = substr($query, $offset + 1, $length);
        $offset += $length + 1;
    }
    $offset += 1;
    $qtype = unpack('n', substr($query, $offset, 2))[1];
    $question = substr($query, 12, $offset + 4 - 12);
    $key = ($types[$qtype] ?? 'OTHER').' '.strtolower(implode('.', $labels)).'.';

    $answers = [];
    $values = $zone[$key] ?? null;
    foreach (is_array($values) && !$truncate ? $values : [] as $value) {
        $rdata = match ($qtype) {
            15 => pack('n', $value[0]).$encodeName($value[1]),
            default => (string) inet_pton($value),
        };
        $answers[] = "\xC0\x0C".pack('nnNn', $qtype, 1, 300, strlen($rdata)).$rdata;
    }
    $flags = 0x8180 | ($truncate ? 0x0200 : 0) | (null === $values && !$truncate ? 3 : 0);
    $reply = substr($query, 0, 2).pack('nnnnn', $flags, 1, count($answers), 0, 0).$question.implode('', $answers);
    stream_socket_sendto($socket, $reply, 0, $peer);
}
