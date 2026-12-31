'use strict';
const assert = require('node:assert/strict');
const path = require('node:path');
const {execFileSync} = require('node:child_process');
const {chromium} = require('playwright-core');
const index = execFileSync(process.env.PHP_BINARY || 'php', [path.join(__dirname, 'editor.php'), 'index'], {encoding:'utf8'});
const html = execFileSync(process.env.PHP_BINARY || 'php', [path.join(__dirname, 'editor.php')], {encoding:'utf8'});
(async()=>{
 const b=await chromium.launch({executablePath:process.env.CHROME_BIN,headless:true}), results=[];
 try{for(const width of [320,390,768,1440,2560]){
 const page=await b.newPage({viewport:{width,height:width<500?740:927},timezoneId:'Europe/Madrid',hasTouch:width<960});
 const errors=[],posts=[];page.on('pageerror',e=>errors.push(e.message));
 await page.route('**/*',async r=>{
  const q=r.request();
  if(q.url()==='https://calendar.test/index')return r.fulfill({body:index,contentType:'text/html'});
  if(q.url()==='https://calendar.test/editor')return r.fulfill({body:html,contentType:'text/html'});
  if(q.method()==='POST'&&q.url().endsWith('/calendar/events/save')){
   const data=Object.fromEntries(new URLSearchParams(q.postData()));posts.push(data);
   await new Promise(x=>setTimeout(x,230));
   let mock={status:422,body:{ok:false,message:'Revisa el enlace',field_errors:{'localizations.es.slug':'invalid'}}};
   if(posts.length===2)return r.abort('failed');
   if(posts.length===3)mock={status:409,body:{ok:false,message:'Se ha modificado en otra pestaña'}};
   if(posts.length===4)mock={status:403,body:{}};
   return r.fulfill({status:mock.status,contentType:'application/json',body:JSON.stringify(mock.body)});
  }
  return r.abort();
 });
 await page.goto('https://calendar.test/index');
 const positions = await page.locator('.calendarAdmin-search :is(input, button, a)').evaluateAll(els =>
    els.map(el => ({x: el.offsetLeft, y: el.offsetTop, w: el.offsetWidth})));
 assert.equal(positions.length, 3);
 const [search, find, add] = positions;
 assert(Math.abs(search.y - find.y) <= 5, 'Search action should align with its input');
 if (width <= 576) {
    assert.equal(search.x, add.x);
    assert.equal(find.x + find.w, add.x + add.w);
    assert(add.y > find.y);
 }
 assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth-window.innerWidth),0);
 await page.goto('https://calendar.test/editor');
 const f=page.locator('form[data-calendar-event-form]'),input=name=>f.locator('[name="'+name+'"]');
 const full=input('all_day'),start=input('starts_local'),end=input('ends_local'),mode=input('end_mode');
 const repeat=f.locator('.calendarAdmin-recurrencePanel'),freq=input('recurrence[frequency]'),until=input('recurrence[until]'),count=input('recurrence[count]'),title=input('localizations[es][title]');
 const data=()=>f.evaluate(form=>Object.fromEntries(new FormData(form)));
 const fit=async()=>assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth-window.innerWidth),0);
 await fit();
 if (width < 960) {
   assert(await title.evaluate(e=>parseFloat(getComputedStyle(e).fontSize)>=16),'Tactile event fields must not cause zoom on focus');
   const summaries=f.locator(':is(.calendarAdmin-timezone,.calendarAdmin-contact) > summary');
   assert(await summaries.count()>0);
   assert(await summaries.evaluateAll(els=>els.every(e=>e.offsetHeight>=44)),'Event options need room for taps');
 }
 const state = f.locator('[data-calendar-dirty-status]');
 const initial = await state.textContent();
 await full.check();
 assert.equal(await state.textContent(), 'Cambios sin guardar');
 await full.uncheck();
 assert.equal(await state.textContent(), initial);
 await mode.selectOption('unknown');assert(await end.isHidden());await full.check();assert(await mode.isHidden());assert.equal(await start.getAttribute('type'),'date');assert.equal(await end.inputValue(),'2030-02-05');assert.equal((await data()).ends_local,'2030-02-06T00:00');
 await full.uncheck();assert.equal(await mode.inputValue(),'unknown');assert.equal(await start.inputValue(),'2030-02-05T17:30');await mode.selectOption('known');assert.equal(await end.inputValue(),'2030-02-05T19:30');
 await end.fill('2030-02-05T17:30');assert(await end.evaluate(e=>e.validity.valid));
 await end.fill('2030-02-05T11:40');assert(await end.evaluate(e=>!e.validity.valid));
 await full.check();await start.fill('2030-03-31');assert.equal(await end.inputValue(),'2030-03-31');assert.equal((await data()).ends_local,'2030-04-01T00:00');
 await end.fill('2030-04-02');assert.equal((await data()).ends_local,'2030-04-03T00:00');
 await repeat.locator('summary').first().click();await freq.selectOption('weekly');
 await input('recurrence[weekdays][]').first().check();
 await count.fill('501');await freq.selectOption('none');assert.equal((await data())['recurrence[count]'],undefined);assert(await f.evaluate(e=>e.checkValidity()));
 await freq.selectOption('monthly');assert.equal((await data())['recurrence[weekdays][]'],undefined);
 await count.fill('4');await until.fill('2030-05-01');assert(await until.evaluate(e=>!e.validity.valid));
 await count.fill('');assert(await until.evaluate(e=>e.validity.valid));await until.fill('2030-01-01');assert(await until.evaluate(e=>!e.validity.valid));await until.fill('2030-05-01');
 await title.fill('');assert(await title.evaluate(e=>!e.validity.valid));await title.fill('Acto deportivo · proba '+width);
 await start.scrollIntoViewIfNeeded();await fit();
 const exception=page.locator('.calendarAdmin-exception > form');
 const original=exception.locator('[name=occurrence_key]');
 await original.fill('2030-02-06T17:30');
 await exception.locator('[type=submit]').click();
 assert(await page.locator('.calendarAdmin-exception details[open] summary').isVisible());
 assert.equal(await exception.locator('[value=restore]').count(),0);
 assert.equal(posts.length,0);
 const chooser=f.locator('[data-calendar-category-choices] input');await chooser.last().check();assert.equal((await f.evaluate(e=>new FormData(e).getAll('category_ids[]'))).filter(Boolean).length,2);
 for(let kind of ['categories','venues','organizers']){
   await f.locator('[data-calendar-directory-open="'+kind+'"]').click();const d=page.locator('dialog[open]');assert(await d.isVisible());await page.keyboard.press('Escape');await d.waitFor({state:'hidden'});assert.equal(await title.inputValue(),'Acto deportivo · proba '+width);
 }
 const save=f.locator('button[type=submit]');await save.dblclick();await f.locator('[role=alert]').first().waitFor({timeout:4000});
 assert.equal(posts.length,1);assert.equal(posts[0].ends_local,'2030-04-03T00:00');assert.equal(posts[0].starts_local,'2030-03-31T00:00');
 assert(await input('localizations[es][slug]').evaluate(e=>e===document.activeElement));
 for(let n=2;n<=4;n++){
  await save.click();await page.waitForFunction(()=>!document.querySelector('form[data-calendar-event-form][aria-busy]'));
  assert.equal(posts.length,n);assert(await save.isEnabled());assert.equal(await title.inputValue(),'Acto deportivo · proba '+width);
 }
 await fit();assert.deepEqual(errors,[]);results.push({width,ok:true,posts:posts.length,errors});console.log(width,'ok');
 await page.close();
 }}finally{await b.close()}
})().catch(e=>{console.error(e);process.exitCode=1});
