<?php

declare(strict_types=1);

namespace App\Domain\Regulation\Specification;

use App\Domain\Regulation\Enum\RegulationOrderRecordStatusEnum;

class CanUpdateRegulation
{
    public function isSatisfiedBy(
        ?string $organizationUuid,
        bool $isUpdatableRegulation,
        string $status,
        array $userOrganizationUuids,
    ): bool {
        if (!\in_array($organizationUuid, $userOrganizationUuids, true)) {
            return false;
        }

        return $isUpdatableRegulation
            || $status === RegulationOrderRecordStatusEnum::DRAFT->value;
    }
}
