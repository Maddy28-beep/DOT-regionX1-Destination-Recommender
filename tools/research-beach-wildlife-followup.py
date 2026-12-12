from pathlib import Path
import urllib.request,urllib.parse,json,time,re,html
out=Path('outputs/beach-wildlife-followup-2026-12-13');(out/'sources').mkdir(parents=True,exist_ok=True)
terms=['"Bonguyan"','"Times Beach" Davao','"Talomo" beach','"Davao River" Bucana','"Jones Beach Resort"','"Sisoy"']
results=[]
for term in terms:
 p={'action':'query','generator':'search','gsrsearch':term,'gsrnamespace':6,'gsrlimit':8,'prop':'imageinfo|coordinates','iiprop':'url|extmetadata','iiurlwidth':1200,'format':'json','maxlag':5}
 try:
  req=urllib.request.Request('https://commons.wikimedia.org/w/api.php?'+urllib.parse.urlencode(p),headers={'User-Agent':'ExploreDVO-local-catalogue-review/1.0'})
  data=json.load(urllib.request.urlopen(req,timeout=35));key=re.sub('[^a-z0-9]+','-',term.lower()).strip('-');(out/'sources'/(key+'-commons.json')).write_text(json.dumps(data,indent=2),encoding='utf-8')
  results.append({'term':term,'key':key,'photos':[{'title':v['title'],'coord':v.get('coordinates'),'url':v.get('imageinfo',[{}])[0].get('descriptionurl')}for v in data.get('query',{}).get('pages',{}).values()]})
 except Exception as e:
  results.append({'term':term,'error':str(e)})
  if '429'in str(e):break
 time.sleep(3)
(out/'commons-summary.json').write_text(json.dumps(results,indent=2),encoding='utf-8');print(json.dumps(results,indent=2))
