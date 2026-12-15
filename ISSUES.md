# Known issues and findings

Results of a robustness review done on 2026-11-24 (randomized testing against an
independent point-in-polygon oracle, the polygon-clipping end-to-end fixtures,
PHPStan, and a dedicated study of coordinate-scale precision with lon/lat inputs).

Each entry lists **the problem**, **how it was found / how to reproduce it**, the
**proposed fix** and **how to verify** it, so items can be fixed and checked one
at a time. Tick the box when an item is done.

- Severity: **High** = wrong results on realistic input · **Medium** = wrong results
  on unusual input, or a gap that hides bugs · **Low** = robustness, tooling, cleanup.
- Line numbers refer to branch `fix/edge-shortcut-phpstan-fuzz` and will drift.
- **Progress check:** `tests/issues/IssuesProgressTest.php` has one or more tests
  per item, named after its ID (`testF1_…`, `testIssue01_…`). A pass means fixed,
  a fail means still open, and the failure message says what's missing. The file
  isn't in the default suite, so it doesn't break CI. Run it with:

  ```
  vendor/bin/phpunit --testsuite issues --testdox --colors=never
  ```

  The decision items (3, 7) can't know which way you'll decide; those tests check
  that whichever decision you make is applied consistently and documented. If you
  fix an item differently from the proposal, check its test still measures the
  right thing. A green check doesn't replace running `vendor/bin/phpunit` and
  `php tests.php`. For example, the snap experiment in item 2 turns its checks
  green but breaks `tests.php` #8.
- `tests/RandomizedClippingTest.php` is the main tool for checking any geometric
  change. Run a deeper pass with
  `FUZZ_ITERS=200 FUZZ_SEEDS=5 vendor/bin/phpunit tests/RandomizedClippingTest.php`.

## Summary

| ID | Title | Severity | Status |
|---|---|---|---|
| [F1](#f1-lost-regions-when-bounding-boxes-dont-overlap) | Lost regions when bounding boxes don't overlap | High | Fixed (`c80e851`) |
| [F2](#f2-phpstan-never-analysed-any-file) | PHPStan never analysed any file | Low | Fixed (`45bdeee`) |
| [F3](#f3-single-geometry-fixtures-were-always-skipped) | 15 single-geometry fixtures always skipped | Medium | Fixed (`a11d7ab`) |
| [F4](#f4-gjtools-collinear-removal-deleted-the-wrong-vertex) | GJTools collinear removal deleted the wrong vertex | High | Fixed (this branch) |
| [1](#1-scale-dependent-tolerances-small-lonlat-features-give-wrong-results) | Scale-dependent tolerances: small lon/lat features give wrong results | High | Fixed (this branch) |
| [2](#2-endpoint-snapping-tolerance-is-relative-to-segment-length) | Endpoint snapping tolerance is relative to segment length | High | Fixed (this branch) |
| [3](#3-fill-rule-for-overlapping-parts-and-duplicated-rings-is-undecided) | Fill rule for overlapping parts / duplicated rings undecided | Medium | Decided: even-odd; documented and tested |
| [4](#4-e2e-comparison-uses-the-library-itself-false-passes) | E2E comparison uses the library itself (false passes) | Medium | Fixed (this branch) |
| [5](#5-polygoncreate-leaves-isinverted-uninitialized) | `Polygon::create()` leaves `isInverted` uninitialized | Low | Fixed (this branch) |
| [6](#6-many-with-a-single-polygon-return-the-raw-input) | `*Many()` with a single polygon return the raw input | Low | Fixed (this branch) |
| [7](#7-gjtools-rejects-the-whole-input-when-one-ring-is-degenerate) | GJTools rejects the whole input when one ring is degenerate | Low | Open, decision needed |
| [8](#8-pointkey-overflows-and-projected-coordinates-are-not-supported) | `pointKey()` overflow / projected coordinates | Low (lon/lat) | Documented limitation with a tested workaround (README); fix plan tested |
| [9](#9-remaining-phpstan-findings) | Remaining PHPStan findings | Low | Fixed (this branch); PHPStan now blocking in CI |
| [10](#10-repository-and-ci-hygiene) | Repository and CI hygiene | Low | Fixed (this branch) |
| [11](#11-chained-results-whose-vertices-differ-in-a-few-ulps) | Chained results whose vertices differ in a few ulps | High | Fixed (this branch) |
| [12](#12-robust-core-snap-rounding) | Robust core (snap rounding) | — | Open, long term |
| [13](#13-splitting-self-touching-result-rings-was-quadratic) | Splitting self-touching result rings was quadratic | Medium (performance) | Fixed (3.0.1) |
| [L](#known-limitations-accepted) | Known limitations (accepted) | — | Documented |

---

## Fixed

### F1. Lost regions when bounding boxes don't overlap

- [x] Fixed in `c80e851`.

**Problem.** `unionSegments`, `xorSegments` and `differenceSegments`
(`src/Ifsnop/MartinezRueda/Algorithm.php`) skip `combineSelect()` when the
operands' bounding boxes don't overlap, and pass the phase-1 segments directly to
`polygon()`. Phase 1 also produces *internal* edges, which have the same fill on
both sides (for example the edge shared by two adjacent rings of a multipolygon).
`combineSelect()` would discard them. Left in, they break the ring chainer, and
whole regions disappear.

**Repro (before the fix).** `union([[0,0],[1,0],[1,1],[0,1]] + [[1,0],[2,0],[2,1],[1,1]], far-away square)`
returned only the first square. The randomized test failed on 2.7% (grid) and
5.8% (rotated grid) of operations.

**Fix.** `boundaryOnly()` filters `myFill->above !== myFill->below` on the
shortcut paths only, so the input of `combine()` is unchanged.

**Verify.** `RandomizedClippingTest::testAdjacentRingsWithDisjointBoundingBoxes`
and the `grid`/`rotgrid` cases fail on the old code and pass now.

### F2. PHPStan never analysed any file

- [x] Fixed in `45bdeee`.

`phpstan.neon` pointed to `src/Ifnsop/...` (typo) with a `*.php` glob that
PHPStan doesn't expand. It now points to `./src/Ifsnop/MartinezRueda`. The
findings it now reports are listed in [9](#9-remaining-phpstan-findings).

### F3. Single-geometry fixtures were always skipped

- [x] Fixed in `a11d7ab`.

15 polygon-clipping fixtures have a single input geometry, and the E2E test
skipped them. They now run against an empty polygon, which is equivalent to
cleaning the geometry. The cases that differ for known reasons are listed in
`KNOWN_DEVIATIONS` in `tests/PolygonClippingE2ETest.php` and reported as
*incomplete*. See [3](#3-fill-rule-for-overlapping-parts-and-duplicated-rings-is-undecided),
[4](#4-e2e-comparison-uses-the-library-itself-false-passes) and
[L](#known-limitations-accepted).

### F4. GJTools collinear removal deleted the wrong vertex

- [x] Fixed on this branch.

**Problem.** `GJTools::removeColinearPointsFromPolygon` (used by
`geojsonToArray()` on every input ring) checked whether B lies on the line A–C,
but then deleted **A** instead of B. Real corners were lost and the shape of
GeoJSON input changed:
`[[0,0],[1,3],[2,0],[3,0],[4,0],[4,4],[0,4]]` became `…[1,3],[3,0]…`. The corner
(2,0) was removed and the redundant (3,0) was kept. It also compared a
cross product (an area) against the absolute 1e-12, which collapsed small lon/lat
rings: a 1 cm triangle (fixture `very-small-polygon`) turned into 2 points.

**Fix.** B is removed when its *distance* to the line from the last **kept**
vertex to the next vertex is below `Algorithm::TOLERANCE`. This also removes
consecutive collinear points, and the first vertex is checked too, since the ring
is circular. A ring left with fewer than 3 distinct vertices is returned open, so
`closeRing()` still throws the "invalid ring" exception (code 101) as before.

**Verify.** The new `GJToolsTest::testRemoveColinear*` tests (4) fail on the old
code and pass now. A side effect: `thin-vertical-triangle-2` (9e-15 wide) is now
treated as degenerate by GJTools too, which is consistent with
[L](#known-limitations-accepted).

---

## Open

### 1. Scale-dependent tolerances: small lon/lat features give wrong results

- [x] Fixed on this branch: the patch below is applied to `Point.php`.

**Severity:** High for anyone clipping small features (buildings, parcels) in degrees.

**Problem.** Three predicates compare a **cross product** against the absolute
`Algorithm::TOLERANCE = 1e-12`:

- `Point::collinear` (`src/Ifsnop/MartinezRueda/Point.php:31`)
- `Point::pointAboveOrOnLine` (`Point.php:69`)
- the parallel test in `Point::linesIntersect` (`Point.php:120`, `abs($axb) < TOLERANCE`)

A cross product is area-like, so it scales with length². For features L degrees
wide, angles below about `1e-12 / L²` count as degenerate: about 0.6° at
L = 1e-5° (≈1 m), and every angle at L = 1e-6°. Crossing edges are then called
"parallel" and "collinear", the sweep makes inconsistent decisions, and whole
regions are dropped or added. **All three must be fixed together.** Fixing one or
two makes the sweep inconsistent and doesn't help. `between()` (`Point.php:89`)
matters only at the margin.

Position doesn't matter; only feature size does. Results at lon/lat -3.7, 40 or
180 are the same as at 0.

**Evidence** (failure rate, random polygons near Madrid, after F1):

| feature size | 1e-6° | 1e-5° | 1e-4° | 1e-3° | 1e-2° | ≥ 1e-1° |
|---|---|---|---|---|---|---|
| current code | 75% | 16% | 13% | 12.5%* | 6.8%* | ~0 |
| with proposed fix | 0.9–1.3%** | 0 | 0 | 0 | 0 | 0 |

\* small features inside a large operation. \*\* only features of 1e-10 to 1e-9°.

Minimal repro (two triangles about 15 m wide; the union comes back empty):

```
A = [[-3.699848772543026,40.40004447766722],[-3.699861673144788,40.40005385016095],[-3.6998228041022325,40.40011705732156]]
B = [[-3.699906427846182,40.40018978313583],[-3.69998721385193,40.400144433425936],[-3.6998277419565775,40.39995413437151]]
Algorithm::union(A, B) == []      // expected: a 7-vertex polygon
```

Fixture `very-small-polygon` (a 1 cm lon/lat triangle) is also returned empty.

**Proposed fix ("length-type tolerances").** Turn each area test into a distance
test, `|cross| <= TOLERANCE × length`, meaning "the point is within 1e-12°
(≈0.1 µm) of the line". `compare`, `__eq`, `pointKey` and the coordinates are
untouched. The length is the L1 norm, which avoids `sqrt`/`max()`; it is between
1× and 4× the longest side, which is enough for a tolerance.

```diff
--- a/src/Ifsnop/MartinezRueda/Point.php
+++ b/src/Ifsnop/MartinezRueda/Point.php
@@ public static function collinear(Point $point1, Point $point2, Point $point3): bool
         $dx2 = $point2->x - $point3->x;
         $dy2 = $point2->y - $point3->y;
 
-        return abs($dx1 * $dy2 - $dx2 * $dy1) < Algorithm::TOLERANCE;
+        $l = abs($dx1) + abs($dy1) + abs($dx2) + abs($dy2); // bound on the longest side (factor <= 4)
+        return abs($dx1 * $dy2 - $dx2 * $dy1) <= Algorithm::TOLERANCE * $l; // <=: three identical points (l=0) are collinear
     }
@@ public static function pointAboveOrOnLine(Point $point, Point $left, Point $right): bool
         $orient = (($rx - $lx) * ($py - $ly)) - (($ry - $ly) * ($px - $lx));
-        return $orient >= -Algorithm::TOLERANCE;
+        return $orient >= -Algorithm::TOLERANCE * (abs($rx - $lx) + abs($ry - $ly));
     }
@@ public static function between(Point $p, Point $a, Point $b): bool
         $cross = $abx * $apy - $aby * $apx;
-        $epsGeom = max(1.0, $len) * (1.0 * $eps);
+        $epsGeom = $len * $eps; // distance from p to line ab < eps
         if (abs($cross) > $epsGeom) return false;
@@ public static function linesIntersect(Point $a0, Point $a1, Point $b0, Point $b1): ?array
         $axb = $adx * $bdy - $ady * $bdx;
 
-        if (abs($axb) < Algorithm::TOLERANCE) {
+        if (abs($axb) < Algorithm::TOLERANCE * (abs($adx) + abs($ady) + abs($bdx) + abs($bdy))) {
             return null;
         }
```

**Measured with the fix** (on top of F1 and F4):

- Fuzz: 0 failures at every feature size from 1e-5° to 10°, at all lon/lat
  positions tried, out of 51,200 cases.
- `very-small-polygon` is kept with its exact area.
- PHPUnit: all OK.
- Speed: +5–8% (Europe/Australia benchmarks, `tests.php`).
- Continental real data (Europe, Australia) gives identical results.

**Alternatives that were tested and rejected:**

| Alternative | Why rejected |
|---|---|
| Normalizing coordinates (move to origin and scale to unit size, transform back) | Rejected by the maintainer. It also caused new gross errors where the current code is right, and fails 5.75% on small rotated grids. |
| Per-operation tolerance from the bounding box | Same weakness as normalization: a small feature inside a large operation fails. It also breaks 4 existing tests. |
| Exact predicates (Shewchuk orient2d, no epsilon) | Fixes scale, but breaks almost-coincident inexact edges at every scale (8–10% on rotated grids). +9–16% runtime. |

**Risks of the proposed fix:**

- "On the line" now means within 1e-12° of distance whatever the edge length.
  That is slightly looser for edges longer than 1°, and much stricter for short
  edges, which is the point of the fix.
- Outputs keep genuine µm-scale steps that the old test simplified away (see
  `tests.php` #13 below).
- Features smaller than about 1e-9° (0.1 mm) still fail. Don't lower TOLERANCE to
  compensate: the float spacing at 180° is 2.8e-14.

**Side effect (handled).** With the fix, `tests.php` case #13 keeps one more
vertex, `[40.49956209027567,-3.5237618118787744]`. Checked by hand: it is exactly
where B's top edge crosses A's left edge, 5.4e-10° (≈60 µm) below A's top-left
corner. The old area test called the three points collinear
(|cross| = 3.8e-13 < 1e-12) and dropped it, cutting off a sliver of about
1.9e-13 deg². The expected output of #13 now includes the vertex. It fails with
the old `Point.php`, so #13 also guards this fix.

**Verification done.**

1. `php tests.php`: 20/20, with #13 updated as above. Runtime 0.65 s vs 0.62 s
   (+5%).
2. `vendor/bin/phpunit`: OK. `very-small-polygon::union` passes for real and is
   no longer in `KNOWN_DEVIATIONS`.
3. `RandomizedClippingTest::PLACEMENTS` has a new `'metre' => [-3.7, 1e-5]`
   placement (features of 1–5 m): 14 cases, 5 of them fail with the old code.
   A deeper pass (`FUZZ_ITERS=100 FUZZ_SEEDS=3`) passes everywhere.
4. Progress suite: the three `testIssue01_*` checks pass.

### 2. Endpoint snapping tolerance is relative to segment length

- [x] Fixed on this branch: rounded inputs are normalized by default (`InputNormalizer`).

**Severity:** High. It affected normal-sized features with typical 7-decimal GeoJSON.

**What the problem really was.** When the sweep finds edge A crossing edge B "almost
at" B's endpoint, it doesn't split A at the true crossing. It assumes a T-junction
and splits A **at B's endpoint** (`eventDivide($ev1, $b2)` in
`Intersecter::checkIntersection`). "Almost" means within
`TOLERANCE_SQRT = 1e-6` × |B| (`Point::__calcAlongUsingValue`), which is 3 cm on a
30 km edge.

- **Origin of the 1e-6.** The initial port (April 2025) used polybooljs's single
  epsilon, 1e-10, for this. On 2026-06-08 `TOLERANCE` went to 1e-12, but this test was
  switched to `TOLERANCE_SQRT` (1e-6), "the square root of TOLERANCE, for squared
  values". The value it compares isn't squared: it's a dimensionless position along
  the segment. The snap became 10,000× looser than the original.
- **The repro case.** Three snaps were applied to endpoints 1.4e-8–4.6e-8° (1.5–5 mm)
  off the other edge: shared corners that rounding to 7 decimals had separated. Bending
  an edge without re-checking its relations with other segments leaves the sweep
  inconsistent, and a third of the union was lost.
- **The snap is a symptom, not the root cause.** With a distance-based snap
  (< 1e-12°, consistent with item 1) the repro passes, but other rounded grids still
  fail (10–17 operations of 400), and an exact-data case that passes today breaks:
  the snap also absorbs the floating-point error of computed crossings. No snap value
  removes the failures; changing it only moves them.
- **The real ingredient** is near-degenerate geometry at a scale larger than the
  tolerance. The minimal case: three edges that were one straight line before rounding
  to 7 decimals, now 0.3–2.4 mm apart at an angle of 1e-8 rad. Exact data: 0 failures.
  The same data rounded to 7 decimals (how neighbouring parcels arrive in GeoJSON): up
  to 5% of operations grossly wrong.

**Other libraries** (same 802 polygon pairs, each checked against its own fill rule):

| Library | Approach | Rounded grids, 7 decimals |
|---|---|---|
| polybooljs 1.2.2 (origin of this port) | parametric snap, eps 1e-10 | 14–46% failures, mostly exceptions |
| martinez-polygon-clipping 0.9.1 | exact `orient2d` + 4-ulp snap | 1–2%, and 4.5% even on exact data |
| polygon-clipping 0.15.7 | T-junction only if on the line to machine precision; all crossings rounded to previously seen coordinates | 0–1% (exceptions) |
| Clipper 6.4.2 | integer coordinates; every crossing rounded to the grid | 0% |
| jsts 2.12.1 (JTS) | snapping with tolerance, snap rounding if topology is inconsistent | 0% wrong (some exceptions) |
| this library before the fix | parametric snap, 1e-6 | 0–4.75% |

The literature agrees. Epsilon tests inside predicates give contradictory decisions
that no epsilon can fix (Kettner et al. 2004/2008). The accepted remedy is consistent,
global rounding: snap rounding (Greene; Hobby 1999; Halperin & Packer's iterated snap
rounding), or Milenkovic's "data normalization" (1988): before operating, move vertices
within ε of an edge onto it and split the edge there (*vertex shifting* + *edge
cracking*), until nothing changes. polybooljs had the same debate (PR #8, 2017, scale
epsilon by segment length; never merged).

**Fix.** `InputNormalizer` applies Milenkovic's normalization to all operands together
before every public operation (`union`, `intersect`, `difference`, `xoring`, `*Many`):
vertices closer than the tolerance are unified, and edges passing closer than the
tolerance to a vertex are split at it, repeated until stable. No coordinate moves more
than the tolerance. Grid indexes keep it near-linear (~30 ms for Europe + a shifted
copy). New optional parameter `?float $precision` on all those operations:

- `null` (default): **automatic**. If every coordinate has at most 5–9 decimals, the
  tolerance is that quantum (1e-7 for 7 decimals). Integers or full-precision data are
  not normalized: there's no way to tell "exact integers" from "rounded to integers",
  and tolerance 1 would destroy integer geometry (tested: it breaks
  `issue-36`, `issue-38` and `multipolys-with-disjoint-polys`).
- `0.0`: disabled (previous behaviour).
- `> 0`: explicit tolerance in coordinate units.

The low-level API (`segments()`, `combine()`, `polygon()`) doesn't normalize.

**Alternatives measured and rejected:**

| Alternative | Result |
|---|---|
| Lower the sweep snap to 1e-8 ("phase 0") | All existing tests pass and the repro is fixed, but rounded-grid failures only drop 78 → 32 of 2,400, and get worse at 0.001° (0 → 6). Not applied. |
| Distance-based sweep snap (< 1e-12°) | Repro fixed, but an exact-data case breaks. |
| Fixed 1 mm floor (normalize with 1e-8) | Not enough for 7 decimals: rounding moves vertices up to ~8 mm (6–13 failures of 300 remain). |
| Round inputs to a 1 mm grid | Makes it worse: exact data goes from 0 to 16 failures of 300. Rounding is what creates the problem. |
| Validate and retry (JTS style), integers / snap rounding (Clipper style) | Much larger changes; not needed given the results below. |

**Verification done.**

- Strategy matrix (rounded grids with 6, 7 and 9 decimals, exact grids, tiles,
  1 m stars; 300 operations each): automatic normalization gives **0 failures
  everywhere**, against 2–23 before.
- `php tests.php`: 20/20 (#13 has 15-decimal coordinates, so it isn't normalized).
- `vendor/bin/phpunit`: 308 tests OK. New: `tests/InputNormalizerTest.php` (14 tests:
  detection, unification, edge cracking, explicit and disabled precision, `*Many`) and a
  `geojson` placement in `RandomizedClippingTest` (rounded to 7 decimals; 2 of its 14
  cases fail with normalization disabled). Deep pass (`FUZZ_ITERS=60 FUZZ_SEEDS=4`): OK.
- Progress suite: both `testIssue02_*` checks pass.
- Speed: +3–9% when normalization applies (Europe 0.584 → 0.604–0.635 s); detection alone
  is 7 ms on Europe, whose 12-decimal data isn't normalized. `tests.php` shows no
  measurable difference.
- PHPStan: no new findings (32, as before).

**Remaining limitations.**

- Full-precision data (≥ 10 decimals) with near-degenerate geometry at the mm scale is
  not normalized automatically (for example, reprojected data). Pass an explicit
  `$precision` in that case.
- Mixed-precision inputs (some coordinates with 7 decimals, others with 15): detection
  sees 15 and doesn't normalize, so the behaviour is the same as before. Pass an
  explicit `$precision`.
- With normalization, features smaller than the data quantum collapse (e.g. a 1 mm
  triangle in 7-decimal data); they aren't representable at that precision anyway.
- The sweep's `TOLERANCE_SQRT` (1e-6) stays as it is; with normalization its value no
  longer affects the rounded-data results. Its comment and the README now describe what
  it really is.

**Sources.**
[Hobby 1999](https://www.nokia.com/bell-labs/publications-and-media/publications/practical-segment-intersection-with-finite-precision-output) ·
[Iterated snap rounding](https://www.cgl.cs.tau.ac.il/projects/iterated-snap-rounding/) ·
[Kettner et al.](https://cs.nyu.edu/~exact/doc/classroom.pdf) ·
[Milenkovic 1988](https://www.bohrium.com/paper-details/verifiable-implementations-of-geometric-algorithms-using-finite-precision-arithmetic/812418101453783041-2508) ·
[JTS OverlayNGRobust](https://locationtech.github.io/jts/javadoc/org/locationtech/jts/operation/overlayng/OverlayNGRobust.html) ·
[Clipper2 robustness](https://angusj.com/clipper2/Docs/Robustness.htm) ·
[polybooljs PR #8](https://gh.ali360.cloudns.ch/velipso/polybooljs/pull/8) ·
[martinez issue #155](https://www.github.com/w8r/martinez/issues/155)

### 3. Fill rule for overlapping parts and duplicated rings is undecided

- [x] Decided: **even-odd** (the current behaviour). Documented in the README ("Regla de
  relleno: par-impar") and fixed by tests.

**Background.** When a polygon's own rings overlap, the library applies the even-odd
rule: the overlap cancels, a duplicated ring cancels, and ring orientation is ignored
(nesting decides what is a hole). It does this consistently in every operation.
polygon-clipping, the source of the E2E fixtures, unions the parts of a MultiPolygon
instead, so 8 single-geometry fixtures differ: `issue-61`, `issue-61-2`, `issue-62`,
`issue-62-2`, `issue-68`, `parallel-lines-with-crossing`,
`split-almost-vertical-segment` and `union-same-shape-multiple-times`. Our output
matches the even-odd reading of the input at 100% of sample points.

**What other libraries do** (measured with the same inputs: overlapping parts, a ring
twice, a ring twice with opposite orientation):

| Library | Behaviour |
|---|---|
| polybooljs (origin of this port), martinez, Clipper `EvenOdd` | cancel in all three cases |
| polygon-clipping | union in all three cases |
| Clipper `NonZero` / `Positive` | union, except opposite orientations, which cancel |
| JTS/GEOS | the input is invalid ("Self-intersection", "Duplicate Rings"); union throws a TopologyException for overlapping parts |

OGC Simple Features says the interiors of a MultiPolygon's polygons may not intersect,
so this input is invalid and there's no single "correct" answer. GeoJSON (RFC 7946)
doesn't define a rule. PostGIS repairs it with `ST_MakeValid`: the default `linework`
method gives a checkerboard of non-overlapping pieces, while `method=structure` and
`ST_UnaryUnion` union the parts.

**Decision.** Keep even-odd: it matches the origin of the library and Clipper's
default, doesn't depend on ring orientation, and doesn't change anything for existing
users. To union overlapping parts (e.g. overlapping coverages), pass one polygon per part
to `unionMany()` / `union()`. The README shows this with an example.

**Detecting it.** `Algorithm::findOverlappingParts($parts)` reports which parts of a
multi-part geometry overlap, and by how much, so callers can catch data whose overlaps
would cancel (e.g. several coverages stored as one MultiPolygon). When nothing overlaps
it costs about one or two operations: it compares the sum of the parts' areas with the
area of all of them together. Only if they differ does it intersect the pairs of parts
whose bounding boxes overlap.
- **Measured:** Europe, 296 valid parts: 0.26 s. 8 heavily overlapping radar coverages:
  22 pairs found in ~1.9 s.
- **Tests:** `tests/FindOverlappingPartsTest.php`. It covers touching parts, an island
  inside a hole, containment without boundary crossings, duplicated parts and the
  tolerance. Its radar case checks the reported pairs against independent point
  sampling inside each pair's bounding-box intersection; sampling the whole area missed a
  real 15 km² overlap.

**Verification.** `tests/FillRuleTest.php` (default suite) checks overlapping parts,
duplicated rings (also reversed), three overlapping parts (inside again), holes by
nesting with either orientation, a self-intersecting pentagram (centre outside) and the
`unionMany()` way of unioning parts. Each case goes through 7 paths: `union`, `intersect`
and `difference` with the operand on either side, `xor` and `unionMany([P])`. The 8
fixtures stay in `KNOWN_DEVIATIONS` with that reason: their expected outputs follow
polygon-clipping's union rule.

### 4. E2E comparison uses the library itself (false passes)

- [x] Fixed on this branch.

**Severity:** Medium. It hid bugs.

**Problems found** (three, not one):

1. `PolygonClippingE2ETest::comparePolygons()` decided whether two results were equal
   with `xor(got, expected)` **computed by the library under test**, so a bug in `xor`
   hid bugs in every operation. Before item 1 was fixed, `very-small-polygon::union`
   passed although the library returned `[]`.
2. The "exact" comparison before it, `compareCoordinates()`, accepted differences of
   **0.1 per coordinate** (`almostEqual`), which is 11 km in lon/lat. The expected
   output was also loaded through `GJTools`, which is part of the library (the F4 bug
   affected it).
3. The continent checks in `tests.php` only compared the **number of vertices**
   (`numPoints == 1340`). Also, `$fail` was reset after them, so a continent FAIL never
   changed the exit code or CI.

**Fix.**

- `tests/Support/RegionComparator.php`: an independent comparison. Every vertex of each
  region lies within δ of the other's boundary (both ways; finds missing or extra
  pieces however small or far, lost holes, moved vertices). Same even-odd interior at
  2,000 deterministic sample points away from the boundaries (finds swapped insides).
  δ = 1e-10 × coordinate magnitude, instead of 0.1. Ring order, start vertex,
  orientation and extra collinear vertices don't matter. Edge lookups use a grid index
  (`tests/Support/BoundaryIndex.php`).
- The E2E harness reads the expected GeoJSON directly (no `GJTools`) and compares it
  with the library's raw output. `compareCoordinates()` and `almostEqual()` were
  removed.
- `tests.php` continents: checked with the point oracle, plus an exact boundary check
  for xor (`RegionComparator::xorBoundariesConsistent`: the boundary of A xor B is the
  union of both boundaries). `$fail` is initialized before them. The vertex count is
  now only printed.
- `GeometryOracle::countWrong()` only measures edge distances for points that
  disagree, which makes the oracle cheap on polygons with thousands of vertices.

**Verification done.**

- All 116 E2E cases still pass with the strict comparison (11 incomplete, as before),
  so the weak comparison wasn't hiding further failures.
- With the `Point.php` from before item 1, `very-small-polygon::union` now **fails**
  ("region is empty"), where it used to pass.
- Injected errors in the library output:

  | Injected error | Old harness | New harness |
  |---|---|---|
  | One vertex moved 1e-7 | 8 of 105 caught | 88 of 105 |
  | Tiny extra piece far away | 31 of 105 caught | 98 of 105 |

  The remaining cases have empty results, so there's nothing to inject into.
- A missing ring (an island) in the continent xor: `tests.php` now FAILs for both
  Australia and Europe and exits with 1. The point oracle alone missed it.
- `RegionComparatorTest`: 8 tests of the comparator itself.
- Cost: `tests.php` 0.65 s → 1.3 s, because of the continent checks.

### 5. `Polygon::create()` leaves `isInverted` uninitialized

- [x] Fixed on this branch.

**Problem.** `Polygon::$isInverted` was a typed property without a default, and only
`fillFromArray()` set it. Using an unfilled `Polygon::create()` as an operand threw
`Error: Typed property ...::$isInverted must not be accessed before initialization`.
Since item 11 the public operations hid it, because normalization rebuilds the operands,
but the low-level API (`Algorithm::segments(Polygon::create())`) still failed.

**Fix.** `public bool $isInverted = false;`. `InputNormalizer` no longer needs its
`?? false` fallback, which PHPStan would now flag as unnecessary.

**Verify.** `tests/PolygonTest.php`: the default value, the low-level API, and an
unfilled polygon as an empty operand of `union` and `intersect`. The first two fail with
the old code.

### 6. `*Many()` with a single polygon return the raw input

- [x] Fixed on this branch.

**Problem.** `unionMany`, `intersectMany`, `xorMany` and `differenceMany` returned the
input polygon unchanged when given one polygon: neither cleaned (self-intersections and
overlapping rings unresolved) nor normalized. With two or more polygons the result is
cleaned, so `unionMany([$p])` and `unionMany([$p, $empty])` could differ.

**Fix.** With one polygon they return `union(P, empty, $precision)`, the same cleaned and
normalized result as any other operation. P ∪ ∅ = P ∩ P = P xor ∅ = P − ∅, so this
holds for all four.

**Behaviour change.** Before, the call returned the same object at no cost; now it
returns a new, cleaned copy and runs one operation. Code that relied on getting the same
instance back has to change.

**Verify.** `tests/PolygonTest.php`: for each `*Many([P])` with two overlapping squares,
the result is a new object, equals `union(P, empty)`, no longer contains the cancelled
overlap, and honours an explicit `$precision`. Those tests fail with the old code. The
radar stress scenario "8 radars, seed 2, 7 decimals", whose combinations method calls
`intersectMany` with single radars, stays exact.

### 7. GJTools rejects the whole input when one ring is degenerate

- [ ] Open. Decision needed.

**Problem.** `GJTools::geojsonToArray()` throws `InvalidArgumentException` when
any ring has fewer than 3 distinct points after cleaning (code 101 from
`closeRing()`, line 240, or "Anillo degenerado" at line 201). One bad hole makes
the whole GeoJSON unreadable. `GJToolsTest::testDegenerateRingsAndInvalidCoords`
asserts this exception, but its own comment says the degenerate hole "should be
ignored".

**Proposed fix.** Decide the contract. Either skip degenerate rings (optionally
reporting them), and drop a polygon whose exterior ring is degenerate, or keep
throwing and fix the test comment. Skipping is friendlier for real data, which
often contains collapsed slivers.

**Verify.** Update `testDegenerateRingsAndInvalidCoords` to the chosen contract.

### 8. `pointKey()` overflows, and projected coordinates are not supported

- [ ] Documented limitation. Fix plan tested, not applied (not needed for lon/lat).

**Severity:** None for lon/lat (the library's intended use). High for projected data
(UTM, Web Mercator).

**Problem.** The length tolerance `TOLERANCE = 1e-12` is absolute. With coordinates in
metres at 4.5e6 (UTM), a double only distinguishes steps of ~9e-10 m, so comparing with
1e-12 is effectively exact. Points that should coincide stay 1 ulp apart and the sweep
contradicts itself: the same mechanism as item 1, caused by coordinate magnitude instead
of feature size. Separately, `Algorithm::pointKey()` computes `(int)round(x * 1e12)`,
which overflows int64 for |x| > 9.2e6 (deprecated in PHP 8.5). With lon/lat neither can
happen: |x| ≤ 180, and 180 × 1e12 is far below the int64 limit.

**Measured** (branch with items 1, 2, 4 fixed; 240 operations per row):

| Data | Failures now | With the plan below |
|---|---|---|
| UTM north (~4.5e6 m), 1 km parcels | 27 | 0 |
| UTM north, rounded to cm (2 decimals) | 11 | 0 (6 without step 3) |
| UTM south (~9.5e6 m) | 28 | 0 |
| Web Mercator (~2e7 m) | 34 | 0 |
| Tiles and single polygons in UTM | 0 | 0 |

**Fix plan** (tested in a scratch copy, not applied):

1. Arithmetic tolerance floor, set when each public operation starts:
   `max(1e-12, 16 · PHP_FLOAT_EPSILON · max|coord|)`. It's used in the length
   comparisons of `Point` and in `pointKey()`. For lon/lat it stays exactly 1e-12; at
   4.5e6 m it is 1.6e-8 m. This doesn't depend on the data's decimals.
2. `pointKey()` without the int cast: quantize with the effective tolerance and format
   with `sprintf('%.0f')`.
3. Extend precision detection to projected data: |coord| > 1e4 with 1–4 decimals.

Cost: +3–5% (Europe xor). Risk: the tolerance becomes per-operation state (it must be
restored after each operation; the low-level API would keep using 1e-12).

**Workaround (documented in the README, "Coordinate systems").**
1. Subtract a round origin near the data.
2. Divide by 2^17 (131072), so coordinates look like degrees.
3. Operate, and transform back.

Both steps are exact in floating point (Sterbenz; power-of-two scaling), so input vertices
come back bit-for-bit. For rounded data, pass the data's resolution in local units as
`$precision`. Measured (240 operations each):

| Data | Metres as they are | Local origin only | Origin + km | Origin + 2^17 | Origin + 2^17 + precision |
|---|---|---|---|---|---|
| UTM north, 1 km parcels | 27 | 29 | 0 | 0 | 0 |
| UTM north, rounded to cm | 11 | 9 | 6 | 6 | 0 |
| UTM south | 28 | 32 | 1 | 0 | 0 |
| Web Mercator | 30 | 28 | 15 | 0 | 0 |

A local origin alone doesn't help (local metres are still beyond what 1e-12 absorbs).
Kilometres don't help with Web Mercator (the data's own rounding, ~4e-9 m, is still above
1e-12 km). `ReadmeExamplesTest` runs the README snippet on UTM grids rounded to cm and
checks that it's right where the metres-as-they-are union is wrong. Reprojecting to
lon/lat is the other good option. The `testIssue08_*` progress checks stay red on
purpose: they measure direct support, which needs the fix plan above.

### 9. Remaining PHPStan findings

- [x] Fixed on this branch: 0 findings at the configured level (5), and the CI step is
  now blocking, so any new finding fails the build.

**The 32 findings, analysed:**

| Findings | What they were | Bug? | Fix |
|---|---|---|---|
| 5: conditions "always true/false" in `segmentChainer` | PHPStan believed every chain always has 2 points, because chains grow through references (`$chain = &$chains[$i]`, `array_unshift`, by-ref helpers) that it doesn't follow. Instrumented: those branches run thousands of times (`count >= 3`: 11,675; `reverseFirst` true: 933). | No | `@var array<int, list<Point>> $chains`: it documents the real type, it doesn't suppress anything. |
| 17: public API "unused" | `union`, `intersect`, `*Many`, `segments`/`combine`/`polygon`/`select*`, `geojsonToArray`, `getArrayClosed`... used only by client code and tests, which aren't analysed. | No | `@api` per method (the detector's mechanism; not per class, so real dead code stays visible). |
| 2: dead code | The `CombinedPolySegments` class (used nowhere) and the constant `Algorithm::DEBUG`. | No | Removed. |
| 5: redundant `is_array()` in `GJTools` | Checking a parameter already typed `array`. | No | Removed. |
| 2: wrong docblocks in `GJTools` | `geojsonToArray` accepts any type; `buildGeometryFromCoordinates` also accepts arrays. | No | Docblocks fixed. |
| 1: `Point::__repr` unused | Public debug helper, covered by a test. | No | `@api`. |

**Two real bugs found along the way:**

1. **The README's low-level API example didn't work.** It called
   `selectUnion($combined)` with one argument instead of three
   (`$combined, $inv1, $inv2`): `ArgumentCountError`. It was wrong in three places (the
   flow diagram, the "API de bajo nivel" section, now "Low-level API", and example 5). Called correctly, the
   API gives the same results as the high-level operations. The README is fixed, and
   `tests/ReadmeExamplesTest.php` now **runs those README code blocks** and compares
   them with `union` and `intersect`, so the docs can't silently rot again. It fails
   with the old README.
2. **`GJTools::geojsonToArray()` with NaN/INF in an array or object input threw
   `TypeError`** ("json_decode(): Argument #1 must be of type string, false given"),
   because it converted the input with `json_decode(json_encode(...))` and
   `json_encode` fails on non-finite values. It now converts recursively without JSON,
   and non-finite coordinates are skipped like any other invalid coordinate (a ring
   left with fewer than 3 points is rejected as degenerate). `ringKey()` uses
   `JSON_THROW_ON_ERROR`. New `GJToolsTest` cases fail with the old code.

**Level 8 (not configured).** About 130 further findings, nearly all "property may be
`null`" in `Intersecter`, `EventList` and `StatusList`. `Node` and `Segment` declare
their properties nullable because the lists' sentinel nodes are created empty;
real nodes always have them (of 3,759 segments reaching `boundaryOnly` across all
suites, none had a null `myFill`). The only real ones were the two `GJTools` cases
above. Cleaning level 8 would need a redesign of those types (non-null sentinel
objects); not worth it now. The configured level stays at 5.

### 10. Repository and CI hygiene

- [x] Fixed on this branch.

- [x] **`.gitignore`** with `vendor/` and `.phpunit.result.cache`, committed
  (`822013f`).
- [x] **Broken README link** to `IMPROVEMENTS.md`: now points to this file
  (`80a1595`).
- [x] **The README's "Mejoras sugeridas" table was outdated.** It listed eight improvements
  that are now all done. It's replaced by an English "Suggested improvements" section
  that points to this file and lists only what's still open (#7, #8, #12). The
  `__splitRegionAtDuplicates` recursion it also listed was measured and fixed in item 13.
- [x] **PHPStan in CI**: added as a **non-blocking** step (`continue-on-error: true`)
  that reports its findings as GitHub annotations. When
  [9](#9-remaining-phpstan-findings) is fixed, remove `continue-on-error` so new
  findings fail the build.
- [x] **CI Composer cache key**: `composer.lock` is now committed, so
  `hashFiles('**/composer.lock')` matches. CI also gets reproducible dependency
  versions (PHPUnit 10.5.67, PHPStan 2.3.7, dead-code-detector 0.14.1). Refresh
  the lock with `composer update`.
- [x] **Required PHP extensions** (`dom`, `mbstring`, `xmlwriter`) are documented
  in the README's Testing section.
- [x] **README documented methods that don't exist** (`Algorithm::intersection`,
  `Algorithm::differenceRev`) and described `TOLERANCE`/`TOLERANCE_SQRT` wrongly
  ("≈ 1 mm", "for squared values"). Fixed together with item 2; the API section now
  lists the real methods, including the `*Many` ones.

### 11. Chained results whose vertices differ in a few ulps

- [x] Fixed on this branch.

**Severity:** High. It affects the library's main use case: chained operations such as
radar coverage layers.

**How it was found.** The stress suite (`tests/stress`, radar coverage with 8 radars)
found one scenario out of 32 (8 radars, seed 2, inputs rounded to 7 decimals). There,
the incremental method assigned ~3 km² that don't exist, and the layers didn't add up
to the box. The point oracle didn't see it; the exact checks did. It also failed on
`main`.

**Minimal case** (reduced from that scenario): the union of a triangle and a
quadrilateral **returned an empty result**.

- Two vertices that should be the same point differ by 2.8e-14° (~4 ulps).
- A vertex lies 7.7e-15° from the other polygon's edge.

This is what chained operations produce: the same edge or vertex computed in two
different operations. It's machine rounding, not data precision. polybooljs (the
origin of this port), polygon-clipping, martinez and Clipper all handle the case
correctly, so this was a regression introduced during the port.

**Cause.** The predicates (tolerance 1e-12) say the two vertices are the same point and
that the vertex is on the edge, but the coordinates are still different. The sweep uses
both and contradicts itself.

**Fix.** Every public operation now normalizes its inputs (`InputNormalizer`) with at
least the arithmetic tolerance, `max(TOLERANCE, data precision)`. Points the predicates
consider equal become identical, and an edge passing within `TOLERANCE` of a vertex is
split at it. This doesn't depend on the data's decimals. `precision: 0.0` disables all
normalization.

**Verification done.**

- The minimal case is now correct (`RadarCoverageTest`; it fails with the old code).
- All 48 radar scenarios run so far are exact: 32 of 8 radars (16 on `main` and 16 on
  this branch, before the fix) plus 16 with the fix. That includes the failing one,
  whose partition error is now 2.1e-15.
- Full stress suite run locally with the fix: **32 of 32 scenarios pass**.
  - 16 scenarios of 8 radars: 361–626 rings and ~13,000 vertices per scenario.
  - 16 scenarios of 9 radars: 451–701 rings and 14,500–15,600 vertices; the long-range
    ones have areas covered by all 9 radars.
  - Runtime: 23 min in 4 parallel shards (60–175 s per scenario).
  - With the old `Algorithm.php`, the stress scenario "8 radars, seed 2, 7 decimals"
    fails (layer 4 differs between the two methods; partition error 4.3e-6).
- `tests.php` and PHPUnit pass. Cost: +2–6% (radar scenario 45.5 → 46.5 s; Europe xor
  0.516 → 0.545 s).

**Limitation.** It only acts on the inputs of each operation. A near-degenerate
configuration created inside a sweep (from crossings computed during that same
operation) could still fail; none has appeared in the tests. The long-term solution is
item 12.

### 12. Robust core (snap rounding)

- [ ] Open, long term.

**Problem.** The sweep decides with epsilon tolerances in its predicates. With
near-degenerate input this can lead to contradictory decisions (items 2 and 11). The
input normalization avoids those configurations instead of making the sweep robust to
them.

**Reference.** Clipper (integer coordinates, crossings rounded to the grid) and JTS
(snapping noder with snap-rounding fallback) gave 0 errors on every case tested,
without knowing anything about the data. The literature remedy is snap rounding
(Greene; Hobby 1999; Halperin & Packer's iterated snap rounding).

**Proposal.** Round computed crossings consistently to a grid at the arithmetic
precision (hot pixels), instead of deciding with tolerances. That would make the
data-precision heuristic of item 2 unnecessary. It's a large change to the crossing
computation and splitting, and should be done with the stress suite as its safety net.

### 13. Splitting self-touching result rings was quadratic

- [x] Fixed for 3.0.1.

**Severity:** Medium (performance). Results were correct, but operations producing
large rings were slow.

**Problem.** `Algorithm::polygon()` runs `splitSelfTouchingRegions()` on **every ring of
every result**, to split rings that touch themselves (a repeated vertex, e.g. a figure 8)
into simple cycles. `__splitRegionAtDuplicates()` compared every pair of vertices to find
a repeat: n²/2 comparisons per ring, even when there was no repeat (the normal case).
After each split it scanned each piece again.

**Measured** (time inside the split / total):

| Workload | Before | After |
|---|---|---|
| Europe xor (rings of ≤ 168 vertices) | 0.013 s / 0.58 s (2%) | 0.002 s / 0.60 s |
| 8 radars, incremental layers (rings up to 1,618 vertices) | **2.46 s** / 13.5 s (18%) | 0.02 s / 12.2 s |
| 8 radars, layers by combinations | 1.1 s / 50.5 s (2%) | 0.01 s / 51.6 s |
| Ring of 2,000 vertices ∪ small square | 0.13 s / 0.22 s (56%) | — / 0.11 s |
| Ring of 10,000 vertices ∪ small square | **3.17 s** / 3.83 s (83%) | — / **0.64 s** (6×) |

**Fix.** A single pass with a stack and a hash of the points on it, keyed by
`pointKey()`, the same key the ring chainer uses to join segments. When a point repeats,
the vertices since its first occurrence close a cycle, which is emitted and popped; the
repeated point stays as the junction. O(n) per ring.

**Verification done.**
- **Self-touching rings** (figure 8, three petals, two contact points, a nested petal,
  first vertex repeated): the same number of cycles and the same region as the old
  version, all cycles simple.
- **Old vs new output, region by region:** identical for the Europe xor (1,443 rings) and
  for all 9 coverage layers of an 8-radar scenario.
- **Suites:** `tests.php`, PHPUnit, a deep randomized pass and the 8-radar stress scenario
  all pass.
- **New tests:** `tests/SelfTouchingRingsTest.php` covers the cases above and two
  performance guards. Splitting an 8,000-vertex ring must take < 0.5 s (old: 2.1 s; new:
  milliseconds). An operation on a 4× larger ring must take < 8× longer (old: 11.2×;
  new: ~5.2×); the ratio doesn't depend on the machine's speed. Both fail with the old
  version.

**Residual risk.** The old version compared points with the `__eq()` tolerance; the new
one uses the quantized `pointKey()`. Two points closer than 1e-12 that fell on opposite
sides of a rounding step would get different keys. Since item 11, the public operations
make such points identical before operating, and repeated vertices in a ring come from
the chainer joining segments by that same key. Only the low-level API (no normalization)
could notice the difference, in an edge case.

---

## Known limitations (accepted)

- **Slivers narrower than `TOLERANCE` (1e-12) are dropped as degenerate.**
  Fixtures `nearly-vertical-segment`, `thin-vertical-triangle` and
  `thin-vertical-triangle-2` (widths ≈1e-15, below float precision at those
  coordinates) are expected to differ from polygon-clipping. They are listed in
  `KNOWN_DEVIATIONS`. This is consistent with the rest of the library and is not
  worth fixing.
- **Features smaller than about 1e-9° (0.1 mm)** will still be unreliable after
  issue 1's fix, because they are close to the 1e-12 length tolerance. That size
  has no physical meaning for lon/lat data.
