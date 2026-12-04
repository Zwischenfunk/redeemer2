<?php

namespace App\Mailbox;

use Psr\Clock\ClockInterface;
use Symfony\Component\HttpFoundation\Session\SessionInterface;

/**
 * The short-term memory of one browser session, kept in the Symfony session. Create one object per request.
 *
 * Only plain arrays go into the session, never objects. Expired entries are removed whenever an entry is written.
 * The number of entries is capped as well, so a member cannot grow the session file by probing many different addresses.
 */
final class SessionShortTermState implements ShortTermState
{
    /** Name of the session attribute that holds both lists. */
    public const ATTRIBUTE = 'mailbox_status';

    /** Most entries per list. When there are more, the entries that expire first are dropped. */
    public const MAX_ENTRIES = 200;

    public function __construct(
        private readonly SessionInterface $session,
        private readonly ClockInterface $clock,
    ) {
    }

    public function greylistUntil(string $address): ?int
    {
        return $this->read()['waits'][$address] ?? null;
    }

    public function holdGreylist(string $address, int $until): void
    {
        $state = $this->pruned();
        $state['waits'][$address] = $until;
        arsort($state['waits']); // the wait that ends last comes first
        $state['waits'] = array_slice($state['waits'], 0, self::MAX_ENTRIES, true);
        $this->session->set(self::ATTRIBUTE, $state);
    }

    public function result(string $address): ?ShortTermResult
    {
        $row = $this->read()['results'][$address] ?? null;

        return null === $row ? null : new ShortTermResult($row['until'], new Verdict($row['code'], $row['line'], $row['catchAll']));
    }

    public function remember(string $address, ShortTermResult $result): void
    {
        $state = $this->pruned();
        $state['results'][$address] = ['until' => $result->until, 'code' => $result->verdict->code, 'line' => $result->verdict->text, 'catchAll' => $result->verdict->catchAll];
        uasort($state['results'], static fn (array $a, array $b): int => $b['until'] <=> $a['until']); // the answer that stays valid longest comes first
        $state['results'] = array_slice($state['results'], 0, self::MAX_ENTRIES, true);
        $this->session->set(self::ATTRIBUTE, $state);
    }

    /** Closes the session. A later `remember()` or `holdGreylist()` opens it again and reads what other requests wrote in the meantime. */
    public function save(): void
    {
        $this->session->save();
    }

    /** @return array{waits: array<string, int>, results: array<string, array{until: int, code: string, line: string, catchAll: string}>} */
    private function read(): array
    {
        /** @var array{waits?: array<string, int>, results?: array<string, array{until: int, code: string, line: string, catchAll: string}>}|null $state */
        $state = $this->session->get(self::ATTRIBUTE);

        return ['waits' => $state['waits'] ?? [], 'results' => $state['results'] ?? []];
    }

    /** @return array{waits: array<string, int>, results: array<string, array{until: int, code: string, line: string, catchAll: string}>} */
    private function pruned(): array
    {
        $now = $this->clock->now()->getTimestamp();
        $state = $this->read();

        return [
            'waits' => array_filter($state['waits'], static fn (int $until): bool => $until > $now), // a wait that is still running
            'results' => array_filter($state['results'], static fn (array $row): bool => $row['until'] > $now), // an answer that is still valid
        ];
    }
}
