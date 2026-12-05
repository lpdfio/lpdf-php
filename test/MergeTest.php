<?php

declare(strict_types=1);

namespace Lpdf\Tests;

use Lpdf\Engine\MergeOptions;
use Lpdf\Engine\PdfSource;
use Lpdf\Engine\RenderOptions;
use Lpdf\PdfEngine;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Merge: existing PDFs drawn into one PDF made for printing, through the engine's `merge` request, with each runner.
 */
final class MergeTest extends TestCase
{
    /** @return array<string, array{string}> Each runner, by name. */
    public static function runners(): array
    {
        return RunnerSupport::runners();
    }

    #[DataProvider('runners')]
    public function testMergeReturnsOnePdfWithThePagesOfTheSourcesInOrder(string $runner): void
    {
        $output = PdfSupport::engine($runner)->merge([
            new PdfSource(name: 'a.pdf', pdf: PdfSupport::pdf(2)),
            new PdfSource(name: 'b.pdf', pdf: PdfSupport::pdf(1)),
        ]);

        $this->assertStringStartsWith('%PDF-', $output);
        $this->assertSame(3, PdfSupport::pageCount($output));
    }

    #[DataProvider('runners')]
    public function testDoubleSidedAddsABlankSideAfterADocumentWithAnOddNumberOfPagesAndNoneAfterTheLast(string $runner): void
    {
        $odd = PdfSupport::pdf(1);
        $sources = [
            new PdfSource(name: 'odd.pdf', pdf: $odd),
            new PdfSource(name: 'even.pdf', pdf: PdfSupport::pdf(2)),
            new PdfSource(name: 'odd-again.pdf', pdf: $odd),
        ];
        $engine = PdfSupport::engine($runner);

        $this->assertSame(4, PdfSupport::pageCount($engine->merge($sources)));
        $this->assertSame(5, PdfSupport::pageCount($engine->merge($sources, new MergeOptions(doubleSided: true))));
    }

    #[DataProvider('runners')]
    public function testAFileThatIsNotAPdfIsAnEngineErrorThatNamesIt(string $runner): void
    {
        $engine = PdfSupport::engine($runner);
        $sources = [
            new PdfSource(name: 'a.pdf', pdf: PdfSupport::pdf()),
            new PdfSource(name: 'notes.txt', pdf: 'hello'),
        ];

        $this->assertSame(
            "notes.txt: the file is not a PDF: it doesn't start with %PDF-",
            PdfSupport::engineErrorOf(static fn () => $engine->merge($sources)),
        );
    }

    #[DataProvider('runners')]
    public function testAnEmptyListIsAnEngineError(string $runner): void
    {
        $engine = PdfSupport::engine($runner);

        $this->assertSame(
            'no PDFs were given: give merge at least one',
            PdfSupport::engineErrorOf(static fn () => $engine->merge([])),
        );
    }

    #[DataProvider('runners')]
    public function testAFileWhoseOwnerRestrictsPrintingIsRefusedUnlessAllowRestrictedIsSet(string $runner): void
    {
        $limited = PdfSupport::pdf(
            1, '<output encrypt="aes-256" allow="print"/>', new RenderOptions(ownerPassword: 'owner'),
        );
        $sources = [new PdfSource(name: 'limited.pdf', pdf: $limited)];
        $engine = PdfSupport::engine($runner);

        $this->assertSame(
            'limited.pdf: the owner restricts printing or copying: set the allow-restricted option to merge it anyway',
            PdfSupport::engineErrorOf(static fn () => $engine->merge($sources)),
        );

        $output = $engine->merge($sources, new MergeOptions(allowRestricted: true));
        $this->assertSame(1, PdfSupport::pageCount($output));
        $this->assertStringNotContainsString('/Encrypt', $output);
    }

    #[DataProvider('runners')]
    public function testASignedFileIsRefusedUnlessAllowSignedIsSet(string $runner): void
    {
        $sources = [new PdfSource(name: 'signed.pdf', pdf: PdfSupport::signedPdf())];
        $engine = PdfSupport::engine($runner);

        $error = PdfSupport::engineErrorOf(static fn () => $engine->merge($sources));
        $this->assertStringStartsWith('signed.pdf: the file is signed', $error);
        $this->assertStringContainsString('set the allow-signed option', $error);

        $this->assertSame(1, PdfSupport::pageCount($engine->merge($sources, new MergeOptions(allowSigned: true))));
    }

    public function testAnItemThatIsNotAPdfSourceThrowsBeforeTheEngineIsAsked(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('source 2 is not a PdfSource');

        (new PdfEngine())->merge([new PdfSource(name: 'a.pdf', pdf: PdfSupport::pdf()), ['name' => 'b.pdf']]);
    }
}
