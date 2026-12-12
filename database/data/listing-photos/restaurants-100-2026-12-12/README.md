# 100 Davao City restaurant additions — 12 December 2026

Added **100 new restaurant branches with 100 unique real photographs and sourced coordinates** to the local SQLite catalogue. The restaurant total changed from **111 to 211**. All pre-existing restaurant records were preserved and the importer saved a database backup before writing.

## What was verified

- Identity and branch address against the Davao City Tourism Office directory, with the operator's own menu/site for ECHOstore.
- Coordinates from the city directory's linked named map location, or an OSM restaurant point cross-checked with the published street/barangay. These are published map references, not surveyed entrance locations.
- Every selected photograph was visually reviewed. Logos, placeholders, menu-board graphics, unresolved branch/photo mismatches and duplicate images were held out.
- Existing restaurant/accommodation/destination/souvenir identities and nearby same-brand branches were checked before import. Each branch has its own location; distinct chain branches are counted separately.
- Selected record count, photo hashes, public image availability and stored dietary states are audited separately from research candidates.

## Food restrictions and allergy accommodation

- **ECHOstore Davao:** the operator's Davao menu explicitly labels Vegan Sisig and lists a Vegetarian Burger. This adds one confirmed vegan-options record and one confirmed vegetarian-options record.
- All other unverified dietary attributes remain **Not confirmed**. A plant-based menu heading, cuisine guess, restaurant name or owner declaration was not converted into a verified halal certificate or strict vegan/allergy claim.
- **All 800 specific allergy-accommodation attributes remain Not confirmed**: peanut, tree nuts, shellfish, fish, milk, egg, soy and sesame for each of the 100 restaurants.
- No current branch-scoped halal certificate with sufficient validity information was verified for this batch; halal-certified remains Not confirmed for all 100.
- Foreign-country chain allergen documents and individual customer reviews were not used as proof that a Davao kitchen can accommodate an allergy.
- Missing published hours, prices and cuisine information were left unconfirmed. The import does not claim availability, allergy safety or that every venue is currently open.

Primary dietary evidence: https://www.echostoredavao.com/online-ordering
Additional reviewed primary pages: https://www.armynavy.com.ph/nutrition-facts and https://www.mandarinteagarden.com.ph/locations

## Files and repeatable checks

- `manifest.json`: 100 entries with identity, coordinate references, exact photo source, SHA-256, local photo provenance and dietary-review notes.
- `verified-restaurants.csv`: all 100 imported places with coordinates, source links and all 15 food/allergy states.
- `tools/import-restaurants-100-local.php`: dry run by default; local workspace SQLite only; `--apply` backs up and imports. Repeat dry runs skip all 100 existing entries.
- `tools/audit-restaurants-100-local.py`: data/photo/status audit and CSV export.
- `tools/check-restaurants-100-ui.cjs`: desktop/phone checks against the local real-data preview.
- `storage/app/restaurants-100-import-2026-12-12.json`: created IDs, photo IDs, backup path and preservation audit.
- Research, excluded candidates, source-page snapshots, menu evidence and browser results: `outputs/restaurant-100-2026-12-12/`.

## Local preview and unchanged behavior

The existing `.env` enables demonstration mode. It was preserved. The verification preview at **http://127.0.0.1:8001/restaurants** runs with demonstration mode off, so simulated dietary labels are not presented as verified evidence. Its environment override is limited to that server process.

No planner, recommendation, scheduling, search, routing, private-link or sharing code was edited. DOT accreditation provenance was not created. The legacy `is_accredited` publication flag follows existing import conventions; the public accreditation state remains unconfirmed.

All photos retain source/credit metadata. Photo reuse permission is recorded as local team testing; a public redistribution licence was not asserted. Existing real photographs were not overwritten. No commit, push or deployment was performed.

## Completed verification

- **Complete:** 100 new restaurant branches imported; 211 total catalogue restaurants after import.
- **Data integrity:** 100 distinct new restaurant IDs; 100 coordinate pairs; one real photo per entry; 100 unique SHA-256 hashes; 1,500 dietary/allergy rows.
- **Desktop:** all 100 detail pages passed at 1366 px.
- **Mobile:** all 100 detail pages passed at 390 px.
- **Photos:** all 100 public photo URLs returned images successfully.
- **Food eligibility:** 1,500 single-requirement assessments through the existing RestaurantFoodEligibility service passed in real-data mode. Only ECHOstore's vegan and vegetarian options matched; unknown restrictions and all specific allergies did not match.
- **Idempotence:** repeat dry run found zero new entries and skipped all 100 imported records.
- **Preservation:** all 111 previous restaurant records unchanged; no tracked application code edits; existing real photos retained.

The batch includes cafés and distinct local/regional/national chain branches; the count is branches, not 100 distinct brands. Published map coordinates may be property/location references rather than surveyed entrances. Operating hours and dietary/allergy support remain unconfirmed where the reviewed sources did not establish them.
