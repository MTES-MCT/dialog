<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Regulation\Command\Location;

use App\Application\Regulation\Command\Location\SaveNumberedRoadCommand;
use App\Domain\Regulation\Enum\DirectionEnum;
use App\Domain\Regulation\Enum\RoadTypeEnum;
use App\Domain\Regulation\Location\NumberedRoad;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SaveNumberedRoadCommandTest extends TestCase
{
    public static function provideEncodePointNumbers(): array
    {
        return [
            'all-values' => ['07', '12', '08', '2', '07##12', '12 (dép 07)', '08##2', '2 (dép 08)'],
            'departmentCode-null' => [null, '12', null, '2', '12', '12', '2', '2'], // For historical data
            'pointNumber-null' => ['07', null, '08', null, null, null, null, null], // For empty data
            'pointNumber-zero' => ['0', null, '00', null, null, null, null, null], // Special regression test case, avoid use of empty('0')
        ];
    }

    #[DataProvider('provideEncodePointNumbers')]
    public function testEncodePointNumbers(
        ?string $fromDepartmentCode,
        ?string $fromPointNumber,
        ?string $toDepartmentCode,
        ?string $toPointNumber,
        ?string $expectedFromPointNumberWithDepartmentCode,
        ?string $expectedFromPointNumberWithDepartmentCodeLabel,
        ?string $expectedToPointNumberWithDepartmentCode,
        ?string $expectedToPointNumberWithDepartmentCodeLabel,
    ): void {
        $numberedRoad = $this->createMock(NumberedRoad::class);

        $numberedRoad
            ->expects(self::once())
            ->method('getFromDepartmentCode')
            ->willReturn($fromDepartmentCode);

        $numberedRoad
            ->expects(self::once())
            ->method('getFromPointNumber')
            ->willReturn($fromPointNumber);

        $numberedRoad
            ->expects(self::once())
            ->method('getToDepartmentCode')
            ->willReturn($toDepartmentCode);

        $numberedRoad
            ->expects(self::once())
            ->method('getToPointNumber')
            ->willReturn($toPointNumber);

        $command = new SaveNumberedRoadCommand($numberedRoad);

        $this->assertSame($expectedFromPointNumberWithDepartmentCode, $command->fromPointNumberWithDepartmentCode);
        $this->assertSame($expectedFromPointNumberWithDepartmentCodeLabel, $command->fromPointNumberWithDepartmentCodeLabel);
        $this->assertSame($expectedToPointNumberWithDepartmentCode, $command->toPointNumberWithDepartmentCode);
        $this->assertSame($expectedToPointNumberWithDepartmentCodeLabel, $command->toPointNumberWithDepartmentCodeLabel);
    }

    public static function provideDecodePointNumbers(): array
    {
        return [
            'all' => ['11##123', '08##4', '11', '123', '08', '4'],
            'pr-only' => ['123', '4', null, '123', null, '4'],
            'pr-zero' => ['0', '00', null, '0', null, '00'],
            'pr-empty-or-null' => ['', null, null, null, null, null],
        ];
    }

    #[DataProvider('provideDecodePointNumbers')]
    public function testDecodePointNumbers(
        ?string $fromPointNumberWithDepartmentCode,
        ?string $toPointNumberWithDepartmentCode,
        ?string $expectedFromDepartmentCode,
        ?string $expectedFromPointNumber,
        ?string $expectedToDepartmentcode,
        ?string $expectedToPointNumber,
    ): void {
        $command = new SaveNumberedRoadCommand();

        $command->fromPointNumberWithDepartmentCode = $fromPointNumberWithDepartmentCode;
        $command->toPointNumberWithDepartmentCode = $toPointNumberWithDepartmentCode;

        $command->clean();

        $this->assertSame($expectedFromDepartmentCode, $command->fromDepartmentCode);
        $this->assertSame($expectedFromPointNumber, $command->fromPointNumber);
        $this->assertSame($expectedToDepartmentcode, $command->toDepartmentCode);
        $this->assertSame($expectedToPointNumber, $command->toPointNumber);
    }

    public function testIsNotEntireRoadByDefault(): void
    {
        // Formulaire vierge : la case « Route entière » n'est pas cochée
        $this->assertFalse((new SaveNumberedRoadCommand())->isEntireRoad);
    }

    public static function provideIsEntireRoad(): array
    {
        return [
            'no-reference-points' => ['N136', null, null, true],
            'section' => ['N136', '7', '11', false],
            'pr-zero' => ['N136', '0', '0', false], // « 0 » est un PR renseigné
            'only-one-reference-point' => ['N136', '7', null, false],
            'no-road' => [null, null, null, false],
        ];
    }

    #[DataProvider('provideIsEntireRoad')]
    public function testIsEntireRoadFromExistingRoad(?string $roadNumber, ?string $fromPointNumber, ?string $toPointNumber, bool $expected): void
    {
        $numberedRoad = $this->createMock(NumberedRoad::class);
        $numberedRoad->method('getRoadNumber')->willReturn($roadNumber);
        $numberedRoad->method('getFromPointNumber')->willReturn($fromPointNumber);
        $numberedRoad->method('getToPointNumber')->willReturn($toPointNumber);

        $this->assertSame($expected, (new SaveNumberedRoadCommand($numberedRoad))->isEntireRoad);
    }

    #[DataProvider('provideIsEntireRoad')]
    public function testIsEntireRoadFromExceptionData(?string $roadNumber, ?string $fromPointNumber, ?string $toPointNumber, bool $expected): void
    {
        $command = SaveNumberedRoadCommand::fromData([
            'administrator' => 'DIR Ouest',
            'roadNumber' => $roadNumber,
            'fromPointNumber' => $fromPointNumber,
            'toPointNumber' => $toPointNumber,
        ], RoadTypeEnum::NATIONAL_ROAD->value);

        $this->assertSame($expected, $command->isEntireRoad);
    }

    public function testCleanEntireRoadDropsReferencePointsAndDirection(): void
    {
        // PR saisis avant de cocher « Route entière » : ils ne doivent pas être enregistrés
        $command = new SaveNumberedRoadCommand();
        $command->roadType = RoadTypeEnum::NATIONAL_ROAD->value;
        $command->administrator = 'DIR Ouest';
        $command->roadNumber = 'N136';
        $command->fromPointNumberWithDepartmentCode = '35##7';
        $command->fromPointNumberWithDepartmentCodeLabel = '7 (dép 35)';
        $command->fromSide = 'D';
        $command->fromAbscissa = 100;
        $command->toPointNumberWithDepartmentCode = '35##11';
        $command->toPointNumberWithDepartmentCodeLabel = '11 (dép 35)';
        $command->toSide = 'D';
        $command->toAbscissa = 200;
        $command->direction = DirectionEnum::A_TO_B->value;
        $command->isEntireRoad = true;

        $command->clean();

        $this->assertSame('DIR Ouest', $command->administrator);
        $this->assertSame('N136', $command->roadNumber);
        $this->assertNull($command->fromDepartmentCode);
        $this->assertNull($command->fromPointNumber);
        $this->assertNull($command->fromSide);
        $this->assertNull($command->fromAbscissa);
        $this->assertNull($command->toDepartmentCode);
        $this->assertNull($command->toPointNumber);
        $this->assertNull($command->toSide);
        $this->assertNull($command->toAbscissa);
        $this->assertSame(DirectionEnum::BOTH->value, $command->direction);
        $this->assertSame(
            ['administrator' => 'DIR Ouest', 'roadNumber' => 'N136', 'fromDepartmentCode' => null, 'fromPointNumber' => null, 'fromAbscissa' => null, 'fromSide' => null, 'toDepartmentCode' => null, 'toPointNumber' => null, 'toAbscissa' => null, 'toSide' => null, 'direction' => DirectionEnum::BOTH->value],
            $command->toData(),
        );
    }
}
