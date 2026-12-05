<?php

declare(strict_types=1);

namespace Lpdf\Engine;

/**
 * An existing PDF for `PdfEngine::merge` or `PdfEngine::split`: its name, which every error about the file names, and
 * its bytes.
 */
final readonly class PdfSource
{
    public function __construct(
        /** The file's name, such as `contract-b.pdf`. Every error about the file names it. */
        public string $name,
        /** The PDF's bytes. */
        public string $pdf,
    ) {}
}
