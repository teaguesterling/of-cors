// Per-site CORS settings, kept in a sealed utote collection so they follow the user across devices.
// Runs in the app-host page only. The key material lives in the utote client the page was given
// (useStore), never here. The relay sees ciphertext, and a key that does not name the site.
export const SETTINGS_COLLECTION = 'site-settings';

const CORS_NAMES = new Set([
  'Access-Control-Allow-Origin', 'Access-Control-Allow-Methods', 'Access-Control-Allow-Headers',
  'Access-Control-Max-Age', 'Access-Control-Allow-Credentials', 'Access-Control-Expose-Headers',
]);

let store = null;

/** Gives this module the unlocked utote Store. Pass null to clear it. */
export function useStore(s) { store = s; }

function docs() {
  if (!store) throw new Error('no utote store: call useStore first');
  return store.docs(SETTINGS_COLLECTION);
}

function checkSite(site) {
  if (typeof site !== 'string' || site === '' || site.length > 200) throw new TypeError('site must be text of 1 to 200 characters');
}

async function keyFor(site) {
  const bytes = new TextEncoder().encode(site);
  const hash = await crypto.subtle.digest('SHA-256', bytes);
  return 'site/' + [...new Uint8Array(hash)].map(b => b.toString(16).padStart(2, '0')).join('');
}

/** Saves the CORS settings for a site. Rejects before any request if a name or value is not allowed. */
export async function saveSettings(site, cors) {
  checkSite(site);
  const clean = {};
  for (const [name, value] of Object.entries(cors ?? {})) {
    if (!CORS_NAMES.has(name)) throw new TypeError(`${name} is not a CORS setting this site keeps`);
    if (typeof value !== 'string') throw new TypeError(`${name} must be text`);
    clean[name] = value;
  }
  const d = docs();
  await d.set(await keyFor(site), { site, cors: clean });
}

/** The saved settings for a site, or null when none were saved. A read that fails is an error, never null. */
export async function loadSettings(site) {
  checkSite(site);
  const snap = await docs().get(await keyFor(site));
  if (!snap.exists) return null;
  return snap.data().cors;
}
