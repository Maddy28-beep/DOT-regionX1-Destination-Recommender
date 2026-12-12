from pathlib import Path
import urllib.request,re,html,json,hashlib,concurrent.futures
out=Path('outputs/davao-city-interest-research-2026-12-12');cache=out/'sources';fail=[]
def get(u):
 p=cache/(hashlib.sha256(u.encode()).hexdigest()[:16]+'.html')
 if p.exists():return p.read_text(encoding='utf-8')
 try:
  with urllib.request.urlopen(urllib.request.Request(u,headers={'User-Agent':'Mozilla/5.0 (ExploreDVO research)'}),timeout=16)as r:s=r.read(4000000).decode('utf-8','replace')
  p.write_text(s,encoding='utf-8');return s
 except Exception as e:fail.append({'url':u,'error':str(e)});return ''
links=set()
for u in ['https://www.manilatouch.com/locations/mindanao/davao/','https://www.manilatouch.com/locations/mindanao/davao/page/2/','https://www.manilatouch.com/locations/mindanao/davao/page/3/']:
 s=get(u)
 for x in re.findall(r'href=[\"\x27](https://www.manilatouch.com/spa/[^/\"\x27]+/)[\"\x27]',s):links.add(html.unescape(x))
print('spa profile links',len(links),flush=True)
def clean(s):return re.sub(r'\s+',' ',html.unescape(re.sub('<[^>]*>',' ',s))).strip()
def profile(u):
 s=get(u)
 if not s:return dict(source=u,error='Unavailable; no retry')
 m=re.search(r'<h1[^>]*>(.*?)</h1>',s,re.S|re.I);name=clean(m.group(1))if m else u.strip('/').split('/')[-1]
 return dict(name=name,category='Relaxation & Wellness',source=u,location='Not confirmed',coordinates='Not confirmed',basic_information='Massage/spa directory lead; exact branch, current visitor services and location require verification.',review_status='Directory lead; not import ready',source_type='Third-party directory',photo_status='Not reviewed',dot_accreditation='Not confirmed')
with concurrent.futures.ThreadPoolExecutor(max_workers=3)as pool:rows=list(pool.map(profile,sorted(links)))
(out/'spa-directory-candidates.json').write_text(json.dumps(rows,indent=2),encoding='utf-8');(out/'spa-fetch-errors.json').write_text(json.dumps(fail,indent=2));print(json.dumps({'profiles':len(rows),'unavailable':len(fail)}),flush=True)
