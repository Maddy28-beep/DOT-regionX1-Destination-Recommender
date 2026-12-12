from pathlib import Path
import csv,json,re,html,hashlib,unicodedata,sqlite3,collections
ROOT=Path('outputs/davao-city-interest-research-2026-12-12');OUT=Path('outputs/remaining-218-information-2026-12-13');OUT.mkdir(parents=True,exist_ok=True)
N='Not confirmed'
def norm(s):return re.sub('[^a-z0-9]','',unicodedata.normalize('NFKD',str(s)).encode('ascii','ignore').decode().lower().replace('&','and'))
def plain(s):
 s=re.sub(r'<(script|style)\b.*?</\1>','',s,flags=re.S|re.I);return re.sub(r'\s+',' ',html.unescape(re.sub('<[^>]*>',' ',s))).strip()
def cache(u):
 p=ROOT/'sources'/(hashlib.sha256(u.encode()).hexdigest()[:16]+'.html');return p.read_text(encoding='utf-8')if p.exists()else''
def schemas(s):
 result=[]
 def walk(o):
  if isinstance(o,dict):
   if 'name'in o and ('geo'in o or o.get('@type')in ['DaySpa','LocalBusiness','Restaurant','TouristAttraction']):result.append(o)
   for v in o.values():walk(v)
  elif isinstance(o,list):
   for v in o:walk(v)
 for j in re.findall(r'<script[^>]*type=["\x27]application/ld\+json["\x27][^>]*>(.*?)</script>',s,re.S|re.I):
  try:walk(json.loads(j))
  except (ValueError,TypeError):pass
 return result
old=list(csv.DictReader(Path('outputs/usable-destinations-2026-12-12/import-review.csv').open(encoding='utf-8-sig')));pending=[r for r in old if r['status']!='Imported in local catalogue'];assert len(pending)==218
base={norm(r['name']):r for r in csv.DictReader((ROOT/'new-research-leads.csv').open(encoding='utf-8-sig'))}
base.update({norm(r['name']):r for r in csv.DictReader(Path('outputs/davao-beach-wildlife-research-2026-12-12/research-leads.csv').open(encoding='utf-8-sig'))})
directory=json.loads((ROOT/'city-directory-candidates.json').read_text());spas=json.loads((ROOT/'spa-directory-candidates.json').read_text());byurl={r['source']:r for r in directory+spas if r.get('source')}
osm=[]
for p in ['C:/Users/sayman/Downloads/davao-osm-candidates.csv','C:/Users/sayman/Downloads/davao-osm-restaurants.csv']:
 osm+=list(csv.DictReader(open(p,encoding='utf-8-sig')))
c=sqlite3.connect('file:database/database.sqlite?mode=ro',uri=True);c.row_factory=sqlite3.Row;existing=[]
for t in ['destinations','restaurants','accommodations','souvenir_centers']:
 existing +=[{**dict(r),'table':t}for r in c.execute('select id,name,latitude,longitude from '+t)]
records=[];mapjobs=[]
for idx,r in enumerate(pending,1):
 b=base[norm(r['name'])];urls=[u.strip()for u in (b.get('source')or b.get('sources')or'').split(' | ')if u.strip()]
 e=dict(research_id=idx,name=r['name'],category=r['category'],basic_information=b.get('basic_information',N),address=b.get('location')or N,latitude=N,longitude=N,coordinate_status=N,coordinate_source=N,reported_latitude=N,reported_longitude=N,reported_coordinate_source=N,contact_number=N,email=N,website=N,opening_hours=N,entrance_fee=N,visit_duration=N,amenities=N,access_requirements=N,current_operation=N,dot_accreditation=N,source_urls=urls,evidence=[],verification_notes=[],planner_ready=False,imported=False,photo_action='None; photos deferred by user',checked_on='2026-12-13')
 def proof(field,value,source,status):e['evidence'].append(dict(field=field,value=value,source=source,status=status))
 coord=b.get('coordinates','');m=re.fullmatch(r'\s*(-?\d+\.\d+)\s*,\s*(-?\d+\.\d+)\s*',coord)
 if m:e.update(reported_latitude=float(m[1]),reported_longitude=float(m[2]),reported_coordinate_source=' | '.join(urls));e['verification_notes'].append('Earlier mapped reference retained for review; entrance/branch has not been independently confirmed.')
 for u in urls:
  d=byurl.get(u);s=cache(u)
  if d and 'directory_information'in d:
   info=d['directory_information']
   if info and info[0].strip(' .'):e['address']=info[0];proof('address',e['address'],u,'Published city-directory address; current branch not independently confirmed')
   if len(info)>1 and re.search(r'\d{3}',info[1]) and not any(t in info[1].lower()for t in ['taxi','jeepney','car']):e['contact_number']=info[1];proof('contact_number',info[1],u,'Published directory contact; not called')
   for value in info[2:]:
    if '@'in value and re.fullmatch(r'[^\s@]+@[^\s@]+\.[^\s@]+',value):e['email']=value;proof('email',value,u,'Published directory contact')
    elif value.startswith('http'):e['website']=value;proof('website',value,u,'Directory-linked website')
    elif re.search(r'\d(?::\d\d)?\s*(?:am|pm)',value,re.I):e['opening_hours']=value;proof('opening_hours',value,u,'Published directory hours; confirm current schedule')
   ref=d.get('location_reference','')
   if ref.startswith('http'):mapjobs.append(dict(research_id=idx,name=e['name'],url=ref,source=u,address=e['address']))
   e['verification_notes'].append('City directory can retain old addresses and telephone numbers; a listing is not proof of current operation or DOT accreditation.')
  if u in {x['source']for x in spas}:
   txt=plain(s);a=txt.find('About '+d['name']);about=txt[a:]if a>=0 else txt;about=about.split('Spas near',1)[0].split('Do you own',1)[0]
   m=re.search(r'Google Maps listing at (.+?)\. (?:Contact|Bookings|Davao)',about)
   if not m:m=re.search(r'(?:Address|Located at)\s*:?\s*(.{10,180}?)(?:Phone|Contact|Opening|\.)',about)
   if m:e['address']=m.group(1).strip();proof('address',e['address'],u,'Third-party directory; exact branch needs confirmation')
   m=re.search(r'Bookings and inquiries:\s*([^\.]+)',about)
   if m:e['contact_number']=m.group(1).strip();proof('contact_number',e['contact_number'],u,'Third-party published contact; not called')
   e['basic_information']='Massage/spa business listed in a third-party Davao directory. Confirm the exact branch and available services with the operator; no therapeutic or medical claims are established.'
   for j in schemas(s):
    if norm(j.get('name'))!=norm(d.get('name')):continue
    addr=j.get('address',{})
    if isinstance(addr,dict)and addr.get('streetAddress'):e['address']=addr['streetAddress'];proof('address',e['address'],u,'Third-party schema address')
    if j.get('telephone'):e['contact_number']=j['telephone'];proof('contact_number',j['telephone'],u,'Third-party published contact; not called')
    if j.get('openingHours'):e['opening_hours']=j['openingHours'];proof('opening_hours',j['openingHours'],u,'Third-party published hours; confirm with operator')
    geo=j.get('geo',{})
    if isinstance(geo,dict) and geo.get('latitude') and geo.get('longitude'):
     e.update(reported_latitude=geo['latitude'],reported_longitude=geo['longitude'],reported_coordinate_source=u);proof('reported_coordinates',str(geo['latitude'])+', '+str(geo['longitude']),u,'Unverified directory metadata; do not use as validated entrance')
   e['verification_notes'].append('Spa-directory photographs are stock and are not being collected. Directory coordinates may disagree with the printed address; latitude/longitude stay unconfirmed pending corroboration.')
 matches=[x for x in osm if norm(x['name'])==norm(e['name'])and x.get('davao_city')=='yes']
 uniq={(x['lat'],x['lng']):x for x in matches}
 if len(uniq)==1:
  x=next(iter(uniq.values()));url='https://www.openstreetmap.org/'+x['osm_id'].replace(':','/');e.update(reported_latitude=float(x['lat']),reported_longitude=float(x['lng']),reported_coordinate_source=url);proof('reported_coordinates',x['lat']+', '+x['lng'],url,'Exact-name OSM candidate; address/branch not independently verified')
  if x.get('opening_hours')and e['opening_hours']==N:e['opening_hours']=x['opening_hours'];proof('opening_hours',x['opening_hours'],url,'OSM-reported; current schedule not confirmed')
 elif len(uniq)>1:e['verification_notes'].append('Multiple exact-name OSM points found; no branch coordinate chosen automatically.')
 same=[f"{x['table']}:{x['id']} {x['name']}"for x in existing if norm(x['name'].replace('[SAMPLE]',''))==norm(e['name'])];e['existing_catalogue_match']=' | '.join(same)or N
 if 'Amihan'in e['name']:e['access_requirements']='Coordinate with the conservation group; turtle sightings/releases are not guaranteed.';e['verification_notes'].append('An experience at existing Dahican Beach, not an independent new destination.')
 if 'Monument'in e['name']or 'Marker'in e['name']:e['verification_notes'].append('Confirm whether this is a feature within an existing park, school or government compound before creating a separate listing.')
 records.append(e)
(OUT/'information.json').write_text(json.dumps(records,indent=2,ensure_ascii=False),encoding='utf-8');(OUT/'map-reference-jobs.json').write_text(json.dumps(mapjobs,indent=2),encoding='utf-8')
print(json.dumps(dict(records=len(records),addresses=sum(e['address']!=N and 'Not confirmed'not in e['address']for e in records),contacts=sum(e['contact_number']!=N for e in records),published_hours=sum(e['opening_hours']!=N for e in records),reported_coordinates=sum(e['reported_latitude']!=N for e in records),map_references=len(mapjobs))))
