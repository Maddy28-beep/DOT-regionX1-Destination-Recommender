from pathlib import Path
import json,urllib.request,re,html,concurrent.futures
out=Path('outputs/usable-destinations-2026-12-12');(out/'sources').mkdir(exist_ok=True)
pages={
'flow':'https://www.flowforestfarm.com/',
'flow-map':'https://maps.app.goo.gl/ETMYTnqaa4mabJ8v7',
'sisoy':'https://www.pna.gov.ph/photos/76337',
'casuga':'https://www.sunstar.com.ph/davao/feature/helping-farmers-farm-live-sustainably',
'vineyard':'https://mindanews.com/homegrown-winery-opens-next-month-in-davao/',
'new-year':'https://newyearspeakmountainresort.com/',
'casa-brisa':'https://casabrisaresort.com/',
'sm-city':'https://tourism.davaocity.gov.ph/explore-the-city/shopping/malls/sm-city-davao/',
'sm-lanang':'https://www.smsupermalls.com/mall-directory/sm-lanang/information',
'abreeza':'https://www.ayalamalls.com/main/malls/ayala-abreeza',
'gmall':'https://gaisanograndmalls.com/gmall-of-davao/',
'quezon':'https://tourism.davaocity.gov.ph/explore-the-city/attractions/parks/quezon-park/'
}
def fetch(item):
 key,url=item
 try:
  req=urllib.request.Request(url,headers={'User-Agent':'Mozilla/5.0 ExploreDVO local research'})
  r=urllib.request.urlopen(req,timeout=35);s=r.read().decode('utf-8','replace');(out/'sources'/(key+'.html')).write_text(s,encoding='utf-8')
  imgs=[]
  for tag in re.findall(r'<(?:img|meta)\b[^>]+>',s,re.I):
   d=dict((a.lower(),html.unescape(b))for a,b in re.findall(r'([\w:-]+)=["\']([^"\']*)["\']',tag))
   if d.get('property') in ['og:image','og:title','og:description']:imgs.append(d)
   elif 'src'in d and not d['src'].startswith('data:'):imgs.append({a:d[a]for a in ['src','alt','data-src']if a in d})
  return {'key':key,'url':url,'final_url':r.url,'images':imgs[:40],'map_links':re.findall(r'https?[^\s"<>]+(?:google|maps)[^\s"<>]*',s)[:5]}
 except Exception as e:return {'key':key,'url':url,'error':str(e)}
with concurrent.futures.ThreadPoolExecutor(max_workers=3)as ex:results=list(ex.map(fetch,pages.items()))
(out/'page-review.json').write_text(json.dumps(results,indent=2),encoding='utf-8')
for r in results:print(json.dumps(r,ensure_ascii=True))
