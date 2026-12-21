<?php

declare(strict_types=1);

namespace App\Application\Regulation\Query;

use App\Application\Regulation\View\RegulationOrderListItemView;
use App\Domain\Pagination;
use App\Domain\Regulation\Repository\RegulationOrderRecordRepositoryInterface;
use App\Domain\Regulation\Specification\CanUpdateRegulation;

final class GetRegulationsQueryHandler
{
    public function __construct(
        private RegulationOrderRecordRepositoryInterface $repository,
        private CanUpdateRegulation $canUpdateRegulation,
    ) {
    }

    public function __invoke(GetRegulationsQuery $query): Pagination
    {
        $regulationOrderViews = [];
        $rows = $this->repository->findAllRegulations($query->dto);
        $userOrganizationUuids = $query->dto->user?->getUserOrganizationUuids() ?? [];

        foreach ($rows['items'] as $row) {
            $canUpdate = $this->canUpdateRegulation->isSatisfiedBy(
                $row['organizationUuid'],
                (bool) $row['updatable'],
                $row['status'],
                $userOrganizationUuids,
            );
            $regulationOrderViews[] = RegulationOrderListItemView::fromRow($row, $canUpdate);
        }

        return new Pagination(
            $regulationOrderViews,
            $rows['count'],
            $query->dto->page,
            $query->dto->pageSize,
        );
    }
}
