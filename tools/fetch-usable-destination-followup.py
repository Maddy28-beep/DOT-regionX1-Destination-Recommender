import urllib.request,urllib.parse,json,re
from pathlib import Path
out=Path('outputs/usable-destinations-2026-12-12')
urls={'new-year-map':'https://maps.app.goo.gl/8EHtL458ZCoPjsBx8','leling':'https://eye-in-the-blue-sky.blogspot.com/2010/06/','gmall-branches':'https://gaisanomalls.com/branches/'}
for key,url in urls.items():
 try:
  r=urllib.request.urlopen(urllib.request.Request(url,headers={'User-Agent':'Mozilla/5.0'}),timeout=35);s=r.read().decode('utf-8','replace');(out/'sources'/(key+'.html')).write_text(s,encoding='utf-8');print(key,r.url)
 except Exception as e:print(key,str(e))
# One metadata request after the earlier search rate limit has cooled; stop if throttled again.
p={'action':'query','titles':'File:Bonguyan Beach Resort - panoramio.jpg|File:Leling Beach Resort - panoramio.jpg|File:SM City Davao Annex - panoramio.jpg','prop':'imageinfo|coordinates','iiprop':'url|extmetadata','iiurlwidth':1200,'format':'json','maxlag':5}
try:
 r=urllib.request.urlopen(urllib.request.Request('https://commons.wikimedia.org/w/api.php?'+urllib.parse.urlencode(p),headers={'User-Agent':'ExploreDVO-local-catalogue-review/1.0'}),timeout=35);data=json.load(r);(out/'beach-exact-commons.json').write_text(json.dumps(data,indent=2),encoding='utf-8');print(json.dumps([{'title':v['title'],'missing':'missing'in v,'coords':v.get('coordinates'),'info':v.get('imageinfo',[{}])[0].get('descriptionurl')}for v in data.get('query',{}).get('pages',{}).values()]))
except Exception as e:print('Commons exact metadata',str(e))
