<?php

declare(strict_types=1);

namespace Glue\Tests;

use Glue\Exception\GlueException;
use Glue\GlueContainer;
use PHPUnit\Framework\TestCase;

/** Format 2.0 (CRC32 checksums) and legacy 1.x (FNV-1a 64) coexistence. */
class Format2Test extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/glue_fmt2_' . uniqid('', true);
        mkdir($this->dir, 0755, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->dir);
    }

    /** @return array<string,string> */
    private function data(): array
    {
        $d = [];
        for ($i = 0; $i < 40; $i++) {
            $d["k{$i}"] = str_repeat(chr(33 + $i % 90), ($i * 37) % 900 + 1);
        }

        return $d;
    }

    private function fill(string $path, int $fmt): void
    {
        $c = GlueContainer::create($path, 0, false, $fmt);
        foreach ($this->data() as $k => $v) {
            $c->add($k, $v);
        }
        $c->close();
    }

    private function headerVersion(string $path): int
    {
        $u = unpack('v', substr((string) file_get_contents($path), 6, 2));

        return (int) $u[1];
    }

    /** @return array<string,string> */
    private function snapshot(string $path): array
    {
        $c = GlueContainer::open($path, true);
        $out = [];
        foreach ($c->keys() as $k) {
            $out[$k] = $c->read($k)['data'];
        }
        $c->close();
        ksort($out);

        return $out;
    }

    public function testDefaultIsFormat2WithCrc32(): void
    {
        $p = $this->dir . '/a.glue';
        $c = GlueContainer::create($p);
        $c->add('x', 'hello world');
        $c->close();

        $this->assertSame(0x0200, $this->headerVersion($p));
        $raw = (string) file_get_contents($p);
        // index entry checksum (offset 12 inside the 64-byte entry) must be the zero-extended CRC32
        $c = GlueContainer::open($p, true);
        $this->assertSame('hello world', $c->read('x')['data']);
        $c->close();
        $this->assertStringContainsString(pack('P', crc32('hello world')), $raw);
    }

    public function testLegacyFormat1StillCreatedAndRead(): void
    {
        $p = $this->dir . '/a.glue';
        $this->fill($p, 1);
        $this->assertSame(0x0100, $this->headerVersion($p));
        $expected = $this->data();
        ksort($expected);
        $this->assertSame($expected, $this->snapshot($p));
    }

    public function testWritesOnLegacyFileStayLegacy(): void
    {
        $p = $this->dir . '/a.glue';
        $this->fill($p, 1);
        $c = GlueContainer::open($p);
        $c->add('extra', 'abc');
        $c->update('k3', 'changed');
        $c->delete('k4');
        $c->close();

        $this->assertSame(0x0100, $this->headerVersion($p));
        $snap = $this->snapshot($p);
        $this->assertSame('abc', $snap['extra']);
        $this->assertSame('changed', $snap['k3']);
        $this->assertArrayNotHasKey('k4', $snap);
    }

    public function testOptimizeKeepsFormatByDefault(): void
    {
        foreach ([1, 2] as $fmt) {
            $p = $this->dir . "/o{$fmt}.glue";
            $this->fill($p, $fmt);
            $c = GlueContainer::open($p);
            $c->delete('k1');
            $c->optimize();
            $c->close();
            $this->assertSame($fmt, $this->headerVersion($p) >> 8);
            $this->assertCount(39, $this->snapshot($p));
        }
    }

    public function testOptimizeUpgradeConvertsFormat1To2(): void
    {
        $p = $this->dir . '/u.glue';
        $this->fill($p, 1);
        $c = GlueContainer::open($p);
        $c->delete('k1');
        $c->optimize(true);
        $c->add('after_upgrade', 'zzz');
        $c->close();

        $this->assertSame(0x0200, $this->headerVersion($p));
        $expected = $this->data();
        unset($expected['k1']);
        $expected['after_upgrade'] = 'zzz';
        ksort($expected);
        $this->assertSame($expected, $this->snapshot($p));
    }

    public function testUpgradeRefusesCorruptPayloadAndLeavesFileIntact(): void
    {
        $p = $this->dir . '/c.glue';
        $this->fill($p, 1);
        $c = GlueContainer::open($p, true);
        $m = new \ReflectionProperty($c, 'index');
        $m->setAccessible(true);
        $off = $m->getValue($c)['k5']['dataOffset'] + GlueContainer::RECORD_HEADER_SIZE;
        $c->close();

        $raw = (string) file_get_contents($p);
        $raw[$off] = chr(ord($raw[$off]) ^ 0xFF);
        file_put_contents($p, $raw);
        $before = (string) file_get_contents($p);

        $c = GlueContainer::open($p);
        try {
            $c->optimize(true);
            $this->fail('upgrade must refuse a corrupt payload');
        } catch (GlueException $e) {
            $this->addToAssertionCount(1);
        }
        $c->close();

        $this->assertSame($before, (string) file_get_contents($p));
        $this->assertSame(0x0100, $this->headerVersion($p));
        $this->assertSame(['c.glue'], array_map('basename', glob($this->dir . '/*') ?: []));
    }

    public function testCrc32DetectsPayloadCorruption(): void
    {
        $p = $this->dir . '/d.glue';
        $this->fill($p, 2);
        $c = GlueContainer::open($p, true);
        $m = new \ReflectionProperty($c, 'index');
        $m->setAccessible(true);
        $off = $m->getValue($c)['k7']['dataOffset'] + GlueContainer::RECORD_HEADER_SIZE;
        $c->close();

        $raw = (string) file_get_contents($p);
        $raw[$off + 3] = chr(ord($raw[$off + 3]) ^ 0x01);
        file_put_contents($p, $raw);

        $c = GlueContainer::open($p, true);
        try {
            $c->read('k7');
            $this->fail('corrupt payload must be detected');
        } catch (GlueException $e) {
            $this->addToAssertionCount(1);
        }
        $this->assertSame($this->data()['k8'], $c->read('k8')['data']);
        $c->close();
    }

    public function testUnknownMajorVersionIsRejected(): void
    {
        $p = $this->dir . '/v.glue';
        $this->fill($p, 2);
        $raw = (string) file_get_contents($p);
        $raw = substr_replace($raw, pack('v', 0x0300), 6, 2);
        $raw = substr_replace($raw, pack('V', crc32(substr($raw, 0, 60))), 60, 4);
        file_put_contents($p, $raw);

        $this->expectException(GlueException::class);
        GlueContainer::open($p, true);
    }
}
