<?php

declare(strict_types=1);

namespace App\Infrastructure\Adapter;

use App\Application\ApiOrganizationFetcherInterface;
use App\Application\Organization\View\OrganizationFetchedView;
use App\Domain\Organization\Enum\OrganizationCodeTypeEnum;
use App\Domain\User\Exception\OrganizationFetchFailedException;
use App\Domain\User\Exception\OrganizationNotFoundException;
use Symfony\Contracts\HttpClient\Exception\ExceptionInterface as HttpClientExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

class ApiOrganizationFetcher implements ApiOrganizationFetcherInterface
{
    private const NATURES_COMMUNE = [
        '7210', // Commune et commune nouvelle
    ];

    private const NATURES_DEPARTEMENT = [
        '7220', // Département
        '7379', // (Autre) Établissement public administratif local
        '7172', // Service déconcentré de l'État à compétence (inter) départementale
        '7372', // Service départemental d'incendie et de secours (SDIS)
        '7225', // Collectivité et territoire d'Outre Mer
        '7179', // (Autre) Service déconcentré de l'État à compétence territoriale
        '7229', // (Autre) Collectivité territoriale
    ];

    private const NATURES_REGION = [
        '7230', // Région
        '7171', // Service déconcentré de l'État à compétence (inter) régionale
    ];

    private const NATURES_EPCI = [
        '7343', // Communauté urbaine
        '7344', // Métropole
        '7346', // Communauté de communes
        '7347', // Communauté de villes
        '7345', // Syndicat intercommunal à vocation multiple (SIVOM)
        '7348', // Communauté d'agglomération
    ];

    public function __construct(
        private HttpClientInterface $organizationFetcherClient,
        private HttpClientInterface $geoApiClient,
    ) {
    }

    public function findBySiret(string $siret): OrganizationFetchedView
    {
        $query = [
            'q' => $siret,
            'est_collectivite_territoriale' => 'true',
            'include' => 'siege,complements',
            'minimal' => 'true',
        ];

        try {
            $response = $this->organizationFetcherClient->request('GET', 'search', ['query' => $query]);
            $data = $response->toArray();
        } catch (HttpClientExceptionInterface $e) {
            throw new OrganizationFetchFailedException(\sprintf('Failed to fetch organization from API: %s', $siret), previous: $e);
        }

        if (0 === $data['total_results']) {
            throw new OrganizationNotFoundException(\sprintf('Organization not found: %s', $siret));
        }

        $result = $data['results'][0];
        ['codeType' => $codeType, 'code' => $code] = $this->getOrganizationCodes($siret, $result);

        $departmentName = null;
        $departmentCode = null;

        // Récupération des code/nom du département dans le cas d'une commune ou d'un département
        if (OrganizationCodeTypeEnum::INSEE->value === $codeType || OrganizationCodeTypeEnum::DEPARTMENT->value === $codeType) {
            try {
                $geoResponse = $this->geoApiClient->request('GET', 'departements/' . $result['siege']['departement']);
                $geoData = $geoResponse->toArray();
            } catch (HttpClientExceptionInterface $e) {
                throw new OrganizationFetchFailedException(\sprintf('Failed to fetch department from geo API: %s', $result['siege']['departement']), previous: $e);
            }

            if (!empty($geoData)) {
                $departmentName = $geoData['nom'];
                $departmentCode = $geoData['code'];
            }
        }

        $siege = $result['siege'];
        $name = OrganizationCodeTypeEnum::INSEE->value === $codeType ? $result['siege']['libelle_commune'] : $result['nom_complet'];

        return new OrganizationFetchedView(
            name: ucwords(strtolower($name)),
            code: $code,
            codeType: $codeType,
            departmentName: $departmentName,
            departmentCode: $departmentCode,
            establishmentAddress: \sprintf('%s %s %s', $siege['numero_voie'], $siege['type_voie'], $siege['libelle_voie']),
            establishmentZipCode: $siege['code_postal'],
            establishmentCity: $siege['libelle_commune'],
            establishmentAddressComplement: $siege['complement_adresse'] ?? null,
        );
    }

    /**
     * Détermine les codes d'organisation en fonction de sa nature juridique.
     *
     * @see https://id.eaufrance.fr/nsa/606
     */
    private function getOrganizationCodes(string $siret, array $result): array
    {
        $natureJuridique = $result['nature_juridique'];

        if (\in_array($natureJuridique, self::NATURES_COMMUNE, true)) {
            return [
                'code' => $result['complements']['collectivite_territoriale']['code_insee'] ?? $result['siege']['commune'],
                'codeType' => OrganizationCodeTypeEnum::INSEE->value,
            ];
        }

        if (\in_array($natureJuridique, self::NATURES_DEPARTEMENT, true)) {
            return [
                'code' => $result['siege']['departement'],
                'codeType' => OrganizationCodeTypeEnum::DEPARTMENT->value,
            ];
        }

        if (\in_array($natureJuridique, self::NATURES_REGION, true)) {
            return [
                'code' => $result['siege']['region'],
                'codeType' => OrganizationCodeTypeEnum::REGION->value,
            ];
        }

        if (\in_array($natureJuridique, self::NATURES_EPCI, true)) {
            return [
                'code' => $result['siege']['epci'],
                'codeType' => OrganizationCodeTypeEnum::EPCI->value,
            ];
        }

        throw new OrganizationNotFoundException(\sprintf('Unsupported organization legal nature "%s" for SIRET %s', $natureJuridique, $siret));
    }
}
