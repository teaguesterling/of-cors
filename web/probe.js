// Finds out which CORS headers a target sends. One OPTIONS and one GET, from the user's browser,
// to the target only. It sends no Authorization header, no cookie and no body, and reports to no server.
export const TIMEOUT_MS = 5000;

const KEEP = /^(access-control-[a-z-]+|content-type)$/;

function pick(headers) {
  const out = {};
  for (const [name, value] of headers) {
    if (KEEP.test(name.toLowerCase())) out[name.toLowerCase()] = value;
  }
  return out;
}

async function one(fetchFn, url, method, timeoutMs) {
  const controller = new AbortController();
  const timer = setTimeout(() => controller.abort(), timeoutMs);
  try {
    const res = await fetchFn(url, {
      method,
      mode: 'cors',
      credentials: 'omit',
      cache: 'no-store',
      redirect: 'error',
      referrerPolicy: 'no-referrer',
      signal: controller.signal,
    });
    return pick(res.headers);
  } catch {
    return null;   // blocked, refused or timed out: the page cannot read this reply
  } finally {
    clearTimeout(timer);
  }
}

/** @returns {Promise<{options: object|null, get: object|null, status: 'ok'|'unknown'}>} */
export async function probe(targetUrl, { fetch: fetchFn = globalThis.fetch, timeoutMs = TIMEOUT_MS } = {}) {
  if (!/^https?:\/\//i.test(String(targetUrl))) throw new TypeError('probe needs an http or https URL');
  const options = await one(fetchFn, targetUrl, 'OPTIONS', timeoutMs);
  const get = await one(fetchFn, targetUrl, 'GET', timeoutMs);
  return { options, get, status: options || get ? 'ok' : 'unknown' };
}
