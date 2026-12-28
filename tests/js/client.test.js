import assert from 'node:assert/strict';
import { afterEach, beforeEach, mock, test } from 'node:test';

globalThis.window = { location: { href: 'https://example.com/typo3-installer.php?x=1' } };
const { apiClient } = await import('../../Assets/api/client.js');

const json = (data, status = 200) =>
  new Response(JSON.stringify(data), { status, headers: { 'Content-Type': 'application/json' } });
const running = { progress: 20, step: 'composer', currentTask: 'Composer', running: true, completed: false, error: null };
const completed = { progress: 100, step: 'finalize', running: false, completed: true, error: null, backendUrl: '/typo3/' };

/** Stream that sends the parts one by one and stays open if `isOpen` is set */
const stream = (parts, isOpen = false) => new Response(new ReadableStream({
  start(controller) {
    parts.forEach(part => controller.enqueue(new TextEncoder().encode(part)));
    if (!isOpen) controller.close();
  }
}));

/** Answers requests by route. A list is answered in order, its last entry again and again */
function mockApi(responses) {
  mock.method(globalThis, 'fetch', async (url, { signal } = {}) => {
    const route = new URL(url).searchParams.get('route').replace('api/', '');
    const list = [responses[route]].flat();
    const response = list.length > 1 ? list.shift() : list[0];
    responses[route] = list;
    if (response instanceof Error) throw response;
    if (response === 'never') {
      return new Promise((resolve, reject) => signal.addEventListener('abort', () =>
        reject(new DOMException('Aborted', 'AbortError'))));
    }
    return response();
  });
}

/** Lets all pending promises finish, with mocked timers */
async function settle() {
  for (let i = 0; i < 50; i++) await new Promise(resolve => setImmediate(resolve));
}

async function advance(seconds) {
  for (let i = 0; i < seconds; i++) {
    mock.timers.tick(1000);
    await settle();
  }
}

function install() {
  const events = [];
  const log = name => data => events.push([name, data]);
  const connection = apiClient.installWithStreaming({}, {
    onStart: log('start'), onStep: log('step'), onProgress: log('progress'),
    onOutput: log('output'), onComplete: log('complete'), onError: log('error')
  });
  return { events, connection, names: () => events.map(([name]) => name) };
}

beforeEach(() => {
  mock.timers.enable({ apis: ['setTimeout', 'Date'] });
  mock.method(console, 'warn', () => {});
});
afterEach(() => {
  mock.timers.reset();
  mock.restoreAll();
});

test('reads events that are split at any position', async () => {
  const text = 'event: output\ndata: {"line":"Größe"}\n: padding\n\nevent: complete\ndata: {"backendUrl":"/typo3/"}\n\n';
  for (let position = 1; position < text.length; position += 5) {
    mockApi({ install: () => json({ success: true }), 'install-stream': () => stream([text.slice(0, position), text.slice(position)]) });
    const { events } = install();
    await settle();

    assert.deepEqual(events, [['output', { line: 'Größe' }], ['complete', { backendUrl: '/typo3/' }]], `Split at ${position}`);
    mock.method(globalThis, 'fetch').mock.restore();
  }
});

test('reads characters that are split between two parts', async () => {
  const bytes = new TextEncoder().encode('event: output\ndata: {"line":"ö"}\n\nevent: complete\ndata: {}\n\n');
  const position = bytes.indexOf(0xc3) + 1;
  mockApi({
    install: () => json({ success: true }),
    'install-stream': () => new Response(new ReadableStream({
      start(controller) {
        controller.enqueue(bytes.slice(0, position));
        controller.enqueue(bytes.slice(position));
        controller.close();
      }
    }))
  });
  const { events } = install();
  await settle();

  assert.equal(events[0][1].line, 'ö');
});

test('asks for the status if the stream sends nothing', async () => {
  mockApi({ install: () => json({ success: true }), 'install-stream': 'never', status: () => json(completed) });
  const { names, events } = install();
  await advance(9);
  assert.deepEqual(names(), []);

  await advance(2);
  assert.equal(names().at(-1), 'complete');
  assert.equal(events.at(-1)[1].backendUrl, '/typo3/');
});

test('asks for the status after an error of a proxy, the installation may be running', async () => {
  mockApi({
    install: () => new Response('Gateway Timeout', { status: 504 }),
    'install-stream': () => new Response('Bad Gateway', { status: 502 }),
    status: () => json(completed)
  });
  const { names } = install();
  await settle();

  assert.equal(names().at(-1), 'complete');
});

test('continues after a lost connection while asking for the status', async () => {
  mockApi({
    install: () => json({ success: true }),
    'install-stream': () => stream([]),
    status: [() => json(running), new TypeError('fetch failed'), () => new Response('Bad Gateway', { status: 502 }), () => json(completed)]
  });
  const { names } = install();
  await settle();
  await advance(6);

  assert.deepEqual(names(), ['step', 'progress', 'step', 'progress', 'complete']);
});

test('reports the error of the installation from the status', async () => {
  mockApi({
    install: () => json({ success: true }),
    'install-stream': () => stream([]),
    status: () => json({ ...running, running: false, error: { message: 'Composer failed', details: 'Details' } })
  });
  const { events } = install();
  await settle();

  assert.equal(events[0][1].message, 'Composer failed');
  assert.equal(events[0][1].details.details, 'Details');
});

test('reports a stalled installation only if it is not running anymore', async () => {
  const responses = { install: () => json({ success: true }), 'install-stream': () => stream([]), status: () => json(running) };
  mockApi(responses);
  const { names, events } = install();
  await settle();
  await advance(180);
  assert.ok(!names().includes('error'));

  responses.status = [() => json({ ...running, running: false })];
  await advance(130);
  assert.match(events.at(-1)[1].message, /stalled/);
});

test('sends nothing after it was closed', async () => {
  mockApi({ install: () => json({ success: true }), 'install-stream': () => stream([]), status: () => json(running) });
  const { events, connection } = install();
  await settle();
  connection.close();
  const count = events.length;
  await advance(5);

  assert.equal(events.length, count);
});

test('explains errors of requests', async () => {
  const getError = async response => {
    mockApi({ status: response });
    return apiClient.getStatus().then(() => assert.fail('No error'), error => error);
  };

  assert.equal((await getError(() => json({ error: true, message: 'Reason' }, 400))).getUserMessage(), 'Reason');
  assert.match((await getError(() => json({ error: true }, 500))).getUserMessage(), /server error/);
  assert.match((await getError(() => new Response('<html>'))).getUserMessage(), /unexpected response/);
  assert.match((await getError(new TypeError('fetch failed'))).getUserMessage(), /Network connection failed/);

  mockApi({ status: 'never' });
  const request = apiClient.getStatus().catch(error => error);
  await advance(10);
  assert.match((await request).getUserMessage(), /timed out/);
});
