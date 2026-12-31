<?php

declare(strict_types=1);

namespace Survos\Blend;

use Survos\BakuContracts\Inventory\Collection;
use Survos\BakuContracts\Inventory\Datablock;
use Survos\BakuContracts\Inventory\IdCode;
use Survos\BakuContracts\Inventory\Image;
use Survos\BakuContracts\Inventory\Inventory;
use Survos\BakuContracts\Inventory\Library;
use Survos\BakuContracts\Inventory\ObjectEntry;
use Survos\BakuContracts\Inventory\SceneEntry;

/**
 * Reads a .blend into an Inventory without Blender: every data block by type, linked libraries and whether their files
 * exist, images and whether they are packed or found, collections, objects with their saved transforms, and scenes.
 *
 *     $inventory = (new BlendReader())->inventory('/path/scene.blend');
 *     foreach ($inventory->missingImages() as $image) { echo $image->path, "\n"; }
 *
 * Relative paths ("//textures/wood.png") are resolved against the file's directory to set `found`.
 */
final class BlendReader
{
    public const OBJECT_TYPES = [
        0 => 'EMPTY', 1 => 'MESH', 2 => 'CURVE', 3 => 'SURFACE', 4 => 'FONT', 5 => 'META', 10 => 'LIGHT', 11 => 'CAMERA',
        12 => 'SPEAKER', 13 => 'LIGHT_PROBE', 22 => 'LATTICE', 25 => 'ARMATURE', 26 => 'GPENCIL', 27 => 'CURVES',
        28 => 'POINTCLOUD', 29 => 'VOLUME', 30 => 'GREASEPENCIL',
    ];

    public const IMAGE_SOURCES = [1 => 'FILE', 2 => 'SEQUENCE', 3 => 'MOVIE', 4 => 'GENERATED', 5 => 'VIEWER', 6 => 'TILED'];

    /**
     * @param bool $followLibraries open each linked library that exists and add what this file links from it (the
     *                              linked collections and objects, their child collections, mesh and material data),
     *                              as Blender does when it loads the file. A .blend stores only a stand-in for each
     *                              directly linked data block.
     */
    public function __construct(
        private readonly string $zstd = 'zstd',
        private readonly bool $includeUi = false,
        private readonly bool $hash = true,
        private readonly bool $followLibraries = true,
        private readonly bool $useExtension = true,
    ) {
    }

    public function open(string $path): BlendFile
    {
        return BlendFile::open($path, zstd: $this->zstd, useExtension: $this->useExtension);
    }

    /** @var array<string, Inventory> libraries already read by this reader, by realpath and mtime */
    private array $libraryCache = [];

    /** @param array<string, true> $visiting realpaths being read, so libraries that link each other stop */
    public function inventory(string|BlendFile $file, array $visiting = []): Inventory
    {
        $file = \is_string($file) ? $this->open($file) : $file;
        $visiting[(string) realpath($file->path)] = true;
        $dir = \dirname((string) realpath($file->path));

        // Libraries first: other blocks name them by address.
        $libraries = [];
        $libByAddress = [];
        foreach ($file->blocks as $b) {
            if ('LI' === $b->code && null !== ($v = $file->view($b))) {
                $name = self::idName($v);
                $path = (string) $v->string('filepath', 'name');
                $resolved = IdCode::resolve($path, $dir);
                $libByAddress[$b->old] = $name;
                $libraries[$name] = ['name' => $name, 'path' => $path, 'resolved' => $resolved, 'found' => null === $resolved ? null : is_file($resolved), 'linked' => []];
            }
        }

        $datablocks = $objects = $images = $collections = $scenes = [];
        $counts = [];
        $nameAt = [];   // block address => "OB:Name"
        foreach ($file->blocks as $b) {
            if (!$b->isId() || 'LI' === $b->code) {
                continue;
            }
            $v = $file->view($b);
            $id = 'ID' === $b->code || 'ID' === $v?->type() ? $v : $v?->struct('id');
            if (null === $id) {
                continue;
            }
            $full = (string) $id->string('name');
            $code = substr($full, 0, 2);
            $type = IdCode::type($code);
            if (!$this->includeUi && \in_array($type, IdCode::UI_TYPES, true)) {
                continue;
            }
            $name = substr($full, 2);
            $library = $libByAddress[$id->pointer('lib')] ?? null;
            $datablocks[] = new Datablock($type, $code, $name, $library);
            $counts[$type] = ($counts[$type] ?? 0) + 1;
            $nameAt[$b->old] = "$code:$name";
            if (null !== $library) {
                $libraries[$library]['linked'][] = "$code:$name";
            }
        }

        foreach ($file->blocks as $b) {
            if ('ID' === $b->code || null === ($v = $file->view($b))) {
                continue;
            }
            $library = $libByAddress[$v->struct('id')?->pointer('lib') ?? 0] ?? null;
            switch ($b->code) {
                case 'OB':
                    $objects[] = $this->object($file, $v, $nameAt, $library);
                    break;
                case 'IM':
                    $path = (string) $v->string('filepath', 'name');
                    $packed = 0 !== $v->pointer('packedfile') || [] !== $v->list('packedfiles');
                    $resolved = '' === $path ? null : IdCode::resolve($path, $dir);
                    $source = self::IMAGE_SOURCES[$v->int('source') ?? 0] ?? null;
                    $images[] = new Image(self::idName($v), $path, $source, $packed, $resolved,
                        null === $resolved || 'GENERATED' === $source ? null : is_file($resolved), $library);
                    break;
                case 'GR':
                    $collections[] = self::collection($v, self::idName($v), $nameAt, $library);
                    break;
                case 'SC':
                    $scenes[] = $this->scene($file, $v, $nameAt);
                    break;
            }
        }
        if ($this->followLibraries) {
            foreach ($libraries as $name => $l) {
                if (true === $l['found'] && !isset($visiting[(string) realpath((string) $l['resolved'])]) && [] !== $l['linked']) {
                    $this->merge($this->library((string) $l['resolved'], $visiting), $name, $l['linked'], $datablocks, $counts, $collections, $objects);
                }
            }
        }
        foreach ($libraries as $name => $l) {
            $keys = [];
            foreach ($datablocks as $d) {
                if ($d->library === $name) {
                    $keys[] = $d->code.':'.$d->name;
                }
            }
            sort($keys);
            $libraries[$name]['linked'] = $keys;
        }
        ksort($counts);

        return new Inventory(
            source: $file->path,
            blenderVersion: $file->version,
            counts: $counts,
            libraries: array_map(static fn (array $l) => new Library($l['name'], $l['path'], $l['resolved'], $l['found'], $l['linked']), array_values($libraries)),
            scenes: $scenes,
            collections: $collections,
            objects: $objects,
            images: $images,
            datablocks: $datablocks,
            bytes: (int) filesize($file->path),
            sha256: $this->hash && 1 === \count($visiting) ? hash_file('sha256', $file->path) : null,
        );
    }

    /**
     * A linked library's inventory, read once per reader: in a production every shot links the same characters and
     * sets, and Sprite Fright's lighting file reaches them again through its animation file.
     *
     * @param array<string, true> $visiting
     */
    private function library(string $path, array $visiting): Inventory
    {
        $key = realpath($path).'@'.filemtime($path);

        return $this->libraryCache[$key] ??= $this->inventory($path, $visiting);
    }

    /**
     * Add to this inventory what it links from $library: the linked collections with their child collections, the
     * objects in them and the linked objects, plus those objects' data and materials, all marked with $library.
     *
     * @param list<string>      $linked      keys ("GR:Props") this file links from the library
     * @param list<Datablock>   $datablocks
     * @param array<string,int> $counts
     * @param list<Collection>  $collections
     * @param list<ObjectEntry> $objects
     */
    private function merge(Inventory $lib, string $library, array $linked, array &$datablocks, array &$counts, array &$collections, array &$objects): void
    {
        $localCollections = $localObjects = [];
        foreach ($lib->collections as $c) {
            if (null === $c->library) {
                $localCollections[$c->name] = $c;
            }
        }
        foreach ($lib->objects as $o) {
            if (null === $o->library) {
                $localObjects[$o->name] = $o;
            }
        }
        $wantCollections = $wantObjects = [];
        $queue = [];
        foreach ($linked as $key) {
            [$code, $name] = explode(':', $key, 2);
            if ('GR' === $code) {
                $queue[] = $name;
            } elseif ('OB' === $code) {
                $wantObjects[$name] = true;
            }
        }
        while (null !== ($name = array_shift($queue))) {
            if (isset($wantCollections[$name]) || !isset($localCollections[$name])) {
                continue;
            }
            $wantCollections[$name] = true;
            array_push($queue, ...$localCollections[$name]->children);
            foreach ($localCollections[$name]->objects as $o) {
                $wantObjects[$o] = true;
            }
        }
        $have = [];
        foreach ($datablocks as $d) {
            $have[$d->key()] = true;
        }
        $add = static function (string $code, string $name) use ($library, &$datablocks, &$counts, &$have): void {
            $d = new Datablock(IdCode::type($code), $code, $name, $library);
            if (!isset($have[$d->key()])) {
                $have[$d->key()] = true;
                $datablocks[] = $d;
                $counts[$d->type] = ($counts[$d->type] ?? 0) + 1;
            }
        };
        foreach (array_keys($wantCollections) as $name) {
            $c = $localCollections[$name];
            $collections[] = new Collection($c->name, $c->objects, $c->children, $library);
            $add('GR', $name);
        }
        foreach (array_keys($wantObjects) as $name) {
            if (null === ($o = $localObjects[$name] ?? null)) {
                continue;
            }
            $objects[] = new ObjectEntry($o->name, $o->type, $o->data, $o->parent, $o->location, $o->rotation, $o->scale, $o->materials, $library);
            $add('OB', $name);
            if (null !== $o->data) {
                [$code, $data] = explode(':', $o->data, 2);
                $add($code, $data);
            }
            foreach ($o->materials as $m) {
                $add('MA', $m);
            }
        }
    }

    /** @param array<int, string> $nameAt */
    private function object(BlendFile $file, StructView $v, array $nameAt, ?string $library): ObjectEntry
    {
        $data = $nameAt[$v->pointer('data')] ?? null;
        $materials = [];
        foreach ([$v, $v->follow('data')] as $owner) {
            if (null === $owner || [] !== $materials) {
                continue;
            }
            $n = (int) ($owner->int('totcol') ?? 0);
            $array = $file->at($owner->pointer('mat'));
            if ($n > 0 && null !== $array?->data) {
                foreach (array_values(unpack('q'.min($n, intdiv(\strlen($array->data), 8)), $array->data)) as $address) {
                    if (null !== ($m = $nameAt[$address] ?? null)) {
                        $materials[] = substr($m, 3);
                    }
                }
            }
        }

        return new ObjectEntry(
            name: self::idName($v),
            type: self::OBJECT_TYPES[$v->int('type') ?? -1] ?? 'UNKNOWN',
            data: $data,
            parent: self::short($nameAt[$v->pointer('parent')] ?? null),
            location: self::round($v->floats('loc') ?? [0.0, 0.0, 0.0]),
            rotation: self::round($v->floats('rot') ?? [0.0, 0.0, 0.0]),
            scale: self::round($v->floats('scale', 'size') ?? [1.0, 1.0, 1.0]),
            materials: $materials,
            library: $library,
        );
    }

    /** @param array<int, string> $nameAt */
    private static function collection(StructView $v, string $name, array $nameAt, ?string $library): Collection
    {
        $objects = $children = [];
        foreach ($v->list('gobject', 'CollectionObject') as $link) {
            if (null !== ($o = $nameAt[$link->pointer('ob')] ?? null)) {
                $objects[] = substr($o, 3);
            }
        }
        foreach ($v->list('children', 'CollectionChild') as $link) {
            if (null !== ($c = $nameAt[$link->pointer('collection')] ?? null)) {
                $children[] = substr($c, 3);
            }
        }

        return new Collection($name, $objects, $children, $library);
    }

    /** @param array<int, string> $nameAt */
    private function scene(BlendFile $file, StructView $v, array $nameAt): SceneEntry
    {
        $r = $v->struct('r');
        $fps = $r?->int('frs_sec');
        $base = $r?->float('frs_sec_base') ?: 1.0;
        $percent = $r?->int('size') ?: 100;
        $master = $v->follow('master_collection', 'Collection');
        $engine = $r?->string('engine');

        return new SceneEntry(
            name: self::idName($v),
            frameStart: $r?->int('sfra'),
            frameEnd: $r?->int('efra'),
            fps: null === $fps ? null : round($fps / $base, 3),
            width: null === $r ? null : (int) round(($r->int('xsch') ?? 0) * $percent / 100),
            height: null === $r ? null : (int) round(($r->int('ysch') ?? 0) * $percent / 100),
            camera: self::short($nameAt[$v->pointer('camera')] ?? null),
            world: self::short($nameAt[$v->pointer('world')] ?? null),
            engine: '' === $engine ? null : $engine,
            collection: null === $master ? null : self::collection($master, self::idName($v), $nameAt, null),
        );
    }

    private static function idName(StructView $v): string
    {
        return substr((string) ($v->struct('id')?->string('name') ?? $v->string('name')), 2);
    }

    private static function short(?string $key): ?string
    {
        return null === $key ? null : substr($key, 3);
    }

    /** @param list<float> $v @return list<float> */
    private static function round(array $v): array
    {
        return array_map(static fn (float $f) => 0.0 == $f ? 0.0 : round($f, 6), $v);
    }
}
