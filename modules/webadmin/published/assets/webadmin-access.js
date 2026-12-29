// Liquid Art Developers · hero05Photo / hero05Particles.
// Keep the original filaments, seed and water field. The isolated sign-in
// page needs neither the public site's scene graph nor its animation bundle.
(function () {
  'use strict';

  const root = document.querySelector('#webadmin-login-article .artAuth02-copy');
  if (!root || root.querySelector('.webadminAccess-water') ||
      !window.matchMedia || !window.ResizeObserver) return;

  const clamp = (value, min, max) => Math.min(max, Math.max(min, value));
  const ribbonVertex = `#version 300 es
      precision highp float;
      layout(location = 0) in vec3 position;
      layout(location = 1) in vec3 aSeed;
      uniform sampler2D uField;
      uniform vec2 uCenter, uExtent, uPointer, uTilt;
      uniform float uPhase, uResolution, uPressure, uMotion;
      out vec3 vColor;
      out float vAlpha;

      mat2 spin(float a) {
        float s = sin(a), c = cos(a);
        return mat2(c, s, -s, c);
      }

      void main() {
        // All harmonics close on the same turn. The three lobes hand off
        // the glints and the particles keep advancing under the pointer.
        float t = uPhase + .15;
        float v = position.y;
        float seed = position.z;
        float dust = pow(seed, 13.);
        float a = 6.283185 * position.x + t + .115 * v * sin(2. * t);
        float b = 2. * a + .2 * sin(t * 3.);
        float c = 3. * a;
        vec3 line = vec3(sin(a) + 2. * sin(b), cos(a) - 2. * cos(b), -1.04 * sin(c));
        vec3 direction = normalize(vec3(cos(a) + 4. * cos(b), -sin(a) + 4. * sin(b), -3.12 * cos(c)));
        vec3 across = normalize(vec3(-direction.y, direction.x, 0.));
        vec3 depth = cross(direction, across);
        float twist = a * 2. + sin(c + t * 4.) * .81 + t * 2.;
        float width = .81 + .26 * sin(4. * a - t * 4.) + .21 * cos(c);
        float fold = .42 * sin(a * 2. + v * 3.6 + t * 5.) + .16 * cos(v * 6. - a * 3. + t * 3.);
        vec2 face = spin(twist) * vec2(width * v, fold);
        vec3 p = line + across * face.x + depth * face.y;
        p += aSeed * (.0035 + dust * (1.1 + .22 * sin(a * 4. - t * 6.)));
        p.xz = spin(.27 + .32 * sin(t * 2.) + uTilt.x * .58) * p.xz;
        p.yz = spin(-.36 + .23 * cos(t * 3.) + uTilt.y * .48) * p.yz;
        p.xy = spin(-.44 + .16 * sin(t * 2.)) * p.xy;
        float perspective = 1. / (1. - .058 * p.z);
        vec2 local = (p.xy + vec2(-.11, .13)) * .123 * perspective;
        vec2 uv = uCenter + uExtent * local;
        vec2 delta = (uv - uPointer) / uExtent;
        float d = length(delta);
        float influence = (1. - smoothstep(.015, .225, d)) * uPressure;
        vec2 away = delta / max(.002, d);
        local += influence * (.092 * away + .054 * vec2(-away.y, away.x) + .045 * aSeed.xy);
        vec3 wave = vec3(0.);
        if (uMotion > 0.) wave = (texture(uField, uv).rgb * 255. - 128.) / 127. * uMotion;
        local -= wave.xy * (.085 + .043 * seed);
        gl_Position = vec4(2. * (uCenter + uExtent * local) - 1., 0., 1.);

        float front = smoothstep(-1.85, 1.85, p.z);
        float mixLine = smoothstep(-.19, .3, local.y + .56 * local.x + .09 * sin(a + t * 2.));
        vec3 mint = vec3(.035, .96, .69);
        vec3 red = vec3(1., .11, .215);
        vec3 pigment = mix(red, mint, mixLine);
        float silk = pow(max(0., cos(v * 2.7 + a * 2. + t * 4.)), 6.);
        float pearl = 1. - abs(2. * mixLine - 1.);
        vColor = mix(pigment, vec3(.95, 1., .99), .105 * front + .62 * pearl + .25 * silk);
        vColor += influence * .34 + min(.34, abs(wave.z) * .46);
        float brightness = (.38 + .62 * front) * (.64 + .43 * abs(aSeed.z) + .42 * silk);
        float glint = pow(.5 + .5 * cos(c - 5. * t + .55 * v), 7.);
        vAlpha = brightness * (1. - .55 * dust) * (.93 + .22 * sin(12. * seed + 14. * t + b) + .38 * glint);
        vAlpha *= 1. - smoothstep(.465, .5, max(abs(local.x), abs(local.y)));
        // At thumbnail sizes a point is at least one pixel wide. Avoid
        // washing out the small-screen filaments with additive overlap.
        vAlpha *= .4 + .6 * smoothstep(.15, .55, uResolution);
        float spark = pow(abs(aSeed.y), 14.);
        gl_PointSize = max(1.15, uResolution * (1.62 + 1.06 * front + 1.35 * spark + .65 * influence));
      }`;

  const ribbonFragment = `#version 300 es
      precision highp float;
      out vec4 color;
      in vec3 vColor;
      in float vAlpha;
      void main() {
        vec2 d = gl_PointCoord * 2. - 1.;
        float r = dot(d, d);
        float alpha = (1. - smoothstep(.035, .98, r)) * vAlpha;
        color = vec4(vColor * alpha, alpha);
      }`;

  // The left panel is black. Light on the crests and the deflection of
  // individual points are enough, without sampling any login content.
  const waterVertex = `#version 300 es
      out vec2 uv;
      void main() {
        uv = vec2((gl_VertexID << 1) & 2, gl_VertexID & 2);
        gl_Position = vec4(uv * 2. - 1., 0., 1.);
      }`;
  const waterFragment = `#version 300 es
      precision highp float;
      in vec2 uv;
      uniform sampler2D uField;
      uniform float uMotion;
      out vec4 color;
      void main() {
        vec3 wave = (texture(uField, uv).rgb * 255. - 128.) / 127. * uMotion;
        vec3 normal = normalize(vec3(wave.xy * 3., 1.));
        float specular = pow(max(0., dot(normal, normalize(vec3(-.25, .48, 1.)))), 24.);
        float crest = smoothstep(.02, .34, length(wave.xy) + abs(wave.z) * .16);
        color = vec4(crest * (.24 * specular + .055) * vec3(.91, .98, 1.), 1.);
      }`;

  // Every second sample forms a complete, lower-cost copy of the curve.
  function ribbonGeometry() {
    const rows = 48;
    const samples = 1120;
    const position = new Float32Array(rows * samples * 3);
    const scatter = new Float32Array(position.length);
    let seed = 173;
    const random = () => ((seed = Math.imul(1664525, seed) + 1013904223 >>> 0) / 4294967296);
    for (let row = 0; row < rows; row++) {
      const start = random();
      for (let i = 0; i < samples; i++) {
        // Store even samples first to halve the workload without dropping rows.
        const sample = Math.floor(i / 2) + (i % 2) * (samples / 2);
        const k = (sample * rows + row) * 3;
        position[k] = (i + start + .4 * random()) / samples;
        position[k + 1] = 2 * row / (rows - 1) - 1;
        position[k + 2] = random();
        for (let axis = 0; axis < 3; axis++) scatter[k + axis] = 2 * random() - 1;
      }
    }
    return {position, scatter, count: rows * samples};
  }

  function createSurface(gl) {
    const canvas = gl.canvas;
    function program(vertex, fragment) {
      const result = gl.createProgram();
      for (const [type, source] of [[gl.VERTEX_SHADER, vertex], [gl.FRAGMENT_SHADER, fragment]]) {
        const shader = gl.createShader(type);
        gl.shaderSource(shader, source);
        gl.compileShader(shader);
        gl.attachShader(result, shader);
        gl.deleteShader(shader);
      }
      gl.linkProgram(result);
      if (!gl.getProgramParameter(result, gl.LINK_STATUS)) {
        gl.deleteProgram(result);
        throw new Error('WebGL shader unavailable');
      }
      return result;
    }

    const ribbon = program(ribbonVertex, ribbonFragment);
    const water = program(waterVertex, waterFragment);
    const light = gl.getUniformLocation(water, 'uMotion');
    const uniforms = {};
    for (const key of ['Center', 'Extent', 'Resolution', 'Pointer', 'Pressure', 'Phase', 'Tilt', 'Motion']) {
      uniforms[key] = gl.getUniformLocation(ribbon, 'u' + key);
    }
    const {position, scatter, count} = ribbonGeometry();
    for (const [index, data] of [position, scatter].entries()) {
      gl.bindBuffer(gl.ARRAY_BUFFER, gl.createBuffer());
      gl.bufferData(gl.ARRAY_BUFFER, data, gl.STATIC_DRAW);
      gl.enableVertexAttribArray(index);
      gl.vertexAttribPointer(index, 3, gl.FLOAT, false, 0, 0);
    }
    gl.clearColor(0, 0, 0, 1);
    gl.enable(gl.BLEND);
    gl.blendFunc(gl.ONE, gl.ONE);

    // One small height map. At rest there are no solver steps or uploads.
    const n = 160;
    let current = new Float32Array(n * n);
    let previous = new Float32Array(n * n);
    let next = new Float32Array(n * n);
    const pixels = new Uint8Array(n * n * 4).fill(128);
    gl.bindTexture(gl.TEXTURE_2D, gl.createTexture());
    gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_MIN_FILTER, gl.LINEAR);
    gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_MAG_FILTER, gl.LINEAR);
    gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_WRAP_S, gl.CLAMP_TO_EDGE);
    gl.texParameteri(gl.TEXTURE_2D, gl.TEXTURE_WRAP_T, gl.CLAMP_TO_EDGE);
    gl.texImage2D(gl.TEXTURE_2D, 0, gl.RGBA, n, n, 0, gl.RGBA, gl.UNSIGNED_BYTE, pixels);

    let aspect = 1;
    let samples = count;
    let phase = 0, tiltX = 0, tiltY = 0, targetX = 0, targetY = 0, pressure = 0, force = 0;

    function resize(compact, economical) {
      const width = canvas.clientWidth;
      const height = canvas.clientHeight;
      aspect = width / height;
      const budget = economical ? 600000 : 1500000;
      const ratio = Math.min(window.devicePixelRatio || 1, 2, Math.sqrt(budget / (width * height)));
      const size = compact ? Math.min(width * .46, height * 1.1) : Math.min(width, height * .88);
      const center = compact ? .6 : .5;
      const small = compact || economical;
      samples = small ? count / 2 : count;
      canvas.width = Math.round(width * ratio);
      canvas.height = Math.round(height * ratio);
      gl.viewport(0, 0, canvas.width, canvas.height);
      gl.useProgram(ribbon);
      gl.uniform2f(uniforms.Center, center, .5);
      gl.uniform2f(uniforms.Extent, size / width, size / height);
      gl.uniform1f(uniforms.Resolution, size * ratio / 680 * (small ? 1.33 : 1));
    }

    function drop({ x, y, speed, splash }) {
      const radius = Math.max(3, n * .055 * Math.min(aspect, 1));
      const cx = x * (n - 1);
      const cy = y * (n - 1);
      const force = 1.25 * (splash ? 1.6 : 1 - Math.exp(-speed * 1.8));
      const radiusX = radius / aspect;
      for (let j = Math.max(1, Math.floor(cy - radius)); j <= Math.min(n - 2, cy + radius); j++) {
        for (let i = Math.max(1, Math.floor(cx - radiusX)); i <= Math.min(n - 2, cx + radiusX); i++) {
          const distance = Math.hypot((i - cx) * aspect, j - cy) / radius;
          if (distance > 1) continue;
          const k = j * n + i;
          const falloff = (1 + Math.cos(distance * Math.PI)) * .5;
          current[k] = clamp(current[k] + falloff * force * .145, -1.2, 1.2);
        }
      }
    }

    // The hero05 damped wave recurrence. The unused outer cells stay at zero.
    function advance(steps, impulse) {
      if (impulse) drop(impulse);
      const weightX = 1 / (aspect * aspect);
      for (let pass = 0; pass < steps; pass++) {
        for (let j = 1; j < n - 1; j++) {
          for (let i = j * n + 1; i < (j + 1) * n - 1; i++) {
            const adjacent = (current[i - 1] + current[i + 1]) * weightX + current[i - n] + current[i + n];
            next[i] = (adjacent / (weightX + 1) - previous[i]) * .985;
          }
        }
        const reuse = previous;
        previous = current;
        current = next;
        next = reuse;
      }
      for (let j = 1; j < n - 1; j++) {
        for (let i = j * n + 1; i < (j + 1) * n - 1; i++) {
          pixels[4 * i] = 128 + Math.round(127 * clamp((current[i - 1] - current[i + 1]) * 1.2 / aspect, -1, 1));
          pixels[4 * i + 1] = 128 + Math.round(127 * clamp((current[i - n] - current[i + n]) * 1.2, -1, 1));
          pixels[4 * i + 2] = 128 + Math.round(127 * clamp(current[i], -1, 1));
        }
      }
      gl.texSubImage2D(gl.TEXTURE_2D, 0, 0, 0, n, n, gl.RGBA, gl.UNSIGNED_BYTE, pixels);
    }

    function draw(dt, motion, impulse) {
      if (impulse) {
        targetX = impulse.x - .5;
        targetY = impulse.y - .5;
        force = impulse.splash ? 1.6 : Math.max(force, Math.min(1, .52 + impulse.speed));
      }
      phase = (phase + dt * Math.PI * 2 / 56) % (Math.PI * 2);
      const ease = 1 - Math.exp(-dt * 4);
      tiltX += (targetX - tiltX) * ease;
      tiltY += (targetY - tiltY) * ease;
      targetX *= Math.exp(-dt * 1.1);
      targetY *= Math.exp(-dt * 1.1);
      pressure += (force - pressure) * (1 - Math.exp(-dt * 14));
      force *= Math.exp(-dt * 3.6);
      gl.clear(gl.COLOR_BUFFER_BIT);
      if (motion > 0) {
        advance(clamp(Math.round(dt * 120), 1, 4), impulse);
        gl.useProgram(water);
        gl.uniform1f(light, motion);
        gl.drawArrays(gl.TRIANGLES, 0, 3);
      }
      gl.useProgram(ribbon);
      if (impulse) gl.uniform2f(uniforms.Pointer, impulse.x, impulse.y);
      gl.uniform2f(uniforms.Tilt, tiltX, tiltY);
      gl.uniform1f(uniforms.Pressure, pressure);
      gl.uniform1f(uniforms.Phase, phase);
      gl.uniform1f(uniforms.Motion, motion);
      gl.drawArrays(gl.POINTS, 0, samples);
    }

    function resetWater() {
      current.fill(0);
      previous.fill(0);
      next.fill(0);
      force = pressure = 0;
    }
    return {resize, draw, resetWater};
  }

  const reduced = window.matchMedia('(prefers-reduced-motion: reduce)');
  const compact = window.matchMedia('(max-width: 52rem)');
  const canvas = document.createElement('canvas');
  canvas.className = 'webadminAccess-water';
  canvas.setAttribute('aria-hidden', 'true');
  const toggle = document.createElement('button');
  toggle.type = 'button';
  toggle.className = 'webadminAccess-motion';
  toggle.hidden = true;
  const labels = document.documentElement.lang === 'eu'
    ? ['Gelditu animazioa', 'Jarraitu animazioarekin']
    : ['Pausar animación', 'Reanudar animación'];
  root.prepend(canvas);
  root.append(toggle);

  let surface;
  let frame = 0, lastFrame = 0, lastInput = 0, slowFrames = 0;
  let visible = !window.IntersectionObserver;
  let paused = false, economical = false, lost = false, failed = false;
  let previous, pending;

  function stop() {
    cancelAnimationFrame(frame);
    frame = lastFrame = lastInput = 0;
    previous = pending = null;
    surface?.resetWater();
  }

  function poster() {
    stop();
    root.classList.remove('webadminAccess-live');
    toggle.hidden = true;
  }

  function tick(now) {
    const elapsed = now - lastFrame;
    const interval = lastInput ? 15 : (economical ? 46 : 31);
    if (elapsed >= interval) {
      lastFrame = now;
      if (!economical) {
        slowFrames = elapsed > 58 ? slowFrames + 1 : Math.max(0, slowFrames - 1);
        if (slowFrames >= 6) {
          economical = true;
          surface.resize(compact.matches, true);
        }
      }
      const age = now - lastInput;
      if (lastInput && age >= 2500) {
        lastInput = 0;
        previous = pending = null;
        surface.resetWater();
      }
      const motion = lastInput ? clamp((2500 - age) / 800, 0, 1) : 0;
      surface.draw(Math.min(elapsed, 100) / 1000, motion, pending);
      pending = null;
    }
    frame = requestAnimationFrame(tick);
  }

  function refresh() {
    stop();
    if (failed || lost || reduced.matches ||
        !canvas.clientWidth || !canvas.clientHeight) return poster();
    // Keep the control in the tab order when focus scrolls to the form.
    if (!visible || document.hidden) return;
    try {
      if (!surface) {
        const gl = canvas.getContext('webgl2', {
          alpha: false, antialias: false, depth: false, powerPreference: 'low-power',
        });
        if (!gl) {
          failed = true;
          return poster();
        }
        surface = createSurface(gl);
      }
      surface.resize(compact.matches, economical);
      surface.draw(0, 0, null);
    } catch {
      failed = true;
      return poster();
    }
    root.classList.add('webadminAccess-live');
    toggle.title = labels[Number(paused)];
    toggle.setAttribute('aria-label', toggle.title);
    toggle.classList.toggle('is-paused', paused);
    toggle.hidden = false;
    if (!paused) {
      lastFrame = performance.now();
      frame = requestAnimationFrame(tick);
    }
  }

  function pointer(event) {
    if (!frame || !event.isPrimary || event.ctrlKey || toggle.contains(event.target)) return;
    const rect = canvas.getBoundingClientRect();
    const x = (event.clientX - rect.left) / rect.width;
    const y = 1 - (event.clientY - rect.top) / rect.height;
    if (!(x >= 0 && x <= 1 && y >= 0 && y <= 1)) return;
    const speed = previous ? Math.hypot(x - previous.x, y - previous.y) * 65 : .45;
    previous = {x, y};
    pending = {
      x, y,
      speed: clamp(Math.max(speed, pending?.speed ?? 0), .08, 1.6),
      splash: event.type === 'pointerdown' || pending?.splash,
    };
    lastInput = performance.now();
  }

  // No form, credential, storage or network access. Touch gestures stay native.
  root.addEventListener('pointermove', pointer, {passive: true});
  root.addEventListener('pointerdown', pointer, {passive: true});
  root.addEventListener('pointerleave', () => { previous = null; });
  toggle.addEventListener('click', () => {
    paused = !paused;
    refresh();
  });
  canvas.addEventListener('webglcontextlost', event => {
    event.preventDefault();
    lost = true;
    surface = null;
    poster();
  });
  canvas.addEventListener('webglcontextrestored', () => {
    lost = false;
    refresh();
  });
  if (window.IntersectionObserver) {
    new IntersectionObserver(([entry]) => {
      visible = entry.isIntersecting;
      refresh();
    }).observe(root);
  }
  new ResizeObserver(refresh).observe(root);
  reduced.addEventListener('change', refresh);
  compact.addEventListener('change', refresh);
  document.addEventListener('visibilitychange', refresh);
  window.addEventListener('pagehide', stop);
  window.addEventListener('pageshow', refresh);
}());
