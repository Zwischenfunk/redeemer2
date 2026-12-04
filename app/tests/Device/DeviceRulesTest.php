<?php

namespace App\Tests\Device;

use App\Device\DeviceRules;
use App\Node\Rejected;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The server-side input rules of the device, IPv6 and v642 forms, without database. */
final class DeviceRulesTest extends TestCase
{
    /** @return iterable<string, array{string, int, bool}> */
    public static function ranges(): iterable
    {
        yield 'EUI-64' => ['2a02:61:0:ff:0:ff:fe00:1', 7, true];
        yield 'v642 s-' => ['2a02:61:0:ee:0:ffff:b9c2:1401', 7, true];
        yield 'v642' => ['2a02:61:0:ee:1:ffff:b9c2:1401', 7, true];
        yield 'other ee block' => ['2a02:61:0:ee:2::1', 7, false];
        yield 'own user block' => ['2a02:61:1a::1', 26, true];
        yield 'user block in hex, not decimal' => ['2a02:61:26::1', 26, false];
        yield 'foreign user block' => ['2a02:61:3::1', 1, false];
        yield 'foreign prefix' => ['2001:db8::1', 1, false];
    }

    #[DataProvider('ranges')]
    public function testRangeFollowsCheckIp6RangeMode0(string $address, int $nodeId, bool $allowed): void
    {
        self::assertSame($allowed ? null : sprintf('IPv6-Adresse (%s | %d) nicht erlaubt', $address, $nodeId), DeviceRules::rangeError($address, $nodeId));
    }

    public function testIp6IsNormalisedToTheShortLowercaseForm(): void
    {
        self::assertSame('2a02:61:1::22', DeviceRules::ip6('2A02:0061:0001:0:0:0:0:0022'));
        self::assertNull(DeviceRules::ip6('2a02:61:1::zz'));
        self::assertNull(DeviceRules::ip6('10.12.0.1'));
    }

    public function testOnlyAddressesOutsideAUserBlockMove(): void
    {
        self::assertTrue(DeviceRules::movable('2a02:61:0:ff::1'));
        self::assertFalse(DeviceRules::movable('2a02:61:1::1'));
    }

    public function testMacIsNormalisedAndEmptyBecomesNull(): void
    {
        self::assertSame('aa:bb:cc:dd:ee:0f', DeviceRules::device(['name' => 'a', 'mac' => 'AA-BB-CC-DD-EE-0F'])['mac']);
        self::assertSame('aa:bb:cc:dd:ee:0f', DeviceRules::device(['name' => 'a', 'mac' => 'aabbccddee0f'])['mac']);
        self::assertSame(['name' => 'a', 'smokeping' => false, 'antenna' => null, 'hardware' => null, 'ssid' => null, 'mac' => null],
            DeviceRules::device(['name' => ' a ', 'mac' => ' ', 'antenna' => '']));
    }

    /** @return iterable<string, array{array<string, mixed>, string}> */
    public static function invalidDevices(): iterable
    {
        yield 'bad MAC' => [['name' => 'a', 'mac' => 'aa:bb:cc:dd:ee'], 'mac'];
        yield 'underscore in name' => [['name' => 'a_b'], 'name'];
        yield 'long name' => [['name' => str_repeat('a', 26)], 'name'];
        yield 'long antenna' => [['name' => 'a', 'antenna' => str_repeat('x', 256)], 'antenna'];
        yield 'name not text' => [['name' => ['a']], 'name'];
    }

    /** @param array<string, mixed> $input */
    #[DataProvider('invalidDevices')]
    public function testInvalidDeviceInput(array $input, string $field): void
    {
        try {
            DeviceRules::device($input);
            self::fail('The input was accepted.');
        } catch (Rejected $rejected) {
            self::assertSame([$field], array_keys($rejected->errors));
        }
    }

    public function testIdTakesOnlyPositiveIntegers(): void
    {
        self::assertSame(3, DeviceRules::id(['x' => '3'], 'x'));
        foreach (['0', '-1', 'a', '1.5', ''] as $raw) {
            self::assertNull(DeviceRules::id(['x' => $raw], 'x'), $raw);
        }
        self::assertNull(DeviceRules::id(['x' => ['1']], 'x'));
    }
}
