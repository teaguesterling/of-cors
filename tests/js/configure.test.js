import assert from 'node:assert/strict';
import { test } from 'node:test';
import { corsFromEntries, serveFields, typeOf } from '../../web/configure.js';

test('corsFromEntries keeps only the six CORS names, with a value', () => {
  const cors = corsFromEntries([
    ['url', 'https://a.example/'], ['serve', 'https'], ['cache', '1'],
    ['Access-Control-Allow-Origin', 'https://b.example'], ['Access-Control-Max-Age', ''], ['Access-Control-Allow-Credentials', 'true'],
    ['Set-Cookie', 'a=b'], ['access-control-allow-methods', 'GET'],
  ]);
  // Names match without regard to case, as HeaderPolicy does, and come out in the canonical spelling.
  assert.deepEqual(cors, {
    'Access-Control-Allow-Origin': 'https://b.example',
    'Access-Control-Allow-Credentials': 'true',
    'Access-Control-Allow-Methods': 'GET',
  });
});

test('serveFields posts token, body, cors[..], base and type, and nothing else', () => {
  const f = serveFields({ token: 't', body: '<p>x</p>', cors: { 'Access-Control-Allow-Origin': '*' }, base: 'https://a.example/app/', type: 'text/html' });
  assert.deepEqual(f, [
    ['token', 't'], ['body', '<p>x</p>'], ['cors[Access-Control-Allow-Origin]', '*'], ['base', 'https://a.example/app/'], ['type', 'text/html'],
  ]);
});

test('typeOf takes the media type from a Content-Type and falls back to html', () => {
  assert.equal(typeOf('application/json; charset=utf-8'), 'application/json');
  assert.equal(typeOf('TEXT/HTML'), 'text/html');
  assert.equal(typeOf('application/pdf'), 'text/html');
  assert.equal(typeOf(null), 'text/html');
});

test('the page has no key or cookie in what it posts', () => {
  const names = serveFields({ token: 't', body: 'b', cors: {}, base: 'https://a.example/', type: 'text/html' }).map(([n]) => n.toLowerCase());
  assert.ok(!names.some(n => n.includes('authorization') || n.includes('cookie')));
});
