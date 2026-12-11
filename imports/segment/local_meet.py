#!/usr/bin/env python3
"""切分器的會議資料改讀本機檔案，不打 LYAPI。

切分器（從 research-ly-meet 搬進來）原本用 /meet/{id}、/meets?會議種類=…&屆=… 拿會議資料，再永久快取在 .cache/，
新會議的公報出來後還是讀到舊資料（院會-11-6-6 切出 0 段）。會議資料在匯入端本來就有：
imports/meet/meet-data/{會議代碼}.json 是 link-meet.php 寫進 ES meet index 的同一個物件。

這裡把它轉成 LYAPI v2 的輸出格式（ly.govapi.tw-v2 libraries/LYAPI/Type.php 的 buildData／filterData，
欄位對照表是 Type/Meet.php 的 getFieldMap；那邊改了這裡要跟著改）：
  - 依對照表遞迴改名；沒在對照表的欄位原樣保留，但它底下的欄位沿用上一層的前綴繼續比對
    （所以 公報發言紀錄 裡的 meet_id 也會變成 會議代碼，跟 API 一樣）
  - 委員會代號 加 委員會代號:str（委員會名稱，cache/13-committee.csv）
不做：customData 補的網址欄位（ppg_url、transcript_api…）、ES 才有的 signals／gazette_header（切分器沒用到）、
法律編號:str。
"""
import csv, glob, json, os, re, urllib.parse

HERE = os.path.dirname(os.path.abspath(__file__))
ROOT = os.path.dirname(os.path.dirname(HERE))
MEET_DIR = os.path.join(ROOT, "imports", "meet", "meet-data")
COMMITTEE_CSV = os.path.join(ROOT, "cache", "13-committee.csv")

FIELD_MAP = {
    'term': '屆', 'meet_id': '會議代碼', 'meet_type': '會議種類', 'committees': '委員會代號',
    'sessionPeriod': '會期', 'sessionTimes': '會次', 'dates': '日期', 'title': '會議標題',
    'categories': '會議屬性', 'third_reading_bills': '三讀法案', 'agencies': '機關',
    'signals': '資料狀態', 'signals.full_ivods': '完整影片', 'signals.ai_transcript': '有AI逐字稿',
    'signals.speech_count': '公報發言數', 'signals.has_speech': '有公報發言', 'signals.segmenters': '切分器',
    'signals.vote_sections': '表決段數', 'signals.third_reading_sections': '三讀段數', 'signals.updated_at': '更新時間',
    'gazette_header': '公報會議資訊',
    'third_reading_bills.billNo': '議案編號', 'third_reading_bills.title': '議案名稱', 'third_reading_bills.laws': '法律編號',
    'meet_data': '會議資料', 'meet_data.term': '屆', 'meet_data.sessionPeriod': '會期', 'meet_data.sessionTimes': '會次',
    'meet_data.meetingTimes': '臨時會會次', 'meet_data.meetingNo': '會議編號', 'meet_data.meetingDateDesc': '會議時間區間',
    'meet_data.meetingRoom': '會議地點', 'meet_data.meetingUnit': '會議單位', 'meet_data.jointCommittee': '聯席委員會',
    'meet_data.meetingName': '會議名稱', 'meet_data.meetingContent': '會議事由', 'meet_data.coChairman': '委員會召集委員',
    'meet_data.attendLegislator': '出席委員', 'meet_data.selectTerm': '屆別期別篩選條件', 'meet_data.date': '日期',
    'meet_data.startTime': '開始時間', 'meet_data.endTime': '結束時間',
    'ppg_data': '議事網資料', 'ppg_data.關係文書': '關係文書', 'ppg_data.關係文書.bills': '議案',
    'ppg_data.關係文書.bills.title': '標題', 'ppg_data.關係文書.bills.billNo': '議案編號',
    'ppg_data.關係文書.bills.comment': '意見', 'ppg_data.關係文書.bills.type': '類別',
    'ppg_data.關係文書.bills.laws': '法律編號', 'ppg_data.features': '資訊', 'ppg_data.attachments': '附件',
    'ppg_data.attachments.filetype': '格式', 'ppg_data.attachments.href': '連結', 'ppg_data.attachments.title': '標題',
    'ppg_data.attachments.group': '種類', 'ppg_data.dates': '日期', 'ppg_data.links': '連結',
    'ppg_data.links.filetype': '格式', 'ppg_data.links.href': '連結', 'ppg_data.links.title': '標題',
    'ppg_data.links.type': '類型', 'ppg_data.place': '地點', 'ppg_data.title': '標題', 'ppg_data.content': '內容',
}
# buildData：多層欄位的上層沒列的，用上層最後一段當輸出名
for _k in list(FIELD_MAP):
    if '.' in _k:
        _p = _k.rsplit('.', 1)[0]
        FIELD_MAP.setdefault(_p, _p.rsplit('.', 1)[-1])

_committees = None


def committee_names():
    global _committees
    if _committees is None:
        _committees = {}
        try:
            with open(COMMITTEE_CSV, encoding="utf-8-sig") as f:
                for r in csv.DictReader(f):
                    if (r.get("comtCd") or "").strip():
                        _committees[int(r["comtCd"])] = r.get("comtName")
        except OSError:
            pass
    return _committees


def _str_value(out_path, v):
    """getAggValueMap：只做切分器用到的 委員會代號。"""
    if out_path != '委員會代號' or v is None:
        return None
    names = committee_names()
    if isinstance(v, list):
        r = [names.get(int(x)) for x in v if str(x).isdigit() and int(x) in names]
        return r or None
    return names.get(int(v)) if str(v).isdigit() else None


def _filter(o, es_prefix='', out_prefix=''):
    if isinstance(o, list):
        return [_filter(v, es_prefix, out_prefix) for v in o]
    if not isinstance(o, dict):
        return o
    out, done = {}, set()
    for es_key, out_key in FIELD_MAP.items():
        if es_prefix and not es_key.startswith(es_prefix):
            continue
        if not es_prefix and '.' in es_key:
            continue
        k = es_key[len(es_prefix):]
        if k in o:
            done.add(k)
            out[out_key] = _filter(o[k], (es_prefix + k).rstrip('.') + '.', (out_prefix + out_key).rstrip('.') + '.')
            s = _str_value((out_prefix + out_key).rstrip('.'), o[k])
            if s:
                out[out_key + ':str'] = s
    for k, v in o.items():
        if k not in done:
            out[k] = _filter(v, es_prefix, out_prefix)
    return out


def _path(meet_id):
    if '/' in meet_id or meet_id.startswith('.'):
        return None
    return os.path.join(MEET_DIR, f"{meet_id}.json")


def get(meet_id):
    """單場會議，API 格式；本機沒有回 None。"""
    p = _path(meet_id)
    if not p or not os.path.exists(p):
        return None
    with open(p, encoding="utf-8") as f:
        return _filter(json.load(f))


_all = None


def _load_all():
    global _all
    if _all is None:
        _all = []
        for p in glob.glob(os.path.join(MEET_DIR, "*.json")):
            try:
                with open(p, encoding="utf-8") as f:
                    _all.append(json.load(f))
            except (OSError, ValueError):
                continue
        # API 預設排序：日期新的在前
        _all.sort(key=lambda m: (max([d for d in (m.get("dates") or []) if d] or [""]), m.get("meet_id") or ""), reverse=True)
    return _all


def search(meet_type, term=None, limit=50, page=1):
    """/meets?會議種類=…&屆=…&limit=…&page=… 的本機版。"""
    rows = [m for m in _load_all() if m.get("meet_type") == meet_type and (term is None or m.get("term") == term)]
    total = len(rows)
    limit = max(1, int(limit))
    pages = max(1, -(-total // limit))
    page = max(1, int(page))
    return {"total": total, "total_page": pages, "page": page, "limit": limit,
            "meets": [_filter(m) for m in rows[(page - 1) * limit: page * limit]]}


_MEET_URL = re.compile(r'/meet/([^/?]+)$')
_MEETS_URL = re.compile(r'/meets\?(.*)$')


def from_url(url):
    """切分器的 API 網址 → 本機資料；不是能在本機回答的網址回 None（呼叫端改走 API）。"""
    m = _MEET_URL.search(url)
    if m:
        d = get(urllib.parse.unquote(m.group(1)))
        return {"data": d} if d is not None else None
    m = _MEETS_URL.search(url)
    if m:
        q = urllib.parse.parse_qs(m.group(1))
        if set(q) - {"會議種類", "屆", "limit", "page"} or len(q.get("會議種類", [])) != 1:
            return None
        term = q.get("屆", [None])[0]
        return search(q["會議種類"][0], int(term) if term else None, q.get("limit", ["50"])[0], q.get("page", ["1"])[0])
    return None
