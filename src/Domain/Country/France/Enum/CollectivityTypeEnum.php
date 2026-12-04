<?php

declare(strict_types=1);

namespace App\Domain\Country\France\Enum;

/**
 * Types de collectivités du Code officiel géographique (COG) de l'INSEE.
 */
enum CollectivityTypeEnum: string
{
    case COMMUNE = 'commune';
    case DEPARTEMENT = 'departement';
    case EPCI = 'epci';
    case REGION = 'region';

    /**
     * Format du code COG attendu pour ce type de collectivité :
     * - commune : code INSEE à 5 caractères (2A/2B pour la Corse) ;
     * - département : 2 caractères (2A/2B pour la Corse) ou 3 chiffres outre-mer ;
     * - EPCI : numéro SIREN à 9 chiffres ;
     * - région : 2 chiffres.
     */
    public function isValidCode(string $code): bool
    {
        $pattern = match ($this) {
            self::COMMUNE => '/^(\d{5}|2[AB]\d{3})$/',
            self::DEPARTEMENT => '/^(\d{2}|2[AB]|97\d)$/',
            self::EPCI => '/^\d{9}$/',
            self::REGION => '/^\d{2}$/',
        };

        return preg_match($pattern, $code) === 1;
    }
}
