<?php

declare(strict_types=1);

namespace App\Application\Exception;

/**
 * Panne technique du géocodage (service ou base indisponible, réponse inexploitable...),
 * par opposition à une donnée introuvable : la même requête peut aboutir plus tard.
 */
final class GeocodingUnavailableException extends GeocodingFailureException
{
}
