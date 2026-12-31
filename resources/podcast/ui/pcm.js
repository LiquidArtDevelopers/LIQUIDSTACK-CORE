// Procesador privado del estudio. La única salida audible son los efectos que
// el editor conecta aparte. Aquí no se copia nunca el micrófono a la salida.
class StudioCapture extends AudioWorkletProcessor {
    constructor({ processorOptions: { rate, frames } }) {
        super();
        this.rate = rate;
        this.remaining = frames;
        this.blockSize = Math.round(rate / 20);
        this.phase = this.previous = this.size = this.peak = 0;
        this.closed = false;
        this.block = new Int16Array(this.blockSize);
        this.port.onmessage = () => this.finish(false);
    }

    flush() {
        if (!this.size) return;
        const samples = this.block.subarray(0, this.size);
        this.port.postMessage({ samples, peak: this.peak }, [samples.buffer]);
        this.size = this.peak = 0;
        this.block = new Int16Array(this.blockSize);
    }

    finish(limit) {
        if (this.closed) return;
        this.closed = true;
        this.flush();
        this.port.postMessage({ done: true, limit });
    }

    process(inputs) {
        if (this.closed) return false;
        const input = inputs[0][0];
        if (!input) return true;
        // El filtro antialias se aplica antes de entrar al worklet. El acumulador
        // entero permite conservar la duración también en equipos a 44,1 kHz.
        for (let i = 0; i < input.length; i++) {
            const x = input[i];
            while (this.phase <= 0) {
                let sample = x + (x - this.previous) * this.phase / this.rate;
                // Limitar picos de la suma de voz y efectos sin comprimir la voz normal.
                const level = Math.abs(sample);
                if (level > 0.75) sample = Math.sign(sample) * (0.75 + 0.25 * Math.tanh(4 * (level - 0.75)));
                this.peak = Math.max(this.peak, Math.abs(sample));
                this.block[this.size++] = Math.round(sample * 32767);
                if (--this.remaining === 0) {
                    this.finish(true);
                    return false;
                }
                if (this.size === this.blockSize) this.flush();
                this.phase += sampleRate;
            }
            this.previous = x;
            this.phase -= this.rate;
        }
        return true;
    }
}

registerProcessor('studio-capture', StudioCapture);
