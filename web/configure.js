// The /configure page. Everything here runs in the user's browser, on a click, never on load.
import { probe } from './probe.js';

const CORS_NAMES = new Map([
  'Access-Control-Allow-Origin', 'Access-Control-Allow-Methods', 'Access-Control-Allow-Headers',
  'Access-Control-Max-Age', 'Access-Control-Allow-Credentials', 'Access-Control-Expose-Headers',
].map(n => [n.toLowerCase(), n]));

const SERVED_TYPES = new Set([
  'text/html', 'application/xhtml+xml', 'image/svg+xml', 'text/xml', 'application/xml',
  'application/json', 'text/plain', 'text/javascript', 'text/css', 'image/png', 'image/jpeg', 'image/gif', 'image/webp',
]);

/** The CORS settings in a form, as an object. Empty values and other fields are left out. */
export function corsFromEntries(entries) {
  const out = {};
  for (const [name, value] of entries) {
    const canon = CORS_NAMES.get(String(name).toLowerCase());
    if (canon && String(value) !== '') out[canon] = String(value);
  }
  return out;
}

/** The media type of a Content-Type header, or text/html when it is not one the site serves. */
export function typeOf(contentType) {
  const t = String(contentType ?? '').split(';')[0].trim().toLowerCase();
  return SERVED_TYPES.has(t) ? t : 'text/html';
}

/** The fields of the POST to the echo host. */
export function serveFields({ token, body, cors, base, type }) {
  return [
    ['token', token],
    ['body', body],
    ...Object.entries(cors).map(([k, v]) => [`cors[${k}]`, v]),
    ['base', base],
    ['type', type],
  ];
}

function show(el, text) { el.textContent = text; el.hidden = false; }

async function run(form) {
  const note = document.getElementById('probe-result');
  const target = form.dataset.target;
  if (!target || !form.serve.value) { show(note, 'Choose how to serve the page first.'); return; }

  const found = await probe(target);
  show(note, found.status === 'ok' ? 'The target answered. Downloading it now.' : 'The target did not answer a probe. Trying the download anyway.');

  const page = await fetch(target, { credentials: 'omit', referrerPolicy: 'no-referrer', redirect: 'error' });
  const body = await page.text();
  const type = typeOf(page.headers.get('content-type'));
  const token = (await (await fetch('/token', { credentials: 'same-origin' })).json()).token;

  const out = document.createElement('form');
  out.method = 'post';
  out.action = form.dataset.echo;
  out.target = '_blank';
  out.hidden = true;
  const base = new URL('./', target).href;
  for (const [name, value] of serveFields({ token, body, cors: corsFromEntries(new FormData(form)), base, type })) {
    const input = document.createElement('input');
    input.type = 'hidden';
    input.name = name;
    input.value = value;
    out.append(input);
  }
  document.body.append(out);
  out.submit();
  out.remove();
}

if (typeof document !== 'undefined') {
  const form = document.getElementById('serve-form');
  form?.addEventListener('submit', e => {
    e.preventDefault();
    run(form).catch(err => show(document.getElementById('probe-result'), `Could not finish: ${err.message}`));
  });
}
