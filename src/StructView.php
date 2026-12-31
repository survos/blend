<?php

declare(strict_types=1);

namespace Survos\Blend;

/**
 * Typed access to one struct inside a block's bytes, by the field names the file's DNA gives. Several names can be
 * tried, because Blender renames fields in code but keeps the old name in files (Object.scale is saved as "size",
 * Image.filepath and Library.filepath as "name").
 */
final readonly class StructView
{
    public function __construct(
        private BlendFile $file,
        public int $struct,
        private string $data,
        private int $base,
    ) {
    }

    public function type(): string
    {
        return $this->file->dna->structName($this->struct);
    }

    public function has(string ...$names): bool
    {
        return null !== $this->field($names);
    }

    public function string(string ...$names): ?string
    {
        $f = $this->field($names);
        if (null === $f) {
            return null;
        }
        $raw = substr($this->data, $this->base + $f[0], $f[1]);
        $end = strpos($raw, "\0");

        return false === $end ? $raw : substr($raw, 0, $end);
    }

    public function int(string ...$names): ?int
    {
        $f = $this->field($names);
        if (null === $f) {
            return null;
        }
        $at = $this->base + $f[0];

        return match ($f[2]) {
            'char', 'uchar', 'int8_t', 'uint8_t' => \ord($this->data[$at]),
            'short' => unpack('s', $this->data, $at)[1],
            'ushort', 'uint16_t' => unpack('v', $this->data, $at)[1],
            'int', 'int32_t' => unpack('l', $this->data, $at)[1],
            'uint', 'uint32_t' => unpack('V', $this->data, $at)[1],
            'int64_t', 'uint64_t', '*' => unpack('q', $this->data, $at)[1],
            default => null,
        };
    }

    public function float(string ...$names): ?float
    {
        $f = $this->field($names);

        return null === $f || 'float' !== $f[2] ? null : unpack('g', $this->data, $this->base + $f[0])[1];
    }

    /** @return list<float>|null */
    public function floats(string ...$names): ?array
    {
        $f = $this->field($names);
        if (null === $f || 'float' !== $f[2]) {
            return null;
        }

        return array_values(unpack('g'.$f[3], $this->data, $this->base + $f[0]));
    }

    /** A pointer field's saved address (0 for null). */
    public function pointer(string ...$names): int
    {
        $f = $this->field($names);
        if (null === $f || '*' !== $f[2]) {
            return 0;
        }

        return 8 === $f[1] ? unpack('q', $this->data, $this->base + $f[0])[1] : unpack('V', $this->data, $this->base + $f[0])[1];
    }

    /** The struct a pointer field points to, read as $type (default: the type the target block was saved as). */
    public function follow(string $name, ?string $type = null): ?self
    {
        $block = $this->file->at($this->pointer($name));

        return null === $block ? null : $this->file->view($block, 0, $type);
    }

    /** An embedded struct field ("r" in Scene is a RenderData), as its own view. */
    public function struct(string ...$names): ?self
    {
        $f = $this->field($names);
        if (null === $f) {
            return null;
        }
        $index = $this->file->dna->structIndex($f[2]);

        return null === $index ? null : new self($this->file, $index, $this->data, $this->base + $f[0]);
    }

    /**
     * The links of a ListBase field ({first, last}), each read as $type and followed through "next".
     *
     * @return list<self>
     */
    public function list(string $name, ?string $type = null, int $limit = 100000): array
    {
        $base = $this->struct($name);
        $out = [];
        $address = $base?->pointer('first') ?? 0;
        $seen = [];
        while (0 !== $address && !isset($seen[$address]) && \count($out) < $limit) {
            $seen[$address] = true;
            $block = $this->file->at($address);
            $link = null === $block ? null : $this->file->view($block, 0, $type);
            if (null === $link) {
                break;
            }
            $out[] = $link;
            $address = $link->pointer('next');
        }

        return $out;
    }

    /** @param list<string> $names @return array{int, int, string, int}|null */
    private function field(array $names): ?array
    {
        $layout = $this->file->dna->layout($this->struct);
        foreach ($names as $n) {
            if (isset($layout[$n])) {
                return $layout[$n];
            }
        }

        return null;
    }
}
