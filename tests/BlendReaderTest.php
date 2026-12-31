<?php

declare(strict_types=1);

namespace Survos\Blend\Tests;

use PHPUnit\Framework\TestCase;
use Survos\BakuContracts\Inventory\Provenance;
use Survos\Blend\BlendError;
use Survos\Blend\BlendFile;
use Survos\Blend\BlendReader;

/**
 * The fixtures were saved by Baku 0.7.5 (Blender 5.3, Zstandard): props.blend holds a Props collection with a Crate
 * (location 1,2,0.5, scale 2, material Wood); stage.blend links Props from it, adds a Front camera and two images, a
 * Poster whose file is missing and a generated Swatch.
 */
final class BlendReaderTest extends TestCase
{
    private const FIXTURES = __DIR__.'/Fixtures';

    protected function setUp(): void
    {
        if (!\extension_loaded('zstd') && null === shell_exec('command -v zstd')) {
            self::markTestSkipped('Neither ext-zstd nor the zstd command is installed');
        }
    }

    public function testHeaderAndBlocks(): void
    {
        $file = BlendFile::open(self::FIXTURES.'/props.blend');
        self::assertSame('5.3', $file->version);
        self::assertSame('zstd', $file->compression);
        self::assertSame(8, $file->pointerSize);
        self::assertNotNull($file->dna->structIndex('Object'));
        self::assertArrayHasKey('loc', $file->dna->layout((int) $file->dna->structIndex('Object')));
    }

    public function testInventoryOfALibrary(): void
    {
        $inv = (new BlendReader())->inventory(self::FIXTURES.'/props.blend');
        $crate = $inv->object('Crate');
        self::assertNotNull($crate);
        self::assertSame('MESH', $crate->type);
        self::assertSame('ME:Crate', $crate->data);
        self::assertSame([1.0, 2.0, 0.5], $crate->location);
        self::assertSame([2.0, 2.0, 2.0], $crate->scale);
        self::assertSame(['Wood'], $crate->materials);
        self::assertSame(['Crate'], $inv->collections[0]->objects);
        self::assertSame(64, \strlen((string) $inv->sha256));
    }

    public function testLinkedLibraryIsFollowed(): void
    {
        $inv = (new BlendReader())->inventory(self::FIXTURES.'/stage.blend');
        self::assertCount(1, $inv->libraries);
        $lib = $inv->libraries[0];
        self::assertSame('//props.blend', $lib->path);
        self::assertTrue($lib->found);
        self::assertSame(['GR:Props', 'MA:Wood', 'ME:Crate', 'OB:Crate'], $lib->linked);

        $scene = $inv->scenes[0];
        self::assertSame([1, 48], [$scene->frameStart, $scene->frameEnd]);
        self::assertSame('Front', $scene->camera);
        self::assertSame(['Front'], $scene->collection?->objects);
        self::assertSame(['Props'], $scene->collection?->children);

        $linkedCrate = array_values(array_filter($inv->objects, static fn ($o) => 'Crate' === $o->name))[0];
        self::assertSame('props.blend', $linkedCrate->library);
        self::assertSame(['Wood'], $linkedCrate->materials);
        self::assertSame(['Camera' => 1, 'Collection' => 1, 'Image' => 2, 'Material' => 1, 'Mesh' => 1, 'Object' => 2, 'Scene' => 1, 'World' => 1], $inv->counts);
    }

    public function testWithoutFollowingOnlyTheStandInsAreListed(): void
    {
        $inv = (new BlendReader(followLibraries: false))->inventory(self::FIXTURES.'/stage.blend');
        self::assertSame(['GR:Props', 'OB:Crate'], $inv->libraries[0]->linked);
        self::assertNull($inv->object('Crate'));
    }

    public function testMissingImagesAndGeneratedOnes(): void
    {
        $inv = (new BlendReader())->inventory(self::FIXTURES.'/stage.blend');
        $missing = $inv->missingImages();
        self::assertCount(1, $missing);
        self::assertSame('Poster', $missing[0]->name);
        self::assertSame('//textures/poster.png', $missing[0]->path);
        self::assertSame(self::FIXTURES.'/textures/poster.png', $missing[0]->resolved);
        $swatch = array_values(array_filter($inv->images, static fn ($i) => 'Swatch' === $i->name))[0];
        self::assertSame('GENERATED', $swatch->source);
        self::assertNull($swatch->found);
    }

    public function testRoundTripAndProvenance(): void
    {
        $inv = (new BlendReader())->inventory(self::FIXTURES.'/stage.blend')
            ->withProvenance(new Provenance(sourceUrl: 'https://example.org/stage', license: 'CC0-1.0'));
        $again = \Survos\BakuContracts\Inventory\Inventory::fromArray(json_decode((string) json_encode($inv->toArray()), true));
        self::assertEquals($inv, $again);
        self::assertTrue($again->provenance?->isUnrestricted());
    }

    public function testExtensionAndCommandReadTheSame(): void
    {
        if (!\extension_loaded('zstd') || null === shell_exec('command -v zstd')) {
            self::markTestSkipped('Needs both ext-zstd and the zstd command');
        }
        $ext = (new BlendReader(useExtension: true))->inventory(self::FIXTURES.'/stage.blend');
        $cmd = (new BlendReader(useExtension: false))->inventory(self::FIXTURES.'/stage.blend');
        self::assertEquals($ext, $cmd);
    }

    public function testNotABlend(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'blend');
        file_put_contents($path, "scenes/867aa8e6.blend\n");
        try {
            $this->expectException(BlendError::class);
            BlendFile::open($path);
        } finally {
            unlink($path);
        }
    }
}
