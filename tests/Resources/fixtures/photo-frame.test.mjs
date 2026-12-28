import assert from 'node:assert/strict';
import test from 'node:test';
import {photoFrame, pointerRatio} from '../../../resources/js/_photoFrame.mjs';

// The long axis of a portrait in a landscape viewer travels much further
// than the zoom alone would suggest. Swapping both axes must mirror it.
for (const [zoom, width, height, dx, dy] of [
  [1,   1024, 1366,   0,  726],
  [1.2, 1229, 1639, 205,  999],
  [1.3, 1332, 1775, 308, 1135],
]) {
  test(`crossed aspect ratios cover both axes at zoom ${zoom}`, () => {
    assert.deepEqual(photoFrame(1024, 640, 900, 1200, zoom), {width, height, dx, dy});
    assert.deepEqual(photoFrame(640, 1024, 1200, 900, zoom),
      {width: height, height: width, dx: dy, dy: dx});
  });
}

test('default slider zoom is preserved and a matching frame at zoom 1 has no travel', () => {
  assert.deepEqual(photoFrame(1024, 640, 900, 1200), {width: 1106, height: 1475, dx: 82, dy: 835});
  assert.deepEqual(photoFrame(800, 600, 1600, 1200, 1), {width: 800, height: 600, dx: 0, dy: 0});
});

test('the pointer stops at the four-percent margins and stays bounded outside the viewer', () => {
  for (const [position, ratio] of [
    [-100, 0], [0, 0], [39, 0], [40, 0], [270, .25], [500, .5],
    [730, .75], [960, 1], [961, 1], [1000, 1], [1100, 1],
  ]) {
    const actual = pointerRatio(position, 1000);
    assert.ok(actual >= 0 && actual <= 1);
    assert.ok(Math.abs(actual - ratio) < 1e-12, `pointer at ${position}: ${actual} instead of ${ratio}`);
  }
});

test('the centre and four corners expose the full crop with no empty strip', () => {
  for (const [w, h, pw, ph] of [[1024, 640, 900, 1200], [640, 1024, 1200, 900]]) {
    const frame = photoFrame(w, h, pw, ph, 1.2);
    for (const [x, y] of [[0, 0], [1, 0], [1, 1], [0, 1], [.5, .5]]) {
      const left = frame.dx * pointerRatio(w * x, w);
      const top = frame.dy * pointerRatio(h * y, h);
      assert.equal(left, (frame.width - w) * x);
      assert.equal(top, (frame.height - h) * y);
      assert.ok(left >= 0 && left + w <= frame.width);
      assert.ok(top >= 0 && top + h <= frame.height);
    }
  }
});
