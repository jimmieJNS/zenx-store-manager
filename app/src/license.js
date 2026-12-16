// zenX Store Manager — fully unlocked Pro for everyone. No Free edition, no trial, no popup.
// License keys are optional: existing keys still verify and show the licensee name.
// Key format: 'ZENX-PRO-' + base64url(JSON payload) + '.' + base64url(Ed25519 sig)
// Payload: {v:1, edition:'pro', id, name, email, issued, expires:null|'YYYY-MM-DD', features:['all']}
// Verification happens in the Electron main process (Node crypto); this module
// is shared so tests can verify with a throwaway keypair and the renderer can
// use the payload parser + free-limit helpers without Node.
(function (root) {
  'use strict';
  const PREFIX = 'ZENX-PRO-';
  const FREE_LIMITS = {}; // no caps — fully unlocked
  const PRO_TABS = []; // nothing is gated

  function b64urlToBytes(s) {
    s = String(s).replace(/-/g, '+').replace(/_/g, '/');
    while (s.length % 4) s += '=';
    if (typeof Buffer !== 'undefined') return Buffer.from(s, 'base64');
    const bin = atob(s), u8 = new Uint8Array(bin.length);
    for (let i = 0; i < bin.length; i++) u8[i] = bin.charCodeAt(i);
    return u8;
  }
  function bytesToB64url(bytes) {
    if (typeof Buffer !== 'undefined') return Buffer.from(bytes).toString('base64url');
    let bin = '';
    const u8 = bytes instanceof Uint8Array ? bytes : new Uint8Array(bytes);
    for (let i = 0; i < u8.length; i += 0x8000) bin += String.fromCharCode.apply(null, u8.subarray(i, i + 0x8000));
    return btoa(bin).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  }
  function bytesToText(bytes) {
    if (typeof Buffer !== 'undefined' && Buffer.isBuffer(bytes)) return bytes.toString('utf8');
    return new TextDecoder().decode(bytes);
  }

  // Parse (no signature check) — renderer-safe.
  function parseLicenseKey(key) {
    const k = String(key || '').trim();
    if (!k.startsWith(PREFIX)) return { ok: false, error: 'License key must start with ' + PREFIX };
    const rest = k.slice(PREFIX.length);
    const dot = rest.lastIndexOf('.');
    if (dot < 1 || dot === rest.length - 1) return { ok: false, error: 'License key is malformed (missing signature part).' };
    let payloadBytes, sigBytes, payload;
    try {
      payloadBytes = b64urlToBytes(rest.slice(0, dot));
      sigBytes = b64urlToBytes(rest.slice(dot + 1));
      payload = JSON.parse(bytesToText(payloadBytes));
    } catch { return { ok: false, error: 'License key could not be decoded.' }; }
    // Canonical base64url only: re-encoding must reproduce both segments
    // exactly, otherwise flipping trailing padding bits could still verify.
    if (bytesToB64url(payloadBytes) !== rest.slice(0, dot) ||
        bytesToB64url(sigBytes) !== rest.slice(dot + 1))
      return { ok: false, error: 'License key is not in canonical form.' };
    if (!payload || payload.v !== 1 || payload.edition !== 'pro')
      return { ok: false, error: 'License key payload is not a Pro license.' };
    return { ok: true, payload, payloadBytes, sigBytes };
  }

  // Full Ed25519 verification. Node/main-process only (needs crypto).
  function verifyLicenseKey(key, publicKeyPem) {
    const parsed = parseLicenseKey(key);
    if (!parsed.ok) return parsed;
    let crypto;
    try { crypto = require('crypto'); } catch { return { ok: false, error: 'Verification unavailable in this context.' }; }
    let valid = false;
    try {
      valid = crypto.verify(null, parsed.payloadBytes,
        crypto.createPublicKey(publicKeyPem), parsed.sigBytes);
    } catch { valid = false; }
    if (!valid) return { ok: false, error: 'License key signature does not verify.' };
    const p = parsed.payload;
    if (p.expires && String(p.expires) < new Date().toISOString().slice(0, 10))
      return { ok: false, expired: true, payload: p, error: 'This Pro license expired on ' + p.expires + '.' };
    return { ok: true, payload: p };
  }

  // Fully unlocked for everyone. A verified key only adds the licensee name.
  function computeEdition(stored) {
    const s = stored || {};
    if (s.verification && s.verification.ok && s.verification.payload) {
      const p = s.verification.payload;
      return { edition: 'pro', name: p.name || '', email: p.email || '', id: p.id || '',
        expires: p.expires || null };
    }
    return { edition: 'pro', name: '', expires: null };
  }

  const isUnlocked = () => true; // fully unlocked, license or not
  function capFor() { return Infinity; }
  const isProTab = () => false; // no gated views

  const api = { PREFIX, FREE_LIMITS, PRO_TABS, parseLicenseKey, verifyLicenseKey,
    computeEdition, isUnlocked, capFor, isProTab };
  if (typeof module !== 'undefined') module.exports = api; else root.ZenxLicense = api;
})(typeof window !== 'undefined' ? window : globalThis);
