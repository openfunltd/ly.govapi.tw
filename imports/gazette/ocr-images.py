#!/usr/bin/env python3
"""
公報發言裡只有掃描圖片的內容（目前只做「修正動議」）用 PaddleOCR 轉文字，給 import-speech.php 放進發言的 圖片.OCR文字。
OCR 沒有人工校對，API 與 skill.md 都要標明。

  1. 從 speech index 找內文有「修正動議」、又有圖片的發言（多半是附件：「附錄：《○○法草案》修正動議」後面接十幾張掃描）。
  2. 圖片讀本機 agenda-pic/（不經網路下載），送 paddleocr.api.openfun.app 的 POST /（v6-medium），2 條並行（服務的上限，再多只是排隊）。
  3. 結果存 agenda-pic-ocr/{圖檔名}.json.gz：原始文字框（items）＋依欄位接好的文字（text，見 to_text）＋平均信心（score）。
     一份公報文件的圖都做完，寫 agenda-pic-ocr/done/{文件編號}：import-speech 看到它比狀態檔新就重匯那份文件。

2026-12-24 試跑 20 張：POST / 每張約 2.2 秒（冷啟動 17 秒）、平均信心 0.97；/structure 每張 2.6 秒但表格欄位錯位，不用。

執行條件（infra 2026-12-24）：每張送出前看 /srv/config/slowdown 與 load1（> 25 暫停、< 20 繼續）；平日 09–15 停；
429（asr-tool 優先）照 Retry-After 等，記錄次數與等待秒數；每 5,000 張印一次統計。

  python3 ocr-images.py                # 全部沒做過的
  limit=100 python3 ocr-images.py      # 最多 N 張
  workers=1 python3 ocr-images.py      # 單線
  dry=1 python3 ocr-images.py          # 只算張數
  solo_until=22:00 python3 ocr-images.py   # 這個時間以前同一時間只送 1 張（infra 2026-12-25：ccdata 22:00 前也在用 paddleocr）
"""

import concurrent.futures, datetime, gzip, json, os, subprocess, sys, threading, time

import requests

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, os.path.join(HERE, '..', 'segment'))
import lyapi_es  # noqa: E402

PIC_DIR = os.path.join(HERE, 'agenda-pic')
OUT_DIR = os.path.join(HERE, 'agenda-pic-ocr')
DONE_DIR = os.path.join(OUT_DIR, 'done')
PIC_URL = 'https://lydata.ronny-s3.click/agenda-pic/'
API = 'https://paddleocr.api.openfun.app/'
MODEL = 'v6-medium'


def api_key():
    return subprocess.check_output(['php', '-r', 'include "' + os.path.join(HERE, '..', '..', 'config.php') +
                                    '"; echo getenv("OPENFUN_API_KEY");']).decode().strip()


def to_text(items, width=None):
    """PaddleOCR 文字框 → 依欄位分開的文字。修正動議多是「再修正條文｜修正條文｜說明」並排的表格，
    逐行排序會把左右欄交錯在一起：用文字框左緣的 x 分群（相隔超過頁寬 6% 算不同欄），每欄由上而下接起來，欄與欄空一行。
    跨欄的標題（寬度超過頁寬 45%）放最前面。直排的「修正動議」這種單字會混進某一欄，不處理。"""
    if not items:
        return ''
    boxes = []
    for it in items:
        xs = [p[0] for p in it['box']]
        ys = [p[1] for p in it['box']]
        boxes.append({'x0': min(xs), 'x1': max(xs), 'y0': min(ys), 'y1': max(ys), 't': it['text']})
    W = width or max(b['x1'] for b in boxes)
    wide = [b for b in boxes if b['x1'] - b['x0'] > W * 0.45]
    rest = [b for b in boxes if b['x1'] - b['x0'] <= W * 0.45]
    groups = []
    for x in sorted(b['x0'] for b in rest):
        if groups and x - groups[-1][-1] <= W * 0.06:
            groups[-1].append(x)
        else:
            groups.append([x])
    big = [g for g in groups if len(g) >= 3] or groups
    starts = [g[0] for g in big]
    cols = [[] for _ in starts]
    for b in rest:
        k = 0
        for i, s in enumerate(starts):
            if b['x0'] >= s - W * 0.03:
                k = i
        cols[k].append(b)
    out = []
    if wide:
        out.append('\n'.join(b['t'] for b in sorted(wide, key=lambda b: b['y0'])))
    for c in cols:
        c.sort(key=lambda b: (b['y0'], b['x0']))
        lines = []
        for b in c:
            if lines and abs(b['y0'] - lines[-1][0]) < (b['y1'] - b['y0']) * 0.5:
                lines[-1][1] += b['t']
            else:
                lines.append([b['y0'], b['t']])
        out.append(''.join(t for _, t in lines))
    return '\n\n'.join(x for x in out if x)


def out_path(name):
    return os.path.join(OUT_DIR, name + '.json.gz')


def targets():
    """{文件編號: [圖檔名]}：內文有「修正動議」又有圖片的發言"""
    hits = lyapi_es.scroll_all('speech', {
        'sort': [{'id': 'asc'}], '_source': ['lcidc_id', 'images.url'],
        'query': {'bool': {'must': [{'match_phrase': {'text': '修正動議'}}, {'exists': {'field': 'images.url'}}]}},
    })
    out = {}
    for h in hits:
        s = h['_source']
        for im in s.get('images') or []:
            u = im.get('url') or ''
            if u.startswith(PIC_URL):
                out.setdefault(s['lcidc_id'], [])
                name = u[len(PIC_URL):]
                if name not in out[s['lcidc_id']]:
                    out[s['lcidc_id']].append(name)
    return out


class Gate:
    """每張送出前：降速旗標、load1（> 25 暫停、< 20 繼續）、平日 09–15 停"""
    lock = threading.Lock()

    @classmethod
    def wait(cls):
        with cls.lock:
            paused = False
            while True:
                now = datetime.datetime.now()
                day = now.weekday() < 5 and 9 <= now.hour < 15
                load = os.getloadavg()[0]
                if not (day or os.path.exists('/srv/config/slowdown') or load > (20 if paused else 25)):
                    break
                if not paused:
                    why = '平日 09–15' if day else f'load1 {load:.1f} 或降速中'
                    print(f'{now:%m-%d %H:%M:%S} {why}，暫停', file=sys.stderr, flush=True)
                paused = True
                time.sleep(60)
            if paused:
                print(f'{datetime.datetime.now():%m-%d %H:%M:%S} 繼續', file=sys.stderr, flush=True)


SOLO = threading.Lock()


def solo_now():
    u = os.getenv('solo_until')
    return bool(u) and datetime.datetime.now().strftime('%H:%M') < u


stat = {'done': 0, 'fail': 0, 'r429': 0, 'wait429': 0.0, 'sec': 0.0}
stat_lock = threading.Lock()


def ocr_one(session, key, name):
    Gate.wait()
    data = open(os.path.join(PIC_DIR, name), 'rb').read()
    ctype = 'image/png' if name.lower().endswith('.png') else 'image/jpeg'
    for attempt in range(20):
        t = time.time()
        solo = solo_now()
        if solo:
            SOLO.acquire()
        try:
            r = session.post(API, headers={'X-Api-Key': key}, data={'model': MODEL},
                             files={'file': (os.path.basename(name), data, ctype)}, timeout=300)
        except requests.RequestException as e:
            print(f'{name}: {e}，60 秒後重試', file=sys.stderr, flush=True)
            time.sleep(60)
            continue
        finally:
            if solo:
                SOLO.release()
        if r.status_code == 429:
            w = int(r.headers.get('Retry-After') or 5)
            with stat_lock:
                stat['r429'] += 1
                stat['wait429'] += w
            time.sleep(w)
            continue
        if r.status_code in (502, 503):
            time.sleep(30)
            continue
        break
    else:
        return False
    if r.status_code != 200:
        print(f'{name}: HTTP {r.status_code} {r.text[:200]}', file=sys.stderr, flush=True)
        return False
    items = r.json()
    rec = {
        'model': r.headers.get('X-OCR-Model') or MODEL,
        'ocr_at': datetime.datetime.now().astimezone().isoformat(timespec='seconds'),
        'score': round(sum(i['score'] for i in items) / len(items), 3) if items else None,
        'text': to_text(items),
        'items': [{'box': i['box'], 'text': i['text'], 'score': round(i['score'], 3)} for i in items],
    }
    p = out_path(name)
    os.makedirs(os.path.dirname(p), exist_ok=True)
    with gzip.open(p + '.tmp', 'wt', encoding='utf-8') as f:
        json.dump(rec, f, ensure_ascii=False, separators=(',', ':'))
    os.replace(p + '.tmp', p)
    with stat_lock:
        stat['sec'] += time.time() - t
    return True


def main():
    limit = int(os.getenv('limit') or 0)
    workers = int(os.getenv('workers') or 2)
    tg = targets()
    todo = [(lc, n) for lc in sorted(tg) for n in tg[lc]
            if not os.path.exists(out_path(n)) and os.path.exists(os.path.join(PIC_DIR, n))]
    missing = sum(1 for lc in tg for n in tg[lc] if not os.path.exists(os.path.join(PIC_DIR, n)))
    total = sum(len(v) for v in tg.values())
    print(f'{len(tg)} 份文件、{total} 張圖；還沒做 {len(todo)} 張；本機找不到 {missing} 張', file=sys.stderr, flush=True)
    if limit:
        todo = todo[:limit]
    if os.getenv('dry') or not todo:
        return
    key = api_key()
    session = requests.Session()
    session.trust_env = False           # 內部服務不走 proxy
    t0 = time.time()
    left = {lc: sum(1 for n in tg[lc] if not os.path.exists(out_path(n))) for lc in tg}
    os.makedirs(DONE_DIR, exist_ok=True)
    with concurrent.futures.ThreadPoolExecutor(workers) as ex:
        futs = {ex.submit(ocr_one, session, key, n): (lc, n) for lc, n in todo}
        for fu in concurrent.futures.as_completed(futs):
            lc, n = futs[fu]
            ok = fu.result()
            with stat_lock:
                stat['done' if ok else 'fail'] += 1
                k = stat['done'] + stat['fail']
            if ok:
                left[lc] -= 1
                if left[lc] == 0:
                    open(os.path.join(DONE_DIR, lc), 'w').close()
            if k % 5000 == 0 or k == len(todo):
                el = time.time() - t0
                print(f'{datetime.datetime.now():%m-%d %H:%M:%S} {k}/{len(todo)} 張：成功 {stat["done"]}、失敗 {stat["fail"]}；'
                      f'經過 {el / 60:.0f} 分；429 {stat["r429"]} 次共等 {stat["wait429"]:.0f} 秒', file=sys.stderr, flush=True)


if __name__ == '__main__':
    main()
