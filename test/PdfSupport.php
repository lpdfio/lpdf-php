<?php

declare(strict_types=1);

namespace Lpdf\Tests;

use Lpdf\Engine\EngineException;
use Lpdf\Engine\EngineOptions;
use Lpdf\Engine\RenderOptions;
use Lpdf\PdfEngine;
use PHPUnit\Framework\Assert;

/**
 * What the merge and split tests share: the PDFs they read, an engine on each runner, and how they count pages and
 * read the engine's errors.
 */
final class PdfSupport
{
    /** What the runners put before the engine's own message. */
    public const ERROR_PREFIX = 'lpdf render error: ';

    /** A PDF of `$pages` pages, rendered by the engine, with `$output` for its output and the options of the render. */
    public static function pdf(int $pages = 1, string $output = '', ?RenderOptions $options = null): string
    {
        $sections = '';
        for ($i = 1; $i <= $pages; $i++) {
            $sections .= "<section><layout><text>Page {$i}</text></layout></section>";
        }
        return (new PdfEngine())->render("<lpdf version=\"1\"><document>{$output}{$sections}</document></lpdf>", $options);
    }

    /** A PDF of one empty page whose catalog holds a certifying signature, which is what makes a file signed. */
    public static function signedPdf(): string
    {
        $objects = [
            '<< /Type /Catalog /Pages 2 0 R /Perms << /DocMDP 4 0 R >> >>',
            '<< /Type /Pages /Kids [3 0 R] /Count 1 >>',
            '<< /Type /Page /Parent 2 0 R /MediaBox [0 0 200 200] >>',
            '<< /Type /Sig /Filter /Adobe.PPKLite /SubFilter /adbe.pkcs7.detached >>',
        ];
        $pdf = "%PDF-1.7\n";
        $offsets = [];
        foreach ($objects as $i => $object) {
            $offsets[] = strlen($pdf);
            $pdf .= ($i + 1) . " 0 obj\n{$object}\nendobj\n";
        }
        $xref = strlen($pdf);
        $pdf .= "xref\n0 " . (count($objects) + 1) . "\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $pdf .= sprintf("%010d 00000 n \n", $offset);
        }
        return $pdf . 'trailer << /Size ' . (count($objects) + 1) . " /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF\n";
    }

    /** How many pages a PDF that a merge or a split wrote has: its page objects, which both write uncompressed. */
    public static function pageCount(string $pdf): int
    {
        return preg_match_all('#/Type\s*/Page(?![s\w])#', $pdf);
    }

    /** An engine on `$runner`, or the test skipped where that runner can't render. */
    public static function engine(string $runner): PdfEngine
    {
        RunnerSupport::need($runner);
        return new PdfEngine(new EngineOptions(runner: $runner));
    }

    /** The message of the error `$call` throws, without what the runner puts before the engine's own words. */
    public static function engineErrorOf(callable $call): string
    {
        try {
            $call();
        } catch (EngineException $e) {
            Assert::assertStringStartsWith(self::ERROR_PREFIX, $e->getMessage());
            return substr($e->getMessage(), strlen(self::ERROR_PREFIX));
        }
        Assert::fail('the call did not throw an EngineException');
    }
}
