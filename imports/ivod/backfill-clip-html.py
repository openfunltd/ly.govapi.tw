#!/usr/bin/env python3
"""補抓早年 IVOD Clip 網頁（2026-12 起；Clip 1～86190 是 2005-10～2016-03，之前沒抓）。

  python3 backfill-clip-html.py [--from 86190] [--to 1] [--interval 1]

從 --from 往回抓到 --to，存 html/clip-{編號}.html（已有的跳過）。一次一個請求、每個請求間隔 --interval 秒，
輪流用環境變數 IVOD_PROXIES（逗號分隔的 proxy URL）；沒設就用 https_proxy。
抓不到（沒有 readyPlayer）的記到 html-missing.txt，不重試。進度寫在 backfill-clip-html.state，中斷後重跑接著做。
load1 > 25 或 /srv/config/slowdown 存在就暫停，降到 20 以下再繼續。
對立法院（infra 2026-12-25）：平日 09–15 間隔至少 3 秒；連續 5 次 5xx／逾時／429 停 10 分鐘；
某條 proxy 連不上就跳過那條 10 分鐘（proxy 線路跟其他服務共用，可能換線中）。
"""
import argparse, os, sys, time

import requests

HERE = os.path.dirname(os.path.abspath(__file__))
STATE = os.path.join(HERE, 'backfill-clip-html.state')
MISSING = os.path.join(HERE, 'html-missing.txt')
UA = {'User-Agent': 'Mozilla/5.0 (Windows NT 6.1; rv:8.0) Gecko/20100101 Firefox/8.0'}


def wait_load():
    th = 25
    while os.getloadavg()[0] > th or os.path.exists('/srv/config/slowdown'):
        th = 20
        time.sleep(30)


def interval(base):
    t = time.localtime()
    return max(base, 3.0) if t.tm_wday < 5 and 9 <= t.tm_hour < 15 else base


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('--from', dest='start', type=int, default=86190)
    ap.add_argument('--to', type=int, default=1)
    ap.add_argument('--interval', type=float, default=1.0)
    a = ap.parse_args()
    proxies = [p for p in (os.environ.get('IVOD_PROXIES') or os.environ.get('https_proxy') or '').split(',') if p]
    if not proxies:
        sys.exit('沒有 proxy（IVOD_PROXIES 或 https_proxy）')
    start = a.start
    if os.path.exists(STATE):
        start = min(start, int(open(STATE).read().strip()) - 1)
    ok = miss = err = 0
    pi = 0
    last = 0.0
    bad_until = {}      # proxy → 這個時間以前跳過
    streak = 0          # 連續 5xx／逾時／429 次數
    for v in range(start, a.to - 1, -1):
        target = os.path.join(HERE, 'html', f'clip-{v}.html')
        if os.path.exists(target):
            continue
        if v % 100 == 0:
            wait_load()
        for attempt in range(3):
            if streak >= 5:
                print(f'{time.strftime("%m-%d %H:%M:%S")} 連續 {streak} 次 5xx／逾時／429，停 10 分鐘', file=sys.stderr, flush=True)
                time.sleep(600)
                streak = 0
            while True:
                live = [x for x in proxies if bad_until.get(x, 0) < time.time()]
                if live:
                    break
                time.sleep(60)
            time.sleep(max(0, last + interval(a.interval) - time.time()))
            last = time.time()
            p = live[pi % len(live)]
            pi += 1
            try:
                r = requests.get(f'https://ivod.ly.gov.tw/Play/Clip/1M/{v}', headers=UA, timeout=30,
                                 proxies={'https': p, 'http': p})
                body = r.text
            except requests.exceptions.ProxyError as e:
                bad_until[p] = time.time() + 600
                print(f'{v}: proxy #{proxies.index(p)} 連不上，跳過 10 分鐘', file=sys.stderr, flush=True)
                continue
            except Exception as e:
                err += 1
                streak += 1
                print(f'{v}: {type(e).__name__}，重試', file=sys.stderr, flush=True)
                continue
            if r.status_code in (403, 407):
                bad_until[p] = time.time() + 600
                print(f'{v}: proxy #{proxies.index(p)} HTTP {r.status_code}（可能被擋），跳過 10 分鐘', file=sys.stderr, flush=True)
                continue
            if r.status_code >= 500 or r.status_code == 429:
                err += 1
                streak += 1
                print(f'{v}: HTTP {r.status_code}，重試', file=sys.stderr, flush=True)
                continue
            streak = 0
            if 'readyPlayer("' in body:
                tmp = target + '.tmp'
                with open(tmp, 'w', encoding='utf-8') as f:
                    f.write(body)
                os.replace(tmp, target)
                ok += 1
            else:
                with open(MISSING, 'a') as f:
                    f.write(f'clip-{v}\t{r.status_code}\n')
                miss += 1
            break
        else:
            with open(MISSING, 'a') as f:      # 三次都失敗：記下來，之後可以用 --from/--to 單獨補
                f.write(f'clip-{v}\terror\n')
        with open(STATE, 'w') as f:
            f.write(str(v))
        if (ok + miss) % 500 == 0 and ok + miss:
            print(f'{time.strftime("%m-%d %H:%M:%S")} 到 {v}：存 {ok}、沒有 {miss}、錯誤 {err}', flush=True)
    print(f'{time.strftime("%m-%d %H:%M:%S")} 完成：存 {ok}、沒有 {miss}、錯誤 {err}', flush=True)


if __name__ == '__main__':
    main()
