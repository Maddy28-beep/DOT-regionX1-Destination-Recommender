# Region XI destination additions (12 December 2026)

`destinations.json` holds 93 places (65 new places, plus 28 real records added alongside existing `[SAMPLE]` placeholders, which were left unchanged at the owner's request) that were added to the local database on 12 December 2026. Each one comes from public sources: LGU and DOT tourism pages, PIA, news articles, Wikipedia, PhilAtlas and travel guides. The sources are listed in each entry.

- **No DOT accreditation record.** On 12 December 2026 the owner chose to show these places publicly, so `is_accredited` was set to `true`. This flag only controls whether a listing is shown.
  - None of these places has a DOT accreditation record. The site therefore shows them with the gray "i" mark and the label **"Not Yet Verified"**, never with the DOT medal. Mark one as accredited only after DOT confirms it.
  - Every entry has `itinerary_role = excluded`, so the trip planner does not schedule it.
- **Fees and hours were not invented.** Where a source reported a fee or opening hours, the description says "Reported ..." and asks visitors to confirm. The structured fee and hours columns were left empty.
- **Coordinates come from OpenStreetMap.**
  - `coordinate_kind = mapped_place`: the place itself was found on the map.
  - `coordinate_kind = approximate_area`: only the barangay or town centre was found.
  - Credit: © OpenStreetMap contributors (ODbL).
- **Held back:** `held-back.json` lists the 8 places that were not added, with the reason for each: 4 are already listed under another name, 3 have no coordinates, and 1 is a tour, not a place.
- **Photos:** 26 open-licence Wikimedia Commons pictures for 11 of these places. They are in `database/data/listing-photos/commons-2026-12` and are imported with `php artisan db:seed --class=CommonsDecemberPhotoSeeder`.

To import locally (dry run first; `--apply` works only on local SQLite and backs up the database before changing it):

    php tools/import-region11-additions-local.php
    php tools/import-region11-additions-local.php --apply
