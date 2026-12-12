from pathlib import Path
import json,csv,re,sqlite3
out=Path('outputs/usable-destinations-2026-12-12');dest=Path('database/data/listing-photos/usable-destinations-2026-12-13');entries=json.loads((dest/'manifest.json').read_text())
norm=lambda s:re.sub('[^a-z0-9]','',s.lower())
selected={norm(n):e for e in entries for n in [e['name'],*e['aliases']]}
rows=list(csv.DictReader((out/'import-review.csv').open(encoding='utf-8-sig')))
for r in rows:
 if norm(r['name'])in selected:r.update(status='Imported in local catalogue',reason='One matching real photo, sourced coordinate and basic details imported. Unpublished planning details remain unconfirmed; automatic itinerary use excluded.')
with(out/'import-review.csv').open('w',encoding='utf-8',newline='')as f:w=csv.DictWriter(f,fieldnames=rows[0].keys());w.writeheader();w.writerows(rows)
c=sqlite3.connect('file:database/database.sqlite?mode=ro',uri=True);c.row_factory=sqlite3.Row
records=[dict(c.execute('select id,name,slug,region_id,latitude,longitude,hours,visit_duration,entry_fee_min,entry_fee_max,itinerary_role from destinations where slug=?',(e['slug'],)).fetchone())for e in entries]
assert len(records)==7 and all(r['latitude'] and r['longitude'] and r['visit_duration']is None and r['itinerary_role']=='excluded'for r in records)
for r in records:
 assert c.execute("select count(*) from listing_photos where listing_kind='destination' and listing_id=?",(r['id'],)).fetchone()[0]==1
 assert c.execute("select count(*) from accreditation_records where listing_kind='destination' and listing_id=?",(r['id'],)).fetchone()[0]==0
(out/'data-checks.json').write_text(json.dumps(dict(allPassed=True,onePhotoEach=True,coordinatesPresent=True,noAccreditationRecords=True,unknownDurationNull=True,automaticSchedulingExcluded=True,records=records),indent=2),encoding='utf-8')
readme='''# Local destination import - 13 December 2026

Imported 7 reviewed destinations: SM City Davao, SM Lanang, Abreeza Ayala Mall, GMall of Davao, Flow Forest Farm, New Year's Peak Mountain Resort and Leling Beach Resort. Six are in Davao City; Leling is in Hagonoy, Davao del Sur (region_id 7).

The 225 records from the earlier research are leads, not a verified import dataset. Seven were imported; 218 remain pending, held or attached to an existing parent. The CSV records the unresolved evidence. Some food and wellness directory entries still require branch identity and visitor-use review. No claim is made that every pending lead is unusable.

Each imported destination has exactly one real photo, sourced coordinates, a basic description and recorded provenance. No pre-existing catalogue, photo, accreditation or dietary rows were changed. A SQLite backup was created before import; see applied.json.

Unpublished prices, hours, duration and accreditation are not invented. All seven visit durations remain NULL. Operator-published day hours and PHP 100 day-tour fee were recorded only for New Year's Peak; Flow Forest Farm is by appointment only. No DOT accreditation records were added. The legacy is_accredited field is a publication eligibility flag in this application; SampleData status remains unverified and cards show the existing information icon.

New Year's Peak's website JSON coordinates conflict with its linked Google venue pin. The import uses the actual operator-linked venue pin (7.4765549,125.2833277). All coordinates are mapped references, not surveyed entrances.

All seven use the existing itinerary_role=excluded setting until visit duration and access details are ready. No listing, search, routing, private-link, sharing or planner implementation was changed. Existing unrelated uncommitted work was preserved.

Photos: four Wikimedia Commons images retain their CC licences and photographer credits. Flow Forest Farm and New Year's Peak photographs are operator-site local references; Leling's image is a historical June 2010 travel photograph, disclosed in its description and credit. Public reuse permission for those three photos has not been established. They must be licensed or replaced before publishing them.

Verification: 28 successful browser page checks (detail and search for 7 records at 1366 and 390 pixels). Photos loaded, exactly one matching search card appeared, accreditation stayed unverified, directions were available and there was no horizontal overflow. ui-checks.json and screenshots provide evidence. data-checks.json checks one photo each, coordinates, NULL visit durations, excluded itinerary roles and absence of accreditation records.
'''
(out/'review.md').write_text(readme,encoding='utf-8');(dest/'README.md').write_text(readme,encoding='utf-8')
print(json.dumps({'imported':len(records),'pending_or_existing_parent':len(rows)-len(records),'inventory_status_imported':sum(r['status']=='Imported in local catalogue'for r in rows),'data_checks':'passed'}))
