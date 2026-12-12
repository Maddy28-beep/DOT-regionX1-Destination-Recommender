# Local destination import - 13 December 2026

Imported 7 reviewed destinations: SM City Davao, SM Lanang, Abreeza Ayala Mall, GMall of Davao, Flow Forest Farm, New Year's Peak Mountain Resort and Leling Beach Resort. Six are in Davao City; Leling is in Hagonoy, Davao del Sur (region_id 7).

The 225 records from the earlier research are leads, not a verified import dataset. Seven were imported; 218 remain pending, held or attached to an existing parent. The CSV records the unresolved evidence. Some food and wellness directory entries still require branch identity and visitor-use review. No claim is made that every pending lead is unusable.

Each imported destination has exactly one real photo, sourced coordinates, a basic description and recorded provenance. No pre-existing catalogue, photo, accreditation or dietary rows were changed. A SQLite backup was created before import; see applied.json.

Unpublished prices, hours, duration and accreditation are not invented. All seven visit durations remain NULL. Operator-published day hours and PHP 100 day-tour fee were recorded only for New Year's Peak; Flow Forest Farm is by appointment only. No DOT accreditation records were added. The legacy is_accredited field is a publication eligibility flag in this application; SampleData status remains unverified and cards show the existing information icon.

New Year's Peak's website JSON coordinates conflict with its linked Google venue pin. The import uses the actual operator-linked venue pin (7.4765549,125.2833277). All coordinates are mapped references, not surveyed entrances.

All seven use the existing itinerary_role=excluded setting until visit duration and access details are ready. No listing, search, routing, private-link, sharing or planner implementation was changed. Existing unrelated uncommitted work was preserved.

Photos: four Wikimedia Commons images retain their CC licences and photographer credits. Flow Forest Farm and New Year's Peak photographs are operator-site local references; Leling's image is a historical June 2010 travel photograph, disclosed in its description and credit. Public reuse permission for those three photos has not been established. They must be licensed or replaced before publishing them.

Verification: 28 successful browser page checks (detail and search for 7 records at 1366 and 390 pixels). Photos loaded, exactly one matching search card appeared, accreditation stayed unverified, directions were available and there was no horizontal overflow. ui-checks.json and screenshots provide evidence. data-checks.json checks one photo each, coordinates, NULL visit durations, excluded itinerary roles and absence of accreditation records.
