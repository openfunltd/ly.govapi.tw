"""補下載舊的 Full 影片給畫面分析（cron/5min/ivod-frames.php → run-frames.py 會接手分析、跑完刪影片）。

新影片由 ivod-wav-full.php 轉 wav 時順便存下；這支補 cron 接上之前就轉完的。
  - 一次只抓一支，TS 分段依序下載、不並行（不要對立法院造成負擔），1M 畫質
  - 存到 IVOD_VIDEO_DIR（預設 imports/ivod/video-cache）/{id}.mp4；分段先放 {id}.parts/，接好才改名，失敗就清掉
  - video-cache 裡待分析的影片超過 --max-gb（預設 8）就等分析消化；系統碟剩不到 50GB 就停
  - 已分析過（frames/{id}/result.json）、已經在 video-cache、失敗 3 次的跳過

用法：python backfill-video.py --date 2026-12-16      # 某一天的 Full 影片
      python backfill-video.py 17905 17906            # 指定影片
"""
import argparse, glob, json, os, re, shutil, subprocess, sys, time, urllib.request

HERE = os.path.dirname(os.path.abspath(__file__))
VDIR = os.environ.get('IVOD_VIDEO_DIR') or os.path.join(HERE, 'video-cache')
FDIR = os.environ.get('IVOD_FRAMES_DIR') or os.path.join(HERE, 'frames')
UA = {'User-Agent': 'Mozilla/5.0'}
MIN_FREE = 50e9


def get(url, tries=5):
    for a in range(tries):
        try:
            return urllib.request.urlopen(urllib.request.Request(url, headers=UA), timeout=60).read()
        except Exception:
            if a == tries - 1:
                raise
            time.sleep(10 * (a + 1))


def segments(vid):
    """Full 1M 的 TS 分段網址：播放頁 → playlist.m3u8（主清單）→ chunklist → .ts（只收 .ts，見 ivod-wav.php 的事故說明）"""
    page = get(f'https://ivod.ly.gov.tw/Play/Full/1M/{vid}').decode()
    m3u8 = re.search(r'readyPlayer\("([^"]+\.m3u8)"', page).group(1)
    base = m3u8.rsplit('/', 1)[0] + '/'
    chunk = re.search(r'^(chunklist[^\s]+\.m3u8)', get(m3u8).decode(), re.M).group(1)
    lines = [l.strip() for l in get(base + chunk).decode().splitlines()]
    ts = [l for l in lines if l and not l.startswith('#')]
    if not ts or any('.m3u8' in t or '.ts' not in t for t in ts):
        raise RuntimeError('媒體清單不是 TS 分段')
    return [base + t for t in ts]


def cache_gb():
    return sum(os.path.getsize(p) for p in glob.glob(os.path.join(VDIR, '*.mp4'))) / 1e9


def download(vid):
    parts = os.path.join(VDIR, f'{vid}.parts')
    tmp = os.path.join(VDIR, f'{vid}.tmp.mp4')
    try:
        os.makedirs(parts, exist_ok=True)
        urls = segments(vid)
        files = []
        for k, u in enumerate(urls):
            f = os.path.join(parts, f'{k:05d}.ts')
            if not os.path.exists(f):
                data = get(u)
                with open(f + '.tmp', 'wb') as fh:
                    fh.write(data)
                os.rename(f + '.tmp', f)
            files.append(f)
        with open(os.path.join(parts, 'list.txt'), 'w') as fh:
            fh.write(''.join(f"file '{f}'\n" for f in files))
        subprocess.run(['nice', 'ffmpeg', '-nostdin', '-loglevel', 'error', '-threads', '2', '-y', '-f', 'concat', '-safe', '0',
                        '-i', os.path.join(parts, 'list.txt'), '-c', 'copy', '-movflags', '+faststart', tmp],
                       check=True, timeout=1800)
        os.rename(tmp, os.path.join(VDIR, f'{vid}.mp4'))
        return len(urls)
    finally:
        shutil.rmtree(parts, ignore_errors=True)
        if os.path.exists(tmp):
            os.remove(tmp)


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('ids', nargs='*')
    ap.add_argument('--date')
    ap.add_argument('--max-gb', type=float, default=8)
    a = ap.parse_args()
    ids = list(a.ids)
    if a.date:
        for f in glob.glob(os.path.join(HERE, 'ivod-data', '*.json')):
            try:
                d = json.load(open(f, encoding='utf-8'))
            except ValueError:
                continue
            if d.get('type') == 'Full' and d.get('date') == a.date:
                ids.append(str(d['id']))
    ids = sorted(set(ids), key=int, reverse=True)       # 新的先
    os.makedirs(VDIR, exist_ok=True)
    print(f'要補 {len(ids)} 支：{" ".join(ids)}', flush=True)
    for vid in ids:
        fail = os.path.join(FDIR, f'{vid}.fail')
        if os.path.exists(os.path.join(FDIR, vid, 'result.json')) or os.path.exists(os.path.join(VDIR, f'{vid}.mp4')):
            print(f'{vid}: 已分析或已下載，跳過', flush=True)
            continue
        if os.path.exists(fail) and int(open(fail).read() or 0) >= 3:
            print(f'{vid}: 分析失敗 3 次，跳過', flush=True)
            continue
        while cache_gb() > a.max_gb:
            time.sleep(60)
        if shutil.disk_usage(VDIR).free < MIN_FREE:
            print(f'系統碟剩不到 {MIN_FREE / 1e9:.0f}GB，停止', file=sys.stderr)
            return 1
        t0 = time.time()
        try:
            n = download(vid)
        except Exception as e:
            print(f'{vid}: 下載失敗 {e}', file=sys.stderr, flush=True)
            continue
        size = os.path.getsize(os.path.join(VDIR, f'{vid}.mp4')) / 1e9
        print(f'{vid}: {n} 段、{size:.2f} GB、{(time.time() - t0) / 60:.1f} 分鐘', flush=True)


if __name__ == '__main__':
    sys.exit(main())
