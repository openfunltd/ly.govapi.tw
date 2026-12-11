#!/usr/bin/env python3
"""常態掃描：公報發言索引有更新的會議就重跑切分，寫進 ES meet_section。排在 cron/3hr/meet.php 的 import-speech 之後。

怎麼判斷要不要重跑
  imports/gazette/speech-state/{lcidc}.json 記每份文件的 md5、parser 版本與所屬會議；
  本檔在 segment-state/{meet_id}.json 記上次切分時用到的文件 md5 與 segment_meet.VERSION。
  任一文件 md5 變了、版本變了、或這場還沒切過，就重跑；切不了的（會議種類沒有切分器、委員會非預算日）
  也記下來（status=skipped＋原因），版本不變就不再試。
  切出 0 段的記 status=empty，一天最多重試一次（切分器讀到的會議資料可能還沒有公報發言紀錄）。

快取
  切分器的 fetch() 把 API 回應永久存在 .cache/。清單查詢（/meets?、/gazette_agendas? 等）會隨新會議、新公報變動，
  永久快取會讓新會議一直讀到舊清單（院會-11-6-6 的公報發言紀錄在 11-24 的院會清單裡還是 0 筆，切出 0 段）。
  所以每輪開跑前清掉超過 3 小時的清單快取，以及這一輪要切的會議的 /meet/{id} 快取。

環境變數
  limit=N        這一輪最多處理幾場（預設 30；切分器抓 API 有節流，一場幾秒到兩分鐘）
  only_meet=…    只跑這場（忽略狀態）
  dry=1          只列出要跑的，不跑
"""
import datetime, glob, json, os, re, sys, time

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, HERE)

import lyapi_es
import segment_meet as SM

SPEECH_STATE = os.path.join(HERE, "..", "gazette", "speech-state")
STATE_DIR = os.path.join(HERE, "segment-state")
SUPPORTED = ("院會", "委員會", "聯席會議", "公聽會", "臨時會院會", "臨時會委員會", "臨時會聯席會議")  # 臨時會的 會議種類 和常會相同，切分器直接適用；全院委員會還沒接


def speech_docs_by_meet():
    """({meet_id: {lcidc: md5}}, {meet_id: 最近一次匯入時間})，從 speech-state 讀。"""
    out = {}
    imported = {}
    for f in glob.glob(os.path.join(SPEECH_STATE, "*.json")):
        try:
            st = json.load(open(f, encoding="utf-8"))
        except (OSError, ValueError):
            continue
        lcidc = os.path.basename(f)[:-5]
        for m in st.get("meets") or []:
            out.setdefault(m, {})[lcidc] = st.get("md5")
            if st.get("imported_at") and st["imported_at"] > imported.get(m, ""):
                imported[m] = st["imported_at"]
    return out, imported


def _ts(s):
    try:
        return datetime.datetime.fromisoformat(s).timestamp()
    except (TypeError, ValueError):
        return 0


def load_state(meet_id):
    p = os.path.join(STATE_DIR, f"{meet_id}.json")
    try:
        return json.load(open(p, encoding="utf-8"))
    except (OSError, ValueError):
        return None


def save_state(meet_id, state):
    os.makedirs(STATE_DIR, exist_ok=True)
    with open(os.path.join(STATE_DIR, f"{meet_id}.json"), "w", encoding="utf-8") as f:
        json.dump(state, f, ensure_ascii=False)


LIST_CACHE = ("_meets_", "_gazette_agendas_", "_ivods_", "_legislators_")
LIST_TTL = 3 * 3600


def purge_cache(meet_ids):
    """清掉過期的清單快取與這一輪要切的會議的 /meet/{id} 快取，切分器就會重抓。"""
    import plenary as PL
    now = time.time()
    n = 0
    for f in glob.glob(os.path.join(PL.CACHE, "_*.json")):
        b = os.path.basename(f)
        if b.startswith(LIST_CACHE) and now - os.path.getmtime(f) > LIST_TTL:
            os.remove(f)
            n += 1
    for mid in meet_ids:
        url = f"{PL.API}/meet/{mid}"
        f = os.path.join(PL.CACHE, re.sub(r'[^A-Za-z0-9_.-]', '_', url.replace(PL.API, "")) + ".json")
        if os.path.exists(f):
            os.remove(f)
            n += 1
    return n


def needs_run(meet_id, docs, state, imported_at=None):
    if not state:
        return "新會議"
    if state.get("status") == "empty" and time.time() - _ts(state.get("at")) > 86400:
        return "上次切出 0 段"
    if state.get("version") != SM.VERSION:
        return f"版本 {state.get('version')} → {SM.VERSION}"
    if state.get("docs") != docs:
        return "公報文件有更新"
    # 公報檔沒變但發言索引重匯過（GazetteSpeechParser 改版）：發言的順序可能變了，段的 發言起／迄 要重對
    if imported_at and _ts(imported_at) > _ts(state.get("at")):
        return "發言索引重匯過"
    return None


def main():
    limit = int(os.environ.get("limit") or 30)
    only = os.environ.get("only_meet")
    dry = bool(os.environ.get("dry"))
    by_meet, imported = speech_docs_by_meet()
    todo = []
    for meet_id, docs in sorted(by_meet.items()):
        if only and meet_id != only:
            continue
        if meet_id.startswith("dangtuan-") or meet_id.startswith("黨團協商-"):
            continue      # 黨團協商走 ppg 附件 PDF，切分器還沒接（見 README）
        if not meet_id.startswith(SUPPORTED):
            continue
        why = "指定" if only else needs_run(meet_id, docs, load_state(meet_id), imported.get(meet_id))
        if why:
            todo.append((meet_id, docs, why))
    print(f"要重跑 {len(todo)} 場（這一輪最多 {limit}）")
    if dry:
        for meet_id, docs, why in todo[:limit]:
            print(f"  {meet_id}: {why}（{len(docs)} 份文件）")
        return
    lyapi_es.ensure_index(SM.INDEX, SM.MAPPINGS)
    if todo:
        print(f"清掉 {purge_cache([t[0] for t in todo[:limit]])} 個過期快取")
    done = 0
    for meet_id, docs, why in todo:
        if done >= limit:
            break
        now = datetime.datetime.now().astimezone().isoformat()
        try:
            out, err = SM.run_meet(meet_id)
        except Exception as e:      # 切分器對某一場炸掉不要擋住整輪；記下來下次版本變了再試
            out, err = None, f"{meet_id}: 例外 {type(e).__name__}: {str(e)[:200]}"
        if err:
            print("skip", err, file=sys.stderr)
            save_state(meet_id, {"version": SM.VERSION, "docs": docs, "status": "skipped", "reason": err, "at": now})
            done += 1
            continue
        os.makedirs(SM.OUT_DIR, exist_ok=True)
        with open(os.path.join(SM.OUT_DIR, f"{meet_id}.json"), "w", encoding="utf-8") as f:
            json.dump(out, f, ensure_ascii=False, indent=1)
        lyapi_es.delete_by_query(SM.INDEX, {"term": {"meet_id": meet_id}})
        for d in out["sections"]:
            d["updated_at"] = now
        errs = lyapi_es.bulk(SM.INDEX, out["sections"], refresh=True)
        print(f"{why}: {SM.summarize(out)}" + (f"，ES 錯誤 {errs}" if errs else ""))
        if not errs:
            save_state(meet_id, {"version": SM.VERSION, "docs": docs, "status": "ok" if out["sections"] else "empty", "sections": len(out["sections"]), "at": now})
        done += 1
    print(f"done: {done} 場")


if __name__ == "__main__":
    main()
