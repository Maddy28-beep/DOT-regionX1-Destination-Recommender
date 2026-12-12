# Restaurant opening hours from OpenStreetMap (12 December 2026)

When a trip has a food restriction, the planner only schedules a restaurant whose opening hours are known. On 12 December 2026, 186 of the 202 accredited restaurants had no hours. Because of this, one or two restaurants were given almost every meal.

`hours.json` adds hours for 29 restaurants. The hours come from the `opening_hours` tag of the matching OpenStreetMap place, taken from the HOT export of Philippine points of interest. Credit: © OpenStreetMap contributors (ODbL).

## How a restaurant was matched
- **Name:** the name similarity is at least 0.8, after common words such as "restaurant" and "cafe" are removed.
- **Distance:** when the restaurant has a map pin, it is within 1 km of the OSM place.
- **Chain branches** (Jollibee, McDonald's, Chowking, Mang Inasal and similar) were kept only when they are within 0.15 km.
- **Format:** the OSM hours were rewritten in the app's format, for example `Mon-Sat 9:30 AM-8:00 PM; Closed on Sun`.
  - The app's parser was checked for every day of the week. All 29 read exactly as the OSM hours do.
- **Rejected:** `rejected.json` lists the 8 matches that were not used, with the reason for each.

## Limits
- OSM hours are added by volunteers and can be out of date.
- Restaurants that still have no hours keep none. Nothing was guessed.

## How to apply
Run the dry run first. `--apply` works only on local SQLite, backs up the database first, and fills only hours that are still empty.

    php tools/import-restaurant-hours-osm-local.php
    php tools/import-restaurant-hours-osm-local.php --apply
