<?php

declare(strict_types=1);

namespace App\Application\Statistics\Query;

use App\Application\QueryInterface;

final readonly class GetDashboardStatisticsQuery implements QueryInterface
{
    /**
     * Bornes de la période, telles que saisies dans le filtre (« 2026-12-31 »).
     * Une borne absente ou invalide est remplacée par sa valeur par défaut.
     */
    public function __construct(
        public ?string $from = null,
        public ?string $to = null,
    ) {
    }
}
