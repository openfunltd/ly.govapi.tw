#!/usr/bin/env python3
"""
早年掃描版公報（40～89 卷，1951～2000，PDF 沒有文字層）整冊 OCR，先把文字存起來，之後再切會議、發言。

- 來源：gazette-pdf/{卷:03d}{期:02d}{冊:02d}.pdf，前 3 頁都沒有文字、只有圖的才算掃描版；新到舊做
- 每頁的掃描圖直接從 PDF 抽到記憶體送 paddleocr.api.openfun.app（v6-medium），不寫暫存圖片檔
  （一頁不只一張圖時整頁算圖 200dpi）
- 結果：lydata/gazette-ocr/{公報編號}.jsonl.gz，每行一頁
  {"page": 0 起算, "w", "h", "score": 文字框信心平均, "items": [{"box", "text", "score"}]}
  做到一半的冊先寫 {公報編號}.partial.jsonl，中斷後從下一頁接著做
- 時段與連線（infra 2026-12-26）：
  - 只在平日 19:00～08:00、週六日、國定假日（imports/ivod/office-calendar.json）跑，時段外結束程式
  - 跟 ocr-images.py 合計 lyapi 19～22 點 1 條、22～08 點與放假日 2 條；ocr-images.py 在跑就等它
  - 最近 20 頁的請求時間中位數超過 60 秒（佇列塞住）就降成 1 條
  - 每頁前檢查降速旗標、load1（> 25 暫停、< 20 繼續）、io full avg60（> 20 暫停）
- 進度：gazette-ocr/_progress.json（冊數、頁數、每頁平均秒數），log 印到 stderr

使用：cron/1hr/gazette-ocr-scan.php 每小時跑一輪，每輪最多 max_minutes 分鐘（預設 150；run.php 對 1hr 的作業超過 3 小時會砍掉）
  python3 ocr-scan.py
  limit=3 python3 ocr-scan.py     # 只做 3 冊
  only=0880101 python3 ocr-scan.py
"""
import concurrent.futures
import datetime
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
CAL = os.path.join(DIR, '..', 'ivod', 'office-calendar.json')
API = 'https://paddleocr.api.openfun.app/'
MODEL = 'v6-medium'
MAX_VOL = 89
DEADLINE = time.time() + 60 * float(os.getenv('max_minutes') or 150)


def log(msg):
    print(f'{datetime.datetime.now():%m-%d %H:%M:%S} {msg}', file=sys.stderr, flush=True)


def api_key():
    return subprocess.check_output(['php', '-r', 'include "' + os.path.join(DIR, '..', '..', 'config.php')
                                    + '"; echo getenv("OPENFUN_API_KEY");']).decode().strip()


CALENDAR = json.load(open(CAL))['days']


def is_off_day(d):
    c = CALENDAR.get(d.strftime('%Y-%m-%d'))
    return c['off'] if c else d.weekday() >= 5


def busy_hours():
    """平日 09～19 才看 io full（infra 2026-12-27）：io full 是全機指標，瓶頸在 data-20t-1（sdb）上很多短命程式的小隨機讀取，
    整冊 OCR 幾乎不碰磁碟，停下來也不會讓 IO 變好；週末、夜間不看，load1 與降速旗標照舊遵守"""
    now = datetime.datetime.now()
    return not is_off_day(now) and 9 <= now.hour < 19


def slots_now():
    """這個時間 lyapi 可用的 paddleocr 連線數（跟 ocr-images.py 合計）；0 表示時段外"""
    now = datetime.datetime.now()
    if is_off_day(now) or now.hour < 8 or now.hour >= 22:
        return 2
    if now.hour >= 19:
        return 1
    return 0


def other_ocr_running():
    for p in glob.glob('/proc/[0-9]*/cmdline'):
        try:
            if b'ocr-images.py' in open(p, 'rb').read():
                return True
        except OSError:
            pass
    return False


def io_full_avg60():
    try:
        for line in open('/proc/pressure/io'):
            if line.startswith('full'):
                return float(re.search(r'avg60=([\d.]+)', line).group(1))
    except OSError:
        pass
    return 0.0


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
        if time.time() > DEADLINE:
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
                io = io_full_avg60()
                if os.path.exists('/srv/config/slowdown'):
                    why = '降速中'
                elif load > (20 if paused else 25):
                    why = f'load1 {load:.1f}'
                elif io > 20 and busy_hours():
                    why = f'io full avg60 {io:.1f}'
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
    limit = int(os.getenv('limit') or 0)
    key = api_key()
    session = requests.Session()
    session.trust_env = False           # 內部服務不走 proxy（跟 ocr-images.py 一樣）
    n = 0
    for gid, path in books_todo():
        if not is_scan(path):
            continue
        if not do_book(session, key, gid, path):
            log('時段結束或本輪時間到')
            return
        n += 1
        if limit and n >= limit:
            return


if __name__ == '__main__':
    main()
