"""IVOD 影片畫面分析：每秒一張畫面（ffmpeg 直接解碼進記憶體，不落地），找出
  a. 人臉：只收質詢的左右分割畫面（官員一定會被質詢；單人鏡頭多半是委員，已有官網照片），公聽會另外收單人鏡頭（外部專家）；
     同一支影片依長相分群（YuNet 偵測、SFace 特徵），每群留最清楚的 3 張整顆頭與出現時間
  b. 投影片：全螢幕、沒有人臉、文字多、連續兩秒不變；同一頁只留一張
  c. 表決畫面：黑底、四欄座位「編號＋姓名」依顏色（綠贊成、紅反對、黃棄權、白出席、灰未出席）；
     每次表決留兩頁最後畫面（倒數到 00:00 時），並讀出每格顏色
  d. 分段畫面：院會全螢幕字卡（休息、散會、完成立法程序後發言…）、議場牆上議程螢幕（法案、第幾條、三讀）、
     委員會「會議狀態」看板；內容變了才留
用法：python ivod_frames.py 影片.mp4 輸出目錄 [影片編號]
輸出：輸出目錄/{影片編號}/result.json 與圖片（faces/ slides/ votes/ cards/ wall/ status/）
畫面版面（1280x720、中央分隔線、表決畫面格位）是 2026 年的 IVOD；300K 影片會先放大到 1280x720 再判斷。
"""
import cv2, json, os, subprocess, sys, shutil, collections, tempfile
import numpy as np

cv2.setNumThreads(1)   # infra 2026-12-22：4090 CPU 不夠用，一支限約 1 核
HERE = os.path.dirname(os.path.abspath(__file__))
MODELS = os.environ.get('IVOD_FRAME_MODELS', os.path.join(HERE, 'models'))
W, H = 1280, 720


DECODE_LOG = []          # 解碼方式，寫進 result.json：[{'from': 秒, 'decoder': 'nvdec'|'cpu', 'error': ...}]


def _ffmpeg(path, start, gpu):
    cmd = ['nice', '-n', '19', 'ffmpeg', '-nostdin', '-loglevel', 'error', '-threads', '1']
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


# ── 人臉 ──

class Faces:
    def __init__(self):
        # 偵測用一半解析度（640x360），座標乘 2 回到 1280x720。2026-12-27 實測：偵測每張 68ms → 16ms，
        # 質詢左右分割畫面是近景，10 分鐘片段的分群、出現秒數完全一樣（遠景小臉會漏，目前不收遠景）
        self.det = cv2.FaceDetectorYN.create(os.path.join(MODELS, 'face_detection_yunet_2023mar.onnx'), '', (W // 2, H // 2), 0.7, 0.3, 50)
        self.rec = cv2.FaceRecognizerSF.create(os.path.join(MODELS, 'face_recognition_sface_2021dec.onnx'), '')
        self.clusters = []
        self.last = {}   # 每一邊上一秒的臉（沿用特徵用）
        self.eyes = None
        if os.path.exists(os.path.join(MODELS, 'face_landmarker.task')):
            try:
                import mediapipe as mp
                from mediapipe.tasks.python import vision, BaseOptions
                self.mp = mp
                self.eyes = vision.FaceLandmarker.create_from_options(vision.FaceLandmarkerOptions(
                    base_options=BaseOptions(model_asset_path=os.path.join(MODELS, 'face_landmarker.task')),
                    output_face_blendshapes=True, num_faces=1))
            except ImportError:
                pass

    def eye_open(self, crop):
        """眼睛張開且沒往下看的程度 0～1（MediaPipe 的 eyeBlink、eyeLookDown）；沒裝 MediaPipe 回 None"""
        if self.eyes is None:
            return None
        r = self.eyes.detect(self.mp.Image(image_format=self.mp.ImageFormat.SRGB, data=cv2.cvtColor(crop, cv2.COLOR_BGR2RGB)))
        if not r.face_blendshapes:
            return 0.0
        b = {c.category_name: c.score for c in r.face_blendshapes[0]}
        blink = (b['eyeBlinkLeft'] + b['eyeBlinkRight']) / 2
        down = (b['eyeLookDownLeft'] + b['eyeLookDownRight']) / 2
        return (1 - blink) * (1 - down)

    def detect(self, img):
        _, fs = self.det.detect(cv2.resize(img, (W // 2, H // 2), interpolation=cv2.INTER_AREA))
        if fs is None:
            return []
        fs[:, :14] *= 2
        return fs.tolist()

    @staticmethod
    def frontal(f):
        ex1, ex2, nx = f[4], f[6], f[8]
        w = abs(ex2 - ex1) or 1
        return max(0.0, 1 - abs(nx - (ex1 + ex2) / 2) / w * 2)

    @staticmethod
    def head_box(f, lo, hi):
        x, y, w, h = f[:4]
        cx = x + w / 2
        return int(max(lo, cx - w * 1.15)), int(max(0, y - h * 0.6)), int(min(hi, cx + w * 1.15)), int(min(H, y + h * 1.35))

    def add(self, sec, img, faces, div):
        """左右分割畫面每邊取最大的臉；沒有分隔線時取整張最大的臉（單人鏡頭）"""
        sides = [(div, W), (0, div)] if div else [(0, W)]
        for lo, hi in sides:
            fs = [f for f in faces if lo <= f[0] + f[2] / 2 < hi]
            if not fs:
                continue
            f = max(fs, key=lambda f: f[2] * f[3])
            if f[2] < 60:
                continue
            crop = self.rec.alignCrop(img, np.array(f[:15], dtype=np.float32))
            # 同一邊、上一秒同位置（IoU ≥ 0.5）、臉部小圖幾乎沒變：沿用上一秒的特徵與群，不再跑 SFace（每張約 33ms），
            # 最多 10 秒強制重算一次。2026-12-27 實測 10 分鐘片段 SFace 926 次 → 344 次，分群與出現秒數不變
            key = 'right' if lo > 0 else ('left' if div else 'full')
            thumb = cv2.resize(cv2.cvtColor(crop, cv2.COLOR_BGR2GRAY), (24, 24), interpolation=cv2.INTER_AREA).astype(np.int16)
            last = self.last.get(key)
            reuse = bool(last and last['sec'] == sec - 1 and sec - last['rec_sec'] < 10 and iou(last['box'], f) >= 0.5
                         and float(np.abs(thumb - last['thumb']).mean()) < 12)
            if reuse:
                e = last['e']
            else:
                e = self.rec.feature(crop).flatten()
                e = e / np.linalg.norm(e)
            sharp = cv2.Laplacian(cv2.cvtColor(crop, cv2.COLOR_BGR2GRAY), cv2.CV_64F).var()
            score = f[14] * self.frontal(f) * min(1.0, f[2] / 120) * min(1.0, sharp / 150)
            best, bs = (last['cluster'], 1.0) if reuse else (None, 0.45)
            for c in ([] if reuse else self.clusters):
                s = float(e @ c['mean'])
                if s > bs:
                    best, bs = c, s
            if best is None:
                best = {'sum': np.zeros_like(e), 'mean': e, 'secs': [], 'pitch': [], 'pool': [], 'side': collections.Counter()}
                self.clusters.append(best)
            self.last[key] = {'sec': sec, 'box': f[:4], 'thumb': thumb, 'e': e, 'cluster': best,
                              'rec_sec': last['rec_sec'] if reuse else sec}
            best['sum'] += e
            best['mean'] = best['sum'] / np.linalg.norm(best['sum'])
            best['secs'].append(sec)
            best['side']['right' if lo > 0 else ('left' if div else 'full')] += 1
            # 抬頭程度：鼻尖在眼睛到嘴巴之間的位置（低頭時鼻尖往嘴巴靠，比值變大）
            pitch = float((f[9] - (f[5] + f[7]) / 2) / max(1.0, (f[11] + f[13]) / 2 - (f[5] + f[7]) / 2))
            best['pitch'].append(pitch)
            score *= max(0.0, 1 - max(0.0, pitch - 0.5) * 4)   # 低頭扣分：比值 0.5 以下不扣，0.75 以上為 0
            # 候選池：留分數最高的 POOL 張（含特徵），最後再依抬頭與典型程度挑
            if len(best['pool']) < self.POOL or score > best['pool'][-1][0]:
                x0, y0, x1, y1 = self.head_box(f, lo, hi)
                best['pool'].append((score, sec, img[y0:y1, x0:x1].copy(), e, pitch))
                best['pool'].sort(key=lambda t: -t[0])
                del best['pool'][self.POOL:]

    POOL = 40

    def pick(self, c, n=3, gap=30):
        """挑頭像：候選池（已依正臉、清晰、沒低頭排過）裡，先排除跟整群平均不像的（側臉、認錯人），
        再依「分數 × 眼睛張開且沒往下看」排序（沒裝 MediaPipe 時改用抬頭比值篩），彼此至少隔 gap 秒"""
        cand = [t for t in c['pool'] if float(t[3] @ c['mean']) >= 0.5] or c['pool']
        eyes = [self.eye_open(t[2]) for t in cand]
        if eyes and eyes[0] is not None:
            order = sorted(zip(cand, eyes), key=lambda te: -te[0][0] * te[1])
            cand = [t for t, _ in order]
            val = {id(t): t[0] * e for t, e in order}
        else:
            lo, mid = np.percentile(c['pitch'], [10, 40])
            cand = [t for t in cand if lo <= t[4] <= mid] or cand
            cand.sort(key=lambda t: -float(t[3] @ c['mean']))
            val = {id(t): float(t[3] @ c['mean']) for t in cand}
        out = []
        for t in cand:
            if all(abs(t[1] - o[1]) >= gap for o in out):
                out.append(t)
            if len(out) >= n:
                break
        return [(val[id(t)], t[1], t[2]) for t in out]


def iou(a, b):
    """兩個 (x, y, w, h) 框的交集／聯集"""
    iw = max(0.0, min(a[0] + a[2], b[0] + b[2]) - max(a[0], b[0]))
    ih = max(0.0, min(a[1] + a[3], b[1] + b[3]) - max(a[1], b[1]))
    inter = iw * ih
    return inter / (a[2] * a[3] + b[2] * b[3] - inter + 1e-9)


def ranges(secs, gap=3):
    out = []
    for s in secs:
        if out and s - out[-1][1] <= gap:
            out[-1][1] = s
        else:
            out.append([s, s])
    return out


def analyze(path, out_root, vid, single_faces=False):
    od = os.path.join(out_root, str(vid))
    shutil.rmtree(od, ignore_errors=True)
    for d in ('faces', 'slides', 'votes', 'cards', 'wall', 'status'):
        os.makedirs(os.path.join(od, d), exist_ok=True)
    F = Faces()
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
        faces = F.detect(img)
        div = divider(img)
        if div:
            kinds['左右分割'] += 1
            F.add(sec, img, faces, div)
            kind = 'split'
        elif st['blue'] > 0.35:
            kinds['會議狀態'] += 1
            keep(boards, 'status', sec, img, hsh, thr=6, last_only=True)
            kind = 'status'
        elif st['gray'] > 0.6 and not faces:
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
        elif not faces and edge_density(img) > 0.03:
            kinds['投影片'] += 1
            kind = 'slide'
            # 淡入淡出的過場不收：要跟上一秒幾乎一樣才算
            if prev and prev[3] == 'slide' and diff(hsh, prev[2]) < 4:
                keep(slides, 'slides', sec, img, hsh, extra={'secs': 0}, thr=8)['secs'] += 1
        else:
            kinds['其他'] += 1
            # 單人鏡頭大多是委員（已有官網照片）或之後會在質詢的左右分割畫面再出現的官員，只有公聽會（外部專家）才收
            if faces and single_faces:
                F.add(sec, img, faces, None)
            kind = 'other'
        prev = (sec, img, hsh, kind)
    close_vote()

    heads = []
    for k, c in enumerate(sorted(F.clusters, key=lambda c: -len(c['secs']))):
        if len(c['secs']) < 5:
            continue
        files = []
        for j, (score, sec, crop) in enumerate(F.pick(c)):
            fn = f'faces/{k:03d}-{j}.jpg'
            cv2.imwrite(os.path.join(od, fn), crop, [cv2.IMWRITE_JPEG_QUALITY, 92])
            files.append({'file': fn, 'sec': sec, 'score': round(float(score), 3)})
        heads.append({'cluster': k, 'n': len(c['secs']), 'side': dict(c['side']), 'ranges': ranges(c['secs']),
                      'files': files, 'emb': [round(float(v), 5) for v in c['mean']]})
    clean = lambda lst: [{k: v for k, v in x.items() if k != '_h'} for x in lst]
    result = {'id': vid, 'seconds': sum(kinds.values()), 'kinds': dict(kinds), 'decode': DECODE_LOG, 'faces': heads,
              'slides': clean(slides), 'votes': votes, 'cards': clean(cards), 'wall': clean(walls), 'status': clean(boards)}
    with open(os.path.join(od, 'result.json'), 'w', encoding='utf-8') as f:
        json.dump(result, f, ensure_ascii=False)
    if F.eyes is not None:
        F.eyes.close()      # 不關的話 Python 結束時 MediaPipe 的解構會印一段例外到 stderr
        F.eyes = None
    return result


if __name__ == '__main__':
    path, out_root = sys.argv[1], sys.argv[2]
    vid = sys.argv[3] if len(sys.argv) > 3 else os.path.basename(path).split('.')[0]
    # 第 4 個參數 hearing：公聽會，單人鏡頭的臉也收
    r = analyze(path, out_root, vid, single_faces=len(sys.argv) > 4 and sys.argv[4] == 'hearing')
    print(vid, r['seconds'], '秒', r['kinds'], '｜人臉群', len(r['faces']), '投影片', len(r['slides']), '表決', len(r['votes']),
          '字卡', len(r['cards']), '牆上螢幕', len(r['wall']), '會議狀態', len(r['status']))
    for v in r['votes']:
        print('  表決', v['from'], '贊成', v['贊成'], '反對', v['反對'], '棄權', v['棄權'])
