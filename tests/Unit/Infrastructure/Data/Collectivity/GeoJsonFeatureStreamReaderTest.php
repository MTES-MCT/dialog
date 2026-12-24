<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Data\Collectivity;

use App\Infrastructure\Data\Collectivity\GeoJsonFeatureStreamReader;
use PHPUnit\Framework\TestCase;

final class GeoJsonFeatureStreamReaderTest extends TestCase
{
    private function read(string $json, int $chunkSize): array
    {
        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $json);
        rewind($stream);

        $features = iterator_to_array((new GeoJsonFeatureStreamReader($chunkSize))->read($stream), false);
        fclose($stream);

        return $features;
    }

    public static function provideChunkSizes(): array
    {
        // Des blocs minuscules coupent les entités, les chaînes et les échappements à toutes les positions.
        return [[1], [2], [3], [7], [1024 * 1024]];
    }

    /**
     * @dataProvider provideChunkSizes
     */
    public function testReadsFeatures(int $chunkSize): void
    {
        $features = [
            ['type' => 'Feature', 'properties' => ['code' => '93', 'nom' => 'Seine-Saint-Denis'], 'geometry' => ['type' => 'Polygon', 'coordinates' => [[[2.3, 48.9], [2.4, 48.9], [2.4, 49.0], [2.3, 48.9]]]]],
            // Accolades, crochets, guillemets et antislashs échappés dans les chaînes.
            ['type' => 'Feature', 'properties' => ['code' => '2A', 'nom' => 'Tricky {"[\\]}" \\\\ name'], 'geometry' => null],
        ];
        $json = json_encode([
            'type' => 'FeatureCollection',
            'crs' => ['type' => 'name', 'properties' => ['name' => 'urn:ogc:def:crs:OGC:1.3:CRS84']],
            'bbox' => [2.3, 48.9, 2.4, 49.0],
            'features' => $features,
        ]);

        $result = $this->read($json, $chunkSize);

        $this->assertSame(json_decode(json_encode($features), true), array_map(static fn (string $feature) => json_decode($feature, true, flags: JSON_THROW_ON_ERROR), $result));
    }

    public function testReadsEmptyFeatureCollection(): void
    {
        $this->assertSame([], $this->read('{"type":"FeatureCollection","features":[]}', 4));
    }

    public static function provideTruncatedJson(): array
    {
        return [
            'inside a feature' => ['{"type":"FeatureCollection","features":[{"type":"Feature"},{"type":"Feat'],
            'after a feature' => ['{"type":"FeatureCollection","features":[{"type":"Feature"},'],
            'inside a string' => ['{"type":"FeatureCollection","features":[{"type":"Feature"}],"name":"abc'],
        ];
    }

    /**
     * @dataProvider provideTruncatedJson
     */
    public function testThrowsWhenStreamIsTruncated(string $json): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unexpected end of GeoJSON stream');

        $this->read($json, 4);
    }

    public function testThrowsWhenStreamCannotBeRead(): void
    {
        $wrapper = new class {
            public $context;

            public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
            {
                return true;
            }

            public function stream_read(int $count): false
            {
                return false;
            }

            public function stream_eof(): bool
            {
                return false;
            }
        };
        stream_wrapper_register('geojsonfailing', $wrapper::class);

        try {
            $stream = fopen('geojsonfailing://features', 'r');

            $this->expectException(\RuntimeException::class);
            $this->expectExceptionMessage('Could not read GeoJSON stream');

            iterator_to_array((new GeoJsonFeatureStreamReader())->read($stream));
        } finally {
            stream_wrapper_unregister('geojsonfailing');
        }
    }
}
