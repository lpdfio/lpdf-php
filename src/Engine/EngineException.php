<?php

declare(strict_types=1);

namespace Lpdf\Engine;

/**
 * Thrown when the engine refuses a document, a stamp, an invoice or the file of a merge or a split, saying what to
 * change; a render, a stamp, a merge, a split or the reading of an invoice runs past its timeout or its memory cap; or
 * the engine crashes.
 */
final class EngineException extends \RuntimeException
{
    /**
     * The error of a request that ran past its timeout of `$seconds`, the same through either runner, named by what
     * its `$method` runs: the reading of the invoice for `extract_invoice_data`, the stamp, the merge and the split
     * for theirs, and the render for any other.
     */
    public static function timedOut(int $seconds, string $method): self
    {
        $work = match ($method) {
            'extract_invoice_data' => 'The reading of the invoice',
            'stamp' => 'The stamp',
            'merge' => 'The merge',
            'split' => 'The split',
            default => 'The render',
        };
        return new self("$work timed out after " . ($seconds === 1 ? '1 second' : "$seconds seconds") . '.');
    }

    /**
     * The error of a request that crashed the engine, the same through either runner and in every SDK of Lpdf, with
     * the engine's own error as `$cause`: a stamp, a merge or a split names itself, by its `$method`, and asks for its
     * PDFs, and any other request is a render, which asks for the document.
     */
    public static function crashed(string $method, \Throwable $cause): self
    {
        [$work, $files] = match ($method) {
            'stamp', 'split' => [$method, 'the PDF'],
            'merge' => [$method, 'the PDFs'],
            default => ['render', 'the document'],
        };
        return new self(
            "The engine crashed during the $work. This is a bug in Lpdf, or the $work ran out of memory before its "
            . "cap stopped it: please report it with $files at https://github.com/lpdfio/lpdf/issues.",
            0,
            $cause,
        );
    }
}
