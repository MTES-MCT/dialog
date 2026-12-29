<?php

declare(strict_types=1);

namespace App\Tests\Unit\Application\Regulation\Query;

use App\Application\Regulation\Query\GetGeneralInfoQuery;
use App\Application\Regulation\Query\GetGeneralInfoQueryHandler;
use App\Application\Regulation\View\AddressView;
use App\Application\Regulation\View\GeneralInfoView;
use App\Domain\Regulation\Enum\RegulationOrderRecordSourceEnum;
use App\Domain\Regulation\Enum\RegulationOrderRecordStatusEnum;
use App\Domain\Regulation\Exception\RegulationOrderRecordNotFoundException;
use App\Domain\Regulation\Repository\RegulationOrderRecordRepositoryInterface;
use PHPUnit\Framework\TestCase;

final class GetGeneralInfoQueryHandlerTest extends TestCase
{
    public function testGetGeneralInformation(): void
    {
        $startDate = '2022-12-07';
        $endDate = '2022-12-17';

        $generalInfo = new GeneralInfoView(
            uuid: '3d1c6ec7-28f5-4b6b-be71-b0920e85b4bf',
            identifier: 'FO1/2024',
            organizationName: 'DiaLog',
            organizationLogo: '/path/to/logo.jpg',
            organizationUuid: 'a8439603-40f7-4b1e-8a35-cee9e53b98d4',
            organizationAddress: new AddressView(
                address: '123 Main St',
                zipCode: '12345',
                city: 'Anytown',
                department: 'AnyDepartment',
                addressComplement: 'Apt 4B',
            ),
            status: RegulationOrderRecordStatusEnum::DRAFT->value,
            source: RegulationOrderRecordSourceEnum::DIALOG,
            regulationOrderUuid: 'fce8177b-3737-4b4e-933d-fe29d0092c89',
            regulationOrderTemplateUuid: '92fc487a-b795-4583-88e6-0b83d23910cc',
            category: 'temporaryRegulation',
            subject: 'other',
            otherCategoryText: 'Other category 1',
            title: 'title 1',
            startDate: new \DateTimeImmutable($startDate),
            endDate: new \DateTimeImmutable($endDate),
            websiteUrl: 'https://www.exemple.fr/zfe',
        );

        $repository = $this->createMock(RegulationOrderRecordRepositoryInterface::class);
        $repository
            ->expects(self::once())
            ->method('findGeneralInformation')
            ->willReturn([
                'uuid' => $generalInfo->uuid,
                'identifier' => $generalInfo->identifier,
                'organizationName' => $generalInfo->organizationName,
                'organizationUuid' => $generalInfo->organizationUuid,
                'organizationLogo' => '/path/to/logo.jpg',
                'status' => $generalInfo->status,
                'source' => $generalInfo->source->value,
                'regulationOrderUuid' => 'fce8177b-3737-4b4e-933d-fe29d0092c89',
                'regulationOrderTemplateUuid' => '92fc487a-b795-4583-88e6-0b83d23910cc',
                'category' => $generalInfo->category,
                'subject' => $generalInfo->subject,
                'otherCategoryText' => $generalInfo->otherCategoryText,
                'title' => $generalInfo->title,
                'websiteUrl' => $generalInfo->websiteUrl,
                'overallStartDate' => $startDate,
                'overallEndDate' => $endDate,
                'organizationAddress' => $generalInfo->organizationAddress->address,
                'organizationZipCode' => $generalInfo->organizationAddress->zipCode,
                'organizationCity' => $generalInfo->organizationAddress->city,
                'organizationDepartment' => $generalInfo->organizationAddress->department,
                'organizationAddressComplement' => $generalInfo->organizationAddress->addressComplement,
            ]);

        $handler = new GetGeneralInfoQueryHandler($repository);

        $this->assertEquals(
            $generalInfo,
            $handler(new GetGeneralInfoQuery('3d1c6ec7-28f5-4b6b-be71-b0920e85b4bf')),
        );
    }

    public function testPermanentRegulationHasNoEndDate(): void
    {
        $repository = $this->createMock(RegulationOrderRecordRepositoryInterface::class);
        $repository
            ->expects(self::once())
            ->method('findGeneralInformation')
            ->willReturn([
                'uuid' => '3d1c6ec7-28f5-4b6b-be71-b0920e85b4bf',
                'identifier' => 'FO1/2024',
                'organizationName' => 'DiaLog',
                'organizationUuid' => 'a8439603-40f7-4b1e-8a35-cee9e53b98d4',
                'organizationLogo' => null,
                'status' => RegulationOrderRecordStatusEnum::PUBLISHED->value,
                'source' => RegulationOrderRecordSourceEnum::DIALOG->value,
                'regulationOrderUuid' => 'fce8177b-3737-4b4e-933d-fe29d0092c89',
                'regulationOrderTemplateUuid' => null,
                'category' => 'permanentRegulation',
                'subject' => 'other',
                'otherCategoryText' => null,
                'title' => 'title 1',
                'websiteUrl' => null,
                'overallStartDate' => '2022-12-07',
                // Date de fin restée sur une période (arrêté saisi comme temporaire à l'origine)
                'overallEndDate' => '2022-12-17',
                'organizationAddress' => null,
                'organizationZipCode' => null,
                'organizationCity' => null,
                'organizationDepartment' => null,
                'organizationAddressComplement' => null,
            ]);

        $handler = new GetGeneralInfoQueryHandler($repository);
        $generalInfo = $handler(new GetGeneralInfoQuery('3d1c6ec7-28f5-4b6b-be71-b0920e85b4bf'));

        $this->assertEquals(new \DateTimeImmutable('2022-12-07'), $generalInfo->startDate);
        $this->assertNull($generalInfo->endDate);
    }

    public function testNotFound(): void
    {
        $this->expectException(RegulationOrderRecordNotFoundException::class);

        $repository = $this->createMock(RegulationOrderRecordRepositoryInterface::class);
        $repository
            ->expects(self::once())
            ->method('findGeneralInformation')
            ->willReturn([]);

        $handler = new GetGeneralInfoQueryHandler($repository);
        $handler(new GetGeneralInfoQuery('3d1c6ec7-28f5-4b6b-be71-b0920e85b4bf'));
    }
}
