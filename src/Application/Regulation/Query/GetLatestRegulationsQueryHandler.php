<?php

declare(strict_types=1);

namespace App\Application\Regulation\Query;

use App\Application\Regulation\View\RegulationOrderListItemView;
use App\Domain\Regulation\Repository\RegulationOrderRecordRepositoryInterface;
use App\Domain\Regulation\Specification\CanUpdateRegulation;

final class GetLatestRegulationsQueryHandler
{
    public function __construct(
        private RegulationOrderRecordRepositoryInterface $repository,
        private CanUpdateRegulation $canUpdateRegulation,
    ) {
    }

    /** @return RegulationOrderListItemView[] */
    public function __invoke(GetLatestRegulationsQuery $query): array
    {
        $rows = $this->repository->findLatestRegulations($query->organizationUuids, $query->maxResults);

        $regulationOrderViews = [];

        foreach ($rows as $row) {
            $canUpdate = $this->canUpdateRegulation->isSatisfiedBy(
                $row['organizationUuid'],
                (bool) $row['updatable'],
                $row['status'],
                $query->organizationUuids,
            );
            $regulationOrderViews[] = RegulationOrderListItemView::fromRow($row, $canUpdate);
        }

        return $regulationOrderViews;
    }
}
