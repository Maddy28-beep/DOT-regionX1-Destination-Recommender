from pathlib import Path
import urllib.request,json,re,html
out=Path('outputs/beach-wildlife-followup-2026-12-13');results=[]
pages={'nabintad-waze':'https://www.waze.com/live-map/directions/ph/davao-region/tagum/nabintad-riverside?to=place.ChIJnfn7LHJR-TIRLyomjP6fjss','uraya-markers':'https://samalguide.com/wp-content/uploads/wp-google-maps/53markers.xml','mansud-photos':'https://www.underwaterphotography.com/dive-sites/Dive-Site.aspx?id=6854','times-atlas':'https://www.beachatlas.com/times'}
for key,url in pages.items():
 try:
  r=urllib.request.urlopen(urllib.request.Request(url,headers={'User-Agent':'Mozilla/5.0 ExploreDVO-local-review'}),timeout=35);s=r.read().decode('utf-8','replace');(out/'sources'/(key+'.html')).write_text(s,encoding='utf-8')
  matches=[]
  for pattern in [r'.{0,50}latitude.{0,90}',r'.{0,50}longitude.{0,90}',r'.{0,30}lat["\s:=]+["\s]*[0-9]+\.[0-9]+.{0,50}',r'<img\b[^>]+>',r'<marker\b[^>]+>']:
   matches+=re.findall(pattern,s,re.I)[:15]
  results.append(dict(key=key,final_url=r.url,matches=matches[:28]))
 except Exception as e:results.append(dict(key=key,error=str(e)))
(out/'location-photo-followup.json').write_text(json.dumps(results,indent=2),encoding='utf-8');print(json.dumps(results,indent=2))
