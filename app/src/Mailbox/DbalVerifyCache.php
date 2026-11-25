<?php

namespace App\Mailbox;

use Doctrine\DBAL\Connection;

/**
 * The cache in the table `verify` (unchanged from the legacy application): key `md5(address)`, columns for the
 * time of the check, the reply code, the catch-all reply code and the reply line.
 *
 * The age is computed by the database, from its own clock, so that no time zone conversion can skew it.
 */
final readonly class DbalVerifyCache implements VerifyCache
{
    public function __construct(private Connection $db)
    {
    }

    public function find(string $address): ?CachedVerdict
    {
        $row = $this->db->fetchAssociative(
            "SELECT code, ca, text, to_char(last_checked, 'dd.mm.yyyy') AS checked_on,
                    extract(epoch FROM (date_trunc('seconds', now()) - last_checked)) AS age
               FROM verify
              WHERE hash = ? AND last_checked IS NOT NULL AND code IS NOT NULL",
            [md5($address)],
        );
        if (false === $row) {
            return null;
        }

        return new CachedVerdict(
            str_pad((string) $row['code'], 3, '0', STR_PAD_LEFT),
            (string) ($row['ca'] ?? 0),
            (string) ($row['text'] ?? ''),
            (string) $row['checked_on'],
            (int) $row['age'],
        );
    }

    public function store(string $address, string $code, string $catchAll, string $text): void
    {
        $this->db->executeStatement(
            "INSERT INTO verify (hash, last_checked, code, ca, text) VALUES (?, date_trunc('seconds', now()), ?, ?, ?)
             ON CONFLICT (hash) DO UPDATE SET last_checked = EXCLUDED.last_checked, code = EXCLUDED.code, ca = EXCLUDED.ca, text = EXCLUDED.text",
            [md5($address), (int) $code, (int) $catchAll, $text],
        );
    }
}
