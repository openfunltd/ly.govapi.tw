#!/usr/bin/env python3
"""轉接層（四步計劃第 2 步）：把 IVOD 的 AI 逐字稿（whisperx 文字＋pyannote 說話者）變成院會切分器吃的「公報格式」段落串，
並用議事網的議事日程合成一份假的「公報發言紀錄」清單，讓 segment_plenary.segment_coarse() 能直接跑。

不修正任何辨識錯誤（那是第 3 步）。這裡只做結構：
  1. 每個 whisperx 段配說話者：與 pyannote 重疊最多的那位；一段跨兩人以上（3 月版 20 秒長段）就按時間比例把字切開；
     沒有任何 pyannote 重疊的段用 3 秒內最近的，再沒有就沿用前一位。
  2. 說話者標籤 → 公報寫法：is_chair 或立法院院長／副院長 → 「主席」；「宣讀人員」併回主席（公報就是這樣登的，
     但另起一段，不跟主席自己的話黏在一起）；有名字的用 pyannote 給的名字（已是公報寫法「○委員○○」）；
     沒名字的 SPEAKER_xx → 「在場人員」（公報對認不出的人的寫法，speakers.py 認得）。
  3. 連續同一人的段合成一個段落，段內以「，」接、段尾加「。」（ASR 沒有標點；切分器的案號宣告是整句比對，
     沒有句界就比不到——這正是 baseline 要量出來的）。
  4. 依主席的大段宣告（進行國是論壇／報告事項／討論事項／施政質詢／臨時提案…）把一天切成幾份假文件，
     每份掛一筆假「公報發言紀錄」；討論事項的紀錄用議事日程（議事網資料.關係文書.議案，類別＝討論事項）逐案造，
     跟公報一樣每案一筆、都指向同一份文件。

用法
  imports/segment/.venv/bin/python ivod_to_paras.py 院會-11-5-22            # 印每天的段落串摘要與假紀錄清單
  imports/segment/.venv/bin/python ivod_to_paras.py 院會-11-5-22 --dump     # 把段落串寫到 .cache/asr_paras/{meet}_{date}.txt
  imports/segment/.venv/bin/python ivod_to_paras.py 院會-11-5-22 --fix      # 先過第 3 步規則層（asr_rules.py）
當模組：build_pseudo_meet(meet_id) → (pseudo_meet, docs)；install(pseudo, docs) 把 stages.blocks／has_doc／SP.load 接上。
"""
import bisect, collections, importlib.util, json, os, re, sys

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, HERE)
import segment_plenary as SP
import stages
import local_meet
# 本機 IVOD（imports/ivod/ivod-data/{id}.json 是寫進 ES ivod index 的同一份；transcript 已併好 whisperx＋pyannote＋語者名字）
IVOD_DATA = os.path.join(HERE, "..", "ivod", "ivod-data")
IVOD_TRANSCRIPT = os.path.join(HERE, "..", "ivod", "ivod-transcript")     # 有 AI 逐字稿的才有檔，拿來縮小掃描範圍
IVOD_INDEX = os.path.join(HERE, ".cache", "asr-ivod-index.json")             # {ivod_id: [mtime, 會議代碼, type, date, 有 whisperx]}
PARA_DIR = os.path.join(HERE, ".cache", "asr_paras")

# 第 11 屆立法院院長／副院長（pyannote 沒給 is_chair 的影片靠名字認）。行政院長「卓院長榮泰」不是主席。
CHAIR_NAMES = {"韓院長國瑜", "江副院長啟臣"}
READER = "宣讀人員"
R_READER = re.compile(r"^宣讀人員\d*$")      # 2026-10-16 起 pyannote 把宣讀人員分成「宣讀人員1」「宣讀人員8」等幾位


def is_reader(name):
    return bool(name) and bool(R_READER.match(name))
ANON = "在場人員"
NEAR_SEC = 3.0

# 大段宣告 → 假文件類型（順序＝優先）
REGION_RULES = [
    ("國是論壇", re.compile(r'進行[^，。]{0,15}?國是論壇')),   # 「開始進行新春第一場的國是論壇」
    ("報告事項", re.compile(r'(?:進行|處理)(?:[原元]列)?報告事項')),
    ("施政質詢", re.compile(r'進行施政質詢|進行質詢事項|施政(?:方針|報告)[^。，]{0,12}質詢|繼續(?:進行)?(?:施政)?質詢|(?:繼續開會)?進行質詢|報告並備質詢|並備質詢|備質詢|繼續進行[^，。]{1,8}組(?:之)?質詢|進行[^，。]{1,8}組(?:之)?質詢')),
    ("總統彈劾案", re.compile(r'進行總統彈劾案事項|對彈劾案進行記名投票')),
    ("覆議案", re.compile(r'覆議案之處理事項|處理覆議案|對覆議案進行記名投票')),
    ("臨時提案", re.compile(r'(?:處理|進行)臨時提案')),
    ("復議案", re.compile(r'(?:處理|進行)復議案')),
    ("同意權行使", re.compile(r'進行同意權之行使')),
    ("討論事項", re.compile(r'(?:進行|進入|處理|回到|回頭)(?:討論事項|第[一二三四五六七八九十百\d]{1,4}案)|' + SP.R_BUDGET_CALL.pattern + r'|在進行討論事項之前|報告事項[^。，]{0,6}處理完畢')),
]
# 這些句子雖含關鍵字但不是換大段（公報上也不是）；「提議」：議程表決結果「…報告事項及對行政院長施政報告繼續質詢，照國眾兩黨提議通過」（院會-11-6-6）
REGION_NOT = re.compile(r'提議|書面|列入紀錄|議程草案|議事日程|不(?:再)?處理|不進行|之前|以前|之後|如果|若|是否|請問|有無異議|下午|明天|下週|下次|星期|再行|稍後|休息後|休息之後|日程|議程|質詢事項|決定|決議')


def load_ivod(iid):
    """本機 ivod-data → 轉接層要的欄位（API 欄位名：IVOD_ID、開始時間、日期、transcript）。"""
    fn = os.path.join(IVOD_DATA, f"{iid}.json")
    try:
        x = json.load(open(fn, encoding="utf-8"))
    except Exception:
        return None
    return {"IVOD_ID": int(x["id"]), "開始時間": x.get("start_time"), "日期": x.get("date"), "影片種類": x.get("type"),
            "會議代碼": (x.get("meet") or {}).get("id"), "transcript": x.get("transcript") or {}}


def ivod_index():
    """有 AI 逐字稿的 IVOD → (會議代碼, 種類, 日期, 有 whisperx)。依 ivod-data 修改時間增量更新，存 .cache/asr-ivod-index.json。"""
    try:
        idx = json.load(open(IVOD_INDEX, encoding="utf-8"))
    except Exception:
        idx = {}
    changed = False
    for e in os.scandir(IVOD_TRANSCRIPT):
        iid = e.name[:-5]      # IVOD 代碼（full-…／clip-…），2026-12-25 以前的純數字檔名不再出現
        if not e.name.endswith(".json") or iid.isdigit():
            continue
        fn = os.path.join(IVOD_DATA, e.name)
        try:
            mt = os.path.getmtime(fn)
        except OSError:
            continue
        if iid in idx and idx[iid][0] == mt:
            continue
        d = load_ivod(iid)
        if not d:
            continue
        idx[iid] = [mt, d["會議代碼"], d["影片種類"], d["日期"], bool((d["transcript"] or {}).get("whisperx"))]
        changed = True
    for iid in [k for k in idx if k.isdigit()]:    # 改用 IVOD 代碼前的舊鍵
        del idx[iid]
        changed = True
    if changed:
        os.makedirs(os.path.dirname(IVOD_INDEX), exist_ok=True)
        tmp = IVOD_INDEX + ".tmp"
        json.dump(idx, open(tmp, "w", encoding="utf-8"))
        os.replace(tmp, IVOD_INDEX)
    return idx


def meet_ivods(meet_id):
    """{date: [ivod data, ...]}，只取 Full 影片、有 whisperx 的，同一天依開始時間排。"""
    by = collections.defaultdict(list)
    for iid, (mt, mid, typ, date, has_wx) in ivod_index().items():
        if mid == meet_id and typ == "Full" and has_wx:
            d = load_ivod(iid)
            if d:
                by[date].append(d)
    for k in by:
        by[k].sort(key=lambda d: (d.get("開始時間") or "", d["IVOD_ID"]))
        # 同一天兩支 Full 的牆鐘時間若一支包在另一支裡（院會-11-5-1 03-03：17253 14:30–17:30 是 17251 08:30–18:23 的子片段，
        # 最後一句一模一樣），只留長的，否則同一段發言算兩次
        # 結束時間欄位會錯（17253 寫成兩天後），實際結束＝開始＋逐字稿最後一秒
        import datetime
        def win(d):
            try:
                st = datetime.datetime.fromisoformat(d["開始時間"])
            except Exception:
                return None, None
            wx = (d.get("transcript") or {}).get("whisperx") or []
            return st, st + datetime.timedelta(seconds=wx[-1]["end"] if wx else 0)
        keep = []
        for d in by[k]:
            a, b = win(d)
            inside = a is not None and any(o is not d and win(o)[0] is not None and win(o)[0] <= a and b <= win(o)[1] for o in by[k])
            if not inside:
                keep.append(d)
        by[k] = keep
    return dict(sorted(by.items()))


def label_of(p):
    """pyannote 一段 → (公報標籤, 原始標籤)。"""
    name = p.get("speaker_name") or ""
    raw = name or p.get("speaker") or "?"
    if p.get("is_chair") or name in CHAIR_NAMES or is_reader(name):
        return "主席", raw
    if name:
        return name, raw
    return ANON, raw


def assign_speakers(wx, py):
    """每個 whisperx 段 → [(label, raw, text_piece, start, end)]（跨人的長段切成多片）。"""
    py = sorted((p for p in py if p.get("start") is not None and p.get("end") is not None), key=lambda p: p["start"])
    starts = [p["start"] for p in py]
    out, prev = [], ("主席", "?")          # 開頭沒人標時先當主席（開會點名人數）
    for s in wx:
        a, b, text = s["start"], s["end"], re.sub(r'\s+', '，', (s.get("text") or "").strip())
        if not text:
            continue
        dur = max(b - a, 0.01)
        # 有重疊的 pyannote 段
        k = bisect.bisect_right(starts, b)
        ov = []
        for p in py[max(0, k - 40):k]:
            o0, o1 = max(a, p["start"]), min(b, p["end"])
            if o1 > o0 + 0.05:
                ov.append((o0, o1, label_of(p)))
        if not ov:
            # 最近的一段（3 秒內）
            cand = []
            for p in py[max(0, k - 3):min(len(py), k + 3)]:
                d = max(0, p["start"] - b, a - p["end"])
                cand.append((d, label_of(p)))
            lab = min(cand, key=lambda c: c[0])[1] if cand and min(cand)[0] <= NEAR_SEC else prev
            out.append((lab[0], lab[1], text, a, b)); prev = lab
            continue
        ov.sort()
        # 同一人連續的重疊合併
        merged = []
        for o0, o1, lab in ov:
            if merged and merged[-1][2] == lab:
                merged[-1][1] = max(merged[-1][1], o1)
            else:
                merged.append([o0, o1, lab])
        tot = sum(o1 - o0 for o0, o1, _ in merged)
        top = max(merged, key=lambda m: m[1] - m[0])
        second = sorted((m[1] - m[0] for m in merged), reverse=True)[1] if len(merged) > 1 else 0
        if len(merged) == 1 or second < 1.5 or len(text) < 8:
            out.append((top[2][0], top[2][1], text, a, b)); prev = top[2]
            continue
        # 跨人：按時間比例切字
        pos, n = 0, len(text)
        for i, (o0, o1, lab) in enumerate(merged):
            share = (o1 - o0) / tot
            cut = n if i == len(merged) - 1 else min(n, pos + max(1, round(n * share)))
            piece = text[pos:cut].strip("，")
            if piece:
                out.append((lab[0], lab[1], piece, a + dur * pos / n, a + dur * cut / n))
            pos = cut
        prev = merged[-1][2]
    return out


# whisper 幻聽：沒人講話時自己生出的字幕句、或一句話無限重複（影片開頭、休息中常見）
HALLU = re.compile(r'點贊|訂閱|打賞|明鏡|字幕|謝謝觀看|請不吝|Amara\.org|请不吝|点赞')
DROPPED = collections.Counter()
# LLM 整理稿（2026-11-02 產品二）：{(meet_id, date): {段落序號 i: 整理後文字}}，由 llm_overrides.load() 填；
# 在 build_pseudo_meet 規則層之後、切假文件之前逐段換掉文字。段落序號＝llm_cleanup_export.py 輸出的 i（同一條 day_paras→fix_paragraphs 路徑）。
LLM_OVERRIDE = {}
LLM_OVERRIDE_N = {}      # {(meet_id, date): 匯出時的段落總數}
LLM_OVERRIDE_MODEL = {}  # {(meet_id, date): 整理稿的版本標籤（如 sonnet-v1／sonnet-v2.1），頁首顯示用}，用來檢查轉接層段數跟匯出時一致（對得齊才能逐段換）
LLM_OVERRIDE_HEADS = {}  # {(meet_id, date): 匯出時每段開頭 20 字}，段數一樣但內容變了也不套


def apply_llm(paras, ov, stats):
    """LLM 整理結果套回段落。ov[i] 是字串（產品二只改文字）或 pieces [{label, text}]（終結版：可改說話者、拆段；空陣列＝幻聽刪段）。
    拆段的影片秒數依字數比例分。說話者改了的，raw 也改成新標籤（宣讀人員判斷看 raw）。"""
    out = []
    for i, p in enumerate(paras):
        t = ov.get(i)
        if t is None:
            out.append(p); continue
        if isinstance(t, str):
            if t.strip():
                p["text"] = t.strip(); stats["LLM 整理段"] += 1
            out.append(p); continue
        if not t:
            stats["LLM 幻聽刪段"] += 1; continue
        stats["LLM 整理段"] += 1
        if len(t) > 1:
            stats["LLM 拆段"] += 1
        total = sum(len(q["text"]) for q in t) or 1
        pos, dur = 0, p["end"] - p["start"]
        for q in t:
            np = dict(p)
            np["text"] = q["text"]
            np["start"] = p["start"] + dur * pos / total
            pos += len(q["text"])
            np["end"] = p["start"] + dur * pos / total
            if q["label"] != p["label"]:
                np["label"] = np["raw"] = q["label"]
                stats["LLM 改說話者"] += 1
            out.append(np)
    return out


# ── LLM 整理後的斷句合併 ──
# whisper 常把一句話切在兩段（「我今天慢」「慢的協助。」「臺大婦產」「科主任陳思源…」），LLM 一段一段整理、只能拆不能併。
# 同一人、同一支影片、前段沒有句末標點、時間相接的相鄰段落併成一段，文字直接相接（多半斷在詞中間）。
# 下一段開頭是切段依據（點名、案號、款項目、程序宣告），或主席段中間有點名，就不併：切段器只看段首，併了 section 會消失或起點前移。
# 2026-12-16 用 38 場終結版-2 驗證：併 1,607 處，抽 40 處全對，section 只有 5 場小幅變動（都是變好或中性）。
# 已知沒修到：「我們合併處理第二到」「七案…」（下一段以案號開頭，為了保住案號 section 不併）。
MERGE_MAX_GAP = 3.0
_TERM_END = re.compile(r'[。？！?!…」』）)；]$')
_MNUM = r"[0-9０-９一二三四五六七八九十百零〇]+"
_NEXT_CUE = re.compile(r'^(?:好|那|OK|來|是|對|謝謝)?[，,]?(?:接下來|接著|再來|下一位|現在|首先|然後|那我們|我們|那)?[，,]?(?:'
                       r'(?:有請|請|邀請)[^，。]{0,20}?(?:委員|召委|教授|研究員|理事長|秘書長|執行長|律師|代表|部長|主委|首長|說明|報告|發言|質詢|宣讀)'
                       r'|(?:進行|處理|來看|看)?第?\s*' + _MNUM + r'\s*[案目項款]'
                       r'|進行[^，。]{0,6}?(?:詢答|報告|討論|質詢|處理|表決|宣讀)|繼續(?:開會|進行|處理|審查)'
                       r'|開始[^，。]{0,4}?(?:開會|詢答|進行|質詢|處理|協商|審查)|(?:開會|散會|休息))')
# 主席段中間的點名（同 segment_budget.CALL_LEG；不 import 那個模組，免得轉接層依賴切分器）
_CALL_NUM = r"[0-9０-９一二三四五六七八九十百零〇]+(?:[-－之][0-9０-９一二三四五六七八九十]+)?"
_CALL_IN = re.compile(r'請(?:登記)?(?:第\s*' + _CALL_NUM + r'\s*位)?[^。，]{0,8}?([一-鿿]{1,2}委員[一-鿿‧・ ]{1,10}|[一-鿿]{2,4}委員|[一-鿿]{2,4}召委)[^。]{0,6}(?:發言|質詢|詢問)')


def merge_broken(paras, stats):
    out = []
    for p in paras:
        q = out[-1] if out else None
        if (q and q["label"] == p["label"] and q["ivod"] == p["ivod"] and q["text"] and p["text"]
                and not _TERM_END.search(q["text"]) and p["start"] - q["end"] <= MERGE_MAX_GAP
                and not _NEXT_CUE.match(p["text"])
                and not (p["label"] == "主席" and _CALL_IN.search(p["text"]))):
            q = dict(q)
            out[-1] = q
            q["text"] += p["text"]
            q["end"] = max(q["end"], p["end"])
            stats["LLM 斷句合併"] += 1
            continue
        out.append(p)
    return out


def is_loop(text, n=6, ratio=0.3):
    """一段裡 6 字片段的種類數 / 片段總數 < 0.3 → 同一句在重複（「我希望大家能夠感受到我自己的生活」×30）。"""
    t = re.sub(r'[，。\s]', '', text)
    if len(t) < 60:
        return False
    grams = [t[i:i + n] for i in range(len(t) - n + 1)]
    return len(set(grams)) / len(grams) < ratio


CHAIR_HINT = re.compile(r'請(?:登記)?(?:第[\d一二三四五六七八九十]+位|最後一位|下一位)?[^，。]{1,12}?委員(?:[^，。]{0,4}?)(?:質詢|諮詢|發言|詢問)|詢答時間|現在開會|開始開會|現在休息|現在散會|繼續開會|'
                        r'進行(?:報告事項|討論事項|詢答|質詢)|議事錄(?:確定|暫不確定)|請議事人員|請主任秘書|委員請準備|'
                        r'有請(?:下一位)?[^，。]{1,8}委員|邀請下一位|下一位[^，。]{1,8}委員|謝謝[^，。]{1,8}委員的(?:質詢|發言|提問)|[^，。]{1,8}委員(?:進行)?詢答'
                        r'|請(?:先)?回座|[^，。]{2,4}不在[，,]?[^，。]{2,4}不在'
                        # 公聽會主席點專家學者（2026-12-14 公聽會-2026120178：召委被標成委員，點名句一句都沒算到）
                        r'|謝謝[^，。]{1,12}(?:教授|研究員|理事長|秘書長|執行長|律師)(?:的發言)?'
                        r'|(?:接下來|下一位)[^。]{0,8}(?:請|有請)[^，。]{1,24}(?:教授|研究員|理事長|秘書長|執行長|律師)')   # 2026-10-29：委員會主席的「請回座」、唱名「○○不在○○不在」（11-5-19-13 召委的程序句都被聽歪）


def infer_chair(paras):
    """pyannote 沒給 is_chair 的那一天（委員會的召委、11-6 以後）：講程序句的立委當主席。委員會常兩位召委輪流主持，
    所以程序句 ≥4 句、且達第一名三成以上的都算；委員自己會說的「請部長說明」「有無異議」不當依據。回傳認到的名字 list。"""
    import speakers as SPK
    c = collections.Counter()
    for p in paras:
        if SPK.role_of(p["label"]) == "legislator":
            c[p["label"]] += len(CHAIR_HINT.findall(p["text"]))
    if not c:
        return []
    top = c.most_common(1)[0][1]
    if top < 4:
        return []
    chairs = [k for k, v in c.items() if v >= 4 and v >= 0.3 * top]
    for p in paras:
        if p["label"] in chairs:
            p["label"] = "主席"
    return chairs


def day_paras(ivods):
    """一天的幾支影片 → 段落串 [{label, raw, text, start, end, ivod}]。幻聽段（HALLU 命中、或重複迴圈）丟掉並計數。"""
    paras = []
    for d in ivods:
        tr = d.get("transcript") or {}
        wx = [x for x in (tr.get("whisperx") or []) if not HALLU.search(x.get("text") or "")]
        DROPPED["幻聽句"] += len(tr.get("whisperx") or []) - len(wx)
        pieces = assign_speakers(wx, tr.get("pyannote") or [])
        for lab, raw, text, a, b in pieces:
            if paras and paras[-1]["ivod"] == d["IVOD_ID"] and paras[-1]["label"] == lab and paras[-1]["raw"] == raw:
                paras[-1]["text"] += "，" + text
                paras[-1]["end"] = b
            else:
                paras.append({"label": lab, "raw": raw, "text": text, "start": a, "end": b, "ivod": d["IVOD_ID"]})
    # pyannote 偶爾把 1 秒的碎片標給別人（「張副秘書長裕榮：根養。」夾在李貞秀的發言裡）：≤3 字、前後同一人的碎片併回前一段
    merged = []
    for i, p in enumerate(paras):
        core = re.sub(r'[，。\s]', '', p["text"])
        if (merged and i + 1 < len(paras) and len(core) <= 3 and merged[-1]["label"] == paras[i + 1]["label"]
                and merged[-1]["label"] != p["label"] and merged[-1]["ivod"] == p["ivod"]):
            merged[-1]["text"] += "，" + p["text"]; merged[-1]["end"] = p["end"]
            continue
        if merged and merged[-1]["label"] == p["label"] and merged[-1]["raw"] == p["raw"] and merged[-1]["ivod"] == p["ivod"]:
            merged[-1]["text"] += "，" + p["text"]; merged[-1]["end"] = p["end"]
            continue
        merged.append(dict(p))
    keep = []
    for p in merged:
        if is_loop(p["text"]):
            DROPPED["重複迴圈段"] += 1; continue
        keep.append(p)
    paras = keep
    for p in paras:
        p["text"] = re.sub(r'，+', '，', p["text"]).strip("，") + "。"
    has_chair_flag = any(p.get("is_chair") for d in ivods for p in ((d.get("transcript") or {}).get("pyannote") or []))
    if not has_chair_flag:
        who = infer_chair(paras)
        if who:
            DROPPED["主席由程序句推定"] = "、".join(who)
    return paras


FORUM_END = re.compile(r'國是論壇[^。]{0,20}(?:完畢|告一段落|結束)')


def region_of(text):
    """命中大段宣告、且命中處前後 10 字內沒有排除詞（「不處理臨時提案」「在進行討論事項之前」），就是這段的類型。
    不按標點切子句：ASR 長段常整段沒有標點。"""
    hits = []
    for name, rx in REGION_RULES:
        for m in rx.finditer(text[:160]):
            win = text[max(0, m.start() - 20):m.end() + 8]
            if not REGION_NOT.search(win):
                hits.append((m.start(), name))
    return min(hits)[1] if hits else None


def split_regions(paras):
    """依主席的大段宣告切 [(region_type, [paras])]。開場（第一個宣告之前）併進第一段。
    宣告句若在一段話的中間（3 月版長段、或規則層補了句號之後），把那一段在句界切成兩段，大段邊界才準。"""
    # 先把含宣告的主席段在句界拆開
    flat = []
    for p in paras:
        if p["label"] != "主席" or is_reader(p["raw"]):
            flat.append(p); continue
        sents = [x for x in re.split(r'(?<=。)', p["text"]) if x]
        j = next((k for k, sn in enumerate(sents) if region_of(sn)), None)
        if j is None or j == 0 or len(sents) < 2:
            flat.append(p); continue
        head, tail = "".join(sents[:j]), "".join(sents[j:])
        cut_t = p["start"] + (p["end"] - p["start"]) * len(head) / max(len(p["text"]), 1)
        flat.append({**p, "text": head, "end": cut_t})
        flat.append({**p, "text": tail, "start": cut_t})
    paras = flat
    # 國是論壇結束句跟休息後的開會在同一段（「…發言完畢…現在休息。好，我們現在請秘書長報告出席人數…」）：在「休息。」後拆開
    flat = []
    for p in paras:
        m = FORUM_END.search(p["text"]) if p["label"] == "主席" and not is_reader(p["raw"]) else None
        k = None
        if m:
            r = re.compile(r'休息[^。]{0,6}。').search(p["text"], m.end())
            k = r.end() if r else None
        if k is None or len(p["text"]) - k < 4:
            flat.append(p); continue
        head, tail = p["text"][:k], p["text"][k:]
        cut_t = p["start"] + (p["end"] - p["start"]) * len(head) / max(len(p["text"]), 1)
        flat.append({**p, "text": head, "end": cut_t})
        flat.append({**p, "text": tail, "start": cut_t})
    paras = flat
    cuts = []
    after_forum = None
    for i, p in enumerate(paras):
        chair = p["label"] == "主席" and not is_reader(p["raw"])
        r = region_of(p["text"][:160]) if chair else None
        if after_forum == i:
            # 國是論壇在主席宣告「國是論壇發言完畢…現在休息」就結束；休息後是開會（出席人數、議程），跟公報一樣歸到報告事項那份
            after_forum = None
            if cuts and cuts[-1][1] == "國是論壇" and r in (None, "國是論壇"):
                r = "報告事項"
        if chair and cuts and cuts[-1][1] == "國是論壇" and FORUM_END.search(p["text"]):
            after_forum = i + 1
        if not chair and r != "報告事項":
            continue                                  # 休息後第一段不一定是主席（「在場人員：好，我們現在開始開會」）
        if r and (not cuts or cuts[-1][1] != r):
            cuts.append((i, r))
            if os.environ.get("ASR_DEBUG"):
                print(f"    cut@{i} {hms(p['start'])} {r}: {p['text'][:70]}")
    if not cuts:
        return [("（無宣告）", paras)]
    out = []
    for (i, r), nxt in zip(cuts, cuts[1:] + [(len(paras), None)]):
        start = 0 if not out else i
        out.append((r, paras[start:nxt[0]]))
    return out


Q_CALL_STRICT = re.compile(r'請(?:登記)?(?:第[\d一二三四五六七八九十]+位|最後一位|下一位)?[^，。]{2,12}?委員(?:質詢|詢問)')


def recover_questioning(regions):
    """質詢日（會議事由）卻沒切出施政質詢大段（開場句沒進逐字稿、或掛在別人名下）：
    在最後一個大段裡找主席點名「請○○委員質詢」密集出現的起點（≥5 次、且起點不在該段前 10 段內），從那裡切成施政質詢。"""
    rtype, ps = regions[-1]
    idx = [i for i, p in enumerate(ps) if p["label"] == "主席" and Q_CALL_STRICT.search(p["text"])]
    if len(idx) < 3 or idx[0] < 10:
        return regions
    return regions[:-1] + [(rtype, ps[:idx[0]]), ("施政質詢", ps[idx[0]:])]


def hms(sec):
    sec = int(sec); return f"{sec // 3600:d}:{sec % 3600 // 60:02d}:{sec % 60:02d}"


def load_meet(meet_id):
    """會議資料讀本機 imports/meet/meet-data（API 格式，見 local_meet.py）。"""
    return local_meet.get(meet_id)


def build_pseudo_meet(meet_id, fix=False):
    """回傳 (假 meet dict, {假 lcidc: blocks})。假 lcidc = ASR_{日期}_{序號}，字串排序＝時間順序。
    fix=True：先過第 3 步規則層（asr_rules.fix_paragraphs）再切假文件。"""
    m = load_meet(meet_id)
    if not m:
        raise SystemExit(f"找不到 {meet_id}")
    agenda = []
    for x in m.get("議事網資料") or []:
        agenda += ((x.get("關係文書") or {}).get("議案") or [])
    disc_items = [re.sub(r'^[一二三四五六七八九十百]+、\s*', '', a.get("標題") or "") for a in agenda if a.get("類別") == "討論事項"]
    purpose = " ".join((x.get("會議事由") or "") for x in (m.get("會議資料") or []))
    docs, recs, regions_info, times = {}, [], [], {}
    fix_stats = collections.Counter()
    DROPPED.clear()
    q_day = bool(re.search(r'施政(?:方針|報告)[^。]{0,20}質詢|報告並備質詢|備質詢', purpose))
    for date, ivods in meet_ivods(meet_id).items():
        paras = day_paras(ivods)
        if fix:
            import asr_rules
            fix_stats.update(asr_rules.fix_paragraphs(paras, committee=not meet_id.startswith("院會"), laws=asr_rules.laws_of_meet(m)))
        ov = LLM_OVERRIDE.get((meet_id, date))
        if ov:
            heads = LLM_OVERRIDE_HEADS.get((meet_id, date))
            if LLM_OVERRIDE_N.get((meet_id, date)) not in (None, len(paras)) or (heads and heads != [p["text"][:20] for p in paras]):
                # 轉接層／規則層改過，段落對不齊，不套（要重新 export＋跑 LLM）
                fix_stats["LLM 段數不符"] += 1
            else:
                paras = merge_broken(apply_llm(paras, ov, fix_stats), fix_stats)
        regions = split_regions(paras)
        if q_day and not any(r == "施政質詢" for r, _ in regions):
            regions = recover_questioning(regions)
        for seq, (rtype, ps) in enumerate(regions, 1):
            lc = f"ASR_{date}_{seq:02d}"
            docs[lc] = [[f"{p['label']}：{p['text']}"] for p in ps]
            times[lc] = [(p["start"], p["end"], p["ivod"]) for p in ps]      # 每段的影片秒數（預覽網站用）
            regions_info.append({"lcidc": lc, "type": rtype, "date": date, "paras": len(ps),
                                 "start": hms(ps[0]["start"]) if ps else None, "end": hms(ps[-1]["end"]) if ps else None,
                                 "ivods": sorted({p["ivod"] for p in ps}),
                                 "head": ps[0]["text"][:60] if ps else ""})
            base = {"會議代碼": meet_id, "meetingDate": [date], "agenda_lcidc_ids": [lc]}
            if rtype == "討論事項":
                items = disc_items or ["（議事日程無討論事項）"]
                for t in items:
                    recs.append({**base, "content": "討論事項\n" + t})
            elif rtype == "施政質詢":
                # 會議事由寫「施政方針及施政報告繼續質詢」或「…專案報告並備質詢」，分類器自己會分總質詢／專案報告質詢
                body = purpose if re.search(r'質詢', purpose) else "行政院院長施政報告質詢"
                recs.append({**base, "content": "施政質詢\n" + body})
            elif rtype == "總統彈劾案":
                recs.append({**base, "content": "總統彈劾案事項\n" + purpose[:80]})
            elif rtype == "覆議案":
                recs.append({**base, "content": "覆議案之處理事項\n" + purpose[:80]})
            elif rtype == "復議案":
                recs.append({**base, "content": "臨時提案\n復議案"})
            elif rtype == "同意權行使":
                recs.append({**base, "content": "同意權之行使事項\n" + purpose[:80]})
            elif rtype == "（無宣告）":
                recs.append({**base, "content": "報告事項"})
            else:
                recs.append({**base, "content": rtype})
    pseudo = {"會議代碼": meet_id + ("@asr-fixed" if fix else "@asr"), "屆": m.get("屆"), "會期": m.get("會期"), "會次": m.get("會次"),
              "日期": sorted({r["meetingDate"][0] for r in recs}), "會議資料": m.get("會議資料"),
              "議事網資料": m.get("議事網資料"), "公報發言紀錄": recs, "_regions": regions_info, "_source": meet_id,
              "_fix_stats": dict(fix_stats), "_times": times, "_dropped": dict(DROPPED)}
    return pseudo, docs


Q_KINDS = {"國是論壇", "施政質詢", "專案報告質詢", "總預算案報告質詢"}


def relabel_q_sections(r):
    """質詢／國是論壇的 section 標題，改用那段裡實際在講話的立委（pyannote 的名字），不用主席點名句裡 ASR 聽到的字。
    段裡沒有立委發言的（主席自己的過場、官員段）維持原標題。回傳改了幾個。"""
    import speakers as SPK
    n = 0
    for x in r.get("sessions") or []:
        if x.get("kind") not in Q_KINDS:
            continue
        ps = x.get("_paras") or []
        for sec in x.get("sections") or []:
            if sec.get("kind") != "質詢" or sec.get("vote") or sec.get("filler"):
                continue
            c = collections.Counter(p["speaker"] for p in ps[sec.get("start", 0):sec.get("end", -1) + 1]
                                    if p.get("kind") == "say" and p.get("speaker") and SPK.role_of(p["speaker"]) == "legislator")
            if not c:
                continue
            who = c.most_common(1)[0][0]
            m = re.match(r'^([一-鿿]{1,2})委員([一-鿿]{1,3})', who)
            name = (m.group(1) + m.group(2) + "委員") if m else who
            if name != sec.get("name"):
                sec["title_from"] = sec.get("name")
                sec["name"] = name
                n += 1
    return n


_INSTALLED = {}


def install(pseudo, docs):
    """讓 segment_coarse(pseudo['會議代碼']) 讀到假文件。可重複呼叫（換場次）。"""
    if not _INSTALLED:
        _INSTALLED["blocks"], _INSTALLED["has_doc"], _INSTALLED["load"] = stages.blocks, stages.has_doc, SP.load
        stages.blocks = lambda lc: _INSTALLED["docs"].get(lc) if str(lc).startswith("ASR_") else _INSTALLED["blocks"](lc)
        stages.has_doc = lambda lc: (lc in _INSTALLED["docs"]) if str(lc).startswith("ASR_") else _INSTALLED["has_doc"](lc)
        SP.load = lambda mid: _INSTALLED["pseudo"] if mid == _INSTALLED["pseudo"]["會議代碼"] else _INSTALLED["load"](mid)
    _INSTALLED["pseudo"], _INSTALLED["docs"] = pseudo, docs


if __name__ == "__main__":
    if len(sys.argv) < 2:
        print(__doc__); sys.exit()
    mid = sys.argv[1]
    pseudo, docs = build_pseudo_meet(mid, fix="--fix" in sys.argv)
    if pseudo["_fix_stats"]:
        print("  規則層:", pseudo["_fix_stats"])
    print(f"== {mid}: {len(docs)} 份假文件、{len(pseudo['公報發言紀錄'])} 筆假紀錄")
    for r in pseudo["_regions"]:
        print(f"  {r['lcidc']}  {r['type']:<6} {r['start']}–{r['end']}  {r['paras']:>4} 段  ivod {r['ivods']}  ｜{r['head']}")
    for r in pseudo["公報發言紀錄"][:12]:
        print("  紀錄:", r["agenda_lcidc_ids"], (r["content"] or "").replace("\n", " ")[:60])
    if "--dump" in sys.argv:
        os.makedirs(PARA_DIR, exist_ok=True)
        for lc, bs in docs.items():
            with open(os.path.join(PARA_DIR, f"{mid}_{lc}.txt"), "w", encoding="utf-8") as f:
                f.write("\n".join(b[0] for b in bs))
        print("dumped to", PARA_DIR)
    # 說話者分布
    c = collections.Counter(b[0].split("：", 1)[0] for bs in docs.values() for b in bs)
    print("  段落發言人分布:", c.most_common(12))
