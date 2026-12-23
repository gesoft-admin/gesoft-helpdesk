// Answers that arrive late or refuse, against the embedded panel.
//
//   node Modules/GesoftLiveChat/Tests/widget-races.mjs [path/to/widget.js]
//
// Needs Node 22+ and google-chrome, and nothing else: no FreeScout and no
// database. A small server here plays the helpdesk, so that an answer can be
// held back until the screen has changed under it -- which a real instance
// does only now and then, and which is the whole of what is tested.

import { spawn } from 'node:child_process';
import { mkdtempSync, readFileSync, rmSync } from 'node:fs';
import { createServer } from 'node:http';
import { tmpdir } from 'node:os';
import { join } from 'node:path';

const WIDGET = readFileSync(process.argv[2] || new URL('../Public/js/widget.js', import.meta.url));
const APP = 'a'.repeat(64), LIVE = 'b'.repeat(64);
const sleep = (ms) => new Promise((r) => setTimeout(r, ms));
let pass = 0, fail = 0;
function check(label, got, want) {
  const ok = JSON.stringify(got) === JSON.stringify(want);
  ok ? pass++ : fail++;
  console.log(`  ${ok ? 'ok  ' : 'FAIL'}  ${label}${ok ? '' : `   got: ${JSON.stringify(got)}  wanted: ${JSON.stringify(want)}`}`);
}

// ------------------------------------------------------- the helpdesk's part
let answers = {}, calls = [], dropAnswers = false;
const server = createServer((req, res) => {
  const path = new URL(req.url, 'http://x').pathname;
  const send = (type, body) => { res.writeHead(200, { 'Content-Type': type }); res.end(body); };
  if (path === '/') return send('text/html', '<!doctype html><iframe src="/embed" style="width:400px;height:600px"></iframe>');
  if (path === '/embed') return send('text/html', `<!doctype html><body><script src="/modules/gesoftlivechat/js/widget.js" data-display="embed" data-lang="en" data-embed="http://${req.headers.host}"></script></body>`);
  if (path.endsWith('widget.js')) return send('text/javascript', WIDGET);
  let body = '';
  req.on('data', (c) => { body += c; });
  req.on('end', async () => {
    const name = path.replace('/gesoft-live-chat/', '');
    calls.push({ name, body });
    const answer = answers[name] ? await answers[name](body) : { status: 'success', messages: [], online: true };
    if (answer === null && dropAnswers) return req.socket.destroy();
    send('application/json', JSON.stringify(answer));
  });
});
await new Promise((r) => server.listen(0, '127.0.0.1', r));
const BASE = `http://127.0.0.1:${server.address().port}`;

// ------------------------------------------------------------------- Chrome
const profile = mkdtempSync(join(tmpdir(), 'glc-races-'));
const chrome = spawn('google-chrome', ['--headless=new', '--remote-debugging-port=0', `--user-data-dir=${profile}`, '--no-first-run', 'about:blank'], { stdio: 'ignore' });
const chromeGone = new Promise((r) => chrome.on('exit', r));
let ws, seq = 0;
const pending = new Map();
const cdp = (method, params = {}, sessionId) => new Promise((ok, no) => {
  const id = ++seq;
  pending.set(id, { ok, no });
  ws.send(JSON.stringify({ id, method, params, sessionId }));
});

async function until(what, ms = 8000) {
  for (const end = Date.now() + ms; Date.now() < end; await sleep(50)) {
    try { if (await what()) return true; } catch (e) { /* not there yet */ }
  }
  return false;
}

async function panel() {
  calls = [];
  const { targetId } = await cdp('Target.createTarget', { url: BASE + '/' });
  const { sessionId } = await cdp('Target.attachToTarget', { targetId, flatten: true });
  const ev = async (expression) => {
    const r = await cdp('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true }, sessionId);
    if (r.exceptionDetails) throw new Error(JSON.stringify(r.exceptionDetails));
    return r.result.value;
  };
  const R = "document.querySelector('iframe').contentDocument.querySelector('[data-gesoft-live-chat]').shadowRoot";
  if (!await until(() => ev(`!!${R}`))) throw new Error('the panel did not load');
  await ev(`document.querySelector('iframe').contentWindow.postMessage({type:'AUTH',value:'${APP}'}, '${BASE}'); true`);
  return {
    ev, R,
    text: () => ev(`${R}.querySelector('.log').textContent`),
    box: () => ev(`${R}.querySelector('textarea[rows="1"]').value`),
    write: (t) => ev(`(() => { const i = ${R}.querySelector('textarea[rows="1"]'); i.value = ${JSON.stringify(t)}; i.closest('form').requestSubmit(); return true; })()`),
    type: (t) => ev(`${R}.querySelector('textarea[rows="1"]').value = ${JSON.stringify(t)}; true`),
    close: () => cdp('Target.closeTarget', { targetId }),
  };
}
const held = () => { let release; const wait = new Promise((r) => { release = r; }); return { wait, release }; };
const asked = (name) => calls.filter((c) => c.name === name).length;
const LIST = (p) => `${p.R}.querySelector('.list, .history-btn, [class*=list]').click(); true`;
const live = { status: 'success', history: true, chat: { token: LIVE, since: 0 } };

try {
  let port;
  await until(() => { port = readFileSync(join(profile, 'DevToolsActivePort'), 'utf8').split('\n')[0]; return port; }, 15000);
  ws = new WebSocket((await (await fetch(`http://127.0.0.1:${port}/json/version`)).json()).webSocketDebuggerUrl);
  await new Promise((ok, no) => { ws.onopen = ok; ws.onerror = no; });
  ws.onmessage = (m) => {
    const d = JSON.parse(m.data), p = pending.get(d.id);
    if (p) { pending.delete(d.id); d.error ? p.no(new Error(d.error.message)) : p.ok(d.result); }
  };

  console.log('a poll of the live chat, answered after an older conversation was opened');
  {
    const h = held();
    answers = {
      'app/resume': () => live,
      'poll': async () => { await h.wait; return { status: 'success', messages: [{ id: 90, from: 'agent', body: 'LIVE-CHAT-LINE' }], since: 90, closed: true }; },
      'app/history': () => ({ status: 'success', conversations: [{ id: 5, subject: 'Old one', status_key: 'closed', preview: 'x' }] }),
      'app/conversation': () => ({ status: 'success', id: 5, can_reply: true, status_key: 'closed', messages: [{ id: 10, from: 'agent', body: 'OLD-LINE' }] }),
    };
    const p = await panel();
    await until(() => asked('poll'));
    await p.ev(`${p.R}.querySelector('.list, .history-btn, [class*=list]').click(); true`);
    await until(() => p.ev(`!!${p.R}.querySelector('.history button, .history [role=button], .history .item')`));
    await p.ev(`${p.R}.querySelector('.history button, .history [role=button], .history .item').click(); true`);
    check('the older conversation is on screen', await until(async () => (await p.text()).includes('OLD-LINE')), true);
    h.release();
    await sleep(400);
    check('the live chat\'s line is not drawn into it', (await p.text()).includes('LIVE-CHAT-LINE'), false);
    check('nor is it said to have closed', (await p.text()).includes('This conversation was closed'), false);
    await p.close();
  }

  console.log('a message sent as the agent closes the conversation');
  {
    const h = held();
    let over = false;
    answers = {
      'app/resume': () => live,
      'send': async () => { await h.wait; over = true; return { status: 'error', closed: true, code: 'closed', msg: 'x' }; },
      'poll': () => over ? { status: 'success', closed: true, since: 91, messages: [{ id: 91, from: 'agent', body: 'LAST-WORDS' }] } : { status: 'success', messages: [], since: 0 },
      'start': () => ({ status: 'success', token: 'c'.repeat(64), id: 1, since: 1 }),
    };
    const p = await panel();
    await until(() => asked('poll'));
    await p.write('a long description');
    await until(() => asked('send'));
    await p.type('and one more thing');
    h.release();
    check('the words are back, before what was being typed',
      await until(async () => (await p.box()) === 'a long description\nand one more thing', 3000), true);
    check('what the agent said last is shown', await until(async () => (await p.text()).includes('LAST-WORDS'), 3000), true);
    await p.write(await p.box());
    check('and Send opens a new conversation with them',
      await until(() => calls.some((c) => c.name === 'start' && c.body.includes('a long description')), 3000), true);
    await p.close();
  }

  console.log('two conversations opened one after the other, the first answered last');
  {
    const h = held();
    answers = {
      'app/resume': () => ({ status: 'success', history: true }),
      'app/history': () => ({ status: 'success', conversations: [{ id: 5, subject: 'A', status_key: 'closed' }, { id: 6, subject: 'B', status_key: 'closed' }] }),
      'app/conversation': async (body) => {
        const first = /conversation_id"?[:=]"?5/.test(body);
        if (first) await h.wait;
        return { status: 'success', id: first ? 5 : 6, can_reply: true, status_key: 'closed', messages: [{ id: first ? 10 : 20, from: 'agent', body: first ? 'FIRST' : 'SECOND' }] };
      },
    };
    const p = await panel();
    await until(() => p.ev(`!${p.R}.querySelector('.list, .history-btn, [class*=list]').hidden`));
    await p.ev(`${p.R}.querySelector('.list, .history-btn, [class*=list]').click(); true`);
    await until(() => p.ev(`${p.R}.querySelectorAll('.history button').length >= 2`));
    await p.ev(`(() => { const b = [...${p.R}.querySelectorAll('.history button')].filter((x) => /[AB]/.test(x.textContent)); b[0].click(); b[1].click(); return true; })()`);
    await until(async () => (await p.text()).includes('SECOND'));
    h.release();
    await sleep(400);
    check('the last one clicked stays', [(await p.text()).includes('SECOND'), (await p.text()).includes('FIRST')], [true, false]);
    await p.close();
  }

  console.log('a refusal that arrives after another conversation was opened');
  {
    const h = held();
    answers = {
      'app/resume': () => live,
      'send': async () => { await h.wait; return { status: 'error', code: 'too_many', msg: 'x' }; },
      'app/history': () => ({ status: 'success', conversations: [{ id: 5, subject: 'Old', status: 'closed' }] }),
      'app/conversation': () => ({ status: 'success', id: 5, can_reply: true, status_key: 'closed', messages: [{ id: 10, from: 'agent', body: 'OLD-LINE' }] }),
    };
    const p = await panel();
    await until(() => asked('poll'));
    await p.write('for the live chat');
    await until(() => asked('send'));
    await p.ev(LIST(p));
    await until(() => p.ev(`!!${p.R}.querySelector('.history button')`));
    await p.ev(`${p.R}.querySelector('.history button').click(); true`);
    await until(async () => (await p.text()).includes('OLD-LINE'));
    await p.type('for the old one');
    h.release();
    check('the draft there is left alone, and it says what happened',
      [await until(async () => (await p.text()).includes('the other conversation was not sent'), 3000), await p.box()], [true, 'for the old one']);
    await p.ev(`${p.R}.querySelector('.back').click(); true`);
    await until(() => p.ev(`${p.R}.querySelector('.panel').getAttribute('data-mode') === 'history'`));
    await p.ev(`${p.R}.querySelector('.back').click(); true`);
    check('the refused words wait in their own conversation', await until(async () => (await p.box()) === 'for the live chat', 3000), true);
    await p.ev(LIST(p));
    await until(() => p.ev(`${p.R}.querySelector('.panel').getAttribute('data-history') === 'ready'`));
    await p.ev(`${p.R}.querySelector('.history button').click(); true`);
    check('and so does the draft of the other', await until(async () => (await p.box()) === 'for the old one', 3000), true);
    await p.close();
  }

  console.log('a conversation clicked, and then Back before it answered');
  {
    const h = held();
    answers = {
      'app/resume': () => live,
      'poll': () => ({ status: 'success', messages: [{ id: 90, from: 'agent', body: 'LIVE-CHAT-LINE' }], since: 90 }),
      'app/history': () => ({ status: 'success', conversations: [{ id: 5, subject: 'Old', status: 'closed' }] }),
      'app/conversation': async () => { await h.wait; return { status: 'success', id: 5, can_reply: true, status_key: 'closed', messages: [{ id: 10, from: 'agent', body: 'OLD-LINE' }] }; },
    };
    const p = await panel();
    await until(() => asked('poll'));
    await p.ev(LIST(p));
    await until(() => p.ev(`!!${p.R}.querySelector('.history button')`));
    await p.ev(`${p.R}.querySelector('.history button').click(); ${p.R}.querySelector('.back').click(); true`);
    await until(async () => (await p.text()).includes('LIVE-CHAT-LINE'));
    h.release();
    await sleep(400);
    check('the live chat stays', [(await p.text()).includes('LIVE-CHAT-LINE'), (await p.text()).includes('OLD-LINE')], [true, false]);
    await p.close();
  }

  console.log('a message the poll confirmed, whose own answer was lost');
  {
    const h = held();
    let stored = false;
    answers = {
      'app/resume': () => live,
      'send': async () => { stored = true; await h.wait; return null; },
      'poll': () => ({ status: 'success', since: 0, messages: stored ? [{ id: 30, from: 'visitor', body: 'sent once' }] : [] }),
    };
    const p = await panel();
    await until(() => asked('poll'));
    await p.write('sent once');
    await until(() => p.ev(`!!${p.R}.querySelector('.row.visitor[data-id="30"]')`));
    dropAnswers = true;
    h.release();
    await sleep(400);
    dropAnswers = false;
    check('it stays in the conversation and not in the box', [(await p.text()).includes('sent once'), await p.box()], [true, '']);
    await p.close();
  }

  console.log('a reply to an older conversation, answered after they went back to a new one');
  {
    const h = held();
    answers = {
      'app/resume': () => ({ status: 'success', history: true }),
      'app/history': () => ({ status: 'success', history: true, conversations: [{ id: 5, subject: 'Old', status: 'closed' }] }),
      'app/conversation': () => ({ status: 'success', id: 5, can_reply: true, status_key: 'closed', messages: [{ id: 10, from: 'agent', body: 'OLD-LINE' }] }),
      'app/reply': async () => { await h.wait; return { status: 'success', id: 11, conversation_id: 5, chat: { token: LIVE, since: 0 } }; },
      'poll': () => ({ status: 'success', since: 11, messages: [{ id: 10, from: 'agent', body: 'OLD-LINE' }, { id: 11, from: 'visitor', body: 'a reply' }] }),
    };
    const p = await panel();
    await until(() => p.ev(`!${p.R}.querySelector('.list').hidden`));
    await p.ev(LIST(p));
    await until(() => p.ev(`!!${p.R}.querySelector('.history button')`));
    await p.ev(`${p.R}.querySelector('.history button').click(); true`);
    await until(async () => (await p.text()).includes('OLD-LINE'));
    await p.write('a reply');
    await until(() => asked('app/reply'));
    await p.type('more for the old one');
    await p.ev(`${p.R}.querySelector('.back').click(); ${p.R}.querySelector('.back').click(); true`);
    await p.type('something new');
    h.release();
    check('the draft of the old one comes back in it, alone', [await until(async () => (await p.text()).includes('a reply'), 3000), await p.box()], [true, 'more for the old one']);
    await p.close();
  }

  console.log('words too long to go back together');
  {
    const h = held();
    let sends = 0;
    answers = {
      'app/resume': () => live,
      'send': async () => { if (++sends > 1) return { status: 'success', id: 7 }; await h.wait; return { status: 'error', code: 'x' }; },
    };
    const p = await panel();
    await until(() => asked('poll'));
    await p.write('a'.repeat(3500));
    await until(() => asked('send'));
    await p.type('b'.repeat(1000));
    h.release();
    check('the refused message comes back whole and alone', await until(async () => (await p.box()) === 'a'.repeat(3500), 3000), true);
    await p.write('a'.repeat(3500));
    check('and the other follows once it is sent', await until(async () => (await p.box()) === 'b'.repeat(1000), 3000), true);
    await p.close();
  }
} finally {
  if (ws) ws.close();
  chrome.kill();
  await chromeGone;
  server.closeAllConnections();
  server.close();
  rmSync(profile, { recursive: true, force: true, maxRetries: 5, retryDelay: 100 });
}
console.log(`\n${pass} passed, ${fail} failed`);
process.exit(fail ? 1 : 0);
