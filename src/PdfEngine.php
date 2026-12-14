<?php

declare(strict_types=1);

namespace Lpdf;

use Lpdf\Kit\PdfDocument;
use Lpdf\Engine\EngineException;
use Lpdf\Engine\EngineOptions;
use Lpdf\Engine\EngineRunner;
use Lpdf\Engine\MergeOptions;
use Lpdf\Engine\PdfSource;
use Lpdf\Engine\RenderOptions;
use Lpdf\Engine\SplitOptions;
use Lpdf\Engine\StampAttr;
use Lpdf\Engine\StampOptions;

final class PdfEngine
{
    /** Bytes of entropy sent with a request that has a password: one 256-bit key's worth. */
    private const ENTROPY_BYTES = 32;

    /** @var array<string, string> Font name → raw TTF/OTF bytes */
    private array $fonts = [];

    /** @var array<string, string> Image name → raw image bytes (PNG/JPEG/WebP/…) */
    private array $images = [];

    /** @var array<string, string> `ref` or name of a `<file>` of `<attachments>` → the bytes the PDF carries */
    private array $files = [];

    /** @var array<string, string> `ref` or name of a `<profile>` of `<assets>` → the bytes of the ICC profile */
    private array $profiles = [];

    /** @var array<string, string> `src` of a `<markdown-styles>` → the text of the file of rules it names */
    private array $markdownStyles = [];

    private string $licenseKey = '';

    /** The runner this engine renders with, picked on its first render. */
    private ?EngineRunner $engineRunner = null;

    public function __construct(
        private readonly EngineOptions $options = new EngineOptions(),
    ) {}

    // ── Public API ─────────────────────────────────────────────────────────────

    /**
     * Set the license key and return $this for fluent chaining.
     * Pass an empty string to render in evaluation mode (produces a visible watermark).
     */
    public function setLicenseKey(string $key): static
    {
        $this->licenseKey = $key;
        return $this;
    }

    /**
     * Which runner renders: `ffi`, the native library through PHP's FFI, or `wasm`, the `wasmtime` program
     * (`Lpdf\Engine\Runner`). With the default `runner: 'auto'`, the native library where it loads here, else
     * `wasmtime`; worth asking when support asks how PHP renders.
     *
     * @throws EngineException With `runner: 'ffi'`, when the native library can't be used here: the check that failed.
     */
    public function runner(): string
    {
        return $this->engineRunner()->name();
    }

    /**
     * Ask the engine what a license key is: valid, expired, on a build released after its paid
     * term, for another product, and which license and key it is.
     *
     * `status` is one of `licensed`, `no_key`, `expired`, `released_after_term`, `version_mismatch`,
     * `wrong_product`, `unknown_key`, `bad_signature` or `malformed`. A Community key carries
     * `expires`, when it stops validating; a paid key carries `covers`, the end of its term: it
     * works on every build of the engine released by then, and reads `released_after_term` on a
     * later one.
     *
     * The engine's own verdict, from the same code a render runs — so a `licensed` status means
     * PDFs come out without the attribution line here. A key the portal considers perfectly good
     * still reads `unknown_key` in a build that does not trust the key it was signed with, which
     * is the answer worth having.
     *
     * @param  string|null $key  The key to check, or null for the one set on this engine.
     * @return array{status: string, product?: string, tier?: string, expires?: string,
     *               covers?: string, license?: string, key?: int}
     *         `status` is always present; the rest only once the signature verified.
     */
    public function checkLicenseKey(?string $key = null): array
    {
        $runner = $this->engineRunner();

        return $runner->invoke([
            'method' => 'check_license',
            'key'    => $key ?? $this->licenseKey,
            'now'    => time(),
        ]);
    }

    /**
     * Register a custom font asset.
     *
     * The name must match the `ref` attribute of a `<font>` element in the
     * XML `<assets>` block, e.g.:
     *   XML:  <font name="heading" ref="inter-bold"/>
     *   PHP:  $engine->loadFont('inter-bold', file_get_contents('InterBold.ttf'));
     */
    public function loadFont(string $name, string $bytes): static
    {
        $this->fonts[$name] = $bytes;
        return $this;
    }

    /**
     * Register an image asset.
     *
     * The name must match the `name` attribute of an `<image>` element in the
     * XML `<assets>` block, e.g.:
     *   XML:  <image name="logo"/>
     *   PHP:  $engine->loadImage('logo', file_get_contents('logo.png'));
     */
    public function loadImage(string $name, string $bytes): static
    {
        $this->images[$name] = $bytes;
        return $this;
    }

    /**
     * Register the bytes of a file the document carries, for the `<file>` of its `<attachments>` whose `ref`, or
     * with no ref whose name, is `$name`. The PDF carries them as they are, e.g.:
     *   XML:  <file name="invoice.xml" mime="text/xml" relationship="data"/>
     *   PHP:  $engine->loadFile('invoice.xml', $invoiceXml);
     */
    public function loadFile(string $name, string $bytes): static
    {
        $this->files[$name] = $bytes;
        return $this;
    }

    /**
     * Register the bytes of an ICC color profile, for the `<profile>` of the document's `<assets>` whose `ref`, or
     * with no ref whose name, is `$name`: the press profile a PDF/X document names in its output, e.g.:
     *   XML:  <profile name="press"/>
     *   PHP:  $engine->loadProfile('press', file_get_contents('press.icc'));
     */
    public function loadProfile(string $name, string $bytes): static
    {
        $this->profiles[$name] = $bytes;
        return $this;
    }

    /**
     * Register the text of a file of Markdown rules, the root of which is a `<markdown-styles>`, for the `src`
     * that names it in `<markdown-styles src="…">`.
     */
    public function loadMarkdownStyles(string $src, string $text): static
    {
        $this->markdownStyles[$src] = $text;
        return $this;
    }

    /**
     * Render an lpdf XML string or PdfDocument tree and return raw PDF bytes.
     *
     * @param  string|PdfDocument  $input    XML string or a PdfDocument.
     * @param  RenderOptions|null  $options  Per-call options (createdOn, data, the passwords, skipEncryption).
     * @throws EngineException On render or process error, past the timeout or the memory cap, or when the engine
     *                         crashes.
     */
    public function render(string|PdfDocument $input, ?RenderOptions $options = null): string
    {
        return $this->renderRequest($input, $options, null);
    }

    /**
     * `LCrossIndustryInvoice::generatePdf`: a render of `$input` with `$invoice`, its XML as base64, and for a template
     * the map and the values read from the XML, which make the file a Factur-X invoice.
     *
     * @internal
     * @param array<string, mixed> $invoice
     */
    public function renderInvoice(string|PdfDocument $input, array $invoice, mixed $data, string $createdOn): string
    {
        return $this->renderRequest($input, new RenderOptions(createdOn: $createdOn, data: $data), $invoice);
    }

    /**
     * `LCrossIndustryInvoice::generatePdf`: the runner this engine renders with, which reads the invoice too, so the
     * read runs as the render does: through the same runner, under the engine's timeout and memory cap.
     *
     * @internal
     * @throws EngineException With `runner: 'ffi'`, when the native library can't be used here: the check that failed.
     */
    public function invoiceRunner(): EngineRunner
    {
        return $this->engineRunner();
    }

    /**
     * A render of `$input`, with `$invoice` for `generatePdf`.
     *
     * @param array<string, mixed>|null $invoice
     */
    private function renderRequest(string|PdfDocument $input, ?RenderOptions $options, ?array $invoice): string
    {
        if ($input instanceof PdfDocument) {
            $method   = 'render_tree_pdf';
            $inputStr = json_encode($input, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        } else {
            $method   = 'render_pdf';
            $inputStr = $input;
        }

        $runner = $this->engineRunner();

        // An XML document is parsed once, for the src of every file it names.
        $xml = $method === 'render_pdf' ? self::parseXml($inputStr) : null;

        // Auto-load fonts declared via src= that haven't been explicitly provided.
        $mergedFonts = $this->fonts;
        $fontSrcs = $method === 'render_pdf'
            ? self::xmlSrcs($xml, '//assets/font')
            : self::jsonAssetSrcs($inputStr, 'fonts');
        foreach ($fontSrcs as $key => $path) {
            if (!array_key_exists($key, $mergedFonts) && is_readable($path)) {
                $bytes = file_get_contents($path);
                if ($bytes !== false) {
                    $mergedFonts[$key] = $bytes;
                }
            }
        }

        // Auto-load images declared via src= that haven't been explicitly provided.
        $mergedImages = $this->images;
        $imageSrcs = $method === 'render_pdf'
            ? self::xmlSrcs($xml, '//assets/image')
            : self::jsonAssetSrcs($inputStr, 'images');
        foreach ($imageSrcs as $key => $path) {
            if (!array_key_exists($key, $mergedImages) && is_readable($path)) {
                $bytes = file_get_contents($path);
                if ($bytes !== false) {
                    $mergedImages[$key] = $bytes;
                }
            }
        }

        // The files the document carries: the ones loaded here, and the ones read from the src of a file that wasn't.
        // A src that can't be read is an error that names the file, rather than the engine's "no bytes".
        $mergedFiles = $this->files;
        $fileSrcs = $method === 'render_pdf'
            ? self::xmlSrcs($xml, '//attachments/file')
            : self::jsonFileSrcs($inputStr);
        foreach ($fileSrcs as $key => $path) {
            if (array_key_exists($key, $mergedFiles)) {
                continue;
            }
            $bytes = is_readable($path) ? file_get_contents($path) : false;
            if ($bytes === false) {
                throw new EngineException("file '{$key}' of <attachments>: cannot read its src '{$path}'");
            }
            $mergedFiles[$key] = $bytes;
        }

        // The color profiles the document declares: the ones loaded here, and the ones read from the src of a profile
        // that wasn't. A src that can't be read is an error that names the profile, as for a file.
        $mergedProfiles = $this->profiles;
        $profileSrcs = $method === 'render_pdf'
            ? self::xmlSrcs($xml, '//assets/profile')
            : self::jsonAssetSrcs($inputStr, 'profiles');
        foreach ($profileSrcs as $key => $path) {
            if (array_key_exists($key, $mergedProfiles)) {
                continue;
            }
            $bytes = is_readable($path) ? file_get_contents($path) : false;
            if ($bytes === false) {
                throw new EngineException("profile '{$key}' of <assets>: cannot read its src '{$path}'");
            }
            $mergedProfiles[$key] = $bytes;
        }

        // The files of Markdown rules that a document names with a src: the ones loaded here, and the ones read
        // from the path. A file that can't be read is left for the engine to report, naming the src.
        $mergedStyles = $this->markdownStyles;
        $styleSrcs = $method === 'render_pdf'
            ? self::xmlMarkdownStylesSrcs($xml)
            : self::jsonMarkdownStylesSrcs($inputStr);
        foreach ($styleSrcs as $src) {
            if (!array_key_exists($src, $mergedStyles) && is_readable($src)) {
                $text = file_get_contents($src);
                if ($text !== false) {
                    $mergedStyles[$src] = $text;
                }
            }
        }

        $payload = [
            'method' => $method,
            'key'    => $this->licenseKey,
            'input'  => $inputStr,
            // The engine is WebAssembly and has no clock of its own: without this it cannot
            // check the key's expiry, and an expired key renders as though it were current.
            'now'    => time(),
        ];

        if ($mergedFonts !== []) {
            $payload['fonts'] = array_map('base64_encode', $mergedFonts);
        }

        if ($mergedImages !== []) {
            $payload['images'] = array_map('base64_encode', $mergedImages);
        }

        if ($mergedFiles !== []) {
            $payload['files'] = array_map('base64_encode', $mergedFiles);
        }

        if ($mergedProfiles !== []) {
            $payload['profiles'] = array_map('base64_encode', $mergedProfiles);
        }

        if ($mergedStyles !== []) {
            $payload['markdown_styles'] = $mergedStyles;
        }

        if ($options?->createdOn !== null) {
            $payload['created_on'] = $options->createdOn;
        }

        if ($options?->userPassword !== null) {
            $payload['user_password'] = $options->userPassword;
        }
        if ($options?->ownerPassword !== null) {
            $payload['owner_password'] = $options->ownerPassword;
        }
        // With a password, AES-256 needs random bytes, which the engine does not make: they come from PHP's
        // secure generator, 32 bytes for each render.
        if ($options?->userPassword !== null || $options?->ownerPassword !== null) {
            $payload['entropy'] = base64_encode(random_bytes(self::ENTROPY_BYTES));
        }
        if ($options?->skipEncryption === true) {
            $payload['skip_encryption'] = true;
        }

        if ($options?->data !== null && $method === 'render_pdf') {
            $payload['data'] = $options->data;
        }

        if ($invoice !== null) {
            $payload['invoice'] = $invoice;
        }

        $response = $runner->invoke($payload);

        if (!isset($response['pdf'])) {
            throw new EngineException('Unexpected response from the engine.');
        }

        $bytes = base64_decode($response['pdf'], strict: true);
        if ($bytes === false) {
            throw new EngineException('Failed to decode base64 PDF response.');
        }

        return $bytes;
    }

    /**
     * Draw PNG images over the pages of an existing PDF, and return the PDF with them. Nothing is laid out: each image
     * is drawn in its stamp's box, over the pages its `page` names, in the order of `$stamps`.
     *
     * The output is the input, byte for byte, with an incremental update after it, so an owner password and its
     * permissions stay. A signed file is an error unless `allowSigned` is set: the bytes its signature covers stay, but
     * Acrobat shows the signature as invalid, since the stamp changes a page after signing. A PDF/A file stays PDF/A.
     * Without a license key each stamped page gets the attribution line in its top-right corner. A stamp covers what
     * is under it and does not remove it: the text under an image can still be selected and found, so a stamp is not
     * a redaction.
     *
     * @param  string             $pdf      The bytes of the PDF to stamp.
     * @param  list<StampAttr>    $stamps   The stamps, drawn in this order.
     * @param  StampOptions|null  $options  What the stamp does beyond its defaults: `allowSigned`, off when left out.
     * @return string                       The bytes of the stamped PDF.
     * @throws EngineException When the input is not a PDF, needs a password to open, is signed without `allowSigned`,
     *                         or doesn't have a page a stamp names; when an image is not a PNG or a stamp's options are
     *                         wrong; or past the timeout or the memory cap, or when the engine crashes.
     */
    public function stamp(string $pdf, array $stamps, ?StampOptions $options = null): string
    {
        $images = [];
        $names = [];
        $requestStamps = [];
        foreach (array_values($stamps) as $i => $stamp) {
            if (!$stamp instanceof StampAttr) {
                throw new \InvalidArgumentException(sprintf('stamp %d is not a StampAttr', $i + 1));
            }
            // The same bytes, given to several stamps, go to the engine once.
            if (!isset($names[$stamp->image])) {
                $names[$stamp->image] = 'stamp-' . count($names);
                $images[$names[$stamp->image]] = base64_encode($stamp->image);
            }
            $fields = [
                'image' => $names[$stamp->image], 'page' => $stamp->page, 'x' => $stamp->x, 'y' => $stamp->y,
                'anchor' => $stamp->anchor, 'width' => $stamp->width, 'height' => $stamp->height,
                'align' => $stamp->align, 'justify' => $stamp->justify, 'scale' => $stamp->scale,
                'max-grow' => $stamp->maxGrow,
            ];
            $requestStamps[] = array_filter($fields, static fn ($value) => $value !== null);
        }
        $options ??= new StampOptions();

        $runner = $this->engineRunner();
        $response = $runner->invoke([
            'method'  => 'stamp',
            'key'     => $this->licenseKey,
            // See render: without the clock the engine cannot check the key's expiry.
            'now'     => time(),
            'pdf'     => base64_encode($pdf),
            'images'  => (object) $images,
            'stamps'  => $requestStamps,
            'options' => ['allow-signed' => $options->allowSigned],
        ]);

        if (!isset($response['pdf'])) {
            throw new EngineException('Unexpected response from the engine.');
        }
        $bytes = base64_decode($response['pdf'], strict: true);
        if ($bytes === false) {
            throw new EngineException('Failed to decode base64 PDF response.');
        }
        return $bytes;
    }

    /**
     * Merge existing PDFs into one PDF made for printing, and return it. Nothing is laid out: each page of each source
     * is drawn on a page of its own size, in the order of `$sources`. Annotations that print are flattened, and forms,
     * links and bookmarks are gone, since the result is for the press; layers carry over.
     *
     * A file that needs a password to open is an error. So is a file whose owner restricts printing or copying, unless
     * `allowRestricted` is set, and a signed file, unless `allowSigned` is set; a form field that has a value and no
     * stored appearance, or a value in a form that asks a viewer to redraw its fields (NeedAppearances), and a file
     * that can't be read, are errors too. Each error names the file, by its `name`.
     * With `doubleSided`, a blank side follows a document that has an odd number of pages. Without a license key each
     * merged page gets the attribution line.
     *
     * @param  list<PdfSource>    $sources  The files to merge, in the order of the result.
     * @param  MergeOptions|null  $options  What the merge does beyond its defaults: `allowSigned`, `allowRestricted`
     *                                      and `doubleSided`, each off when left out.
     * @return string                       The bytes of the merged PDF.
     * @throws EngineException When no file is given; when a file is not a PDF, can't be read, needs a password to open,
     *                         is signed or restricted without the option that allows it, or has a form field the merge
     *                         can't draw; or past the timeout or the memory cap, or when the engine crashes.
     * @throws \InvalidArgumentException When an item of `$sources` is not a PdfSource.
     */
    public function merge(array $sources, ?MergeOptions $options = null): string
    {
        $files = [];
        foreach (array_values($sources) as $i => $source) {
            if (!$source instanceof PdfSource) {
                throw new \InvalidArgumentException(sprintf('source %d is not a PdfSource', $i + 1));
            }
            $files[] = ['name' => $source->name, 'pdf' => base64_encode($source->pdf)];
        }
        $options ??= new MergeOptions();

        $runner = $this->engineRunner();
        $response = $runner->invoke([
            'method'  => 'merge',
            'key'     => $this->licenseKey,
            // See render: without the clock the engine cannot check the key's expiry.
            'now'     => time(),
            'sources' => $files,
            'options' => [
                'allow-signed'     => $options->allowSigned,
                'allow-restricted' => $options->allowRestricted,
                'double-sided'     => $options->doubleSided,
            ],
        ]);

        if (!isset($response['pdf'])) {
            throw new EngineException('Unexpected response from the engine.');
        }
        $bytes = base64_decode($response['pdf'], strict: true);
        if ($bytes === false) {
            throw new EngineException('Failed to decode base64 PDF response.');
        }
        return $bytes;
    }

    /**
     * Split an existing PDF into a PDF for each page scope of `$pieces`, and return them in order. A scope is written as
     * a stamp's `page` is: `3`, `2-4`, `1,3,5-last`, `last`, `odd`, `even` or `each`. A piece holds its scope's pages in
     * the file's order, each once, and pieces may share pages.
     *
     * Each piece is made as `merge` makes its pages: each page drawn as it looked, with the annotations that print
     * flattened, so forms, links and bookmarks are gone. A piece holds only what its pages use, so one page of a long
     * file comes out small. The file is refused as `merge` refuses one, and every error names it, and the piece and its
     * scope when it is about one: `contract.pdf: piece 2 (4-9): the PDF has no page 9: it has 5 pages`. A split makes
     * 10,000 pieces at most. Without a license key each page of each piece gets the attribution line.
     *
     * @param  PdfSource          $source   The file to split.
     * @param  list<string>       $pieces   The page scope of each piece, in the order of the pieces.
     * @param  SplitOptions|null  $options  What the split does beyond its defaults: `allowSigned` and
     *                                      `allowRestricted`, each off when left out.
     * @return list<string>                 The bytes of each piece's PDF, in order.
     * @throws EngineException When no piece is given, or more than 10,000; when a scope can't be read or names a page
     *                         the file doesn't have, or none; when the file is not a PDF, can't be read, needs a
     *                         password to open, or is signed or restricted without the option that allows it; when a
     *                         form field on a piece's page has a value and no stored appearance, which would print
     *                         blank, or a value in a form that asks a viewer to redraw its fields (NeedAppearances),
     *                         which may print out of date; or past the timeout or the memory cap, or when the engine
     *                         crashes.
     */
    public function split(PdfSource $source, array $pieces, ?SplitOptions $options = null): array
    {
        return $this->splitBy($source, ['pieces' => array_values($pieces)], $options);
    }

    /**
     * Split an existing PDF into pieces of `$pages` pages each, the last one shorter when they don't divide, and return
     * them in order: `splitEvery($source, 1)` is a PDF for each page. It makes and refuses pieces as `split` does.
     *
     * @param  PdfSource          $source   The file to split.
     * @param  int                $pages    The pages of each piece, 1 or more.
     * @param  SplitOptions|null  $options  What the split does beyond its defaults, as for `split`.
     * @return list<string>                 The bytes of each piece's PDF, in order.
     * @throws EngineException When `$pages` is less than 1 or makes more than 10,000 pieces; when the file is refused
     *                         as `split` refuses it; or past the timeout or the memory cap, or when the engine
     *                         crashes. A refusal's message names the file.
     */
    public function splitEvery(PdfSource $source, int $pages, ?SplitOptions $options = null): array
    {
        return $this->splitBy($source, ['every' => $pages], $options);
    }

    // ── Private helpers ────────────────────────────────────────────────────────

    /**
     * The engine's `split` of `$source`, cut by `$cut`, its `pieces` or its `every`.
     *
     * @param  array<string, mixed>  $cut
     * @return list<string>
     */
    private function splitBy(PdfSource $source, array $cut, ?SplitOptions $options): array
    {
        $options ??= new SplitOptions();
        $response = $this->engineRunner()->invoke([
            'method'  => 'split',
            'key'     => $this->licenseKey,
            // See render: without the clock the engine cannot check the key's expiry.
            'now'     => time(),
            'source'  => ['name' => $source->name, 'pdf' => base64_encode($source->pdf)],
            ...$cut,
            'options' => [
                'allow-signed'     => $options->allowSigned,
                'allow-restricted' => $options->allowRestricted,
            ],
        ]);

        if (!isset($response['pdfs']) || !is_array($response['pdfs'])) {
            throw new EngineException('Unexpected response from the engine.');
        }
        $pieces = [];
        foreach ($response['pdfs'] as $piece) {
            $bytes = is_string($piece) ? base64_decode($piece, strict: true) : false;
            if ($bytes === false) {
                throw new EngineException('Failed to decode base64 PDF response.');
            }
            $pieces[] = $bytes;
        }
        return $pieces;
    }

    /** The runner this engine renders with, picked by its options the first time it is asked for. */
    private function engineRunner(): EngineRunner
    {
        return $this->engineRunner ??= $this->options->engineRunner();
    }

    /**
     * An XML document read with an XML parser, as the engine reads it, for the `src` of the files it names: entities
     * decoded, and what is in a comment or CDATA left out. XML that doesn't parse is null and names no file here; the
     * engine says what is wrong with it.
     */
    private static function parseXml(string $xml): ?\DOMXPath
    {
        // DOMDocument::loadXML refuses an empty string with a ValueError; the engine says what is wrong with it.
        if (trim($xml) === '') {
            return null;
        }
        $document = new \DOMDocument();
        $previous = libxml_use_internal_errors(true);
        // LIBXML_NONET: nothing the XML names is fetched from the network.
        $parsed = $document->loadXML($xml, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
        return $parsed === false ? null : new \DOMXPath($document);
    }

    /**
     * The `ref ?? name` → file path of each element that `$path` finds in a document: `//assets/font`,
     * `//assets/image`, `//assets/profile` or `//attachments/file`.
     *
     * @return array<string,string>
     */
    private static function xmlSrcs(?\DOMXPath $xml, string $path): array
    {
        $srcs = [];
        foreach ($xml?->query($path) ?: [] as $element) {
            if (!$element instanceof \DOMElement) {
                continue;
            }
            $key = $element->getAttribute('ref') !== '' ? $element->getAttribute('ref') : $element->getAttribute('name');
            $src = $element->getAttribute('src');
            if ($key !== '' && $src !== '') {
                $srcs[$key] = $src;
            }
        }
        return $srcs;
    }

    /** @return array<string,string> `ref ?? name` → file path of the files a serialised tree carries in `attachments`. */
    private static function jsonFileSrcs(string $json): array
    {
        $srcs = [];
        $doc  = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        foreach ($doc['attrs']['attachments'] ?? [] as $file) {
            if (isset($file['src'])) {
                $srcs[$file['ref'] ?? $file['name']] = $file['src'];
            }
        }
        return $srcs;
    }

    /** @return string[] The `src` of the `<markdown-styles>` of each `<markdown>` of a document. */
    private static function xmlMarkdownStylesSrcs(?\DOMXPath $xml): array
    {
        $srcs = [];
        foreach ($xml?->query('//markdown/markdown-styles') ?: [] as $styles) {
            if ($styles instanceof \DOMElement && $styles->getAttribute('src') !== '') {
                $srcs[] = $styles->getAttribute('src');
            }
        }
        return $srcs;
    }

    /** @return string[] The `src` of each `markdown-styles` in the markdown of any section of a serialised tree. */
    private static function jsonMarkdownStylesSrcs(string $json): array
    {
        $srcs = [];
        $doc  = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        foreach ($doc['nodes'] ?? [] as $section) {
            foreach ($section['nodes'] ?? [] as $child) {
                if (($child['type'] ?? null) !== 'markdown') {
                    continue;
                }
                foreach ($child['nodes'] ?? [] as $part) {
                    if (($part['type'] ?? null) === 'markdown-styles' && isset($part['attrs']['src'])) {
                        $srcs[] = $part['attrs']['src'];
                    }
                }
            }
        }
        return $srcs;
    }

    /**
     * @param 'fonts'|'images' $kind
     * @return array<string,string> `ref ?? name` → file path of the fonts or images a serialised tree
     *                              declares with a `src` in its `assets`.
     */
    private static function jsonAssetSrcs(string $json, string $kind): array
    {
        $srcs = [];
        $doc  = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
        foreach ($doc['attrs']['assets'][$kind] ?? [] as $asset) {
            if (isset($asset['src'])) {
                $srcs[$asset['ref'] ?? $asset['name']] = $asset['src'];
            }
        }
        return $srcs;
    }
}
