<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Regulation;

use App\Domain\Regulation\RegulationOrderRecord;
use App\Domain\Regulation\RejectedLocation;
use PHPUnit\Framework\TestCase;

final class RejectedLocationTest extends TestCase
{
    public function testGetters(): void
    {
        $regulationOrderRecord = $this->createMock(RegulationOrderRecord::class);
        $createdAt = new \DateTimeImmutable('2026-12-01 12:00:00');
        $errors = [['propertyPath' => 'measures[0].locations[1]', 'title' => 'Cette adresse n’est pas reconnue.']];

        $rejectedLocation = new RejectedLocation(
            uuid: '0b1f3e53-5c1b-4b33-8b57-9a4b0e3e1d2f',
            regulationOrderRecord: $regulationOrderRecord,
            measureIndex: 0,
            locationIndex: 1,
            location: ['roadType' => 'lane'],
            measure: ['type' => 'noEntry'],
            errors: $errors,
            createdAt: $createdAt,
        );

        $this->assertSame('0b1f3e53-5c1b-4b33-8b57-9a4b0e3e1d2f', $rejectedLocation->getUuid());
        $this->assertSame($regulationOrderRecord, $rejectedLocation->getRegulationOrderRecord());
        $this->assertSame(0, $rejectedLocation->getMeasureIndex());
        $this->assertSame(1, $rejectedLocation->getLocationIndex());
        $this->assertSame(['roadType' => 'lane'], $rejectedLocation->getLocation());
        $this->assertSame(['type' => 'noEntry'], $rejectedLocation->getMeasure());
        $this->assertSame($errors, $rejectedLocation->getErrors());
        $this->assertSame($createdAt, $rejectedLocation->getCreatedAt());
    }
}
