'use strict';

// node tests/Podcast/audio.cjs
// Chrome aislado. Solo recibe un WAV de silencio como dispositivo de prueba.
const assert = require('node:assert/strict');
const {createServer} = require('node:http');
const {join} = require('node:path');
const {tmpdir} = require('node:os');
const {mkdtemp, writeFile, readFile, unlink, rmdir} = require('node:fs/promises');
const {chromium} = require('playwright');

function wav(rate, channels, frames, value) {
    const bytes = frames * 2 * channels;
    const file = Buffer.alloc(44 + bytes);
    file.write('RIFF');
    file.writeUInt32LE(bytes + 36, 4);
    file.write('WAVEfmt ', 8);
    file.writeUInt32LE(16, 16);
    file.writeUInt16LE(1, 20);
    file.writeUInt16LE(channels, 22);
    file.writeUInt32LE(rate, 24);
    file.writeUInt32LE(rate * 2 * channels, 28);
    file.writeUInt16LE(2 * channels, 32);
    file.writeUInt16LE(16, 34);
    file.write('data', 36);
    file.writeUInt32LE(bytes, 40);
    for (let n = 0; n < frames; n++) for (let ch = 0; ch < channels; ch++) {
        file.writeInt16LE(value(n, ch), 44 + 2 * (n * channels + ch));
    }
    return file;
}

async function run() {
    const dir = await mkdtemp(join(tmpdir(), 'podcast-qa-'));
    const mic = join(dir, 'silence.wav');
    const example = wav(44100, 2, 44100, (i, ch) => ch ? Math.round(16000 * Math.sin(i * 0.1)) : 0);
    const files = new Map([
        ['/', ['text/html', '<!doctype html><button>Record</button>']],
        ['/audio.js', ['text/javascript', await readFile(join(__dirname, '../../resources/podcast/ui/audio.js'))]],
        ['/pcm.js', ['text/javascript', await readFile(join(__dirname, '../../resources/podcast/ui/pcm.js'))]],
        ['/example.wav', ['audio/wav', example]]
    ]);
    const sources = require('../../resources/podcast/sounds/sources.json');
    assert.equal(Object.keys(sources).length,18);
    for (const key of Object.keys(sources)) {
        const path = '/podcast/sounds/' + key + '.wav';
        const sample = await readFile(join(__dirname, '../../resources/podcast', 'sounds', key + '.wav'));
        assert.equal(require('node:crypto').createHash('sha256').update(sample).digest('hex'),sources[key].sha256,key);
        assert.equal(sample.readUInt32LE(24),24000);
        assert.equal(sample.readUInt16LE(22),1);
        files.set(path, ['audio/wav', sample]);
    }
    const server = createServer((req, res) => {
        const file = files.get(req.url);
        if (!file) return res.writeHead(404).end();
        res.writeHead(200, {
            'Content-Type': file[0],
            'Content-Security-Policy': "default-src 'self'; connect-src 'self'; script-src 'self'; media-src 'self' blob:"
        }).end(file[1]);
    });
    let browser;
    try {
        await writeFile(mic, wav(48000, 1, 48000 * 3, () => 0));
        await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
        browser = await chromium.launch({channel: 'chrome', headless: true, args: [
            '--use-fake-device-for-media-stream', '--use-fake-ui-for-media-stream',
            '--use-file-for-fake-audio-capture=' + mic
        ]});
        const origin = 'http://127.0.0.1:' + server.address().port;
        const page = await browser.newPage();
        const external = [], errors = [];
        page.on('pageerror', e => errors.push(e.message));
        page.on('request', r => { if (!r.url().startsWith(origin + '/')) external.push(r.url()); });
        await page.goto(origin);
        await page.getByRole('button').press('Enter');
        await page.evaluate(async () => {
            const {StudioAudio} = await import('./audio.js');
            window.tracks = [];
            const open = navigator.mediaDevices.getUserMedia.bind(navigator.mediaDevices);
            navigator.mediaDevices.getUserMedia = async constraints => {
                const stream = await open(constraints);
                tracks.push(...stream.getTracks());
                return stream;
            };
            window.levels = [];
            window.limit = 0;
            window.errors = [];
            window.audio = new StudioAudio({
                onLevel: n => levels.push(n),
                onError: err => errors.push(err.name),
                onLimit() { limit++; window.last = audio.stop(); }
            });
            window.inspect = async blob => {
                const buffer = await blob.arrayBuffer();
                const samples = new Int16Array(buffer, 44);
                return {
                    type: blob.type, head: [...new Uint8Array(buffer, 0, 44)],
                    length: samples.length, peak: samples.reduce((m, n) => Math.max(m, Math.abs(n)), 0)
                };
            };
            window.rejects = promise => promise.then(() => 'accepted', err => err.name);
        });
        const imported = await page.evaluate(async () => {
            const blob = await (await fetch('/example.wav')).blob();
            return {
                wav: await inspect(await audio.importFile(blob, 1)),
                tooLong: await rejects(audio.importFile(blob, 0.5)),
                invalid: await rejects(audio.importFile(new Blob(['not audio']), 1)),
                tooBig: await rejects(audio.importFile({size: 67108865}, 1)),
                tracks: tracks.length
            };
        });
        assert.equal(imported.tracks, 0);
        assert.equal(imported.wav.type, 'audio/wav');
        assert.equal(imported.wav.length, 24000);
        assert.ok(imported.wav.peak > 7400 && imported.wav.peak < 8800);
        assert.equal(imported.tooLong, 'RangeError');
        assert.equal(imported.invalid, 'EncodingError');
        assert.equal(imported.tooBig, 'RangeError');
        assert.deepEqual(imported.wav.head, [...wav(24000, 1, 24000, () => 0).subarray(0,44)]);
        console.log('Importación estéreo 44,1 kHz a PCM16 mono 24 kHz. Duración, tamaño y formato.');
        const preview = await page.evaluate(async () => {
            const length = [];
            for (const key of ['horn','applause','crash','bell','birds','magic','camera','whistle','drum','train','news','warm','mystery','scream','boo','rim','ouch','siren']) {
                length.push(await audio.cue(key));
            }
            audio.stopCues();
            return {length, tracks: tracks.length, invalid: await rejects(audio.cue('other'))};
        });
        assert.ok(preview.length.every(s => s > 0));
        assert.equal(preview.tracks, 0);
        assert.equal(preview.invalid, 'TypeError');
        await page.waitForTimeout(100);
        const silent = await page.evaluate(async () => {
            await audio.start(2);
            const duplicate = await rejects(audio.start(2));
            await new Promise(resolve => setTimeout(resolve, 300));
            const result = await inspect(await audio.stop());
            return {result, duplicate, state: tracks[0].readyState, repeated: await audio.stop()};
        });
        assert.equal(silent.duplicate, 'InvalidStateError');
        assert.equal(silent.repeated, null);
        assert.equal(silent.state, 'ended');
        assert.ok(silent.result.length > 2000);
        assert.equal(silent.result.peak, 0);
        await page.evaluate(async () => {
            await audio.start(0.8);
            await audio.cue('horn');
        });
        await page.waitForFunction(() => window.last, undefined, {timeout: 3500});
        const mixed = await page.evaluate(async () => ({
            limit, result: await inspect(await last), levels, state: tracks.at(-1).readyState
        }));
        assert.equal(mixed.limit, 1);
        assert.equal(mixed.result.length, 19200);
        assert.ok(mixed.result.peak > 3000 && mixed.result.peak < 32767);
        assert.equal(mixed.state, 'ended');
        assert.ok(mixed.levels.every(v => v >= 0 && v <= 1));
        assert.ok(mixed.levels.some(v => v > 0.25));
        assert.equal(mixed.levels.at(-1), 0);
        const layers=await page.evaluate(async()=>{
            await audio.start(4);
            await audio.cue('mystery',true);
            audio.setVolume('music',0.15);
            const music=[...audio.playing].find(s=>s.music);
            await new Promise(resolve=>setTimeout(resolve,450));
            const background=music.gain.gain.value;
            await audio.cue('applause');
            const count=audio.playing.size;
            audio.stopMusic();
            const remains=[...audio.playing].map(c=>c.key);
            await new Promise(resolve=>setTimeout(resolve,500));
            const clip=new Int16Array(await (await audio.stop()).arrayBuffer(),44);
            const peak=bytes=>bytes.reduce((m,n)=>Math.max(m,Math.abs(n)),0);
            return {loop:music.source.loop,background,count,remains,bed:peak(clip.slice(0,8400)),end:peak(clip.slice(-8400))};
        });
        assert.ok(layers.loop&&Math.abs(layers.background-0.15)<0.001);
        assert.equal(layers.count,2);
        assert.deepEqual(layers.remains,['applause']);
        assert.ok(layers.bed>100&&layers.end>1000);
        console.log('Botonera, silencio, mezcla real con bocina, nivel, pausa, límite exacto y cierre de pistas.');
        const lifecycle = await page.evaluate(async () => {
            await audio.start(1);
            await audio.cue('news');
            await new Promise(resolve => setTimeout(resolve, 400));
            tracks.at(-1).dispatchEvent(new Event('ended'));
            const interrupted = await inspect(await audio.stop());
            await audio.start(1);
            audio.dispose();
            const cancelled = new (await import('./audio.js')).StudioAudio();
            const request = rejects(cancelled.start(1));
            await cancelled.stop();
            const result = await request;
            cancelled.dispose();
            navigator.mediaDevices.getUserMedia = async () => { throw new DOMException('denied','NotAllowedError'); };
            const denied = new (await import('./audio.js')).StudioAudio();
            const refused = await rejects(denied.start(1));
            denied.dispose();
            return {interrupted, errors, result, refused, closed: tracks.every(t => t.readyState === 'ended')};
        });
        assert.ok(lifecycle.interrupted.length > 0);
        assert.deepEqual(lifecycle.errors, ['NotReadableError']);
        assert.equal(lifecycle.result, 'AbortError');
        assert.equal(lifecycle.refused, 'NotAllowedError');
        assert.ok(lifecycle.closed);
        assert.deepEqual(external, []);
        assert.deepEqual(errors, []);
        console.log('Interrupción, cancelación, permiso denegado y cierre sin acceso al dispositivo real.');
    } finally {
        await browser?.close();
        server.close();
        await unlink(mic);
        await rmdir(dir);
    }
}

run().catch(error => { console.error(error); process.exitCode = 1; });
