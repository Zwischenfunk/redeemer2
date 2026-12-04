<?php

namespace App\Tests\Mailbox;

use App\Mailbox\DnsMxResolver;
use App\Mailbox\MailHost;
use App\Mailbox\MailRoutes;
use App\Mailbox\Nanoseconds;
use App\Mailbox\PublicNetworkGuard;
use App\Tests\Mailbox\Support\FakeDns;
use App\Tests\Mailbox\Support\StepClock;
use PHPUnit\Framework\TestCase;

/**
 * PAR-MAIL-04: from a domain to the public addresses of its mail hosts. DNS answers come from an in-memory zone.
 * Host names are documentation names (RFC 2606). The addresses are real public ones, because the guard refuses the
 * documentation ranges; they are only data, nothing in these tests connects to them.
 */
final class DnsMxResolverTest extends TestCase
{
    /**
     * @param array<string, list<array<string, mixed>>> $zone
     * @param-out FakeDns $dns
     */
    private function resolve(array $zone, ?FakeDns &$dns = null, string $domain = 'example.net'): MailRoutes
    {
        $clock = new StepClock();
        $dns = new FakeDns($zone);

        return (new DnsMxResolver(new PublicNetworkGuard(), $dns(...), $clock->now(...)))->resolve($domain, $clock->now() + Nanoseconds::fromSeconds(15.0));
    }

    /**
     * @param array<string, list<array<string, mixed>>> $zone
     * @param-out FakeDns $dns
     */
    private function resolveSlowly(array $zone, float $costSeconds, float $budgetSeconds, ?FakeDns &$dns = null): MailRoutes
    {
        $clock = new StepClock();
        $dns = new FakeDns($zone, $clock, $costSeconds);

        return (new DnsMxResolver(new PublicNetworkGuard(), $dns(...), $clock->now(...)))->resolve('example.net', $clock->now() + Nanoseconds::fromSeconds($budgetSeconds));
    }

    /** @return list<MailHost> */
    private static function hostsOf(MailRoutes $routes): array
    {
        self::assertFalse($routes->failed(), $routes->failureText);

        return $routes->hosts;
    }

    public function testHostsComeInOrderOfPreference(): void
    {
        $routes = $this->resolve([
            'MX example.net.' => [FakeDns::mx(20, 'mx2.example.net.'), FakeDns::mx(10, 'MX1.example.net.')],
            'ADDR mx1.example.net.' => [FakeDns::a('8.8.8.10')],
            'ADDR mx2.example.net.' => [FakeDns::a('8.8.8.20')],
        ]);

        self::assertEquals([new MailHost('mx1.example.net', ['8.8.8.10']), new MailHost('mx2.example.net', ['8.8.8.20'])], self::hostsOf($routes));
    }

    public function testIpv4ComesBeforeIpv6AndAtMostTwoAddressesPerHostAreKept(): void
    {
        $routes = $this->resolve([
            'MX example.net.' => [FakeDns::mx(10, 'mx1.example.net'), FakeDns::mx(20, 'mx2.example.net')],
            'ADDR mx1.example.net.' => [FakeDns::aaaa('2001:4860:4860::8888'), FakeDns::a('8.8.8.1'), FakeDns::a('8.8.8.2'), FakeDns::a('8.8.8.3')],
            'ADDR mx2.example.net.' => [FakeDns::aaaa('2606:4700:4700::1111'), FakeDns::aaaa('2620:fe::fe'), FakeDns::a('8.8.8.4')],
        ]);

        self::assertEquals(
            [new MailHost('mx1.example.net', ['8.8.8.1', '8.8.8.2']), new MailHost('mx2.example.net', ['8.8.8.4', '2606:4700:4700::1111'])],
            self::hostsOf($routes),
        );
    }

    public function testAtMostFiveHostsAreLookedUp(): void
    {
        $zone = ['MX example.net.' => []];
        for ($i = 1; $i <= 8; ++$i) {
            $zone['MX example.net.'][] = FakeDns::mx($i, "mx$i.example.net");
            $zone["ADDR mx$i.example.net."] = [FakeDns::a("8.8.8.$i")];
        }

        $routes = $this->resolve($zone, $dns);

        self::assertCount(5, self::hostsOf($routes));
        self::assertCount(6, $dns->queries, 'One MX lookup and five address lookups.');
    }

    public function testNonPublicAddressesAreDroppedBeforeTheProbeSeesThem(): void
    {
        $routes = $this->resolve([
            'MX example.net.' => [FakeDns::mx(10, 'mx1.example.net'), FakeDns::mx(20, 'mx2.example.net')],
            'ADDR mx1.example.net.' => [FakeDns::a('127.0.0.1'), FakeDns::a('10.0.0.5'), FakeDns::aaaa('::1'), FakeDns::a('93.184.216.34')],
            'ADDR mx2.example.net.' => [FakeDns::a('169.254.169.254'), FakeDns::aaaa('fd00::1')],
        ]);

        self::assertEquals([new MailHost('mx1.example.net', ['93.184.216.34'])], self::hostsOf($routes));
    }

    public function testOnlyNonPublicAddressesAreRefusedWith996(): void
    {
        $routes = $this->resolve([
            'MX example.net.' => [FakeDns::mx(10, 'mx1.example.net')],
            'ADDR mx1.example.net.' => [FakeDns::a('127.0.0.1')],
        ]);

        self::assertSame('996', $routes->failureCode);
        self::assertStringContainsString('non-public', $routes->failureText);
        self::assertSame([], $routes->hosts);
    }

    public function testMailHostsThatDoNotResolveAreRefusedWith996(): void
    {
        $routes = $this->resolve(['MX example.net.' => [FakeDns::mx(10, 'mx1.example.net')]]);

        self::assertSame('996', $routes->failureCode);
        self::assertStringContainsString('could not be resolved', $routes->failureText);
    }

    public function testNullMxMeansTheDomainTakesNoMail(): void
    {
        foreach (['.', ''] as $target) {
            $routes = $this->resolve(['MX example.net.' => [FakeDns::mx(0, $target)]], $dns);

            self::assertSame('994', $routes->failureCode, "target '$target'");
            self::assertStringContainsString('null MX', $routes->failureText);
            self::assertSame(['MX example.net.'], $dns->queries, 'A null MX ends the lookup; the domain address is not tried.');
        }
    }

    public function testNullMxBesideRealMxIsIgnored(): void
    {
        $routes = $this->resolve([
            'MX example.net.' => [FakeDns::mx(0, '.'), FakeDns::mx(10, 'mx1.example.net')],
            'ADDR mx1.example.net.' => [FakeDns::a('8.8.8.10')],
        ]);

        self::assertEquals([new MailHost('mx1.example.net', ['8.8.8.10'])], self::hostsOf($routes));
    }

    public function testDomainWithoutMxIsItsOwnMailHost(): void
    {
        foreach ([[], false] as $mxAnswer) {
            $zone = ['ADDR example.net.' => [FakeDns::a('8.8.8.1')]];
            if (false !== $mxAnswer) {
                $zone['MX example.net.'] = $mxAnswer;
            }

            $routes = $this->resolve($zone);

            self::assertEquals([new MailHost('example.net', ['8.8.8.1'])], self::hostsOf($routes));
        }
    }

    public function testDomainThatDoesNotResolveAtAllIs994(): void
    {
        $routes = $this->resolve(['MX example.net.' => []]);

        self::assertSame('994', $routes->failureCode);
        self::assertSame('MX records not found or an error occurred', $routes->failureText);
    }

    public function testDomainWithoutMxThatPointsToAnInternalAddressIsRefusedWith996(): void
    {
        $routes = $this->resolve(['ADDR example.net.' => [FakeDns::a('192.168.1.1')]]);

        self::assertSame('996', $routes->failureCode);
        self::assertStringContainsString('non-public', $routes->failureText);
    }

    public function testMxRecordsWithoutAUsableHostAreRefusedWith996(): void
    {
        $routes = $this->resolve(['MX example.net.' => [
            FakeDns::mx(10, "evil\nhost.example.net"),
            FakeDns::mx(20, 'bad host.example.net'),
            FakeDns::mx(30, str_repeat('a', 64).'.example.net'),
            FakeDns::mx(40, str_repeat('a.', 130).'net'),
            FakeDns::mx(50, '-leading.example.net'),
            FakeDns::mx(60, 'double..dot.example.net'),
        ]], $dns);

        self::assertSame('996', $routes->failureCode);
        self::assertSame(['MX example.net.'], $dns->queries, 'A malformed target is never looked up.');
    }

    public function testRowsWithoutTheExpectedFieldsAreIgnored(): void
    {
        $routes = $this->resolve([
            'MX example.net.' => [['type' => 'MX'], ['type' => 'MX', 'pri' => 10], ['type' => 'MX', 'target' => 'nopri.example.net'], ['type' => 'MX', 'pri' => 20, 'target' => ['array']], FakeDns::mx(30, 'mx1.example.net')],
            'ADDR mx1.example.net.' => [['type' => 'A'], ['type' => 'A', 'ip' => ['array']], ['type' => 'CNAME', 'target' => 'x.example.net'], FakeDns::a('8.8.8.10')],
        ]);

        self::assertEquals([new MailHost('mx1.example.net', ['8.8.8.10'])], self::hostsOf($routes));
    }

    /** DNS is asked for absolute names (trailing dot) so that no search domain of the server is appended. */
    public function testOnlyAbsoluteNamesAndMxOrAddressRecordsAreRequested(): void
    {
        $this->resolve([
            'MX example.net.' => [FakeDns::mx(10, 'mx1.example.net.')],
            'ADDR mx1.example.net.' => [FakeDns::a('8.8.8.10')],
        ], $dns);

        self::assertSame(['MX example.net.', 'ADDR mx1.example.net.'], $dns->queries);
    }

    public function testEveryLookupGetsFiveSecondsAtMostAndNeverMoreThanIsLeft(): void
    {
        $this->resolveSlowly([
            'MX example.net.' => [FakeDns::mx(10, 'mx1.example.net')],
            'ADDR mx1.example.net.' => [FakeDns::a('8.8.8.10')],
        ], 4.0, 7.0, $dns);

        self::assertSame([5.0, 3.0], $dns->timeouts);
    }

    public function testLookupsStopAtTheDeadlineAndTheHostsFoundSoFarAreUsed(): void
    {
        $routes = $this->resolveSlowly([
            'MX example.net.' => [FakeDns::mx(10, 'mx1.example.net'), FakeDns::mx(20, 'mx2.example.net'), FakeDns::mx(30, 'mx3.example.net')],
            'ADDR mx1.example.net.' => [FakeDns::a('8.8.8.10')],
            'ADDR mx2.example.net.' => [FakeDns::a('8.8.8.20')],
            'ADDR mx3.example.net.' => [FakeDns::a('8.8.8.30')],
        ], 5.0, 10.0, $dns);

        self::assertEquals([new MailHost('mx1.example.net', ['8.8.8.10'])], self::hostsOf($routes));
        self::assertSame(['MX example.net.', 'ADDR mx1.example.net.'], $dns->queries);
    }

    public function testNoTimeForAnyAddressIs994(): void
    {
        $routes = $this->resolveSlowly([
            'MX example.net.' => [FakeDns::mx(10, 'mx1.example.net')],
            'ADDR mx1.example.net.' => [FakeDns::a('8.8.8.10')],
        ], 5.0, 5.0, $dns);

        self::assertSame('994', $routes->failureCode);
        self::assertSame('The DNS lookups took too long', $routes->failureText);
        self::assertSame(['MX example.net.'], $dns->queries);
    }

    public function testAnExpiredDeadlineAsksNothing(): void
    {
        $routes = $this->resolveSlowly(['MX example.net.' => [FakeDns::mx(10, 'mx1.example.net')]], 0.0, 0.0, $dns);

        self::assertSame('994', $routes->failureCode);
        self::assertSame([], $dns->queries);
    }
}
