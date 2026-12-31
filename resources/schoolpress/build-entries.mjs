import {cp} from 'node:fs/promises';
import {join} from 'node:path';
import {fileURLToPath} from 'node:url';

// Use the consumer's Vite. Each entry must be self-contained so a cached
// transitive import cannot mix the reader and studio from different releases.
export async function buildSchoolPressEntries(build, outDir) {
    const source = fileURLToPath(new URL('./ui/', import.meta.url));
    for (const name of ['ui', 'reader']) {
        await build({
            configFile: false,
            publicDir: false,
            build: {
                outDir,
                emptyOutDir: false,
                lib: {entry: join(source, name + '.js'), formats: ['es'], fileName: () => name + '.js'},
                rollupOptions: {output: {inlineDynamicImports: true}},
            },
        });
    }
    const spelling = fileURLToPath(new URL('./spell/', import.meta.url));
    await cp(spelling, join(outDir, 'spell'), {
        recursive: true,
        filter: file => !file.endsWith('.gitattributes'),
    });
}
