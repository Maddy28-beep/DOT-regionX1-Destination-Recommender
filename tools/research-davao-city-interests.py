from pathlib import Path
import urllib.request,urllib.parse,re,html,json,concurrent.futures,hashlib,sqlite3,unicodedata,csv,collections
OUT=Path('outputs/davao-city-interest-research-2026-12-12');CACHE=OUT/'sources';CACHE.mkdir(parents=True,exist_ok=True)
BASE='https://tourism.davaocity.gov.ph/explore-the-city/'
indexes=[('Food Tourism',BASE+'restaurants/coffeeshops-2/'),('Shopping & Souvenirs',BASE+'shopping/places-of-worship/'),('Shopping & Souvenirs',BASE+'shopping/malls/'),('Nature & Adventure',BASE+'attractions/resorts/'),('Nature & Adventure',BASE+'attractions/swimming-pools/'),('Nature & Adventure',BASE+'attractions/agri-tourism/'),('Nature & Adventure',BASE+'attractions/amusements/')]
def text(s):return re.sub(r'\s+',' ',html.unescape(re.sub('<[^>]*>',' ',s))).strip()
def fetch(url):
 p=CACHE/(hashlib.sha256(url.encode()).hexdigest()[:16]+'.html')
 if p.exists():return p.read_text(encoding='utf-8')
 try:
  with urllib.request.urlopen(urllib.request.Request(url,headers={'User-Agent':'Mozilla/5.0 (ExploreDVO local catalogue research)'}),timeout=18)as r:s=r.read(7000000).decode('utf-8','replace')
  p.write_text(s,encoding='utf-8');return s
 except Exception as e:return ''
links={}
for cat,u in indexes:
 s=fetch(u)
 for href in re.findall(r'<div class="page-menu-card[^>]*>\s*<a href="([^\"]+)"',s):
  v=urllib.parse.urljoin(u,html.unescape(href))
  links[v]=cat
print('detail pages',len(links),flush=True)
c=sqlite3.connect('file:database/database.sqlite?mode=ro',uri=True);existing=[]
def norm(s):return re.sub('[^a-z0-9]','',unicodedata.normalize('NFKD',s).encode('ascii','ignore').decode().lower().replace('&','and'))
for t in ['destinations','accommodations','restaurants','souvenir_centers']:
 for r in c.execute('select id,name from '+t):existing.append(dict(table=t,id=r[0],name=r[1],normal=norm(r[1])))
(OUT/'existing-snapshot.json').write_text(json.dumps(existing,indent=2),encoding='utf-8')
def detail(v):
 u,cat=v;s=fetch(u)
 if not s:return dict(source=u,error='Page unavailable')
 h=re.search(r'<h6[^>]*>(.*?)</h6>',s,re.S|re.I);name=text(h.group(1))if h else u.rstrip('/').split('/')[-1]
 sidebar=s.split('id="sidebar-details"',1)[-1].split('<!-- /#sidebar-details -->')[0]
 info=[text(x)for x in re.findall(r'<div class="information[^\"]*">(.*?)</div>',sidebar,re.S)]
 q=re.search(r'chart\.googleapis\.com/chart\?([^\"<>]+)',s);coord='Not confirmed';mapref=''
 if q:
  mapref=urllib.parse.parse_qs(html.unescape(q.group(1))).get('chl',[''])[0]
  m=re.search(r'(?:q=|@|query=)(-?\d+\.\d+),\s*(-?\d+\.\d+)',mapref)
  if m:coord=m.group(1)+', '+m.group(2)
 exact=[x for x in existing if x['normal']==norm(name)]
 photos=[html.unescape(x)for x in re.findall(r'<a[^>]+href="([^\"]+)"[^>]+(?:data-gallery|title)',s)]
 return dict(name=name,category=cat,location=info[0]if info else 'Not confirmed',coordinates=coord,source=u,source_type='Davao City tourism directory',directory_information=info,location_reference=mapref,existing_match='; '.join(x['table']+':'+str(x['id'])+' '+x['name']for x in exact),review_status='Existing record'if exact else 'Directory lead; current operation and exact photo need confirmation',dot_accreditation='Not confirmed',fees='Not confirmed',visit_duration='Not confirmed',photo_status='Not reviewed')
with concurrent.futures.ThreadPoolExecutor(max_workers=3)as pool:
 rows=list(pool.map(detail,links.items()))
(OUT/'city-directory-candidates.json').write_text(json.dumps(rows,indent=2),encoding='utf-8')
print(json.dumps({'pages':len(rows),'failures':sum('error'in x for x in rows),'categories':dict(collections.Counter(x.get('category','error')for x in rows))}),flush=True)
