<?php

declare(strict_types=1);

namespace Glue\Tests;

use Glue\Exception\GlueException;
use Glue\GlueContainer;
use PHPUnit\Framework\TestCase;

/** The reader must reject damaged or hostile files with GlueException: no other error, no sparse growth. */
class ReaderRobustnessTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/glue_robust_' . uniqid('', true);
        mkdir($this->dir, 0755, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
    }

    private function base(int $fmt): string
    {
        $p = $this->dir . '/base.glue';
        @unlink($p);
        $c = GlueContainer::create($p, 0, true, $fmt);
        for ($i = 0; $i < 8; $i++) {
            $c->add("k{$i}", str_repeat('x', 100 + $i * 40));
        }
        $c->delete('k2');          // leaves one free block in the Free-Space Map
        $c->close();

        return (string) file_get_contents($p);
    }

    /** Recomputes the footer index checksum and the header CRC so the damage reaches the deeper checks. */
    private function repair(string $raw): string
    {
        $ver = unpack('v', substr($raw, 6, 2))[1];
        $o = unpack('Pix/Pfm', substr($raw, 28, 16));
        if ($o['ix'] >= 0 && $o['fm'] >= $o['ix'] && $o['fm'] <= strlen($raw)) {
            $data = substr($raw, $o['ix'], $o['fm'] - $o['ix']);
            $cs = (($ver >> 8) >= 2) ? crc32($data) : unpack('J', hash('fnv1a64', $data, true))[1];
            $raw = substr_replace($raw, pack('P', $cs), strlen($raw) - 32, 8);
        }

        return substr_replace($raw, pack('V', crc32(substr($raw, 0, 60))), 60, 4);
    }

    /** @return array{ix:int, fm:int} */
    private function offsets(string $raw): array
    {
        return unpack('Pix/Pfm', substr($raw, 28, 16));
    }

    private function assertRejected(string $raw, bool $readOnly): void
    {
        $p = $this->dir . '/damaged.glue';
        file_put_contents($p, $raw);
        $before = filesize($p);
        try {
            $c = GlueContainer::open($p, $readOnly);
            foreach ($c->keys() as $k) {
                $c->read($k);
            }
            if (!$readOnly) {
                $c->add('x', 'y');
            }
            $c->close();
            $this->fail('damaged file was accepted');
        } catch (GlueException $e) {
            $this->addToAssertionCount(1);
        }
        clearstatcache();
        $this->assertLessThan(1000000, filesize($p) - $before);
    }

    public function testFreeBlockWithHugeSize(): void
    {
        foreach ([1, 2] as $fmt) {
            $raw = $this->base($fmt);
            $raw = substr_replace($raw, pack('PP', 64, -1), $this->offsets($raw)['fm'], 16);
            $this->assertRejected($this->repair($raw), false);
        }
    }

    public function testIndexEntryWithHugeKeyOffset(): void
    {
        foreach ([1, 2] as $fmt) {
            $raw = $this->base($fmt);
            $raw = substr_replace($raw, pack('P', -1), $this->offsets($raw)['ix'], 8);
            $this->assertRejected($this->repair($raw), true);
        }
    }

    public function testIndexEntryWithRecordOutsideDataArea(): void
    {
        foreach ([1, 2] as $fmt) {
            $raw = $this->base($fmt);
            $raw = substr_replace($raw, pack('P', 1 << 40), $this->offsets($raw)['ix'] + 20, 8);
            $this->assertRejected($this->repair($raw), true);
        }
    }

    public function testHeaderOffsetsBeyondFile(): void
    {
        foreach ([1, 2] as $fmt) {
            $raw = $this->base($fmt);
            $raw = substr_replace($raw, pack('P', 1 << 62), 36, 8);
            $this->assertRejected($this->repair($raw), false);
        }
    }

    public function testOverlappingFreeBlockIsRefusedForWriters(): void
    {
        foreach ([1, 2] as $fmt) {
            $raw = $this->base($fmt);
            $o = $this->offsets($raw);
            $rec = unpack('P', substr($raw, $o['ix'] + 20, 8))[1];   // first entry's record offset
            $raw = substr_replace($raw, pack('PP', $rec, 64), $o['fm'], 16);
            $this->assertRejected($this->repair($raw), false);
        }
    }
}
