// live-asr-push.mjs：把 live-asr.php 寫出的直播轉錄結果（live-asr/{日期}/{會議室}-{場次}/chunks.jsonl）
// 用 websocket 推到 chatroom.openfun.app（https://chatroom.openfun.app/API.md），網頁 join 同一個 room 就能即時看到。
// chatroom 會保留 room 最後 100 則 say 給新加入的人；room 沒人就消失，所以這支常駐在 room 裡。
// 啟動時 room 是空的（沒有歷史）就補送每場最後 REPLAY 段，否則從檔尾接著送。
// 用法：node live-asr-push.mjs [room，預設 ly-live]
import fs from 'node:fs';
import path from 'node:path';

const ROOT = path.join(path.dirname(new URL(import.meta.url).pathname), 'live-asr');
const ROOM = process.argv[2] || 'ly-live';
const URL_WS = 'wss://chatroom.openfun.app/ws';
const BOT = 'lylive-bot';
const REPLAY = 20;

const offsets = new Map();   // chunks.jsonl → 已送到的 byte
let ws = null;
let joined = false;
let first = true;

const log = (...a) => console.log(new Date().toTimeString().slice(0, 8), ...a);
const today = () => {
  const d = new Date(Date.now() + 8 * 3600e3);   // 台灣時間
  return d.toISOString().slice(0, 10).replace(/-/g, '');
};

function chunkFiles() {
  const dir = path.join(ROOT, today());
  if (!fs.existsSync(dir)) return [];
  return fs.readdirSync(dir).map(k => path.join(dir, k, 'chunks.jsonl')).filter(f => fs.existsSync(f));
}

// 一段轉成網頁要的樣子：同一位講者相鄰的句子合成一行
function toPayload(file, rec) {
  const dir = path.dirname(file);
  let meta = {};
  try { meta = JSON.parse(fs.readFileSync(path.join(dir, 'meta.json'), 'utf8')); } catch (e) {}
  const names = {};
  let n = 0;
  for (const s of rec.speakers || []) {
    names[s.id] = s.person_name ? s.person_name : null;
  }
  const lines = [];
  for (const s of rec.segments || []) {
    let who = names[s.speaker];
    if (!who) {
      if (!(s.speaker in names) || names[s.speaker] === null) names[s.speaker] = `未知講者${String.fromCharCode(65 + n++)}`;
      who = names[s.speaker];
    }
    const t0 = Date.parse(meta.audio_t0) / 1000;
    const at = new Date((t0 + s.start) * 1000).toISOString();
    const last = lines[lines.length - 1];
    if (last && last.speaker === who) {
      last.text += s.text;
    } else {
      lines.push({ at, speaker: who, known: !who.startsWith('未知講者'), text: s.text });
    }
  }
  return {
    type: 'lylive-chunk', key: path.basename(dir), committee: meta.committee, title: meta.title,
    start: rec.start, end: rec.end, wait: rec.wait, proc: rec.proc, lines,
  };
}

function send(file, line) {
  try {
    const rec = JSON.parse(line);
    ws.send(JSON.stringify({ type: 'say', payload: toPayload(file, rec) }));
    return true;
  } catch (e) {
    log('略過壞掉的一行', file, e.message);
    return true;
  }
}

// 暫定字（provisional.json，live-asr.php 的 LIVE_ASR_STREAM 模式）：用 set-meta 推，不佔 room 的 100 則歷史；
// 網頁收到 meta-updated 就換掉那場的灰字
const provMtime = new Map();
function pollProvisional() {
  const dir = path.join(ROOT, today());
  if (!fs.existsSync(dir)) return;
  const prov = {};
  let changed = false;
  for (const k of fs.readdirSync(dir)) {
    const f = path.join(dir, k, 'provisional.json');
    if (!fs.existsSync(f)) continue;
    const mt = fs.statSync(f).mtimeMs;
    try { prov[k] = JSON.parse(fs.readFileSync(f, 'utf8')); } catch (e) { continue; }
    if (provMtime.get(f) !== mt) { provMtime.set(f, mt); changed = true; }
  }
  if (changed) ws.send(JSON.stringify({ type: 'set-meta', meta: { prov } }));
}

// 直播影片網址：HiNet CDN 嵌入頁（要帶 Referer: ivod.ly.gov.tw，CDN 沒擋 4090、不走 proxy）裡的 index.m3u8，
// token 約 5 小時過期，每 3 小時重取；m3u8 本身 CORS 開放，網頁用 hls.js 直接播。推到 meta.streams，跟官方 IVOD 給一般觀眾的網址一樣
const streams = {};
const streamAt = {};
// 直播中的場次（錄音檔 3 分鐘內還有更新），給網頁預設開這一場
let live = [];
async function refreshStreams() {
  const liveDir = `/srv/data-20t-1/user/open-forest/pure-tw.gov.ly.ivod-最新實況/${today()}`;
  if (!fs.existsSync(liveDir)) return;
  let changed = false;
  const nowLive = [];
  for (const k of fs.readdirSync(liveDir)) {
    const dir = path.join(liveDir, k);
    try {
      if (fs.statSync(dir).isDirectory() && Date.now() - fs.statSync(dir).mtimeMs < 180e3) nowLive.push(k);
    } catch (e) {}
    if (streamAt[k] && Date.now() - streamAt[k] < 3 * 3600e3) continue;
    let meta;
    try { meta = JSON.parse(fs.readFileSync(path.join(liveDir, k, 'meta.json'), 'utf8')); } catch (e) { continue; }
    if (!meta.channel) continue;
    try {
      const r = await fetch(`https://lyweb-ott2b.cdn.hinet.net/hievent_lylive/embedd.php?id=${meta.channel}`, { headers: { Referer: 'https://ivod.ly.gov.tw/' }, signal: AbortSignal.timeout(8000) });
      const html = await r.text();
      const m = html.match(/https:\/\/[^"'\s]+\/index\.m3u8\?[^"'\s]+/);
      streamAt[k] = Date.now();
      if (m) { streams[k] = m[0].replace(/&amp;/g, '&'); changed = true; log('取得直播網址', k); }
    } catch (e) { log('取直播網址失敗', k, e.message); streamAt[k] = Date.now() - 3 * 3600e3 + 120e3; }
  }
  if (nowLive.join() !== live.join()) { live = nowLive; changed = true; log('直播中', live.join(' ') || '（無）'); }
  if (changed && joined) ws.send(JSON.stringify({ type: 'set-meta', meta: { streams, live } }));
}

function poll() {
  if (!joined) return;
  pollProvisional();
  for (const f of chunkFiles()) {
    const size = fs.statSync(f).size;
    let off = offsets.get(f);
    if (off === undefined) {
      // 新出現的檔（程式啟動後才開始的會議）：從頭送
      off = 0;
    }
    if (size <= off) { offsets.set(f, off); continue; }
    const buf = Buffer.alloc(size - off);
    const fd = fs.openSync(f, 'r');
    fs.readSync(fd, buf, 0, buf.length, off);
    fs.closeSync(fd);
    const text = buf.toString('utf8');
    const end = text.lastIndexOf('\n');
    if (end < 0) continue;
    for (const line of text.slice(0, end).split('\n')) {
      if (line.trim()) send(f, line);
    }
    offsets.set(f, off + Buffer.byteLength(text.slice(0, end + 1)));
    log('送出', path.basename(path.dirname(f)));
  }
}

function connect() {
  ws = new WebSocket(URL_WS);
  ws.onopen = () => ws.send(JSON.stringify({ type: 'join', room: ROOM, username: BOT, meta: { role: 'publisher' } }));
  ws.onmessage = (ev) => {
    const msg = JSON.parse(ev.data);
    if (msg.type === 'joined') {
      joined = true;
      if (Object.keys(streams).length) ws.send(JSON.stringify({ type: 'set-meta', meta: { streams, live } }));
      log(`已加入 room ${ROOM}，歷史 ${msg.history.length} 則`);
      if (first) {
        first = false;
        for (const f of chunkFiles()) {
          const lines = fs.readFileSync(f, 'utf8').split('\n').filter(l => l.trim());
          offsets.set(f, fs.statSync(f).size);
          if (msg.history.length === 0) {
            for (const l of lines.slice(-REPLAY)) send(f, l);
          }
        }
      }
    } else if (msg.type === 'error') {
      log('chatroom 錯誤', msg.code, msg.message);
    }
  };
  ws.onclose = () => {
    joined = false;
    log('連線中斷，10 秒後重連');
    setTimeout(connect, 10000);
  };
  ws.onerror = () => {};
}

connect();
setInterval(poll, 500);
setInterval(refreshStreams, 60000);
setTimeout(refreshStreams, 2000);
// 保持連線：每 30 秒 set-meta 一次當心跳
setInterval(() => { if (joined) ws.send(JSON.stringify({ type: 'set-meta', meta: { alive: Date.now() } })); }, 30000);
process.on('SIGTERM', () => process.exit(0));
