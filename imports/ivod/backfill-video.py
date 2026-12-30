"""補下載舊的 Full 影片給畫面分析（cron/1hr/ivod-frames.php → run-frames.py 會接手分析、跑完刪影片）。

新影片由 ivod-wav-full.php 轉 wav 時順便存下；這支補 cron 接上之前就轉完的。
  - 長期回補同時抓 DOWNLOAD_WORKERS（2）支（有直播時、09:00～18:00 只 1 支），每支的 TS 分段依序下載（IVOD 影片是中華電信的服務、立法院付固定年費，2026-12-29），1M 畫質；6632（2013-09）以前的舊影片只有 300K，改抓 300K（見 FIRST_1M_ID）
  - 存到 IVOD_VIDEO_DIR（預設 imports/ivod/video-cache）/{id}.mp4：TS 分段下載後直接送進 ffmpeg（stdin）轉成 {id}.tmp.mp4，
    做完才改名，失敗就清掉；分段不落地、不加 +faststart（只給畫面分析、抽 wav 用），磁碟只寫一份。每支限速 RATE_MB MB/s
  - video-cache 裡待分析的影片超過 --max-gb（預設 8）就等分析消化；系統碟剩不到 50GB 就停
  - 已分析過（frames/{id}/result.json）、已經在 video-cache、失敗 3 次的跳過
  - 全站降速旗標（/srv/config/slowdown，見 openfun-infra docs/slowdown-flag.md）亮著時，每支影片下載前停下來等；
    同一支影片下載到一半不停（TS 連線開著太久會逾時）

長期回補（--continue，cron/5min/ivod-backfill.php）：由新往舊補到 --until，每輪最多 --max-minutes 分鐘，
  - 待補清單從 ivod-data 建一次存 backfill-video-queue.json，一天重建一次（ivod-data 十萬個檔，不每輪掃）；
    還沒有 AI 逐字稿（ivod-transcript/{id}.json 沒有 whisperx）的排前面，同一組裡新的先
  - 已分析／已下載／失敗 3 次的跳過，所以中斷了下一輪會從沒補到的接著補，不另記進度
  - video-cache 待分析超過 --max-gb、全站降速中：這一輪直接結束，下一輪再看（不在 cron 裡空等）
  - 待 ASR 的歷史影片（wav/ 裡的 wav＋已分析、等抽 wav 的 mp4）超過 40 支就不下載，降到 30 支以下再繼續；
    還有待 ASR 的、卻 24 小時沒有任何歷史影片做完 ASR，就以結束碼 1 結束（cron 錯誤會送 Slack），一天最多一次（見 backlog()）
  - 單支影片的問題不擋整條佇列：播放頁顯示「不存在的網頁」（影片下架）直接記失敗 3 次永久跳過，
    播放頁／清單格式不對（找不到 m3u8、chunklist）記失敗 1 次，都接著下載下一支
  - 下載失敗（IVOD 回錯誤或逾時）就停這一輪並退避：10 分鐘、30 分鐘、1.5 小時…最多 6 小時，成功一支就歸零
    （狀態存 backfill-video-state.json）
  - 每天新影片的 ivod-wav／ivod-frames 優先：run-frames.py 由新到舊分析，新影片會排在回補的前面

用法：python backfill-video.py --date 2026-12-16      # 某一天的 Full 影片
      python backfill-video.py 17905 17906            # 指定影片
      python backfill-video.py --continue --until 2020-01-01 --max-minutes 50
"""
import argparse, glob, json, os, re, shutil, subprocess, sys, time, urllib.error, urllib.request

# infra 要求暫停磁碟重 IO 的批次時放這個檔：每支影片開始前看到就結束這一輪，手上那支做完
PAUSE_FILE = '/tmp/lycron-heavy-io.pause'
sys.path.insert(0, '/srv/config/slowdown-lib')
try:
    import slowdown
except ImportError:          # 不在 4090 上（沒有降速旗標）就不等
    slowdown = None

HERE = os.path.dirname(os.path.abspath(__file__))
VDIR = os.environ.get('IVOD_VIDEO_DIR') or os.path.join(HERE, 'video-cache')
FDIR = os.environ.get('IVOD_FRAMES_DIR') or os.path.join(HERE, 'frames')
UA = {'User-Agent': 'Mozilla/5.0'}
MIN_FREE = 20e9   # 2026-12-25 起 video-cache／wav 是連結，指到 /srv/scratch-20t/lyapi-ivod（quota 200GB，infra）：剩 20GB 就停
QUEUE = os.path.join(HERE, 'backfill-video-queue.json')
STATE = os.path.join(HERE, 'backfill-video-state.json')


class VideoError(Exception):
    """這支影片本身的問題（下架、頁面格式不對），不是 IVOD 連線出錯：記在這支的 .fail，不退避"""
    def __init__(self, msg, gone=False):
        super().__init__(msg)
        self.gone = gone


def get(url, tries=5):
    for a in range(tries):
        try:
            return urllib.request.urlopen(urllib.request.Request(url, headers=UA), timeout=60).read()
        except Exception:
            if a == tries - 1:
                raise
            time.sleep(10 * (a + 1))


# 舊的 Full 只有 300K：2026-12-27 逐支試 1M 串流，6605（2013-06-27）以前都是 404，6632（2013-09-17 起）以後都有，
# 中間 6606～6631 沒有這些編號。所以 6632 以前抓 300K，其他抓 1M
FIRST_1M_ID = 6632


def segments(vid):
    """Full 的 TS 分段網址：編號小於 FIRST_1M_ID 抓 300K，其他抓 1M"""
    return segments_q(vid, '1M' if int(vid) >= FIRST_1M_ID else '300K')


def segments_q(vid, quality):
    """TS 分段網址：播放頁 → playlist.m3u8（主清單）→ chunklist → .ts（只收 .ts，見 ivod-wav.php 的事故說明）"""
    page = get(f'https://ivod.ly.gov.tw/Play/Full/{quality}/{vid}').decode()
    m = re.search(r'readyPlayer\("([^"]+\.m3u8)"', page)
    if not m:
        if '不存在的網頁' in page:
            raise VideoError('播放頁顯示「不存在的網頁」', gone=True)
        raise VideoError('播放頁沒有 readyPlayer')
    m3u8 = m.group(1)
    base = m3u8.rsplit('/', 1)[0] + '/'
    try:
        master = get(m3u8, tries=2).decode()
    except urllib.error.HTTPError as e:
        # 播放頁正常、串流伺服器對這支回 404（2026-12-25 16098 是這樣，前後年份的影片都正常）：是這支影片的問題，
        # 不要當成 IVOD 連線出錯讓整條佇列退避，記失敗換下一支
        if e.code == 404:
            raise VideoError('串流主清單 404')
        raise
    m = re.search(r'^(chunklist[^\s]+\.m3u8)', master, re.M)
    if not m:
        raise VideoError('主清單裡沒有 chunklist')
    chunk = m.group(1)
    lines = [l.strip() for l in get(base + chunk).decode().splitlines()]
    ts = [l for l in lines if l and not l.startswith('#')]
    if not ts or any('.m3u8' in t or '.ts' not in t for t in ts):
        raise VideoError('媒體清單不是 TS 分段')
    return [base + t for t in ts]


def cached_mp4s():
    """暫存裡下載完成的 {id}.mp4（排除合併中、或程式被砍留下的 {id}.tmp.mp4）"""
    return [f for f in glob.glob(os.path.join(VDIR, '*.mp4')) if re.fullmatch(r'\d+\.mp4', os.path.basename(f))]


def cache_gb():
    return sum(os.path.getsize(p) for p in cached_mp4s()) / 1e9


# 2026-12-30 infra：原本分段先寫進 {id}.parts/、ffmpeg concat 合併、+faststart 再整檔重寫，磁碟寫 3 份、讀 2 份，
# 兩支同時下載 video-cache 那顆 HDD 被打到 100MB/s 以上（09:33 load1 73）。改成分段直接送進 ffmpeg 的 stdin、不加 +faststart，
# 磁碟只寫一份；ffmpeg 用 ionice -c3，每支限速 RATE_MB MB/s（兩支合計不超過 30MB/s）
RATE_MB = 15


def download(vid):
    tmp = os.path.join(VDIR, f'{vid}.tmp.mp4')
    shutil.rmtree(os.path.join(VDIR, f'{vid}.parts'), ignore_errors=True)   # 舊版留下的分段
    p = None
    try:
        urls = segments(vid)
        p = subprocess.Popen(['nice', 'ionice', '-c3', 'ffmpeg', '-nostdin', '-loglevel', 'error', '-threads', '2', '-y',
                              '-f', 'mpegts', '-i', 'pipe:0', '-c', 'copy', '-f', 'mp4', tmp], stdin=subprocess.PIPE)
        t0, sent = time.time(), 0
        for u in urls:
            data = get(u)
            p.stdin.write(data)
            sent += len(data)
            ahead = sent / (RATE_MB * 1e6) - (time.time() - t0)
            if ahead > 0:
                time.sleep(ahead)
        p.stdin.close()
        if p.wait(timeout=1800) != 0:
            raise RuntimeError(f'ffmpeg 結束碼 {p.returncode}')
        os.rename(tmp, os.path.join(VDIR, f'{vid}.mp4'))
        return len(urls)
    finally:
        if p and p.poll() is None:
            p.kill()
            p.wait()
        if os.path.exists(tmp):
            os.remove(tmp)


def has_ai_transcript(vid):
    f = os.path.join(HERE, 'ivod-transcript', f'full-{vid}.json')   # 混放 Full/Clip 的目錄用 IVOD 代碼（ivod_key.py）；mp4、frames 只有 Full，維持數字
    if not os.path.exists(f):
        return False
    try:
        return bool(json.load(open(f, encoding='utf-8')).get('whisperx'))
    except ValueError:
        return False


QUEUE_ORDER = 'no-ai-first'
DOWNLOAD_WORKERS = 2     # 長期回補同時下載幾支（--continue）；每支的 TS 分段還是依序下載；有直播時只 1 支（見 live_now()）


def live_now():
    """有沒有直播（跟 whisper-transcript.php live_lane_free() 同一個判斷）：讀 cron/1min/live-asr-guard.php 每分鐘寫的
    /tmp/lyapi-live-status.json，live-asr.php 在跑、或 5 分鐘內有直播錄音就算有；狀態檔超過 3 分鐘沒更新也當作有。
    有直播時只同時下載 1 支，把磁碟 IO 讓給即時轉錄（infra 2026-12-30：12-30 09:30 兩支同時合併寫檔時 load 衝高、即時轉錄暫停）"""
    try:
        st = json.load(open('/tmp/lyapi-live-status.json'))
    except (OSError, ValueError):
        return True
    now = time.time()
    return now - st.get('at', 0) > 180 or bool(st.get('live_asr_running')) or now - st.get('latest_recording', 0) < 300

# 歷史 IVOD 補 AI 逐字稿（2026-12-25 Ronny 決定、infra 同意）：還沒有 AI 逐字稿的影片下載完，從 mp4 抽 wav 放 wav/，
# whisper-transcript.php 把這些歷史 wav 送 asr-tool（2026-12-28 起全天，見那邊的說明），做完就刪 wav。不另外向立法院下載。
# 歷史 wav 總量超過 WAV_MAX_GB 就先不抽；抽 wav 用 nice 19＋ionice -c3，load1 > 25 或全站降速時暫停，降到 20 以下再繼續
WAV_DIR = os.path.join(HERE, 'wav')
WAV_MAX_GB = 60   # 暫存在 /srv/scratch-20t/lyapi-ivod，infra 給 video-cache 100、wav 60、wav-cache 20GB


def wav_gb():
    return sum(os.path.getsize(p) for p in glob.glob(os.path.join(WAV_DIR, '*.wav'))) / 1e9


# 下載的煞車看「待 ASR 的歷史影片」支數，不等空間快滿才停（2026-12-28 Ronny）：
# 之前 ASR 停了一天，wav 堆到 60GB、mp4 等抽 wav 不能刪，video-cache＋wav 碰到 quota 200GB 的 80% 告警。
# 一支 wav 約 0.5GB，40 支約 20GB，ASR 順的時候一小時能做好幾支，夠它消化幾個小時
BACKLOG_STOP = 40      # 超過就不下載
BACKLOG_RESUME = 30    # 降到這裡以下才再下載（中間留落差，免得在門檻上開開停停）
STALL_HOURS = 24       # 有待 ASR 的、卻這麼久沒有歷史影片做完 ASR 就告警
ASR_LOG = os.path.join(HERE, 'ivod-asr-log.jsonl')


def needs_wav(vid):
    """video-cache 裡這支 mp4 是不是還在等抽 wav 給歷史 ASR"""
    return not (has_ai_transcript(vid) or os.path.exists(os.path.join(WAV_DIR, f'full-{vid}.wav'))
                or os.path.exists(os.path.join(HERE, 'ivod-asr-jobs', f'full-{vid}.json')))


def last_history_done():
    """ivod-asr-log.jsonl（whisper-transcript.php 寫的）最後一支歷史影片做完 ASR 的時間；沒有就 0"""
    if not os.path.exists(ASR_LOG):
        return 0
    with open(ASR_LOG, 'rb') as fh:
        fh.seek(max(0, os.path.getsize(ASR_LOG) - 500000))
        last = 0
        for line in fh:
            try:
                r = json.loads(line)
            except ValueError:
                continue
            if r.get('history') and r.get('status') == 'done':
                last = max(last, r.get('at', 0))
    return last


def backlog(st):
    """回傳 (可以下載嗎, 狀態)。待 ASR 支數超過 BACKLOG_STOP 停、低於 BACKLOG_RESUME 恢復（狀態記在 backfill-video-state.json）；
    有待 ASR 的、卻 STALL_HOURS 小時沒有歷史影片做完 ASR，回傳的狀態帶 stall 訊息"""
    wavs = len(glob.glob(os.path.join(WAV_DIR, 'full-*.wav')))
    mp4s = sum(1 for f in cached_mp4s()
               if os.path.exists(os.path.join(FDIR, os.path.basename(f)[:-4], 'result.json')) and needs_wav(os.path.basename(f)[:-4]))
    n = wavs + mp4s
    paused = n > BACKLOG_STOP or (st.get('backlog_paused') and n >= BACKLOG_RESUME)
    if paused != bool(st.get('backlog_paused')):
        st = state(backlog_paused=paused)
    stall = None
    last = last_history_done()
    if wavs and time.time() - last > STALL_HOURS * 3600:
        when = time.strftime('%m-%d %H:%M', time.localtime(last)) if last else '沒有紀錄'
        stall = (f'歷史 ASR 卡住：wav {wavs} 支待 ASR，超過 {STALL_HOURS} 小時沒有歷史影片做完（最後一支 {when}）；'
                 f'不送歷史的原因看 whisper-transcript.php 的「歷史 wav … 等待中」log')
    return not paused, {'n': n, 'wavs': wavs, 'mp4s': mp4s, 'stall': stall, 'st': st}


def extract_wav(vid, deadline):
    mp4 = os.path.join(VDIR, f'{vid}.mp4')
    wav = os.path.join(WAV_DIR, f'full-{vid}.wav')
    if (not os.path.exists(mp4) or has_ai_transcript(vid) or os.path.exists(wav)
            or os.path.exists(os.path.join(HERE, 'ivod-asr-jobs', f'full-{vid}.json'))):
        return False
    if wav_gb() > WAV_MAX_GB:
        return False
    th = 25
    while os.getloadavg()[0] > th or (slowdown and slowdown.active()):
        if time.time() > deadline:
            return False
        th = 20
        time.sleep(60)
    tmp = wav + '.tmp'
    r = subprocess.run(['nice', '-n', '19', 'ionice', '-c3', 'timeout', '-k', '15', '1800', 'ffmpeg', '-nostdin', '-loglevel', 'error',
                        '-y', '-i', mp4, '-vn', '-acodec', 'pcm_s16le', '-ar', '16000', '-ac', '1', '-f', 'wav', tmp],
                       capture_output=True, text=True)
    if r.returncode != 0 or not os.path.exists(tmp) or os.path.getsize(tmp) < 1e6:
        print(f'{vid}: 抽 wav 失敗 {r.stderr[-200:]}', file=sys.stderr, flush=True)
        if os.path.exists(tmp):
            os.remove(tmp)
        return False
    os.rename(tmp, wav)
    print(f'{vid}: 抽出 wav {os.path.getsize(wav) / 1e9:.2f} GB（歷史 AI 逐字稿用）', flush=True)
    return True


def queue(until):
    """長期回補的待補清單：until（含）以後、今天以前的 Full 影片。
    還沒有 AI 逐字稿的先補（2026-12-25 決定）：畫面分析的時間軸對這些會議最有用，有 AI 逐字稿的會議發言時間已經能對齊；
    同一組裡新的先"""
    if os.path.exists(QUEUE) and time.time() - os.path.getmtime(QUEUE) < 86400:
        q = json.load(open(QUEUE, encoding='utf-8'))
        if q.get('until') == until and q.get('order') == QUEUE_ORDER:
            return q['ids']
    today = time.strftime('%F')
    rows = []
    for f in glob.glob(os.path.join(HERE, 'ivod-data', 'full-*.json')):
        try:
            d = json.load(open(f, encoding='utf-8'))
        except ValueError:
            continue
        if d.get('type') == 'Full' and until <= (d.get('date') or '') < today:
            rows.append((d['date'], int(d['id'])))
    rows = [(not has_ai_transcript(i), d, i) for d, i in rows]
    ids = [str(i) for _, _, i in sorted(rows, reverse=True)]
    with open(QUEUE + '.tmp', 'w', encoding='utf-8') as fh:
        json.dump({'until': until, 'order': QUEUE_ORDER, 'built': time.strftime('%F %T'), 'ids': ids}, fh)
    os.rename(QUEUE + '.tmp', QUEUE)
    return ids


def state(**kw):
    st = json.load(open(STATE)) if os.path.exists(STATE) else {'errors': 0, 'backoff_until': 0}
    if kw:
        st.update(kw)
        with open(STATE + '.tmp', 'w') as fh:
            json.dump(st, fh)
        os.rename(STATE + '.tmp', STATE)
    return st


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('ids', nargs='*')
    ap.add_argument('--date')
    ap.add_argument('--max-gb', type=float, default=8)
    ap.add_argument('--continue', dest='cont', action='store_true', help='長期回補（cron 用）')
    ap.add_argument('--until', default='2020-01-01')
    ap.add_argument('--max-minutes', type=float, default=50)
    a = ap.parse_args()
    if a.cont:
        return run_continue(a)
    ids = list(a.ids)
    if a.date:
        for f in glob.glob(os.path.join(HERE, 'ivod-data', 'full-*.json')):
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
        if slowdown:
            slowdown.wait()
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


def run_continue(a):
    st = state()
    if time.time() < st['backoff_until']:
        return 0
    start = time.time()
    done = 0
    deadline = start + a.max_minutes * 60
    # 暫存裡已下載、還沒抽 wav 的先抽（新的先，畫面分析也是新的先做完刪掉）
    for f in sorted(cached_mp4s(), key=lambda f: -int(os.path.basename(f)[:-4])):
        if time.time() > deadline:
            break
        extract_wav(os.path.basename(f)[:-4], deadline)
    ok, b = backlog(st)
    st = b['st']
    if b['stall'] and st.get('stall_alerted') != time.strftime('%F'):
        st = state(stall_alerted=time.strftime('%F'))
        print(b['stall'], file=sys.stderr, flush=True)
        return 1                       # 結束碼 1 → cron 錯誤 → post-error-to-slack.php 送 Slack，一天一次
    if not ok:
        print(f'歷史 ASR 待消化 {b["n"]} 支（wav {b["wavs"]}、等抽 wav 的 mp4 {b["mp4s"]}），'
              f'降到 {BACKLOG_RESUME} 支以下再下載', file=sys.stderr, flush=True)
        return 0
    # 同時下載 DOWNLOAD_WORKERS 支（2026-12-29 Ronny：IVOD 影片是中華電信的服務、立法院每年付固定費用，抓兇一點不影響立法院）。
    # 每支影片開始前照樣檢查時間、暫存空間、降速、系統碟；一支做完才補下一支，抽 wav 在主執行緒做
    from concurrent.futures import ThreadPoolExecutor, FIRST_COMPLETED, wait as fwait
    todo = iter(queue(a.until))
    running = {}
    stop = None              # 不再開新的下載的原因（手上的照樣做完）

    def next_vid():
        nonlocal stop, st
        for vid in todo:
            if vid in running.values():
                continue
            if os.path.exists(os.path.join(FDIR, vid, 'result.json')) or os.path.exists(os.path.join(VDIR, f'{vid}.mp4')):
                continue
            fail = os.path.join(FDIR, f'{vid}.fail')
            if os.path.exists(fail) and int(open(fail).read() or 0) >= 3:
                continue
            # 檢查點（每支影片下載前）：時間、暫存空間、全站降速、系統碟
            if time.time() - start > a.max_minutes * 60 or cache_gb() > a.max_gb:
                stop = 'limit'
                return None
            if os.path.exists(PAUSE_FILE):
                print(f'{PAUSE_FILE} 存在（暫停磁碟重 IO 的批次），這一輪不下載', file=sys.stderr)
                stop = 'pause'
                return None
            if slowdown and slowdown.active():
                # 每天被降速擋下幾輪（一輪約 5 分鐘），週報給 infra 判斷門檻是否太嚴
                skips = st.get('slowdown_skips', {})
                day = time.strftime('%F')
                skips[day] = skips.get(day, 0) + 1
                st = state(slowdown_skips=dict(sorted(skips.items())[-30:]))
                print('[slowdown] 全站降速中，這一輪不下載', file=sys.stderr)
                stop = 'slowdown'
                return None
            if shutil.disk_usage(VDIR).free < MIN_FREE:
                print(f'系統碟剩不到 {MIN_FREE / 1e9:.0f}GB，停止', file=sys.stderr)
                stop = 'disk'
                return None
            return vid
        stop = 'done'
        return None

    os.makedirs(VDIR, exist_ok=True)
    ret = 0
    with ThreadPoolExecutor(DOWNLOAD_WORKERS) as ex:
        while True:
            # 有直播、或白天 09:00～18:00 只同時 1 支（infra 2026-12-30）
            while stop is None and len(running) < (1 if live_now() or 9 <= time.localtime().tm_hour < 18 else DOWNLOAD_WORKERS):
                vid = next_vid()
                if not vid:
                    break
                running[ex.submit(lambda v: (time.time(), download(v)), vid)] = vid
            if not running:
                break
            finished, _ = fwait(running, return_when=FIRST_COMPLETED)
            for fut in finished:
                vid = running.pop(fut)
                fail = os.path.join(FDIR, f'{vid}.fail')
                try:
                    t0, n = fut.result()
                except VideoError as e:
                    k = 3 if e.gone else (int(open(fail).read() or 0) if os.path.exists(fail) else 0) + 1
                    os.makedirs(FDIR, exist_ok=True)
                    with open(fail, 'w') as fh:
                        fh.write(str(k))
                    print(f'{vid}: {e}，記失敗 {k} 次{"（不再嘗試）" if k >= 3 else ""}，換下一支', file=sys.stderr, flush=True)
                    continue
                except Exception as e:
                    errors = st['errors'] + 1
                    wait_s = min(21600, 600 * 3 ** (errors - 1))
                    st = state(errors=errors, backoff_until=time.time() + wait_s)
                    print(f'{vid}: 下載失敗（第 {errors} 次連續失敗）{e}；{wait_s // 60} 分鐘後再試', file=sys.stderr, flush=True)
                    stop = 'error'       # 不開新的；另一支在下載的照樣做完
                    continue
                if st['errors']:
                    st = state(errors=0, backoff_until=0)
                size = os.path.getsize(os.path.join(VDIR, f'{vid}.mp4')) / 1e9
                print(f'{vid}: {n} 段、{size:.2f} GB、{(time.time() - t0) / 60:.1f} 分鐘', flush=True)
                done += 1
                extract_wav(vid, deadline + 600)
            if stop == 'disk':
                ret = 1
    return ret


if __name__ == '__main__':
    sys.exit(main())
