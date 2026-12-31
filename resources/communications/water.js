// LiquidArt Developers · hero05Photo. Mismo shader y propagación.
// Cada transición admite un único impulso en el punto de contacto.
import * as THREE from 'three';
const clamp = THREE.MathUtils.clamp;
const config = { distortion: .115, chroma: .65, damping: .985, force: 1.25, size: 256 };

export function createSurface(canvas) {
  const context = canvas.getContext('webgl2', { alpha: true, premultipliedAlpha: true });
  if (!context || context.isContextLost()) return null;
  context.pixelStorei(context.UNPACK_FLIP_Y_WEBGL, false);
  context.pixelStorei(context.UNPACK_PREMULTIPLY_ALPHA_WEBGL, false);
  const renderer = new THREE.WebGLRenderer({ canvas, context, alpha: true, premultipliedAlpha: true });
  const scene = new THREE.Scene();
  const camera = new THREE.OrthographicCamera(-1, 1, 1, -1, 0, 1);
  const n = config.size;
  let current = new Float32Array(n * n);
  let previous = new Float32Array(n * n);
  let next = new Float32Array(n * n);
  const pixels = new Uint8Array(n * n * 4).fill(128);
  const field = new THREE.DataTexture(pixels, n, n);
  field.magFilter = field.minFilter = THREE.LinearFilter;
  field.needsUpdate = true;
  const target = document.createElement('canvas');
  const photo = new THREE.CanvasTexture(target);
  photo.generateMipmaps = false;
  photo.minFilter = THREE.LinearFilter;
  let aspect = 1;
  let damping = config.damping;
  const material = new THREE.ShaderMaterial({
    uniforms: {
      uPhoto: { value: photo }, uField: { value: field },
      uDistortion: { value: config.distortion }, uChroma: { value: config.chroma },
      uMotion: { value: 0 },
      uScale: { value: new THREE.Vector2(1, 1) },
    },
    depthTest: false,
    depthWrite: false,
    vertexShader: `
      varying vec2 vUv;
      void main() {
        vUv = uv;
        gl_Position = vec4(position.xy, 0., 1.);
      }
    `,
    fragmentShader: `
      varying vec2 vUv;
      uniform sampler2D uPhoto, uField;
      uniform float uMotion, uDistortion, uChroma;
      uniform vec2 uScale;

      void main() {
        // 128 represents an exact zero, avoiding a permanent subpixel shift.
        vec3 wave = (texture2D(uField, vUv).rgb * 255. - 128.) / 127. * uMotion;
        float slope = length(wave.xy);
        float energy = clamp(abs(wave.z) * 1.55 + slope * 1.2, 0., 1.);
        // Transparent, undisturbed areas keep native text, focus and selections.
        if (energy < .003) discard;
        vec2 shift = wave.xy * (uDistortion * (.4 + energy * .62) + .02);
        // Ease into the refraction limit without a sharp edge at the peak.
        shift *= inversesqrt(1. + dot(shift, shift) / (.04 * .04));
        shift *= uScale;
        vec2 uv = vUv + shift;
        vec4 color = texture2D(uPhoto, uv);
        float ring = smoothstep(.055, .18, abs(wave.z)) * (1. - smoothstep(.18, .38, abs(wave.z)));
        vec2 fringe = shift * ((.08 + .18 * ring) * uChroma);
        color.r = mix(color.r, texture2D(uPhoto, uv + fringe).r, .6);
        color.b = mix(color.b, texture2D(uPhoto, uv - fringe).b, .6);

        // Raking light catches the crests even against dark material. No
        // global light or tint is applied to undisturbed parts of the header.
        vec3 normal = normalize(vec3(wave.xy * 3., 1.));
        float specular = pow(max(0., dot(normal, normalize(vec3(-.25, .48, 1.)))), 24.);
        float crest = smoothstep(.02, .34, slope + abs(wave.z) * .16);
        color.rgb += crest * (.24 * specular + .055) * vec3(.91, .98, 1.);
        float opacity = smoothstep(.003, .047, energy);
        gl_FragColor = vec4(color.rgb * opacity, opacity);
      }
    `,
  });
  const plane = new THREE.PlaneGeometry(2, 2);
  const water = new THREE.Mesh(plane, material);
  scene.add(water);

  function resize(economical) {
    if (context.isContextLost()) return false;
    const width = canvas.clientWidth;
    const height = canvas.clientHeight;
    aspect = width / height;
    material.uniforms.uScale.value.set(Math.min(1, 1 / aspect), Math.min(1, aspect));
    const pixelBudget = economical ? 1350000 : 5000000;
    const ratio = Math.min(devicePixelRatio || 1, 3, Math.sqrt(pixelBudget / (width * height)));
    const w = Math.round(width * ratio);
    const h = Math.round(height * ratio);
    const resized = target.width !== w || target.height !== h;
    if (resized) {
      photo.dispose();
      target.width = w;
      target.height = h;
    }
    if (canvas.width !== w || canvas.height !== h) renderer.setSize(w, h, false);
    return true;
  }

  // El clic se mide en píxeles de la ventana. Invertir Y al pasar al campo
  // WebGL y medir en unidades del eje Y mantiene círculos en cualquier pantalla.
  function drop({ x, y }, distance) {
    const rect = canvas.getBoundingClientRect();
    // Distancia por paso de la ecuación de ondas, en píxeles de pantalla.
    // Cerca del borde se conservan los parámetros originales del hero.
    const pixelsPerStep = rect.height / (n * Math.sqrt(1 + 1 / (aspect * aspect)));
    const depth = clamp((distance / pixelsPerStep - 12) / 100, 0, 1);
    damping = config.damping + .0136 * depth;
    const radius = Math.max(7, n * .064 * Math.min(aspect, 1));
    const force = config.force * (.64 + Math.random() * .1);
    const cx = (x - rect.left) / rect.width * n - .5;
    const cy = (rect.bottom - y) / rect.height * n - .5;
    const left = Math.max(1, Math.floor(cx - radius / aspect));
    const right = Math.min(n - 2, cx + radius / aspect);
    for (let j = Math.max(1, Math.floor(cy - radius)); j <= Math.min(n - 2, cy + radius); j++) {
      for (let i = left; i <= right; i++) {
        const d = Math.hypot((i - cx) * aspect, j - cy);
        if (d <= radius) current[j * n + i] += force * (.5 + .5 * Math.cos(Math.PI * d / radius));
      }
    }
    return depth;
  }

  // Absorber el frente antes de que rebote en los bordes de la pantalla.
  // Amortiguar ambos estados conserva la dirección de salida.
  const margin = 12;
  const absorption = Float32Array.from({ length: margin }, (_, d) =>
    Math.exp(-.6 * (1 - d / margin) ** 2));
  function absorb(k, factor) {
    next[k] *= factor;
    current[k] *= factor;
  }

  // The hero05 damped wave recurrence. The unused outer cells stay at zero.
  function advance(steps) {
    const weightX = 1 / (aspect * aspect);
    for (let pass = 0; pass < steps; pass++) {
      for (let j = 1; j < n - 1; j++) {
        for (let i = j * n + 1; i < (j + 1) * n - 1; i++) {
          const adjacent = (current[i - 1] + current[i + 1]) * weightX + current[i - n] + current[i + n];
          next[i] = (adjacent / (weightX + 1) - previous[i]) * damping;
        }
      }
      for (let d = 1; d < margin; d++) {
        const far = n - 1 - d;
        const factor = absorption[d];
        for (let i = 1; i < n - 1; i++) {
          absorb(d * n + i, factor);
          absorb(far * n + i, factor);
          absorb(i * n + d, factor);
          absorb(i * n + far, factor);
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
    field.needsUpdate = true;
  }

  return {
    resize,
    drop,
    advance,
    setBackground(source) {
      const ctx = target.getContext('2d');
      ctx.fillStyle = getComputedStyle(document.body).backgroundColor;
      ctx.fillRect(0, 0, target.width, target.height);
      ctx.filter = 'blur(' + 2 * target.width / source.width + 'px)';
      ctx.drawImage(source, 0, 0, target.width, target.height);
      ctx.filter = 'none';
      ctx.fillStyle = getComputedStyle(canvas).backgroundColor;
      ctx.fillRect(0, 0, target.width, target.height);
      photo.needsUpdate = true;
    },
    draw(motion) {
      material.uniforms.uMotion.value = motion;
      renderer.render(scene, camera);
    },
    clear() {
      previous.fill(0);
      current.fill(0);
      next.fill(0);
    },
    dispose() {
      field.dispose();
      photo.dispose();
      target.width = target.height = 0;
      material.dispose();
      plane.dispose();
      if (!context.isContextLost()) renderer.resetState();
      renderer.dispose();
    },
  };
}
