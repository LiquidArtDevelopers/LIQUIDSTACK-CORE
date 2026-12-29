import assert from 'node:assert/strict';
import {createRequire} from 'node:module';
import {fileURLToPath} from 'node:url';
const {chromium} = createRequire(import.meta.url)(process.env.PLAYWRIGHT_CORE || 'playwright-core');
const path = fileURLToPath(new URL('../../../resources/release-notice/', import.meta.url));
const browser = await chromium.launch({executablePath: process.env.CHROME_BIN || undefined, headless: true});
const A='0123456789abcdef',B='1234567890fedcba',base='https://notice.local';
const errors=[];
async function fixture({manual=false,lang='es',primary='es',at='/es/home?x=3#point',width=390,markup='',target=B,slow=false}={}){
 const page=await browser.newPage({viewport:{width,height:640}});
 page.setDefaultTimeout(2600);
 page.on('pageerror',err=>errors.push(err.message));
 page.on('console',msg=>{if(msg.type()==='error')errors.push(msg.text())});
 const state={poll:0,loads:0,target,slow};
 await page.route('**/*',async r=>{
  const u=new URL(r.request().url());if (u.origin!==base)return r.abort();
  if(u.pathname==='/_liquidstack/release/check.js'){
   assert.equal(u.searchParams.has('t'),true);assert.equal(r.request().headers().referer,undefined);
   state.poll++;
   if(state.slow){state.delayed=r; return;}
   return r.fulfill({contentType:'application/javascript',body:"document.currentScript.dataset.lsCurrent='"+state.target+"'"});
  }
  if(['/notice.js','/notice.css'].includes(u.pathname))return r.fulfill({path:path+u.pathname.slice(1)});
  if(u.pathname==='/favicon.ico')return r.fulfill({status:204});
  state.loads++;
  return r.fulfill({headers:{'content-type':'text/html;charset=utf-8','Content-Security-Policy':"default-src 'none'; script-src 'nonce-abc' 'strict-dynamic'; style-src 'self'; connect-src 'none'"},body:'<!DOCTYPE html><html lang="'+lang+'"><head><meta name="viewport" content="width=device-width, initial-scale=1"><link rel="stylesheet" href="/notice.css"><script defer nonce="abc" src="/notice.js" data-ls-default-lang="'+primary+'" data-ls-poll="/_liquidstack/release/check.js" data-ls-release="'+A+'" '+(manual?'data-ls-manual':'')+'></script></head><body><button id="outside">outside</button>'+markup+'</body></html>'});
 });
 const init=new Date('2026-01-02T18:00:00Z');
 await page.clock.install({time:init});
 await page.clock.pauseAt(new Date(init.getTime()+1000));
 await page.goto(base+at);
 const dial=page.locator('#ls-release-notice[open]');
 const run=async ms=>{await page.clock.runFor(ms);await page.waitForTimeout(100);};
 async function changed(){await run(60_000);assert.equal(state.poll,1);assert.equal(await dial.count(),0);await run(3000);assert.equal(state.poll,2);await dial.waitFor();}
 const el=name=>page.locator('.ls-r-'+name);
 return {page,state,dial,run,changed,el};
}
async function test(name,options,call){
 const f=await fixture(options);
 try{await call(f); console.log('PASS',name)}finally{await f.page.close();}
}
try{
await test('automatic reload, session loop guard, pristine inputs',{markup:'<form><input type="hidden" value="x"><input placeholder="test"><textarea></textarea><select><option>XX</option></select><input type="checkbox" checked></form>'},async({state,changed,dial,el,page,run})=>{
 await changed();assert.equal(await el('clock').innerText(),'10 s');
 assert.equal(await page.evaluate(()=>sessionStorage.length),0);
 await run(9000);assert.equal(await el('clock').innerText(),'1 s');assert.equal(state.loads,1);
 await run(1000);await page.waitForLoadState('load');assert.equal(state.loads,2);
 assert.equal(page.url(),base+'/es/home?x=3#point');
 assert.equal(await page.evaluate(()=>sessionStorage.getItem('ls:rv')),B);
 await run(60_000);await run(3000);await dial.waitFor();assert.equal(await el('clock').isVisible(),false);await run(60_000);assert.equal(state.loads,2);
});
await test('no marker persistence, transient mismatched marker',{},async({state,run,page,dial})=>{
 await run(60_000);state.target=A;await run(3000);await run(60_000);assert.equal(state.poll,3);assert.equal(await dial.count(),0);assert.equal(await page.evaluate(()=>sessionStorage.length),0);
});
await test('Escape, close, reminder, focus, mobile', {lang:'eu',width:320},async({state,changed,dial,run,page,el})=>{
 await page.locator('#outside').focus(); await changed();
 assert.equal(await el('now').textContent(),'Orain eguneratu');
 assert(await dial.evaluate(d=>d.scrollWidth<=d.clientWidth&&d.clientHeight<=innerHeight&&d.offsetWidth<=innerWidth));
 await page.keyboard.press('Escape');await page.waitForTimeout(80);assert.equal(await dial.count(),0);
 assert.equal(await page.evaluate(()=>document.activeElement.id),'outside');
 await run(59_000);assert.equal(state.poll,2);await run(1000);await run(3000);await dial.waitFor();
 await el('close').click();assert.equal(await dial.count(),0);assert.equal(state.loads,1);
});
await test('autofilled form requires confirmation', {lang:'fr',markup:'<form><input type=email name=email></form>'},async({state,changed,dial,run,page,el})=>{
 await page.evaluate(()=>document.querySelector('input').value='example@invalid.test');await changed();
 assert(!await el('clock').isVisible());await run(11_000);assert.equal(state.loads,1);
 await el('now').click();assert.match(await el('message').textContent(),/perdre/);assert.equal(state.loads,1);await el('later').click();
 assert.equal(await page.locator('input').inputValue(),'example@invalid.test');await el('now').click();await el('now').click();await page.waitForLoadState('load');assert.equal(state.loads,2);
});
await test('existing dialog, modal prevention', {markup:'<dialog id="other" open>modal</dialog>',lang:'en'},async({state,dial,run,page,el})=>{
 await run(60_000);await run(3000);assert.equal(await dial.count(),0); await page.evaluate(()=>{document.querySelector('dialog').close();window.addEventListener('liquidstack:before-reload',e=>{window.hit=e.detail.automatic;e.preventDefault()})});
 await run(2000);await dial.waitFor();await run(10_000);assert.equal(state.loads,1);assert.equal(await page.evaluate(()=>window.hit),true);assert.match(await el('message').textContent(),/in progress/);
});
for (const options of [{at:'/admin/articles'},{manual:true},{markup:'<p contenteditable>text</p>'},{markup:'<input value="test@invalid.test" type="email">'}]){
 await test('manual '+JSON.stringify(options), options,async({changed,run,el,state})=>{await changed();assert(!await el('clock').isVisible());await run(11_000);assert.equal(state.loads,1)});
}
await test('hidden tab stop / BFCache / no parallel checks',{slow:true},async({state,dial,run,page})=>{
 await page.evaluate(()=>{window.dispatchEvent(new PageTransitionEvent('pagehide',{persisted:true}))});await run(80_000);assert.equal(state.poll,0);
 await page.evaluate(()=>window.dispatchEvent(new PageTransitionEvent('pageshow',{persisted:true})));await run(100);
 await page.evaluate(()=>window.dispatchEvent(new Event('online')));await run(8000);assert.equal(state.poll,1);
 state.slow=false;await run(2000);assert.equal(await page.locator('script[src*="check.js"]').count(),0);
 await state.delayed.fulfill({body:'',contentType:'application/javascript'});await run(60_000);assert.equal(state.poll,2);
});
await test('public families route and hidden countdown',{at:'/es/familias',width:320},async({state,changed,dial,run,page,el})=>{
 await changed();assert.equal(await el('clock').innerText(),'10 s');

 await page.evaluate(()=>window.dispatchEvent(new PageTransitionEvent('pagehide',{persisted:true})));await run(20_000);
 await page.evaluate(()=>window.dispatchEvent(new PageTransitionEvent('pageshow',{persisted:true})));await run(3000);assert.equal(state.loads,1);
});
await test('files, operation, and dynamic contenteditable',{markup:'<div id="busy" aria-busy="true"></div><input id="upload" type=file>'},async({state,run,dial,el,page})=>{
 await run(60000);await run(3000);assert.equal(await dial.count(),0);await page.locator('#busy').evaluate(e=>e.remove());await run(2000);await dial.waitFor();
 await page.locator('#upload').setInputFiles({name:'sample.txt',mimeType:'text/plain',buffer:Buffer.from('x')});
 await run(12000);assert.equal(state.loads,1);await el('now').click();assert.match(await el('message').textContent(),/sin guardar/);
});
await test('disabled sessionStorage no automatic reload',{at:'/en/home'},async({page,state,changed,run,el})=>{
 await page.evaluate(()=>Object.defineProperty(window,'sessionStorage',{get:()=>{throw Error('disabled')}}));
 await changed();assert(!await el('clock').isVisible());await run(12_000);assert.equal(state.loads,1);
});
for (const [lang, primary, expected, title] of [
 ['', 'eu', 'eu', 'Eguneratzea prest dago'],
 ['EU-es', 'es', 'eu', 'Eguneratzea prest dago'],
 ['es_ES', 'eu', 'es', 'Hay una actualización disponible'],
 ['', 'fr', 'fr', 'Une mise à jour est disponible'],
 ['unknown', 'en', 'en', 'An update is available']
]) {
 await test('page '+lang+' / primary '+primary,{lang,primary},async({changed,dial,el})=>{
  await changed();
  assert.equal(await dial.getAttribute('lang'),expected);
  assert.equal(await el('title').innerText(),title);
 });
}
assert.deepEqual(errors,[]);
}finally {await browser.close();}
