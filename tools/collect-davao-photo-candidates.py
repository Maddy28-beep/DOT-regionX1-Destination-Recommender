"""Fetch source pages for manual photo review, without importing listings."""
import concurrent.futures, hashlib, html, json, re, urllib.parse, urllib.request
from pathlib import Path

ROOT = Path(__file__).resolve().parents[1]
OUT = ROOT / 'storage/app/davao-42-research'
OUT.mkdir(parents=True, exist_ok=True)

def fetch(url):
    req = urllib.request.Request(url, headers={'User-Agent':'Mozilla/5.0 (ExploreDVO local catalogue research)'})
    return urllib.request.urlopen(req, timeout=22)

def page(url):
    key = hashlib.sha256(url.encode()).hexdigest()[:16]
    try:
        with fetch(url) as response:
            s = response.read(6000000).decode('utf-8',errors='replace')
        (OUT / (key+'.html')).write_text(s,encoding='utf-8')
        title = re.search(r'<title[^>]*>(.*?)</title>',s,re.S|re.I)
        images=[]
        for match in re.finditer(r'<(?:img|meta)\b[^>]*>',s,re.I):
            attrs=dict((k.lower(),html.unescape(v)) for k,_,v in re.findall(r'([\w:-]+)\s*=\s*([\"\x27])(.*?)\2',match.group(),re.S))
            u=attrs.get('data-src') or attrs.get('src')
            if attrs.get('property') in ['og:image','twitter:image'] or attrs.get('name')=='twitter:image': u=attrs.get('content')
            if not u or u.startswith('data:'):continue
            images.append({'url':urllib.parse.urljoin(url,u),'alt':attrs.get('alt',''),'context':re.sub('<[^>]+>',' ',s[max(0,match.start()-200):match.end()+350])[:550]})
        result={'source':url,'title':html.unescape(title.group(1)) if title else '', 'images':images}
        (OUT/(key+'.json')).write_text(json.dumps(result,indent=2),encoding='utf-8')
        return {'source':url,'key':key,'image_count':len(images)}
    except Exception as e: return {'source':url,'error':str(e)}

if __name__=='__main__':
    import sys
    urls=json.loads(Path(sys.argv[1]).read_text(encoding='utf-8'))
    with concurrent.futures.ThreadPoolExecutor(max_workers=8) as pool:
        for result in pool.map(page,urls):print(json.dumps(result),flush=True)
