import assert from 'node:assert/strict';
import { test } from 'node:test';
import { probe, TIMEOUT_MS } from '../../web/probe.js';

const URL_ = 'https://device.local:8080/app/';
const reply = (headers = {}, status = 200) => ({ status, ok: status < 400, headers: new Headers(headers) });

function recorder(answer) {
  const calls = [];
  const fetch = async (url, init) => { calls.push({ url: String(url), init: init ?? {} }); return answer(init?.method, init); };
  return { fetch, calls };
}

test('probe sends one OPTIONS and one GET, in that order, to the target only', async () => {
  const { fetch, calls } = recorder(() => reply({ 'access-control-allow-origin': '*' }));
  const out = await probe(URL_, { fetch });
  assert.deepEqual(calls.map(c => c.init.method), ['OPTIONS', 'GET']);
  assert.ok(calls.every(c => c.url === URL_), 'no other URL is called');
  assert.equal(out.status, 'ok');
  assert.equal(out.options['access-control-allow-origin'], '*');
  assert.equal(out.get['access-control-allow-origin'], '*');
});

test('probe times out at 5000 ms', async () => {
  assert.equal(TIMEOUT_MS, 5000);
  const { fetch } = recorder((_m, init) => new Promise((_res, rej) => init.signal.addEventListener('abort', () => rej(new DOMException('aborted', 'AbortError')))));
  const started = Date.now();
  const out = await probe(URL_, { fetch, timeoutMs: 30 });
  assert.deepEqual([out.options, out.get, out.status], [null, null, 'unknown']);
  assert.ok(Date.now() - started < 1000, 'both requests stopped by their own timeout');
});

test('probe never sends an Authorization header, cookies or a body', async () => {
  const { fetch, calls } = recorder(() => reply());
  await probe(URL_, { fetch });
  for (const { init } of calls) {
    const names = Object.keys(init.headers ?? {}).map(n => n.toLowerCase());
    assert.ok(!names.includes('authorization'), 'no Authorization header');
    assert.ok(!names.includes('cookie'));
    assert.equal(init.credentials, 'omit');
    assert.equal(init.body, undefined, 'nothing is posted');
    assert.equal(init.redirect, 'error', 'a redirect is not followed to another host');
    assert.equal(init.referrerPolicy, 'no-referrer');
  }
});

test('probe posts nothing back: no call goes to any URL but the target', async () => {
  const seen = [];
  globalThis.XMLHttpRequest = class { constructor() { seen.push('xhr'); } };
  globalThis.navigator = { sendBeacon: () => { seen.push('beacon'); } };
  const { fetch, calls } = recorder(() => reply());
  await probe(URL_, { fetch });
  assert.deepEqual(seen, []);
  assert.equal(calls.length, 2);
  delete globalThis.XMLHttpRequest;
});

test('one failed request does not hide the other', async () => {
  const { fetch } = recorder(m => { if (m === 'OPTIONS') throw new TypeError('blocked'); return reply({ 'access-control-allow-origin': 'https://a.example' }); });
  const out = await probe(URL_, { fetch });
  assert.equal(out.options, null);
  assert.equal(out.get['access-control-allow-origin'], 'https://a.example');
  assert.equal(out.status, 'ok');
});

test('only CORS headers and the content type are returned', async () => {
  const { fetch } = recorder(() => reply({ 'access-control-max-age': '600', 'content-type': 'text/html', 'set-cookie-x': 'a', 'x-secret': 'k' }));
  const out = await probe(URL_, { fetch });
  assert.deepEqual(Object.keys(out.get).sort(), ['access-control-max-age', 'content-type']);
});

test('a target that is not http(s) is refused before any request', async () => {
  const { fetch, calls } = recorder(() => reply());
  for (const bad of ['javascript:alert(1)', 'file:///x', 'data:text/html,x', '', 'a.example']) {
    await assert.rejects(probe(bad, { fetch }), /http/);
  }
  assert.equal(calls.length, 0);
});
