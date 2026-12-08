# Davao destination batch — 29 November 2026

42 researched destinations with one distinct, real source photograph each. This batch is for local testing only. Photo sources, original image URLs, credits, hashes, coordinate precision and research notes are in `database/data/listing-photos/davao-42-2026-11-29/manifest.json`.

Run `php artisan destinations:import-davao-research` to preview; add `--apply` to import locally. The command refuses production, validates the whole batch before changing records, checks names and aliases across destinations, accommodation and restaurants, and preserves existing destination fields and real photos on a repeated import.

No accreditation record is created. The existing public-eligibility flag is enabled so the standard unconfirmed-information i icon appears, without a DOT accreditation badge. Unknown fees, visit duration and operating hours remain null. Only source-supported amenities are added.

Coordinates are published or previously researched site references, not surveyed entrances. In particular, Mount Malambo uses a mountain reference; Babu Santa uses a photographer's beach reference; estate, campus and forest points are approximate. These new records use the existing `excluded` itinerary role until operational details and access have been confirmed, preserving automatic itinerary selection. No scheduler, search, sharing or routing code changes are included.

The Catalunan Grande memorial photograph comes from report 373 of the Philippines War Memorial Preservation Association and explicitly identifies Katalunan Grande, Davao City (photographed 7 May 2007). The similarly named Calinan listing was rejected. Mount Malambo's photograph is Figure 1C of Mendez et al. (2022), documenting the Datu Salumay mountain, rather than the different Bukidnon mountain. Older resort photographs show the place at the source date and do not establish current facility availability.

Ordinary public-source photographs retain `team_testing_decision` permission metadata; this does not establish publication rights. Preserve source credits and review permissions separately before publishing this batch.

## Local validation

- Imported 42 destinations and 42 photos; destination count changed from 238 to 280.
- Compared pre-existing destination, photo, tag, accommodation, restaurant and accreditation rows against the SQLite backup: none changed.
- Repeated dry run: zero destinations and zero photos to add.
- Four focused import tests passed (530 assertions), including alias preservation, cross-catalogue duplicate rejection, repeat safety and production refusal.
- Browser checks passed at 1366 px and 390 px: catalogue card and memorial detail displayed without horizontal overflow; the card showed the unconfirmed i icon. All 42 photo URLs returned an image successfully.
- Existing detail-template defaults remain unchanged; null research fields are not evidence of published opening hours or visit duration.
