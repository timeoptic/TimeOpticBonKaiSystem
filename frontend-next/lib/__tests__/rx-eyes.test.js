import test from 'node:test';
import assert from 'node:assert/strict';
import { eyesBody, eyesProblem, NEW_EYE, NO_LENS, withPrice } from '../../stockmod/screens/rx/eyes.ts';

const lens = { brand: 'Hitop', model: '1.5 hard', design: 'Single' };
const same = { right: lens, left: lens };
const R = { ...NEW_EYE, sph: '-4.50', cyl: '-1.50', axis: '13' };
const L = { ...NEW_EYE, sph: '-2.75', cyl: '-2.00', axis: '174' };

test('two eyes: one body each, R first, own powers, shared lens, note and branch', () => {
  const eyes = withPrice({ right: R, left: L }, 'right', '550');
  assert.equal(eyesProblem(eyes, same), null);
  const [r, l] = eyesBody(eyes, same, { note: ' 61246 ', branchId: 3 });
  assert.deepEqual([r.eye_side, r.sph, r.cyl, r.axis, r.sale_price], ['right', '-4.50', '-1.50', '13', '550']);
  assert.deepEqual([l.eye_side, l.sph, l.cyl, l.axis, l.sale_price], ['left', '-2.75', '-2.00', '174', '550']);
  assert.deepEqual([r.note, l.note, r.brand, l.brand, l.branch_id], ['61246', '61246', 'Hitop', 'Hitop', 3]);
});

test('price follows the other eye only until it is edited', () => {
  let eyes = withPrice({ right: R, left: L }, 'right', '550');
  eyes = withPrice(eyes, 'left', '700');
  eyes = withPrice(eyes, 'right', '600');
  assert.deepEqual([eyes.right.price, eyes.left.price], ['600', '700']);
});

test('one eye only; an eye that is off is neither checked nor sent', () => {
  const eyes = { right: { ...NEW_EYE, on: false }, left: L };
  assert.equal(eyesProblem(eyes, same), null);
  assert.deepEqual(eyesBody(eyes, same, { note: '', branchId: null }).map((b) => b.eye_side), ['left']);
});

test('refuses: no eye, no lens, no SPH, CYL without AX, bad price', () => {
  const p = (r, l = L, lenses = same) => eyesProblem({ right: r, left: l }, lenses);
  assert.match(p({ ...R, on: false }, { ...L, on: false }), /หนึ่งข้าง/);
  assert.match(p(R, L, { right: lens, left: NO_LENS }), /เลนส์อะไร.*L ตาซ้าย/);
  assert.match(p({ ...R, sph: '' }), /^R ตาขวา: ใส่ SPH/);
  assert.match(p(R, { ...L, axis: '' }), /^L ตาซ้าย: มี CYL/);
  assert.equal(p({ ...R, cyl: '0.00', axis: '' }), null);
  assert.match(p({ ...R, price: 'x' }), /ราคาขาย/);
});
