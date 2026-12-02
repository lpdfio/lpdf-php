<?php

declare(strict_types=1);

namespace Lpdf\Engine;

/**
 * What a `PdfEngine::stamp` does beyond its defaults. Each option is off by default.
 */
final readonly class StampOptions
{
    public function __construct(
        /**
         * Stamp a file that is signed. The bytes its signature covers stay as they were, but Acrobat shows the
         * signature as invalid, since the stamp changes a page after signing. Without it, a signed file is an error.
         */
        public bool $allowSigned = false,
    ) {}
}
