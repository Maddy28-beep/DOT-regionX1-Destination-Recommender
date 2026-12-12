import csv, json, sqlite3, hashlib
from pathlib import Path
from datetime import datetime
root=Path(__file__).resolve().parents[1]
folder=root/'database/data/listing-photos/restaurants-100-2026-12-12'
entries=json.loads((folder/'manifest.json').read_text(encoding='utf-8'))
assert len(entries)==100
con=sqlite3.connect(root/'database/database.sqlite'); con.row_factory=sqlite3.Row
out=root/'outputs/restaurant-100-2026-12-12'
def snapshot(table):
 return [dict(r) for r in con.execute('SELECT * FROM '+table+' ORDER BY rowid')]
def digest(value): return hashlib.sha256(json.dumps(value,sort_keys=True).encode()).hexdigest()
protected={t:digest(snapshot(t)) for t in ['restaurant_food_preferences','listing_photos','destinations','accommodations']}
before=snapshot('restaurants'); by_slug={r['slug']:r for r in before}; plans=[]
for e in entries:
 r=by_slug[e['slug']]; name=e['base_name'].lower(); cuisine=(e.get('cuisine_type')or'').lower()
 if name=='echostore':
  text=e['dietary_description']+' Halal certification: Not confirmed. Ask the restaurant about your specific allergy and shared equipment before ordering.'
  estimate='Existing confirmed vegan and vegetarian menu options preserved.'
 elif any(k in name for k in ['la toscana','spirale','greenwich',"shakey"]):
  estimate='Vegetarian pizza or pasta may be possible; confirm cheese, sauces and stock. Vegan versions are not confirmed.'
 elif name=='army navy burger + burrito':
  estimate='A vegetable burrito may suit vegetarian preferences; confirm sauces and preparation. Vegan suitability is not confirmed.'
 elif 'kebab' in name or "dani" in name:
  estimate='Vegetable sides or meat-free dishes may be possible; ask about ingredients. Halal meals require restaurant confirmation.'
 elif name=='burger king':
  estimate='A plant-based burger may be possible; confirm branch availability, sauces and shared grilling. Vegan suitability is not confirmed.'
 elif cuisine=='cafe' or any(k in name for k in ['coffee','caffe','brew','cup sawi']):
  estimate='Non-dairy drinks or meat-free snacks may be possible; confirm milk, eggs and ingredients. A vegan meal is not confirmed.'
 elif cuisine in ['japanese','korean'] or any(k in name for k in ['musashi','yurushi','hongdae','korean','mandarin','chowking','shanghai']):
  estimate='Vegetable or tofu dishes may be possible; confirm meat stock, fish sauce and toppings. Vegan suitability is not confirmed.'
 elif cuisine=='seafood' or 'seafood' in name:
  estimate='Meat-free vegetable sides may be possible; confirm fish sauce, shrimp paste and preparation. Vegan suitability is not confirmed.'
 else:
  estimate='Ask whether a meat-free dish or non-dairy alternative can be prepared. Vegetarian and vegan availability is not confirmed.'
 if name!='echostore': text='Estimated options - Not confirmed: '+estimate+' Halal certification and allergy accommodation: Not confirmed. Ask about ingredients and cross-contact before ordering.'
 assert len(text)<=500,(e['name'],len(text))
 assert r['dietary_description']==e['dietary_description'] or r['dietary_description']==text,('Existing edited note needs review',e['name'])
 plans.append({'id':r['id'],'slug':r['slug'],'name':r['name'],'estimated_options':estimate,'status':'Not confirmed','halal_certification':'Not confirmed','allergy_accommodation':'Not confirmed','dietary_description':text})
backup=root/'storage/app'/('restaurant-estimates-before-'+datetime.now().strftime('%Y%m%d-%H%M%S')+'.sqlite')
with sqlite3.connect(backup) as dest: con.backup(dest)
with con:
 for p in plans: con.execute('UPDATE restaurants SET dietary_description=? WHERE id=?',(p['dietary_description'],p['id']))
 after=snapshot('restaurants'); ids={p['id'] for p in plans}
 for old,new in zip(before,after):
  assert old['id']==new['id']
  assert all(old[k]==new[k] for k in old if k!='dietary_description' or old['id'] not in ids)
 for t,h in protected.items(): assert digest(snapshot(t))==h,t
with (folder/'estimated-food-options.csv').open('w',encoding='utf-8-sig',newline='') as f:
 w=csv.DictWriter(f,fieldnames=list(plans[0]));w.writeheader();w.writerows(plans)
report={'restaurants':100,'estimated_notes':99,'verified_notes_preserved':1,'food_preference_rows_unchanged':True,'photos_and_coordinates_unchanged':True,'planner_code_changed':False,'backup':str(backup),'protected_table_hashes':protected}
(out/'estimated-food-options-audit.json').write_text(json.dumps(report,indent=2),encoding='utf-8')
print(json.dumps(report))
