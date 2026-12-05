<?php

declare(strict_types=1);

namespace Lpdf\Tests;

use Lpdf\Engine\PdfSource;
use Lpdf\Engine\RenderOptions;
use Lpdf\Engine\SplitOptions;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Split: an existing PDF cut into pieces, each a PDF made for printing, through the engine's `split` request, with
 * each runner.
 */
final class SplitTest extends TestCase
{
    /** @return array<string, array{string}> Each runner, by name. */
    public static function runners(): array
    {
        return RunnerSupport::runners();
    }

    #[DataProvider('runners')]
    public function testSplitReturnsAPdfForEachPageScopeInOrderWithThePagesItNames(string $runner): void
    {
        $five = new PdfSource(name: 'five.pdf', pdf: PdfSupport::pdf(5));

        $pieces = PdfSupport::engine($runner)->split($five, ['1', '2-4', '5-last', 'odd']);

        $this->assertStringStartsWith('%PDF-', $pieces[0]);
        $this->assertSame([1, 3, 1, 3], array_map(PdfSupport::pageCount(...), $pieces));
    }

    #[DataProvider('runners')]
    public function testSplitEveryCutsAPieceForEachSoManyPagesTheLastOneShorter(string $runner): void
    {
        $five = new PdfSource(name: 'five.pdf', pdf: PdfSupport::pdf(5));
        $engine = PdfSupport::engine($runner);

        $this->assertSame([2, 2, 1], array_map(PdfSupport::pageCount(...), $engine->splitEvery($five, 2)));
        $this->assertSame([1, 1, 1, 1, 1], array_map(PdfSupport::pageCount(...), $engine->splitEvery($five, 1)));
    }

    #[DataProvider('runners')]
    public function testAPageThePdfDoesNotHaveIsAnErrorThatNamesTheFileAndThePiece(string $runner): void
    {
        $contract = new PdfSource(name: 'contract.pdf', pdf: PdfSupport::pdf(5));
        $engine = PdfSupport::engine($runner);

        $this->assertSame(
            'contract.pdf: piece 2 (4-9): the PDF has no page 9: it has 5 pages',
            PdfSupport::engineErrorOf(static fn () => $engine->split($contract, ['1-3', '4-9'])),
        );
    }

    #[DataProvider('runners')]
    public function testAFileWhoseOwnerRestrictsPrintingIsRefusedUnlessAllowRestrictedIsSet(string $runner): void
    {
        $limited = PdfSupport::pdf(
            2, '<output encrypt="aes-256" allow="print"/>', new RenderOptions(ownerPassword: 'owner'),
        );
        $source = new PdfSource(name: 'limited.pdf', pdf: $limited);
        $engine = PdfSupport::engine($runner);

        $this->assertSame(
            'limited.pdf: the owner restricts printing or copying: set the allow-restricted option to split it anyway',
            PdfSupport::engineErrorOf(static fn () => $engine->splitEvery($source, 1)),
        );

        $pieces = $engine->splitEvery($source, 1, new SplitOptions(allowRestricted: true));
        $this->assertSame([1, 1], array_map(PdfSupport::pageCount(...), $pieces));
        foreach ($pieces as $piece) {
            $this->assertStringNotContainsString('/Encrypt', $piece);
        }
    }

    #[DataProvider('runners')]
    public function testASignedFileIsRefusedUnlessAllowSignedIsSet(string $runner): void
    {
        $signed = new PdfSource(name: 'signed.pdf', pdf: PdfSupport::signedPdf());
        $engine = PdfSupport::engine($runner);

        $error = PdfSupport::engineErrorOf(static fn () => $engine->split($signed, ['1']));
        $this->assertStringStartsWith('signed.pdf: the file is signed', $error);
        $this->assertStringEndsWith('set the allow-signed option to split it without the signature', $error);

        $pieces = $engine->split($signed, ['1'], new SplitOptions(allowSigned: true));
        $this->assertSame([1], array_map(PdfSupport::pageCount(...), $pieces));
    }

    #[DataProvider('runners')]
    public function testACountOfPagesUnder1IsAnErrorThatNamesTheFile(string $runner): void
    {
        $one = new PdfSource(name: 'one.pdf', pdf: PdfSupport::pdf());
        $engine = PdfSupport::engine($runner);

        foreach ([0, -1] as $pages) {
            $this->assertSame(
                "one.pdf: a piece holds a whole number of pages, 1 or more, not {$pages}",
                PdfSupport::engineErrorOf(static fn () => $engine->splitEvery($one, $pages)),
            );
        }
    }

    #[DataProvider('runners')]
    public function testNoPiecesIsAnError(string $runner): void
    {
        $one = new PdfSource(name: 'one.pdf', pdf: PdfSupport::pdf());
        $engine = PdfSupport::engine($runner);

        $this->assertSame(
            'one.pdf: no pieces were given: give split at least one page scope',
            PdfSupport::engineErrorOf(static fn () => $engine->split($one, [])),
        );
    }
}
