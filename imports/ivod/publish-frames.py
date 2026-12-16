"""把畫面分析的成品發布到 lydata（lydata.ronny-s3.click 直接公開，lymeet 外連）。

imports/ivod/frames 目前就連到 {LYDATA}/ivod-frames（使用者要直接從 lydata.ronny-s3.click 看原始分析結果），
所以圖不用再複製，只寫一份篩過的 {LYDATA}/ivod-frames/{id}/slides.json 給 lymeet 用；frames 不在 lydata 底下時才複製：
  {"ivod_id": 17910, "slides": [{"from": 3264, "to": 3268, "url": ".../ivod-frames/17910/slides/03264.jpg",
                                 "thumb": ".../ivod-frames/17910/slides/03264.thumb.jpg", "width": 1280, "height": 720}, ...]}
縮圖寬 THUMB_W（逐字稿裡只放縮圖，點開才載原圖），跟公報附圖的縮圖一樣放在原圖旁邊。
from／to 是 Full 影片的秒數（跟逐字稿的秒數同一個基準）。
「訊號測試中」的彩條畫面不發布。
faces/ 放一個空的 index.html，lydata 的目錄列表（Apache autoindex）就不會列出人臉檔名，爬蟲平常爬不到；
這只是不列出、不是不公開，所以公開的 json／html 都不要引用 faces/ 底下的路徑。頭像、表決等還沒決定怎麼命名和顯示，先不發布。

用法：python publish-frames.py 17910 [17911 ...]
"""
import json, os, shutil, sys
import cv2, numpy as np

HERE = os.path.dirname(os.path.abspath(__file__))
FDIR = os.environ.get('IVOD_FRAMES_DIR') or os.path.join(HERE, 'frames')
LYDATA = os.environ.get('LYDATA_DIR') or '/srv/data-20t-1/seagate-4t/lydata'
BASE_URL = 'https://lydata.ronny-s3.click'
THUMB_W = 320


def test_pattern(path):
    """彩條測試畫面：畫面上方大部分是高飽和、高亮度的色塊（投影片很少整片都這麼鮮豔）"""
    img = cv2.imread(path)
    if img is None:
        return True
    hsv = cv2.cvtColor(img[: img.shape[0] * 2 // 3], cv2.COLOR_BGR2HSV)
    return float(((hsv[..., 1] > 150) & (hsv[..., 2] > 150)).mean()) > 0.5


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
        thumb = name[:-4] + '.thumb.jpg'
        img = cv2.imread(target)
        h, w = img.shape[:2]
        tpath = os.path.join(dst, 'slides', thumb)
        if not os.path.exists(tpath) or os.path.getmtime(tpath) < os.path.getmtime(target):
            t = cv2.resize(img, (THUMB_W, round(h * THUMB_W / w)), interpolation=cv2.INTER_AREA)
            cv2.imwrite(tpath + '.tmp.jpg', t, [cv2.IMWRITE_JPEG_QUALITY, 80])
            os.rename(tpath + '.tmp.jpg', tpath)
        out.append({'from': s['from'], 'to': s['to'], 'url': f"{BASE_URL}/ivod-frames/{vid}/slides/{name}",
                    'thumb': f"{BASE_URL}/ivod-frames/{vid}/slides/{thumb}", 'width': w, 'height': h})
    tmp = os.path.join(dst, 'slides.json.tmp')
    with open(tmp, 'w', encoding='utf-8') as f:
        json.dump({'ivod_id': int(vid), 'slides': out}, f, ensure_ascii=False)
    os.rename(tmp, os.path.join(dst, 'slides.json'))
    print(f'{vid}: 投影片 {len(out)} 張' + (f'（略過測試畫面 {skipped} 張）' if skipped else ''))


if __name__ == '__main__':
    for v in sys.argv[1:]:
        publish(v)
