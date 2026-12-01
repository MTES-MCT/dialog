<?php

declare(strict_types=1);

namespace App\Tests\Integration\Infrastructure\Persistence\Doctrine\PostGIS\Functions;

use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

final class ST_ApproximateMedialAxisTest extends KernelTestCase
{
    public function testGetSql(): void
    {
        $entityManager = static::getContainer()->get(EntityManagerInterface::class);

        $sql = $entityManager
            ->createQuery('SELECT ST_ApproximateMedialAxis(l.geometry) FROM App\Domain\Regulation\Location\Location l')
            ->getSQL();

        $this->assertMatchesRegularExpression('/^SELECT ST_ApproximateMedialAxis\(\w+\.geometry\) AS \w+ FROM location \w+$/', $sql);
    }
}
