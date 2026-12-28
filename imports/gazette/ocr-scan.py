#!/usr/bin/env python3
"""
早年掃描版公報（40～89 卷，1951～2000，PDF 沒有文字層）整冊 OCR，先把文字存起來，之後再切會議、發言。

- 來源：gazette-pdf/{卷:03d}{期:02d}{冊:02d}.pdf，前 3 頁都沒有文字、只有圖的才算掃描版；新到舊做
- 每頁的掃描圖直接從 PDF 抽到記憶體送 paddleocr.api.openfun.app（v6-medium），不寫暫存圖片檔
  （一頁不只一張圖時整頁算圖 200dpi）
- 結果：lydata/gazette-ocr/{公報編號}.jsonl.gz，每行一頁
  {"page": 0 起算, "w", "h", "score": 文字框信心平均, "items": [{"box", "text", "score"}]}
  做到一半的冊先寫 {公報編號}.partial.jsonl，中斷後從下一頁接著做
- 時段與連線：
  - 2026-12-28 起全天跑（Ronny 取消 4090 的時段限制）；連線數預設 1 條（max_slots），ocr-images.py 在跑就等它
  - 最近 20 頁的請求時間中位數超過 60 秒（佇列塞住）就降成 1 條
  - 每頁前檢查降速旗標、load1（> 25 暫停、< 20 繼續）
- 進度：gazette-ocr/_progress.json（冊數、頁數、每頁平均秒數），log 印到 stderr

使用：cron/1hr/gazette-ocr-scan.php、gazette-ocr-scan-2.php 每小時各啟動一次，輪流交接、不留空檔（2026-12-28 Ronny）：
  - 同時只有一支在做（OUT_DIR/.ocr-scan.lock 檔案鎖）。新的一支啟動時，舊的跑不到 HANDOFF_AFTER（2 小時）就直接結束；
    跑滿了就留交接記號（.ocr-scan.handoff），舊的做完手上那頁、存好進度就結束，新的拿到鎖後從下一頁接著做
  - 要兩個 cron 檔：run.php 看到同一個 cron 檔還在跑就不啟動，只有一個檔的話新的一支永遠起不來；兩個檔輪流，每支最多跑 2 小時多
  - run.php 對 1hr 的作業超過 3 小時會砍掉；萬一沒人來交接，跑滿 max_minutes（預設 170）也自己結束
  - 改了程式，最晚 2 小時換下一支時生效
  python3 ocr-scan.py
  limit=3 python3 ocr-scan.py     # 只做 3 冊
  only=0880101 python3 ocr-scan.py
"""
import concurrent.futures
import datetime
import fcntl
import glob
import gzip
import json
import os
import re
import statistics
import subprocess
import sys
import threading
import time

import pymupdf
import requests

DIR = os.path.dirname(os.path.abspath(__file__))
PDF_DIR = os.path.join(DIR, 'gazette-pdf')
OUT_DIR = '/srv/data-20t-1/seagate-4t/lydata/gazette-ocr'
API = 'https://paddleocr.api.openfun.app/'
MODEL = 'v6-medium'
MAX_VOL = 89
DEADLINE = time.time() + 60 * float(os.getenv('max_minutes') or 170)
HANDOFF_AFTER = 115 * 60     # 舊的一支跑滿這麼久就交接（cron 每小時一次，留 5 分鐘誤差＝跑滿 2 小時的那次 cron 交接）
LOCK = os.path.join(OUT_DIR, '.ocr-scan.lock')
HANDOFF = os.path.join(OUT_DIR, '.ocr-scan.handoff')
OWNER = os.path.join(OUT_DIR, '.ocr-scan.owner')    # 目前在做的那支：pid 與啟動時間


def take_over():
    """拿到鎖回傳鎖檔；舊的一支還不用交接回傳 None"""
    lk = open(LOCK, 'a')
    try:
        fcntl.flock(lk, fcntl.LOCK_EX | fcntl.LOCK_NB)
    except BlockingIOError:
        try:
            owner = json.load(open(OWNER))
        except (OSError, ValueError):
            owner = {'started': 0, 'pid': '?'}
        if time.time() - owner['started'] < HANDOFF_AFTER:
            return None
        log(f'請 pid {owner["pid"]} 交接（已跑 {(time.time() - owner["started"]) / 60:.0f} 分鐘）')
        open(HANDOFF, 'w').close()
        t = time.time()
        while True:          # 舊的做完手上那頁就放開鎖；最多等 15 分鐘（429 退避時會等比較久）
            try:
                fcntl.flock(lk, fcntl.LOCK_EX | fcntl.LOCK_NB)
                break
            except BlockingIOError:
                if time.time() - t > 900:
                    log('等 15 分鐘舊的還沒交接，這次不做')
                    return None
                time.sleep(2)
        log(f'接手（等了 {time.time() - t:.0f} 秒）')
    if os.path.exists(HANDOFF):
        os.remove(HANDOFF)
    with open(OWNER + '.tmp', 'w') as f:
        json.dump({'pid': os.getpid(), 'started': time.time()}, f)
    os.replace(OWNER + '.tmp', OWNER)
    return lk


def stop_now():
    """本輪時間到，或下一支來交接"""
    return time.time() > DEADLINE or os.path.exists(HANDOFF)


def log(msg):
    print(f'{datetime.datetime.now():%m-%d %H:%M:%S} {msg}', file=sys.stderr, flush=True)


def api_key():
    return subprocess.check_output(['php', '-r', 'include "' + os.path.join(DIR, '..', '..', 'config.php')
                                    + '"; echo getenv("OPENFUN_API_KEY");']).decode().strip()


def slots_now():
    """lyapi 可用的 paddleocr 連線數上限（實際再受 max_slots 限制）。
    2026-12-28 起全天都是 2（Ronny 取消 4090 的時段限制；實驗：OCR 1 條跟直播 ASR 同時跑，直播延遲 p95 14.2→14.3 秒）"""
    return 2


def other_ocr_running():
    for p in glob.glob('/proc/[0-9]*/cmdline'):
        try:
            if b'ocr-images.py' in open(p, 'rb').read():
                return True
        except OSError:
            pass
    return False


recent = []          # 最近 20 頁的請求秒數
recent_lock = threading.Lock()
gate_lock = threading.Lock()


# infra 2026-12-26：ocr-images.py 被 429 擋太多次，先最多 1 條，確認第一冊的 429 次數後再開到 2 條（max_slots=2）
# 2026-12-27 12:07 起開 2 條，12:10 起一直遇到 429（到 14:48 共 110 次、累計等 21,085 秒），照 infra 規則退回 1 條。
# infra 查到 429 不是連線數限制：internal-api 的 paddleocr 設了讓路給 asr-tool（gpuYieldTo），asr-tool 有工作時新請求一律 429，
# 12:10 剛好是假日歷史 ASR 開始忙；paddleocr 本身能同時處理 2 個。之後在 asr-tool 閒著的時段（平日晚上）再試 2 條
MAX_SLOTS = int(os.getenv('max_slots') or 1)
r429 = {'n': 0, 'wait': 0.0, 'logged': 0}


def allowed():
    n = min(slots_now(), MAX_SLOTS)
    if n and other_ocr_running():
        return -1
    with recent_lock:
        if n > 1 and len(recent) >= 10 and statistics.median(recent) > 60:
            n = 1
    return n


def wait_turn(slot):
    """第 slot 條（0 起算）可以送時回傳 True；時段外回傳 False；這時段用不到這一條回傳 None（交給其他條做完這冊）"""
    paused = None
    while True:
        if stop_now():
            return False
        n = allowed()
        if n == 0:
            return False
        why = None
        if n < 0:
            why = 'ocr-images.py 在跑'
        elif slot >= n:
            return None
        else:
            with gate_lock:
                load = os.getloadavg()[0]
                if os.path.exists('/srv/config/slowdown'):
                    why = '降速中'
                elif load > (20 if paused else 25):
                    why = f'load1 {load:.1f}'
        if not why:
            if paused:
                log(f'第 {slot + 1} 條繼續')
            return True
        if why != paused and slot == 0:
            log(f'暫停：{why}')
        paused = why
        time.sleep(60)


def page_image(doc, i):
    page = doc[i]
    imgs = page.get_images()
    if len(imgs) == 1:
        x = doc.extract_image(imgs[0][0])
        if x and x.get('image'):
            return x['image'], x['width'], x['height'], 'image/' + ('jpeg' if x['ext'] in ('jpg', 'jpeg') else x['ext'])
    pix = page.get_pixmap(dpi=200)
    return pix.tobytes('png'), pix.width, pix.height, 'image/png'


def ocr(session, key, data, ctype, name):
    for attempt in range(20):
        t = time.time()
        try:
            r = session.post(API, headers={'X-Api-Key': key}, data={'model': MODEL},
                             files={'file': (name, data, ctype)}, timeout=300)
        except requests.RequestException as e:
            log(f'{name}: {e}，60 秒後重試')
            time.sleep(60)
            continue
        with recent_lock:
            recent.append(time.time() - t)
            del recent[:-20]
        if r.status_code == 429:
            # 等待時間每次加倍（Retry-After 或 5 秒起，最多 10 分鐘）；前 5 次記下回應，查是誰擋的
            w = min(int(r.headers.get('Retry-After') or 5) * 2 ** min(attempt, 7), 600)
            with recent_lock:
                r429['n'] += 1
                r429['wait'] += w
                if r429['logged'] < 5:
                    r429['logged'] += 1
                    hdr = {k: v for k, v in r.headers.items() if k.lower() not in ('set-cookie', 'authorization')}
                    log(f'{name}: 429 等 {w} 秒；header {json.dumps(hdr, ensure_ascii=False)}；body {r.text[:300]!r}')
            time.sleep(w)
            continue
        if r.status_code in (502, 503, 504):
            time.sleep(30)
            continue
        if r.status_code != 200:
            raise RuntimeError(f'{name}: HTTP {r.status_code} {r.text[:200]}')
        return r.json(), time.time() - t
    raise RuntimeError(f'{name}: 重試 20 次都失敗')


def is_scan(path):
    try:
        doc = pymupdf.open(path)
    except Exception:
        return False
    n = min(3, len(doc))
    return n > 0 and all(not doc[i].get_text().strip() and doc[i].get_images() for i in range(n))


def books_todo():
    out = []
    only = os.getenv('only')
    for p in sorted(glob.glob(os.path.join(PDF_DIR, '*.pdf')), reverse=True):
        gid = os.path.basename(p)[:-4]
        if not re.fullmatch(r'\d{7}', gid) or int(gid[:3]) > MAX_VOL:
            continue
        if only and gid != only:
            continue
        if os.path.exists(os.path.join(OUT_DIR, gid + '.jsonl.gz')):
            continue
        out.append((gid, p))
    return out


def progress(add_books, add_pages, add_sec):
    p = os.path.join(OUT_DIR, '_progress.json')
    st = json.load(open(p)) if os.path.exists(p) else {'books': 0, 'pages': 0, 'sec': 0.0}
    st['books'] += add_books
    st['pages'] += add_pages
    st['sec'] = round(st['sec'] + add_sec, 1)
    st['sec_per_page'] = round(st['sec'] / st['pages'], 2) if st['pages'] else None
    st['r429'] = st.get('r429', 0) + r429['n']
    st['wait429'] = round(st.get('wait429', 0) + r429['wait'], 1)
    r429['n'] = 0
    r429['wait'] = 0.0
    st['updated_at'] = datetime.datetime.now().astimezone().isoformat(timespec='seconds')
    json.dump(st, open(p + '.tmp', 'w'))
    os.replace(p + '.tmp', p)
    return st


def do_book(session, key, gid, path):
    """整冊做完回傳 True；時段結束回傳 False"""
    doc = pymupdf.open(path)
    partial = os.path.join(OUT_DIR, gid + '.partial.jsonl')
    done = set()
    if os.path.exists(partial):
        for line in open(partial):
            try:
                done.add(json.loads(line)['page'])
            except ValueError:
                pass
    todo = [i for i in range(len(doc)) if i not in done]
    lock = threading.Lock()
    fp = open(partial, 'a')
    stop = threading.Event()
    stat = {'pages': 0, 'sec': 0.0}
    queue = list(todo)

    def worker(slot):
        mydoc = pymupdf.open(path)   # pymupdf 文件物件不能跨執行緒共用
        while not stop.is_set():
            with lock:
                if not queue:
                    return
                i = queue.pop(0)
            ok = wait_turn(slot)
            if not ok:
                with lock:
                    queue.insert(0, i)
                if ok is False:
                    stop.set()
                return
            data, w, h, ctype = page_image(mydoc, i)
            items, sec = ocr(session, key, data, ctype, f'{gid}-p{i}')
            rec = {
                'page': i, 'w': w, 'h': h,
                'score': round(sum(x['score'] for x in items) / len(items), 3) if items else None,
                'items': [{'box': x['box'], 'text': x['text'], 'score': round(x['score'], 3)} for x in items],
            }
            with lock:
                fp.write(json.dumps(rec, ensure_ascii=False, separators=(',', ':')) + '\n')
                fp.flush()
                stat['pages'] += 1
                stat['sec'] += sec

    # 執行緒數 = 連線上限；時段只給 1 條時第 2 條把頁還回去先結束，由第 1 條做完整冊
    with concurrent.futures.ThreadPoolExecutor(MAX_SLOTS) as ex:
        for f in [ex.submit(worker, s) for s in range(MAX_SLOTS)]:
            f.result()
    fp.close()
    finished = not stop.is_set() and not queue
    if finished:
        recs = sorted((json.loads(l) for l in open(partial)), key=lambda r: r['page'])
        recs = list({r['page']: r for r in recs}.values())
        with gzip.open(os.path.join(OUT_DIR, gid + '.jsonl.gz.tmp'), 'wt', encoding='utf-8') as f:
            for r in recs:
                f.write(json.dumps(r, ensure_ascii=False, separators=(',', ':')) + '\n')
        os.replace(os.path.join(OUT_DIR, gid + '.jsonl.gz.tmp'), os.path.join(OUT_DIR, gid + '.jsonl.gz'))
        os.remove(partial)
    st = progress(1 if finished else 0, stat['pages'], stat['sec'])
    log(f'{gid} {"完成" if finished else "暫停"}：本次 {stat["pages"]} 頁（全冊 {len(doc)} 頁）；'
        f'累計 {st["books"]} 冊 {st["pages"]} 頁、每頁 {st["sec_per_page"]} 秒、429 共 {st["r429"]} 次等 {st["wait429"]} 秒')
    return finished


def main():
    if slots_now() == 0:
        return
    os.makedirs(OUT_DIR, exist_ok=True)
    lk = take_over()
    if not lk:
        return
    limit = int(os.getenv('limit') or 0)
    key = api_key()
    session = requests.Session()
    session.trust_env = False           # 內部服務不走 proxy（跟 ocr-images.py 一樣）
    n = 0
    for gid, path in books_todo():
        if not is_scan(path):
            continue
        if not do_book(session, key, gid, path):
            log('交接給下一支' if os.path.exists(HANDOFF) else '本輪時間到')
            return
        n += 1
        if limit and n >= limit:
            return


if __name__ == '__main__':
    main()
