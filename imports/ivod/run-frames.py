"""IVOD 畫面分析的排程入口：把 ivod-wav 保留下來的 Full 影片逐支跑 ivod_frames.py，跑完刪影片。

ivod-wav.php 在環境變數 IVOD_VIDEO_DIR（不公開的固定目錄，例 imports/ivod/video-cache；不要放 lydata/，那裡會直接公開；
也不要放 /tmp，開機和過期會被清掉）有設時，轉完 wav 會把 Full 影片另存成 {IVOD_VIDEO_DIR}/{id}.mp4；
這支程式接手：
  - 同時跑 --workers 支（預設 1；每支 ffmpeg -threads 1、OpenCV／numpy 單執行緒、整個 nice -n 19），由新到舊（每天的新影片優先於長期回補）。
    infra 2026-12-22：12 核 CPU 被吃滿、一天自動降速 10 次，原本 2 支（每支 python 約 1.5 核＋ffmpeg 約 1.4 核）改成 1 支
  - 結果寫到 IVOD_FRAMES_DIR（預設 imports/ivod/frames）/{id}/（result.json＋頭像、投影片、表決等小圖），成功就刪 mp4；
    中斷或失敗留下的半套結果會清掉，ivod-wav 寫到一半的 .tmp.mp4 超過 2 小時沒動也清掉
  - 會議名稱有「公聽會」的（ivod-data/{id}.json）單人鏡頭的臉也收（外部專家不會出現在質詢的左右分割畫面）
  - 分析成功就跑 publish-frames.py 發布給 lymeet 用的成品（目前是投影片的 slides.json＋縮圖，放 lydata/ivod-frames/{id}/），
    並在 faces/ 放空的 index.html 讓目錄列表看不到人臉檔名；
    發布失敗只印錯誤、不算分析失敗，下一輪看到已經分析過但還沒發布的會補
  - 全站降速旗標（/srv/config/slowdown，見 openfun-infra docs/slowdown-flag.md）亮著時，每支影片分析前停下來等；
    等到這一輪的時間用完還沒解除就結束，下一輪再看。同一支影片分析到一半不停
  - 失敗記在 frames/{id}.fail，同一支失敗 3 次就放棄並刪 mp4，免得影片一直堆著佔空間
  - 每輪最多 --max-minutes 分鐘（run.php 對 5min 的作業超過 1 小時會砍掉），剩下的下一輪接著跑；
    一支影片也有逾時：影片長度的 1/4＋10 分鐘（實測分析約影片長度的 0.11 倍，留 2 倍餘裕），
    但不超過這一輪剩下的時間＋5 分鐘（免得 run.php 一小時砍掉時留下沒人收的分析程序）。
    原本固定最多 45 分鐘，2026-12-24 9 小時 40 分的 17932 要約 64 分鐘，連續 3 次逾時被放棄
  - 估計一輪跑不完的超長影片（約 6.5 小時以上）排程不跑、不算失敗、影片留著，
    另外手動跑：IVOD_VIDEO_DIR=... python run-frames.py --max-minutes 150 {id}
沒設 IVOD_VIDEO_DIR 或沒有影片時安靜結束。

用法：IVOD_VIDEO_DIR=... python run-frames.py [--max-minutes 50] [--dry] [id ...]
python 要用裝了 opencv、numpy（可選 mediapipe）的環境，ivod_frames.py 用同一個 python 跑。
"""
import argparse, glob, json, os, shutil, signal, subprocess, sys, tempfile, time

# infra 要求暫停磁碟重 IO 的批次時放這個檔：每支影片開始前看到就結束這一輪，手上那支做完
PAUSE_FILE = '/tmp/lycron-heavy-io.pause'
sys.path.insert(0, '/srv/config/slowdown-lib')
try:
    import slowdown
except ImportError:          # 不在 4090 上（沒有降速旗標）就不等
    slowdown = None

HERE = os.path.dirname(os.path.abspath(__file__))
MAX_FAIL = 3


def publish(vid):
    """發布成品（publish-frames.py）；失敗不影響分析結果，下一輪再補"""
    r = subprocess.run(['nice', '-n', '19', sys.executable, os.path.join(HERE, 'publish-frames.py'), vid], capture_output=True, text=True)
    if r.returncode == 0:
        print('  ' + r.stdout.strip())
    else:
        print(f'  {vid} 發布失敗：' + r.stderr.strip()[-300:], file=sys.stderr)


def meeting_name(vid):
    try:
        return json.load(open(os.path.join(HERE, 'ivod-data', f'{vid}.json'), encoding='utf-8')).get('會議名稱') or ''
    except (OSError, ValueError):
        return ''


def duration(path):
    try:
        out = subprocess.run(['ffprobe', '-v', 'error', '-show_entries', 'format=duration', '-of', 'csv=p=0', path],
                             capture_output=True, text=True, timeout=60).stdout
        return float(out.strip())
    except (ValueError, subprocess.SubprocessError):
        return 0.0


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument('ids', nargs='*', help='只跑這幾支（手動跑超長影片用；不給就是 IVOD_VIDEO_DIR 裡全部）')
    ap.add_argument('--max-minutes', type=float, default=50)
    ap.add_argument('--dry', action='store_true')
    ap.add_argument('--workers', type=int, default=1, help='同時分析幾支（infra 2026-12-22 改回 1 支）')
    a = ap.parse_args()
    vdir = os.environ.get('IVOD_VIDEO_DIR')
    if not vdir or not os.path.isdir(vdir):
        return
    out_root = os.environ.get('IVOD_FRAMES_DIR') or os.path.join(HERE, 'frames')
    os.makedirs(out_root, exist_ok=True)
    # 分析過但還沒發布的（上次發布失敗、或接上發布之前分析的）補發布
    lydata = os.environ.get('LYDATA_DIR') or '/srv/data-20t-1/seagate-4t/lydata'
    for rj in sorted(glob.glob(os.path.join(out_root, '*', 'result.json'))):
        vid = os.path.basename(os.path.dirname(rj))
        faces = os.path.join(out_root, vid, 'faces')
        if (not os.path.exists(os.path.join(lydata, 'ivod-frames', vid, 'slides.json'))
                or (os.path.isdir(faces) and not os.path.exists(os.path.join(faces, 'index.html')))) and not a.dry:
            print(f'{vid}: 補發布')
            publish(vid)
    # .tmp.mp4 是 ivod-wav 還在寫的檔；超過 2 小時沒動就是中斷留下的殘檔
    for p in glob.glob(os.path.join(vdir, '*.tmp.mp4')):
        if time.time() - os.path.getmtime(p) > 7200:
            print(f'清掉殘檔 {os.path.basename(p)}')
            if not a.dry:
                os.remove(p)
    # 由新到舊（IVOD 編號大的先）：每天的新影片排在長期回補的舊影片前面
    videos = sorted((p for p in glob.glob(os.path.join(vdir, '*.mp4')) if not p.endswith('.tmp.mp4')),
                    key=lambda p: int(os.path.basename(p)[:-4]) if os.path.basename(p)[:-4].isdigit() else 0, reverse=True)
    start = time.time()
    todo = []
    for path in videos:
        vid = os.path.basename(path)[:-4]
        if a.ids and vid not in a.ids:
            continue
        if os.path.exists(os.path.join(out_root, vid, 'result.json')):
            print(f'{vid}: 已經分析過，刪影片')
            if not a.dry:
                os.remove(path)
            continue
        todo.append(path)
    running = {}            # vid → 執行中的分析
    stop = False            # 這一輪不再開新的（時間不夠或降速到時間用完）
    waiting_slow = False
    while True:
        # 收掉做完或逾時的
        for vid, r in list(running.items()):
            if r['pr'].poll() is None and time.time() < r['deadline']:
                continue
            del running[vid]
            finish(r, out_root)
        # 補滿到 --workers 支：每支開始前檢查時間和全站降速
        while not stop and todo and len(running) < a.workers:
            path = todo[0]
            vid = os.path.basename(path)[:-4]
            secs = duration(path)
            # 估計：分析約影片長度的 0.12 倍（2026-12-24 實測 0.09～0.12）；這一輪剩的時間不夠就留給下一輪（這一輪的第一支一定跑）
            need = secs * 0.12 + 60
            if need > a.max_minutes * 60:
                print(f'{vid}: {secs / 3600:.1f} 小時，估計 {need / 60:.0f} 分鐘超過一輪的 {a.max_minutes:.0f} 分鐘，'
                      f'排程不跑、影片留著，請手動加大 --max-minutes 跑', file=sys.stderr, flush=True)
                todo.pop(0)
                continue
            if time.time() - start + need > a.max_minutes * 60 and LAUNCHED:
                print(f'這一輪時間不夠，{vid} 留到下一輪')
                stop = True
                break
            if os.path.exists(PAUSE_FILE):
                print(f'{PAUSE_FILE} 存在（暫停磁碟重 IO 的批次），{vid} 留到恢復後', file=sys.stderr, flush=True)
                stop = True
                break
            if slowdown and slowdown.active() and not a.dry:
                if time.time() - start + need >= a.max_minutes * 60:
                    print(f'[slowdown] 這一輪時間用完還在降速，{vid} 留到下一輪', file=sys.stderr)
                    stop = True
                elif not waiting_slow:
                    print(f'[slowdown] {time.strftime("%F %T")} 全站降速中，{vid} 等解除', file=sys.stderr, flush=True)
                    waiting_slow = True
                break
            if waiting_slow:
                print(f'[slowdown] {time.strftime("%F %T")} 降速解除，繼續', file=sys.stderr, flush=True)
                waiting_slow = False
            todo.pop(0)
            hearing = '公聽會' in meeting_name(vid)
            print(f'{vid}: {secs / 60:.0f} 分鐘' + ('（公聽會，單人鏡頭也抓臉）' if hearing else ''), flush=True)
            if a.dry:
                continue
            running[vid] = launch(vid, path, secs, hearing, out_root, start + a.max_minutes * 60 + 300)
            LAUNCHED.append(vid)
        if not running and (stop or not todo or a.dry):
            break
        time.sleep(5)


LAUNCHED = []          # 這一輪開跑過的影片


def launch(vid, path, secs, hearing, out_root, round_end):
    partial = os.path.join(out_root, vid)
    if os.path.isdir(partial):          # 上一輪中斷留下的半套結果
        shutil.rmtree(partial)
    cmd = ['nice', '-n', '19', sys.executable, os.path.join(HERE, 'ivod_frames.py'), path, out_root, vid] + (['hearing'] if hearing else [])
    # 輸出寫暫存檔（同時跑兩支，用 PIPE 沒人讀會塞住）；自己一個 process group：逾時時連同 ffmpeg 一起砍
    out, err = tempfile.TemporaryFile('w+'), tempfile.TemporaryFile('w+')
    pr = subprocess.Popen(cmd, stdout=out, stderr=err, text=True, start_new_session=True,
                          env=dict(os.environ, OMP_NUM_THREADS='1', OPENBLAS_NUM_THREADS='1', MKL_NUM_THREADS='1'))
    return {'vid': vid, 'path': path, 'pr': pr, 'out': out, 'err': err,
            'deadline': min(time.time() + secs / 4 + 600, round_end)}


def finish(r, out_root):
    vid, path, pr = r['vid'], r['path'], r['pr']
    fail_file = os.path.join(out_root, f'{vid}.fail')
    partial = os.path.join(out_root, vid)
    if pr.poll() is None:
        os.killpg(pr.pid, signal.SIGKILL)
        pr.wait()
        ok, msg = False, '逾時'
    else:
        r['out'].seek(0)
        r['err'].seek(0)
        out, err = r['out'].read(), r['err'].read()
        ok = pr.returncode == 0
        msg = (out.strip().splitlines() or [''])[0] if ok else err.strip()[-500:]
    r['out'].close()
    r['err'].close()
    if ok and os.path.exists(os.path.join(out_root, vid, 'result.json')):
        print(f'{vid}:  {msg}', flush=True)
        publish(vid)
        os.remove(path)
        if os.path.exists(fail_file):
            os.remove(fail_file)
        return
    if os.path.isdir(partial):
        shutil.rmtree(partial)
    n = int(open(fail_file).read() or 0) + 1 if os.path.exists(fail_file) else 1
    open(fail_file, 'w').write(str(n))
    print(f'{vid}:  失敗第 {n} 次：{msg}', file=sys.stderr)
    if n >= MAX_FAIL:
        print(f'  {vid} 失敗 {n} 次，放棄並刪影片', file=sys.stderr)
        os.remove(path)

if __name__ == '__main__':
    main()
