from pathlib import Path
import urllib.request,json,re,html,concurrent.futures
out=Path('outputs/beach-wildlife-followup-2026-12-13');(out/'sources').mkdir(parents=True,exist_ok=True)
pages={
'uraya':'https://samalguide.com/resort/uraya-beach-resort/',
'nabintad':'https://manakaayugbukid.com/nabintad-river-park-mdaum-tagum-guide/',
'jones':'https://davaotripper.blogspot.com/2013/07/laaglaagpagmaytime-jones-beach-resort.html',
'cloud-eagle':'https://mindanews.com/feature/2013/04/the-sea-turtles-no-longer-come-to-punta-dumalag/',
'noriega':'https://davaostart.com/business/noriega-beach-resort/',
'bonguyan':'https://davaostart.com/business/bonguyan-beach-resort/',
'panoramio-gallery':'https://www.planvyletu.cz/travel/cz/philippines/davao/gallery_davao.html?photopage=13',
'times':'https://potograpiyadavao.blogspot.com/2012/04/blog-post_14.html',
'waterfront':'https://davaonavi.com/waterfront/'
}
def fetch(x):
 key,url=x
 try:
  req=urllib.request.Request(url,headers={'User-Agent':'Mozilla/5.0 ExploreDVO local review'});r=urllib.request.urlopen(req,timeout=35);s=r.read().decode('utf-8','replace');(out/'sources'/(key+'.html')).write_text(s,encoding='utf-8')
  pics=[]
  for t in re.findall(r'<(?:img|meta|iframe)\b[^>]+>',s,re.I):
   d=dict((a.lower(),html.unescape(b))for a,b in re.findall(r'([\w:-]+)=["\']([^"\']*)["\']',t))
   if d.get('property')=='og:image':pics.append(d)
   elif ('src'in d or 'data-src'in d)and not d.get('src','').startswith('data:'):pics.append({a:d[a]for a in ['src','alt','data-src','title']if a in d})
  return dict(key=key,source=url,final_url=r.url,images=pics[:60],maplinks=[html.unescape(m)for m in re.findall(r'https?[^\s<>"\']*(?:maps|mapcarta)[^\s<>"\']*',s)][:10])
 except Exception as e:return dict(key=key,source=url,error=str(e))
with concurrent.futures.ThreadPoolExecutor(max_workers=3)as ex:results=list(ex.map(fetch,pages.items()))
(out/'page-review.json').write_text(json.dumps(results,indent=2),encoding='utf-8')
for r in results:print(json.dumps(r,ensure_ascii=True))
