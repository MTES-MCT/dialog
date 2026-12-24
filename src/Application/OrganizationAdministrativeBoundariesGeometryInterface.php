<?php

declare(strict_types=1);

namespace App\Application;

interface OrganizationAdministrativeBoundariesGeometryInterface
{
    public function findByCodes(string $code, string $codeType): string;

    /**
     * Contour formé par la réunion de plusieurs départements.
     *
     * @param string[] $departmentCodes
     */
    public function findByDepartmentCodes(array $departmentCodes): string;
}
