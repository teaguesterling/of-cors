import assert from 'node:assert/strict';
import { test } from 'node:test';
import { webcrypto } from 'node:crypto';
import { useStore, saveSettings, loadSettings, SETTINGS_COLLECTION } from '../../web/settings.js';

globalThis.crypto ??= webcrypto;
const SITE = 'host.example/page.html';
const CORS = { 'Access-Control-Allow-Origin': 'https://marker-origin.example', 'Access-Control-Max-Age': '600' };

// ---- a store that records what it is asked, for the checks that need no real client ----
function recordingStore() {
  const calls = [];
  const docs = new Map();
  return {
    calls,
    docs: col => ({
      async set(key, body) { calls.push(['set', col, key, body]); docs.set(`${col}/${key}`, body); },
      async get(key) {
        calls.push(['get', col, key]);
        return docs.has(`${col}/${key}`) ? { exists: true, data: () => docs.get(`${col}/${key}`) } : { exists: false, data: () => { throw new Error('no doc'); } };
      },
    }),
  };
}

test('settings go to the one sealed collection, under a key that does not name the site', async () => {
  const s = recordingStore();
  useStore(s);
  await saveSettings(SITE, CORS);
  assert.equal(s.calls.length, 1);
  const [, col, key] = s.calls[0];
  assert.equal(col, SETTINGS_COLLECTION);
  assert.ok(!key.includes('host.example') && !key.includes('page.html'), `key leaks the site: ${key}`);
  assert.match(key, /^site\/[0-9a-f]{64}$/);
});

test('loadSettings returns what was saved, and null for a site never saved', async () => {
  useStore(recordingStore());
  await saveSettings(SITE, CORS);
  assert.deepEqual(await loadSettings(SITE), CORS);
  assert.equal(await loadSettings('other.example/'), null);
});

test('a read error is an error, not null', async () => {
  useStore({ docs: () => ({ get: async () => ({ exists: true, data: () => { const e = new Error('sealed with key "k1", and this client holds "k2"'); e.code = 'seal_failed'; throw e; } }) }) });
  await assert.rejects(loadSettings(SITE), e => e.code === 'seal_failed');
  useStore({ docs: () => ({ get: async () => { throw Object.assign(new Error('down'), { status: 503 }); } }) });
  await assert.rejects(loadSettings(SITE), /down/);
});

test('only the six CORS names with text values are saved', async () => {
  const s = recordingStore();
  useStore(s);
  await assert.rejects(saveSettings(SITE, { 'Set-Cookie': 'a=b' }), /not a CORS setting/);
  await assert.rejects(saveSettings(SITE, { 'Access-Control-Max-Age': 600 }), /text/);
  await assert.rejects(saveSettings('', CORS), /site/);
  await assert.rejects(saveSettings('x'.repeat(300), CORS), /site/);
  assert.equal(s.calls.length, 0, 'nothing was sent');
});

test('no store is an error, never a silent no-op', async () => {
  useStore(null);
  await assert.rejects(saveSettings(SITE, CORS), /store/);
  await assert.rejects(loadSettings(SITE), /store/);
});

// ---- the real utote client, against an in-memory relay. Needs the client's path (it is not in this repo). ----
const CLIENT = process.env.OF_CORS_UTOTE_CLIENT;
const real = CLIENT ? test : test.skip;
if (!CLIENT) console.log('# SKIPPED: OF_CORS_UTOTE_CLIENT is not set, so the sealed-collection checks with the real client did NOT run');

function relay() {
  const store = new Map(), puts = [];
  const transport = async (url, init = {}) => {
    const m = /\/ns\/([^/]+\/[^/]+\/[^/]+)\/docs\/([^/]+)\/(.+)$/.exec(String(url));
    const reply = (status, body) => ({ ok: status < 400, status, statusText: String(status), headers: new Headers(), json: async () => body, text: async () => JSON.stringify(body) });
    if (/\/manifest$/.test(String(url))) return reply(200, { app: 'of-cors', schema: 1, needs: { docs: { [SETTINGS_COLLECTION]: { key: 'site/{id}' } } } });   // sealed: no "sealed": false
    if (!m) return reply(404, { error: 'not_found' });
    const id = `${m[2]}/${m[3]}`;
    if (init.method === 'PUT') {
      puts.push({ col: m[2], key: decodeURIComponent(m[3]), text: init.body });
      const cur = store.get(id);
      const version = (cur?.version ?? 0) + 1;
      store.set(id, { version, body: JSON.parse(init.body) });
      return reply(200, { key: decodeURIComponent(m[3]), version, updated_at: new Date().toISOString() });
    }
    if (init.method === 'GET' || !init.method) {
      const cur = store.get(id);
      return cur ? reply(200, { key: decodeURIComponent(m[3]), version: cur.version, body: cur.body, updated_at: 'x', updated_by: 'y' }) : reply(404, { error: 'not_found', message: 'no such doc' });
    }
    return reply(405, { error: 'method' });
  };
  return { transport, puts, store };
}

async function sealedStore(Store, transport, kid = 'k1', key) {
  const s = new Store({ token: 't', host: 'relay.example', ns: 'conf/of-cors/test', transport });
  key ??= await crypto.subtle.generateKey({ name: 'AES-GCM', length: 256 }, false, ['encrypt', 'decrypt']);
  s.useKeys({ [SETTINGS_COLLECTION]: { key, kid } }, { vault: 'v-test', writer: 'w-test' });
  return { s, key };
}

real('with the real client, the relay sees only ciphertext', async () => {
  const { Store } = await import(CLIENT);
  const r = relay();
  const { s } = await sealedStore(Store, r.transport);
  useStore(s);
  await saveSettings(SITE, CORS);
  assert.equal(r.puts.length, 1);
  const text = r.puts[0].text;
  for (const secret of ['marker-origin', 'host.example', 'Access-Control', '600']) assert.ok(!text.includes(secret), `the relay saw: ${secret}`);
  const body = JSON.parse(text);
  assert.equal(body.sealed.alg, 'A256GCM');
  assert.equal(body.sealed.kid, 'k1');
  assert.ok(!r.puts[0].key.includes('host.example'));
  assert.deepEqual(await loadSettings(SITE), CORS, 'it opens again with the key');
});

real('with the real client, an unsealed body never goes to the collection', async () => {
  const { Store } = await import(CLIENT);
  const r = relay();
  const s = new Store({ token: 't', host: 'relay.example', ns: 'conf/of-cors/test', transport: r.transport });   // no useKeys: no key on this device
  useStore(s);
  await assert.rejects(saveSettings(SITE, CORS), e => e.code === 'no_keys');
  assert.equal(r.puts.length, 0, 'no request carried the settings');
});

real('with the real client, a document sealed with a key this device lacks is an error, not null', async () => {
  const { Store } = await import(CLIENT);
  const r = relay();
  const a = await sealedStore(Store, r.transport, 'k1');
  useStore(a.s);
  await saveSettings(SITE, CORS);
  const b = await sealedStore(Store, r.transport, 'k2');   // another device, another key id
  useStore(b.s);
  await assert.rejects(loadSettings(SITE), e => e.code === 'seal_failed');
});
