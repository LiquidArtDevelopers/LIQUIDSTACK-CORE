// Requires Playwright + Chrome. All HTTP and queue data stays inside an isolated, disposable workspace.
const assert = require('node:assert/strict');
const {chromium} = require('playwright');
const {spawn,execFile} = require('node:child_process');
const {promisify}=require('node:util');
const fs = require('node:fs/promises');
const crypto = require('node:crypto');
const path = require('node:path');
const os = require('node:os');
const net = require('node:net');
const {once} = require('node:events');
// Accept only the two synthetic accounts and hold envelopes in memory. Never relay.
async function capture(run) {
    const messages=new Map();
    const smtp=net.createServer(socket=>{
        let buffer='', body=null, recipient='';
        socket.setEncoding('utf8');
        socket.setTimeout(8000,()=>socket.destroy());
        socket.on('error',()=>socket.destroy());
        socket.write('220 localhost ESMTP\r\n');
        socket.on('data',chunk=>{
            buffer+=chunk;
            let at;
            while((at=buffer.indexOf('\r\n'))!==-1) {
                const line=buffer.slice(0,at);
                buffer=buffer.slice(at+2);
                if (body!==null) {
                    if (line!=='.') { body+=line+'\r\n'; continue; }
                    messages.set(recipient,body);
                    body=null;
                    socket.write('250 2.0.0 stored locally\r\n');
                } else if (/^(EHLO |HELO |MAIL FROM:|RSET)/.test(line)) socket.write('250 localhost\r\n');
                else if (/^RCPT TO:<member[01]@example\.test>$/.test(line)) {
                    recipient=line.split(/[<>]/)[1];
                    socket.write('250 OK\r\n');
                } else if (line==='DATA' && recipient) {
                    body='';
                    socket.write('354 write\r\n');
                } else if (line==='QUIT') socket.end('221 bye\r\n');
                else socket.write('550 refused\r\n');
            }
        });
    });
    smtp.listen(0,'127.0.0.1');
    await once(smtp,'listening');
    try {
        const {stdout}=await promisify(execFile)('php',[path.join(__dirname,'smtp.php')],{
            env:{...process.env,COMMUNICATIONS_UI_RUN:run,COMMUNICATIONS_TEST_PORT:String(smtp.address().port)},
            windowsHide:true,timeout:20000
        });
        assert.equal(stdout,'accepted');
        assert.equal(messages.size,2);
        for (const [index,lang] of ['eu','es'].entries()) {
            const message=messages.get('member'+index+'@example.test');
            assert.ok(message.includes('Subject: Subject '+lang));
            assert.ok(!message.includes('member'+(1-index)+'@example.test'));
            assert.match(message,/Content-Disposition: attachment/);
            assert.match(message,/application\/pdf/);
            assert.match(message,/Content-ID: <[a-f0-9]{32}@inline>/);
            assert.match(message,/Agur!/);
        }
    } finally { smtp.close(); }
}

(async()=>{
    const run = crypto.randomBytes(12).toString('hex');
    const listener = net.createServer().listen(0,'127.0.0.1');
    await once(listener,'listening');
    const address = '127.0.0.1:'+listener.address().port;
    listener.close();
    const url = 'http://'+address+'/admin/communications';
    const root = path.join(os.tmpdir(),'communications-ui-'+run);
    const server = spawn('php',['-S',address,path.join(__dirname,'router.php')],{
        cwd: __dirname, windowsHide:true, env: {...process.env,COMMUNICATIONS_UI_RUN:run}
    });
    let log='';
    server.stderr.on('data',msg=>{log+=msg;});
    let browser;
    let page;
    const errors=[];
    try {
        browser = await chromium.launch({channel:'chrome',headless:true});
        page = await browser.newPage({extraHTTPHeaders:{'X-UI-Test':run},viewport:{width:1440,height:960}});
        page.setDefaultTimeout(12000);
        page.on('pageerror',err=>{errors.push(err.message);console.error(err.stack);});
        page.on('response',async r=>{
            if (r.status()>=400 && !r.url().includes('favicon')) {
                console.error(r.url(),r.status(),(await r.text().catch(()=>'')).slice(0,200));
            }
        });
        page.on('console',msg=>{if(msg.type()==='error')console.error(msg.text().slice(0,160));});
        const query = selector=>page.locator(selector);
        const click = selector=>query(selector).click();
        const response = await page.goto(url);
        assert.equal(response.status(),200);
        const dialog = 'dialog[open] ';
        const png={name:'picture.png',mimeType:'image/png',buffer:Buffer.from(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=','base64')};
        const insertImage=async (button)=>{
            await click(button);
            await query('.compose-dialog [type=file]').setInputFiles(png);
            await query('.compose-dialog [name=detail]').fill('Irudia');
            await click('.compose-dialog [type=submit]');
        };
        const active = dialog+'[data-version]:visible ';
        const trail = () => page.evaluate(() => history.state.commPreview);
        const layer = name => query('dialog[open][data-layer='+name+']:not([data-morphing])').waitFor();
        const ignoreHiddenCard = async () => {
            const before = await trail();
            await query('[data-go=pieza]').evaluate(button => button.click());
            assert.deepEqual(await trail(),before);
        };
        const preview = async (kind,title) => {
            await click(dialog+'[data-go=lectura]');
            await layer('lectura');
            const reader = query('[data-reader]');
            await reader.selectOption({index:2}); // Cuenta sin permiso.
            await query('[data-denied]').waitFor();
            await ignoreHiddenCard();
            await reader.selectOption({index:0});
            await click(dialog+'[data-go=pieza]');
            await layer('pieza');
            assert.equal(await query('[data-private] h3').innerText(),title);
            await click(dialog+'[data-back]');
            await layer('lectura');
            await page.goForward();
            await layer('pieza');
            assert.deepEqual(await trail(),[kind,'lectura','pieza']);
            await page.goBack();
            await layer('lectura');
            await click(dialog+'[data-back]');
            await layer(kind);
            assert.equal(await query(active+'input').first().inputValue(),title);
        };
        // An older tab may have recorded a preview without its source editor.
        await ignoreHiddenCard();
        await page.evaluate(() => history.replaceState({commPreview:['pieza']},''));
        await page.reload();
        assert.deepEqual(await trail(),[]);
        await page.evaluate(() => {
            history.pushState({commPreview:['correo','pieza']},'','#correo');
            history.pushState({commPreview:[]},'','#test');
        });
        await page.goBack();
        await page.waitForFunction(() => !location.hash && history.state?.commPreview?.length===0);
        assert.equal(await query('dialog[open]').count(),0);
        await click('[data-go=avisos]');
        await query(active+'input').first().fill('Ordutegi aldaketa');
        await query(active+'textarea').fill('Bihar goizean.');
        await click('[data-notice-icon=clock]');
        await preview('avisos','Ordutegi aldaketa');
        await click(dialog+'[data-save-post]');
        await query(dialog+'[data-remove-post]').waitFor();
        await click(dialog+'[data-close]');
        await click('[data-go=noticias]');
        await query(active+'input').first().fill('Azken berriak');
        await query(active+'.tiptap').fill('Liburutegi berria');
        await insertImage('[data-cover]');
        await query('[data-cover] img').waitFor();
        await insertImage(active+'[data-tool=image]');
        await query(active+'.tiptap img').waitFor();
        await preview('noticias','Azken berriak');
        assert.ok(await query(dialog+'input:visible').evaluateAll(fields=>fields.length===2 && fields.every(field=>{
            const frame=field.closest('dialog').getBoundingClientRect();
            const bounds=field.getBoundingClientRect();
            return bounds.left>=frame.left && bounds.right<=frame.right;
        })));
        await click(dialog+'[data-save-post]');
        await query(dialog+'[data-remove-post]').waitFor();
        await click(dialog+'[data-go=lectura]');
        await click(dialog+'[data-go=pieza]');
        await page.reload();
        await layer('pieza');
        assert.deepEqual(await trail(),['noticias','lectura','pieza']);
        await click(dialog+'[data-back]');
        await layer('lectura');
        await page.goBack();
        await layer('noticias');
        await click(dialog+'[data-close]');
        await click('[data-go=correo]');
        await ignoreHiddenCard();
        await click('[data-history]');
        await click('[data-go=registro]');
        await query('[data-events] li').waitFor();
        assert.match(await query('[data-events]').innerText(),/o…@example.test/);
        await click(dialog+'[data-back]');
        await click('[data-go=ajustes]');
        await click('[data-go=remitente]');
        await query('[data-sender] [name=name]').fill('Panel 2');
        await click('[data-sender] .webadminAction--primary');
        await query('[data-sender-result]').filter({hasText:'Cuenta guardada.'}).waitFor();
        await click(dialog+'[data-back]');
        let checks = 0;
        page.on('request',req=>{
            if (req.method()==='POST' && new URLSearchParams(req.postData()||'').get('action')==='check-mail') checks++;
        });
        const emptyTrial = async () => {
            await layer('redactor');
            assert.deepEqual(await trail(),['correo','ajustes','a']);
            assert.equal(await query('[name=cx-audience]:checked').inputValue(),'3');
            assert.equal(await query('[data-other-email]').inputValue(),'');
            assert.equal(await query('[data-others] button').count(),0);
            assert.equal(await query('[data-accounts] :checked').count(),0);
            assert.match(await query('[data-total]').innerText(),/^0\b/);
            for (const selector of ['[data-continue]','[data-step="1"]','[data-step="2"]']) {
                assert.equal(await query(selector).isDisabled(),true);
            }
            assert.equal(await query('[data-save]').isVisible(),false);
        };
        const oneAddress = async () => {
            await query('[data-other-email]').fill('probe@example.test');
            await query('[data-other-email]').press('Enter');
            await query('[data-total]').filter({hasText:/^1\b/}).waitFor();
        };
        await click('[data-go=prueba]');
        await emptyTrial();
        await oneAddress();
        await click('[data-continue]');
        await click('[data-previous]');
        await query('[data-others]').filter({hasText:'probe@example.test'}).waitFor();
        await click('[data-continue]');
        await page.reload();
        await emptyTrial();
        assert.equal(checks,0);
        await click('[data-previous]');
        await layer('ajustes');
        await click('[data-go=prueba]');
        await emptyTrial();
        await query('[data-other-email]').fill('outside@example.test, review@example.test; outside@example.test');
        await query('[data-other-email]').blur();
        await query('[data-total]').filter({hasText:'2'}).waitFor();
        await click('[data-continue]');
        await click('[data-continue]');
        await query('[data-review] article').first().waitFor();
        assert.equal(checks,1);
        await page.reload();
        await emptyTrial();
        assert.equal(checks,1);
        await oneAddress();
        await click(dialog+'[data-close]');
        await layer('ajustes');
        await click('[data-go=prueba]');
        await emptyTrial();
        await click(dialog+'[data-close]');
        await click('[data-go=firma]');
        await query('[data-signature] .tiptap').fill('Agur!');
        await insertImage('[data-signature] [data-tool=image]');
        await query('[data-signature] .tiptap img').waitFor();
        await query('[data-use-signature]').check();
        await click('[data-save-signature]');
        await query('[data-signature][data-revision="1"]').waitFor({state:'attached'});
        await click(dialog+'[data-back]');
        await click(dialog+'[data-back]');
        await click('[data-go=redactor]');
        await layer('redactor');
        assert.equal(await query('[name=cx-audience]:checked').inputValue(),'0');
        assert.match(await query('[data-total]').innerText(),/^2\b/);
        await click('[data-continue]');
        for (const lang of ['eu','es']) {
            await click(dialog+'[data-lang='+lang+']');
            await query(active+'input[type=text]').fill('Subject '+lang);
            await query(active+'.tiptap').fill('Body '+lang);
        }
        await insertImage(active+'[data-tool=image]');
        await query(active+'.tiptap img').waitFor();
        const pdf=Buffer.from('%PDF-1.4\n1 0 obj\n<< /Type /Catalog /Page 2 0 R >>\nendobj\n2 0 obj\n<< /Type /Page >>\nendobj\ntrailer << /Root 1 0 R >>\nstartxref\n9\n%%EOF\n');
        await query('#cx-files').setInputFiles([{name:'nota.pdf',mimeType:'application/pdf',buffer:pdf},png]);
        await query('.compose-files li').nth(1).waitFor();
        await click('[data-save]');
        await click('[data-continue]');
        await query('[data-review] article').first().waitFor();
        assert.equal(await query('[data-review] article').count(),2);
        await query('[data-accept]').check();
        await click('[data-continue]');
        await query('[data-layer=detalle][open] [data-reuse]:enabled').waitFor();
        assert.equal(await query('[data-detail-count]').textContent(),'2 destinatarios');
        assert.match(await query('[data-record-state]').innerText(),/El servidor ha aceptado 0 de 2/);
        assert.equal(await query('[data-record-files] a').count(),2);
        await click('[data-record-controls] form:has([name=action][value=pause]) button');
        await click('[data-record-controls] form:has([name=action][value=resume]) button');
        await query('[data-record-controls] form:has([name=action][value=pause]) button').waitFor();
        await click('[data-reuse]');
        await query('[data-copied]').waitFor();
        assert.match(await query('[data-total]').innerText(),/2/);
        await page.setViewportSize({width:390,height:844});
        assert.equal(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),true);
        await click('[data-save]');
        await query('[data-draft-count]').filter({hasText:'1'}).waitFor({state:'attached'});
        await page.context().addCookies([{name:'ls_wa_lang',value:'eu',url}]);
        await page.goto(url);
        await query('[data-ui=eu]').waitFor();
        assert.match(await query('[data-go=noticias]').innerText(),/Barneko albisteak/);
        await click('[data-go=correo]');
        await click('[data-history]');
        await click('[data-go=registro]');
        await query('[data-events] li').waitFor();
        assert.match(await query('[data-events]').innerText(),/gonbidapena/);
        await click(dialog+'[data-back]');
        await click('[aria-controls=cx-drafts]');
        await click('[data-resume]');
        await query('[data-total]').filter({hasText:'2'}).waitFor();
        assert.equal(await query('[name=cx-audience]:checked').inputValue(),'2');
        const draftId = await page.evaluate(()=>history.state.draft);
        await click(dialog+'[data-close]');
        await layer('correo');
        await click('[data-go=ajustes]');
        await click('[data-go=prueba]');
        await emptyTrial();
        await oneAddress();
        await click('[data-previous]');
        await layer('ajustes');
        await click(dialog+'[data-back]');
        await layer('correo');
        await click('[data-resume]');
        await query('[data-total]').filter({hasText:'2'}).waitFor();
        assert.equal(await page.evaluate(()=>history.state.draft),draftId);
        assert.equal(await query('[name=cx-audience]:checked').inputValue(),'2');
        assert.equal(await query('[data-accounts] :checked').count(),2);
        assert.equal(await query('[data-others] button').count(),0);
        await click('[data-continue]');
        assert.match(await query(active+'input[type=text]').inputValue(),/^Subject (eu|es)$/);
        await capture(run);
        // After the isolated SMTP capture, keep a single test job queued, never dispatched.
        await click(dialog+'[data-close]');
        await layer('correo');
        await click('[data-go=ajustes]');
        await click('[data-go=prueba]');
        await emptyTrial();
        await oneAddress();
        await click('[data-continue]');
        await click('[data-continue]');
        await query('[data-review] article').first().waitFor();
        await query('[data-accept]').check();
        await click('[data-continue]');
        await query('[data-layer=detalle][open] [data-reuse]:enabled').waitFor();
        assert.equal(await query('[data-detail-count]').textContent(),'Hartzaile bat');
        assert.match(await query('[data-record-state]').innerText(),/Zerbitzariak onartutakoak: 0 \/ 1/);
        assert.match(await query('[data-original-list]').textContent(),/probe@example\.test/);
        await click(dialog+'[data-back]');
        await layer('correo');
        assert.match(await query('[data-go=detalle]').first().innerText(),/Hartzaile bat/);
        await page.context().addCookies([{name:'ls_wa_lang',value:'es',url}]);
        await page.goto(url);
        await query('[data-ui=es]').waitFor();
        await click('[data-go=correo]');
        await layer('correo');
        const latest = query('[data-go=detalle]').first();
        assert.match(await latest.innerText(),/1 destinatario\b/);
        await latest.click();
        await query('[data-layer=detalle][open] [data-reuse]:enabled').waitFor();
        assert.equal(await query('[data-detail-count]').textContent(),'1 destinatario');
        assert.match(await query('[data-record-state]').innerText(),/El servidor ha aceptado 0 de 1/);
        assert.deepEqual(errors,[]);
        console.log('OK: private content, graphical signature, bilingual email, reviewed queue, historical reuse, mobile, EU/ES over local SMTP');
    } catch (e) {
        console.error(log.split('\n').filter(line=>!/Accepted|Closing/.test(line)).join('\n').slice(-1550));
        if(page) console.error(await page.evaluate(()=>[...document.querySelectorAll('dialog[open] img')].map(img=>[img.outerHTML,img.naturalWidth,img.clientWidth,img.clientHeight,getComputedStyle(img).display])));
        if(page) console.error((await page.locator('body').innerText().catch(()=>'' )).slice(-1000));
        throw e;
    } finally {
        if (browser) await browser.close();
        server.kill();
        await once(server,'exit').catch(()=>{});
        assert.equal(path.dirname(root),os.tmpdir());
        await fs.rm(root,{recursive:true,force:true});
    }
})().catch(err=>{console.error(err);process.exitCode=1;});
