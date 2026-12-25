#!/usr/bin/env python3
"""還沒有公報的會議日，把 AI 版的逐字稿一則發言一筆寫進 speech_ai index，讓 LYAPI /speeches?包含AI=1 搜得到。

以「會議代碼＋日期」為單位，每一天只放一種來源（優先順序：公報 ＞ AI 修正 ＞ AI 轉錄）：
  - speech index（公報發言）已經有這天的發言 → speech_ai 不放這天（有的話刪掉）
  - 沒有公報、meet_ai_transcript 有這場會議的終結版（取編號最大的，跟 lymeet 預設顯示的同一版）且有這天的段落 → 放終結版
  - 都沒有 → 放 AI 轉錄：這天 Full 影片的 whisperx 句子配 pyannote 語者，連續同一語者併成一則（跟 lymeet 的 AI 轉錄版
    TranscriptHelper::build 同一套），名字用 pyannote 的 speaker_name，沒有的用同一天委員 Clip 的時間推定
speech_ai 只存每一天「現行」的那一版：換成更優先的來源時，舊的直接刪掉（各版本完整保存在 meet_ai_transcript）。
公報的 speech index 完全不動，直接讀 speech index 的匯入程式（段落切分、時間對齊、資料狀態…）不受影響。

欄位跟 speech index 相同（LYAPI 的 Speech 型別直接共用欄位對照），另加：
  source       來源：AI修正／AI轉錄
  ai_version   AI 版本：終結版-N／原始（AI 轉錄）
  video.end    這則發言結束的影片秒數
發言編號＝ai-{IVOD_ID}-{開始秒數}，跟 lymeet 會議頁的錨點同一套（AI 修正版同一秒有兩則時加 -2、-3，跟 lymeet 一樣）。
公報才有的欄位（文件編號、公報頁碼、質詢輪次…）不填。

狀態存 .cache/ai-speech-state.json（{會議代碼|日期: 這天現在放的版本簽章}），簽章沒變的日子跳過，所以可以常跑。

用法
  .venv/bin/python index-ai-speech.py --since 2026-01-01            # 2026 年起的會議日
  .venv/bin/python index-ai-speech.py --meet 委員會-11-6-15-10       # 只跑一場
  .venv/bin/python index-ai-speech.py --since 2026-01-01 --dry      # 只印每天會放什麼，不寫 ES
  --force：不管簽章，全部重寫
  --quiet：每天都沒變時什麼都不印（cron/5min/ai-speech.php 用）
"""
import argparse, collections, datetime, json, os, re, sys, time

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, HERE)
import lyapi_es as E
import ivod_to_paras as T
import local_meet

INDEX = "speech_ai"
STATE = os.path.join(HERE, ".cache", "ai-speech-state.json")

KW, INT = {"type": "keyword"}, {"type": "integer"}
MAPPINGS = {"properties": {
    "id": KW, "lcidc_id": KW, "meet_id": KW, "meet_type": KW, "term": INT, "sessionPeriod": INT, "committees": INT,
    "date": {"type": "date"}, "seq": INT, "kind": KW,
    "section": {"type": "text", "fields": {"keyword": {"type": "keyword", "ignore_above": 256}}},
    "speaker_raw": KW, "speaker_name": KW, "speaker_role": KW, "speaker_title": KW, "speaker_org": KW,
    "text": {"type": "text"}, "chars": INT, "time_start": {"type": "date"}, "time_source": KW,
    "video": {"properties": {"ivod_id": INT, "offset": INT, "end": INT}},
    "source": KW, "ai_version": KW, "imported_at": {"type": "date"},
}}

# ── 發言者：跟 lymeet TranscriptHelper::roleOf／cleanName 同一套 ──
OFFICIAL_TITLES = ('部長|次長|署長|局長|司長|處長|院長|秘書長|主任委員|主委|主計長|總裁|總長|司令|執行長|董事長|總經理|主任|組長|科長|'
                   '參事|顧問|委員長|人事長|審計長|參謀長|代表|教授|理事長|律師|醫師|檢察長|廳長|館長|校長')
INDIGENOUS = r"(?:[A-Za-z][A-Za-z‧·．'\- 　]*[A-Za-z])?"


def strip_note(raw):
    return re.sub(r'[（(].*$', '', str(raw or '')).strip()


# Python re 不認 \p{Han}，換成 CJK 範圍
_HAN = r'[\u3400-\u9fff\uf900-\ufaff]'


def _han(p):
    return p.replace(r'\p{Han}', _HAN)


def role_of(raw, is_chair=False, org=None):
    if is_chair:
        return "主席"
    raw = strip_note(raw)
    if (not org and re.match(_han(r'^(.{1,2}委員\p{Han}{1,3}' + INDIGENOUS + r'|\p{Han}{2,4}' + INDIGENOUS + r'委員)$'), raw)
            and not re.search(r'(主任|副主任|代理主任)委員', raw)):
        return "委員"
    if org or "委員" in raw or re.search(OFFICIAL_TITLES, raw):
        return "官員"
    return "其他"


def clean_name(raw):
    raw = strip_note(raw)
    m = re.match(r'^(.{1,2})委員(.+)$', raw)
    if m:
        return m.group(1) + m.group(2)
    m = re.match(_han(r'^(\p{Han}{2,4}' + INDIGENOUS + r')委員$'), raw)
    if m:
        return m.group(1)
    m = re.match(r'^(.{1,3}?)副?(?:' + OFFICIAL_TITLES + r')(.{1,8})$', raw)
    if m:
        return m.group(1) + m.group(2)
    return raw


def iso_at(start_iso, sec):
    try:
        t = datetime.datetime.fromisoformat(start_iso) + datetime.timedelta(seconds=float(sec))
        return t.isoformat()
    except Exception:
        return None


# ── 資料來源 ──

def gazette_days(since, meet=None):
    """speech index（公報）裡有發言的 (會議代碼, 日期)"""
    must = [{"range": {"date": {"gte": since}}}]
    if meet:
        must.append({"term": {"meet_id": meet}})
    have, after = set(), None
    while True:
        comp = {"size": 5000, "sources": [{"m": {"terms": {"field": "meet_id"}}},
                                           {"d": {"date_histogram": {"field": "date", "calendar_interval": "day", "format": "yyyy-MM-dd"}}}]}
        if after:
            comp["after"] = after
        agg = E.search("speech", {"size": 0, "query": {"bool": {"must": must}}, "aggs": {"x": {"composite": comp}}})["aggregations"]["x"]
        for b in agg["buckets"]:
            have.add((b["key"]["m"], b["key"]["d"]))
        after = agg.get("after_key")
        if not agg["buckets"] or not after:
            return have


def final_versions(meet=None):
    """{會議代碼: (版本, 更新時間)}：每場會議編號最大的終結版"""
    q = {"bool": {"must": [{"prefix": {"version": "終結版-"}}] + ([{"term": {"meet_id": meet}}] if meet else [])}}
    hits = E.scroll_all("meet_ai_transcript", {"query": q, "_source": ["meet_id", "version", "updated_at"], "sort": [{"id": "asc"}]})
    best = {}
    for h in hits:
        s = h["_source"]
        n = int(re.sub(r'\D', '', s["version"]) or 0)
        if s["meet_id"] not in best or n > best[s["meet_id"]][0]:
            best[s["meet_id"]] = (n, s["version"], s.get("updated_at"))
    return {k: (v[1], v[2]) for k, v in best.items()}


_av_cache = {}


def final_paragraphs(meet_id, version):
    key = (meet_id, version)
    if key not in _av_cache:
        r = E.search("meet_ai_transcript", {"size": 1, "query": {"term": {"id": f"{meet_id}|{version}"}}, "_source": ["paragraphs"]})
        hits = r["hits"]["hits"]
        _av_cache.clear()
        _av_cache[key] = hits[0]["_source"].get("paragraphs") or [] if hits else []
    return _av_cache[key]


def ivod_days(since, meet=None):
    """有 AI 逐字稿的 Full 影片：{(會議代碼, 日期): [IVOD_ID…]}；Clip：{(會議代碼, 日期): [IVOD_ID…]}"""
    full, clip = collections.defaultdict(list), collections.defaultdict(list)
    for iid, (mt, mid, typ, date, wx) in T.ivod_index().items():
        if not mid or not date or date < since or (meet and mid != meet):
            continue
        # iid 是 IVOD 代碼（full-…／clip-…）；這裡依種類分開放，存數字（speech_ai 的 video.ivod_id、ai-{編號}-{秒} 只有 Full）
        if typ == "Full" and wx:
            full[(mid, date)].append(int(iid.split("-")[-1]))
        elif typ == "Clip":
            clip[(mid, date)].append(int(iid.split("-")[-1]))
    return full, clip


def raw_ivod(iid, typ="full"):
    """iid：IVOD 編號（數字），typ：full／clip（本地檔名是 IVOD 代碼）"""
    try:
        return json.load(open(os.path.join(T.IVOD_DATA, f"{typ}-{iid}.json"), encoding="utf-8"))
    except Exception:
        return None


# ── 兩種 AI 來源 → 發言 ──

def rows_final(meet_id, date, version):
    """終結版這一天的段落 → 發言。錨點跟 lymeet MeetHelper::aiVersion 一樣：整場依段落順序，同一秒第二則起加 -2、-3"""
    used = collections.Counter()
    out = []
    for p in final_paragraphs(meet_id, version):
        key = f"ai-{int(p.get('ivod_id') or 0)}-{int(p.get('start') or 0)}"
        used[key] += 1
        if used[key] > 1:
            key += f"-{used[key]}"
        if p.get("date") != date:
            continue
        raw = (p.get("speaker") or "").strip()
        if raw == "主席":
            name, role = "主席", "主席"
        elif role_of(raw) == "委員":
            name, role = clean_name(raw), "委員"
        elif raw in ("在場人員", "宣讀人員", ""):
            name, role = raw or "在場人員", "其他"
        else:
            name, role = clean_name(raw), "官員"     # 「劉部長世芳」→「劉世芳」，跟公報 speech 的 發言者 一樣
        out.append({"id": key, "speaker_raw": raw, "speaker_name": name, "speaker_role": role, "text": p.get("text") or "",
                    "ivod_id": int(p.get("ivod_id") or 0), "start": float(p.get("start") or 0), "end": float(p.get("end") or 0)})
    return out


def rows_asr(full_ids, clip_ids):
    """AI 轉錄：跟 lymeet TranscriptHelper::build 同一套（句子配重疊最多的 pyannote 語者，連續同一語者併一則）"""
    clips = [c for c in (raw_ivod(i, "clip") for i in clip_ids) if c]
    out = []
    for iid in sorted(full_ids):
        d = raw_ivod(iid)
        if not d:
            continue
        tr = d.get("transcript") or {}
        wx = sorted(tr.get("whisperx") or [], key=lambda s: s["start"])
        py = sorted(tr.get("pyannote") or [], key=lambda s: s["start"])
        names = {}
        for seg in py:
            if seg.get("speaker_name") and seg["speaker"] not in names:
                names[seg["speaker"]] = (clean_name(seg["speaker_name"]), role_of(seg["speaker_name"], bool(seg.get("is_chair")), seg.get("speaker_org")),
                                         seg.get("speaker_title"), seg.get("speaker_org"), seg["speaker_name"])
        try:
            full_start = datetime.datetime.fromisoformat(d["start_time"]).timestamp()
        except Exception:
            full_start = None
        dur = float(d.get("duration") or 0)
        if full_start:
            for c in clips:
                try:
                    cs = datetime.datetime.fromisoformat(c["start_time"]).timestamp() - full_start
                    ce = datetime.datetime.fromisoformat(c["end_time"]).timestamp() - full_start
                except Exception:
                    continue
                nm = (c.get("委員名稱") or "").replace(" ", "")
                if ce <= 0 or cs >= dur or ce <= cs or nm in ("", "完整會議"):
                    continue
                tally = collections.Counter()
                for seg in py:
                    o = min(seg["end"], ce) - max(seg["start"], cs)
                    if o > 0:
                        tally[seg["speaker"]] += o
                if not tally:
                    continue
                top, amount = tally.most_common(1)[0]
                if amount >= 0.3 * (ce - cs) and top not in names:
                    names[top] = (nm, "委員", None, None, nm)
        # 句子配語者
        sents, j = [], 0
        for s in wx:
            while j < len(py) and py[j]["end"] < s["start"]:
                j += 1
            best, bo = None, 0
            k = j
            while k < len(py) and py[k]["start"] < s["end"]:
                o = min(py[k]["end"], s["end"]) - max(py[k]["start"], s["start"])
                if o > bo:
                    bo, best = o, py[k]["speaker"]
                k += 1
            t = (s.get("text") or "").strip()
            if t:
                sents.append((float(s["start"]), float(s["end"]), t, best))
        cur = None
        for a, b, t, spk in sents:
            if not cur or cur["spk"] != spk:
                if cur:
                    out.append(cur)
                nm = names.get(spk)
                cur = {"spk": spk, "ivod_id": iid, "start": a, "end": b, "texts": [],
                       "speaker_raw": nm[4] if nm else None, "speaker_name": nm[0] if nm else None,
                       "speaker_role": nm[1] if nm else "待確認", "speaker_title": nm[2] if nm else None, "speaker_org": nm[3] if nm else None,
                       "start_iso": d.get("start_time")}
            cur["texts"].append(t)
            cur["end"] = b
        if cur:
            out.append(cur)
    rows, used = [], collections.Counter()
    for r in out:
        key = f"ai-{r['ivod_id']}-{int(r['start'])}"
        used[key] += 1
        rows.append({"id": key if used[key] == 1 else f"{key}-{used[key]}", "speaker_raw": r["speaker_raw"], "speaker_name": r["speaker_name"],
                     "speaker_role": r["speaker_role"], "speaker_title": r["speaker_title"], "speaker_org": r["speaker_org"],
                     "text": " ".join(r["texts"]), "ivod_id": r["ivod_id"], "start": r["start"], "end": r["end"], "start_iso": r["start_iso"]})
    return rows


_OFFICIAL_INFO = None


def official_info():
    """公報寫法 → (職稱, 機關)：公報發言裡同一個寫法（劉部長世芳）最近一次的 發言者職稱、發言者機關。
    AI 版的說話者標籤是公報寫法但沒有職稱機關，用這個補（第 11 屆起，一次約 3 秒）"""
    global _OFFICIAL_INFO
    if _OFFICIAL_INFO is not None:
        return _OFFICIAL_INFO
    m, after = {}, None
    while True:
        comp = {"size": 1000, "sources": [{"r": {"terms": {"field": "speaker_raw"}}}]}
        if after:
            comp["after"] = after
        agg = E.search("speech", {"size": 0, "query": {"bool": {"filter": [{"exists": {"field": "speaker_org"}}, {"range": {"date": {"gte": "2024-02-01"}}}]}},
                                  "aggs": {"x": {"composite": comp, "aggs": {"h": {"top_hits": {"size": 1, "sort": [{"date": "desc"}], "_source": ["speaker_title", "speaker_org"]}}}}}})["aggregations"]["x"]
        for b in agg["buckets"]:
            src = b["h"]["hits"]["hits"][0]["_source"]
            m[b["key"]["r"]] = (src.get("speaker_title"), src.get("speaker_org"))
        after = agg.get("after_key")
        if not agg["buckets"] or not after:
            break
    _OFFICIAL_INFO = m
    return m


def to_docs(meet, date, source, version, rows, starts):
    now = datetime.datetime.now(datetime.timezone(datetime.timedelta(hours=8))).isoformat(timespec="seconds")
    docs = []
    for i, r in enumerate(rows, 1):
        st = r.get("start_iso") or starts.get(r["ivod_id"])
        if r.get("speaker_role") == "官員" and not r.get("speaker_org") and r.get("speaker_raw") in official_info():
            r["speaker_title"], r["speaker_org"] = official_info()[r["speaker_raw"]]
        docs.append({
            "id": r["id"], "meet_id": meet["會議代碼"], "meet_type": meet.get("會議種類"), "term": meet.get("屆"),
            "sessionPeriod": meet.get("會期"), "committees": [int(x) for x in (meet.get("委員會代號") or [])],
            "date": date, "seq": i, "kind": "發言",
            "speaker_raw": r.get("speaker_raw"), "speaker_name": r.get("speaker_name"), "speaker_role": r.get("speaker_role"),
            "speaker_title": r.get("speaker_title"), "speaker_org": r.get("speaker_org"),
            "text": r["text"], "chars": len(r["text"]),
            "time_start": iso_at(st, r["start"]) if st else None, "time_source": "ai-transcript",
            "video": {"ivod_id": r["ivod_id"], "offset": int(r["start"]), "end": int(r["end"])},
            "source": source, "ai_version": version, "imported_at": now,
        })
    return docs


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("--since", default="2026-01-01")
    ap.add_argument("--meet")
    ap.add_argument("--dry", action="store_true")
    ap.add_argument("--force", action="store_true")
    ap.add_argument("--quiet", action="store_true", help="每天都沒變時不印結尾統計（cron 用）")
    a = ap.parse_args()

    try:
        state = json.load(open(STATE, encoding="utf-8"))
    except Exception:
        state = {}
    if not a.dry:
        E.ensure_index(INDEX, MAPPINGS)

    full, clip = ivod_days(a.since, a.meet)
    have = gazette_days(a.since, a.meet)
    finals = final_versions(a.meet)
    # 公報發言的日期偶爾跟會議、影片差一天（委員會-11-5-35-4：會議與影片 2026-03-19，公報發言記 03-18）：
    # 這場會議的公報有對不到任何影片日期的日子，就當整場都有公報，不放 AI 版，免得同一場會議出現兩種來源
    vdays, gdays = collections.defaultdict(set), collections.defaultdict(set)
    for (mid, date) in full:
        vdays[mid].add(date)
    for (mid, date) in have:
        gdays[mid].add(date)
    whole = {mid for mid in gdays if gdays[mid] - vdays.get(mid, set())}
    plan = {}
    for (mid, date), ids in sorted(full.items()):
        if (mid, date) in have or mid in whole:
            plan[f"{mid}|{date}"] = None
            continue
        fv = finals.get(mid)
        if fv and any(p.get("date") == date for p in final_paragraphs(mid, fv[0])):
            plan[f"{mid}|{date}"] = ("AI修正", fv[0], f"{fv[0]}@{fv[1]}")
        else:
            mt = max(os.path.getmtime(os.path.join(T.IVOD_DATA, f)) for f in [f"full-{i}.json" for i in ids] + [f"clip-{i}.json" for i in clip.get((mid, date), [])])
            plan[f"{mid}|{date}"] = ("AI轉錄", "原始", f"原始@{sorted(ids)}@{int(mt)}")
    # 之前放過、這次範圍內已經不在清單上的（會議代碼改了、影片下架）也要清掉
    for k in list(state):
        mid, date = k.split("|")
        if date >= a.since and (not a.meet or mid == a.meet) and k not in plan:
            plan[k] = None

    cnt = collections.Counter()
    t0 = time.time()
    for k, p in sorted(plan.items()):
        mid, date = k.split("|")
        sig = p[2] if p else None
        if not a.force and state.get(k) == sig:
            cnt["沒變"] += 1
            continue
        if p is None:
            cnt["有公報"] += 1
            if a.dry:
                if state.get(k):
                    print(f"{k}: 有公報，刪掉 AI 版")
                continue
            if state.get(k) is not None or a.force:
                E.delete_by_query(INDEX, {"bool": {"must": [{"term": {"meet_id": mid}}, {"term": {"date": date}}]}}, refresh=False)
            state.pop(k, None)
            continue
        source, version, _ = p
        meet = local_meet.get(mid) or {"會議代碼": mid}
        meet.setdefault("會議代碼", mid)
        if source == "AI修正":
            rows = rows_final(mid, date, version)
        else:
            rows = rows_asr(full[(mid, date)], clip.get((mid, date), []))
        starts = {}
        for r in rows:
            if r["ivod_id"] not in starts:
                d = raw_ivod(r["ivod_id"]) or {}
                starts[r["ivod_id"]] = d.get("start_time")
        docs = to_docs(meet, date, source, version, rows, starts)
        cnt[source] += 1
        cnt[source + "發言"] += len(docs)
        if a.dry:
            print(f"{k}: {source} {version} {len(docs)} 則")
            continue
        E.delete_by_query(INDEX, {"bool": {"must": [{"term": {"meet_id": mid}}, {"term": {"date": date}}]}}, refresh=False)
        err = 0
        for i in range(0, len(docs), 500):
            err += E.bulk(INDEX, docs[i:i + 500])
        if err:
            print(f"{k}: 寫入錯誤 {err} 筆，下次重跑", file=sys.stderr)
            continue
        state[k] = sig
        print(f"{k}: {source} {version} {len(docs)} 則", flush=True)
        if len(state) % 20 == 0:
            json.dump(state, open(STATE + ".tmp", "w", encoding="utf-8"), ensure_ascii=False)
            os.replace(STATE + ".tmp", STATE)
    if not a.dry:
        os.makedirs(os.path.dirname(STATE), exist_ok=True)
        json.dump(state, open(STATE + ".tmp", "w", encoding="utf-8"), ensure_ascii=False)
        os.replace(STATE + ".tmp", STATE)
    if not (a.quiet and set(cnt) <= {"沒變"}):
        print(f"完成 {time.time() - t0:.0f} 秒：", dict(cnt))


if __name__ == "__main__":
    main()
