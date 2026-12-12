import urllib.request,urllib.parse,json,concurrent.futures
from pathlib import Path
out=Path('outputs/usable-destinations-2026-12-12');out.mkdir(parents=True,exist_ok=True)
terms=['Sisoy Beach','Jones Beach Resort','SM City Davao','SM Lanang','Abreeza','Gaisano Mall Davao','Gaisano Mall Toril','Quezon Park Davao','Carmen Marfori Soriano Park','Centennial Park Davao','Bonguyan Beach','Mervillas Beach Resort','Flow Forest Farm','Uraya Beach','Mansud Wall','Nabintad River']
def search(t):
 p={'action':'query','generator':'search','gsrsearch':t,'gsrnamespace':6,'gsrlimit':5,'prop':'imageinfo|coordinates','iiprop':'url|extmetadata','iiurlwidth':1200,'format':'json'}
 try:
  req=urllib.request.Request('https://commons.wikimedia.org/w/api.php?'+urllib.parse.urlencode(p),headers={'User-Agent':'ExploreDVO-local-catalogue-review/1.0'})
  data=json.load(urllib.request.urlopen(req,timeout=40));(out/(t.lower().replace(' ','-')+'-commons.json')).write_text(json.dumps(data,indent=2),encoding='utf-8')
  return {'term':t,'results':[{'title':v['title'],'url':v.get('imageinfo',[{}])[0].get('descriptionurl'),'coords':v.get('coordinates',[])} for v in data.get('query',{}).get('pages',{}).values()]}
 except Exception as e:return {'term':t,'error':str(e)}
with concurrent.futures.ThreadPoolExecutor(max_workers=3)as ex:results=list(ex.map(search,terms))
(out/'commons-search-summary.json').write_text(json.dumps(results,indent=2),encoding='utf-8');print(json.dumps(results,indent=2))
