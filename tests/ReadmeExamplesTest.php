<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Ifsnop\MartinezRueda\Algorithm;
use Ifsnop\MartinezRueda\Polygon;
use Ifsnop\MartinezRueda\Tests\Support\RegionComparator;

include_once('autoloader.php');

/**
 * Ejecuta los ejemplos de código de la API de bajo nivel TAL COMO ESTÁN EN EL README y
 * comprueba que dan lo mismo que las operaciones de alto nivel. El ejemplo del README
 * llevaba tiempo sin funcionar (selectUnion() con un argumento en vez de tres) sin que
 * nada lo detectase; si la API cambia sin actualizar la documentación, esto falla.
 */
final class ReadmeExamplesTest extends TestCase
{
    private const CASES = [
        'solapados'     => [[[0, 0], [10, 0], [10, 10], [0, 10]], [[5, 5], [15, 5], [15, 15], [5, 15]]],
        'B dentro de A' => [[[0, 0], [10, 0], [10, 10], [0, 10]], [[2, 2], [4, 2], [4, 4], [2, 4]]],
        'disjuntos'     => [[[0, 0], [1, 0], [1, 1], [0, 1]], [[5, 5], [6, 5], [6, 6]]],
    ];

    /** Bloque ```php que sigue al encabezado dado en el README ($nth: 0 = el primero). */
    private static function readmeBlock(string $heading, int $nth = 0): string
    {
        $readme = (string)file_get_contents(__DIR__ . '/../README.md');
        $pos = strpos($readme, $heading);
        self::assertNotFalse($pos, "no se encuentra el encabezado «{$heading}» en el README");
        // only blocks before the next heading of the same or higher level
        $section = substr($readme, $pos + strlen($heading));
        if (preg_match('/\n#{1,3} /', $section, $h, PREG_OFFSET_CAPTURE)) {
            $section = substr($section, 0, $h[0][1]);
        }
        preg_match_all('/```php\n(.*?)```/s', $section, $m);
        self::assertArrayHasKey($nth, $m[1], "no hay bloque php nº $nth tras «{$heading}»");
        return $m[1][$nth];
    }

    /** Ejecuta un bloque con las variables dadas y devuelve las variables resultantes. */
    private static function runBlock(string $code, array $vars): array
    {
        return (static function (string $__code, array $__vars): array {
            extract($__vars);
            eval('use Ifsnop\MartinezRueda\Algorithm; use Ifsnop\MartinezRueda\Polygon; ' . $__code);
            return get_defined_vars();
        })($code, $vars);
    }

    public static function provideCases(): array
    {
        return array_map(fn($c) => $c, self::CASES);
    }

    /**
     * @dataProvider provideCases
     */
    public function testLowLevelApiSection(array $a, array $b): void
    {
        $pa = Polygon::create()->fillFromArray([$a]);
        $pb = Polygon::create()->fillFromArray([$b]);
        $vars = self::runBlock(self::readmeBlock('### API de bajo nivel (para pipelines manuales)'), ['polygon1' => $pa, 'polygon2' => $pb]);
        $this->assertInstanceOf(Polygon::class, $vars['result']);
        $this->assertTrue(RegionComparator::equal($vars['result']->getArray(), Algorithm::union($pa, $pb)->getArray(), null, $why), (string)$why);
    }

    /**
     * @dataProvider provideCases
     */
    public function testManualPipelineExample(array $a, array $b): void
    {
        $pa = Polygon::create()->fillFromArray([$a]);
        $pb = Polygon::create()->fillFromArray([$b]);
        $vars = self::runBlock(self::readmeBlock('### Ejemplo 5: Pipeline manual (máximo control)'), ['polyA' => $pa, 'polyB' => $pb]);
        $this->assertTrue(RegionComparator::equal($vars['union']->getArray(), Algorithm::union($pa, $pb)->getArray(), null, $why), "union: $why");
        $this->assertTrue(RegionComparator::equal($vars['inter']->getArray(), Algorithm::intersect($pa, $pb)->getArray(), null, $why), "intersect: $why");
    }

    /**
     * The projected-coordinates workaround (ISSUES.md #8), run as written on UTM parcel grids
     * rounded to cm: its results must be right, while operating on the metres directly gets
     * at least one of the same cases wrong (otherwise the example would prove nothing).
     */
    public function testProjectedCoordinatesWorkaround(): void
    {
        $block = self::readmeBlock('### Coordinate systems: lon/lat and projected coordinates');
        $union = fn(bool $a, bool $b) => $a || $b;
        $rawWrong = 0;
        mt_srand(crc32('rotgrid') ^ 1);
        for ($it = 0; $it < 20; $it++) {
            [$a, $b] = \Ifsnop\MartinezRueda\Tests\Support\PolygonGenerator::generate('rotgrid');
            $a = \Ifsnop\MartinezRueda\Tests\Support\PolygonGenerator::transform($a, [450000.0, 4500000.0], 1000.0, 2);
            $b = \Ifsnop\MartinezRueda\Tests\Support\PolygonGenerator::transform($b, [450000.0, 4500000.0], 1000.0, 2);
            $all = array_merge(...array_merge($a, $b));
            $xs = array_column($all, 0);
            $ys = array_column($all, 1);
            $pts = [];
            for ($k = 0; $k < 300; $k++) {
                $pts[] = [min($xs) + mt_rand() / mt_getrandmax() * (max($xs) - min($xs)),
                          min($ys) + mt_rand() / mt_getrandmax() * (max($ys) - min($ys))];
            }
            $eps = 0.02;                                            // two data quanta (cm)
            $vars = self::runBlock($block, ['utmA' => $a, 'utmB' => $b]);
            $this->assertSame(0, \Ifsnop\MartinezRueda\Tests\Support\GeometryOracle::countWrong($a, $b, $vars['result'], $union, $pts, $eps),
                "README workaround gives a wrong union (iteration $it)");
            $raw = Algorithm::union(Polygon::create()->fillFromArray($a), Polygon::create()->fillFromArray($b))->getArray();
            $rawWrong += \Ifsnop\MartinezRueda\Tests\Support\GeometryOracle::countWrong($a, $b, $raw, $union, $pts, $eps) > 0 ? 1 : 0;
        }
        $this->assertGreaterThan(0, $rawWrong, 'the metres-as-they-are union should fail somewhere, or this example proves nothing');
    }

    /**
     * The findOverlappingParts() usage example, run as written: it reads 'coverages.geojson'
     * from the working directory, so a temporary one with two overlapping parts is provided.
     */
    public function testFindOverlappingPartsExample(): void
    {
        $dir = sys_get_temp_dir() . '/mr-readme-' . getmypid();
        @mkdir($dir);
        file_put_contents("$dir/coverages.geojson", json_encode(['type' => 'FeatureCollection', 'features' => [[
            'type' => 'Feature', 'properties' => null, 'geometry' => ['type' => 'MultiPolygon', 'coordinates' => [
                [[[0, 0], [3, 0], [3, 3], [0, 3], [0, 0]]],
                [[[1, 1], [4, 1], [4, 4], [1, 4], [1, 1]]],
            ]],
        ]]]));
        $cwd = getcwd();
        chdir($dir);
        ob_start();
        try {
            $vars = self::runBlock(self::readmeBlock('### Validating input: `findOverlappingParts()`', 1), []);
        } finally {
            $output = (string)ob_get_clean();
            chdir((string)$cwd);
            @unlink("$dir/coverages.geojson");
            @rmdir($dir);
        }
        $this->assertStringContainsString('parts 0 and 1 overlap (4.000000 square units)', $output);
        $this->assertTrue(\Ifsnop\MartinezRueda\Tests\Support\GeometryOracle::inside($vars['merged']->getArray(), 2.0, 2.0),
            'the union of the parts covers their overlap');
    }
}
