<?php

declare(strict_types=1);

namespace Glue\Tests;

use Glue\Exception\GlueException;
use Glue\GlueContainer;
use PHPUnit\Framework\TestCase;

/**
 * Rollback-journal regression tests. An interrupted transaction is simulated by calling the private
 * beginTxn(), clobbering the region a real write would overwrite, and dropping the container without
 * commit (exactly what a killed process leaves behind).
 */
class CrashSafetyTest extends TestCase
{
    private string $dir;
    private string $path;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/glue_crash_' . uniqid('', true);
        mkdir($this->dir, 0755, true);
        $this->path = $this->dir . '/t.glue';
        $c = GlueContainer::create($this->path);
        for ($i = 0; $i < 30; $i++) {
            $c->add(sprintf('k%02d', $i), str_repeat(chr(65 + $i % 26), 50 + $i * 13));
        }
        $c->close();
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
    }

    /** @return array<string,string> */
    private function snapshot(): array
    {
        $c = GlueContainer::open($this->path, true);
        $out = [];
        foreach ($c->keys() as $k) {
            $out[$k] = $c->read($k)['data'];
        }
        $c->close();
        ksort($out);

        return $out;
    }

    private function call(GlueContainer $c, string $method, mixed ...$args): mixed
    {
        $m = new \ReflectionMethod($c, $method);
        $m->setAccessible(true);

        return $m->invoke($c, ...$args);
    }

    /** Starts a transaction and destroys the old Key Store/Index/Free Map, then "dies". */
    private function interruptedWrite(): void
    {
        $c = GlueContainer::open($this->path);
        $this->call($c, 'beginTxn');
        $ks = (new \ReflectionProperty($c, 'keyStoreOffset'));
        $ks->setAccessible(true);
        $this->call($c, 'writeExactAt', $ks->getValue($c), str_repeat("\xAB", 4096));
        $this->call($c, 'flushSync');
        // no commit, no rollback, no close(): the process is gone
        $h = new \ReflectionProperty($c, 'handle');
        $h->setAccessible(true);
        $res = $h->getValue($c);
        $h->setValue($c, null);
        fclose($res);
    }

    public function testInterruptedWriteIsRolledBackOnOpen(): void
    {
        $before = $this->snapshot();
        $this->interruptedWrite();
        $this->assertFileExists($this->path . '.journal');

        $c = GlueContainer::open($this->path);
        $after = [];
        foreach ($c->keys() as $k) {
            $after[$k] = $c->read($k)['data'];
        }
        $c->close();
        ksort($after);

        $this->assertSame($before, $after);
        $this->assertFileDoesNotExist($this->path . '.journal');
    }

    public function testHotJournalRefusesReadOnlyOpen(): void
    {
        $this->interruptedWrite();
        try {
            GlueContainer::open($this->path, true);
            $this->fail('read-only open must refuse a hot journal');
        } catch (GlueException $e) {
            $this->assertStringContainsString('hot rollback journal', $e->getMessage());
        }
        GlueContainer::open($this->path)->close();   // read-write open recovers
        GlueContainer::open($this->path, true)->close();
    }

    public function testTornJournalIsIgnored(): void
    {
        $before = $this->snapshot();
        file_put_contents($this->path . '.journal', 'GLUEJRN1' . str_repeat("\0", 10));
        $c = GlueContainer::open($this->path);
        $c->close();
        $this->assertSame($before, $this->snapshot());
        $this->assertFileDoesNotExist($this->path . '.journal');
    }

    public function testNormalOperationsLeaveNoJournalBehind(): void
    {
        $c = GlueContainer::open($this->path);
        $c->add('x', 'one');
        $c->update('k03', 'two');
        $c->delete('k04');
        $c->close();
        $this->assertFileDoesNotExist($this->path . '.journal');
        $this->assertSame('two', $this->snapshot()['k03']);
    }
}
