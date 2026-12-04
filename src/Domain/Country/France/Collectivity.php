<?php

declare(strict_types=1);

namespace App\Domain\Country\France;

/**
 * Contour d'une collectivité du COG (commune, département, EPCI, région), utilisé pour
 * filtrer géographiquement les arrêtés. Importé par la commande `app:data:fr_collectivities`.
 */
class Collectivity
{
    public function __construct(
        private string $type,
        private string $code,
        private string $name,
        private string $geometry,
    ) {
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getCode(): string
    {
        return $this->code;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getGeometry(): string
    {
        return $this->geometry;
    }
}
