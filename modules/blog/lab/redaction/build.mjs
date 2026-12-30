import {build} from 'esbuild';
import {createHash} from 'node:crypto';
import {copyFile, mkdir, readFile, writeFile} from 'node:fs/promises';
import {fileURLToPath} from 'node:url';

const root = new URL('./',import.meta.url);
const out = new URL('./dist/',root);
await mkdir(out,{recursive:true});
const lock = JSON.parse(await readFile(new URL('package-lock.json',root),'utf8'));
const licenses = [];
for (const [path, dependency] of Object.entries(lock.packages)) {
    if (!path || dependency.dev) continue;
    const license = await readFile(new URL(path+'/LICENSE',root),'utf8');
    licenses.push(path.split('/').pop()+' '+dependency.version+'\n'+license.trim());
}
await build({
    banner:{js:'/*!\n'+licenses.join('\n\n').replaceAll('*/','* /')+'\n*/'},
    absWorkingDir:fileURLToPath(root),
    entryPoints:['editor.js'],
    format:'esm',
    bundle:true,
    minify:true,
    target:'es2022',
    legalComments:'inline',
    outfile:fileURLToPath(new URL('bundle.js',out))
});
for (const file of ['index.html','editor.css','picker.css']) {
    await copyFile(new URL(file,root),new URL(file,out));
}

// Publish the application shell only. No sample content, private data or runtime CDN.
if (process.argv.includes('--publish')) {
    const target = new URL('../../published/assets/redaction/',root);
    await mkdir(target,{recursive:true});
    let html = await readFile(new URL('index.html',out),'utf8');
    for (const name of ['bundle.js','editor.css','picker.css']) {
        const file = await readFile(new URL(name,out));
        const digest = createHash('sha256').update(file).digest('hex').slice(0,16);
        html = html.replace('"'+name+'"','"'+name+'?v='+digest+'"');
        await writeFile(new URL(name,target),file);
    }
    const policy = "default-src 'none'; script-src 'self'; style-src 'self'; connect-src 'self'; img-src 'self' blob: data:; frame-src https://www.youtube-nocookie.com; form-action 'none'; base-uri 'none'";
    html = html.replace('<html ', '<html data-webadmin-frame ')
        .replace('<title ','<meta http-equiv="Content-Security-Policy" content="'+policy+'">\n<title ');
    await writeFile(new URL('index.html',target),html);
    const bridge = new URL('../blog-redaction.js',target);
    const version = createHash('sha256').update(html).digest('hex').slice(0,16);
    const source = await readFile(bridge,'utf8');
    await writeFile(bridge,source.replace(/version:'[a-f0-9]+'/,"version:'"+version+"'"));
}
