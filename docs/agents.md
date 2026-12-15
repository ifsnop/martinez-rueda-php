# Using martinez-rueda-php: guide for AI coding agents

Read this before writing or changing code that uses `ifsnop/martinez-rueda-php`. It lists the rules that
are easy to get wrong and that silently produce wrong geometry (lost or invented regions) instead of an
error. Background and measurements are in [`README.md`](../README.md), [`ISSUES.md`](../ISSUES.md) and
[`CHANGELOG.md`](../CHANGELOG.md). The section numbers below are cited from other projects, so keep them
stable.

## 1. Quick start

```php
use Ifsnop\MartinezRueda\Algorithm;
use Ifsnop\MartinezRueda\Polygon;

// A polygon is a list of rings; a ring is a list of [x, y] points (closing point optional)
$a = Polygon::create()->fillFromArray([[[0, 0], [0, 2], [2, 2], [2, 0]]]);
$b = Polygon::create()->fillFromArray([[[1, 1], [1, 3], [3, 3], [3, 1]]]);

$u = Algorithm::union($a, $b);         // also intersect(), difference() (a − b), xoring()
$rings = $u->getArray();               // [[[x, y], ...], ...], rings open (no closing point)
$closed = $u->getArrayClosed();        // same, each ring closed
$isEmpty = (0 === $u->numPoints);

$all = Algorithm::unionMany([$a, $b /* , ... */]);  // also intersectMany, xorMany, differenceMany
```

- Install: `composer require ifsnop/martinez-rueda-php:^3.1`. The 3.x series normalizes inputs (see §3);
  `Algorithm::normalizeInputs()` is public since 3.1 (see §3.1). Don't target 2.x.
- `Polygon::create()` without `fillFromArray()` is a valid empty operand.
- `*Many()` needs at least one polygon. With one, it returns a cleaned copy (the same as `union(P, empty)`).
- `fillFromArray()` accepts a ring, a polygon (list of rings) or a list of polygons. **All rings are
  flattened into one operand**; see §4 for what that means.

## 2. Coordinates: lon/lat in degrees

- The library is planar and designed for **lon/lat degrees** (any coordinates up to a few hundred units).
  Its length tolerance `Algorithm::TOLERANCE` = 1e-12 is absolute: about 0.1 µm in degrees.
- The order of the pair doesn't matter (`[lon, lat]` or `[lat, lon]`), as long as every operand uses the
  same order.
- **Projected coordinates in metres (UTM, Web Mercator) give wrong results as they are**, when edges nearly
  coincide (shared borders, adjacent parcels). Either reproject to lon/lat, or use the exact workaround
  from the README ("Coordinate systems"):
  1. subtract a round origin near the data;
  2. divide by 2^17;
  3. operate and transform back.

  For rounded data, also pass the resolution in local units as `$precision`.
- Features smaller than about 1e-9° (0.1 mm) are unreliable, and slivers narrower than 1e-12 are dropped.

## 3. Prefer the public operations: they normalize the inputs

Every public operation (`union`, `intersect`, `difference`, `xoring`, `*Many`, `findOverlappingParts`)
first **normalizes** its operands (`InputNormalizer`):

- vertices closer than the tolerance become one;
- an edge passing closer than the tolerance to a vertex is split at that vertex;
- zero-width spikes A→B→A are removed.

No vertex moves more than the tolerance. Without this step, near-coincident vertices make the sweep
decide inconsistently, and it can **drop or add whole regions**.

The `$precision` argument of every public operation controls the tolerance:

| `$precision` | Tolerance |
|---|---|
| `null` (default) | `Algorithm::TOLERANCE`, or the data's resolution if every coordinate has 5–9 decimals (1e-7 for 7-decimal GeoJSON) |
| `> 0` | that value, in coordinate units, never below `Algorithm::TOLERANCE` |
| `0.0` | no normalization at all (pre-3.0 behaviour); don't use it unless you know the input is clean |

Don't round the inputs to a grid yourself to "help": it creates near-coincident edges. Use `$precision`.

### 3.1 The low-level API does not normalize

`Algorithm::segments()`, `combine()`, `selectUnion()`/`selectIntersect()`/`selectDifference()`/`selectXor()`
and `polygon()` are public so a caller can reuse work. A typical case is getting both `A ∩ B` and `A − B`
from **one** sweep. These functions **skip normalization**.

If you use them, normalize all operands yourself, **in one call**, with
`Algorithm::normalizeInputs(array $polygons, ?float $precision = null): array`. It is the function the
public operations call, so it applies exactly the same rule, and `$precision` means the same as in §3:

```php
[$a, $b] = Algorithm::normalizeInputs([$a, $b]);   // or pass your $precision; keys are kept

$sweep = Algorithm::combine(Algorithm::segments($a), Algorithm::segments($b));
$inter = Algorithm::polygon(Algorithm::selectIntersect($sweep, $a->isInverted, $b->isInverted));
$diff  = Algorithm::polygon(Algorithm::selectDifference($sweep, $a->isInverted, $b->isInverted));
```

- **Normalize all operands together**, not one by one. Only a single call unifies near-coincident
  vertices that belong to different operands.
- With `$precision = null`, full-precision coordinates (for example, the results of other operations or
  computed outlines) are normalized with `Algorithm::TOLERANCE`.
- Don't rebuild the rule from `InputNormalizer::detectPrecision()` and `InputNormalizer::normalize()`:
  `normalizeInputs()` is the single definition of it, and it follows any future change.
- Normalization costs about 2–9 % of an operation. Do it once per set of inputs, not before every
  low-level call.
- Normalization drops rings with fewer than 3 vertices, so a polygon can come back empty
  (`numPoints === 0`). Handle that.
- Results of a sweep on normalized inputs can be fed to further low-level calls. If you then pass them to
  public operations, those normalize again by themselves. That is cheap and correct, and you don't need
  to avoid it.

**Real failure this prevents.** A radar-coverage tool (BERTA) ran its own incremental sweep through the
low-level API without normalizing. Some coverage outlines had pinches 1e-13° wide and spikes A→B→A′ with A′
1e-12° from A. The union of two coverages that don't even touch lost 90 % of one of them:
101,201 km² instead of 143,587 km². 4 of 97 single-coverage inputs lost 90–98 % of their area. One
normalization call over all operands, as above, fixed all of them.

### 3.2 Always select before `polygon()`

`segments()` returns **every** segment with its fill flags, including internal ones (inside on both
sides, e.g. an edge shared by two rings of the same polygon). `polygon(segments($p))` chains those too and
gives nonsense. Always pass a selection (`selectUnion()`, …) to `polygon()`. To clean up a single polygon,
use `Algorithm::union($p, Polygon::create())`.

## 4. Fill rule: even-odd

A point is inside a `Polygon` if an **odd** number of its rings surround it. This applies in every
operation:

- **Overlapping rings of the same operand cancel**: the overlap is outside. A ring given twice
  disappears.
- **Ring orientation is ignored on input**. A ring inside another is a hole because of nesting, whatever
  its direction.

To get "covered by any of them" from parts that may overlap (coverages, parcels, MultiPolygon parts),
pass **one `Polygon` per part** to `unionMany()`. Don't put all the parts in one `fillFromArray()`:

```php
// WRONG for "covered by any": the overlap cancels
$p = Polygon::create()->fillFromArray([$coverageA, $coverageB]);
// RIGHT
$covered = Algorithm::unionMany([
    Polygon::create()->fillFromArray([$coverageA]),
    Polygon::create()->fillFromArray([$coverageB]),
]);
```

To check input data, use `Algorithm::findOverlappingParts($parts)`. It takes one entry per part and
returns the overlapping pairs and their areas.

## 5. Reading the results

- `getArray()` gives a flat list of rings, **open** (no repeated closing point).
- **Output orientation is not meaningful, and holes are not marked.** An outer ring and its hole can come
  out with the same orientation, and in any order (the hole may come first). To build polygons with
  holes (GeoJSON, KML, WKT), nest the rings by containment. Don't use the sign of their area. A robust
  way:
  1. sort the rings by absolute area, largest first;
  2. take each ring's parent to be the smallest larger ring that contains it;
  3. treat rings at an even depth as exteriors and rings at an odd depth as holes.

  Test containment with a vertex of the ring that is **not** on the candidate parent's border, because
  rings can touch at a vertex.
- An empty result has `numPoints === 0` and no rings.
- `Algorithm::polygonBounds($p)` gives `[minX, minY, maxX, maxY]` (or `null`), and
  `Algorithm::boundsOverlap()` compares two such boxes. Use them to skip operations whose operands can't
  touch.
- `GJTools::signedArea($ring)` expects a **closed** ring (append the first point).

## 6. Verifying geometry in tests

Don't trust "the code ran". Check invariants that don't use the library itself:

- **Area identities:**
  - `area(A ∪ B) = area(A) + area(B) − area(A ∩ B)`;
  - for pieces known not to overlap, their areas must add up to the area of their union.

  Use a relative tolerance of about 1e-6.
- **Measure areas independently of ring grouping**, with even-odd over all edges. For example, use a
  scanline: for each horizontal line, sort the x of every edge crossing and add up the lengths between
  pairs. A point-in-polygon test on one vertex per ring is fooled when rings touch.
- **Point sampling:** for random points, compare `inside(result)` with the boolean expression of
  `inside(A)` and `inside(B)`, all with even-odd. Skip points within a small distance of any edge.
- **Include degenerate inputs** like the ones real data produces:
  - shared edges;
  - vertices 1e-13 apart that should coincide;
  - zero-width spikes;
  - touching rings;
  - operands with disjoint bounding boxes, which take a fast path in `union`.

## 7. Checklist

- [ ] Coordinates are lon/lat degrees, or projected data goes through the README workaround.
- [ ] Only public operations are used. Or, if the low-level API is used, all operands are normalized in
      one `Algorithm::normalizeInputs()` call.
- [ ] `polygon()` only receives the output of a `select*()` function.
- [ ] Parts that may overlap are separate polygons in `unionMany()`, not rings of one polygon.
- [ ] Holes in the output are found by nesting, not by orientation or ring order.
- [ ] Empty inputs and empty results (`numPoints === 0`) are handled.
- [ ] Tests check area identities or point sampling, measured independently of the library.
