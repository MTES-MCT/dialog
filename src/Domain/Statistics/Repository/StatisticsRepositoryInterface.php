<?php

declare(strict_types=1);

namespace App\Domain\Statistics\Repository;

interface StatisticsRepositoryInterface
{
    public function addCountStatistics(\DateTimeImmutable $now): void;

    public function addUserActiveStatistics(\DateTimeImmutable $now): void;

    public function addOrganizationExtractStatistics(\DateTimeImmutable $now): void;

    public function addRegulationOrderRecordsExtractStatistics(\DateTimeImmutable $now): void;

    public function addMeasuresExtractStatistics(\DateTimeImmutable $now): void;

    public function addApiUsageStatistics(\DateTimeImmutable $now): void;
}
