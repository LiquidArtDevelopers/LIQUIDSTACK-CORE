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
        await click('[data-go=avisos]');
        await query(active+'input').first().fill('Ordutegi aldaketa');
        await query(active+'textarea').fill('Bihar goizean.');
        await click('[data-notice-icon=clock]');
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
        await click(dialog+'[data-save-post]');
        await query(dialog+'[data-remove-post]').waitFor();
        await click(dialog+'[data-close]');
        await click('[data-go=correo]');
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
        await click('[data-go=prueba]');
        await query('[name=cx-audience][value="3"]').check();
        await query('[data-other-email]').fill('outside@example.test, review@example.test; outside@example.test');
        await query('[data-other-email]').blur();
        await query('[data-total]').filter({hasText:'2'}).waitFor();
        await click('[data-continue]');
        await click('[data-continue]');
        await query('[data-review] article').first().waitFor();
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
        assert.deepEqual(errors,[]);
        await capture(run);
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
