<!doctype html>
<html lang="<?= esc(service('request')->getLocale(), 'attr') ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<meta name="robots" content="noindex">
<title><?= esc(lang('Cluster.balance.connecting')) ?></title>
<style>body{font:16px system-ui,sans-serif;display:grid;place-items:center;min-height:90vh;margin:0}</style>
</head>
<body>
<p id="msg"><?= esc(lang('Cluster.balance.connecting')) ?></p>
<noscript><a href="<?= esc($config['scope'], 'attr') ?>?_cn=1"><?= esc(lang('Cluster.balance.continue')) ?></a></noscript>
<script>
const CONFIG = <?= json_encode($config, JSON_HEX_TAG | JSON_HEX_AMP | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?>;
const NODES = CONFIG.nodes, KEY = 'cluster.node', TIMEOUT = 2500, FRESH = 60000, KEEP = 1.3;

const store = {
  get() { try { return JSON.parse(localStorage.getItem(KEY)); } catch { return null; } },
  set(v) { try { localStorage.setItem(KEY, JSON.stringify(v)); } catch {} },
};
const sleep = ms => new Promise(r => setTimeout(r, ms));

// The service worker also shows this page in place of one that failed to load
let worker = Promise.resolve();
if ('serviceWorker' in navigator) {
  worker = navigator.serviceWorker.register(CONFIG.worker, { scope: CONFIG.scope })
    .then(() => navigator.serviceWorker.ready).catch(() => {});
}

// Only a path on the chosen node, never another site
function target() {
  const q = new URLSearchParams(location.search);
  let to = location.pathname === CONFIG.start ? (q.get('to') || CONFIG.scope) : location.pathname + location.search;
  if (to[0] !== '/' || to[1] === '/' || to[1] === '\\') to = CONFIG.scope;
  return to;
}

async function go(name) {
  // Leaving at once could stop the service worker before it is installed
  await Promise.race([worker, sleep(1500)]);
  const base = new URL(NODES[name]);
  const u = new URL(target(), base.origin);
  if (u.origin !== base.origin) return location.replace(base.href + '?_cn=1');
  u.searchParams.set('_cn', '1');
  location.replace(u.href);
}

async function probe(name) {
  const stop = new AbortController();
  const timer = setTimeout(() => stop.abort(), TIMEOUT);
  const start = performance.now();
  try {
    const r = await fetch(new URL(CONFIG.ping, NODES[name]), { cache: 'no-store', credentials: 'omit', signal: stop.signal });
    const d = await r.json();
    if (!r.ok || !d.ok) throw new Error('unhealthy');
    // network time as this visitor sees it + how slow the node says it is
    return { name, score: performance.now() - start + d.busy };
  } finally {
    clearTimeout(timer);
  }
}

async function main() {
  const last = store.get();
  const known = last && Object.hasOwn(NODES, last.name) ? last : null;

  // Recent choice: confirm only that it still answers
  if (known && Date.now() - known.at < FRESH) {
    try { await probe(known.name); return go(known.name); } catch {}
  }

  const results = (await Promise.allSettled(Object.keys(NODES).map(probe)))
    .filter(r => r.status === 'fulfilled').map(r => r.value)
    .sort((a, b) => a.score - b.score);

  if (!results.length) {
    document.getElementById('msg').textContent = CONFIG.none;
    return setTimeout(main, 5000);
  }

  let best = results[0];
  // Do not jump between nodes for small differences
  const old = known && results.find(r => r.name === known.name);
  if (old && old.score <= best.score * KEEP) best = old;

  store.set({ name: best.name, at: Date.now() });
  go(best.name);
}

main();
</script>
</body>
</html>
