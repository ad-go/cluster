// node tests/balance/start.test.js  (the script of the start page, with a simulated browser)
const fs = require('fs'), vm = require('vm');
const CONFIG = {
  nodes: { n1: 'https://n1.ex.com/', n2: 'https://n2.ex.com/' },
  ping: 'cluster/balance/ping', start: '/cluster/balance/start', worker: '/cluster/balance/worker', scope: '/', none: 'none',
};
const src = fs.readFileSync(__dirname + '/../../src/Views/balance.php', 'utf8')
  .split('<script>')[1].split('</script>')[0]
  .replace(/<\?=.*?\?>/, JSON.stringify(CONFIG));

function run({ delay, saved, search = '?to=%2Fprod%3Fa%3D1', path = CONFIG.start }) {
  return new Promise(done => {
    let item = saved ? JSON.stringify(saved) : null;
    vm.runInNewContext(src, {
      URL, URLSearchParams, AbortController, setTimeout, clearTimeout, performance, navigator: {},
      document: { getElementById: () => ({ set textContent(_) { done('none'); } }) },
      localStorage: { getItem: () => item, setItem: (_, v) => { item = v; } },
      location: { search, pathname: path, replace: done },
      fetch: async u => {
        const d = delay[u.hostname.split('.')[0]];
        if (d === null) throw new Error('down');
        await new Promise(r => setTimeout(r, d));
        return { ok: true, json: async () => ({ ok: true, busy: 0 }) };
      },
    });
  });
}

(async () => {
  const cases = [
    ['fastest node wins', { delay: { n1: 80, n2: 10 } }, 'https://n2.ex.com/prod?a=1&_cn=1'],
    ['dead node skipped', { delay: { n1: null, n2: 10 } }, 'https://n2.ex.com/prod?a=1&_cn=1'],
    ['recent choice kept', { delay: { n1: 40, n2: 10 }, saved: { name: 'n1', at: Date.now() } }, 'https://n1.ex.com/prod?a=1&_cn=1'],
    ['foreign address refused', { delay: { n1: 10, n2: null }, search: '?to=%2F%2Fevil.com' }, 'https://n1.ex.com/?_cn=1'],
    ['shown by the service worker in place of a page', { delay: { n1: null, n2: 10 }, path: '/cart', search: '' }, 'https://n2.ex.com/cart?_cn=1'],
    ['all down', { delay: { n1: null, n2: null } }, 'none'],
  ];
  let failed = 0;
  for (const [name, opt, want] of cases) {
    const got = await run(opt);
    console.log(got === want ? 'ok  ' : 'FAIL', name, got === want ? '' : got);
    failed += got === want ? 0 : 1;
  }
  process.exit(failed ? 1 : 0);
})();
