#!/usr/bin/env python3
"""AI 逐字稿版的段落：IVOD 的 whisperx＋pyannote 逐字稿經轉接層（ivod_to_paras.py）、規則層（asr_rules.py）、
之後的 LLM 整理層，走跟公報版同一套切分器，每個處理階段各存一個版本，不互相覆蓋。

來源是 research-ly-meet 的產品二「AI 逐字稿暫代版」（findings/asr/，James 2026-10～11），
ivod_to_paras.py、asr_rules.py、asr_committee.py（原 asr_baseline_committee.py）從那邊搬來，只改了資料路徑：
IVOD 讀本機 imports/ivod/ivod-data，會議讀本機 imports/meet/meet-data（local_meet.py）。

版本（VERSIONS）：每個版本一份文件，id＝{會議代碼}|{版本}。規則或轉接層改了就換版本名稱（例 規則層-2），
舊版本留著，網頁上可以切換比較。同一個版本重跑才覆蓋。

輸出（一場會議一個版本一份）：
  paragraphs：逐字稿段落 [{seq, lcidc_id, date, speaker, speaker_raw, text, ivod_id, start, end}]
              seq 從 1 起、整場連號；lcidc_id 是轉接層的假文件（ASR_{日期}_{序號}）
  sections：跟 meet_section 同欄位（session_no、section_no、name、unit_kind…），
            lcidc_id／seqs 指向上面的 paragraphs，不是公報 /speeches
  stats：規則層改了幾處、丟掉的幻聽句、主席是否由程序句推定…

用法
  .venv/bin/python asr_segment.py 院會-11-6-6 [委員會-11-6-36-9 …]            # 寫 asr-section/{會議代碼}/{版本}.json
  .venv/bin/python asr_segment.py 院會-11-6-6 --versions 規則層-1 --index       # 只跑某版本，並寫進 ES
"""
import argparse, collections, datetime, json, os, re, sys

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, HERE)

import lyapi_es
import segment_meet as SM          # 先 import：它會把 stages／plenary 的 fetch 接到本機資料
import ivod_to_paras as T
import segment_plenary as SP
import segment_budget as SB
import asr_committee as C

OUT_DIR = os.path.join(HERE, "asr-section")
INDEX = "meet_ai_transcript"
SOURCE = "research-ly-meet findings/asr 93b0034 (2026-11-23)"

# 版本名稱 → 說明。名稱裡的數字是這個階段的規則版本，規則改了就加一個新的，舊的保留。
VERSIONS = collections.OrderedDict([
    ("原始-1", {"fix": False, "label": "原始 AI 逐字稿：whisperx 文字＋pyannote 語者，轉接層只合段、補句號，不改字"}),
    ("規則層-1", {"fix": True, "label": "規則層：簡轉繁、程序詞封閉替換、主席句補句界、點名人名拼音比對等 12 組規則（asr_rules.py），不用 LLM"}),
    ("終結版-1", {"fix": True, "llm": "終結版-1",
                 "label": "AI 終結版：規則層之後交給 LLM（asr-llm-skill/終結版-1.md）修錯字、改說話者、換人處拆段、對照議事日程修宣讀、刪幻聽，再切段落；只有跑過 LLM 的日期有整理"}),
    ("終結版-2", {"fix": True, "llm": "終結版-2",
                 "label": "AI 終結版-2：同終結版-1，讀音不近的詞在上下文、列席官員、當天議題都確定合理時也可以換（asr-llm-skill/終結版-2.md）"}),
    ("終結版-3", {"fix": True, "llm": "終結版-3",
                 "label": "AI 終結版-3：同終結版-2，審總預算案的會議另給「本日預算科目」名單（OpenBudget 預算書的目、節、分支計畫、計畫名稱、用途別；budget_terms.py），科目名稱照預算書寫法修（asr-llm-skill/終結版-3.md）"}),
])

MAPPINGS = {
    "properties": {
        "id": {"type": "keyword"},
        "meet_id": {"type": "keyword"},
        "meet_type": {"type": "keyword"},
        "term": {"type": "integer"},
        "dates": {"type": "date"},
        "version": {"type": "keyword"},
        "version_label": {"type": "text"},
        "segmenter": {"type": "keyword"},
        "source": {"type": "keyword"},
        "ivod_ids": {"type": "integer"},
        "paragraph_count": {"type": "integer"},
        "section_count": {"type": "integer"},
        "updated_at": {"type": "date"},
        # 段落與切分整包存、不建索引：只照會議拿，不拿來搜尋
        "paragraphs": {"type": "object", "enabled": False},
        "sections": {"type": "object", "enabled": False},
        "stats": {"type": "object", "enabled": False},
    }
}


class AsrSeqMap:
    """給 segment_meet.build_docs 用：(假文件, 段落序) → 整場連號 seq。"""

    def __init__(self, docs, times):
        self.seq_of, self.rows = {}, {}
        n = 0
        for lc in sorted(docs):
            for i, (block,) in enumerate(docs[lc]):
                n += 1
                speaker, _, text = block.partition("：")
                st, en, iv = times[lc][i]
                self.seq_of[(lc, i)] = n
                self.rows[n] = {"seq": n, "lcidc_id": lc, "date": lc.split("_")[1], "speaker": speaker, "text": text,
                                "ivod_id": iv, "start": round(st, 2), "end": round(en, 2)}

    def seq(self, lcidc, block_idx, text=None):
        return self.seq_of.get((lcidc, block_idx))

    def doc(self, lcidc, seq):
        r = self.rows.get(seq)
        return {"speaker_raw": r["speaker"], "text": r["text"]} if r else None


def _committee_sessions(meet_id, m, docs):
    """委員會：一天的假文件接成一串，走 asr_committee.segment_day（James 的容錯版），轉成 segment_meet 的統一格式。"""
    orgs = SB.org_names(m)
    by_date = collections.defaultdict(list)
    for lc in docs:
        by_date[lc.split("_")[1]].append(lc)
    days = []
    for date, lcs in sorted(by_date.items()):
        ps = []
        for lc in sorted(lcs):
            ps += SB.paragraphs(lc)
        days.append({"date": date, "lcidc": lcs[0], "paras": ps, "buckets": [], "sessions": C.segment_day(ps, [], orgs, asr=True)})
    return SM.from_budget({"days": days})


def _caucus_sessions(m, docs):
    """黨團協商：公報版 segment_caucus.cut_sections（開場／點名／換題／宣讀結論）直接吃 AI 段落 [(序, 發言者, 內文)]；
    一天一份紀錄。"""
    import segment_caucus as SC
    by_date = collections.defaultdict(list)
    for lc in sorted(docs):
        by_date[lc.split("_")[1]].append(lc)
    topic = re.sub(r'\s+', ' ', ((m.get("會議資料") or [{}])[0].get("會議事由") or "")).strip()
    sessions = []
    for date, lcs in sorted(by_date.items()):
        body, refs = [], []
        for lc in lcs:
            for i, (block,) in enumerate(docs[lc]):
                who, _, text = block.partition("：")
                body.append((len(body), who, text))
                refs.append((lc, i))
        secs = []
        for sec in SC.cut_sections(body):
            secs.append({"type": SC.SEC_TYPE.get(sec["kind"], sec["kind"]), "name": sec["name"], "tags": list(sec.get("tags", [])),
                         "vote": None, "unit_kind": SM.unit_kind("黨團協商", "", sec["kind"], sec["name"]),
                         "refs": refs[sec["start"]:sec["end"] + 1]})
        sessions.append({"name": topic[:80], "kind": "紀錄", "tags": [], "note": "", "date": date, "meet_id": m.get("會議代碼"),
                         "sections": secs})
    return "黨團協商", sessions, {"notes": []}


def build(meet_id, version):
    cfg = VERSIONS[version]
    m = T.load_meet(meet_id)
    if not m:
        return None, f"{meet_id}: 本機沒有會議資料"
    meet_type = m.get("會議種類") or ""
    T.LLM_OVERRIDE.clear(); T.LLM_OVERRIDE_N.clear(); T.LLM_OVERRIDE_MODEL.clear(); T.LLM_OVERRIDE_HEADS.clear()
    llm_dates = None
    if cfg.get("llm"):
        import asr_llm
        llm_dates = asr_llm.load(meet_id, cfg["llm"])
        if not llm_dates:
            return None, f"{meet_id}: 還沒有 {cfg['llm']} 的 LLM 整理結果（asr_llm.py export／assemble）"
    pseudo, docs = T.build_pseudo_meet(meet_id, fix=cfg["fix"])
    if not docs:
        return None, f"{meet_id}: 沒有 Full 影片的 AI 逐字稿"
    T.install(pseudo, docs)
    if meet_type in ("院會", "臨時會院會"):
        r = SP.segment_coarse(pseudo["會議代碼"], keep_paras=True)
        T.relabel_q_sections(r)
        segmenter, sessions, extra = SM.from_plenary(r)
    elif meet_type in ("委員會", "聯席會議", "臨時會委員會", "臨時會聯席會議"):
        segmenter, sessions, extra = _committee_sessions(meet_id, m, docs)
        segmenter = "委員會"
    elif meet_type == "黨團協商":
        segmenter, sessions, extra = _caucus_sessions(m, docs)
    elif meet_type == "公聽會":
        # 公聽會：同公報版 segment_hearing 的 C 模式（階段 → 被點名發言的人），假文件當公報文件
        import segment_hearing as SHg
        lcs = sorted(docs)
        secs, _atts = SHg.sections(SHg.paragraphs(lcs), asr=True)
        segmenter, sessions, extra = SM.from_hearing({"docs": lcs, "note": "", "sections": secs, "attachments": [],
                                                      "C": SHg.sessions_role(secs, False)})
    else:
        return None, f"{meet_id}: 會議種類「{meet_type}」還沒有 AI 版切分"
    seqmap = AsrSeqMap(docs, pseudo["_times"])
    doc_dates = {lc: lc.split("_")[1] for lc in docs}
    sections = SM.build_docs(meet_id, meet_type, segmenter, sessions, seqmap, doc_dates, term=m.get("屆"))
    for s in sections:
        s["segmenter_version"] = f"{version}/{SOURCE}"
    paragraphs = [seqmap.rows[k] for k in sorted(seqmap.rows)]
    # 原始語者標籤（pyannote 的 SPEAKER_xx 或名字），轉接層段落有記
    stats = dict(pseudo.get("_fix_stats") or {})
    stats.update({f"轉接層：{k}": v for k, v in (pseudo.get("_dropped") or {}).items()})
    if llm_dates is not None:
        stats["LLM 整理日期"] = llm_dates
    now = datetime.datetime.now().astimezone().isoformat(timespec="seconds")
    return {
        "id": f"{meet_id}|{version}",
        "meet_id": meet_id,
        "meet_type": meet_type,
        "term": m.get("屆"),
        "dates": sorted({p["date"] for p in paragraphs}),
        "version": version,
        "version_label": cfg["label"],
        "segmenter": segmenter,
        "source": SOURCE,
        "ivod_ids": sorted({p["ivod_id"] for p in paragraphs}),
        "paragraph_count": len(paragraphs),
        "section_count": len(sections),
        "updated_at": now,
        "paragraphs": paragraphs,
        "sections": sections,
        "stats": stats,
        "regions": pseudo.get("_regions"),
    }, None


def save(doc):
    d = os.path.join(OUT_DIR, doc["meet_id"])
    os.makedirs(d, exist_ok=True)
    with open(os.path.join(d, f"{doc['version']}.json"), "w", encoding="utf-8") as f:
        json.dump(doc, f, ensure_ascii=False)


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("ids", nargs="+", help="會議代碼")
    ap.add_argument("--versions", nargs="*", default=list(VERSIONS), help="要跑的版本（預設全部）")
    ap.add_argument("--index", action="store_true", help="寫進 ES " + INDEX)
    a = ap.parse_args()
    if a.index:
        lyapi_es.ensure_index(INDEX, MAPPINGS)
    for mid in a.ids:
        for v in a.versions:
            doc, err = build(mid, v)
            if err:
                print(err, file=sys.stderr)
                continue
            save(doc)
            kinds = collections.Counter(s["unit_kind"] for s in doc["sections"])
            print(f"{mid} [{v}] 段落 {doc['paragraph_count']}、切出 {doc['section_count']} 段 {dict(kinds)}")
            if a.index:
                es_doc = {k: v2 for k, v2 in doc.items() if k != "regions"}
                lyapi_es.bulk(INDEX, [es_doc], refresh=True)


if __name__ == "__main__":
    main()
