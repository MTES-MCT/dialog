<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Country\France;

use App\Domain\Country\France\CollectivityIdentifier;
use App\Domain\Country\France\Enum\CollectivityTypeEnum;
use App\Domain\Country\France\Exception\InvalidCollectivityIdentifierException;
use PHPUnit\Framework\TestCase;

final class CollectivityIdentifierTest extends TestCase
{
    public static function provideValid(): array
    {
        return [
            ['commune', '93070', CollectivityTypeEnum::COMMUNE, '93070'],
            ['commune', '2a004', CollectivityTypeEnum::COMMUNE, '2A004'],
            [' Departement ', '93', CollectivityTypeEnum::DEPARTEMENT, '93'],
            ['departement', '2B', CollectivityTypeEnum::DEPARTEMENT, '2B'],
            ['departement', '974', CollectivityTypeEnum::DEPARTEMENT, '974'],
            ['epci', '200054781', CollectivityTypeEnum::EPCI, '200054781'],
            ['region', '11', CollectivityTypeEnum::REGION, '11'],
        ];
    }

    /**
     * @dataProvider provideValid
     */
    public function testFromParameters(string $type, string $code, CollectivityTypeEnum $expectedType, string $expectedCode): void
    {
        $identifier = CollectivityIdentifier::fromParameters($type, $code);

        $this->assertSame($expectedType, $identifier->type);
        $this->assertSame($expectedCode, $identifier->code);
    }

    public function testFromParametersReturnsNullWhenEmpty(): void
    {
        $this->assertNull(CollectivityIdentifier::fromParameters(null, null));
        $this->assertNull(CollectivityIdentifier::fromParameters('', ' '));
    }

    public static function provideInvalid(): array
    {
        return [
            [null, '93', 'Invalid "collectivityType" parameter'],
            ['canton', '93', 'Invalid "collectivityType" parameter'],
            ['departement', null, 'Invalid "collectivityCode" parameter'],
            ['departement', '930', 'Invalid "collectivityCode" parameter'],
            ['departement', '2C', 'Invalid "collectivityCode" parameter'],
            ['commune', '9307', 'Invalid "collectivityCode" parameter'],
            ['epci', '20005478', 'Invalid "collectivityCode" parameter'],
            ['region', '2A', 'Invalid "collectivityCode" parameter'],
        ];
    }

    /**
     * @dataProvider provideInvalid
     */
    public function testFromParametersRejectsInvalid(?string $type, ?string $code, string $message): void
    {
        $this->expectException(InvalidCollectivityIdentifierException::class);
        $this->expectExceptionMessage($message);

        CollectivityIdentifier::fromParameters($type, $code);
    }

    public function testTryFromParameters(): void
    {
        $this->assertNull(CollectivityIdentifier::tryFromParameters('canton', '93'));
        $this->assertEquals(
            new CollectivityIdentifier(CollectivityTypeEnum::REGION, '11'),
            CollectivityIdentifier::tryFromParameters('region', '11'),
        );
    }
}
