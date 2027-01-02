// What the http channel refuses, driven over a real loopback port of the real server.
//
// Run: `node --test examples/channel-servers/tests/`.
import './live-state-guard.mjs';
import { test } from 'node:test';
import assert from 'node:assert/strict';
import fs from 'node:fs';
import http from 'node:http';
import path from 'node:path';
import { scratch, connectServer } from './mcp-harness.mjs';
import { unusedPort } from './ports.mjs';

const TOKEN = 'made-up-channel-token';
const EVENT = JSON.stringify({ intent: { kind: 'smoke_test', subject_id: 'refusals' } });

async function send(port, { headers = {}, body = EVENT, method = 'POST' } = {}) {
  for (let attempt = 0; ; attempt++) {
    try {
      return await new Promise((resolve, reject) => {
        const req = http.request(
          { host: '127.0.0.1', port, method, headers: { Authorization: `Bearer ${TOKEN}`, ...headers } },
          (res) => {
            const chunks = [];
            res.on('data', (c) => chunks.push(c));
            res.on('end', () => resolve({ status: res.statusCode, body: Buffer.concat(chunks).toString('utf8') }));
          },
        );
        req.on('error', reject);
        req.end(body);
      });
    } catch (err) {
      if (attempt >= 50 || err.code !== 'ECONNREFUSED') throw err;
      await new Promise((r) => setTimeout(r, 100));
    }
  }
}

async function httpServer(t, env = { BRIDGE_CHANNEL_TOKEN: TOKEN }) {
  const runtime = scratch(t, 'refusals-rt-');
  const port = await unusedPort();
  const name = 'refusals-test';
  const client = await connectServer(
    t,
    { BRIDGE_CHANNEL_TRANSPORT: 'http', BRIDGE_CHANNEL_PORT: String(port), XDG_RUNTIME_DIR: runtime, ...env },
    { name },
  );
  return { client, port, marker: path.join(runtime, `agent-webhook-bridge-channel-${name}.http-${port}.FAILED`) };
}

test('the http channel accepts the bridge, and refuses a web page, a foreign Host and a wrong token', async (t) => {
  const { port } = await httpServer(t);

  assert.equal((await send(port)).status, 202);
  for (const host of [`localhost:${port}`, '127.0.0.1:18788', '[::1]:8788', 'LOCALHOST']) {
    assert.equal((await send(port, { headers: { Host: host } })).status, 202, host);
  }
  for (const origin of ['https://page.example', 'null', `http://127.0.0.1:${port}`]) {
    assert.equal((await send(port, { headers: { Origin: origin } })).status, 403, origin);
  }
  for (const host of ['page.example', `page.example:${port}`, '127.0.0.1.page.example', 'localhost.page.example:80']) {
    const res = await send(port, { headers: { Host: host } });
    assert.equal(res.status, 403, host);
    assert.match(res.body, /Host header/);
  }
  assert.equal((await send(port, { headers: { Authorization: 'Bearer other' } })).status, 401);
});

test('a body over the limit is refused, and the server goes on serving', async (t) => {
  const { port } = await httpServer(t);
  const limit = 8 * 1024 * 1024;

  assert.equal((await send(port, { body: 'x'.repeat(limit) })).status, 202);
  assert.equal((await send(port, { body: 'x'.repeat(limit + 1) })).status, 413);
  assert.equal((await send(port)).status, 202);
});

for (const [what, env] of [['unset', {}], ['empty', { BRIDGE_CHANNEL_TOKEN: '' }]]) {
  test(`with the token ${what} the http channel stays closed, says so, and the session keeps its server`, async (t) => {
    const { client, port, marker } = await httpServer(t, env);

    for (let i = 0; i < 50 && !fs.existsSync(marker); i++) {
      await new Promise((r) => setTimeout(r, 100));
    }
    assert.match(fs.readFileSync(marker, 'utf8'), /BRIDGE_CHANNEL_TRANSPORT=http needs BRIDGE_CHANNEL_TOKEN/);
    assert.match(client.getInstructions(), /^NO channel event reaches this session: .*BRIDGE_CHANNEL_TOKEN/);
    await client.ping();
    await assert.rejects(
      new Promise((resolve, reject) => http.get({ host: '127.0.0.1', port }, resolve).on('error', reject)),
      { code: 'ECONNREFUSED' },
    );
  });
}

test('the unix channel needs no token and still refuses a request with an Origin', async (t) => {
  const socketPath = path.join(scratch(t, 'refusals-unix-'), 'c.sock');
  const client = await connectServer(t, { BRIDGE_CHANNEL_SOCKET: socketPath });
  assert.doesNotMatch(client.getInstructions(), /NO channel event/);
  for (let i = 0; i < 50 && !fs.existsSync(socketPath); i++) {
    await new Promise((r) => setTimeout(r, 100));
  }
  const post = (headers) =>
    new Promise((resolve, reject) => {
      const req = http.request({ socketPath, method: 'POST', headers }, (res) => res.resume().on('end', () => resolve(res.statusCode)));
      req.on('error', reject);
      req.end(EVENT);
    });
  assert.equal(await post({}), 202);
  assert.equal(await post({ Origin: 'https://page.example' }), 403);
});
