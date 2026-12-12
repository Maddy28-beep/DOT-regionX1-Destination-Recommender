import csv,json,sqlite3,hashlib,collections
from pathlib import Path
root=Path('outputs/restaurant-100-2026-12-12');directory=Path('database/data/listing-photos/restaurants-100-2026-12-12');entries=json.loads((directory/'manifest.json').read_text(encoding='utf-8'));c=sqlite3.connect('database/database.sqlite');c.row_factory=sqlite3.Row
ids=[];export=[];photo_hashes=set();counts=collections.Counter()
for e in entries:
 r=c.execute('select * from restaurants where slug=?',(e['slug'],)).fetchone();assert r is not None and r['region_id']==1 and r['is_demonstration']==0;ids.append(r['id']);assert abs(r['latitude']-e['latitude'])<0.000001 and abs(r['longitude']-e['longitude'])<0.000001
 photos=c.execute("select * from listing_photos where listing_kind='restaurant' and listing_id=?",(r['id'],)).fetchall();assert len(photos)==1;photo=photos[0];p=Path('storage/app/public')/photo['path'];digest=hashlib.sha256(p.read_bytes()).hexdigest();assert digest==e['sha256']and digest not in photo_hashes;photo_hashes.add(digest)
 prefs=c.execute('select * from restaurant_food_preferences where restaurant_id=?',(r['id'],)).fetchall();assert len(prefs)==15;diet={p['preference']:p for p in prefs}
 for key,p in diet.items():
  counts[(key,p['support'])]+=1
  if key.startswith('allergen_')or key=='halal_certified':assert p['support']=='unknown'and p['status']=='not_confirmed'
  if p['support']=='supported':assert e['slug']=='echostore-davao-buhangin'and key in ['vegan','vegetarian']and p['source_url']=='https://www.echostoredavao.com/online-ordering'and p['status']=='confirmed'
 item={'restaurant_id':r['id'],'name':e['name'],'slug':e['slug'],'location':e['location'],'latitude':r['latitude'],'longitude':r['longitude'],'coordinate_source':e['coordinate_source'],'coordinate_method':e['coordinate_method'],'source_url':e['source_url'],'photo_source_url':e['image_source_url'],'local_photo':photo['path'],'dot_accreditation':'Not confirmed','opening_hours':r['opening_hours']or'Not confirmed','food_review_sources':' | '.join(e['dietary_review']['sources'])}
 item.update({k:('Supported'if p['support']=='supported'else'Not confirmed')for k,p in diet.items()});export.append(item)
assert len(ids)==len(set(ids))==100
old=json.loads(Path('storage/app/restaurants-100-import-2026-12-12.json').read_text(encoding='utf-8'));assert old['created']==100 and old['existing_records_preserved']
with (root/'added-restaurants.csv').open('w',encoding='utf-8-sig',newline='')as f:w=csv.DictWriter(f,fieldnames=list(export[0]));w.writeheader();w.writerows(export)
summary={'added':100,'unique_real_photos':100,'coordinates':100,'food_preference_records':1500,'supported_vegan':counts[('vegan','supported')],'supported_vegetarian':counts[('vegetarian','supported')],'unknown_specific_allergy_records':sum(v for(k,s),v in counts.items()if k.startswith('allergen_')and s=='unknown'),'halal_certification_not_confirmed':100,'existing_records_preserved':True,'restaurant_total':c.execute('select count(*) from restaurants').fetchone()[0],'backup':old['backup'],'planner_code_changed':False,'restaurant_ids':ids}
(root/'audit.json').write_text(json.dumps(summary,indent=2),encoding='utf-8');print(json.dumps(summary))
