<?php

declare(strict_types=1);

namespace Lpdf\Tests;

use Lpdf\Engine\EngineException;
use Lpdf\Engine\EngineOptions;
use Lpdf\Engine\PdfSource;
use Lpdf\Engine\RenderOptions;
use Lpdf\Engine\SplitOptions;
use Lpdf\PdfEngine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Split: an existing PDF cut into pieces, each a PDF made for printing, through the engine's `split` request, with
 * each runner.
 */
final class SplitTest extends TestCase
{
    /** What the runners put before the engine's own message. */
    private const ERROR_PREFIX = 'lpdf render error: ';

    /** @return array<string, array{string}> Each runner, by name. */
    public static function runners(): array
    {
        return RunnerSupport::runners();
    }

    /** A PDF of `$pages` pages, rendered by the engine, with `$output` for its output and the options of the render. */
    private static function pdf(int $pages = 1, string $output = '', ?RenderOptions $options = null): string
    {
        $sections = '';
        for ($i = 1; $i <= $pages; $i++) {
            $sections .= "<section><layout><text>Page {$i}</text></layout></section>";
        }
        return (new PdfEngine())->render("<lpdf version=\"1\"><document>{$output}{$sections}</document></lpdf>", $options);
    }

    /** How many pages a piece has: its page objects, which the split writes uncompressed. */
    private static function pageCount(string $pdf): int
    {
        return preg_match_all('#/Type\s*/Page(?![s\w])#', $pdf);
    }

    private static function engine(string $runner): PdfEngine
    {
        RunnerSupport::need($runner);
        return new PdfEngine(new EngineOptions(runner: $runner));
    }

    /** The message of the error `$split` throws, without what the runner puts before the engine's own words. */
    private function engineErrorOf(callable $split): string
    {
        try {
            $split();
        } catch (EngineException $e) {
            $this->assertStringStartsWith(self::ERROR_PREFIX, $e->getMessage());
            return substr($e->getMessage(), strlen(self::ERROR_PREFIX));
        }
        $this->fail('the split did not throw an EngineException');
    }

    #[DataProvider('runners')]
    public function testSplitReturnsAPdfForEachPageScopeInOrderWithThePagesItNames(string $runner): void
    {
        $pieces = self::engine($runner)->split(new PdfSource(name: 'five.pdf', pdf: self::pdf(5)), ['1', '2-4', '5-last', 'odd']);

        $this->assertStringStartsWith('%PDF-', $pieces[0]);
        $this->assertSame([1, 3, 1, 3], array_map(self::pageCount(...), $pieces));
    }

    #[DataProvider('runners')]
    public function testSplitEveryCutsAPieceForEachSoManyPagesTheLastOneShorter(string $runner): void
    {
        $five = new PdfSource(name: 'five.pdf', pdf: self::pdf(5));
        $engine = self::engine($runner);

        $this->assertSame([2, 2, 1], array_map(self::pageCount(...), $engine->splitEvery($five, 2)));
        $this->assertSame([1, 1, 1, 1, 1], array_map(self::pageCount(...), $engine->splitEvery($five, 1)));
    }

    #[DataProvider('runners')]
    public function testAPageThePdfDoesNotHaveIsAnErrorThatNamesTheFileAndThePiece(string $runner): void
    {
        $contract = new PdfSource(name: 'contract.pdf', pdf: self::pdf(5));
        $engine = self::engine($runner);

        $this->assertSame(
            'contract.pdf: piece 2 (4-9): the PDF has no page 9: it has 5 pages',
            $this->engineErrorOf(static fn () => $engine->split($contract, ['1-3', '4-9'])),
        );
    }

    #[DataProvider('runners')]
    public function testAFileWhoseOwnerRestrictsPrintingIsRefusedUnlessAllowRestrictedIsSet(string $runner): void
    {
        $limited = self::pdf(2, '<output encrypt="aes-256" allow="print"/>', new RenderOptions(ownerPassword: 'owner'));
        $source = new PdfSource(name: 'limited.pdf', pdf: $limited);
        $engine = self::engine($runner);

        $this->assertSame(
            'limited.pdf: the owner restricts printing or copying: set the allow-restricted option to split it anyway',
            $this->engineErrorOf(static fn () => $engine->splitEvery($source, 1)),
        );

        $pieces = $engine->splitEvery($source, 1, new SplitOptions(allowRestricted: true));
        $this->assertSame([1, 1], array_map(self::pageCount(...), $pieces));
        foreach ($pieces as $piece) {
            $this->assertStringNotContainsString('/Encrypt', $piece);
        }
    }

    #[DataProvider('runners')]
    public function testASignedFileIsRefusedUnlessAllowSignedIsSet(string $runner): void
    {
        $signed = new PdfSource(name: 'signed.pdf', pdf: MergeTest::signedPdf());
        $engine = self::engine($runner);

        $error = $this->engineErrorOf(static fn () => $engine->split($signed, ['1']));
        $this->assertStringStartsWith('signed.pdf: the file is signed', $error);
        $this->assertStringEndsWith('set the allow-signed option to split it without the signature', $error);

        $pieces = $engine->split($signed, ['1'], new SplitOptions(allowSigned: true));
        $this->assertSame([1], array_map(self::pageCount(...), $pieces));
    }

    #[DataProvider('runners')]
    public function testACountOfPagesUnder1IsAnErrorThatNamesTheFile(string $runner): void
    {
        $one = new PdfSource(name: 'one.pdf', pdf: self::pdf());
        $engine = self::engine($runner);

        foreach ([0, -1] as $pages) {
            $this->assertSame(
                "one.pdf: a piece holds a whole number of pages, 1 or more, not {$pages}",
                $this->engineErrorOf(static fn () => $engine->splitEvery($one, $pages)),
            );
        }
    }

    #[DataProvider('runners')]
    public function testNoPiecesIsAnError(string $runner): void
    {
        $one = new PdfSource(name: 'one.pdf', pdf: self::pdf());
        $engine = self::engine($runner);

        $this->assertSame(
            'one.pdf: no pieces were given: give split at least one page scope',
            $this->engineErrorOf(static fn () => $engine->split($one, [])),
        );
    }
}
