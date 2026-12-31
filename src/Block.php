<?php

declare(strict_types=1);

namespace Survos\Blend;

/**
 * One file block: its code ("OB", "DATA", "ID"…), the struct it holds (an index into the file's DNA), the address it had
 * in memory when saved (pointers elsewhere in the file name it), how many structs it holds, and its bytes. A block over
 * the reader's size limit keeps its header and length but not its bytes ($data is null).
 */
final readonly class Block
{
    public function __construct(
        public string $code,
        public int $sdna,
        public int $old,
        public int $length,
        public int $count,
        public ?string $data,
    ) {
    }

    public function isId(): bool
    {
        return 'DATA' !== $this->code && 'DNA1' !== $this->code && 'ENDB' !== $this->code && 'REND' !== $this->code
            && 'TEST' !== $this->code && 'GLOB' !== $this->code && 'USER' !== $this->code;
    }
}
