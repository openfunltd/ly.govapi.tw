"""把畫面分析的成品發布到 lydata（lydata.ronny-s3.click 直接公開，lymeet 外連）。

imports/ivod/frames 目前就連到 {LYDATA}/ivod-frames（使用者要直接從 lydata.ronny-s3.click 看原始分析結果），
所以圖不用再複製，只寫一份篩過的 {LYDATA}/ivod-frames/{id}/slides.json 給 lymeet 用；frames 不在 lydata 底下時才複製：
  {"ivod_id": 17910, "slides": [{"from": 3264, "to": 3268, "url": ".../ivod-frames/17910/slides/03264.jpg",
                                 "thumb": ".../ivod-frames/17910/slides/03264.thumb.jpg", "width": 1280, "height": 720}, ...]}
縮圖寬 THUMB_W（逐字稿裡只放縮圖，點開才載原圖），跟公報附圖的縮圖一樣放在原圖旁邊。
from／to 是 Full 影片的秒數（跟逐字稿的秒數同一個基準）。
「訊號測試中」的彩條畫面不發布。
院會議場電子表決的計票畫面另寫一份 {LYDATA}/ivod-frames/{id}/votes.json（lymeet 放進逐字稿的表決卡片）：
  {"ivod_id": 17855, "votes": [{"from": 18616, "to": 18675, "贊成": 39, "反對": 58, "棄權": 0,
                                "pages": [{"sec": 18675, "url": ".../votes/18646-p1.jpg", "thumb": "...", "width": 1280, "height": 720}, ...]}]}
  畫面分析對同一次表決常切成兩筆（先是計票中、票數還在增加，畫面切走十幾秒再回來顯示結果），
  間隔不到 VOTE_MERGE 秒的併成一次，票數和畫面取最後一筆（倒數到 00:00 的結果）；from 是第一次出現的秒數。
  黑底投影片也會被當成表決畫面，座位格填滿不到 VOTE_MIN_CELLS 格的不算（真的計票畫面第一頁 64 格、第二頁 57 格都有座號）。
  票數是依座位格的顏色數的（綠贊成、紅反對、黃棄權），院會-11-6-8 的 16 次表決跟公報完全相同；委員會沒有這種畫面。
faces/ 放一個空的 index.html，lydata 的目錄列表（Apache autoindex）就不會列出人臉檔名，爬蟲平常爬不到；
這只是不列出、不是不公開，所以公開的 json／html 都不要引用 faces/ 底下的路徑。頭像還沒決定怎麼命名和顯示，先不發布。

用法：python publish-frames.py 17910 [17911 ...]
"""
import json, os, shutil, sys
import cv2, numpy as np

HERE = os.path.dirname(os.path.abspath(__file__))
FDIR = os.environ.get('IVOD_FRAMES_DIR') or os.path.join(HERE, 'frames')
LYDATA = os.environ.get('LYDATA_DIR') or '/srv/data-20t-1/seagate-4t/lydata'
BASE_URL = 'https://lydata.ronny-s3.click'
THUMB_W = 320
VOTE_MERGE = 25
VOTE_MIN_CELLS = 45


def test_pattern(path):
    """彩條測試畫面：畫面上方大部分是高飽和、高亮度的色塊（投影片很少整片都這麼鮮豔）"""
    img = cv2.imread(path)
    if img is None:
        return True
    hsv = cv2.cvtColor(img[: img.shape[0] * 2 // 3], cv2.COLOR_BGR2HSV)
    return float(((hsv[..., 1] > 150) & (hsv[..., 2] > 150)).mean()) > 0.5


def thumb_of(path):
    """原圖旁邊放縮圖（name.thumb.jpg），回傳 (縮圖檔名, 原圖寬, 原圖高)"""
    img = cv2.imread(path)
    h, w = img.shape[:2]
    tpath = path[:-4] + '.thumb.jpg'
    if not os.path.exists(tpath) or os.path.getmtime(tpath) < os.path.getmtime(path):
        t = cv2.resize(img, (THUMB_W, round(h * THUMB_W / w)), interpolation=cv2.INTER_AREA)
        cv2.imwrite(tpath + '.tmp.jpg', t, [cv2.IMWRITE_JPEG_QUALITY, 80])
        os.rename(tpath + '.tmp.jpg', tpath)
    return os.path.basename(tpath), w, h


def write_json(path, data):
    with open(path + '.tmp', 'w', encoding='utf-8') as f:
        json.dump(data, f, ensure_ascii=False)
    os.rename(path + '.tmp', path)


def merge_votes(votes):
    """同一次表決的幾筆併起來（見檔頭說明），只留座位格填滿的畫面"""
    groups = []
    for v in votes:
        pages = [p for p in v.get('pages', []) if sum(c != '.' for c in p.get('grid', '')) >= VOTE_MIN_CELLS]
        if not pages:
            continue
        if groups and v['from'] - groups[-1]['to'] <= VOTE_MERGE:
            g = groups[-1]
            g['to'] = v['to']
        else:
            g = {'from': v['from'], 'to': v['to'], 'pages': {}}
            groups.append(g)
        for p in pages:
            g['pages'][p['file'][-6:-4]] = p      # p1／p2：後面的蓋掉前面的
        g['count'] = {k: v[k] for k in ('贊成', '反對', '棄權')}
    return groups


def publish(vid):
    src = os.path.join(FDIR, str(vid))
    r = json.load(open(os.path.join(src, 'result.json'), encoding='utf-8'))
    dst = os.path.join(LYDATA, 'ivod-frames', str(vid))
    faces = os.path.join(src, 'faces')
    if os.path.isdir(faces) and not os.path.exists(os.path.join(faces, 'index.html')):
        open(os.path.join(faces, 'index.html'), 'w').close()
    os.makedirs(os.path.join(dst, 'slides'), exist_ok=True)
    out, skipped = [], 0
    for s in r['slides']:
        p = os.path.join(src, s['file'])
        if test_pattern(p):
            skipped += 1
            continue
        name = os.path.basename(s['file'])
        target = os.path.join(dst, 'slides', name)
        if not (os.path.exists(target) and os.path.samefile(p, target)):
            shutil.copyfile(p, target)
        thumb, w, h = thumb_of(target)
        out.append({'from': s['from'], 'to': s['to'], 'url': f"{BASE_URL}/ivod-frames/{vid}/slides/{name}",
                    'thumb': f"{BASE_URL}/ivod-frames/{vid}/slides/{thumb}", 'width': w, 'height': h})
    write_json(os.path.join(dst, 'slides.json'), {'ivod_id': int(vid), 'slides': out})

    os.makedirs(os.path.join(dst, 'votes'), exist_ok=True)
    vout = []
    for g in merge_votes(r.get('votes', [])):
        pages = []
        for k in sorted(g['pages']):
            p = g['pages'][k]
            name = os.path.basename(p['file'])
            target = os.path.join(dst, 'votes', name)
            if not (os.path.exists(target) and os.path.samefile(os.path.join(src, p['file']), target)):
                shutil.copyfile(os.path.join(src, p['file']), target)
            thumb, w, h = thumb_of(target)
            pages.append({'sec': p['sec'], 'url': f"{BASE_URL}/ivod-frames/{vid}/votes/{name}",
                          'thumb': f"{BASE_URL}/ivod-frames/{vid}/votes/{thumb}", 'width': w, 'height': h})
        vout.append({'from': g['from'], 'to': g['to'], **g['count'], 'pages': pages})
    write_json(os.path.join(dst, 'votes.json'), {'ivod_id': int(vid), 'votes': vout})
    print(f'{vid}: 投影片 {len(out)} 張' + (f'（略過測試畫面 {skipped} 張）' if skipped else '') + f'、表決 {len(vout)} 次')


if __name__ == '__main__':
    for v in sys.argv[1:]:
        publish(v)
