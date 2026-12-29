"""IVOD 影片畫面分析：每秒一張畫面（ffmpeg 直接解碼進記憶體，不落地），找出
  a. 畫面類型：左右分割、會議狀態看板、字卡、議場全景、投影片、其他（2026-12-27 起不再收集人臉，見 FaceCheck）
  b. 投影片：全螢幕、沒有人臉、文字多、連續兩秒不變；同一頁只留一張
  c. 表決畫面：黑底、四欄座位「編號＋姓名」依顏色（綠贊成、紅反對、黃棄權、白出席、灰未出席）；
     每次表決留兩頁最後畫面（倒數到 00:00 時），並讀出每格顏色
  d. 分段畫面：院會全螢幕字卡（休息、散會、完成立法程序後發言…）、議場牆上議程螢幕（法案、第幾條、三讀）、
     委員會「會議狀態」看板；內容變了才留
用法：python ivod_frames.py 影片.mp4 輸出目錄 [影片編號]
輸出：輸出目錄/{影片編號}/result.json 與圖片（slides/ votes/ cards/ wall/ status/）
畫面版面（1280x720、中央分隔線、表決畫面格位）是 2026 年的 IVOD；300K 影片會先放大到 1280x720 再判斷。
"""
import cv2, json, os, subprocess, sys, shutil, collections, tempfile
import numpy as np

cv2.setNumThreads(1)   # infra 2026-12-22：4090 CPU 不夠用，一支限約 1 核
HERE = os.path.dirname(os.path.abspath(__file__))
MODELS = os.environ.get('IVOD_FRAME_MODELS', os.path.join(HERE, 'models'))
W, H = 1280, 720


DECODE_LOG = []          # 解碼方式，寫進 result.json：[{'from': 秒, 'decoder': 'nvdec'|'cpu', 'error': ...}]


def keyframe_every_second(path):
    """影片是不是每秒一個關鍵影格（IVOD 目前都是：0.03、1.03、2.04…）：看前 2 分鐘的關鍵影格間隔，都不超過 1.1 秒才算"""
    try:
        out = subprocess.run(['ffprobe', '-v', 'error', '-select_streams', 'v', '-read_intervals', '%+120',
                              '-show_entries', 'packet=pts_time,flags', '-of', 'csv=p=0', path],
                             capture_output=True, text=True, timeout=120).stdout
    except subprocess.TimeoutExpired:
        return False
    ts = [float(t) for t, f, *_ in (l.split(',') for l in out.splitlines() if l.count(',') >= 1) if 'K' in f and t]
    return len(ts) >= 60 and max(b - a for a, b in zip(ts, ts[1:])) <= 1.1


KEY_ONLY = {}            # 影片 → 是否只解關鍵影格


def _ffmpeg(path, start, gpu):
    cmd = ['nice', '-n', '19', 'ffmpeg', '-nostdin', '-loglevel', 'error', '-threads', '1']
    if path not in KEY_ONLY:
        KEY_ONLY[path] = keyframe_every_second(path)
    if KEY_ONLY[path]:
        # 每秒一個關鍵影格時只解關鍵影格（2026-12-29）：本來每秒解 30 張再由 fps 丟掉 29 張，解碼佔掉大部分時間；
        # 只解關鍵影格解碼快約 10 倍、NVDEC 用量約 1/10，取到的畫面跟逐秒取的平均像素差 0.4，分析結果幾乎相同
        cmd += ['-skip_frame', 'nokey']
    if gpu:
        # NVDEC 解碼（Ronny 2026-12-24 同意上線、infra 2026-12-23 核准；ivod 同時 1 支，每支顯示卡記憶體 ≤ 450MB）：畫面下載回主記憶體，
        # 先 fps 丟掉不要的畫面再縮放，CPU 只處理每秒一張。h264_cuvid 在這台跑不起來，用 -hwaccel cuda
        cmd += ['-hwaccel', 'cuda', '-hwaccel_device', '0']
    if start:
        cmd += ['-ss', str(start)]
    cmd += ['-i', path, '-vf', f'fps=1,scale={W}:{H}', '-f', 'rawvideo', '-pix_fmt', 'bgr24', '-']
    err = tempfile.TemporaryFile()
    return subprocess.Popen(cmd, stdout=subprocess.PIPE, stderr=err), err


def _past(hhmm):
    """現在是否已過今天的 HH:MM"""
    import time
    return bool(hhmm) and time.strftime('%H:%M') >= hhmm


def _load_wait():
    """IVOD_FRAMES_LOAD_WAIT=1（手動跑用）：load1 > 25 或全站降速旗標亮著就停在這裡（不讀畫面，ffmpeg 跟著停），
    降到 20 以下、旗標解除再繼續"""
    import time
    def busy(th):
        return os.getloadavg()[0] > th or os.path.exists('/srv/config/slowdown')
    if not busy(25):
        return
    print(f'{time.strftime("%T")} load {os.getloadavg()[0]:.1f} 或降速中，暫停', file=sys.stderr, flush=True)
    while busy(20):
        time.sleep(30)
    print(f'{time.strftime("%T")} 繼續', file=sys.stderr, flush=True)


def frames(path):
    """每秒一張 BGR 畫面（sec, img）。先用 GPU 解碼；GPU 出錯（啟動失敗、記憶體不足、解碼錯誤）就從出錯那一秒起
    改用 CPU 接著解，不讓整支失敗。IVOD_FRAMES_DECODER=cpu 強制用 CPU。
    IVOD_FRAMES_NVDEC_UNTIL=HH:MM：到這個時間就從當下那一秒起改用 CPU（例：平日 09:00 起 GPU 讓給 ivod 正式處理）"""
    gpu = os.environ.get('IVOD_FRAMES_DECODER', 'nvdec') == 'nvdec'
    until = os.environ.get('IVOD_FRAMES_NVDEC_UNTIL')
    load_wait = os.environ.get('IVOD_FRAMES_LOAD_WAIT') == '1'
    if gpu and _past(until):
        gpu = False
    n = W * H * 3
    sec = 0
    DECODE_LOG.clear()
    while True:
        DECODE_LOG.append({'from': sec, 'decoder': 'nvdec' if gpu else 'cpu'})
        p, err = _ffmpeg(path, sec, gpu)
        switch = False
        try:
            while True:
                if sec % 60 == 0:
                    if gpu and _past(until):
                        switch = True
                        break
                    if load_wait:
                        _load_wait()
                buf = p.stdout.read(n)
                if len(buf) < n:
                    break
                yield sec, np.frombuffer(buf, np.uint8).reshape(H, W, 3)
                sec += 1
        finally:
            if switch:
                p.kill()
            p.stdout.close()
            p.wait()
        if switch:
            err.close()
            print(f'已到 {until}，第 {sec} 秒起改用 CPU 解碼', file=sys.stderr, flush=True)
            gpu = False
            continue
        err.seek(0)
        msg = err.read().decode('utf-8', 'replace').strip()
        err.close()
        if gpu and (p.returncode != 0 or msg):
            DECODE_LOG[-1]['error'] = msg[-300:] or f'ffmpeg exit {p.returncode}'
            print(f'NVDEC 失敗，第 {sec} 秒起改用 CPU 解碼：{DECODE_LOG[-1]["error"][:200]}', file=sys.stderr, flush=True)
            gpu = False
            continue
        if p.returncode != 0 or msg:
            print(f'ffmpeg 解碼訊息（exit {p.returncode}）：{msg[-300:]}', file=sys.stderr, flush=True)
        return


def small_hash(img, size=(64, 36)):
    return cv2.resize(cv2.cvtColor(img, cv2.COLOR_BGR2GRAY), size, interpolation=cv2.INTER_AREA).astype(np.int16)


def text_mask(img):
    g = cv2.resize(cv2.cvtColor(img, cv2.COLOR_BGR2GRAY), (160, 95), interpolation=cv2.INTER_AREA)
    return g > max(120, int(np.percentile(g, 97)) - 20)


def mask_diff(a, b):
    u = int((a | b).sum())
    return 1.0 if u == 0 else int((a ^ b).sum()) / u


def diff(a, b):
    return float(np.abs(a - b).mean())


# ── 畫面種類 ──

def stats(img):
    hsv = cv2.cvtColor(cv2.resize(img, (160, 90), interpolation=cv2.INTER_AREA), cv2.COLOR_BGR2HSV)
    h, s, v = hsv[..., 0], hsv[..., 1], hsv[..., 2]
    return {
        'red': float((((h < 8) | (h > 170)) & (s > 120) & (v > 80)).mean()),        # 議場紅地毯
        'black': float((v < 40).mean()),
        'gray': float(((v >= 25) & (v < 55) & (s < 30)).mean()),                    # 字卡的深灰底
        'blue': float(((h > 100) & (h < 130) & (s > 120) & (v > 60)).mean()),       # 會議狀態看板的藍底
        'green': float(((h > 40) & (h < 90) & (s > 100) & (v > 100)).mean()),
        'redtxt': float((((h < 8) | (h > 165)) & (s > 100) & (v > 100)).mean()),
    }


def divider(img):
    """左右分割畫面的中央分隔線：x 625～655 之間有一條上下顏色一致、跟兩旁不同的直線"""
    band = img[:int(H * 0.85), 625:655].astype(np.int16)
    col_std = band.std(axis=0).mean(axis=1)
    best = int(np.argmin(col_std))
    if col_std[best] > 12:
        return None
    col = band[:, best].mean(axis=0)
    l = band[:, max(0, best - 6)].mean(axis=0)
    r = band[:, min(band.shape[1] - 1, best + 6)].mean(axis=0)
    if np.abs(col - l).sum() < 40 and np.abs(col - r).sum() < 40:
        return None
    return 625 + best


def edge_density(img):
    g = cv2.resize(cv2.cvtColor(img, cv2.COLOR_BGR2GRAY), (320, 180), interpolation=cv2.INTER_AREA)
    return float(cv2.Canny(g, 80, 160).mean() / 255)


# ── 表決畫面 ──
VOTE_COLS = [60, 380, 700, 1020]


def vote_grid(img):
    """每格顏色；第一頁 16 列（001～064）、第二頁 15 列（065～121），列距 35.6"""
    out = []
    for r in range(16):
        y = int(165 + 35.6 * r)
        for x in VOTE_COLS:
            cell = img[y - 14:y + 14, x:x + 160]
            hsv = cv2.cvtColor(cell, cv2.COLOR_BGR2HSV)
            fg = hsv[..., 2] > 70
            if fg.sum() < 30:
                out.append(None)
                continue
            # 先看有顏色的像素（064 那格跟右下角白色時間字幕重疊，白字不能拿來判斷）
            col = fg & (hsv[..., 1] > 90)
            if col.sum() >= 25:
                h = float(np.median(hsv[..., 0][col]))
            else:
                out.append('白' if float(np.median(hsv[..., 2][fg])) > 170 else '灰')
                continue
            if 35 <= h <= 90:
                out.append('綠')
            elif h < 12 or h > 165:
                out.append('紅')
            elif 15 <= h < 35:
                out.append('黃')
            else:
                out.append('?')
    return out


def page_one(img):
    cell = cv2.cvtColor(img[699 - 14:699 + 14, 60:220], cv2.COLOR_BGR2HSV)
    return int((cell[..., 2] > 70).sum()) >= 30


def is_vote(st):
    return st['black'] > 0.75 and (st['green'] > 0.002 or st['redtxt'] > 0.002)


# ── 有沒有人臉（只用來分辨投影片／字卡和單人鏡頭）──

class FaceCheck:
    """2026-12-27 起不再收集人臉（分群、頭像）：原本為了收官員長相，卻是處理瓶頸，收到的多半是已有聲紋和官網照片的委員；
    之後要官員長相改用 pyannote 時間軸找官員說話的秒數，只抓那幾段 TS 取畫面（Ronny 決定）。
    剩下的用途是投影片、字卡的判斷要排除單人鏡頭（邊緣多、灰底，不排除會被當成投影片）：
    只在畫面像投影片／字卡時才偵測，用 640x360（2026-12-27 實測 5 段 10 分鐘片段，判斷結果跟原本全解析度完全一樣；
    320x180 認不出委員會遠景鏡頭的小臉，遠景會被當成投影片）"""
    SIZE = (640, 360)

    def __init__(self):
        self.det = cv2.FaceDetectorYN.create(os.path.join(MODELS, 'face_detection_yunet_2023mar.onnx'), '', self.SIZE, 0.7, 0.3, 50)

    def has_face(self, img):
        _, fs = self.det.detect(cv2.resize(img, self.SIZE, interpolation=cv2.INTER_AREA))
        return fs is not None and len(fs) > 0


def analyze(path, out_root, vid):
    od = os.path.join(out_root, str(vid))
    shutil.rmtree(od, ignore_errors=True)
    for d in ('slides', 'votes', 'cards', 'wall', 'status'):
        os.makedirs(os.path.join(od, d), exist_ok=True)
    F = FaceCheck()
    kinds = collections.Counter()
    slides, cards, walls, boards, votes = [], [], [], [], []
    vote_cur = None
    prev = None          # 上一秒的 (sec, img, hash, kind)
    prev_wall = None

    def keep(lst, sub, sec, img, hsh, extra=None, thr=8, last_only=False):
        """同一張（跟已留的都比，或只跟上一張比）就延長時間，不然存新圖"""
        cands = lst[-1:] if last_only else lst
        same = next((x for x in cands if diff(hsh, x['_h']) < thr), None)
        if same:
            same['to'] = max(same['to'], sec)
            return same
        x = {'from': sec, 'to': sec, 'file': f'{sub}/{sec:05d}.jpg', '_h': hsh, **(extra or {})}
        cv2.imwrite(os.path.join(od, x['file']), img, [cv2.IMWRITE_JPEG_QUALITY, 88])
        lst.append(x)
        return x

    def close_vote():
        nonlocal vote_cur
        if not vote_cur:
            return
        # 兩頁各留最後一張（倒數到 00:00 時就是結果）
        pages = []
        for k, pg in enumerate(vote_cur['stable']):
            if pg is None:
                continue
            sec, img, _ = pg
            g = vote_grid(img)
            if k == 1:
                g = g[:60]              # 第二頁沒有第 16 列（那裡是右下角的時間字幕）
            fn = f'votes/{vote_cur["from"]:05d}-p{k + 1}.jpg'
            cv2.imwrite(os.path.join(od, fn), img, [cv2.IMWRITE_JPEG_QUALITY, 92])
            pages.append({'file': fn, 'sec': sec, 'grid': ''.join(x or '.' for x in g),
                          'count': dict(collections.Counter(x for x in g if x))})
        tot = collections.Counter()
        for p in pages:
            tot.update({k: v for k, v in p['count'].items() if k in '綠紅黃'})
        votes.append({'from': vote_cur['from'], 'to': vote_cur['to'], 'pages': pages,
                      '贊成': tot['綠'], '反對': tot['紅'], '棄權': tot['黃']})
        vote_cur = None

    for sec, img in frames(path):
        st = stats(img)
        hsh = small_hash(img)
        if is_vote(st):
            kinds['表決'] += 1
            if not vote_cur or sec - vote_cur['to'] > 5:
                close_vote()
                vote_cur = {'from': sec, 'to': sec, 'pages': [None, None], 'stable': [None, None]}
            vote_cur['to'] = sec
            # 哪一頁：第一頁 001～064 有第 16 列（左下角 061），第二頁 065～121 只有 15 列；兩頁各留最後看到的那一張
            page = 0 if page_one(img) else 1
            g = ''.join(x or '.' for x in vote_grid(img))
            hist = vote_cur['pages'][page] or []
            # 兩頁輪播、換頁時有淡入淡出：只收「跟這一頁上一張的顏色完全一樣」的穩定畫面，留最後一張
            if hist and hist[-1][2] == g:
                vote_cur['stable'][page] = (sec, img.copy(), g)
            hist.append((sec, None, g))
            vote_cur['pages'][page] = hist[-3:]
            prev = (sec, img, hsh, 'vote')
            continue
        close_vote() if vote_cur and sec - vote_cur['to'] > 5 else None
        div = divider(img)
        if div:
            kinds['左右分割'] += 1
            kind = 'split'
        elif st['blue'] > 0.35:
            kinds['會議狀態'] += 1
            keep(boards, 'status', sec, img, hsh, thr=6, last_only=True)
            kind = 'status'
        elif st['gray'] > 0.6 and not F.has_face(img):
            kinds['字卡'] += 1
            keep(cards, 'cards', sec, img, hsh, thr=4, last_only=True)
            kind = 'card'
        elif st['red'] > 0.15:
            kinds['議場全景'] += 1
            # 牆上右側議程螢幕
            wall = img[40:230, 880:1200]
            # 比對亮字的位置（文字只佔螢幕一小塊，整張平均差看不出換了哪一案）：兩張亮字重疊比例
            # 跟上一秒一樣（穩定、不是淡入淡出）才收；跟最近 3 張都不同才存新圖
            wh = text_mask(wall)
            if prev_wall is not None and prev_wall[0] == sec - 1 and mask_diff(wh, prev_wall[1]) < 0.25:
                same = next((x for x in walls[-3:] if mask_diff(wh, x['_h']) < 0.2), None)
                if same:
                    same['to'] = sec
                else:
                    x = {'from': sec, 'to': sec, 'file': f'wall/{sec:05d}.jpg', '_h': wh}
                    cv2.imwrite(os.path.join(od, x['file']), wall, [cv2.IMWRITE_JPEG_QUALITY, 92])
                    walls.append(x)
            prev_wall = (sec, wh)
            kind = 'wide'
        elif edge_density(img) > 0.03 and not F.has_face(img):
            kinds['投影片'] += 1
            kind = 'slide'
            # 淡入淡出的過場不收：要跟上一秒幾乎一樣才算
            if prev and prev[3] == 'slide' and diff(hsh, prev[2]) < 4:
                keep(slides, 'slides', sec, img, hsh, extra={'secs': 0}, thr=8)['secs'] += 1
        else:
            kinds['其他'] += 1
            kind = 'other'
        prev = (sec, img, hsh, kind)
    close_vote()

    clean = lambda lst: [{k: v for k, v in x.items() if k != '_h'} for x in lst]
    result = {'id': vid, 'seconds': sum(kinds.values()), 'kinds': dict(kinds), 'decode': DECODE_LOG, 'key_only': KEY_ONLY.get(path, False),
              'slides': clean(slides), 'votes': votes, 'cards': clean(cards), 'wall': clean(walls), 'status': clean(boards)}
    with open(os.path.join(od, 'result.json'), 'w', encoding='utf-8') as f:
        json.dump(result, f, ensure_ascii=False)
    return result


if __name__ == '__main__':
    path, out_root = sys.argv[1], sys.argv[2]
    vid = sys.argv[3] if len(sys.argv) > 3 else os.path.basename(path).split('.')[0]
    r = analyze(path, out_root, vid)
    print(vid, r['seconds'], '秒', r['kinds'], '｜投影片', len(r['slides']), '表決', len(r['votes']),
          '字卡', len(r['cards']), '牆上螢幕', len(r['wall']), '會議狀態', len(r['status']))
    for v in r['votes']:
        print('  表決', v['from'], '贊成', v['贊成'], '反對', v['反對'], '棄權', v['棄權'])
