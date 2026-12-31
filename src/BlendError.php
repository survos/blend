<?php

declare(strict_types=1);

namespace Survos\Blend;

/** A file that isn't a .blend, is cut short, or can't be decompressed. */
final class BlendError extends \RuntimeException
{
}
