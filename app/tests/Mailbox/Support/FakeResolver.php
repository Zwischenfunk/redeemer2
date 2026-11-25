<?php

namespace App\Tests\Mailbox\Support;

use App\Mailbox\MailRoutes;
use App\Mailbox\MxResolver;

/** Answers every domain with the routes it was built with and remembers what was asked. */
final class FakeResolver implements MxResolver
{
    /** @var list<string> */
    public array $requested = [];

    public function __construct(private readonly MailRoutes $routes)
    {
    }

    public function resolve(string $domain): MailRoutes
    {
        $this->requested[] = $domain;

        return $this->routes;
    }
}
