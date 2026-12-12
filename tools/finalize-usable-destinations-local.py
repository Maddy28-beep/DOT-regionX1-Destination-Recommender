from pathlib import Path
import json,urllib.request,hashlib,io,csv,re
from PIL import Image,ImageOps,ImageDraw
out=Path('outputs/usable-destinations-2026-12-12');dest=Path('database/data/listing-photos/usable-destinations-2026-12-13');entries=json.loads((dest/'manifest.json').read_text(encoding='utf-8'))
for e in entries:
 e['checked_on']='2026-12-13';e['entry_fee_min']=None;e['entry_fee_max']=None
 if e['slug']=='leling-beach-resort':e['region_id']=7
 if e['slug']=='flow-forest-farm':e['image_url']='https://www.flowforestfarm.com/assets/images/photos/DSCF3410.webp'
 if e['slug']=='abreeza-ayala-mall':
  data=json.loads((out/'abreeza-commons.json').read_text());p=next(v for v in data['query']['pages'].values()if v['title']=='File:Abreeza Mall - panoramio.jpg');i=p['imageinfo'][0];m=i['extmetadata'];e.update(source_url=i['descriptionurl'],image_url=i.get('thumburl',i['url']),credit_text=re.sub('<[^>]+>','',m['Artist']['value'])+' / Wikimedia Commons; '+m['LicenseShortName']['value'],licence=m['LicenseShortName']['value'],permission_ref=m['LicenseUrl']['value'])
 if e['slug']=='new-years-peak-mountain-resort':e.update(entry_fee_min=100,entry_fee_max=100)
 if e['slug'] in ['flow-forest-farm','abreeza-ayala-mall']:
  r=urllib.request.urlopen(urllib.request.Request(e['image_url'],headers={'User-Agent':'ExploreDVO-local-catalogue-review/1.0'}),timeout=40);im=ImageOps.exif_transpose(Image.open(io.BytesIO(r.read()))).convert('RGB');im.thumbnail((1600,1600));im.save(dest/e['file'],quality=90);e.update(width=im.width,height=im.height,sha256=hashlib.sha256((dest/e['file']).read_bytes()).hexdigest())
(dest/'manifest.json').write_text(json.dumps(entries,indent=2,ensure_ascii=False),encoding='utf-8')
canvas=Image.new('RGB',(1000,500),'#f6f4ee');d=ImageDraw.Draw(canvas)
for i,e in enumerate(entries):
 im=ImageOps.fit(Image.open(dest/e['file']),(240,180));x=10+i%4*250;y=10+i//4*240;canvas.paste(im,(x,y));d.text((x,y+185),e['name'][:33],fill='black')
canvas.save(out/'photo-contact-sheet.jpg')
rows=list(csv.DictReader(Path('outputs/davao-city-interest-research-2026-12-12/new-research-leads.csv').open(encoding='utf-8-sig')))
rows+=list(csv.DictReader(Path('outputs/davao-beach-wildlife-research-2026-12-12/research-leads.csv').open(encoding='utf-8-sig')))
selected={e['name']:e for e in entries}
review=[]
for r in rows:
 n=r['name'];match=selected.get(n)
 if match:status='Selected for local catalogue';reason='Matching real photo and sourced coordinate reviewed. Unknown scheduling details remain unconfirmed.'
 elif 'Amihan' in n:status='Existing parent experience; not added';reason='Conservation experience at existing Dahican Beach; avoid duplicate.'
 elif 'Mushroom' in n:status='Held';reason='Published location conflict; exact dive location and matching photo not resolved.'
 elif 'Jones Beach' in n:status='Held';reason='Two historic photo geotags disagree; current visitor operation not confirmed.'
 else:status='Pending verification; not imported';reason='Exact venue/branch coordinates, matching usable real photo and/or current visitor access not sufficiently established in this batch. This is not a claim the place is unusable.'
 review.append(dict(name=n,category=r.get('category'),status=status,reason=reason,source=r.get('source')or r.get('sources'),checked_on='2026-12-13'))
assert len(review)==225
with(out/'import-review.csv').open('w',encoding='utf-8',newline='')as f:w=csv.DictWriter(f,fieldnames=review[0].keys());w.writeheader();w.writerows(review)
print('Prepared',len(entries),'records; reviewed inventory contains',len(review),'research records.')
