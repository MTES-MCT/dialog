<?php

declare(strict_types=1);

namespace App\Application\Regulation\View;

final readonly class DatexTrafficRegulationView
{
    public function __construct(
        public string $type,
        public array $locationConditions,
        public array $vehicleConditions,
        public array $validityConditions,
        public ?int $maxSpeed = null,
        // Arrêté ZFE : les catégories Crit'Air et les catégories de véhicules se cumulent (ET),
        // alors que les types de véhicules des autres arrêtés s'additionnent (OU).
        public bool $isZfe = false,
    ) {
    }
}
