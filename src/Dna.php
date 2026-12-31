<?php

declare(strict_types=1);

namespace Survos\Blend;

/**
 * The file's own description of its structs (the DNA1 block): every type name and size, and every struct's fields in
 * order. Blender writes structs without implicit padding, so a field's offset is the sum of the sizes before it.
 * Field names keep Blender's declaration form: "*next", "name[258]", "loc[3]", "(*func)()".
 */
final class Dna
{
    /** @var list<string> */
    public array $types = [];
    /** @var list<int> */
    public array $sizes = [];
    /** @var list<array{int, list<array{int, string}>}> struct index => [type index, [type index, field name]...] */
    public array $structs = [];
    /** @var array<string, int> type name => struct index */
    private array $byName = [];
    /** @var array<int, array<string, array{int, int, string, int}>> struct => field => [offset, size, type, count] */
    private array $layouts = [];

    public function __construct(string $data, private readonly int $pointerSize = 8)
    {
        $p = 0;
        $tag = static function (string $want) use ($data, &$p): void {
            if (substr($data, $p, 4) !== $want) {
                throw new BlendError("DNA: expected $want at $p");
            }
            $p += 4;
        };
        $int = static function () use ($data, &$p): int {
            $v = unpack('V', $data, $p)[1];
            $p += 4;

            return $v;
        };
        $align = static function () use (&$p): void {
            $p = ($p + 3) & ~3;
        };
        $strings = static function (int $n) use ($data, &$p): array {
            $out = [];
            for ($i = 0; $i < $n; ++$i) {
                $end = strpos($data, "\0", $p);
                $out[] = substr($data, $p, $end - $p);
                $p = $end + 1;
            }

            return $out;
        };

        $tag('SDNA');
        $tag('NAME');
        $names = $strings($int());
        $align();
        $tag('TYPE');
        $this->types = $strings($int());
        $align();
        $tag('TLEN');
        $n = \count($this->types);
        $this->sizes = array_values(unpack("v$n", $data, $p));
        $p += 2 * $n;
        $align();
        $tag('STRC');
        $count = $int();
        for ($s = 0; $s < $count; ++$s) {
            [$type, $fields] = array_values(unpack('v2', $data, $p));
            $p += 4;
            $list = [];
            if ($fields > 0) {
                $pairs = array_values(unpack('v'.(2 * $fields), $data, $p));
                for ($f = 0; $f < $fields; ++$f) {
                    $list[] = [$pairs[2 * $f], $names[$pairs[2 * $f + 1]]];
                }
            }
            $p += 4 * $fields;
            $this->structs[] = [$type, $list];
            $this->byName[$this->types[$type]] = $s;
        }
    }

    public function structName(int $struct): string
    {
        return $this->types[$this->structs[$struct][0]] ?? '?';
    }

    public function structIndex(string $type): ?int
    {
        return $this->byName[$type] ?? null;
    }

    /**
     * Fields of a struct by bare name ("name", "loc", "next"): offset, size in bytes, type name and element count.
     * Pointers have type "*".
     *
     * @return array<string, array{int, int, string, int}>
     */
    public function layout(int $struct): array
    {
        if (isset($this->layouts[$struct])) {
            return $this->layouts[$struct];
        }
        $out = [];
        $offset = 0;
        foreach ($this->structs[$struct][1] as [$type, $decl]) {
            $isPointer = str_starts_with($decl, '*') || str_starts_with($decl, '(*');
            $count = 1;
            if (preg_match_all('/\[(\d+)\]/', $decl, $m)) {
                foreach ($m[1] as $d) {
                    $count *= (int) $d;
                }
            }
            $bare = preg_replace('/^[(*]+|[)\[].*$/', '', $decl);
            $one = $isPointer ? $this->pointerSize : $this->sizes[$type];
            $out[$bare] = [$offset, $one * $count, $isPointer ? '*' : $this->types[$type], $count];
            $offset += $one * $count;
        }

        return $this->layouts[$struct] = $out;
    }
}
