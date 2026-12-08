"""Download selected source images for visual review; no database writes."""
import concurrent.futures, hashlib, io, json, re, urllib.request
from pathlib import Path
from PIL import Image, ImageOps, ImageDraw

ROOT=Path(__file__).resolve().parents[1]
CACHE=ROOT/'storage/app/davao-42-research'
OUT=ROOT/'database/data/listing-photos/davao-42-2026-11-29'
SELECTIONS={
 0:('7f349baa70da7d4a',8),1:('5be1ec879c0ee8a6',0),2:('4242db551b985b95',9),
 4:('7ca45b4e972955e3',0),5:('6332d47ee07b81fd',0),6:('750647fb98c28673',0),
 8:('a27fa603024062d7',12),9:('9abdca0165ca0449',0),13:('82bcaf3e2682d761',0),
 15:('9bae75eac0f0ff13',4),16:('9bae75eac0f0ff13',5),18:('6556e9240b3b2831',4),
 25:('4242db551b985b95',10),29:('8e41c80e26569a45',4),34:('3bd6d7c40a9a7288',7),
 35:('9f92bd01eb95df3b',0),36:('6d9e5242093c74ab',33),38:('19a5e11d3b04e606',4),
 41:('0e9e08efc4f98d63',7),
 3:('9c4edd84dba4c4b9',0),10:('bff88b78876161fa',0),11:('30d01f2152b502c0',3),
 12:('570e609ab26a18ac',0),17:('d4cf64f063a032d9',0),23:('3863038eebb58676',8),
 26:('775811c88359b170',0),30:('3863038eebb58676',19),33:('1f67e714717df849',1),
 39:('8f06fb454bcec18a',0),40:('3863038eebb58676',18),
 7:('17fa986c65bcd868',1),19:('fa31ed5adcd4a1a8',0),20:('4a847fc5f93678b0',4),
 21:('4002e95ae390756f',0),22:('06831e68702cee8f',4),24:('c547797194864fc6',0),
 27:('2baf3eb66d08c0ba',4),31:('fcf4e08f3b7ea3e3',0),32:('872957f3e35109c1',0),
 37:('d35d7f86d5f19a36',11),
}

def download(item):
 i,(key,index)=item
 rows=json.loads((OUT/'research.json').read_text(encoding='utf-8'))
 source=json.loads((CACHE/(key+'.json')).read_text(encoding='utf-8'))
 photo=source['images'][index]
 u=photo['url']
 if 'static.wixstatic.com/media/' in u:u=u.split('/v1/')[0]
 try:
  urls=[u]
  if re.match(r'https://i\d\.wp\.com/',u):urls.append('https://'+u.split('.wp.com/',1)[1].split('?')[0])
  data=None
  for url in urls:
   try:
    req=urllib.request.Request(url,headers={'User-Agent':'Mozilla/5.0','Referer':source['source']})
    data=urllib.request.urlopen(req,timeout=25).read(16000000);u=url;break
   except Exception:
    if url==urls[-1]:raise
  image=Image.open(io.BytesIO(data));image.load()
  if min(image.size)<150:raise ValueError('Image too small')
  file=f'{i+1:02d}-'+re.sub('[^a-z0-9]+','-',rows[i]['name'].lower()).strip('-')+'.jpg'
  image=ImageOps.exif_transpose(image).convert('RGB');image.thumbnail((1600,1600))
  image.save(OUT/file,quality=90)
  result={'index':i,'file':file,'source_url':source['source'],'original_image_url':u,'source_name':source['title'][:180],
   'photo_caption':photo['alt'],'sha256':hashlib.sha256((OUT/file).read_bytes()).hexdigest(),'photo_visually_reviewed':False}
  (OUT/(f'{i+1:02d}-photo.json')).write_text(json.dumps(result,indent=2),encoding='utf-8')
  return {'index':i,'file':file,'size':image.size}
 except Exception as e:return {'index':i,'error':str(e)}

def montage():
 files=sorted(OUT.glob('*.jpg'))
 canvas=Image.new('RGB',(1200,220*((len(files)+3)//4)), '#ffffff');draw=ImageDraw.Draw(canvas)
 for n,p in enumerate(files):
  im=ImageOps.contain(Image.open(p),(292,184));x=(n%4)*300;y=(n//4)*220
  canvas.paste(im,(x,y));draw.text((x+3,y+187),p.stem[:36],fill='black')
 path=CACHE/'photo-review.jpg';canvas.save(path);print(str(path))

if __name__=='__main__':
 import sys
 chosen={int(x) for x in sys.argv[1:]} if len(sys.argv)>1 else set(SELECTIONS)
 with concurrent.futures.ThreadPoolExecutor(max_workers=8) as pool:
  for result in pool.map(download,[(i,s) for i,s in SELECTIONS.items() if i in chosen]):print(json.dumps(result),flush=True)
 montage()
