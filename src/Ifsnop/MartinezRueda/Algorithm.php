<?php

declare(strict_types=1);

namespace Ifsnop\MartinezRueda;

final class Algorithm
{
    public const TOLERANCE = 1e-12; // 1e-8 equivale a un milímetro en la superficie terrestre
    // Tolerancia ADIMENSIONAL (fracción de la longitud del segmento) con la que el barrido
    // considera que un cruce cae en un extremo (Point::__calcAlongUsingValue). No es la raíz
    // de nada: el parámetro que compara no está elevado al cuadrado. Absorbe el error de
    // coma flotante de los puntos de cruce calculados; los desplazamientos reales de datos
    // redondeados los corrige la normalización de entradas (InputNormalizer, ISSUES.md #2).
    public const TOLERANCE_SQRT = 1e-6;
    public const TOLERANCE_INV = 1.0 / Algorithm::TOLERANCE;

    private static function pointKey(Point $p): string
    {
        if ($p->_cachedKey !== null) {
            return $p->_cachedKey;
        }
        $p->_cachedKey = (int)round($p->x * Algorithm::TOLERANCE_INV) . ',' . (int)round($p->y * Algorithm::TOLERANCE_INV);
        return $p->_cachedKey;
    }

    /**
     * Invierte el orden de los nodos en una cadena y actualiza los índices correspondientes.
     */
    private static function reverseChainIdx(
        array &$chains,
        array &$headIndex,
        array &$tailIndex,
        int $id
    ): void {
        $oldHeadKey = self::pointKey($chains[$id][0]);
        $oldTailKey = self::pointKey(end($chains[$id]));
        $chains[$id] = array_reverse($chains[$id]);
        unset($headIndex[$oldHeadKey], $tailIndex[$oldTailKey]);
        $headIndex[$oldTailKey] = $id;
        $tailIndex[$oldHeadKey] = $id;
    }
    /**
     * Añade una cadena a otra y actualiza los índices correspondientes.
     */
    private static function appendChainIdx(
        array &$chains,
        array &$headIndex,
        array &$tailIndex,
        int $id1,
        int $id2
    ): void {
        if (!isset($chains[$id1], $chains[$id2])) {
            return;
        }
        $chain1 = &$chains[$id1];
        $chain2 = &$chains[$id2];
        $lenC1  = count($chain1);
        $lenC2  = count($chain2);
        // Capturar claves externas ANTES de cualquier modificación
        $headKey2Ext = self::pointKey($chain2[0]);
        $tailKey2Ext = self::pointKey($chain2[$lenC2 - 1]);
        $tailKey1Ext = self::pointKey($chain1[$lenC1 - 1]);
        // Simplificación colineal en el punto de empalme
        $tail = $chain1[$lenC1 - 1];
        $head = $chain2[0];
        if ($lenC1 >= 2) {
            $tail2 = $chain1[$lenC1 - 2];
            if (Point::collinear($tail2, $tail, $head)) {
                array_pop($chain1);
                $tail = $tail2;
            }
        }
        if ($lenC2 >= 2) {
            $head2 = $chain2[1];
            if (Point::collinear($tail, $head, $head2)) {
                array_shift($chain2);
            }
        }
        // Actualizar índices
        unset($tailIndex[$tailKey1Ext], $headIndex[$headKey2Ext]);
        unset($tailIndex[$tailKey2Ext]);
        // Fusionar chain1 ← chain2
        $chains[$id1] = array_merge($chain1, $chain2);
        $tailIndex[$tailKey2Ext] = $id1;
        // Eliminar chain2 en O(1)
        unset($chains[$id2]);
    }
    /**
     * Crea un objeto PolySegments a partir de un array de segmentos.
     */
    private static function makePolySegments(array $segments, bool $isInverted): PolySegments
    {
        return new PolySegments(
            segments: $segments,
            isInverted: $isInverted,
            bounds: self::segmentsBounds($segments)
        );
    }
    /**
     * Crea un objeto PolySegments vacío.
     */
    private static function emptyPolySegments(bool $isInverted = false): PolySegments
    {
        return new PolySegments([], $isInverted, null);
    }
    /**
     * Calcula los límites de un array de segmentos.
     */
    private static function segmentsBounds(array $segments): ?array
    {
        if (empty($segments)) {
            return null;
        }

        $minX = INF;
        $minY = INF;
        $maxX = -INF;
        $maxY = -INF;

        foreach ($segments as $s) {
            if ($s->minX < $minX) $minX = $s->minX;
            if ($s->minY < $minY) $minY = $s->minY;
            if ($s->maxX > $maxX) $maxX = $s->maxX;
            if ($s->maxY > $maxY) $maxY = $s->maxY;
        }

        return [$minX, $minY, $maxX, $maxY];
    }

    /**
     * Verifica si dos bounding boxes se superponen.
     */
    public static function boundsOverlap(?array $a, ?array $b): bool
    {
        if ($a === null || $b === null) {
            return false;
        }

        return !(
            $a[2] < $b[0] ||
            $b[2] < $a[0] ||
            $a[3] < $b[1] ||
            $b[3] < $a[1]
        );
    }

    /**
     * Combina los límites de dos bounding boxes.
     */
    private static function mergeBounds(?array $a, ?array $b): ?array
    {
        if ($a === null) return $b;
        if ($b === null) return $a;

        return [
            min($a[0], $b[0]),
            min($a[1], $b[1]),
            max($a[2], $b[2]),
            max($a[3], $b[3]),
        ];
    }

    /**
     * Crea una cadena de segmentos a partir de un array de segmentos.
     */
    private static function segmentChainer(array $segments): array
    {
        $regions   = [];
        /** @var array<int, list<Point>> $chains crecen por referencia (PHPStan no sigue las referencias) */
        $chains    = [];   // id => Point[]
        $headIndex = [];   // pointKey => chain id
        $tailIndex = [];   // pointKey => chain id
        $nextId    = 0;

        foreach ($segments as $segment) {
            $point1 = $segment->start;
            $point2 = $segment->end;
            if ($point1->__eq($point2)) {
                continue;
            }
            $key1 = self::pointKey($point1);
            $key2 = self::pointKey($point2);

            // Lookup O(1)
            $matchId1Head = $headIndex[$key1] ?? null;  // head == point1
            $matchId1Tail = $tailIndex[$key1] ?? null;  // tail == point1
            $matchId2Head = $headIndex[$key2] ?? null;  // head == point2
            $matchId2Tail = $tailIndex[$key2] ?? null;  // tail == point2

            // Construir candidatos en el mismo orden de prioridad que el original:
            // head==pt1, head==pt2, tail==pt1, tail==pt2
            $candidates = [];
            if ($matchId1Head !== null) $candidates[] = [$matchId1Head, true,  true];
            if ($matchId2Head !== null) $candidates[] = [$matchId2Head, true,  false];
            if ($matchId1Tail !== null) $candidates[] = [$matchId1Tail, false, true];
            if ($matchId2Tail !== null) $candidates[] = [$matchId2Tail, false, false];

            // Deduplicar por id y tomar los dos primeros
            $firstMatch  = null;
            $secondMatch = null;
            $seen = [];
            foreach ($candidates as [$cid, $cHead, $cPt1]) {
                if (isset($seen[$cid])) continue;
                $seen[$cid] = true;
                if ($firstMatch === null) {
                    $firstMatch = [$cid, $cHead, $cPt1];
                } else {
                    $secondMatch = [$cid, $cHead, $cPt1];
                    break;
                }
            }

            // El original itera cadenas por ID creciente → menor ID = firstMatch.
            // Normalizar para garantizar topología idéntica al original.
            if (
                $firstMatch !== null && $secondMatch !== null
                && $firstMatch[0] > $secondMatch[0]
            ) {
                [$firstMatch, $secondMatch] = [$secondMatch, $firstMatch];
            }

            // ── Caso 0: sin match → nueva cadena ─────────────────────────────
            if ($firstMatch === null) {
                $id = $nextId++;
                $chains[$id]      = [$point1, $point2];
                $headIndex[$key1] = $id;
                $tailIndex[$key2] = $id;
                continue;
            }

            // ── Caso 1: un solo match → extender ─────────────────────────────
            if ($secondMatch === null) {
                [$index, $matchesHead, $matchesPt1] = $firstMatch;
                $point     = $matchesPt1 ? $point2 : $point1;
                $pointKey  = $matchesPt1 ? $key2   : $key1;
                $addToHead = $matchesHead;
                $chain     = &$chains[$index];
                $lenC      = count($chain);
                $grow      = $addToHead ? $chain[0]        : $chain[$lenC - 1];
                $grow2     = $addToHead
                    ? ($chain[1]        ?? $chain[0])
                    : ($chain[$lenC - 2] ?? $chain[$lenC - 1]);
                $opposite  = $addToHead ? $chain[$lenC - 1] : $chain[0];

                // Simplificación colineal en el extremo que crece
                if ($lenC >= 2 && Point::collinear($grow2, $grow, $point)) {
                    if ($addToHead) {
                        $oldHeadKey = self::pointKey($chain[0]);
                        unset($headIndex[$oldHeadKey]);
                        array_shift($chain);
                        $grow = $grow2;
                        $headIndex[self::pointKey($chain[0])] = $index;
                    } else {
                        $oldTailKey = self::pointKey($chain[$lenC - 1]);
                        unset($tailIndex[$oldTailKey]);
                        array_pop($chain);
                        $grow = $grow2;
                        $tailIndex[self::pointKey(end($chain))] = $index;
                    }
                    $lenC--;
                }

                // ¿El segmento cierra la cadena?
                if ($opposite->__eq($point)) {
                    // Capturar claves ANTES de la simplificación de cierre
                    $hkClose = self::pointKey($chain[0]);
                    $tkClose = self::pointKey(end($chain));
                    if ($lenC >= 2) {
                        $opposite2 = $addToHead ? $chain[$lenC - 2] : $chain[1];
                        if (Point::collinear($opposite2, $opposite, $grow)) {
                            if ($addToHead) {
                                array_pop($chain);
                            } else {
                                array_shift($chain);
                            }
                        }
                    }
                    unset($headIndex[$hkClose], $tailIndex[$tkClose], $chains[$index]);
                    if (count($chain) >= 3) {
                        $regions[] = $chain;
                    }
                    continue;
                }

                // Extender
                if ($addToHead) {
                    $oldHKey = self::pointKey($chain[0]);
                    unset($headIndex[$oldHKey]);
                    array_unshift($chain, $point);
                    $headIndex[$pointKey] = $index;
                } else {
                    $oldTKey = self::pointKey($chain[$lenC - 1]);
                    unset($tailIndex[$oldTKey]);
                    $chain[] = $point;
                    $tailIndex[$pointKey] = $index;
                }
                continue;
            }

            // ── Caso 2: dos matches → fusionar dos cadenas ───────────────────
            [$firstIndex,  $firstHead] = $firstMatch;
            [$secondIndex, $secondHead] = $secondMatch;
            $reverseFirst = count($chains[$firstIndex]) < count($chains[$secondIndex]);

            if ($firstHead) {
                if ($secondHead) {
                    if ($reverseFirst) {
                        self::reverseChainIdx($chains, $headIndex, $tailIndex, $firstIndex);
                        self::appendChainIdx($chains, $headIndex, $tailIndex, $firstIndex, $secondIndex);
                    } else {
                        self::reverseChainIdx($chains, $headIndex, $tailIndex, $secondIndex);
                        self::appendChainIdx($chains, $headIndex, $tailIndex, $secondIndex, $firstIndex);
                    }
                } else {
                    self::appendChainIdx($chains, $headIndex, $tailIndex, $secondIndex, $firstIndex);
                }
            } else {
                if ($secondHead) {
                    self::appendChainIdx($chains, $headIndex, $tailIndex, $firstIndex, $secondIndex);
                } else {
                    if ($reverseFirst) {
                        self::reverseChainIdx($chains, $headIndex, $tailIndex, $firstIndex);
                        self::appendChainIdx($chains, $headIndex, $tailIndex, $secondIndex, $firstIndex);
                    } else {
                        self::reverseChainIdx($chains, $headIndex, $tailIndex, $secondIndex);
                        self::appendChainIdx($chains, $headIndex, $tailIndex, $firstIndex, $secondIndex);
                    }
                }
            }
        }

        return $regions;
    }

    // core API
    /** @api API pública */
    public static function segments(Polygon $polygon): PolySegments
    {
        $regionIntersecter = new RegionIntersecter();

        foreach ($polygon->regions as $region) {
            $regionIntersecter->addRegion($region);
        }

        $segments = $regionIntersecter->calculate($polygon->isInverted, false);

        return self::makePolySegments($segments, $polygon->isInverted);
    }

    /** @api API pública */
    public static function combine(PolySegments $segments1, PolySegments $segments2): array
    {
        $si = new Intersecter(false);
        foreach ($segments1->segments as $seg) {
            $si->eventAddSegment($si->segmentCopy($seg->start, $seg->end, $seg), true);
        }
        foreach ($segments2->segments as $seg) {
            $si->eventAddSegment($si->segmentCopy($seg->start, $seg->end, $seg), false);
        }
        return $si->calculate($segments1->isInverted, $segments2->isInverted);
    }

    private static function combineSelect(
        PolySegments $a,
        PolySegments $b,
        string $operation
    ): PolySegments {
        $si = new Intersecter(false);
        foreach ($a->segments as $seg) {
            $si->eventAddSegment($si->segmentCopy($seg->start, $seg->end, $seg), true);
        }
        foreach ($b->segments as $seg) {
            $si->eventAddSegment($si->segmentCopy($seg->start, $seg->end, $seg), false);
        }
        $combined = $si->calculate($a->isInverted, $b->isInverted);
        return match ($operation) {
            'union' => self::makePolySegments(
                self::__selectUnionLogical($combined),
                $a->isInverted || $b->isInverted
            ),
            'intersect' => self::makePolySegments(
                self::__selectLogical($combined, fn(bool $A, bool $B) => $A && $B),
                $a->isInverted && $b->isInverted
            ),
            'difference' => self::makePolySegments(
                self::__selectLogical($combined, fn(bool $A, bool $B) => $A && !$B),
                $a->isInverted && !$b->isInverted
            ),
            'xor' => self::makePolySegments(
                self::__selectLogical($combined, fn(bool $A, bool $B) => $A xor $B),
                $a->isInverted != $b->isInverted
            ),
            default => throw new \InvalidArgumentException("Operación no soportada: $operation"),
        };
    }

    /**
     * Keeps only boundary segments (different fill on each side). Needed whenever
     * phase-1 segments are passed to polygon() without going through combineSelect().
     */
    private static function boundaryOnly(array $segments): array
    {
        return array_values(array_filter(
            $segments,
            static fn(Segment $s) => $s->myFill->above !== $s->myFill->below
        ));
    }

    private static function unionSegments(PolySegments $a, PolySegments $b): PolySegments
    {
        if (
            !$a->isInverted &&
            !$b->isInverted &&
            !self::boundsOverlap($a->bounds, $b->bounds)
        ) {
            return new PolySegments(
                segments: array_merge(self::boundaryOnly($a->segments), self::boundaryOnly($b->segments)),
                isInverted: false,
                bounds: self::mergeBounds($a->bounds, $b->bounds)
            );
        }

        return self::combineSelect($a, $b, 'union');
    }

    private static function intersectSegments(PolySegments $a, PolySegments $b): PolySegments
    {
        if (
            !$a->isInverted &&
            !$b->isInverted &&
            !self::boundsOverlap($a->bounds, $b->bounds)
        ) {
            return self::emptyPolySegments(false);
        }

        return self::combineSelect($a, $b, 'intersect');
    }

    private static function xorSegments(PolySegments $a, PolySegments $b): PolySegments
    {
        if (
            !$a->isInverted &&
            !$b->isInverted &&
            !self::boundsOverlap($a->bounds, $b->bounds)
        ) {
            return new PolySegments(
                segments: array_merge(self::boundaryOnly($a->segments), self::boundaryOnly($b->segments)),
                isInverted: false,
                bounds: self::mergeBounds($a->bounds, $b->bounds)
            );
        }

        return self::combineSelect($a, $b, 'xor');
    }

    private static function differenceSegments(PolySegments $a, PolySegments $b): PolySegments
    {
        if (
            !$a->isInverted &&
            !$b->isInverted &&
            !self::boundsOverlap($a->bounds, $b->bounds)
        ) {
            return self::makePolySegments(self::boundaryOnly($a->segments), $a->isInverted);
        }

        return self::combineSelect($a, $b, 'difference');
    }

    private static function reduceBalanced(array $items, callable $op): PolySegments
    {
        if (empty($items)) {
            return self::emptyPolySegments(false);
        }

        while (count($items) > 1) {
            $next = [];
            $n = count($items);

            for ($i = 0; $i < $n; $i += 2) {
                if ($i + 1 >= $n) {
                    $next[] = $items[$i];
                    continue;
                }

                $next[] = $op($items[$i], $items[$i + 1]);
            }

            $items = $next;
        }

        return $items[0];
    }
    private static function polygonsToSegments(array $polygons): array
    {
        $items = [];

        foreach ($polygons as $polygon) {
            $items[] = self::segments($polygon);
        }

        usort($items, function (PolySegments $a, PolySegments $b): int {
            $ba = $a->bounds;
            $bb = $b->bounds;

            if ($ba === null && $bb === null) return 0;
            if ($ba === null) return 1;
            if ($bb === null) return -1;

            return ($ba[0] <=> $bb[0]) ?: ($ba[1] <=> $bb[1]);
        });

        return $items;
    }


    /**
     * Selección específica para UNIÓN (A ∪ B) sin tabla.
     * Mantiene el segmento si (resAbove XOR resBelow), donde
     * resSide = (myFill.side || otherFill.side).
     * Además, fija myFill del segmento resultante como (below=resBelow, above=resAbove)
     * para que el chainer pueda entender la orientación del interior del resultado.
     */
    private static function __selectUnionLogical(array $segments): array
    {
        $result = [];

        foreach ($segments as $segment) {
            // Asegurar objetos Fill, tratar null como false
            $my = $segment->myFill ?? new Fill(null, null);
            $ot = $segment->otherFill;

            $myA = (bool)($my->above);
            $myB = (bool)($my->below);
            $otA = (bool)($ot?->above);
            $otB = (bool)($ot?->below);

            // Interior del resultado a cada lado
            $resA = ($myA || $otA);
            $resB = ($myB || $otB);

            if ($resA !== $resB) {
                // Conservar: es frontera de la unión.
                // Fijamos Fill para el resultado (útil para posteriores fases)
                $result[] = new Segment(
                    start: $segment->start,
                    end: $segment->end,
                    myFill: new Fill($resB, $resA) // below=resB, above=resA
                );
            }
        }

        return $result;
    }

    /** @api API pública */
    public static function polygon(PolySegments $segments): Polygon
    {
        // 1) Construye cadenas (como ya haces)
        $s = self::segmentChainer($segments->segments);
        // 2) POST-PROCESO: parte anillos auto-tocados en ciclos simples
        $s = self::splitSelfTouchingRegions($s);
        // 3) Construye el polígono final
        $p = Polygon::create()->fillFromArray($s, $segments->isInverted);
        return $p;
    }

    private static function splitSelfTouchingRegions(array $regions): array
    {
        // Recorre cada región (anillo) y parte si hay puntos repetidos
        $out = [];
        foreach ($regions as $ring) {
            foreach (self::__splitRegionAtDuplicates($ring) as $r) {
                // guarda solo ciclos con al menos 3 puntos
                if (count($r) >= 3) {
                    $out[] = $r;
                }
            }
        }
        return $out;
    }

    /**
     * Recibe un anillo (array de Point, SIN punto final repetido) y:
     *  - si no tiene puntos repetidos internos → lo devuelve tal cual [ [$ring] ]
     *  - si encuentra un punto repetido en posiciones i<j → lo parte en dos ciclos:
     *        ring1 = ring[i..j]   (sin repetir el punto final)
     *        ring2 = ring[j..end] + ring[0..i]   (sin repetir el punto final)
     *    y aplica el mismo proceso recursivamente a cada subciclo.
     *
     * @param Point[] $ring
     * @return array<int, array<int, Point>>  lista de subciclos
     */
    /**
     * Splits a ring that touches itself (a repeated vertex, e.g. a figure 8) into simple
     * cycles. A ring without repeated vertices is returned as is.
     *
     * Single pass with a stack and a hash of the points on it (keyed by pointKey(), the
     * same key the ring chainer joins segments with): when a point repeats, the vertices
     * since its first occurrence close a cycle, which is emitted and popped, and the
     * repeated point stays as the junction. O(n) per ring. The previous version compared
     * every pair of vertices of every result ring, O(n^2) even without repeats, which
     * dominated operations producing large rings (ISSUES.md #13).
     *
     * @param list<Point> $ring
     * @return list<list<Point>> simple cycles with at least 3 vertices
     */
    private static function __splitRegionAtDuplicates(array $ring): array
    {
        if (count($ring) < 3) {
            return [$ring];
        }
        $cycles = [];
        $stack = [];
        $position = [];   // pointKey => index in $stack
        foreach ($ring as $point) {
            $key = self::pointKey($point);
            if (!isset($position[$key])) {
                $position[$key] = count($stack);
                $stack[] = $point;
                continue;
            }
            $start = $position[$key];
            $cycle = array_slice($stack, $start);
            for ($i = count($stack) - 1; $i > $start; $i--) {
                unset($position[self::pointKey($stack[$i])]);
                array_pop($stack);
            }
            if (count($cycle) >= 3) {
                $cycles[] = $cycle;
            }
        }
        if (count($stack) >= 3) {
            $cycles[] = $stack;
        }
        return $cycles;
    }

    /**
     * Normaliza los operandos antes de operar (ver InputNormalizer).
     *
     * Siempre se normaliza al menos con la tolerancia aritmética de la librería
     * (TOLERANCE, ISSUES.md #11): los puntos que los predicados consideran iguales pasan a
     * ser idénticos, y una arista que pasa a menos de TOLERANCE de un vértice se parte en
     * él. Sin esto, resultados encadenados (vértices calculados en operaciones distintas
     * que difieren en unos ulps) contradicen a los predicados y el barrido puede perder
     * regiones enteras. No depende de los datos.
     *
     * Encima, la precisión de los datos (ISSUES.md #2):
     *   null = detectarla (coordenadas de 5 a 9 decimales; por defecto),
     *   > 0  = explícita (se usa max(TOLERANCE, $precision)),
     *   0    = desactiva toda normalización (comportamiento anterior a #2 y #11).
     *
     * Public since 3.1, so callers of the low-level API (segments(), combine(),
     * select*(), polygon()) can normalize their operands exactly as the public
     * operations do. Pass all operands in one call; keys are kept.
     *
     * @api API pública
     * @param Polygon[] $polygons
     * @return Polygon[]
     */
    public static function normalizeInputs(array $polygons, ?float $precision = null): array
    {
        if ($precision === 0.0) {
            return $polygons;
        }
        $tol = max($precision ?? InputNormalizer::detectPrecision($polygons), self::TOLERANCE);
        return InputNormalizer::normalize($polygons, $tol);
    }

    // ── Operaciones binarias (dos polígonos) ──────────────────────────────────

    /** @api API pública */
    public static function union(Polygon $polygon1, Polygon $polygon2, ?float $precision = null): Polygon
    {
        [$polygon1, $polygon2] = self::normalizeInputs([$polygon1, $polygon2], $precision);
        return self::polygon(
            self::unionSegments(self::segments($polygon1), self::segments($polygon2))
        );
    }

    /** @api API pública */
    public static function intersect(Polygon $polygon1, Polygon $polygon2, ?float $precision = null): Polygon
    {
        [$polygon1, $polygon2] = self::normalizeInputs([$polygon1, $polygon2], $precision);
        return self::polygon(
            self::intersectSegments(self::segments($polygon1), self::segments($polygon2))
        );
    }

    /** @api API pública */
    public static function difference(Polygon $polygon1, Polygon $polygon2, ?float $precision = null): Polygon
    {
        [$polygon1, $polygon2] = self::normalizeInputs([$polygon1, $polygon2], $precision);
        return self::polygon(
            self::differenceSegments(self::segments($polygon1), self::segments($polygon2))
        );
    }

    /** @api API pública */
    public static function xoring(Polygon $polygon1, Polygon $polygon2, ?float $precision = null): Polygon
    {
        [$polygon1, $polygon2] = self::normalizeInputs([$polygon1, $polygon2], $precision);
        return self::polygon(
            self::xorSegments(self::segments($polygon1), self::segments($polygon2))
        );
    }

    // ── Operaciones n-arias (array de polígonos) ──────────────────────────────

    /** @api API pública */
    public static function unionMany(array $polygons, ?float $precision = null): Polygon
    {
        $n = count($polygons);
        if ( 0 === $n ) {
            throw new \InvalidArgumentException('unionMany requires at least one polygon.');
        }
        if ( 1 === $n ) {
            // Un solo polígono: copia limpia y normalizada, igual que union(P, vacío)
            // (P ∪ ∅ = P ∩ P = P xor ∅ = P − ∅). Antes se devolvía tal cual (ISSUES.md #6).
            return self::union($polygons[array_key_first($polygons)], Polygon::create(), $precision);
        }
        $polygons = self::normalizeInputs($polygons, $precision);
        $items = self::polygonsToSegments($polygons);
        $result = self::reduceBalanced(
            $items,
            fn(PolySegments $a, PolySegments $b) => self::unionSegments($a, $b)
        );

        return self::polygon($result);
    }

    /** @api API pública */
    public static function intersectMany(array $polygons, ?float $precision = null): Polygon
    {
        $n = count($polygons);
        if ( 0 === $n ) {
            throw new \InvalidArgumentException('intersectMany requires at least one polygon.');
        }
        if ( 1 === $n ) {
            // Un solo polígono: copia limpia y normalizada, igual que union(P, vacío)
            // (P ∪ ∅ = P ∩ P = P xor ∅ = P − ∅). Antes se devolvía tal cual (ISSUES.md #6).
            return self::union($polygons[array_key_first($polygons)], Polygon::create(), $precision);
        }
        $polygons = self::normalizeInputs($polygons, $precision);
        $items = self::polygonsToSegments($polygons);
        $result = self::reduceBalanced(
            $items,
            fn(PolySegments $a, PolySegments $b) => self::intersectSegments($a, $b)
        );
        return self::polygon($result);
    }

    /** @api API pública */
    public static function xorMany(array $polygons, ?float $precision = null): Polygon
    {
        $n = count($polygons);
        if ( 0 === $n ) {
            throw new \InvalidArgumentException('xorMany requires at least one polygon.');
        }
        if ( 1 === $n ) {
            // Un solo polígono: copia limpia y normalizada, igual que union(P, vacío)
            // (P ∪ ∅ = P ∩ P = P xor ∅ = P − ∅). Antes se devolvía tal cual (ISSUES.md #6).
            return self::union($polygons[array_key_first($polygons)], Polygon::create(), $precision);
        }
        $polygons = self::normalizeInputs($polygons, $precision);
        $items = self::polygonsToSegments($polygons);
        $result = self::reduceBalanced(
            $items,
            fn(PolySegments $a, PolySegments $b) => self::xorSegments($a, $b)
        );
        return self::polygon($result);
    }

    /** @api API pública */
    public static function differenceMany(array $polygons, ?float $precision = null): Polygon
    {
        // Nota importante para differenceMany: polygonsToSegments no debe usarse aquí porque
        // ordena el array por bounding box. Para difference el orden es semánticamente
        // significativo (el primer polígono es el sujeto). Hay que convertir los
        // Polygon → PolySegments preservando el orden original — por eso el código anterior
        // llama a self::segments() dentro del bucle en lugar de pre-calcular todo.
        $n = count($polygons);
        if ( 0 === $n ) {
            throw new \InvalidArgumentException('differenceMany requires at least one polygon.');
        }
        if ( 1 === $n ) {
            // Un solo polígono: copia limpia y normalizada, igual que union(P, vacío)
            // (P ∪ ∅ = P ∩ P = P xor ∅ = P − ∅). Antes se devolvía tal cual (ISSUES.md #6).
            return self::union($polygons[array_key_first($polygons)], Polygon::create(), $precision);
        }
        $polygons = self::normalizeInputs($polygons, $precision);
        // ((subject \ mask1) \ mask2) \ ...
        $result = self::segments($polygons[0]);
        for ($i = 1; $i < $n; $i++) {
            $result = self::differenceSegments($result, self::segments($polygons[$i]));
        }
        return self::polygon($result);
    }

    // ── Validation ────────────────────────────────────────────────────────────

    /**
     * Finds which parts of a multi-part geometry overlap each other.
     *
     * The library applies the even-odd fill rule (ISSUES.md #3): if the parts of a single
     * operand overlap, the overlap CANCELS. That is usually not what the caller meant (for
     * example, several radar coverages loaded as one MultiPolygon). This function reports
     * such overlaps so the caller can decide, e.g. pass one polygon per part to unionMany().
     * It doesn't change any operation; call it when you want to check input data.
     *
     * Each part is one polygon: an exterior ring plus its holes. Pass the parts separately
     * (for GeoJSON, the original MultiPolygon `coordinates` array, one element per part):
     * merging them into a single Polygon loses which ring belongs to which part.
     *
     * Cost: when no parts overlap (valid data), about one or two ordinary operations: the
     * sum of the parts' areas is compared with the area of all parts together, which is
     * smaller only if some parts overlap. Only then are the pairs located, by intersecting
     * every pair of parts whose bounding boxes overlap.
     *
     * Parts that only touch (shared edges or vertices) don't overlap. A ring that crosses
     * itself inside a single part is a different validity problem and isn't reported.
     *
     * @param array<array-key, Polygon|array> $parts a Polygon or a coordinates array
     *        ([exterior, hole...] or a single ring) per part; keys are kept in the result
     * @param float|null $precision input normalization, as in the boolean operations
     * @param float $relativeTolerance overlaps smaller than this fraction of the total area
     *        of the parts are treated as rounding noise
     * @return list<array{parts: array{0: array-key, 1: array-key}, area: float}> one entry
     *         per overlapping pair; empty when no parts overlap
     * @throws \InvalidArgumentException if a part is inverted
     * @api public API
     */
    public static function findOverlappingParts(array $parts, ?float $precision = null, float $relativeTolerance = 1e-12): array
    {
        if (count($parts) < 2) {
            return [];
        }
        $polygons = [];
        foreach ($parts as $key => $part) {
            $polygons[$key] = $part instanceof Polygon ? $part : Polygon::create()->fillFromArray($part);
            if ($polygons[$key]->isInverted) {
                throw new \InvalidArgumentException("findOverlappingParts: part '$key' is inverted.");
            }
        }
        // Normalize all parts together, like the boolean operations do.
        $polygons = self::normalizeInputs($polygons, $precision);

        // 1) Detection: Σ area(each part alone) vs area(all parts together).
        $sum = 0.0;
        $allRings = [];
        foreach ($polygons as $p) {
            $sum += self::segmentsArea(self::segments($p));
            foreach ($p->regions as $ring) {
                $allRings[] = $ring;
            }
        }
        $all = Polygon::create();
        $all->regions = $allRings;
        $total = self::segmentsArea(self::segments($all));
        $minArea = $relativeTolerance * $sum;
        if ($sum <= 0.0 || $sum - $total <= $minArea) {
            return [];
        }

        // 2) Location: intersect every pair of parts whose bounding boxes overlap.
        $boxes = [];
        foreach ($polygons as $key => $p) {
            $boxes[$key] = self::polygonBounds($p);
        }
        $keys = array_keys($polygons);
        $found = [];
        $n = count($keys);
        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                [$ki, $kj] = [$keys[$i], $keys[$j]];
                if (!self::boundsOverlap($boxes[$ki], $boxes[$kj])) {
                    continue;
                }
                $common = self::intersectSegments(self::segments($polygons[$ki]), self::segments($polygons[$kj]));
                $area = self::segmentsArea($common);
                if ($area > $minArea) {
                    $found[] = ['parts' => [$ki, $kj], 'area' => $area];
                }
            }
        }
        return $found;
    }

    /**
     * Area of the region bounded by a set of segments, from the segments' fill flags: each
     * boundary segment (fill differs on each side) contributes its shoelace term, signed by
     * the side the interior is on. O(n), no ring assembly or nesting analysis needed.
     */
    private static function segmentsArea(PolySegments $ps): float
    {
        $twice = 0.0;
        foreach ($ps->segments as $s) {
            if ($s->myFill === null || $s->myFill->above === $s->myFill->below) {
                continue;
            }
            $cross = $s->start->x * $s->end->y - $s->end->x * $s->start->y;
            // segments run left to right; interior above = interior on the left = counter-clockwise
            $twice += $s->myFill->above ? $cross : -$cross;
        }
        return $twice / 2;
    }

    /** Bounding box [minX, minY, maxX, maxY] of a polygon's rings, or null if it has none. */
    public static function polygonBounds(Polygon $p): ?array
    {
        $bounds = null;
        foreach ($p->regions as $ring) {
            foreach ($ring as $pt) {
                $bounds = $bounds === null ? [$pt->x, $pt->y, $pt->x, $pt->y]
                    : [min($bounds[0], $pt->x), min($bounds[1], $pt->y), max($bounds[2], $pt->x), max($bounds[3], $pt->y)];
            }
        }
        return $bounds;
    }

    /**
     * Helper genérico: selecciona segmentos por operación booleana a nivel de lado.
     * $combine($insideA, $insideB) => bool para cada lado (above/below)
     * - A (myFill)   = interior respecto al polígono 1 (tras el swap del Intersecter).
     * - B (otherFill)= interior respecto al polígono 2.
     */
    private static function __selectLogical(array $segments, callable $combine): array
    {
        $result = [];
        foreach ($segments as $seg) {
            $my = $seg->myFill ?? new Fill(null, null);
            $ot = $seg->otherFill ?? new Fill(null, null);

            // Trata null como false (fuera). Esto es robusto frente a divisiones/degenerados.
            $A_above = (bool)($my->above);
            $A_below = (bool)($my->below);
            $B_above = (bool)($ot->above);
            $B_below = (bool)($ot->below);

            // Evalúa la operación por lado
            $resAbove = (bool)$combine($A_above, $B_above);
            $resBelow = (bool)$combine($A_below, $B_below);

            // Una arista es frontera del resultado si separa interior/exterior
            if ($resAbove !== $resBelow) {
                // Propagamos un Fill “del resultado” (útil para fases posteriores)
                $result[] = new Segment(
                    start: $seg->start,
                    end: $seg->end,
                    myFill: new Fill($resBelow, $resAbove)
                );
            }
        }
        return $result;
    }

    /** @api API pública */
    public static function selectUnion(array $combined, bool $inv1, bool $inv2): PolySegments
    {
        return self::makePolySegments(
            self::__selectLogical($combined, fn(bool $A, bool $B) => ($A || $B)),
            $inv1 || $inv2
        );
    }
    /** @api API pública */
    public static function selectIntersect(array $combined, bool $inv1, bool $inv2): PolySegments
    {
        return self::makePolySegments(
            self::__selectLogical($combined, fn(bool $A, bool $B) => ($A && $B)),
            $inv1 && $inv2
        );
    }
    /** @api API pública */
    public static function selectDifference(array $combined, bool $inv1, bool $inv2): PolySegments
    {
        return self::makePolySegments(
            self::__selectLogical($combined, fn(bool $A, bool $B) => ($A && !$B)),
            $inv1 && !$inv2
        );
    }
    /** @api API pública */
    public static function selectXor(array $combined, bool $inv1, bool $inv2): PolySegments
    {
        return self::makePolySegments(
            self::__selectLogical($combined, fn(bool $A, bool $B) => ($A xor $B)),
            $inv1 != $inv2
        );
    }
}
