# Changelog

All notable changes to this library are documented here. Versions are git tags, which
Packagist reads; `composer.json` has no version field. Detailed analysis of each issue is
in [`ISSUES.md`](./ISSUES.md).

## [Unreleased]

### Documentation

- The README is now entirely in English (it was mostly in Spanish). Section headings
  changed accordingly; `tests/ReadmeExamplesTest.php` follows the new headings.

## [3.1] - 2026-12-15

### Added

- **`Algorithm::normalizeInputs(array $polygons, ?float $precision = null): array` is
  now public** (it was `private`). It is the normalization every public operation runs
  first, so callers of the low-level API (`segments()`, `combine()`, `select*()`,
  `polygon()`) can apply exactly the same rule instead of rebuilding it from
  `InputNormalizer`. Same signature and behaviour; the `$precision` default (`null`,
  detect) is now explicit.

### Documentation

- `docs/agents.md`: guide for AI coding agents using the library (coordinates,
  normalization, fill rule, reading results, testing), linked from the README.
- README: the `Algorithm` table marks `segmentChainer()` and
  `splitSelfTouchingRegions()` as private; from outside they only run through
  `polygon()`.

## [3.0.2] - 2026-12-07

### Added

- **Three helpers are now public** (they were `private`), so callers can reuse them
  instead of copying them:
  - `Algorithm::polygonBounds(Polygon): ?array`: bounding box `[minX, minY, maxX, maxY]`
    of a polygon's rings, or `null` if it has none.
  - `Algorithm::boundsOverlap(?array, ?array): bool`: whether two such bounding boxes
    overlap (touching counts; `null` never overlaps).
  - `GJTools::signedArea(array $ring): float`: signed area of a closed ring (shoelace),
    positive if counter-clockwise, `0.0` if degenerate.

  No behaviour changes.

## [3.0.1] - 2026-11-29

### Performance

- **Splitting self-touching result rings is now linear in the ring size.** It used to be
  quadratic and runs on every ring of every result. Operations producing large rings are
  much faster: a union producing a 10,000-vertex ring went from 3.8 s to 0.6 s, and
  incremental radar-coverage layering is ~10% faster. Results are unchanged, checked
  region by region (ISSUES.md #13).

### Tests

- `tests/SelfTouchingRingsTest.php`: splitting of self-touching rings, plus two
  performance guards (absolute time and scaling ratio) that fail with the quadratic
  version.

## [3.0] - 2026-11-29

A robustness release. Several geometric bugs that produced wrong results (lost or
invented regions, empty results) are fixed, and the library is now protected by
randomized, independent and stress tests. It is a major version because some behaviour
changes; see **Breaking changes**.

### Breaking changes

- **Inputs are normalized before every operation** (`union`, `intersect`, `difference`,
  `xoring` and the `*Many` functions):
  - Points the library considers equal (within `TOLERANCE`, 1e-12) become identical, and
    an edge passing within `TOLERANCE` of a vertex is split at it (ISSUES.md #11).
  - When all coordinates have 5–9 decimals (rounded data, e.g. 7-decimal GeoJSON), the
    data's resolution is also used as the tolerance (ISSUES.md #2). Vertices may then
    move by up to one unit of their last decimal.
  - Pass `precision: 0.0` to get the previous behaviour.
- **Length-type tolerances in `Point` predicates** (`collinear`, `pointAboveOrOnLine`,
  `between`, the parallel test in `linesIntersect`). Results for features smaller than
  ~10 m in lon/lat change; they are now correct (ISSUES.md #1).
- **`unionMany` / `intersectMany` / `xorMany` / `differenceMany` with a single polygon**
  return a new, cleaned copy (the same as `union(P, empty)`), not the input object
  (ISSUES.md #6).
- **Removed** the unused `CombinedPolySegments` class and the `Algorithm::DEBUG`
  constant.
- **`GJTools::geojsonToArray()`**:
  - Non-finite coordinates (NaN, INF) are skipped like any other invalid coordinate,
    instead of throwing a `TypeError`.
  - Collinear-point removal now removes the middle point; it used to remove the real
    corner before it (ISSUES.md F4). Rings loaded through `GJTools` can therefore have
    different vertices than before.
- **Documentation only:** the README documented `Algorithm::intersection()` and
  `Algorithm::differenceRev()`, which never existed.

### Added

- **`?float $precision` parameter** on all public boolean operations: `null` (default)
  detects the data's resolution, `> 0` sets it explicitly, `0.0` disables normalization.
  New `InputNormalizer` class.
- **`Algorithm::findOverlappingParts($parts)`** reports which parts of a multi-part
  geometry overlap, and by how much. Overlapping parts cancel under the even-odd fill
  rule. With valid data it costs about one or two operations.
- **README sections** (English): data precision, the even-odd fill rule, validating input,
  coordinate systems (with a tested workaround for projected coordinates), the stress
  suite, and the PHP extensions PHPUnit needs.

### Fixed

- **Lost regions** when the operands' bounding boxes don't overlap and an operand has
  rings sharing an edge (ISSUES.md F1).
- **Wrong results for small lon/lat features**, e.g. two 15 m triangles unioned to an
  empty result (ISSUES.md #1).
- **Wrong results with rounded inputs whose borders were shared** before rounding: a union
  of ~10 km polygons was wrong on a third of its area (ISSUES.md #2).
- **Empty or wrong results in chained operations** (e.g. radar coverage layers) when
  vertices computed in different operations differ by a few ulps (ISSUES.md #11).
- **`GJTools`:** collinear-point removal deleted the wrong vertex (F4); NaN/INF input
  threw a `TypeError`.
- **`Polygon::create()`** without filling couldn't be used as an operand (ISSUES.md #5).
- **PHP 8.4+ deprecation:** implicitly nullable parameters in the `Segment` constructor.
- **README:** the low-level API example called `selectUnion()` with one argument instead
  of three.

### Tests and tooling

- **Randomized property-based tests** (`RandomizedClippingTest`): all four operations are
  checked against an independent point-in-polygon oracle, with seven generators and
  unit, lon/lat, 1 m and 7-decimal placements.
- **Independent result comparison** (`RegionComparator`). The E2E harness no longer uses
  the library's own `xor` or a 0.1 coordinate tolerance to decide whether results are
  equal (ISSUES.md #4). The 15 single-geometry polygon-clipping fixtures now run.
- **Radar-coverage tests:**
  - A small scenario runs in the default suite.
  - A **stress suite** of 32 scenarios (8 and 9 radars, 720-vertex irregular coverages)
    runs on every merge to `main` (`.github/workflows/stress.yml`).
- **`ReadmeExamplesTest`** runs the README code examples as written.
- **Progress suite** for `ISSUES.md` (`--testsuite issues`).
- **CI:**
  - PHP 8.3 and 8.5.
  - PHPStan at level 5 with 0 findings, now **blocking**.
  - Details of PHP deprecations are shown.
  - `composer.lock` committed; `.gitignore` added.

### Known limitations

- **Projected coordinates in metres** (UTM, Web Mercator) are not supported directly. The
  README documents a workaround (local units of 2^17 m), measured at 0 failures
  (ISSUES.md #8).
- **`GJTools`** rejects a whole GeoJSON input when one ring is degenerate; a decision is
  pending (ISSUES.md #7).
- **The core decides with epsilon tolerances.** Making it robust by construction (snap
  rounding) is a long-term item (ISSUES.md #12).

[3.0.2]: https://github.com/ifsnop/martinez-rueda-php/compare/3.0.1...3.0.2
[3.0.1]: https://github.com/ifsnop/martinez-rueda-php/compare/3.0...3.0.1
[3.0]: https://github.com/ifsnop/martinez-rueda-php/compare/2.1.1...3.0
