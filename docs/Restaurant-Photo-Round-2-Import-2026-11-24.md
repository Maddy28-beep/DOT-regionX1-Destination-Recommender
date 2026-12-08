# Three restaurant photos applied locally — 24 November 2026

Added one reviewed real photograph each to BigFat Tummy's Steak and Seafood Restaurant (Tagum), Sabor Elas Cafe (Mawab), and Zorbox Cafe (Cateel). No existing restaurant fields or photo records were edited. Original photograph bytes, source credits, dates and branch descriptions are preserved. No listing, approval or planner code changed for this import. Nothing was committed or deployed.

Manifest and source assets: `database/data/listing-photos/restaurants-missing-round2-2026-11-24/`. The permission record describes the user's local testing decision, not an owner-granted publication licence.

Applied with the existing `restaurants:apply-photos` command and `--directory=database/data/listing-photos/restaurants-missing-round2-2026-11-24 --apply`. Dry run found three eligible listings. Apply added three photo rows; repeat apply added zero. Existing real photos and duplicate image hashes are skipped by the importer.

Validation:

- Existing data audit: 17,937 non-volatile rows unchanged, three photo rows added (restaurant IDs 7, 35, 44). Sessions, cache/queue tables and search telemetry excluded.
- All 425 earlier real photo files retain their original SHA-256 hashes.
- All three detail routes returned HTTP 200, showed the new photo path and credit, and each target had exactly one real approved photo.
- Desktop listing inspected at 1366 CSS px. Zorbox and Sabor detail pages inspected at 390 CSS px: images loaded, credits wrapped, no horizontal document overflow. Temporary viewport override reset.
- Photo import, photo credit, verified photo and planner checks: 70 tests, 341 assertions passed; PHPUnit reported two deprecations.
- 21 public restaurants remain without a real photo.

Evidence: `storage/app/restaurant-photos-round2-2026-11-24/applied-checks.json`, `applied-desktop.jpg`, `applied-mobile.jpg`; data comparison: `storage/app/restaurant-photo-round2-verification-2026-11-24.json`.
