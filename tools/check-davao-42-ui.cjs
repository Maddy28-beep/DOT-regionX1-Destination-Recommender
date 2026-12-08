// Read-only checks against the local catalogue, using the installed Edge browser.
const { chromium } = require('C:/Program Files/WindowsApps/OpenAI.CodexPrimaryRuntime.v26-1123-915-0_26.1123.915.0_x64__3k8sg7r9htsxt/dependencies/node/node_modules/playwright');
const fs = require('node:fs');
const path = require('node:path');
(async () => {
  const root = path.resolve(__dirname, '..');
  const out = path.join(root, 'storage/app/davao-42-research');
  const entries = JSON.parse(fs.readFileSync(path.join(root, 'database/data/listing-photos/davao-42-2026-11-29/manifest.json'), 'utf8'));
  const browser = await chromium.launch({headless:true, executablePath:'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe'});
  const results=[];
  try {
    const page=await browser.newPage();
    for (const viewport of [{width:1366,height:1000},{width:390,height:844}]) {
      await page.setViewportSize(viewport);
      await page.goto('http://127.0.0.1:8000/destinations?q=Gran%20Verde', {waitUntil:'networkidle'});
      await page.locator('.dpost-card').first().scrollIntoViewIfNeeded();
      await page.locator('.dpost-card img').first().waitFor();
      await page.screenshot({path:path.join(out,`catalogue-${viewport.width}.png`),fullPage:true});
      const check=await page.evaluate(() => ({width:innerWidth,scrollWidth:document.documentElement.scrollWidth,
        cards:document.querySelectorAll('.dpost-card').length,
        photos:[...document.querySelectorAll('.dpost-card img')].map(i=>({src:i.getAttribute('src'),loaded:i.complete&&i.naturalWidth>0})),
        unconfirmed:document.querySelectorAll('.dcard__mark.is-unverified').length}));
      results.push(check);
      if(check.scrollWidth>check.width || !check.cards || check.photos.some(p=>!p.loaded)||!check.unconfirmed) throw Error('Catalogue layout/photo/status check failed');
      await page.goto('http://127.0.0.1:8000/destinations/monument-of-eternal-peace',{waitUntil:'networkidle'});
      await page.screenshot({path:path.join(out,`memorial-${viewport.width}.png`),fullPage:true});
      if(await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth)) throw Error('Detail page overflow');
    }
    // Every source photograph must be served successfully by the local app.
    for(const entry of entries){
      const response=await page.request.get(`http://127.0.0.1:8000/storage/listings/davao-42-local-2026-11-29/${entry.file}`);
      if(response.status()!==200 || !response.headers()['content-type']?.startsWith('image/')) throw Error(`Photo unavailable: ${entry.name}`);
    }
    console.log(JSON.stringify({results,photosServed:entries.length}));
  } finally {await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1});
