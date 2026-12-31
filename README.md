# survos/blend

Read Blender `.blend` files in PHP, with no Blender installed and nothing in the file run. The reader streams the
file, decodes it with the struct catalog the file carries (its DNA), and returns a `survos/baku-contracts` Inventory:
every data block by type, linked libraries and whether their files exist, images (packed, generated or missing),
collections, objects with their saved transforms and materials, and scenes.

```php
use Survos\Blend\BlendReader;
use Survos\BakuContracts\Inventory\Provenance;

$inventory = (new BlendReader())->inventory('/path/stage.blend');

echo $inventory->blenderVersion;                 // "5.3"
print_r($inventory->counts);                     // ['Camera' => 1, 'Image' => 2, 'Object' => 2, ...]
foreach ($inventory->missingImages() as $image) {
    echo "missing: {$image->path} (looked for {$image->resolved})\n";
}
foreach ($inventory->libraries as $lib) {
    printf("%s %s, %d data blocks\n", $lib->path, $lib->found ? 'found' : 'MISSING', count($lib->linked));
}

// Where it came from is kept beside the inventory, not in the file. sha256 is computed by the reader.
$inventory = $inventory->withProvenance(new Provenance(sourceUrl: 'https://...', license: 'CC-BY-4.0', author: '...'));
file_put_contents('stage.inventory.json', json_encode($inventory->toArray(), JSON_PRETTY_PRINT));
```

## What it reads

- **Files:** Blender 2.5 to 5.3 and later, both header forms (`BLENDER-v279` and Blender 5's `BLENDER17-01v0503` with
  64-bit block headers), plain, gzip (Blender 2.x) or Zstandard (3.0 and later). Zstandard is read through the
  [zstd extension](https://github.com/kjdev/php-ext-zstd) when it is loaded (`pie install kjdev/zstd`), and otherwise
  through the `zstd` command (`brew install zstd`, `apt install zstd`), both as a stream. The extension is about 10%
  faster and needs no separate process; the results are the same.
- **Memory:** mesh, image and cache arrays are skipped while streaming. Tumble (14 MB, 123 MB unpacked, 160
  objects) reads in 0.06 s and 12 MB; Escort (119 MB, 328,000 blocks, 1,352 objects) in 0.2 s and 58 MB.
- **Linked libraries:** a `.blend` stores only a stand-in for each data block it links. With `followLibraries` (the
  default) the reader opens each library that exists and adds the linked collections, their objects, and those
  objects' meshes and materials, as Blender does when it loads the file. Relative paths (`//props.blend`) resolve
  against the file's directory. Each library is read once per reader, so a Sprite Fright shot (35 linked libraries, 2,687
  objects, Blender 3.1) reads in 2 s.
- **Saved state, not evaluated:** transforms are as saved. Modifiers, constraints, drivers and animation are not
  applied, and Blender saves every user count as 0. For the scene as it is, ask a running Baku session:
  `survos/baku`'s `Baku::inventory()` returns the same Inventory. On Tumble and Escort the two agree except for
  animated objects, whose session transform is the current frame's.

## Lower level

`BlendFile::open()` gives the header, the blocks and the DNA. `$file->view($block)` reads a struct by field name,
trying old names too, because files keep Blender's original field names (`Object.size` for scale, `Image.name` for
the file path):

```php
$file = Survos\Blend\BlendFile::open('/path/scene.blend', maxDataBytes: 1 << 20);
foreach ($file->blocks as $block) {
    if ('OB' === $block->code) {
        $object = $file->view($block);
        $name = substr((string) $object->struct('id')?->string('name'), 2);
        $scale = $object->floats('scale', 'size');
        $mesh = $object->follow('data');            // the struct the pointer names
    }
}
```

Tests read two small fixtures saved by Baku: `props.blend` (a crate) and `stage.blend`, which links it.
