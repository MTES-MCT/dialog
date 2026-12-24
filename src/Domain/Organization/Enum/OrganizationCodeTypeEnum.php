<?php

declare(strict_types=1);

namespace App\Domain\Organization\Enum;

enum OrganizationCodeTypeEnum: string
{
    case INSEE = 'insee';
    case EPCI = 'epci';
    case REGION = 'region';
    case DEPARTMENT = 'departement';
    // Direction interdépartementale des routes : pas de code territorial, son périmètre est une liste de départements
    case DIR = 'dir';
}
