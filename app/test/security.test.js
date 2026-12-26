// Security helpers (2026-12-24): step-up code format, token expiry
// warning, Melio step-up notice. Server enforces all of it; these are
// the client-side phrasing/format guards.
const assert = require('assert');
const V = require('../src/views32');

assert.strictEqual(V.isStepUpCode('123456'), true);
assert.strictEqual(V.isStepUpCode('123 456'), true);
assert.strictEqual(V.isStepUpCode('12345'), false);
assert.strictEqual(V.isStepUpCode('1234567'), false);
assert.strictEqual(V.isStepUpCode('abcdef'), false);
assert.strictEqual(V.isStepUpCode(''), false);
assert.strictEqual(V.isStepUpCode(null), false);
assert.strictEqual(V.normalizeStepUpCode(' 123-456 '), '123456');
assert.strictEqual(V.normalizeStepUpCode(null), '');

assert.strictEqual(V.tokenExpiryWarning(null), '');
assert.strictEqual(V.tokenExpiryWarning({ token_expiring_soon: false }), '');
const warn = V.tokenExpiryWarning({
  token_expiring_soon: true, token_expires_at: '2027-01-05 09:00:00',
  token_days_left: 5 });
assert.ok(warn.includes('2027-01-05') && warn.includes('5 days left')
  && warn.includes('rotate'), warn);
assert.ok(V.tokenExpiryWarning({ token_expiring_soon: true, token_days_left: 1 })
  .includes('1 day left'));

assert.ok(V.melioStepUpNotice({ stepup_enrolled: true }).includes('no skip'));
assert.ok(V.melioStepUpNotice({ stepup_enrolled: false }).includes('refused'));
assert.ok(V.melioStepUpNotice(null).includes('refused'));

console.log('security.test.js: ALL PASS');
