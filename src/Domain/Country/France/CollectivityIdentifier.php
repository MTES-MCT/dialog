<?php

declare(strict_types=1);

namespace App\Domain\Country\France;

use App\Domain\Country\France\Enum\CollectivityTypeEnum;
use App\Domain\Country\France\Exception\InvalidCollectivityIdentifierException;

/**
 * Identifie une collectivité du COG par son type et son code.
 * Le type est nécessaire car un même code peut désigner plusieurs collectivités
 * (ex. : « 11 » est à la fois le département de l'Aude et la région Île-de-France).
 */
final readonly class CollectivityIdentifier
{
    public function __construct(
        public CollectivityTypeEnum $type,
        public string $code,
    ) {
    }

    /**
     * Construit l'identifiant à partir de paramètres de requête.
     * Retourne null si aucun des deux paramètres n'est fourni.
     *
     * @throws InvalidCollectivityIdentifierException
     */
    public static function fromParameters(?string $type, ?string $code): ?self
    {
        $type = $type !== null ? strtolower(trim($type)) : '';
        $code = $code !== null ? strtoupper(trim($code)) : '';

        if ($type === '' && $code === '') {
            return null;
        }

        $typeEnum = CollectivityTypeEnum::tryFrom($type);

        if ($typeEnum === null) {
            throw new InvalidCollectivityIdentifierException('Invalid "collectivityType" parameter');
        }

        if (!$typeEnum->isValidCode($code)) {
            throw new InvalidCollectivityIdentifierException('Invalid "collectivityCode" parameter');
        }

        return new self($typeEnum, $code);
    }

    /**
     * Comme {@see fromParameters()}, mais retourne null si les paramètres sont invalides.
     */
    public static function tryFromParameters(?string $type, ?string $code): ?self
    {
        try {
            return self::fromParameters($type, $code);
        } catch (InvalidCollectivityIdentifierException) {
            return null;
        }
    }
}
