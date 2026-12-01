<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Regulation\Enum;

use App\Domain\Regulation\Enum\RegulationOrderCategoryEnum;
use App\Domain\Regulation\Enum\RegulationSubjectEnum;
use PHPUnit\Framework\TestCase;

final class RegulationSubjectEnumTest extends TestCase
{
    public function testGetImpliedCategory(): void
    {
        $temporary = RegulationOrderCategoryEnum::TEMPORARY_REGULATION;

        $this->assertSame($temporary, RegulationSubjectEnum::ROAD_MAINTENANCE->getImpliedCategory());
        $this->assertSame($temporary, RegulationSubjectEnum::INCIDENT->getImpliedCategory());
        $this->assertSame($temporary, RegulationSubjectEnum::EVENT->getImpliedCategory());
        $this->assertSame($temporary, RegulationSubjectEnum::WINTER_MAINTENANCE->getImpliedCategory());
        $this->assertSame($temporary, RegulationSubjectEnum::ZFE->getImpliedCategory());
        $this->assertSame(
            RegulationOrderCategoryEnum::PERMANENT_REGULATION,
            RegulationSubjectEnum::PERMANENT_REGULATION->getImpliedCategory(),
        );
        // « Autre » laisse le choix de la nature
        $this->assertNull(RegulationSubjectEnum::OTHER->getImpliedCategory());
    }
}
