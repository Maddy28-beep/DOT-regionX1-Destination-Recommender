from pathlib import Path
import csv,json,sqlite3,unicodedata,re,collections,hashlib,urllib.request,html,concurrent.futures
root=Path('outputs/davao-city-338-2026-12-12');root.mkdir(parents=True,exist_ok=True)
rows=[r for r in csv.DictReader(Path('C:/Users/sayman/Downloads/davao-osm-candidates.csv').open(encoding='utf-8-sig'))if r['davao_city']=='yes'];assert len(rows)==338
c=sqlite3.connect('file:database/database.sqlite?mode=ro',uri=True);c.row_factory=sqlite3.Row
existing=[]
for table in ['destinations','accommodations','restaurants','souvenir_centers']:
 for r in c.execute('select id,name,latitude,longitude from '+table):existing.append(dict(r,table=table))
def norm(s):return re.sub('[^a-z0-9]','',unicodedata.normalize('NFKD',s).encode('ascii','ignore').decode().lower().replace('&','and'))
aliases={1:'Kabilin Mindanao Folk Arts Museum & Studies Center',2:'Ponce Suites Gallery Hotel',3:'Galerie Raphael Davao',9:'Bukid Amara Tourism Agriventures Corporation',10:'Lantaw Davao',11:'IMIN The Philippine-Japan Historical Museum',15:'Malagos Chocolate Museum',16:'Malagos Garden Resort',17:'Malagos Garden Resort',30:'Bemwa Farm Fresh Inc.',32:"D' Bone Collector Museum [SAMPLE]",33:'National Museum of the Philippines - Davao',34:'Roxas Night Market',35:'Museo Dabawenyo',36:'Davao Butterfly House',37:'Davao Crocodile Park',38:'Philippine Eagle Center',39:'Philippine Eagle Center',51:'Lon Wa (Longhua) Buddhist Temple',52:"Tribu K'Mindanawan Cultural Village",53:"Tribu K'Mindanawan Cultural Village",64:'San Pedro Cathedral',65:'Polian Temple',66:'Mindanao Taoist Temple',67:'Shrine of the Holy Infant Jesus of Prague',74:'National Museum of the Philippines - Davao',107:'Davao Chinatown',120:'Davao Chinatown',128:'Sta. Ana Shrine Parish',139:'Davao Chinatown',145:'Magsaysay Park fruit stalls',151:'Davao Chinatown',167:'Solaz Massage & Spa Ecoland',224:'GAP Farm (GAP Farming Orchard Resort)',296:'Malagos Garden Resort',297:'Malagos Garden Resort',325:'Garden of Gethsemane Mountain Resort',333:'Bankerohan Public Market',334:'Miso Thai Massage Spa',335:'Elysia Wellness Spa',337:'Villa Carmelita Inland Resort'}
parent={16,17,39,52,74,107,120,139,145,151,224,296,297}
research={0,4,6,7,8,12,13,14,21,22,25,26,27,28,29,31,40,41,42,43,45,46,48,54,55,59,61,62,63,68,75,78,85,99,105,123,166,168,174,184,188,193,196,199,203,205,212,215,238,243,248,265,266,267,268,271,272,273,281,283,289,293,295,298,301,305,307,310,314,317,319,320,321,323,324,326,328,329,330,331,332}
source_links={31:'https://www.hotels1000.com/PH/Kitaotao/107806028876338/Amigo-Campsite',331:'https://bukidnon.gov.ph/wp-content/uploads/2025/10/BUK-SYB-2025-2024-Data.pdf',7:'https://philippines-streets.openalfa.com/davao-city/tourism',8:'https://philippines-streets.openalfa.com/davao-city/tourism'}
review=[]
for i,r in enumerate(rows):
 e={**r,'input_index':i,'review_status':'pending_verification','reason':'Place identity, visitor suitability and exact real photo require confirmation.','matched_existing':None,'review_sources':[source_links[i]]if i in source_links else []}
 matches=[x for x in existing if norm(x['name'])==norm(r['name'])]
 if i in aliases:e.update(review_status='existing_or_parent_listing',matched_existing=aliases[i],reason='Alias/sub-facility of an existing catalogue record; not added again.'if i in parent else 'Existing catalogue identity or alias; not added again. Existing data not edited.')
 elif matches:e.update(review_status='existing_or_parent_listing',matched_existing=' | '.join(x['table']+':'+str(x['id'])+' '+x['name']for x in matches),reason='Exact normalized catalogue name already exists; not imported again.')
 elif i in {31,331}:e.update(review_status='outside_davao_city',reason='Sources place the venue in Kitaotao, Bukidnon; CSV city flag is not accepted as proof.')
 elif i in {18,19,20,23,24}:e.update(review_status='restricted_or_boundary_review',reason='Mount Apo route campsite, not an independent casual sightseeing stop; municipal boundary, permits and current route access require verification.')
 elif i in {7,8}:e.update(review_status='closed_or_status_conflict',reason='Mapped opening hours report closed. Current operator status not independently confirmed; not imported.')
 elif i in research:e.update(review_status='priority_source_review')
 elif r['osm_kind']=='amenity=place_of_worship':e.update(review_status='visitor_suitability_unconfirmed',reason='Ordinary worship/community venue; no verified tourism access or distinct attraction evidence supplied. Not assumed open to tourists.')
 elif r['osm_kind']=='shop=massage':e.update(review_status='visitor_suitability_unconfirmed',reason='Mapped massage branch only; operator identity, current visitor services and branch photo require verification. No medical/wellness benefits inferred.')
 elif r['osm_kind']=='tourism=artwork':e.update(review_status='minor_or_contained_feature',reason='Statue, monument, campus artwork or contained feature; not a wildlife venue and no standalone visitor access established.')
 elif r['osm_kind']=='tourism=zoo':e.update(review_status='visitor_suitability_unconfirmed',reason='Pet business/OSM zoo tag is insufficient evidence of a wildlife attraction open to visitors.')
 else:e.update(review_status='visitor_suitability_unconfirmed',reason='Generic retail, market or service POI; independent destination value and visitor access not yet established.')
 review.append(e)
(root/'review.json').write_text(json.dumps(review,indent=2),encoding='utf-8')
(root/'existing-snapshot.json').write_text(json.dumps(existing,indent=2),encoding='utf-8')
print(json.dumps({'screened':len(review),'statuses':dict(collections.Counter(x['review_status']for x in review))}))
urls=[('datu-gallery','https://www.sunstar.com.ph/davao/feature/a-gallery-cafe-with-a-twist'),('datu-gallery-art','https://mindanews.com/arts-culture/2019/10/mindanaoart-3-of-10-datu-bago-gallery-cafe-dcnhs-senior-high-lab/'),('tiki','https://manakaayugbukid.com/tiki-tagu-tagurano-toril-davao-guide/'),('camp-with-me','https://becomingchristians.com/an-unforgettable-night-and-day-on-top-of-a-mountain/'),('manta','https://lakingdavao.wordpress.com/2022/08/31/manta-mountain-resort-in-southern-davao-city/'),('agdao','https://commons.wikimedia.org/wiki/File:Agdao_Public_Market_(Lapu-Lapu_Street,_Agdao,_Davao_City;_08-21-2023).jpg'),('buhangin','https://www.pna.gov.ph/photos/82936'),('calinan','https://mindanews.com/top-stories/2022/05/fact-check-no-rice-priced-at-p20-level-per-kilo-in-davao-city/'),('karls','https://www.glotels.com/PH/Davao-City/108480865204587/Karl%27s-Nature-Resort'),('captain','https://www.findglocal.com/PH/Davao-City/230532537354077/Captain%27s-Haven')]
source_dir=root/'sources';source_dir.mkdir(exist_ok=True)
def page(v):
 key,url=v;f=source_dir/(key+'.html')
 try:
  if f.exists():s=f.read_text(encoding='utf-8')
  else:
   with urllib.request.urlopen(urllib.request.Request(url,headers={'User-Agent':'Mozilla/5.0 (ExploreDVO destination research)'}),timeout=25)as res:s=res.read(9000000).decode('utf-8','replace')
   f.write_text(s,encoding='utf-8')
  images=[]
  for m in re.finditer(r'<(?:img|meta)\b[^>]*>',s,re.I):
   a={k.lower():html.unescape(v)for k,_,v in re.findall(r'([\w:-]+)\s*=\s*([\"\x27])(.*?)\2',m.group(),re.S)}
   u=a.get('data-orig-file')or a.get('data-src')or a.get('src')
   if a.get('property')=='og:image':u=a.get('content')
   if u and u.startswith(('http:','https:','/')):
    images.append({'url':urllib.parse.urljoin(url,u),'alt':a.get('alt',''),'context':re.sub('<[^>]+>',' ',s[max(0,m.start()-220):m.end()+350])[:650]})
  (source_dir/(key+'.json')).write_text(json.dumps({'key':key,'source':url,'images':images},indent=2),encoding='utf-8');return{'key':key,'photos':len(images)}
 except Exception as e:return{'key':key,'error':str(e)}
with concurrent.futures.ThreadPoolExecutor(max_workers=4)as p:
 for result in p.map(page,urls):print(json.dumps(result),flush=True)
