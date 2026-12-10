<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Country\France;

use App\Domain\Country\France\Collectivity;
use PHPUnit\Framework\TestCase;

final class CollectivityTest extends TestCase
{
    public function testGetters(): void
    {
        $collectivity = new Collectivity(
            type: 'departement',
            code: '93',
            name: 'Seine-Saint-Denis',
            geometry: '{"type":"Point","coordinates":[2.4,48.9]}',
        );

        $this->assertSame('departement', $collectivity->getType());
        $this->assertSame('93', $collectivity->getCode());
        $this->assertSame('Seine-Saint-Denis', $collectivity->getName());
        $this->assertSame('{"type":"Point","coordinates":[2.4,48.9]}', $collectivity->getGeometry());
    }
}
