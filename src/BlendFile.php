<?php

declare(strict_types=1);

namespace Survos\Blend;

/**
 * A .blend read as a stream: plain, gzip (Blender up to 2.9x) or Zstandard (3.0 and later). Zstandard uses the zstd
 * extension's compress.zstd:// stream when it is loaded (pie install kjdev/zstd), and otherwise the `zstd` command. Both header forms are read: the classic 12-byte one ("BLENDER-v405") and the
 * large one from Blender 5 ("BLENDER17-01v0503", 32-byte block headers with 64-bit lengths).
 *
 * Data blocks (code DATA: arrays and structs that hang off an ID) keep their bytes only up to $maxDataBytes; ID
 * blocks keep theirs up to $maxBlockBytes. Mesh, image and cache arrays are big DATA blocks an inventory doesn't need,
 * so a 1 GB scene reads in a few tens of MB. Pass a larger $maxDataBytes to follow more. The DNA block is always kept.
 */
final class BlendFile
{
    public const GZIP = "\x1f\x8b";
    public const ZSTD = "\x28\xb5\x2f\xfd";

    public private(set) string $version;
    public private(set) int $pointerSize;
    public private(set) bool $littleEndian;
    public private(set) string $compression;
    public private(set) Dna $dna;
    /** @var list<Block> every block except DATA blocks (IDs and file-level blocks such as REND and GLOB) */
    public array $blocks = [];
    /** @var array<int, Block> memory address when saved => ID block */
    private array $byAddress = [];
    /**
     * @var array<int, string> address => a kept DATA block as one string: struct index and count (two u32), then its
     *                         bytes. One string per block, not an object: Escort has 325,000 of them.
     */
    private array $data = [];
    /** How many DATA blocks the file has, kept or not. */
    public int $dataBlocks = 0;

    private function __construct(public readonly string $path)
    {
    }

    /**
     * @param string $zstd         the zstd command, used when the extension isn't loaded or $useExtension is false
     * @param bool   $useExtension read Zstandard through ext-zstd when it is loaded
     */
    public static function open(string $path, int $maxBlockBytes = 1 << 20, int $maxDataBytes = 2048, string $zstd = 'zstd', bool $useExtension = true): self
    {
        if (!is_file($path)) {
            throw new BlendError("No such file: $path");
        }
        $file = new self($path);
        $head = (string) file_get_contents($path, false, null, 0, 4);
        [$stream, $proc, $file->compression] = match (true) {
            str_starts_with($head, self::ZSTD) && $useExtension && \extension_loaded('zstd') => [fopen('compress.zstd://'.$path, 'rb'), null, 'zstd'],
            str_starts_with($head, self::ZSTD) => self::zstd($path, $zstd),
            str_starts_with($head, self::GZIP) => [fopen('compress.zlib://'.$path, 'rb'), null, 'gzip'],
            default => [fopen($path, 'rb'), null, 'none'],
        };
        try {
            $file->read($stream, $maxBlockBytes, $maxDataBytes);
        } finally {
            fclose($stream);
            if (null !== $proc) {
                proc_close($proc);
            }
        }

        return $file;
    }

    /** The block saved at $address: an ID block, or a kept DATA block (null when it was over the size limit). */
    public function at(int $address): ?Block
    {
        if (0 === $address) {
            return null;
        }
        if (isset($this->data[$address])) {
            [, $sdna, $count] = unpack('V2', $this->data[$address]);
            $bytes = substr($this->data[$address], 8);

            return new Block('DATA', $sdna, $address, \strlen($bytes), $count, $bytes);
        }

        return $this->byAddress[$address] ?? null;
    }

    /** Read one struct of $block's type (or $type) from $block's bytes at struct $index. */
    public function view(Block $block, int $index = 0, ?string $type = null): ?StructView
    {
        if (null === $block->data) {
            return null;
        }
        $struct = null !== $type ? $this->dna->structIndex($type) : $block->sdna;
        if (null === $struct) {
            return null;
        }
        $size = $this->dna->sizes[$this->dna->structs[$struct][0]];

        return new StructView($this, $struct, $block->data, $index * $size);
    }

    /** @return array{resource, resource, string} */
    private static function zstd(string $path, string $zstd): array
    {
        $proc = proc_open([$zstd, '-dcq', $path], [1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (!\is_resource($proc)) {
            throw new BlendError("Can't run $zstd to decompress $path (brew install zstd, or apt install zstd)");
        }

        return [$pipes[1], $proc, 'zstd'];
    }

    /** @param resource $s */
    private function read($s, int $max, int $maxData): void
    {
        $magic = self::exact($s, 7);
        if ('BLENDER' !== $magic) {
            throw new BlendError("$this->path is not a .blend (no BLENDER header)");
        }
        $next = self::exact($s, 5);
        if (ctype_digit(substr($next, 0, 2))) {
            // Large header: BLENDER + header size (17) + "-" + format (01) + "v"/"V" + four-digit version.
            $rest = self::exact($s, (int) substr($next, 0, 2) - 12);
            $all = $next.$rest;
            $this->pointerSize = 8;
            $this->littleEndian = 'v' === $all[5];
            $this->version = ltrim(substr($all, 6, 2), '0').'.'.(int) substr($all, 8, 2);
            $large = true;
        } else {
            $this->pointerSize = '_' === $next[0] ? 4 : 8;
            $this->littleEndian = 'v' === $next[1];
            $this->version = $next[2].'.'.(int) substr($next, 3, 2);
            $large = false;
        }
        if (!$this->littleEndian) {
            throw new BlendError("$this->path is big-endian; only little-endian files are read");
        }
        $headSize = $large ? 32 : (8 === $this->pointerSize ? 24 : 20);
        $dna = null;
        while (true) {
            $h = fread($s, $headSize);
            if (false === $h || \strlen($h) < $headSize) {
                $h .= self::exact($s, $headSize - \strlen((string) $h));
            }
            $code = rtrim(substr($h, 0, 4), "\0");
            if ($large) {
                $u = unpack('Vsdna/Pold/Plen/Pnr', $h, 4);
            } elseif (8 === $this->pointerSize) {
                $u = unpack('Vlen/Pold/Vsdna/Vnr', $h, 4);
            } else {
                $u = unpack('Vlen/Vold/Vsdna/Vnr', $h, 4);
            }
            if ('ENDB' === $code) {
                break;
            }
            $len = (int) $u['len'];
            $keep = 'DNA1' === $code || $len <= ('DATA' === $code ? $maxData : $max);
            $data = $keep ? self::exact($s, $len) : self::skip($s, $len);
            if ('DNA1' === $code) {
                $dna = $data;
                continue;
            }
            if ('DATA' === $code) {
                ++$this->dataBlocks;
                if (null !== $data) {
                    $this->data[(int) $u['old']] ??= pack('V2', (int) $u['sdna'], (int) $u['nr']).$data;
                }
                continue;
            }
            $block = new Block($code, (int) $u['sdna'], (int) $u['old'], $len, (int) $u['nr'], $data);
            $this->blocks[] = $block;
            $this->byAddress[$block->old] ??= $block;
        }
        if (null === $dna) {
            throw new BlendError("$this->path has no DNA block");
        }
        $this->dna = new Dna($dna, $this->pointerSize);
    }

    /** @param resource $s */
    private static function exact($s, int $n): string
    {
        $out = '';
        while (\strlen($out) < $n) {
            $chunk = fread($s, min(1 << 20, $n - \strlen($out)));
            if (false === $chunk || '' === $chunk) {
                throw new BlendError('The .blend ends early');
            }
            $out .= $chunk;
        }

        return $out;
    }

    /** @param resource $s */
    private static function skip($s, int $n): null
    {
        while ($n > 0) {
            $chunk = fread($s, min(1 << 20, $n));
            if (false === $chunk || '' === $chunk) {
                throw new BlendError('The .blend ends early');
            }
            $n -= \strlen($chunk);
        }

        return null;
    }
}
