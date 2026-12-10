# Region XI demonstration expansion

For the capstone defense the catalogue is expanded with **3,600 demonstration destinations (300 for each of the 12 destination types) and
300 demonstration restaurants**, spread across Davao City and the five provinces of Region XI. They exist to show how the recommender and the
itinerary planner behave with a dense catalogue. **Every one of them is fictional** and is treated that way everywhere:

| Safeguard | How |
| --- | --- |
| Invisible to ordinary visitors | `is_demonstration = true`. The Destination and Restaurant models hide such rows from every query unless demonstration mode is on (a DOT demo link, or the admin's own demo switch). Ordinary planner runs, pages, search, map and chatbot never see them. |
| Labelled where they do appear | Every name ends in "[SAMPLE]", every record has a *placeholder* accreditation record (so the existing "Sample Data" badge shows), every description ends "Demonstration record: a fictional place, not a real establishment." |
| No invented evidence | Rating 0 and no reviews (nothing to rank them up), no contact numbers, websites or social links, no DOT verification, no real certification. Dietary answers come from the existing in-memory demonstration overlay (`DemoDietaryDataset`) and are shown as "Demonstration data, not real". |
| Pictures | Three original illustrations per record (11,700), drawn by `tools/region11_demo/illustrate.py` from simple shapes and marked "Illustration - demonstration only". No downloaded, scraped or third-party picture is used. Stored as `Sample image` photos, so the site never presents them as photographs or shows a photo credit. |
| Reversible | `php artisan demo:region11-expansion --rollback --apply --files` removes exactly these records (slug ending `-r11demo`, `is_demonstration`) with their tags, photos, accreditation placeholders, amenities, embeddings and pictures. Real records are never touched. |

Nothing in the recommendation methodology changes: Preference Match and its weights, the Overall Score, cosine similarity on nomic-embed-text
vectors, Apriori, rating/popularity/distance scoring, the destination and restaurant fallback stages, the 5% binary food-restriction weight, the
dietary and allergy gates and restaurant diversity are all untouched. The expansion only adds rows.

## Where the records come from (geography)

| Source | Use | Licence |
| --- | --- | --- |
| geoBoundaries PHL ADM3 / ADM0 (NAMRIA, PSA, OCHA; 2023 snapshot) | the 49 Region XI cities and municipalities with their boundaries and provinces; the national coastline | CC BY 3.0 IGO |
| OpenStreetMap, Geofabrik `philippines-latest.osm.pbf` (9 Dec 2026) | road and trail lines (89,729 in Region XI), barangay and town centres (5,968) | ODbL, (c) OpenStreetMap contributors |

Coordinates are **never random**. Each record is placed on an actual OpenStreetMap road or trail point and then validated:

1. inside the Region XI boundary, inside the city or municipality it names, and in the province it names (point-in-polygon on the official
   boundaries; the two municipalities called San Isidro are kept apart);
2. on land: inside the national coastline polygon (475 shoreline points were rejected);
3. on a road (or, for hiking only, a trail), never on a bridge, ford or tunnel;
4. connected to the Region XI road network: the point belongs to the mainland network or to Samal's own network (Samal is reached by its
   regular ferries, as the existing Samal listings already are); points on small islands without a road link are never used;
5. reachable by road from its area's hub with a realistic detour (road distance / straight line at most 4.0, computed on the road graph);
6. at least 350 m from every other record, new or existing (no duplicate or stacked coordinates);
7. matched to its setting: beaches and surf spots on a road within 700 m of the shoreline; waterfalls, peaks and cool-climate places at least
   6 km inland; town places within 1.5 km of a barangay or town centre; farms and parks away from town centres.

Records are spread over every city and municipality that has suitable points, least-served first (the municipalities that had few or no
listings, such as Baganga, Malita or Talaingod, are filled first). The barangay in an address is the nearest OpenStreetMap barangay centre
within 6 km in the same municipality (there are no barangay boundaries in the source); about 5 records in 100 give only the municipality.
48 of the 49 cities and municipalities hold records. The exception is Sarangani (Davao Occidental): its Balut and Sarangani islands have no
road link to the mainland network, so no record is placed there rather than inventing a land route to an island.

## Content

`tools/region11_demo/catalogue.py` and `kinds.py` hold the vocabulary: for each destination type its sub-kinds (a waterfall, a cave, a
viewpoint...), their names, features, activities, best times and picture scene, plus the hours, prices, durations and the tags and amenities
already used by real records. A record's name, description, best time and picture always come from the same sub-kind. Hours use only the
formats `OpeningHours` reads (daily, split, day-named, "Closed Mondays", "Open 24 hours" for 24-hour eateries only), and every record's hours
are checked for all seven days before loading. Restaurants carry cuisine, price band, cost per person, menu highlights and amenities; their
dietary answers are dealt by the existing overlay (halal and vegan cuisines always get a matching profile).

## Dietary answers of the demonstration restaurants

`DemoDietaryDataset` deals the demonstration restaurants their own profiles, after and separately from the real ones (a test and a hash
check confirm every real restaurant keeps exactly the profile it had). A demonstration restaurant is only dealt profiles its menu allows:
halal cuisines always a halal profile (the first in each area offers halal and vegan together), vegan and vegetarian kitchens the matching
ones, and never a halal or pork-free claim for a lechon house, grill, or a Chinese, Japanese, Korean, 24-hour or international menu.
Result: halal + vegan, halal + vegetarian, vegan + peanut allergy, vegetarian + milk allergy and halal + peanut allergy are each available
in every area; a scan of all 300 descriptions finds no menu that contradicts its dietary claims. The food-restriction score, the dietary
and allergy gates and the restaurant thresholds are unchanged.

## Performance

The catalogue grows from 266 to 3,866 places in demonstration mode, which exposed three costs that grew with it. All three were made
cheaper **without changing any result** (identical neighbourhoods, saved rankings and day-by-day schedules, compared byte for byte against
the previous code):

| Cost | Before | After |
| --- | --- | --- |
| "Far" trips: choosing one neighbourhood compared every place with every other (9.7 million pairs, each memoised) | 170-430 s, 1.9 GB | 2-3 s, 0.2 GB |
| Reading the stored embedding vectors through a model per row | 3.1 s | 1.8 s |
| Saving the full ranking (Table 8) one insert per place | 1.9 s for 3,000 rows | one statement per 500 rows |

The neighbourhood search now puts places in a grid as wide as a 150-minute journey and compares each place only with nearby cells; the
distance limit is found from the travel-time estimate itself (`TravelTimeEstimator::reachKm()`), so it follows any change to it. With
the expansion loaded, every one of the 30 benchmark trips plans in under 8 seconds locally; without demonstration mode nothing changes
for ordinary visitors (the demonstration rows are filtered out by the models).

## Running it

```
python tools/region11_demo/extract_osm.py r11_lgus.json osm_r11.json philippines-latest.osm.pbf
python tools/region11_demo/generate.py <geo dir> <out dir>          # records.json + generation_log.json
python tools/region11_demo/render_all.py records.json <public storage root> images_report.json
python tools/region11_demo/report.py records.json generation_log.json images_report.json report.md

php artisan migrate                                   # adds destinations.is_demonstration
php artisan demo:region11-expansion                   # validate only (read-only)
php artisan demo:region11-expansion --apply           # load (idempotent, matched on slug)
php artisan demo:region11-expansion --import-embeddings
php artisan demo:region11-expansion --rollback --apply --files   # remove everything it added
```

`database/data/region11-demo/records.json` is the manifest (every record with its source setting, route check and validation result);
`embeddings.json.gz` holds the nomic-embed-text vectors of the new places, built locally with the same model and text as the real ones.
The pictures are not in git (130 MB); they are produced by `render_all.py` and copied to `storage/app/public/listings/region11-demo/`.
The loader refuses to write anything if any record fails a check or a picture is missing or duplicated.

The generated distribution and validation tables are in `docs/REGION11_DEMO_EXPANSION_REPORT.md`.

## Limitations

- Every record is fictional. Its location, road access and setting are real and checked; its name, description, hours, prices, menu,
  amenities and dietary answers are invented for the demonstration.
- Barangay names come from OpenStreetMap places tagged as villages or suburbs (normally barangays in the Philippines); they were not
  checked against the official PSGC barangay list, and a few may be sitios or subdivisions.
- Sarangani (Davao Occidental) has no records: its islands have no road link. Beach & Surfing places in Davao del Norte ran out of
  well-spaced coastal road points (20 instead of 45); the 25 left over went to Davao Oriental.
- No accommodations were added. Trips from far-east origins such as Mati still stay in Davao City when no accredited hotel is near,
  exactly as without the expansion (same stops and hotel either way).
- Itineraries made in demonstration sessions are counted in listing insights like any other (as they already were for the food demo).
