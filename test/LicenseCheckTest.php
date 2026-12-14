<?php

declare(strict_types=1);

namespace Lpdf\Tests;

use Lpdf\Engine\EngineOptions;
use Lpdf\Engine\Runner;
use Lpdf\L;
use Lpdf\PdfEngine;
use PHPUnit\Framework\TestCase;

/**
 * What the engine makes of a license key. A key that comes back licensed is signed with the key this build trusts,
 * which a test has no way to make: the engine's answers here are the ones every build gives, and a paid key's report
 * comes from a small WebAssembly module of the test's own, which `wasmtime` runs in place of the engine.
 */
final class LicenseCheckTest extends TestCase
{
    private const PAID_REPORT = <<<'JSON'
        {"status":"released_after_term","product":"lpdf","tier":"professional","covers":"2027-03-04T00:00:00Z","license":"L-7K3M9Q","key":3}
        JSON;

    // Writes PAID_REPORT, as the engine writes its answer.
    private const PAID_ON_A_LATER_RELEASE = <<<'WAT'
        (module
          (import "wasi_snapshot_preview1" "fd_write" (func $write (param i32 i32 i32 i32) (result i32)))
          (memory (export "memory") 1)
          (data (i32.const 32) "{\"status\":\"released_after_term\",\"product\":\"lpdf\",\"tier\":\"professional\",\"covers\":\"2027-03-04T00:00:00Z\",\"license\":\"L-7K3M9Q\",\"key\":3}")
          (func (export "_start")
            (i32.store (i32.const 16) (i32.const 32))
            (i32.store (i32.const 20) (i32.const 132))
            (drop (call $write (i32.const 1) (i32.const 16) (i32.const 1) (i32.const 24)))))
        WAT;

    /** @var list<string> */
    private array $standIns = [];

    protected function tearDown(): void
    {
        foreach ($this->standIns as $path) {
            @unlink($path);
        }
    }

    public function testWithoutAKeyTheEngineIsNotLicensed(): void
    {
        $this->assertSame(['status' => 'no_key'], L::engine()->checkLicenseKey());
    }

    public function testAKeyThatIsNotATokenIsMalformed(): void
    {
        $this->assertSame('malformed', L::engine()->checkLicenseKey('not-a-key')['status']);
        $this->assertSame('malformed', L::engine()->setLicenseKey('not-a-key')->checkLicenseKey()['status']);
    }

    public function testAPaidKeyOnALaterReleaseReportsTheEndOfItsTerm(): void
    {
        $check = $this->standIn(self::PAID_ON_A_LATER_RELEASE)->checkLicenseKey('paid-key');

        $this->assertSame(json_decode(self::PAID_REPORT, true), $check);
        $this->assertSame('released_after_term', $check['status']);
        $this->assertSame('2027-03-04T00:00:00Z', $check['covers']);
    }

    /** An engine that runs the module `$wat` with wasmtime in place of the engine's binary. */
    private function standIn(string $wat): PdfEngine
    {
        RunnerSupport::need(Runner::Wasm);
        $path = tempnam(sys_get_temp_dir(), 'lpdf-stand-in-');
        $this->assertIsString($path);
        file_put_contents($path, $wat);
        $this->standIns[] = $path;
        return L::engine(new EngineOptions(wasmBinary: $path, runner: Runner::Wasm));
    }
}
