const fs=require('node:fs'),path=require('node:path');
const {chromium}=require('C:/Users/sayman/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const out='outputs/usable-destinations-2026-12-12',base='http://127.0.0.1:8001';
(async()=>{const rows=JSON.parse(fs.readFileSync(out+'/applied.json')).changes;const browser=await chromium.launch({headless:true,executablePath:'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe'});const results=[];try{const p=await browser.newPage();for(const width of [1366,390]){await p.setViewportSize({width,height:900});for(const e of rows){
 let r=await p.goto(base+'/destinations/'+e.slug,{waitUntil:'domcontentloaded',timeout:45000});if(r.status()!==200)throw Error('Detail HTTP '+r.status()+' '+e.slug);
 await p.waitForFunction(()=>[...document.images].some(i=>i.src.includes('usable-destinations-2026-12-13')&&i.complete&&i.naturalWidth>0),{},{timeout:15000});
 const detail=await p.evaluate(()=>({overflow:document.documentElement.scrollWidth>innerWidth,unconfirmed:document.body.innerText.includes('Not confirmed'),hasDirections:[...document.querySelectorAll('a')].some(a=>a.textContent.includes('Directions')),photo:[...document.images].some(i=>i.src.includes('usable-destinations-2026-12-13')&&i.naturalWidth>0)}));if(detail.overflow||!detail.photo||!detail.unconfirmed||!detail.hasDirections)throw Error('Detail failed '+e.slug+' '+JSON.stringify(detail));
 await p.screenshot({path:path.join(out,e.slug+'-'+width+'.png'),fullPage:true});
 r=await p.goto(base+'/destinations?q='+encodeURIComponent(e.name),{waitUntil:'domcontentloaded',timeout:45000});if(r.status()!==200)throw Error('Catalogue HTTP '+r.status());
 const card=p.locator('a.dpost-card[href$="/destinations/'+e.slug+'"]');if(await card.count()!==1)throw Error('Expected one result card '+e.slug+' got '+await card.count());
 await card.locator('img').first().waitFor();const cardInfo=await card.evaluate(el=>({photo:[...el.querySelectorAll('img')].some(i=>i.complete&&i.naturalWidth>0),unverified:!!el.querySelector('.is-unverified'),official:!!el.querySelector('.is-official')}));
 if(!cardInfo.photo){await p.waitForTimeout(1000);cardInfo.photo=await card.locator('img').first().evaluate(i=>i.complete&&i.naturalWidth>0)}
 if(!cardInfo.photo||!cardInfo.unverified||cardInfo.official||await p.evaluate(()=>document.documentElement.scrollWidth>innerWidth))throw Error('Catalogue status/photo/layout failed '+e.slug+' '+JSON.stringify(cardInfo));
 if(['flow-forest-farm','leling-beach-resort'].includes(e.slug))await p.screenshot({path:path.join(out,e.slug+'-catalogue-'+width+'.png'),fullPage:true});
 results.push({slug:e.slug,width,detailStatus:200,searchStatus:200,photoLoaded:true,noOverflow:true,unverifiedInfoIcon:true,directionsAvailable:true});
 }console.log(JSON.stringify({width,checked:rows.length}));}
 fs.writeFileSync(out+'/ui-checks.json',JSON.stringify({allPassed:true,checks:results.length,widths:[1366,390],results},null,2));console.log(JSON.stringify({allPassed:true,detailAndSearchChecks:results.length*2}));
 }finally{await browser.close();}})().catch(e=>{console.error(e);process.exitCode=1});
