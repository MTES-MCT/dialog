<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Adapter;

use App\Application\IdFactoryInterface;
use App\Infrastructure\Adapter\Storage;
use League\Flysystem\FilesystemOperator;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\File\UploadedFile;

final class StorageTest extends TestCase
{
    public function testWriteUsesRandomNameAndExtensionGuessedFromContent(): void
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'upload');
        // Minimal valid PDF content, uploaded with a misleading client name.
        file_put_contents($tmpFile, "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n");
        $file = new UploadedFile($tmpFile, '../../evil.php', 'application/x-php', null, true);

        $idFactory = $this->createMock(IdFactoryInterface::class);
        $idFactory
            ->expects(self::once())
            ->method('make')
            ->willReturn('0193ab5c-1234-7000-8000-000000000000');

        $filesystemOperator = $this->createMock(FilesystemOperator::class);
        $filesystemOperator
            ->expects(self::once())
            ->method('write')
            ->with('regulationOrder/abc/0193ab5c-1234-7000-8000-000000000000.pdf', $this->anything(), $this->anything());

        $storage = new Storage($filesystemOperator, '/path/to/medias', $idFactory);

        try {
            $this->assertSame(
                'regulationOrder/abc/0193ab5c-1234-7000-8000-000000000000.pdf',
                $storage->write('regulationOrder/abc', $file),
            );
        } finally {
            @unlink($tmpFile);
        }
    }

    public function testWriteIgnoresClientExtensionWhenContentIsUnrecognized(): void
    {
        $tmpFile = tempnam(sys_get_temp_dir(), 'upload');
        file_put_contents($tmpFile, random_bytes(64));
        $file = new UploadedFile($tmpFile, 'logo.png', 'image/png', null, true);

        $idFactory = $this->createMock(IdFactoryInterface::class);
        $idFactory->method('make')->willReturn('0193ab5c-1234-7000-8000-000000000000');

        $filesystemOperator = $this->createMock(FilesystemOperator::class);
        $storage = new Storage($filesystemOperator, '/path/to/medias', $idFactory);

        try {
            $this->assertSame('organizations/0193ab5c-1234-7000-8000-000000000000.bin', $storage->write('organizations', $file));
        } finally {
            @unlink($tmpFile);
        }
    }

    public function testDelete(): void
    {
        $filesystemOperator = $this->createMock(FilesystemOperator::class);
        $filesystemOperator
            ->expects(self::once())
            ->method('has')
            ->with('logo.jpeg')
            ->willReturn(true);
        $filesystemOperator
            ->expects(self::once())
            ->method('delete')
            ->with('logo.jpeg');

        $storage = new Storage($filesystemOperator, '/path/to/medias', $this->createMock(IdFactoryInterface::class));
        $storage->delete('logo.jpeg');
    }

    public function testGet(): void
    {
        $filesystemOperator = $this->createMock(FilesystemOperator::class);
        $storage = new Storage($filesystemOperator, '/path/to/medias', $this->createMock(IdFactoryInterface::class));

        $this->assertSame('/path/to/medias/logo.jpeg', $storage->getUrl('logo.jpeg'));
    }

    public function testRead(): void
    {
        $filesystemOperator = $this->createMock(FilesystemOperator::class);
        $storage = new Storage($filesystemOperator, '/path/to/medias', $this->createMock(IdFactoryInterface::class));

        $filesystemOperator
            ->expects(self::once())
            ->method('has')
            ->with('logo.jpeg')
            ->willReturn(true);

        $filesystemOperator
            ->expects(self::once())
            ->method('read')
            ->willReturn('logoResource');

        $this->assertSame('logoResource', $storage->read('logo.jpeg'));
    }

    public function testReadFileNotFound(): void
    {
        $filesystemOperator = $this->createMock(FilesystemOperator::class);
        $storage = new Storage($filesystemOperator, '/path/to/medias', $this->createMock(IdFactoryInterface::class));

        $filesystemOperator
            ->expects(self::once())
            ->method('has')
            ->with('logo.jpeg')
            ->willReturn(false);

        $filesystemOperator
            ->expects(self::never())
            ->method('read');

        $this->assertNull($storage->read('logo.jpeg'));
    }

    public function testGetMimeType(): void
    {
        $filesystemOperator = $this->createMock(FilesystemOperator::class);
        $storage = new Storage($filesystemOperator, '/path/to/medias', $this->createMock(IdFactoryInterface::class));

        $filesystemOperator
            ->expects(self::once())
            ->method('has')
            ->with('logo.jpeg')
            ->willReturn(true);

        $filesystemOperator
            ->expects(self::once())
            ->method('mimeType')
            ->willReturn('image/jpeg');

        $this->assertSame('image/jpeg', $storage->getMimeType('logo.jpeg'));
    }

    public function testGetMimeTypeFileNotFound(): void
    {
        $filesystemOperator = $this->createMock(FilesystemOperator::class);
        $storage = new Storage($filesystemOperator, '/path/to/medias', $this->createMock(IdFactoryInterface::class));

        $filesystemOperator
            ->expects(self::once())
            ->method('has')
            ->with('logo.jpeg')
            ->willReturn(false);

        $filesystemOperator
            ->expects(self::never())
            ->method('mimeType');

        $this->assertNull($storage->getMimeType('logo.jpeg'));
    }

    public function testCantDelete(): void
    {
        $filesystemOperator = $this->createMock(FilesystemOperator::class);
        $filesystemOperator
            ->expects(self::once())
            ->method('has')
            ->with('logo.jpeg')
            ->willReturn(false);
        $filesystemOperator
            ->expects(self::never())
            ->method('delete');

        $storage = new Storage($filesystemOperator, '/path/to/medias', $this->createMock(IdFactoryInterface::class));
        $storage->delete('logo.jpeg');
    }
}
