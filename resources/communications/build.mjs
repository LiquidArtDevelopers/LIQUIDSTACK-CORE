import {build} from 'esbuild';
import {readFileSync, writeFileSync, readdirSync} from 'node:fs';
const packages = new Set();
for (const [source,file,format] of [['index','editor','iife'],['water','hero05-water','esm']]) {
    const {metafile} = await build({
        metafile:true,
        entryPoints: [source+'.js'], bundle:true, platform:'browser', target:'es2021',
        minify:true, legalComments:'inline', format,
        outfile:'../../modules/webadmin/published/assets/communications/'+file+'.js'
    });
    for (const input of Object.keys(metafile.inputs)) {
        const name = input.match(/^node_modules\/(?:.*\/node_modules\/)?(?:@[\w-]+\/)?[\w-]+/u)?.[0];
        if (name) packages.add(name);
    }
}
const notices = [...packages].sort().map(directory => {
    const {name,version,license} = JSON.parse(readFileSync(directory+'/package.json','utf8'));
    const file = readdirSync(directory).find(f=>/^licen[sc]e(\..+)?$/i.test(f));
    const text=file ? readFileSync(directory+'/'+file,'utf8').replace(/\r\n/g,'\n').trim() : license;
    return name+' '+version+'\n'+text;
});
writeFileSync('NOTICES.txt',notices.join('\n\n----\n\n')+'\n');
