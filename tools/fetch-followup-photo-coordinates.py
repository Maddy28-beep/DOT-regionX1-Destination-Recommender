from pathlib import Path
import urllib.request,re,json,html
out=Path('outputs/beach-wildlife-followup-2026-12-13');results=[]
pages={'mansud-fish':'https://www.whatsthatfish.com/image/view/19187','nabintad-google':'https://www.google.com/maps/search/?api=1&query=Nabintad+Riverside&query_place_id=ChIJnfn7LHJR-TIRLyomjP6fjss','uraya-toprated':'https://www.top-rated.online/cities/Samal/place/p/7194576/Uraya%2BBeach%2BResort'}
for key,url in pages.items():
 try:
  r=urllib.request.urlopen(urllib.request.Request(url,headers={'User-Agent':'Mozilla/5.0 ExploreDVO-local-review'}),timeout=35);s=r.read().decode('utf-8','replace');(out/'sources'/(key+'.html')).write_text(s,encoding='utf-8')
  snippets=[]
  for pat in [r'<img\b[^>]+>',r'<meta[^>]+(?:og:image|og:title)[^>]+>',r'.{0,50}(?:!3d7\.[0-9]+!4d125\.[0-9]+|latitude.{0,5}[0-9]+\.[0-9]+|longitude.{0,5}[0-9]+\.[0-9]+|7\.[0-9]{5,},125\.[0-9]+).{0,70}']:
   snippets+=re.findall(pat,s,re.I)[:12]
  results.append(dict(key=key,url=r.url,snippets=snippets))
 except Exception as e:results.append(dict(key=key,error=str(e)))
(out/'last-source-review.json').write_text(json.dumps(results,indent=2),encoding='utf-8');print(json.dumps(results,indent=2))
