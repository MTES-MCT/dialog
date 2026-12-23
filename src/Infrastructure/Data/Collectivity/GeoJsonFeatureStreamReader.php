<?php

declare(strict_types=1);

namespace App\Infrastructure\Data\Collectivity;

/**
 * Lit les entités (features) d'une FeatureCollection GeoJSON en flux, sans charger tout
 * le document en mémoire : les fichiers de contours (communes notamment) pèsent plusieurs
 * dizaines de Mo et tiennent sur une seule ligne.
 */
final class GeoJsonFeatureStreamReader
{
    public function __construct(
        private readonly int $chunkSize = 1024 * 1024,
    ) {
    }

    /**
     * @param resource $stream
     *
     * @return \Generator<string> le JSON brut de chaque entité
     */
    public function read($stream): \Generator
    {
        // Profondeur d'imbrication ('{' ou '[') : une entité est un objet ouvert à la profondeur 2
        // dans un tableau, c'est-à-dire directement dans le tableau "features" de l'objet racine
        // (et non dans un objet de premier niveau comme "crs").
        $depth = 0;
        $isTopLevelArray = false;
        $inString = false;
        // Caractère échappé (« \" » par ex.) coupé entre deux blocs : il est sauté au bloc suivant.
        $skipNextChar = false;
        $feature = null;

        while (!feof($stream)) {
            $chunk = fread($stream, $this->chunkSize);

            if ($chunk === false) {
                throw new \RuntimeException('Could not read GeoJSON stream');
            }

            $length = \strlen($chunk);
            $featureStart = $feature !== null ? 0 : null;
            $i = $skipNextChar ? 1 : 0;
            $skipNextChar = false;

            while ($i < $length) {
                if ($inString) {
                    // Saute directement au prochain guillemet ou échappement.
                    $i += strcspn($chunk, '"\\', $i);

                    if ($i >= $length) {
                        break;
                    }

                    if ($chunk[$i] === '\\') {
                        $i += 2;
                        $skipNextChar = $i > $length;
                        continue;
                    }

                    $inString = false;
                    ++$i;
                    continue;
                }

                $i += strcspn($chunk, '"{}[]', $i);

                if ($i >= $length) {
                    break;
                }

                $char = $chunk[$i];

                if ($char === '"') {
                    $inString = true;
                } elseif ($char === '{' || $char === '[') {
                    if ($depth === 1) {
                        $isTopLevelArray = $char === '[';
                    } elseif ($char === '{' && $depth === 2 && $isTopLevelArray) {
                        $feature = '';
                        $featureStart = $i;
                    }
                    ++$depth;
                } else {
                    --$depth;

                    if ($depth === 2 && $feature !== null) {
                        yield $feature . substr($chunk, $featureStart, $i - $featureStart + 1);
                        $feature = null;
                        $featureStart = null;
                    }
                }

                ++$i;
            }

            if ($feature !== null) {
                $feature .= substr($chunk, $featureStart);
            }
        }

        // Flux tronqué (téléchargement interrompu…) : on échoue pour que l'import soit annulé
        // plutôt que de remplacer les contours existants par une liste incomplète.
        if ($depth !== 0 || $inString) {
            throw new \RuntimeException('Unexpected end of GeoJSON stream');
        }
    }
}
