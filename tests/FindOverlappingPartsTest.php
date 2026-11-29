<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Ifsnop\MartinezRueda\Algorithm;
use Ifsnop\MartinezRueda\Polygon;
use Ifsnop\MartinezRueda\Tests\Support\GeometryOracle;
use Ifsnop\MartinezRueda\Tests\Support\RadarCoverage;

include_once('autoloader.php');

/**
 * Algorithm::findOverlappingParts(): reports which parts of a multi-part geometry overlap,
 * because the even-odd fill rule cancels those overlaps in every operation (ISSUES.md #3).
 */
final class FindOverlappingPartsTest extends TestCase
{
    private static function square(float $x, float $y, float $size): array
    {
        return [[[$x, $y], [$x + $size, $y], [$x + $size, $y + $size], [$x, $y + $size]]];
    }

    public function testSeparatePartsDoNotOverlap(): void
    {
        $this->assertSame([], Algorithm::findOverlappingParts([self::square(0, 0, 1), self::square(5, 5, 1)]));
    }

    public function testPartsThatOnlyTouchDoNotOverlap(): void
    {
        $edge = [self::square(0, 0, 1), self::square(1, 0, 1)];          // shared edge
        $corner = [self::square(0, 0, 1), self::square(1, 1, 1)];        // shared vertex
        $this->assertSame([], Algorithm::findOverlappingParts($edge));
        $this->assertSame([], Algorithm::findOverlappingParts($corner));
        $grid = [];
        for ($i = 0; $i < 6; $i++) {
            for ($j = 0; $j < 6; $j++) {
                $grid[] = self::square($i, $j, 1);
            }
        }
        $this->assertSame([], Algorithm::findOverlappingParts($grid), 'a grid of touching parcels has no overlaps');
    }

    public function testOverlappingPartsAreReportedWithTheirArea(): void
    {
        $result = Algorithm::findOverlappingParts([self::square(0, 0, 3), self::square(1, 1, 3)]);
        $this->assertCount(1, $result);
        $this->assertSame([0, 1], $result[0]['parts']);
        $this->assertEqualsWithDelta(4.0, $result[0]['area'], 1e-12);   // common square [1,3] x [1,3]
    }

    public function testOnlyTheOverlappingPairsAreReported(): void
    {
        // A overlaps B, B overlaps C, A and C are apart
        $result = Algorithm::findOverlappingParts([self::square(0, 0, 2), self::square(1, 0, 2), self::square(2.5, 0, 2)]);
        $this->assertSame([[0, 1], [1, 2]], array_column($result, 'parts'));
        $this->assertEqualsWithDelta(2.0, $result[0]['area'], 1e-12);
        $this->assertEqualsWithDelta(1.0, $result[1]['area'], 1e-12);
    }

    public function testAPartInsideAnotherOverlapsEvenWithoutBoundaryCrossings(): void
    {
        $result = Algorithm::findOverlappingParts([self::square(0, 0, 10), self::square(2, 2, 1)]);
        $this->assertCount(1, $result);
        $this->assertEqualsWithDelta(1.0, $result[0]['area'], 1e-12);
    }

    public function testADuplicatedPartOverlapsCompletely(): void
    {
        $result = Algorithm::findOverlappingParts([self::square(0, 0, 2), self::square(0, 0, 2)]);
        $this->assertCount(1, $result);
        $this->assertEqualsWithDelta(4.0, $result[0]['area'], 1e-12);
    }

    public function testAnIslandInsideAHoleDoesNotOverlap(): void
    {
        $land = [[[0, 0], [10, 0], [10, 10], [0, 10]], [[2, 2], [8, 2], [8, 8], [2, 8]]];   // with a lake
        $island = [[[4, 4], [6, 4], [6, 6], [4, 6]]];                                          // inside the lake
        $this->assertSame([], Algorithm::findOverlappingParts([$land, $island]));
        $this->assertCount(1, Algorithm::findOverlappingParts([$land, self::square(1, 1, 2)]), 'crossing the lake shore overlaps the land');
    }

    public function testKeysArePreservedAndPolygonsAccepted(): void
    {
        $result = Algorithm::findOverlappingParts([
            'north' => Polygon::create()->fillFromArray(self::square(0, 1, 2)),
            'south' => self::square(0, 0, 2),
        ]);
        $this->assertSame(['north', 'south'], $result[0]['parts']);
    }

    public function testFewerThanTwoPartsNeverOverlap(): void
    {
        $this->assertSame([], Algorithm::findOverlappingParts([]));
        $this->assertSame([], Algorithm::findOverlappingParts([self::square(0, 0, 1)]));
    }

    public function testInvertedPartsAreRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        Algorithm::findOverlappingParts([Polygon::create()->fillFromArray(self::square(0, 0, 1), true), self::square(5, 5, 1)]);
    }

    public function testRelativeToleranceIgnoresTinyOverlaps(): void
    {
        $parts = [self::square(0, 0, 1), self::square(0.9999999, 0, 1)];   // overlap area 1e-7 of ~2
        $this->assertCount(1, Algorithm::findOverlappingParts($parts));
        $this->assertSame([], Algorithm::findOverlappingParts($parts, null, 1e-6));
    }

    /**
     * Realistic case: radar coverages loaded as the parts of one geometry. The reported pairs
     * must be exactly the pairs that really overlap, checked independently of the library:
     * points are sampled inside the intersection of each pair's bounding boxes (computed
     * from the coordinates), so small overlaps aren't missed. Sampling the whole area isn't
     * enough: in this scenario coverages 1 and 2 share only ~15 km² of a ~50,000 km² box.
     */
    public function testRadarCoveragesLoadedAsOneGeometry(): void
    {
        $coverages = RadarCoverage::generate(1, 4, null, false, 180)['coverages'];
        $reported = array_map(fn($r) => implode('-', $r['parts']), Algorithm::findOverlappingParts($coverages));
        $this->assertNotEmpty($reported);

        $bbox = function (array $rings): array {
            $pts = array_merge(...$rings);
            return [min(array_column($pts, 0)), min(array_column($pts, 1)), max(array_column($pts, 0)), max(array_column($pts, 1))];
        };
        mt_srand(3);
        $overlapping = [];
        $n = count($coverages);
        for ($a = 0; $a < $n; $a++) {
            for ($b = $a + 1; $b < $n; $b++) {
                [$ax0, $ay0, $ax1, $ay1] = $bbox($coverages[$a]);
                [$bx0, $by0, $bx1, $by1] = $bbox($coverages[$b]);
                [$x0, $y0, $x1, $y1] = [max($ax0, $bx0), max($ay0, $by0), min($ax1, $bx1), min($ay1, $by1)];
                if ($x0 >= $x1 || $y0 >= $y1) {
                    continue;
                }
                for ($k = 0; $k < 5000; $k++) {
                    $x = $x0 + mt_rand() / mt_getrandmax() * ($x1 - $x0);
                    $y = $y0 + mt_rand() / mt_getrandmax() * ($y1 - $y0);
                    if (GeometryOracle::inside($coverages[$a], $x, $y) && GeometryOracle::inside($coverages[$b], $x, $y)) {
                        $overlapping[] = "$a-$b";
                        break;
                    }
                }
            }
        }
        sort($reported);
        $this->assertSame($overlapping, $reported, 'reported pairs must be exactly the pairs that share area');
    }
}
