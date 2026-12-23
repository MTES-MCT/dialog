<?php

declare(strict_types=1);

namespace App\Infrastructure\Symfony\Command;

use App\Domain\Country\France\Enum\CollectivityTypeEnum;
use App\Domain\Country\France\Repository\CollectivityRepositoryInterface;
use App\Infrastructure\Data\Collectivity\GeoJsonFeatureStreamReader;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;

/**
 * Importe les contours des collectivités du COG (communes, départements, EPCI, régions)
 * publiés par Etalab (https://etalab-datasets.geo.data.gouv.fr/contours-administratifs/),
 * dérivés d'ADMIN EXPRESS (IGN) et du Code officiel géographique (INSEE).
 */
#[AsCommand(
    name: 'app:data:fr_collectivities',
    description: 'Load COG collectivities boundaries (communes, départements, EPCI, régions) into the fr_collectivity table',
)]
final class LoadFrCollectivitiesCommand extends Command
{
    public const BASE_URL = 'https://etalab-datasets.geo.data.gouv.fr/contours-administratifs/latest/geojson';

    private const FILES = [
        CollectivityTypeEnum::REGION->value => 'regions-50m.geojson.gz',
        CollectivityTypeEnum::DEPARTEMENT->value => 'departements-50m.geojson.gz',
        CollectivityTypeEnum::EPCI->value => 'epci-50m.geojson.gz',
        CollectivityTypeEnum::COMMUNE->value => 'communes-50m.geojson.gz',
    ];

    public function __construct(
        private readonly HttpClientInterface $httpClient,
        private readonly CollectivityRepositoryInterface $collectivityRepository,
        private readonly GeoJsonFeatureStreamReader $featureReader,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('if-empty', null, InputOption::VALUE_NONE, 'Only import the collectivity types not loaded yet (e.g. on deployment)')
            ->addOption('type', null, InputOption::VALUE_REQUIRED | InputOption::VALUE_IS_ARRAY, \sprintf('Collectivity types to import (%s). Default: all', implode(', ', array_keys(self::FILES))));
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $typeEnums = [];

        foreach ($input->getOption('type') ?: array_keys(self::FILES) as $type) {
            $typeEnum = CollectivityTypeEnum::tryFrom($type);

            if ($typeEnum === null) {
                $output->writeln(\sprintf('<error>Unknown collectivity type "%s"</error>', $type));

                return Command::INVALID;
            }

            $typeEnums[] = $typeEnum;
        }

        foreach ($typeEnums as $typeEnum) {
            // Chaque type est importé dans sa propre transaction : on vérifie donc type par type,
            // pour qu'un import initial interrompu soit complété au déploiement suivant.
            if ($input->getOption('if-empty') && $this->collectivityRepository->countByType($typeEnum) > 0) {
                $output->writeln(\sprintf('Collectivities of type "%s" already loaded, skipping.', $typeEnum->value));

                continue;
            }

            $url = \sprintf('%s/%s', self::BASE_URL, self::FILES[$typeEnum->value]);
            $output->writeln(\sprintf('Downloading %s...', $url));

            $file = $this->download($url);

            try {
                $stream = fopen('compress.zlib://' . $file, 'r');
                $count = $this->collectivityRepository->replaceAllFromGeoJSONFeatures($typeEnum, $this->featureReader->read($stream));
                fclose($stream);
            } finally {
                unlink($file);
            }

            $output->writeln(\sprintf('Imported %d collectivities of type "%s".', $count, $typeEnum->value));
        }

        return Command::SUCCESS;
    }

    private function download(string $url): string
    {
        $file = tempnam(sys_get_temp_dir(), 'fr_collectivities_');
        $handle = fopen($file, 'w');

        try {
            $response = $this->httpClient->request('GET', $url);

            foreach ($this->httpClient->stream($response) as $chunk) {
                fwrite($handle, $chunk->getContent());
            }
        } catch (\Throwable $exception) {
            fclose($handle);
            unlink($file);

            throw $exception;
        }

        fclose($handle);

        return $file;
    }
}
