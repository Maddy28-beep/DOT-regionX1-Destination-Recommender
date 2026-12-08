const {chromium}=require('C:/Program Files/WindowsApps/OpenAI.CodexPrimaryRuntime.v26-1123-915-0_26.1123.915.0_x64__3k8sg7r9htsxt/dependencies/node/node_modules/playwright');
const path=require('node:path');
(async()=>{
 const browser=await chromium.launch({headless:true,executablePath:'C:/Program Files (x86)/Microsoft/Edge/Application/msedge.exe'});
 const checks=[];
 try {
  const page=await browser.newPage();
  for(const width of [1366,390]){
   await page.setViewportSize({width,height:900});
   for(const slug of ['huni-farm','wood-and-coffee-gil-bumanlag-gallery','miso-thai-massage-spa','hills-view-mountain-villa']){
    const response=await page.goto('http://127.0.0.1:8000/destinations/'+slug,{waitUntil:'networkidle'});
    if(response.status()!==200)throw Error('Detail page did not load: '+slug);
    const card=page.locator('.visit-card');await card.scrollIntoViewIfNeeded();
    const rows=await card.locator('.visit-card__rows').innerText();
    if((slug==='huni-farm'&&!rows.includes('1.5-3 hours (reported typical visit)'))||(slug==='wood-and-coffee-gil-bumanlag-gallery'&&!rows.includes('1.5-4 hours (reported typical visit)'))||rows.includes('Half day'))throw Error('Unknown-duration display failed: '+slug);
    if(await page.evaluate(()=>document.documentElement.scrollWidth>innerWidth))throw Error('Horizontal overflow: '+slug);
    await card.screenshot({path:path.resolve(`storage/app/davao-42-research/followup-${slug}-${width}.png`)});
    checks.push({width,slug,status:response.status(),rows});
   }
  }
  console.log(JSON.stringify(checks));
 }finally{await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
