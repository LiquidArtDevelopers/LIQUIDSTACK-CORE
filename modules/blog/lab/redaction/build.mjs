import {build} from 'esbuild';
import {copyFile, mkdir} from 'node:fs/promises';
import {fileURLToPath} from 'node:url';

const root = new URL('./',import.meta.url);
const out = new URL('./dist/',root);
await mkdir(out,{recursive:true});
await build({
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
