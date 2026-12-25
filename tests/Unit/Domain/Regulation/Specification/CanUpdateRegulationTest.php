<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Regulation\Specification;

use App\Domain\Regulation\Enum\RegulationOrderRecordStatusEnum;
use App\Domain\Regulation\Specification\CanUpdateRegulation;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class CanUpdateRegulationTest extends TestCase
{
    private const ORGANIZATION_UUID = 'f35dc505-50a9-40ac-8bff-e0dff961aaf8';
    private const OTHER_ORGANIZATION_UUID = 'a8439603-40f7-4b1e-8a35-cee9e53b98d4';

    public static function provideCases(): array
    {
        $published = RegulationOrderRecordStatusEnum::PUBLISHED->value;
        $draft = RegulationOrderRecordStatusEnum::DRAFT->value;

        return [
            'other organization' => [self::OTHER_ORGANIZATION_UUID, true, $draft, false],
            'no organization' => [null, true, $draft, false],
            'updatable published' => [self::ORGANIZATION_UUID, true, $published, true],
            'not updatable draft' => [self::ORGANIZATION_UUID, false, $draft, true],
            'not updatable published' => [self::ORGANIZATION_UUID, false, $published, false],
        ];
    }

    #[DataProvider('provideCases')]
    public function testIsSatisfiedBy(
        ?string $organizationUuid,
        bool $isUpdatableRegulation,
        string $status,
        bool $expected,
    ): void {
        $specification = new CanUpdateRegulation();

        $this->assertSame(
            $expected,
            $specification->isSatisfiedBy($organizationUuid, $isUpdatableRegulation, $status, [self::ORGANIZATION_UUID]),
        );
    }
}
