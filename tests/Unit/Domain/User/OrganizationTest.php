<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\User;

use App\Domain\Organization\Enum\OrganizationCodeTypeEnum;
use App\Domain\Organization\Establishment\Establishment;
use App\Domain\User\Organization;
use PHPUnit\Framework\TestCase;

final class OrganizationTest extends TestCase
{
    public function testGetters(): void
    {
        $date = new \DateTimeImmutable('2024-05-07');
        $establishment = $this->createMock(Establishment::class);
        $establishment->method('__toString')->willReturn('1 rue de la mairie, 44260 Savenay');

        $organization = (new Organization('6598fd41-85cb-42a6-9693-1bc45f4dd392'))
            ->setCreatedAt($date)
            ->setName('Mairie de Savenay')
            ->setSiret('22930008201453')
            ->setLogo('/path/to/logo.jpg')
            ->setGeometry('geometry')
            ->setUpdatedAt($date);

        $this->assertSame('N/A', $organization->getCodeWithType());
        $this->assertNull($organization->getDepartmentCodeWithName());
        $this->assertNull($organization->getDepartmentCode());
        $this->assertNull($organization->getDepartmentName());
        $this->assertNull($organization->getEstablishment());
        $this->assertSame([], $organization->getPerimeterDepartmentCodes());

        $organization
            ->setCode('44260')
            ->setCodeType(OrganizationCodeTypeEnum::INSEE->value)
            ->setDepartmentCode('44')
            ->setDepartmentName('Loire-Atlantique')
            ->setEstablishment($establishment);

        $this->assertSame('6598fd41-85cb-42a6-9693-1bc45f4dd392', $organization->getUuid());
        $this->assertEquals($date, $organization->getCreatedAt());
        $this->assertSame('Mairie de Savenay', $organization->getName());
        $this->assertSame('22930008201453', $organization->getSiret());
        $this->assertSame('Mairie de Savenay', (string) $organization);
        $this->assertSame('/path/to/logo.jpg', $organization->getLogo());
        $this->assertSame($date, $organization->getUpdatedAt());
        $this->assertSame('44260', $organization->getCode());
        $this->assertSame(OrganizationCodeTypeEnum::INSEE->value, $organization->getCodeType());
        $this->assertSame('geometry', $organization->getGeometry());
        $this->assertSame('44260 (insee)', $organization->getCodeWithType());
        $this->assertSame('Loire-Atlantique (44)', $organization->getDepartmentCodeWithName());
        $this->assertSame('44', $organization->getDepartmentCode());
        $this->assertSame('Loire-Atlantique', $organization->getDepartmentName());
        $this->assertSame($establishment, $organization->getEstablishment());
        $this->assertSame('1 rue de la mairie, 44260 Savenay', $organization->getEstablishmentAddress());
    }

    public function testPerimeterDepartmentCodes(): void
    {
        $organization = new Organization('6598fd41-85cb-42a6-9693-1bc45f4dd392');

        // Codes triés et dédoublonnés, quel que soit l'ordre de saisie
        $organization->setPerimeterDepartmentCodes(['66', '09', '2A', '31', '09']);
        $this->assertSame(['09', '2A', '31', '66'], $organization->getPerimeterDepartmentCodes());

        $organization->setPerimeterDepartmentCodes([]);
        $this->assertSame([], $organization->getPerimeterDepartmentCodes());
    }

    public function testDir(): void
    {
        $organization = (new Organization('6598fd41-85cb-42a6-9693-1bc45f4dd392'))
            ->setCode('76')
            ->setCodeType(OrganizationCodeTypeEnum::REGION->value)
            ->setPerimeterDepartmentCodes(['31', '09']);

        $this->assertFalse($organization->isDir());
        $this->assertSame('76 (region)', $organization->getCodeWithType());

        // Une DIR est décrite par ses départements, et non par un code territorial
        $organization->setCodeType(OrganizationCodeTypeEnum::DIR->value);
        $this->assertTrue($organization->isDir());
        $this->assertSame('09, 31 (dir)', $organization->getCodeWithType());

        $organization->setPerimeterDepartmentCodes([]);
        $this->assertSame('N/A', $organization->getCodeWithType());
    }
}
