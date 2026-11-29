<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use Ifsnop\MartinezRueda\Algorithm;
use Ifsnop\MartinezRueda\Polygon;
use Ifsnop\MartinezRueda\Tests\Support\GeometryOracle;

include_once('autoloader.php');

/**
 * Regla de relleno de la librería: PAR-IMPAR (ISSUES.md #3, decisión tomada). Un punto está
 * dentro de un operando si lo rodea un número IMPAR de sus anillos. Consecuencias que se fijan
 * aquí, en todas las operaciones:
 *  - partes solapadas de un operando: el solape se cancela;
 *  - un anillo repetido se cancela (también con orientación contraria: se ignora la orientación);
 *  - con tres partes solapadas, la zona cubierta por las tres vuelve a estar dentro;
 *  - un anillo dentro de otro es un agujero por anidamiento, sea cual sea su orientación;
 *  - un anillo que se cruza consigo mismo sigue la misma regla (estrella de 5 puntas: el
 *    pentágono central queda fuera).
 * Para UNIR partes solapadas: un polígono por parte y unionMany() / union().
 */
final class FillRuleTest extends TestCase
{
    private const BIG = [[[-100, -100], [100, -100], [100, 100], [-100, 100]]];
    private const FAR = [[[1000, 1000], [1001, 1000], [1001, 1001]]];

    private static function poly(array $rings): Polygon
    {
        return Polygon::create()->fillFromArray($rings);
    }

    /**
     * ¿Está (x, y) dentro del operando P según cada camino de la librería? Todas las
     * operaciones deben aplicar la misma regla a P.
     */
    private function assertInsideByEveryOperation(array $p, float $x, float $y, bool $expected, string $what): void
    {
        $in = fn(Polygon $r) => GeometryOracle::inside($r->getArray(), $x, $y);
        $paths = [
            'union(P, vacío)'           => $in(Algorithm::union(self::poly($p), Polygon::create())),
            'difference(P, lejano)'     => $in(Algorithm::difference(self::poly($p), self::poly(self::FAR))),
            'intersect(P, grande)'      => $in(Algorithm::intersect(self::poly($p), self::poly(self::BIG))),
            'intersect(grande, P)'      => $in(Algorithm::intersect(self::poly(self::BIG), self::poly($p))),
            'NOT difference(grande, P)' => !$in(Algorithm::difference(self::poly(self::BIG), self::poly($p))),
            'NOT xor(P, grande)'        => !$in(Algorithm::xoring(self::poly($p), self::poly(self::BIG))),
            'unionMany([P])'            => $in(Algorithm::unionMany([self::poly($p)])),
        ];
        foreach ($paths as $path => $got) {
            $this->assertSame($expected, $got, sprintf('%s: (%g, %g) debería estar %s según %s', $what, $x, $y, $expected ? 'dentro' : 'fuera', $path));
        }
    }

    public function testOverlappingPartsCancel(): void
    {
        $p = [[[0, 0], [3, 0], [3, 3], [0, 3]], [[1, 1], [4, 1], [4, 4], [1, 4]]];
        $this->assertInsideByEveryOperation($p, 2.0, 2.0, false, 'solape de dos partes');
        $this->assertInsideByEveryOperation($p, 0.5, 0.5, true, 'solo la primera parte');
        $this->assertInsideByEveryOperation($p, 3.5, 3.5, true, 'solo la segunda parte');
    }

    public function testDuplicatedRingCancels(): void
    {
        $sq = [[0, 0], [3, 0], [3, 3], [0, 3]];
        $this->assertInsideByEveryOperation([$sq, $sq], 1.5, 1.5, false, 'anillo repetido');
        $this->assertSame([], Algorithm::union(self::poly([$sq, $sq]), Polygon::create())->getArray());
    }

    public function testOrientationIsIgnored(): void
    {
        $sq = [[0, 0], [3, 0], [3, 3], [0, 3]];
        $this->assertInsideByEveryOperation([$sq, array_reverse($sq)], 1.5, 1.5, false, 'anillo repetido con orientación contraria');
        // agujero por anidamiento aunque tenga la misma orientación que el exterior
        $hole = [[1, 1], [2, 1], [2, 2], [1, 2]];
        $this->assertInsideByEveryOperation([$sq, $hole], 1.5, 1.5, false, 'agujero con la misma orientación');
        $this->assertInsideByEveryOperation([$sq, array_reverse($hole)], 1.5, 1.5, false, 'agujero con orientación contraria');
        $this->assertInsideByEveryOperation([$sq, $hole], 0.5, 0.5, true, 'entre el exterior y el agujero');
    }

    public function testThreeOverlappingPartsAreInsideAgain(): void
    {
        $p = [[[0, 0], [4, 0], [4, 4], [0, 4]], [[1, 1], [5, 1], [5, 5], [1, 5]], [[2, 2], [6, 2], [6, 6], [2, 6]]];
        $this->assertInsideByEveryOperation($p, 3.0, 3.0, true, 'cubierto por las tres partes (impar)');
        $this->assertInsideByEveryOperation($p, 1.5, 1.5, false, 'cubierto por dos partes (par)');
        $this->assertInsideByEveryOperation($p, 0.5, 0.5, true, 'cubierto por una parte');
    }

    public function testSelfIntersectingRingFollowsTheSameRule(): void
    {
        // estrella de 5 puntas {5/2} trazada con un único anillo: el pentágono central queda rodeado dos veces
        $star = [];
        for ($i = 0; $i < 5; $i++) {
            $a = M_PI / 2 + $i * 4 * M_PI / 5;
            $star[] = [10 * cos($a), 10 * sin($a)];
        }
        $this->assertInsideByEveryOperation([$star], 0.0, 0.0, false, 'centro de la estrella');
        $this->assertInsideByEveryOperation([$star], 0.0, 8.0, true, 'punta superior de la estrella');
    }

    public function testToUnionOverlappingPartsUseOnePolygonPerPart(): void
    {
        $a = [[[0, 0], [3, 0], [3, 3], [0, 3]]];
        $b = [[[1, 1], [4, 1], [4, 4], [1, 4]]];
        $u = Algorithm::unionMany([self::poly($a), self::poly($b)])->getArray();
        $this->assertTrue(GeometryOracle::inside($u, 2.0, 2.0), 'unionMany une las partes: el solape queda dentro');
        $this->assertTrue(GeometryOracle::inside(Algorithm::union(self::poly($a), self::poly($b))->getArray(), 2.0, 2.0));
    }
}
