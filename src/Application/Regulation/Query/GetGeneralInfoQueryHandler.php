<?php

declare(strict_types=1);

namespace App\Application\Regulation\Query;

use App\Application\Regulation\View\AddressView;
use App\Application\Regulation\View\GeneralInfoView;
use App\Domain\Regulation\Enum\RegulationOrderCategoryEnum;
use App\Domain\Regulation\Enum\RegulationOrderRecordSourceEnum;
use App\Domain\Regulation\Exception\RegulationOrderRecordNotFoundException;
use App\Domain\Regulation\Repository\RegulationOrderRecordRepositoryInterface;

final class GetGeneralInfoQueryHandler
{
    public function __construct(
        private RegulationOrderRecordRepositoryInterface $regulationOrderRecordRepository,
    ) {
    }

    public function __invoke(GetGeneralInfoQuery $query): GeneralInfoView
    {
        $row = $this->regulationOrderRecordRepository->findGeneralInformation(
            $query->uuid,
        );

        if (!$row) {
            throw new RegulationOrderRecordNotFoundException();
        }

        // Un arrêté permanent n'a pas de fin : on ignore une éventuelle date de fin
        // restée sur ses périodes, comme dans la liste des arrêtés.
        $isPermanent = $row['category'] === RegulationOrderCategoryEnum::PERMANENT_REGULATION->value;

        return new GeneralInfoView(
            uuid: $row['uuid'],
            identifier: $row['identifier'],
            organizationName: $row['organizationName'],
            organizationLogo: $row['organizationLogo'],
            organizationUuid: $row['organizationUuid'],
            organizationAddress: $row['organizationAddress'] ? new AddressView(
                address: $row['organizationAddress'],
                zipCode: $row['organizationZipCode'],
                city: $row['organizationCity'],
                department: $row['organizationDepartment'],
                addressComplement: $row['organizationAddressComplement'],
            ) : null,
            status: $row['status'],
            source: RegulationOrderRecordSourceEnum::from($row['source']),
            regulationOrderUuid: $row['regulationOrderUuid'],
            regulationOrderTemplateUuid: $row['regulationOrderTemplateUuid'],
            category: $row['category'],
            subject: $row['subject'],
            otherCategoryText: $row['otherCategoryText'],
            title: $row['title'],
            startDate: $row['overallStartDate'] ? new \DateTimeImmutable($row['overallStartDate']) : null,
            endDate: $row['overallEndDate'] && !$isPermanent ? new \DateTimeImmutable($row['overallEndDate']) : null,
            websiteUrl: $row['websiteUrl'],
        );
    }
}
