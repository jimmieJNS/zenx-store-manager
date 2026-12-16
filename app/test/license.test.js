const assert = require('assert');
const crypto = require('crypto');
const L = require('../src/license');

// Throwaway keypair for tests ONLY — the app embeds JNS's real public key.
const { publicKey, privateKey } = crypto.generateKeyPairSync('ed25519');
const pubPem = publicKey.export({ type: 'spki', format: 'pem' });
function makeKey(payload, signWith) {
  const bytes = Buffer.from(JSON.stringify(payload), 'utf8');
  const sig = crypto.sign(null, bytes, signWith || privateKey);
  return 'ZENX-PRO-' + bytes.toString('base64url') + '.' + sig.toString('base64url');
}
const lifetime = { v: 1, edition: 'pro', id: 'test-1', name: 'Test User',
  email: 'test@example.com', issued: '2026-12-15', expires: null, features: ['all'] };
const key = makeKey(lifetime);

let v = L.verifyLicenseKey(key, pubPem);
assert.strictEqual(v.ok, true);
assert.strictEqual(v.payload.name, 'Test User');
assert.strictEqual(v.payload.expires, null);

// Tampered payload (name swapped, original signature kept) must fail.
const tamperedPayload = Buffer.from(JSON.stringify({ ...lifetime, name: 'Mallory' })).toString('base64url');
assert.strictEqual(L.verifyLicenseKey('ZENX-PRO-' + tamperedPayload + '.' + key.split('.')[1], pubPem).ok, false);

// Signed by a different key must fail.
const other = crypto.generateKeyPairSync('ed25519');
assert.strictEqual(L.verifyLicenseKey(makeKey(lifetime, other.privateKey), pubPem).ok, false);

// Canonical base64url: flipping trailing padding bits of the signature must
// be rejected even though it decodes to the same bytes.
const [head, sigSeg] = key.split('.');
const alphabet = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-_';
const last = sigSeg[sigSeg.length - 1];
const flipped = alphabet[alphabet.indexOf(last) ^ 1]; // low bit = padding for 64-byte sig
if (flipped !== last) {
  const nonCanonical = head + '.' + sigSeg.slice(0, -1) + flipped;
  // sanity: it really does decode to the same signature bytes
  assert.ok(Buffer.from(sigSeg, 'base64url').equals(Buffer.from(nonCanonical.split('.')[1], 'base64url')));
  assert.strictEqual(L.verifyLicenseKey(nonCanonical, pubPem).ok, false);
}
// Padded (non-canonical) segments are rejected too.
assert.strictEqual(L.parseLicenseKey(key + '=').ok, false);

// Expired license: signature valid, but past expiry.
v = L.verifyLicenseKey(makeKey({ ...lifetime, expires: '2020-01-01' }), pubPem);
assert.strictEqual(v.ok, false);
assert.strictEqual(v.expired, true);

// Garbage / wrong prefix / wrong edition.
assert.strictEqual(L.verifyLicenseKey('hello', pubPem).ok, false);
assert.strictEqual(L.verifyLicenseKey(makeKey({ ...lifetime, edition: 'free' }), pubPem).ok, false);
assert.strictEqual(L.parseLicenseKey('').ok, false);

// Fully unlocked: everyone is Pro, license or not. No trial, no caps,
// no gated tabs. A verified key only adds the licensee name.
assert.strictEqual(L.computeEdition({ verification: { ok: true, payload: lifetime } }).edition, 'pro');
assert.strictEqual(L.computeEdition({ verification: { ok: true, payload: lifetime } }).name, lifetime.name);
assert.strictEqual(L.computeEdition({ trialStart: '2026-12-10T12:00:00Z', trialUsed: true }).edition, 'pro');
assert.strictEqual(L.computeEdition(null).edition, 'pro');
assert.strictEqual(L.TRIAL_DAYS, undefined);
for (const a of ['productsPush', 'ordersPush', 'customersPush', 'importRows', 'exportRows', 'bulkEdit'])
  assert.strictEqual(L.capFor(a, 'free'), Infinity, a + ' must be unlimited');
for (const t of ['books', 'configuration', 'users', 'raweditor', 'customsql', 'ebay', 'quickbooks'])
  assert.strictEqual(L.isProTab(t), false, t + ' must not be gated');
assert.strictEqual(L.isUnlocked('pro'), true);
assert.strictEqual(L.isUnlocked('free'), true);
assert.strictEqual(L.isUnlocked(undefined), true);

console.log('license tests passed (ed25519 verify, tamper/canonical/expiry, fully unlocked, no caps/gates)');
