<?php

declare(strict_types=1);

namespace App\Infrastructure\Controller;

use App\Domain\Country\France\CollectivityIdentifier;
use App\Domain\Country\France\Exception\InvalidCollectivityIdentifierException;
use App\Domain\Country\France\Repository\CollectivityRepositoryInterface;

final class CollectivityParameterResolver
{
    public function __construct(
        private readonly CollectivityRepositoryInterface $collectivityRepository,
    ) {
    }

    /**
     * @throws InvalidCollectivityIdentifierException si les paramètres sont invalides ou si la collectivité est inconnue
     */
    public function resolve(?string $collectivityType, ?string $collectivityCode): ?CollectivityIdentifier
    {
        $collectivity = CollectivityIdentifier::fromParameters($collectivityType, $collectivityCode);

        if ($collectivity !== null && $this->collectivityRepository->findName($collectivity) === null) {
            throw new InvalidCollectivityIdentifierException('Unknown collectivity');
        }

        return $collectivity;
    }
}
