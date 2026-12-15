# Martinez Rueda PHP

Robust and tested library for boolean operations on polygons (union, intersection, difference, xor) in PHP.

Some improvements over other libraries: this one is tested (see the `tests/end-to-end` directory) and optimized for polygons with a large number of vertices (e.g. logarithmic searches in the sweep line when intersecting segments).

This library can take arrays of polygons, GeoJSON strings or GeoJSON files directly.

Release notes: [`CHANGELOG.md`](./CHANGELOG.md).

Using this library from an AI coding agent? Point it to [`docs/agents.md`](./docs/agents.md): the rules
that, when missed, silently produce wrong geometry instead of an error.

## Contents

1. [Architecture](#architecture)
2. [Main classes](#main-classes)
3. [Processing flow](#processing-flow)
4. [Public API](#public-api)
5. [Usage examples](#usage-examples)
6. [Optimizations](#optimizations)
7. [Suggested improvements](#suggested-improvements)
8. [Profiling](#profiling)
9. [Testing](#testing)
10. [Tutorials and notes](#tutorials-and-notes)

---

## Architecture

The library runs boolean operations as a three-phase pipeline:

```
Input polygon(s)
       │
       ▼
  [PHASE 1] segments()
  Turns each polygon into segments with fill information (Fill).
  Uses RegionIntersecter (self-intersection) to resolve internal
  overlaps and set the inside/outside flag on each side of a segment.
       │
       ▼
  [PHASE 2] combine() / combineSelect()
  Combines the segments of both polygons with SegmentIntersecter,
  computing the crossings between the two sets and propagating the
  other polygon's fill (otherFill). Then applies the boolean logic
  (union/intersect/difference/xor) to keep only the segments of the result.
       │
       ▼
  [PHASE 3] polygon()
  Chains the resulting segments into closed rings (segmentChainer),
  splits self-touching rings, and builds the final Polygon.
```

---

## Main classes

### `Algorithm` (final)
Central static class. It holds all the high-level logic and the public operations.

| Constant / method | Description |
|---|---|
| `TOLERANCE = 1e-12` | Length tolerance for geometric comparisons (in degrees, 1e-12 ≈ 0.1 µm). |
| `TOLERANCE_SQRT = 1e-6` | Dimensionless tolerance (a fraction of the segment length) used by the sweep to snap a crossing to an endpoint. See ISSUES.md #2. |
| `segments(Polygon)` | Phase 1: converts a polygon to `PolySegments`. |
| `combine(PolySegments, PolySegments)` | Phase 2: combines two sets of segments. |
| `polygon(PolySegments)` | Phase 3: rebuilds a `Polygon` from segments. |
| `union / intersect / difference / xoring` | High-level operations on two `Polygon`s. |
| `unionMany(array)` | Union of N polygons by balanced reduction. |
| `$precision` (every operation) | Normalization of rounded inputs; see [Data precision](#data-precision-precision). |
| `findOverlappingParts(array $parts)` | Reports which parts of a multi-part geometry overlap (they would cancel under the even-odd rule); see [Validating input](#validating-input-findoverlappingparts). |
| `segmentChainer(array)` *(private)* | Assembles loose segments into closed rings. Internal: not callable from outside; it runs inside `polygon()`. |
| `splitSelfTouchingRegions(array)` *(private)* | Splits self-touching rings into simple cycles. Internal: not callable from outside; it runs inside `polygon()`. |
| `polygonBounds(Polygon)` | Bounding box `[minX, minY, maxX, maxY]` of a polygon's rings, or `null` if it has none. Public since 3.0.2. |
| `boundsOverlap(?array, ?array)` | Whether two bounding boxes (as returned by `polygonBounds`) overlap; touching counts as overlapping, `null` never overlaps. Public since 3.0.2. |
| `normalizeInputs(array $polygons, ?float $precision = null)` | Normalizes operands exactly as the public operations do before operating (see [Data precision](#data-precision-precision)); keys are kept. For the low-level API. Public since 3.1. |

### `Polygon` (final)
A polygon as a list of regions (rings), where each region is an array of `Point` objects.

```php
$poly->regions    // array of arrays of Point
$poly->isInverted // true = the logical inside is the geometric outside
$poly->numPoints  // total number of points
$poly->getArray()       // converts to an array [[x,y], ...]
$poly->getArrayClosed() // the same, with each ring closed
```

### `PolySegments` (final)
Intermediate container between phases. Stores the segments, the `isInverted` flag and the precomputed bounding box (`bounds`).

### `Segment` (final)
An oriented segment between two `Point`s. It holds:
- `myFill`: fill with respect to its own polygon (`Fill->above`, `Fill->below`).
- `otherFill`: fill with respect to the other polygon (only in the combine phase).
- `minX/maxX/minY/maxY/len2`: cached bounding box and squared length, for early rejection in intersection tests.

### `Point` (final)
2D coordinate with static geometry methods:

| Method | Description |
|---|---|
| `compare(p1, p2)` | Lexicographic order with an epsilon tolerance. |
| `collinear(p1, p2, p3)` | Collinearity test by triangle area. |
| `linesIntersect(a0, a1, b0, b1)` | Intersection of two lines; returns an `IntersectionPoint` with `alongA`/`alongB` flags (-2, -1, 0, 1, 2). |
| `between(p, a, b)` | Whether `p` lies strictly between `a` and `b` on the segment. |
| `pointAboveOrOnLine(p, left, right)` | Half-plane test with tolerance. |

### `Fill` (final)
A pair of booleans (`above`, `below`) telling whether the space on each side of a segment is inside the polygon.

### `EventList` / `StatusList` (final)
Data structures based on a **skip list** (trait `SkipListCore`). `EventList` keeps the sweep's event queue sorted; `StatusList` keeps the segments active during the sweep.

### `GJTools` (final)
Utilities to import and normalize GeoJSON:

| Method | Description |
|---|---|
| `geojsonToArray($source)` | Accepts a JSON string, a file path, an array or a stdClass. Returns an array of polygons in `[[[x,y],...],...]` format. |
| `compareCoordinates($a, $b, &$diff)` | Compares two coordinate arrays point by point, with tolerance. |
| `canonicalizePolygons($polys, $precision)` | Normalizes polygons (rotation to the lexicographic minimum, rounding). |
| `classifyRings($rings)` | Finds the exterior/interior relations between rings. |
| `buildPolygons($nodes, $enforceOrientation)` | Builds the final structure, honouring CCW/CW orientation. |
| `signedArea(array $ring)` | Signed area of a closed ring (shoelace formula): positive if counter-clockwise, negative if clockwise, `0.0` for a degenerate ring (fewer than 3 points plus closure). Public since 3.0.2. |

---

## Processing flow

### A typical binary operation

```
Algorithm::union($polyA, $polyB)
    ├─► normalizeInputs([$polyA, $polyB])  → Polygon[] (InputNormalizer, see "Data precision")
    ├─► segments($polyA)                   → PolySegments $a
    ├─► segments($polyB)                   → PolySegments $b
    ├─► unionSegments($a, $b)
    │       ├─► (disjoint bounding boxes) concatenate the boundary segments
    │       └─► combine($a, $b)            → Segment[] (with otherFill)
    │           └─► selectUnion(...)       → PolySegments (selected segments)
    └─► polygon(...)                       → resulting Polygon
```

### Sweep line (Intersecter)

The core of the algorithm is a left-to-right **sweep line**:

1. START and END events are created for each segment endpoint.
2. Events are processed in lexicographic order (x, then y) from `EventList`.
3. On a START: the neighbours are looked up in `StatusList`, and crossings with the segment above and the segment below are computed. If there is a crossing, the affected segment is split.
4. On an END: the segment is removed from `StatusList` and emitted with its computed Fill.

### Ring assembly (segmentChainer)

Uses `head → id` and `tail → id` hash indexes to chain segments in O(1) per insertion. Collinear points at the joins are simplified away to remove redundant vertices.

---

## Public API

### Binary operations

```php
// All take two Polygons and return a Polygon
Algorithm::union(Polygon $a, Polygon $b, ?float $precision = null): Polygon
Algorithm::intersect(Polygon $a, Polygon $b, ?float $precision = null): Polygon
Algorithm::difference(Polygon $a, Polygon $b, ?float $precision = null): Polygon  // A \ B
Algorithm::xoring(Polygon $a, Polygon $b, ?float $precision = null): Polygon
```

### N-ary operations

```php
// At least one polygon; with only one, a cleaned copy is returned (the same as union(P, empty))
Algorithm::unionMany(array $polygons, ?float $precision = null): Polygon
Algorithm::intersectMany(array $polygons, ?float $precision = null): Polygon
Algorithm::xorMany(array $polygons, ?float $precision = null): Polygon
Algorithm::differenceMany(array $polygons, ?float $precision = null): Polygon     // P0 \ P1 \ P2 ...
```

### Data precision (`$precision`)

When coordinates are **rounded** (as usual in GeoJSON, which tends to carry 7 decimals,
~1 cm), two polygons that share a border, or a vertex that was exactly on the
neighbouring edge, end up a few millimetres apart. Those nearly coincident edges make
the sweep take contradictory decisions and lose or add whole regions. To prevent this,
the inputs are **normalized** before operating (`InputNormalizer`): vertices closer to
each other than the tolerance are unified, and edges passing closer than the tolerance
to a vertex are split at that vertex. No coordinate moves more than the tolerance.

Inputs are always normalized with at least the library's arithmetic tolerance
(`Algorithm::TOLERANCE`, 1e-12): points the library considers equal become identical.
This doesn't depend on the data, and it keeps chained results (such as the double,
triple... coverage layers of a coverage computation, whose vertices come from different
operations and differ by a few ulps) from producing wrong results. See ISSUES.md #11.
On top of that, the data's precision is applied:

| `$precision` | Behaviour |
|---|---|
| `null` (default) | The arithmetic tolerance and, if every coordinate has at most 5 to 9 decimals, that quantum (1e-7 with 7 decimals). With integers or full precision (results of other operations), only the arithmetic tolerance. |
| `> 0` | An explicit tolerance in coordinate units (e.g. `1e-7`), never below the arithmetic one. Useful with mixed-precision data or with non-geographic coordinates. |
| `0.0` | No normalization at all (the behaviour before ISSUES.md #2 and #11). |

A tolerance finer than the data's precision doesn't help (e.g. 1 mm with 7-decimal data):
rounding moves vertices by up to ~8 mm, and that wouldn't be corrected. Nor does
rounding the inputs to a grid: that is exactly what creates the problem. Normalization
costs between 2 % and 9 % of the time. See ISSUES.md #2 and #11.

The library is designed for lon/lat coordinates. For projected coordinates in metres
(UTM, Web Mercator) see [Coordinate systems](#coordinate-systems-lonlat-and-projected-coordinates).

The low-level API (`segments()`, `combine()`, `polygon()`...) doesn't normalize.

### Coordinate systems: lon/lat and projected coordinates

The library is designed for **lon/lat coordinates in degrees** (or any coordinates of
similar magnitude, up to a few hundred units). Its length tolerance,
`Algorithm::TOLERANCE` = 1e-12, is absolute. For lon/lat that is about 0.1 µm, well above
what a double can resolve at 180° (~3e-14).

**Projected coordinates in metres (UTM, Web Mercator) are not supported as they are.** At
4.5e6 m a double only resolves steps of ~9e-10 m, so a 1e-12 tolerance is effectively an
exact comparison. Points that should coincide stay one or two ulps apart, and operations
on near-coincident edges (adjacent parcels, shared borders) can lose or add whole
regions. Single polygons and tiles without near-coincident edges are fine. Measured on
rotated parcel grids, 240 operations each (ISSUES.md #8):

| Data | Wrong results, metres as they are | With the workaround below |
|---|---|---|
| UTM north (~4.5e6 m), 1 km parcels | 27 | 0 |
| UTM north, rounded to cm | 11 | 0 |
| UTM south (~9.5e6 m) | 28 | 0 |
| Web Mercator (~2e7 m) | 30 | 0 |

**Workaround: work in local units that look like degrees.**
1. Subtract a round origin near the data.
2. Divide by 2^17 (131072, about 131 km per unit).
3. Operate, then transform the result back.

Both steps are exact in floating point: subtracting a nearby value is exact (Sterbenz),
and so is dividing or multiplying by a power of two. So the input vertices come back
bit-for-bit, and only the computed crossings carry rounding. If the data is rounded (for
example to cm), pass that resolution, converted to local units, as `$precision`, because
automatic detection can't recognise the decimals after the division.

```php
$origin = [440000.0, 4490000.0];   // a round point near the data, in metres
$scale  = 131072.0;                // 2^17: power of two, so scaling is exact
$toLocal   = fn(array $rings) => array_map(fn($r) => array_map(
    fn($p) => [($p[0] - $origin[0]) / $scale, ($p[1] - $origin[1]) / $scale], $r), $rings);
$fromLocal = fn(array $rings) => array_map(fn($r) => array_map(
    fn($p) => [$p[0] * $scale + $origin[0], $p[1] * $scale + $origin[1]], $r), $rings);

$precision = 0.01 / $scale;        // data rounded to cm; use null if it isn't rounded
$result = $fromLocal(Algorithm::union(
    Polygon::create()->fillFromArray($toLocal($utmA)),
    Polygon::create()->fillFromArray($toLocal($utmB)),
    $precision
)->getArray());
```

Other measured options don't work as well:
- **A local origin alone doesn't help** (27 → 29 wrong): local metres still exceed what
  1e-12 can absorb.
- **Kilometres help only partly:** Web Mercator still fails 15 times out of 240, because
  the data's own rounding (~4e-9 m) is still above 1e-12 km.

**Reprojecting the data to lon/lat** is the other good option. ISSUES.md #8 has a tested
plan to support projected coordinates directly (a tolerance floor based on coordinate
magnitude), not applied because the library's main use is lon/lat.

### Fill rule: even-odd

A `Polygon` is a list of rings, and a point is inside if an **odd** number of those rings
surround it (the even-odd rule, the same as the original polybooljs, martinez, or Clipper
with `EvenOdd`). It applies the same way in every operation, with these consequences:

- **Overlapping parts of the same operand cancel**: the shared area is outside. The same
  goes for a repeated ring. With three overlapping parts, the area covered by all three
  is inside again.
- **Ring orientation is ignored**: a ring inside another is a hole because it is nested,
  whichever way it turns.
- A ring that crosses itself follows the same rule (in a five-pointed star drawn with a
  single ring, the central pentagon is outside).

A MultiPolygon with overlapping parts is not valid under OGC Simple Features, so other
libraries treat it differently: polygon-clipping and PostGIS's `ST_MakeValid(...,
'method=structure')` union the parts, and JTS/GEOS reject it as invalid.
**To union overlapping parts** (for example, coverages that overlap), pass
**one polygon per part** to `unionMany()` or `union()`:

```php
// WRONG if you want "covered by any": as a single polygon, the overlap cancels
$p = Polygon::create()->fillFromArray([$coverageA, $coverageB]);
// RIGHT: one polygon per coverage
$covered = Algorithm::unionMany([
    Polygon::create()->fillFromArray([$coverageA]),
    Polygon::create()->fillFromArray([$coverageB]),
]);
```

This behaviour is pinned down in `tests/FillRuleTest.php` (see ISSUES.md #3).

To check input data for overlapping parts before operating, see
[`findOverlappingParts()`](#validating-input-findoverlappingparts) below.

### Validating input: `findOverlappingParts()`

```php
Algorithm::findOverlappingParts(array $parts, ?float $precision = null, float $relativeTolerance = 1e-12): array
```

Because of the even-odd rule, overlapping parts of a single operand cancel each other.
That is rarely what the data means: typically several coverages, parcels or
administrative areas were stored as the parts of one MultiPolygon. `findOverlappingParts()`
tells you which parts overlap and by how much, so you can decide what to do. It doesn't
change any operation.

- **Input**: one entry per part. Each entry is a `Polygon` or a coordinates array
  (`[exterior, hole, ...]`, or a single ring). Keys are kept in the result. Pass the parts
  separately: once they're merged into a single `Polygon`, there's no way to tell which
  ring belongs to which part. For GeoJSON, that's the original MultiPolygon `coordinates`
  array, one element per part. Don't use `GJTools::geojsonToArray()` here, because it
  regroups rings by geometry.
- **Output**: a list of `['parts' => [$keyA, $keyB], 'area' => float]`, one per
  overlapping pair. It's empty when no parts overlap. Parts that only touch (a shared edge
  or vertex) don't overlap, and an island inside another part's hole doesn't either.
- `$precision` normalizes the parts as the boolean operations do (see "Data
  precision"). Overlaps smaller than `$relativeTolerance` × the total area of the parts are
  treated as rounding noise. The default 1e-12 detects about 1 m² in an area of
  ~1 million km².
- **Cost**: when no parts overlap, about one or two ordinary operations, because the sum
  of the parts' areas is compared with the area of all of them together. Only if that
  shows an overlap does it intersect every pair of parts whose bounding boxes overlap.
  For 8 radar coverages of 720 vertices that overlap heavily (22 pairs), this takes ~2 s.
- **Not covered**: a ring that crosses itself inside a single part, which is a different
  validity problem. Inverted parts are rejected with an `InvalidArgumentException`.

```php
$geojson = json_decode(file_get_contents('coverages.geojson'), true);
$parts = $geojson['features'][0]['geometry']['coordinates'];      // a MultiPolygon

$overlaps = Algorithm::findOverlappingParts($parts);
foreach ($overlaps as $o) {
    printf("parts %s and %s overlap (%.6f square units)\n", $o['parts'][0], $o['parts'][1], $o['area']);
}

// Union the parts instead of letting the overlaps cancel:
if ($overlaps) {
    $merged = Algorithm::unionMany(array_map(fn($p) => Polygon::create()->fillFromArray($p), $parts));
}
```

### Low-level API (for manual pipelines)

```php
$segs1 = Algorithm::segments($polygon1);         // Phase 1
$segs2 = Algorithm::segments($polygon2);
$combined = Algorithm::combine($segs1, $segs2);  // Phase 2: Segment[]
$selected = Algorithm::selectUnion($combined, $segs1->isInverted, $segs2->isInverted); // Boolean selection
$result   = Algorithm::polygon($selected);       // Phase 3
```

The low-level API doesn't normalize the inputs (see "Data precision"). To normalize them
as the public operations do, call
`[$polygon1, $polygon2] = Algorithm::normalizeInputs([$polygon1, $polygon2], $precision);`
once, with all operands, before `segments()` (see [`docs/agents.md`](./docs/agents.md) §3.1).
The examples in this section and in example 5 are run by `tests/ReadmeExamplesTest.php`.

### GeoJSON import

```php
$polygons = GJTools::geojsonToArray('/path/to/file.geojson');
// or passing the JSON directly:
$polygons = GJTools::geojsonToArray('{"type":"FeatureCollection", ...}');
```

### Building polygons by hand

```php
$poly = Polygon::create()->fillFromArray([
    [[0,0], [10,0], [10,10], [0,10]],  // exterior
    [[2,2], [8,2], [8,8], [2,8]],      // hole
]);
```

---

## Usage examples

### Example 1: Union of two rectangles

```php
$rectA = Polygon::create()->fillFromArray([
    [[0,0], [10,0], [10,10], [0,10]]
]);

$rectB = Polygon::create()->fillFromArray([
    [[5,5], [15,5], [15,15], [5,15]]
]);

$result = Algorithm::union($rectA, $rectB);

// Get the coordinates
$coords = $result->getArray();
// $coords[0] → array of [x,y] of the result's outer ring
```

### Example 2: Difference (clipping)

```php
$base = Polygon::create()->fillFromArray([
    [[0,0], [20,0], [20,20], [0,20]]
]);

$hole = Polygon::create()->fillFromArray([
    [[5,5], [15,5], [15,15], [5,15]]
]);

// The base with a square hole in the middle
$result = Algorithm::difference($base, $hole);
```

### Example 3: Union of many polygons

```php
$polygons = array_map(function($ring) {
    return Polygon::create()->fillFromArray([$ring]);
}, $rings);

$merged = Algorithm::unionMany($polygons);
```

### Example 4: From GeoJSON

```php
$rings = GJTools::geojsonToArray('file.geojson');

// Convert to Polygon objects
$polygons = array_map(function($ringSet) {
    return Polygon::create()->fillFromArray($ringSet);
}, $rings);

$result = Algorithm::unionMany($polygons);
$geojsonCoords = $result->getArrayClosed();
```

### Example 5: Manual pipeline (maximum control)

```php
// Process the polygons separately and reuse their segments
$segsA = Algorithm::segments($polyA);
$segsB = Algorithm::segments($polyB);

// Try several operations without reprocessing the original polygons
$combined = Algorithm::combine($segsA, $segsB);
$union = Algorithm::polygon(Algorithm::selectUnion($combined, $segsA->isInverted, $segsB->isInverted));
$inter = Algorithm::polygon(Algorithm::selectIntersect($combined, $segsA->isInverted, $segsB->isInverted));
```

---

## Optimizations

### 1. Skip list for EventList and StatusList
Instead of plain linked lists (O(n) per search), a **skip list** with random heights of up to 32 levels is used. This brings searches and insertions down to amortized **O(log n)**, which matters in the sweep line, where these operations are the bottleneck.

### 2. Hash indexes for segmentChainer
Ring assembly uses hash tables (`$headIndex`, `$tailIndex`) keyed by a quantized point key. Finding whether a point already exists in some chain costs **O(1)** instead of O(n).

### 3. Cached bounding box in Segment
Each `Segment` precomputes and stores `minX`, `maxX`, `minY`, `maxY` and `len2` when it is created (and recomputes them after a split). The early AABB rejection in `checkIntersection` avoids computing the algebraic intersection for the vast majority of non-overlapping segment pairs.

### 4. PolySegments bounds and geometric short-circuits
`PolySegments` stores the bounding box of its segments. `unionSegments`, `intersectSegments`, `xorSegments` and `differenceSegments` first check whether the bounds overlap:
- **Union/XOR without overlap**: concatenates the segments directly, with no intersection.
- **Intersection without overlap**: returns empty immediately.
- **Difference without overlap**: returns the left operand directly.

### 5. Balanced reduction for unionMany
`reduceBalanced` combines the polygons in a binary tree instead of linearly, cutting the depth of combination from O(n) to **O(log n)** levels, with better memory behaviour.

### 6. Sorting by position before the reduction
Before the reduction, the polygons' segment sets (`PolySegments`) are sorted by the minimum X of their bounding box. This tends to pair spatially close polygons first, maximizing the geometric short-circuits of point 4.

### 7. Collinear simplification during assembly
When chaining segments, `appendChainIdx` and the extension case in `segmentChainer` remove intermediate vertices when three consecutive points are collinear. This reduces the number of vertices of the result without losing precision.

### 8. Point quantization for hash keys
`pointKey()` quantizes the coordinates by multiplying by `1/TOLERANCE` and rounding. Two points within the tolerance therefore produce the same key, which avoids orphan chains caused by floating-point errors.

### 9. `snode` back-pointer in Node
Each event `Node` keeps a direct reference to the `SkipNode` that contains it. Deleting an event costs **O(node height)** with no search, avoiding per-node closures and reducing pressure on the GC.

### 10. Splitting self-touching rings
`splitSelfTouchingRegions` finds and splits rings that touch themselves at a point (a figure "8"), so the final polygon only contains valid simple cycles.
Since 3.0.1 this takes linear time per ring (a single pass with a hash of the points);
before, it compared every pair of vertices of every result ring, which dominated
operations producing large rings (ISSUES.md #13).

---

## Suggested improvements

Findings, fixes and proposals are tracked in [`ISSUES.md`](./ISSUES.md), with one
progress check per item (`vendor/bin/phpunit --testsuite issues --testdox --colors=never`).
Still open:

| Item | Topic | Status |
|---|---|---|
| ISSUES.md #7 | `GJTools` rejects the whole input when one ring is degenerate | Decision needed |
| ISSUES.md #8 | Projected coordinates | Documented limitation with a workaround (see [Coordinate systems](#coordinate-systems-lonlat-and-projected-coordinates)); fix plan tested |
| ISSUES.md #12 | Robust core (snap rounding) | Long term |

The improvements this section used to list are all done: point-key caching, the
`$precision` argument of `ringKey`/`polygonKey`, the collinear-point tolerance in
`GJTools` (ISSUES.md F4), the return type of `combine()`, the removal of `__operate` and
`CombinedPolySegments`, the `intersectMany`/`differenceMany`/`xorMany` functions, and
array input in `buildGeometryFromCoordinates`, and the quadratic
`__splitRegionAtDuplicates`, which was measured and made linear in 3.0.1 (ISSUES.md #13).

## Profiling

- Check that the xdebug module is available and loaded:
php -m | grep xdebug
- Launch PHP with xdebug enabled:
php \
    -dxdebug.mode=profile \
    -dxdebug.start_with_request=yes \
    -dxdebug.output_dir=xdebug-profiler/ \
    tests.php

## Testing

Some tests are in tests.php; extended coverage is in PHPUnit:

- php tests.php
- ./vendor/bin/phpunit
- ./vendor/bin/phpstan analyse --error-format=raw

Requirements: PHP >= 8.1 and, for PHPUnit, the PHP extensions `dom`, `mbstring`
and `xmlwriter` (plus `json`, `libxml` and `tokenizer`, usually built in). The
library itself doesn't need them. On Debian/Ubuntu:

    sudo apt install php-xml php-mbstring

Without them `composer install` refuses to install PHPUnit, and PHPUnit stops with
"PHPUnit requires the "dom", ... extensions".

Known issues and their status are tracked in [`ISSUES.md`](./ISSUES.md). To see
which ones are already fixed:

- ./vendor/bin/phpunit --testsuite issues --testdox --colors=never

Stress suite: 32 radar-coverage scenarios (8 and 9 radars within 300 km, 720-vertex
irregular coverages, exact coverage layers 0..N computed two independent ways and
checked without using the library). It takes ~1-3 minutes per scenario, so it is not
part of the default suite; CI runs it on every merge to `main`
(`.github/workflows/stress.yml`, 8 parallel shards on PHP 8.3 and 8.5), and it can be
run by hand from the Actions tab on any branch. Locally:

- ./vendor/bin/phpunit --testsuite stress
- STRESS_SHARDS=4 STRESS_SHARD=0 ./vendor/bin/phpunit --testsuite stress   (shard 1 of 4)

## Tutorials and notes

* [Interactive tutorial Polygon Clipping (Part 1)](https://sean.fun/a/polygon-clipping-pt1/)
* [Interactive tutorial Polygon Clipping (Part 2)](https://sean.fun/a/polygon-clipping-pt2/)
* [Notes on the Martinez-Rueda Polygon Clipping algorithm](https://liorsinai.github.io/mathematics/2025/01/11/bentley-ottman.html)
* Let's build! Boolean operations of polygons[Part 1 - Introduction](https://wellquite.org/posts/lets_build/polygons_intro/)[Part 2 - Intersections](https://wellquite.org/posts/lets_build/polygons_intersections/)

## Resources

* To understand the algorithm, you can go [here](https://unpkg.com/polybooljs@1.2.0/dist/demo.html)
* Loosely based on the F. Martinez (2008) algorithm:
    * [Website](https://www4.ujaen.es/~fmartin/bool_op.html)
    * A new algorithm for computing Boolean operations on polygons 2009 [Research Gate](https://www.researchgate.net/publication/220163820_A_new_algorithm_for_computing_Boolean_operations_on_polygons)[Science Direct](https://www.sciencedirect.com/science/article/abs/pii/S0965997813000379)
    * [A simple algorithm for Boolean operations on polygons 2013](https://investigacion.ujaen.es/documentos/5f1cdfbd29995265e44d906f?lang=en)

### History
* This library is a port for PHP of [pypolybool](https://github.com/KaivnD/pypolybool)
* Previously, it was a port of the JS library [polybooljs](https://github.com/velipso/polybooljs)
* Help from a .NET [port](https://github.com/idormenco/PolyBool.Net)

