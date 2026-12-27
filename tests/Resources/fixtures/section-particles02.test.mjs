import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import { test } from 'node:test';
import vm from 'node:vm';

const script = readFileSync(new URL('../../../resources/js/_sectionParticles02.js', import.meta.url), 'utf8')
  .replace('export default function', 'function').replaceAll('import.meta.hot', 'false');

function scene({ reduced = false, fault = '', count = 1 } = {}) {
  const frames = new Map(), observed = new Set(), contexts = [];
  let serial = 0;
  const motion = Object.assign(new EventTarget(), { matches: reduced });
  const document = Object.assign(new EventTarget(), { hidden: false });
  class Observer {
    constructor(fn) { this.fn = fn; }
    disconnect() { observed.delete(this); }
  }
  const runtime = {
    document, AbortController,
    window: { devicePixelRatio: 4, matchMedia: () => motion },
    IntersectionObserver: class extends Observer {
      observe(root) { observed.add(this); root.view = (isIntersecting) => this.fn([{ isIntersecting }]); }
    },
    ResizeObserver: class extends Observer {
      observe(root) { observed.add(this); root.resize = this.fn; }
    },
    requestAnimationFrame(fn) { frames.set(++serial, fn); return serial; },
    cancelAnimationFrame(id) { frames.delete(id); },
  };
  const makeContext = () => {
    const resources = new Set(), uniform = {}, declared = new Set();
    function create() { const handle = {}; resources.add(handle); return handle; }
    const noop = () => {};
    const gl = {
      VERTEX_SHADER: 1, FRAGMENT_SHADER: 2, resources, declared, uniform, draws: 0, releases: 0,
      createProgram: create, createBuffer: () => fault === 'buffer' ? null : create(),
      createShader: (type) => Object.assign(create(), { type }),
      deleteShader: handle => resources.delete(handle), deleteBuffer: handle => resources.delete(handle),
      deleteProgram: handle => resources.delete(handle),
      shaderSource(shader, source) {
        for (const match of source.matchAll(/uniform \w+ (\w+);/g)) declared.add(match[1]);
      },
      getShaderParameter: (shader) => fault !== 'compile' || shader.type === 1,
      getProgramParameter: () => fault !== 'link', getAttribLocation: () => 0,
      getUniformLocation: (_, name) => name,
      uniform1f: (key, value) => { uniform[key] = value; },
      uniform2f: (key, ...values) => { uniform[key] = values; },
      uniform3f: (key, ...values) => { uniform[key] = values; },
      drawArrays() { this.draws++; }, getExtension() {
        return { loseContext: () => { this.releases++; } };
      },
      viewport: noop, compileShader: noop, attachShader: noop, detachShader: noop, linkProgram: noop,
      useProgram: noop, bindBuffer: noop, bufferData: noop, enableVertexAttribArray: noop, vertexAttribPointer: noop,
    };
    contexts.push(gl);
    return gl;
  };
  const roots = Array.from({ length: count }, () => {
    const button = Object.assign(new EventTarget(), {
      hidden: true, children: [{ textContent: 'Pause' }, { textContent: 'Play' }],
    });
    const root = {
      button, dataset: {}, classList: Object.assign(new Set(), { remove(key) { this.delete(key); } }),
      matches: () => true, querySelector: key => key.endsWith('canvas]') ? root.canvas : button,
      getBoundingClientRect: () => ({ width: 8400, height: 5600 }),
      click: () => button.dispatchEvent(new Event('click')),
    };
    const canvas = () => Object.assign(new EventTarget(), {
      hidden: true, getContext: () => fault === 'unavailable' ? null : makeContext(),
      cloneNode: canvas, replaceWith(node) { root.canvas = node; },
    });
    root.canvas = canvas();
    return root;
  });
  document.querySelectorAll = () => roots;
  vm.runInNewContext(script, runtime);
  return {
    roots, frames, contexts, observed, init: runtime.initSectionParticles02,
    tick(now) { for (const [id, fn] of [...frames]) { frames.delete(id); fn(now); } },
    hide(value) { document.hidden = value; document.dispatchEvent(new Event('visibilitychange')); },
    reduce(value) { motion.matches = value; motion.dispatchEvent(new Event('change')); },
  };
}

test('mounts only on intersection, keeps both instances independent and releases each resource', () => {
  const s = scene({ count: 2 });
  const [a, b] = s.roots;
  const unmount = s.init();
  assert.equal(s.contexts.length, 0);
  assert.equal(s.frames.size, 0);
  a.view(true);
  b.view(true);
  const [first, second] = s.contexts;
  assert.equal(s.frames.size, 2);
  assert.ok(a.canvas.width * a.canvas.height <= 480000);
  assert.deepEqual(new Set(Object.keys(first.uniform)), first.declared);
  s.tick(0);
  s.tick(40);
  a.click();
  const draws = first.draws, time = first.uniform.u_time;
  assert.equal(a.button.children[0].hidden, true);
  assert.equal(a.button.children[1].hidden, false);
  assert.equal(s.frames.size, 1);
  s.tick(1000);
  assert.equal(first.draws, draws);
  b.view(false);
  s.hide(true);
  s.hide(false);
  assert.equal(s.frames.size, 0);
  a.click();
  s.tick(2000);
  assert.equal(first.uniform.u_time, time);
  assert.equal(s.frames.size, 1);
  const current = s.init(a);
  a.view(true);
  assert.equal(first.releases, 1);
  unmount();
  unmount();
  assert.equal(second.releases, 1);
  assert.equal(s.frames.size, 1);
  current();
  current();
  a.view(true);
  a.resize();
  a.click();
  assert.equal(s.frames.size, 0);
  assert.equal(s.observed.size, 0);
  assert.ok(s.contexts.every(gl => gl.resources.size === 0 && gl.releases === 1));
});

test('reduced motion is static, honors explicit pause and never intercepts page gestures', () => {
  const s = scene({ reduced: true });
  const [root] = s.roots;
  const stop = s.init();
  root.view(true);
  const [gl] = s.contexts;
  assert.equal(s.frames.size, 0);
  assert.equal(gl.draws, 1);
  assert.equal(root.button.hidden, false);
  assert.equal(root.button.children[1].hidden, false);
  s.reduce(false);
  assert.equal(s.frames.size, 1);
  s.hide(true);
  root.resize();
  assert.equal(s.frames.size, 0);
  s.hide(false);
  assert.equal(s.frames.size, 1);
  const yaw = gl.uniform.u_camYaw;
  for (const [event, x] of [['wheel', 0], ['pointerdown', 5], ['pointermove', 20]]) {
    assert.ok(root.canvas.dispatchEvent(Object.assign(new Event(event, { cancelable: true }),
      { button: 0, pointerId: 1, clientX: x, clientY: 0 })));
  }
  s.tick(50);
  assert.notEqual(gl.uniform.u_camYaw, yaw);
  root.click();
  s.reduce(true);
  s.reduce(false);
  assert.equal(s.frames.size, 0);
  root.click();
  s.reduce(true);
  assert.equal(s.frames.size, 0);
  stop();
});

test('hostile DOM settings are bounded and absent labels disable playback', () => {
  const s = scene();
  const [root] = s.roots;
  Object.assign(root.dataset, {
    bhHoleX: ' ', bhHoleY: '-24', bhDiskInnerRadius: '12', bhDiskOuterRadius: '-1',
    bhMouseInfluence: 'Infinity', bhStarsEnabled: '0', bhDiskRotationSpeed: 'Infinity',
    bhStarBackgroundColor: '#f80', bhNebula1Color: 'url(javascript:bad)',
  });
  root.button.children[0].textContent = '';
  const stop = s.init();
  root.view(true);
  const { uniform } = s.contexts[0];
  assert.deepEqual(uniform.u_bhCenter, [0.68, 0.08]);
  assert.equal(uniform.u_diskInner, 5);
  assert.equal(uniform.u_diskOuter, 6);
  assert.equal(uniform.u_starsEnabled, 0);
  assert.equal(uniform.u_diskRotationSpeed, -8.7);
  assert.deepEqual(uniform.u_starBgColor, [1, 136 / 255, 0]);
  assert.deepEqual(uniform.u_nebula1Color, [17 / 255, 56 / 255, 68 / 255]);
  assert.equal(root.button.hidden, true);
  assert.equal(s.frames.size, 0);
  stop();
});

for (const fault of ['unavailable', 'compile', 'link', 'buffer', 'lost']) {
  test('static fallback and complete cleanup on WebGL failure: ' + fault, () => {
    const s = scene({ fault });
    const [root] = s.roots;
    const stop = s.init();
    root.view(true);
    if (fault === 'lost') root.canvas.dispatchEvent(new Event('webglcontextlost'));
    assert.equal(root.button.hidden, true);
    assert.ok(root.classList.has('sectionParticles02--fallback'));
    assert.equal(s.observed.size, 0);
    assert.equal(s.frames.size, 0);
    stop();
    assert.ok(s.contexts.every(gl => gl.resources.size === 0 && gl.releases === 1));
  });
}
