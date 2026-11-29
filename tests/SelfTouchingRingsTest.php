<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Ifsnop\MartinezRueda\Algorithm;
use Ifsnop\MartinezRueda\Point;
use Ifsnop\MartinezRueda\Polygon;
use Ifsnop\MartinezRueda\Tests\Support\RegionComparator;

include_once('autoloader.php');

/**
 * Splitting of self-touching result rings into simple cycles (Algorithm::polygon() →
 * splitSelfTouchingRegions), and its cost: it runs on every ring of every result, so it
 * must be linear in the ring size (ISSUES.md #13).
 */
final class SelfTouchingRingsTest extends TestCase
{
    /** @return list<list<array{float, float}>> */
    private static function split(array $ring): array
    {
        $m = new ReflectionMethod(Algorithm::class, 'splitSelfTouchingRegions');
        $points = array_map(fn($p) => new Point((float)$p[0], (float)$p[1]), $ring);
        return array_map(fn($r) => array_map(fn(Point $p) => [$p->x, $p->y], $r), $m->invoke(null, [$points]));
    }

    public static function provideSelfTouchingRings(): array
    {
        return [
            'figure 8: two squares joined at a vertex' => [
                [[0, 0], [1, 0], [1, 1], [2, 1], [2, 2], [1, 2], [1, 1], [0, 1]], 2],
            'three petals around one point' => [
                [[0, 0], [1, -1], [2, 0], [1, 1], [0, 0], [-1, 1], [-2, 0], [-1, -1], [0, 0], [1, 2], [0, 3], [-1, 2]], 3],
            'two different contact points' => [
                [[0, 0], [4, 0], [4, 1], [3, 1], [3, 2], [4, 2], [4, 1], [5, 1], [5, 3], [1, 3], [1, 2], [2, 2], [2, 1], [1, 1], [1, 2], [0, 2]], 3],
            'petal nested inside a loop' => [
                [[0, 0], [6, 0], [6, 6], [3, 6], [3, 4], [4, 4], [4, 3], [3, 3], [3, 4], [2, 4], [2, 2], [3, 2], [3, 3], [2, 3], [2, 4], [3, 4], [3, 6], [0, 6]], 3],
            'first vertex repeated' => [
                [[0, 0], [2, 0], [2, 2], [0, 0], [-2, 0], [-2, -2]], 2],
            'no repeated vertex' => [
                [[0, 0], [3, 0], [3, 3], [0, 3]], 1],
        ];
    }

    /**
     * @dataProvider provideSelfTouchingRings
     */
    public function testSelfTouchingRingIsSplitIntoSimpleCycles(array $ring, int $expectedCycles): void
    {
        $cycles = self::split($ring);
        $this->assertCount($expectedCycles, $cycles);
        foreach ($cycles as $c) {
            $this->assertGreaterThanOrEqual(3, count($c));
            $keys = array_map('json_encode', $c);
            $this->assertSame(count($keys), count(array_unique($keys)), 'every cycle must be simple: ' . json_encode($c));
        }
        $this->assertTrue(RegionComparator::equal([$ring], $cycles, null, $why), "the cycles must cover the ring's region: $why");
    }

    public function testUnionOfSquaresTouchingAtACornerGivesTwoSimpleRings(): void
    {
        $a = Polygon::create()->fillFromArray([[[0, 0], [1, 0], [1, 1], [0, 1]]]);
        $b = Polygon::create()->fillFromArray([[[1, 1], [2, 1], [2, 2], [1, 2]]]);
        $u = Algorithm::union($a, $b)->getArray();
        $this->assertCount(2, $u);
        foreach ($u as $ring) {
            $this->assertCount(4, $ring);
        }
        $this->assertTrue(RegionComparator::equal($u, [[[0, 0], [1, 0], [1, 1], [0, 1]], [[1, 1], [2, 1], [2, 2], [1, 2]]], null, $why), (string)$why);
    }

    // ── performance (ISSUES.md #13) ──────────────────────────────────────────

    /** A ring of $n vertices, without repeats, around the origin. */
    private static function wavyCircle(int $n): array
    {
        $ring = [];
        for ($k = 0; $k < $n; $k++) {
            $a = 2 * M_PI * $k / $n;
            $r = 1 + 0.01 * sin(37 * $a);
            $ring[] = [$r * cos($a), $r * sin($a)];
        }
        return $ring;
    }

    /**
     * Splitting an 8000-vertex ring took ~2 s with the old pairwise scan (n²/2 = 3.2e7
     * comparisons); the linear version takes a few milliseconds. The limit is generous so
     * that slow machines don't fail it, but the quadratic version can't pass it.
     */
    public function testSplittingALargeRingIsFast(): void
    {
        $ring = self::wavyCircle(8000);
        $t = microtime(true);
        $cycles = self::split($ring);
        $elapsed = microtime(true) - $t;
        $this->assertCount(1, $cycles);
        $this->assertLessThan(0.5, $elapsed, sprintf('splitting an 8000-vertex ring took %.3f s', $elapsed));
    }

    /**
     * End to end: an operation producing a ring 4× larger must take about 4-5× longer (the
     * sweep is O(n log n)), not ~16× (the old quadratic split dominated: a 10000-vertex
     * union took 3.8 s, 83% of it in the split). Measured as a ratio, so it doesn't depend
     * on the machine's speed; best of 3 runs to reduce noise.
     */
    public function testOperationTimeScalesLinearlyWithRingSize(): void
    {
        $square = Polygon::create()->fillFromArray([[[0.9, -0.05], [1.2, -0.05], [1.2, 0.05], [0.9, 0.05]]]);
        $time = function (int $n) use ($square): float {
            $circle = Polygon::create()->fillFromArray([self::wavyCircle($n)]);
            $best = INF;
            for ($i = 0; $i < 3; $i++) {
                $t = microtime(true);
                Algorithm::union($circle, $square);
                $best = min($best, microtime(true) - $t);
            }
            return $best;
        };
        $small = $time(2000);
        $large = $time(8000);
        $this->assertLessThan(8.0, $large / $small,
            sprintf('4× more vertices took %.1f× longer (%.3f s → %.3f s)', $large / $small, $small, $large));
    }
}
