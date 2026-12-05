<?php

declare(strict_types=1);

namespace Lpdf\Engine;

/**
 * What a `PdfEngine::split` or `PdfEngine::splitEvery` does beyond its defaults. Each option is off by default.
 */
final readonly class SplitOptions
{
    public function __construct(
        /**
         * Split a file that is signed. A signature covers the bytes of its own file, so it is lost in the pieces, and
         * what it looked like still prints. Without it, a signed file is an error that names the file.
         */
        public bool $allowSigned = false,
        /**
         * Split a file whose owner password restricts printing or copying, which opens without a password. Without it,
         * such a file is an error that names the file.
         */
        public bool $allowRestricted = false,
    ) {}
}
