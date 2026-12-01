<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Persistence\Doctrine\Event;

use App\Infrastructure\Persistence\Doctrine\Event\CustomIndexesSchemaListener;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Tools\Event\GenerateSchemaEventArgs;
use PHPUnit\Framework\TestCase;

final class CustomIndexesSchemaListenerTest extends TestCase
{
    private function dispatch(Schema $schema): void
    {
        $args = new GenerateSchemaEventArgs($this->createStub(EntityManagerInterface::class), $schema);
        (new CustomIndexesSchemaListener())->postGenerateSchema($args);
    }

    public function testAddsCustomIndex(): void
    {
        $schema = new Schema();
        $schema->createTable('fr_city')->addColumn('departement', 'string');

        $this->dispatch($schema);

        $table = $schema->getTable('fr_city');
        $this->assertTrue($table->hasIndex('idx_fr_city_name_departement'));
        $this->assertSame(['departement'], $table->getIndex('idx_fr_city_name_departement')->getColumns());
    }

    public function testSkipsMissingTable(): void
    {
        $schema = new Schema();

        $this->dispatch($schema);

        $this->assertFalse($schema->hasTable('fr_city'));
    }
}
