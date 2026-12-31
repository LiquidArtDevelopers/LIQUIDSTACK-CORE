// El estudio solo trabaja con el dispositivo y con archivos locales. Cada toma
// e importación produce el mismo WAV PCM16, mono, a 24 kHz, sin metadatos.
const RATE = 24000;
const MAX_FILE = 64 * 1024 * 1024;
const MUSIC = new Set(['news', 'warm', 'mystery']);

function frameLimit(seconds) {
    const frames = Math.floor(seconds * RATE);
    if (!Number.isSafeInteger(frames) || frames < 1 || frames > (0xffffffff - 36) / 2) {
        throw new RangeError('duration');
    }
    return frames;
}

function wave(chunks) {
    const bytes = chunks.reduce((total, chunk) => total + chunk.byteLength, 0);
    if (!bytes) return null;
    const header = new DataView(new ArrayBuffer(44));
    const write = (at, text) => [...text].forEach((ch, index) => header.setUint8(at + index, ch.charCodeAt(0)));
    write(0, 'RIFF');
    header.setUint32(4, bytes + 36, true);
    write(8, 'WAVEfmt ');
    header.setUint32(16, 16, true);
    header.setUint16(20, 1, true);
    header.setUint16(22, 1, true);
    header.setUint32(24, RATE, true);
    header.setUint32(28, RATE * 2, true);
    header.setUint16(32, 2, true);
    header.setUint16(34, 16, true);
    write(36, 'data');
    header.setUint32(40, bytes, true);
    return new Blob([header, ...chunks], { type: 'audio/wav' });
}

const EFFECTS = new Set(['horn','applause','crash','bell','birds','magic','camera','whistle','drum','train','scream','boo','rim','ouch','siren']);

// El catálogo local y sus licencias viven en sounds/sources.json. La botonera
// nunca envía las voces a una biblioteca externa.
export class StudioAudio {
    constructor({ onLevel = () => {}, onLimit = () => {}, onError = () => {} } = {}) {
        this.onLevel = onLevel;
        this.onLimit = onLimit;
        this.onError = onError;
        this.buffers = new Map();
        this.volume = {music: 0.22, effects: 0.55};
        this.playing = new Set();
        this.generation = this.bed = 0;
    }

    async context() {
        if (this.closed) throw new DOMException('disposed', 'AbortError');
        if (!this.ctx) {
            this.ctx = new AudioContext();
            this.bus = this.ctx.createGain();
            this.bus.connect(this.ctx.destination);
        }
        if (this.ctx.state !== 'running') await this.ctx.resume();
        return this.ctx;
    }

    async start(maxSeconds) {
        const frames = frameLimit(maxSeconds);
        if (this.take) throw new DOMException('busy', 'InvalidStateError');
        if (!navigator.mediaDevices?.getUserMedia || !window.AudioWorkletNode) {
            throw new DOMException('capture', 'NotSupportedError');
        }
        this.stopCues();
        const take = { chunks: [] };
        this.take = take;
        try {
            const ctx = await this.context();
            // Una preescucha puede estar terminando con un fundido. La nueva
            // toma nunca debe recoger la cola de ese sonido.
            this.bus.disconnect();
            this.bus = ctx.createGain();
            this.bus.connect(ctx.destination);
            this.module ??= ctx.audioWorklet.addModule(new URL('./pcm.js', import.meta.url));
            await this.module;
            if (this.take !== take) throw new DOMException('cancelled', 'AbortError');
            take.stream = await navigator.mediaDevices.getUserMedia({ audio: {
                channelCount: 1, echoCancellation: true, noiseSuppression: true
            } });
            if (this.take !== take) throw new DOMException('cancelled', 'AbortError');
            const track = take.stream.getAudioTracks()[0];
            if (!track || track.readyState !== 'live') throw new DOMException('microphone', 'NotReadableError');
            take.mic = ctx.createMediaStreamSource(take.stream);
            take.recorder = new AudioWorkletNode(ctx, 'studio-capture', {
                channelCount: 1, channelCountMode: 'explicit', outputChannelCount: [1],
                processorOptions: { rate: RATE, frames }
            });
            take.done = new Promise(resolve => { take.finish = resolve; });
            const interrupt = () => {
                if (this.take !== take || take.stopping || take.ended) return;
                this.release(take);
                this.onError(new DOMException('interrupted', 'NotReadableError'));
            };
            track.onended = interrupt;
            take.recorder.onprocessorerror = interrupt;
            take.recorder.port.onmessage = ({ data }) => {
                if (data.samples) {
                    take.chunks.push(data.samples);
                    this.onLevel(Math.sqrt(data.peak));
                }
                if (data.done) {
                    this.release(take);
                    if (data.limit && !take.stopping) this.onLimit();
                }
            };
            // Tanto voz como botonera llegan a la toma. Solo la botonera
            // llega al monitor, para evitar el retorno de la voz al altavoz.
            let input = take.recorder;
            if (ctx.sampleRate > RATE) {
                for (const q of [0.5412, 1.3066]) {
                    const filter = ctx.createBiquadFilter();
                    filter.type = 'lowpass';
                    filter.frequency.value = 10000;
                    filter.Q.value = 20 * Math.log10(q);
                    filter.connect(input);
                    input = filter;
                }
            }
            take.input = input;
            take.mic.connect(input);
            this.bus.connect(input);
            take.recorder.connect(ctx.destination);
        } catch (error) {
            this.release(take);
            if (this.take === take) this.take = null;
            throw error;
        }
    }

    release(take) {
        for (const track of take.stream?.getTracks() || []) track.stop();
        if (take.ended) return;
        take.ended = true;
        clearTimeout(take.timeout);
        take.mic?.disconnect();
        if (take.input) this.bus.disconnect(take.input);
        take.recorder?.disconnect();
        take.recorder?.port.close();
        take.finish?.();
        if (this.take === take) {
            this.stopCues();
            this.onLevel(0);
        }
    }

    async stop() {
        const take = this.take;
        if (!take || take.stopping) return null;
        take.stopping = true;
        if (take.recorder && !take.ended) {
            take.recorder.port.postMessage('finish');
            // Si el sistema suspende el dispositivo, recuperar todo lo ya recibido.
            take.timeout = setTimeout(() => this.release(take), 400);
            await take.done;
        } else this.release(take);
        if (this.take === take) this.take = null;
        return wave(take.chunks);
    }

    async importFile(file, maxSeconds) {
        const frames = frameLimit(maxSeconds);
        if (!file?.size || file.size > MAX_FILE) throw new RangeError('size');
        // decodeAudioData remuestrea a la frecuencia de este contexto.
        // Una importación no solicita acceso al micrófono ni activa los altavoces.
        const decoder = new OfflineAudioContext(1, 1, RATE);
        const audio = await decoder.decodeAudioData(await file.arrayBuffer());
        if (!audio.length || audio.length > frames) throw new RangeError('duration');
        const channels = Array.from({ length: audio.numberOfChannels }, (_, i) => audio.getChannelData(i));
        const samples = new Int16Array(audio.length);
        for (let i = 0; i < samples.length; i++) {
            let sum = 0;
            for (const channel of channels) sum += channel[i];
            samples[i] = Math.round(Math.max(-1, Math.min(1, sum / channels.length)) * 32767);
        }
        return wave([samples]);
    }

    setVolume(group, value) {
        if (!Object.hasOwn(this.volume, group) || !Number.isFinite(value)) return;
        this.volume[group] = Math.min(1, Math.max(0, value));
        for (const cue of this.playing) {
            if ((cue.music ? 'music' : 'effects') === group) {
                cue.gain.gain.setTargetAtTime(this.volume[group], this.ctx.currentTime, .02);
            }
        }
    }

    stopMusic() {
        this.bed++;
        for (const cue of this.playing) if (cue.music) this.endCue(cue);
    }

    async cue(key, loop = false) {
        const session = this.generation;
        const music = MUSIC.has(key);
        if (!music && !EFFECTS.has(key)) throw new TypeError('effect');
        const bed = music ? ++this.bed : 0;
        const ctx = await this.context();
        if (!this.buffers.has(key)) {
            const request = fetch('/podcast/sounds/' + key + '.wav').then(response => {
                if (!response.ok) throw new DOMException('sample', 'EncodingError');
                return response.arrayBuffer();
            }).then(raw => ctx.decodeAudioData(raw));
            this.buffers.set(key, request);
            request.catch(() => this.buffers.delete(key));
        }
        const buffer = await this.buffers.get(key);
        if (this.closed || session !== this.generation || (music && bed !== this.bed)) return;
        for (const cue of this.playing) {
            if (cue.key === key || (music && cue.music)) this.endCue(cue);
        }
        const effects = [...this.playing].filter(cue => !cue.music);
        if (!music && effects.length >= 3) this.endCue(effects[0]);
        const source = ctx.createBufferSource();
        source.buffer = buffer;
        source.loop = music && loop;
        const gain = ctx.createGain();
        gain.gain.value = this.volume[music ? 'music' : 'effects'];
        source.connect(gain).connect(this.bus);
        const cue = { key, source, gain, music };
        this.playing.add(cue);
        source.onended = () => {
            this.playing.delete(cue);
            source.disconnect();
            gain.disconnect();
        };
        source.start();
        return buffer.duration;
    }

    endCue(cue) {
        this.playing.delete(cue);
        const t = this.ctx.currentTime;
        const fade = cue.music ? 0.075 : 0.006;
        cue.gain.gain.setTargetAtTime(0, t, fade);
        cue.source.stop(t + fade * 6);
    }

    stopCues() {
        this.generation++;
        for (const cue of this.playing) this.endCue(cue);
    }

    dispose() {
        if (this.closed) return;
        this.closed = true;
        if (this.take) this.release(this.take);
        this.take = null;
        this.stopCues();
        this.buffers.clear();
        this.ctx?.close();
    }
}
