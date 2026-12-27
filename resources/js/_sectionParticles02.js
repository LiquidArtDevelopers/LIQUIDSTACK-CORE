// [default, min, max, optional GLSL name]. A color uses [hex, optional GLSL name].
const controls = {
  blackHoleMass: [0.4, 0.1, 1.25, 'mass'],
  gravitationalLensing: [2.4, 0.5, 3, 'lensing'],
  dopplerStrength: [1, 0, 2],
  diskInnerRadius: [4.1, 2, 5, 'diskInner'],
  diskOuterRadius: [14.5, 6, 20, 'diskOuter'],
  diskBrightness: [5, 0.5, 5],
  diskTemperature: [50, 1, 50],
  temperatureFalloff: [5.22, 0.25, 15, 'tempFalloff'],
  diskEdgeSoftnessInner: [0.18, 0, 0.5, 'diskEdgeInner'],
  diskEdgeSoftnessOuter: [0.5, 0, 0.5, 'diskEdgeOuter'],
  turbulenceScale: [1.81, 0.1, 2],
  turbulenceStretch: [0.75, 0.1, 10],
  turbulenceSharpness: [7.4, 0.1, 10],
  diskRotationSpeed: [-8.7, -20, 20],
  turbulenceCycleTime: [5, 5, 30],
  turbulenceLacunarity: [3, 1.2, 4, 'turbLacunarity'],
  turbulencePersistence: [0.8, 0.1, 0.98, 'turbPersistence'],
  starsEnabled: [true],
  starBackgroundColor: ['#020816', 'starBgColor'],
  starDensity: [0.1, 0.004, 0.18],
  starSize: [1.2, 0.6, 2.5],
  starBrightness: [0.1, 0.05, 3],
  starDrift: [0.04, -1.5, 1.5],
  nebulaEnabled: [true],
  nebula1Scale: [2, 0.5, 10],
  nebula1Density: [0.5, -1, 1],
  nebula1Brightness: [0.08, 0, 1],
  nebula1Color: ['#113844'],
  nebula2Scale: [5.5, 0.5, 12],
  nebula2Density: [0.05, -1, 1],
  nebula2Brightness: [0.21, 0, 1],
  nebula2Color: ['#1b214a'],
  bloomStrength: [0.68, 0, 3],
  bloomRadius: [0.2, 0, 1],
  bloomThreshold: [0.4, 0, 1],
  stepSize: [1, 0.2, 3],
  lensChroma: [0.16, 0, 1, 'chromatic'],
  holeX: [0.68, 0.08, 0.92],
  holeY: [0.52, 0.08, 0.92],
  mouseInfluence: [0.06, 0, 0.2],
};

const mounted = new WeakMap();
const selector = '[data-section-particles02]';
const clamp = (value, min, max) => Math.min(max, Math.max(min, value));

// Resolve a fresh owner after a partial page update. A previous disposer cannot
// tear down its successor, even when both were initialized against the same root.
export default function initSectionParticles02(scope = document) {
  const roots = scope.matches?.(selector) ? [scope] : Array.from(scope.querySelectorAll(selector));
  const instances = roots.map((root) => {
    mounted.get(root)?.();
    const canvas = root.querySelector('[data-section-particles02-canvas]');
    const button = root.querySelector('[data-section-particles02-playback]');
    if (!canvas || !button) return null;
    const dispose = mount(root, canvas, button);
    mounted.set(root, dispose);
    return dispose;
  });
  return () => instances.splice(0).forEach((dispose) => dispose?.());
}

if (import.meta.hot) {
  import.meta.hot.dispose(() => document.querySelectorAll(selector).forEach((root) => mounted.get(root)?.()));
}

function settingsFor(root) {
  const values = {};
  for (const [name, [fallback, min, max]] of Object.entries(controls)) {
    const raw = root.dataset['bh' + name[0].toUpperCase() + name.slice(1)]?.trim() ?? '';
    if (typeof fallback === 'boolean') {
      values[name] = !['0', 'false', 'no'].includes(raw.toLowerCase());
    } else if (typeof fallback === 'string') {
      let hex = (/^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/i.test(raw) ? raw : fallback).slice(1);
      if (hex.length === 3) hex = hex.replace(/./g, '$&$&');
      values[name] = hex.match(/../g).map((part) => parseInt(part, 16) / 255);
    } else {
      const n = Number(raw);
      values[name] = raw && Number.isFinite(n) ? clamp(n, min, max) : fallback;
    }
  }
  return values;
}

function mount(root, canvas, button) {
  const settings = settingsFor(root);
  const [pause, play] = button.children;
  const hasControls = Boolean(pause?.textContent.trim() && play?.textContent.trim());
  const motion = window.matchMedia('(prefers-reduced-motion: reduce)');
  const events = new AbortController();
  const options = { signal: events.signal, passive: true };
  const camera = { yaw: Math.PI / 2, pitch: -0.245 };
  let paused = motion.matches || !hasControls;
  let manuallyPaused = false;
  let visible = false;
  let destroyed = false;
  let drag = null;
  let frame = null;
  let lastTime = null;
  let elapsed = 0;
  let renderer = null;
  let viewport;
  let resize;
  root.classList.remove('sectionParticles02--fallback');

  function stop() {
    if (frame !== null) cancelAnimationFrame(frame);
    frame = null;
    lastTime = null;
    drag = null;
  }

  function dispose() {
    if (destroyed) return;
    destroyed = true;
    mounted.delete(root);
    stop();
    events.abort();
    viewport?.disconnect();
    resize?.disconnect();
    button.hidden = true;
    canvas.hidden = true;
    renderer?.destroy();
    renderer = null;
  }

  function fallback() {
    dispose();
    root.classList.add('sectionParticles02--fallback');
  }

  function render(now) {
    frame = null;
    if (destroyed || paused || !visible || document.hidden) return;
    // Keep shader time frozen while paused or off screen. Limit GPU work to 30 fps.
    if (lastTime === null || now - lastTime >= 1000 / 30 - 1) {
      if (lastTime !== null) elapsed += clamp(now - lastTime, 0, 100) / 1000;
      lastTime = now;
      renderer.draw(elapsed, camera);
    }
    frame = requestAnimationFrame(render);
  }

  function sync() {
    if (destroyed) return;
    stop();
    if (!visible || document.hidden) return;
    const { width, height } = root.getBoundingClientRect();
    if (!(width > 0 && height > 0)) return;
    try {
      renderer ??= createRenderer(canvas, settings);
      renderer.resize(width, height);
      renderer.draw(elapsed, camera);
    } catch {
      fallback();
      return;
    }
    canvas.hidden = false;
    if (hasControls) {
      button.hidden = false;
      play.hidden = !paused;
      pause.hidden = paused;
    }
    if (!paused) frame = requestAnimationFrame(render);
  }

  button.addEventListener('click', () => {
    if (!hasControls) return;
    paused = !paused;
    manuallyPaused = paused;
    sync();
  }, options);
  motion.addEventListener('change', () => {
    paused = motion.matches || manuallyPaused || !hasControls;
    sync();
  }, options);
  document.addEventListener('visibilitychange', sync, options);
  canvas.addEventListener('webglcontextlost', fallback, options);

  // The decoration never captures a pointer or suppresses native page gestures.
  canvas.addEventListener('pointerdown', (event) => {
    if (event.button !== 0 || !settings.mouseInfluence || paused || !visible) return;
    drag = { id: event.pointerId, x: event.clientX, y: event.clientY };
  }, options);
  canvas.addEventListener('pointermove', (event) => {
    if (!drag || drag.id !== event.pointerId) return;
    const sensitivity = settings.mouseInfluence * 0.045;
    camera.yaw -= (event.clientX - drag.x) * sensitivity;
    camera.pitch = clamp(camera.pitch - (event.clientY - drag.y) * sensitivity, -1.16, 1.16);
    drag.x = event.clientX;
    drag.y = event.clientY;
  }, options);
  for (const type of ['pointerup', 'pointercancel', 'pointerleave']) {
    canvas.addEventListener(type, () => { drag = null; }, options);
  }

  // With no visibility observer the static CSS background stays in place.
  if (typeof IntersectionObserver !== 'undefined') {
    viewport = new IntersectionObserver((entries) => {
      visible = entries[entries.length - 1].isIntersecting;
      sync();
    });
    viewport.observe(root);
    if (typeof ResizeObserver !== 'undefined') {
      resize = new ResizeObserver(sync);
      resize.observe(root);
    } else {
      window.addEventListener('resize', sync, options);
    }
  }
  return dispose;
}

function createRenderer(canvas, settings) {
  const gl = canvas.getContext('webgl', {
    alpha: false, antialias: false, depth: false, stencil: false, powerPreference: 'low-power',
  });
  if (!gl) throw new Error('WebGL unavailable');

  const shaders = [];
  let program;
  let buffer;
  function destroy() {
    shaders.splice(0).forEach((shader) => gl.deleteShader(shader));
    gl.useProgram(null);
    gl.bindBuffer(gl.ARRAY_BUFFER, null);
    if (buffer) gl.deleteBuffer(buffer);
    if (program) gl.deleteProgram(program);
    // A lost context cannot be reused on immediate reinitialization.
    const extension = gl.getExtension('WEBGL_lose_context');
    if (extension || gl.isContextLost()) {
      canvas.hidden = true;
      canvas.replaceWith(canvas.cloneNode(false));
      extension?.loseContext();
    }
  }

  try {
    program = gl.createProgram();
    if (!program) throw new Error('WebGL program unavailable');
    for (const [type, source] of [[gl.VERTEX_SHADER, VERTEX_SHADER], [gl.FRAGMENT_SHADER, FRAGMENT_SHADER]]) {
      const shader = gl.createShader(type);
      if (!shader) throw new Error('Shader unavailable');
      shaders.push(shader);
      gl.shaderSource(shader, source);
      gl.compileShader(shader);
      if (!gl.getShaderParameter(shader, gl.COMPILE_STATUS)) throw new Error('Shader compilation failed');
      gl.attachShader(program, shader);
    }
    gl.linkProgram(program);
    if (!gl.getProgramParameter(program, gl.LINK_STATUS)) throw new Error('Shader link failed');
    for (const shader of shaders.splice(0)) {
      gl.detachShader(program, shader);
      gl.deleteShader(shader);
    }
    gl.useProgram(program);
    buffer = gl.createBuffer();
    if (!buffer) throw new Error('WebGL buffer unavailable');
    gl.bindBuffer(gl.ARRAY_BUFFER, buffer);
    gl.bufferData(gl.ARRAY_BUFFER, new Float32Array([-1, -1, 3, -1, -1, 3]), gl.STATIC_DRAW);
    const position = gl.getAttribLocation(program, 'a_pos');
    gl.enableVertexAttribArray(position);
    gl.vertexAttribPointer(position, 2, gl.FLOAT, false, 0, 0);

    const uniform = (name) => gl.getUniformLocation(program, 'u_' + name);
    const resolution = uniform('res');
    const time = uniform('time');
    const yaw = uniform('camYaw');
    const pitch = uniform('camPitch');
    gl.uniform2f(uniform('bhCenter'), settings.holeX, settings.holeY);
    gl.uniform1f(uniform('camRadius'), clamp(20.62 * settings.diskOuterRadius / 14.5, 18, 48));
    for (const [name, value] of Object.entries(settings)) {
      if (['holeX', 'holeY', 'mouseInfluence'].includes(name)) continue;
      if (Array.isArray(value)) gl.uniform3f(uniform(controls[name][1] ?? name), ...value);
      else gl.uniform1f(uniform(controls[name][3] ?? name), Number(value));
    }

    return {
      destroy,
      resize(width, height) {
        const ratio = Math.min(window.devicePixelRatio || 1, 1.5, 2048 / Math.max(width, height),
          Math.sqrt(480000 / (width * height)));
        const w = Math.max(1, Math.floor(width * ratio));
        const h = Math.max(1, Math.floor(height * ratio));
        if (canvas.width !== w) canvas.width = w;
        if (canvas.height !== h) canvas.height = h;
        gl.viewport(0, 0, w, h);
        gl.uniform2f(resolution, w, h);
      },
      draw(seconds, camera) {
        gl.uniform1f(time, seconds);
        gl.uniform1f(yaw, camera.yaw);
        gl.uniform1f(pitch, camera.pitch);
        gl.drawArrays(gl.TRIANGLES, 0, 3);
      },
    };
  } catch (error) {
    destroy();
    throw error;
  }
}

const VERTEX_SHADER = `
attribute vec2 a_pos;
void main() {
  gl_Position = vec4(a_pos, 0.0, 1.0);
}
`;

const FRAGMENT_SHADER = `
precision highp float;

uniform float u_time;
uniform vec2 u_res;
uniform vec2 u_bhCenter;
uniform float u_lensing;
uniform float u_chromatic;
uniform float u_starsEnabled;
uniform vec3 u_starBgColor;
uniform float u_starDensity;
uniform float u_starSize;
uniform float u_starBrightness;
uniform float u_starDrift;
uniform float u_diskBrightness;
uniform float u_diskTemperature;
uniform float u_tempFalloff;
uniform float u_dopplerStrength;
uniform float u_turbulenceScale;
uniform float u_turbulenceStretch;
uniform float u_turbulenceSharpness;
uniform float u_turbulenceCycleTime;
uniform float u_diskRotationSpeed;
uniform float u_diskEdgeInner;
uniform float u_diskEdgeOuter;
uniform float u_camRadius;
uniform float u_camYaw;
uniform float u_camPitch;
uniform float u_stepSize;
uniform float u_diskInner;
uniform float u_diskOuter;
uniform float u_mass;
uniform float u_turbLacunarity;
uniform float u_turbPersistence;
uniform float u_nebulaEnabled;
uniform float u_nebula1Scale;
uniform float u_nebula1Density;
uniform float u_nebula1Brightness;
uniform vec3 u_nebula1Color;
uniform float u_nebula2Scale;
uniform float u_nebula2Density;
uniform float u_nebula2Brightness;
uniform vec3 u_nebula2Color;
uniform float u_bloomStrength;
uniform float u_bloomRadius;
uniform float u_bloomThreshold;

float square(float x) { return x * x; }

float hash12(vec2 p) {
  vec3 p3 = fract(vec3(p.xyx) * 0.1031);
  p3 += dot(p3, p3.yzx + 33.33);
  return fract((p3.x + p3.y) * p3.z);
}

float noise3(vec3 p) {
  vec3 i = floor(p);
  vec3 f = fract(p);
  vec3 u = f * f * (3.0 - 2.0 * f);

  float n000 = hash12(i.xy + i.z * 31.7);
  float n100 = hash12((i.xy + vec2(1.0, 0.0)) + i.z * 31.7);
  float n010 = hash12((i.xy + vec2(0.0, 1.0)) + i.z * 31.7);
  float n110 = hash12((i.xy + vec2(1.0, 1.0)) + i.z * 31.7);
  float n001 = hash12(i.xy + (i.z + 1.0) * 31.7);
  float n101 = hash12((i.xy + vec2(1.0, 0.0)) + (i.z + 1.0) * 31.7);
  float n011 = hash12((i.xy + vec2(0.0, 1.0)) + (i.z + 1.0) * 31.7);
  float n111 = hash12((i.xy + vec2(1.0, 1.0)) + (i.z + 1.0) * 31.7);

  float nx00 = mix(n000, n100, u.x);
  float nx10 = mix(n010, n110, u.x);
  float nx01 = mix(n001, n101, u.x);
  float nx11 = mix(n011, n111, u.x);
  float nxy0 = mix(nx00, nx10, u.y);
  float nxy1 = mix(nx01, nx11, u.y);
  return mix(nxy0, nxy1, u.z);
}

float fbmTuned(vec3 p, float lacunarity, float persistence) {
  float value = 0.0;
  float amp = 0.5;
  for (int i = 0; i < 5; i++) {
    value += noise3(p) * amp;
    p = p * lacunarity + vec3(19.0, 41.0, 23.0);
    amp *= persistence;
  }
  return value;
}

vec3 blackbodyApprox(float tempK) {
  float t = clamp(tempK / 42000.0, 0.0, 1.0);
  vec3 warm = vec3(1.0, 0.8, 0.62);
  vec3 amber = vec3(1.0, 0.96, 0.86);
  vec3 white = vec3(1.0, 1.0, 0.995);
  vec3 col = mix(warm, amber, smoothstep(0.0, 0.55, t));
  return mix(col, white, smoothstep(0.42, 1.0, t));
}

vec3 rotateX3(vec3 p, float angle) {
  float s = sin(angle);
  float c = cos(angle);
  return vec3(p.x, c * p.y - s * p.z, s * p.y + c * p.z);
}

vec3 rotateY3(vec3 p, float angle) {
  float s = sin(angle);
  float c = cos(angle);
  return vec3(c * p.x - s * p.z, p.y, s * p.x + c * p.z);
}

vec3 rotateZ3(vec3 p, float angle) {
  float s = sin(angle);
  float c = cos(angle);
  return vec3(c * p.x - s * p.y, s * p.x + c * p.y, p.z);
}

float starMask(vec3 dir, float scale, vec3 offset, float threshold, float sharpness) {
  float n = noise3(normalize(dir) * scale + offset);
  float peak = max(n - threshold, 0.0) / max(0.0001, 1.0 - threshold);
  return pow(clamp(peak, 0.0, 1.0), sharpness);
}

vec3 starField(vec3 dir, float time) {
  float drift = time * 0.0005 * u_starDrift;
  vec3 skyDir = rotateY3(normalize(dir), drift);
  vec3 col = max(u_starBgColor, vec3(0.005, 0.014, 0.034));
  float density = clamp(u_starDensity, 0.004, 0.18);
  float starSizeMul = clamp(u_starSize, 0.6, 2.5);
  float starBright = clamp(u_starBrightness, 0.05, 3.0);
  vec3 skyBaseA = rotateZ3(rotateX3(skyDir, 0.24), -0.42);
  vec3 skyBaseB = rotateX3(rotateY3(skyDir, -0.78), 0.58);

  float starVisibility = 1.0;

  if (u_nebulaEnabled > 0.5) {
    // A single octave stack per layer keeps the fragment cost bounded.
    float noise1 = fbmTuned(skyBaseA * u_nebula1Scale + vec3(1.7 + drift, -4.1, 2.8), 2.24, 0.53);
    float noise2 = fbmTuned(skyBaseB * u_nebula2Scale + vec3(7.8, -4.8, 2.5 - drift), 2.62, 0.48);
    float clouds1 = smoothstep(0.42 - 0.18 * u_nebula1Density, 0.86, noise1);
    float clouds2 = smoothstep(0.42 - 0.18 * u_nebula2Density, 0.86, noise2);
    col += u_nebula1Color * clouds1 * u_nebula1Brightness * 1.96;
    col += u_nebula2Color * clouds2 * u_nebula2Brightness * 1.82;
    starVisibility += clouds1 * 0.22 + clouds2 * 0.24;
  }

  if (u_starsEnabled < 0.5) {
    return max(col, vec3(0.0));
  }

  {
    float starA = starMask(skyDir, mix(120.0, 260.0, density * 3.0), vec3(17.2, 63.4, 101.7), 0.93 - density * 0.055, mix(20.0, 10.0, starSizeMul * 0.3));
    float starAHalo = pow(starA, 0.42);
    float tintMixA = noise3(skyDir * 24.0 + vec3(19.9, 7.4, 3.2));
    vec3 tintA = mix(vec3(1.0, 0.93, 0.84), vec3(0.78, 0.9, 1.0), tintMixA);
    col += tintA * starA * (0.78 + density * 8.6) * starVisibility * starBright * starSizeMul;
    col += tintA * starAHalo * 0.08 * starVisibility * (0.42 + starBright * 0.54);
  }

  {
    float starB = starMask(rotateX3(skyDir, 0.78), mix(210.0, 520.0, density * 4.2), vec3(8.7, 73.1, 31.8), 0.954 - density * 0.05, mix(24.0, 14.0, starSizeMul * 0.3));
    col += vec3(0.88, 0.93, 1.0) * starB * (0.62 + density * 5.0) * starVisibility * starBright * (0.72 + starSizeMul * 0.18);
  }

  {
    float starC = starMask(rotateY3(skyDir, -0.94), mix(360.0, 860.0, density * 4.4), vec3(121.0, 212.0, 333.0), 0.972 - density * 0.034, mix(28.0, 18.0, starSizeMul * 0.26));
    col += vec3(0.92, 0.95, 1.0) * starC * 0.92 * starVisibility * (0.64 + starBright * 0.34);
  }

  return max(col, vec3(0.0));
}

vec4 shadeDisk(float hitR, float hitAngle, vec3 rayDir, float time, float innerR, float outerR) {
  float normR = clamp((hitR - innerR) / (outerR - innerR), 0.0, 1.0);

  float peakTempK = clamp(u_diskTemperature, 1.0, 80.0) * 1000.0;
  float tempFalloff = clamp(u_tempFalloff, 0.25, 16.0);
  float tempK = peakTempK * pow(innerR / max(hitR, innerR), tempFalloff);
  vec3 diskColor = blackbodyApprox(tempK);

  float rotationSpeed = u_diskRotationSpeed;
  float cycleTime = clamp(u_turbulenceCycleTime, 1.5, 40.0);
  float cycleBlend = fract(time / cycleTime);

  float denom = max(pow(max(hitR, innerR), 1.5), 0.001);
  float phaseA = time * rotationSpeed / denom;
  float phaseB = (time + cycleTime * 0.5) * rotationSpeed / denom;

  float stretch = clamp(u_turbulenceStretch, 0.1, 10.0);
  float turbScale = clamp(u_turbulenceScale, 0.1, 3.0);
  float turbLacunarity = u_turbLacunarity;
  float turbPersistence = u_turbPersistence;
  float turbSharpness = clamp(u_turbulenceSharpness, 0.1, 10.0);
  vec3 noiseCoordA = vec3(
    hitR * turbScale,
    cos(hitAngle + phaseA) / stretch,
    sin(hitAngle + phaseA) / stretch
  );
  vec3 noiseCoordB = vec3(
    hitR * turbScale,
    cos(hitAngle + phaseB) / stretch,
    sin(hitAngle + phaseB) / stretch
  );

  float turbA = fbmTuned(noiseCoordA, turbLacunarity, turbPersistence);
  float turbB = fbmTuned(noiseCoordB, turbLacunarity, turbPersistence);
  float turbulence = mix(turbA, turbB, cycleBlend);
  float ringOpacity = pow(clamp(turbulence, 0.0, 1.0), turbSharpness);
  float edgeInner = max(0.001, clamp(u_diskEdgeInner, 0.0, 0.5));
  float edgeOuter = max(0.001, clamp(u_diskEdgeOuter, 0.0, 0.5));
  float edge = smoothstep(0.0, edgeInner, normR) * (1.0 - smoothstep(1.0 - edgeOuter, 1.0, normR));
  ringOpacity = mix(ringOpacity, 1.0, exp(-normR * 5.2) * 0.14);
  ringOpacity *= edge;

  float rotationSign = sign(rotationSpeed);
  vec3 velocityDir = vec3(-sin(hitAngle) * rotationSign, 0.0, cos(hitAngle) * rotationSign);
  float velocityMag = sqrt(innerR / max(hitR, innerR));
  float beta = clamp(velocityMag * 0.34, 0.0, 0.82);
  float cosTheta = dot(velocityDir, rayDir);
  float doppler = 1.0 / max(0.2, 1.0 - beta * cosTheta);
  float dopplerBoost = mix(1.0, pow(doppler, 2.4), clamp(u_dopplerStrength, 0.0, 2.0) * 0.5);

  vec3 whiteHot = vec3(1.0, 0.995, 0.975);
  vec3 orangeBand = vec3(1.0, 0.72, 0.28);
  vec3 amberBand = vec3(1.0, 0.9, 0.72);
  float hotCore = exp(-normR * 6.5);
  float outerWarm = smoothstep(0.22, 1.0, normR);
  float middleBand = exp(-square(normR - 0.2) * 24.0);
  float outerBand = smoothstep(0.38, 0.98, normR);

  diskColor = mix(diskColor, amberBand, middleBand * 0.22);
  diskColor = mix(diskColor, orangeBand, outerWarm * 0.52);
  diskColor = mix(diskColor, whiteHot, hotCore * 0.86);
  diskColor = mix(diskColor, orangeBand, outerBand * 0.28);

  vec3 finalColor = diskColor * dopplerBoost * u_diskBrightness;
  finalColor *= mix(1.12, 0.72, normR);
  finalColor += whiteHot * exp(-square(normR - 0.12) * 60.0) * 0.22;
  finalColor += amberBand * exp(-square(normR - 0.24) * 18.0) * 0.1;
  finalColor += orangeBand * exp(-square(normR - 0.88) * 10.0) * 0.16;

  float alpha = clamp(ringOpacity * mix(1.06, 0.86, normR), 0.0, 0.995);

  return vec4(finalColor, alpha);
}

void main() {
  vec2 uv = (gl_FragCoord.xy / u_res - u_bhCenter) * 2.0;
  uv.x *= u_res.x / u_res.y;

  vec3 camPos = vec3(
    u_camRadius * cos(u_camPitch) * cos(u_camYaw),
    u_camRadius * sin(u_camPitch),
    u_camRadius * cos(u_camPitch) * sin(u_camYaw)
  );

  vec3 camTarget = vec3(0.0);
  vec3 camForward = normalize(camTarget - camPos);
  vec3 worldUp = vec3(0.0, 1.0, 0.0);
  vec3 camRight = normalize(cross(worldUp, camForward));
  vec3 camUp = cross(camForward, camRight);
  vec3 rayDir = normalize(camForward + camRight * uv.x + camUp * uv.y);

  float rs = u_mass * 2.0;
  float innerR = u_diskInner;
  float outerR = u_diskOuter;

  vec3 rayPos = camPos;
  vec3 prevPos = rayPos;

  vec3 color = vec3(0.0);
  float alpha = 0.0;
  float escaped = 0.0;
  float captured = 0.0;
  float minR = 1e6;

  for (int i = 0; i < 96; i++) {
    if (escaped > 0.5 || captured > 0.5 || alpha > 0.992) {
      break;
    }

    float r = length(rayPos);
    minR = min(minR, r);

    if (r < rs * 1.01) {
      captured = 1.0;
      break;
    }

    if (r > outerR + 2.0 && dot(rayPos, rayDir) > 0.0) {
      escaped = 1.0;
      break;
    }

    vec3 toCenter = -rayPos / max(r, 0.0001);
    float stepLength = max(u_stepSize, r * 0.08);
    float bendStrength = rs / (r * r) * stepLength * u_lensing;
    rayDir = normalize(rayDir + toCenter * bendStrength);

    prevPos = rayPos;
    rayPos += rayDir * stepLength;

    if (prevPos.y * rayPos.y < 0.0 && alpha < 0.992) {
      float t = prevPos.y / (prevPos.y - rayPos.y);
      vec3 hitPos = mix(prevPos, rayPos, t);
      float hitR = length(hitPos.xz);
      if (hitR > innerR && hitR < outerR) {
        float hitAngle = atan(hitPos.z, hitPos.x);
        vec4 disk = shadeDisk(hitR, hitAngle, rayDir, u_time, innerR, outerR);
        float rem = 1.0 - alpha;
        color += disk.rgb * disk.a * rem;
        alpha += disk.a * rem;
      }
    }
  }

  vec3 holeBase = max(u_starBgColor, vec3(0.0025, 0.008, 0.02));
  float screenR = length(uv);
  float holeUvRadius = (rs / max(u_camRadius, 0.001)) * 4.0;

  if (captured < 0.5 && alpha < 0.995) {
    vec3 bg = starField(normalize(rayDir), u_time);
    color += bg * (1.0 - alpha);
  }

  float bloomStrength = clamp(u_bloomStrength, 0.0, 3.0);
  float bloomRadius = clamp(u_bloomRadius, 0.0, 1.0);
  float bloomThreshold = clamp(u_bloomThreshold, 0.0, 1.0);

  float holeMask = 1.0 - smoothstep(holeUvRadius * 0.992, holeUvRadius * 1.004, screenR);
  float visibleHoleMask = holeMask * (1.0 - smoothstep(0.004, 0.065, alpha));
  color = mix(color, holeBase, visibleHoleMask);

  float fringe = (screenR - holeUvRadius) / max(holeUvRadius, 0.001);
  color += vec3(max(fringe, 0.0), 0.0, max(-fringe, 0.0)) *
    u_chromatic * exp(-square(fringe) * 55.0);
  float horizonLine = exp(-square(screenR - holeUvRadius * 1.0012) * 92000.0);
  float horizonHalo = exp(-square(screenR - holeUvRadius * 1.014) * 11000.0);
  float horizonWide = exp(-square(screenR - holeUvRadius * 1.052) * 1200.0);
  float darkGap = smoothstep(holeUvRadius * 1.01, holeUvRadius * 1.042, screenR) *
    (1.0 - smoothstep(holeUvRadius * 1.042, holeUvRadius * 1.15, screenR));

  color *= (1.0 - darkGap * 0.68);
  color += vec3(1.0, 0.999, 0.996) * horizonLine * (0.14 + bloomStrength * 0.06);
  color += vec3(1.0, 0.994, 0.978) * horizonHalo * (0.045 + bloomStrength * 0.095);
  color += vec3(1.0, 0.975, 0.93) * horizonWide * (0.012 + bloomStrength * 0.02);

  float ringCore = smoothstep(0.12, 0.98, alpha) * (1.0 - smoothstep(0.985, 1.0, alpha));
  float ringMid = smoothstep(0.04, 0.86, alpha) * (1.0 - smoothstep(0.92, 1.0, alpha));
  float ringOuter = smoothstep(0.01, 0.72, alpha) * (1.0 - smoothstep(0.82, 1.0, alpha));
  float ringHalo = ringCore * 1.28 + ringMid * 0.86 + ringOuter * 0.3;

  color += vec3(1.0, 0.995, 0.972) * ringHalo * (0.18 + bloomStrength * 0.26 + bloomRadius * 0.12);
  color += vec3(1.0, 0.9, 0.66) * ringMid * (0.09 + bloomStrength * 0.14);

  float nearPhotonRing = exp(-square(minR - rs * 1.014) * 16000.0);
  float farPhotonGlow = exp(-square(minR - rs * 1.08) * 640.0);
  color += vec3(1.0, 0.995, 0.984) * nearPhotonRing * (0.05 + bloomStrength * 0.05);
  color += vec3(1.0, 0.94, 0.82) * farPhotonGlow * (0.01 + bloomStrength * 0.025);

  float lum = dot(color, vec3(0.2126, 0.7152, 0.0722));
  float bloomGate = smoothstep(max(0.02, bloomThreshold * 0.6), 0.95 + bloomThreshold * 0.18, lum);
  color += color * bloomGate * (0.12 + bloomRadius * 0.08 + bloomStrength * 0.16);
  color = vec3(1.0) - exp(-color * (1.15 + bloomStrength * 0.62));
  color = pow(color, vec3(0.92));

  gl_FragColor = vec4(clamp(color, 0.0, 1.0), 1.0);
}
`;
