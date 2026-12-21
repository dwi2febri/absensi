const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const root = path.resolve(__dirname, '..');

test('offline PWA navigation renders the styled connection screen', async () => {
  const handlers = {};
  let disconnected = true;
  const online = new Response('online');
  vm.runInNewContext(fs.readFileSync(path.join(root, 'public/pwa-worker.js'), 'utf8'), {
    self: {location: {origin: 'https://semar.test'}, addEventListener: (event, callback) => handlers[event] = callback},
    URL, Response, fetch: () => disconnected ? Promise.reject(new Error('offline')) : Promise.resolve(online),
  });
  for (const pathname of ['/', '/absen', '/absen/?test=1']) {
    let result;
    handlers.fetch({request: {url: 'https://semar.test' + pathname, mode: 'navigate'}, respondWith: value => result = value});
    const response = await result;
    assert.equal(response.status, 503);
    const html = await response.text();
    assert.match(html, /Tidak ada koneksi/);
    assert.match(html, /Periksa koneksi jaringan Anda\./);
    assert.match(html, /Coba lagi/);
    assert.match(html, /<style>/);
  }
  disconnected = false;
  let result;
  handlers.fetch({request: {url: 'https://semar.test/', mode: 'navigate'}, respondWith: value => result = value});
  assert.equal(await result, online);
  for (const pathname of ['/admin', '/api/v1/me', '/login']) {
    handlers.fetch({request: {url: 'https://semar.test' + pathname, mode: 'navigate'}, respondWith: () => assert.fail('Unrelated page intercepted')});
  }
});

test('PWA registers before window load, bypasses cache, and retires only the legacy Flutter worker', async () => {
  const html = fs.readFileSync(path.join(root, 'public/absen/index.html'), 'utf8');
  const script = [...html.matchAll(/<script>([\s\S]*?)<\/script>/g)].map(match => match[1]).find(value => value.includes('updatePwaWorker'));
  const events = {};
  const calls = [];
  let updates = 0;
  let removed = false;
  const messages = [];
  const registration = {update: async () => updates++, active: {postMessage: value => messages.push(value.type)}};
  vm.runInNewContext(script, {
    window: {isSecureContext: true, addEventListener: (name, callback) => events[name] = callback},
    document: {visibilityState: 'visible', addEventListener: (name, callback) => events[name] = callback},
    navigator: {onLine: true, serviceWorker: {
      register: async (url, options) => { calls.push({url, ...options}); return registration; },
      getRegistrations: async () => [
        {scope: 'https://semar.test/absen/', active: {scriptURL: 'https://semar.test/absen/flutter_service_worker.js'}, unregister: async () => removed = true},
        {scope: 'https://semar.test/other/', active: {scriptURL: 'https://semar.test/other/worker.js'}, unregister: () => assert.fail('Unrelated worker removed')},
      ],
    }}, URL, Date, console,
  });
  await new Promise(setImmediate);
  assert.equal(calls[0].url, '/pwa/service-worker?v=offline-v2');
  assert.equal(calls[0].scope, '/');
  assert.equal(calls[0].updateViaCache, 'none');
  assert.equal(events.load, undefined);
  assert.equal(removed, true);
  assert.ok(messages.includes('CLAIM_CLIENTS'));
  await events.online();
  await new Promise(setImmediate);
  assert.equal(updates, 2);
});
