#!/usr/bin/env python3
"""委員會的 baseline：AI 逐字稿經轉接層（＋規則層）→ segment_budget.py 的 sessions_of／sections_of，跟公報版逐場比。
委員會一天一份公報文件、切分器直接吃整天的段落串，不用切假文件；預算型的天用 budget.inventory_rows 的 buckets，
其他天（業務報告、法案審查）buckets 空，initial_kind 退回報告事項。

比什麼（每場每天）：session 種類序列（報告事項→機關報告→委員詢答→…）、委員詢答 section 數、
section 的委員（公報：段落標記／點名句；ASR：段內實際發言的立委）、機關報告 section 數。

用法
  python3 findings/asr/scripts/asr_baseline_committee.py 委員會-11-5-20-5 [--fix]
  python3 findings/asr/scripts/asr_baseline_committee.py --all [--fix]      # 有公報且有 Full 的委員會，寫 findings/asr/baseline-committee[-fixed]/
"""
import collections, importlib.util, json, os, re, sys

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, HERE)
import ivod_to_paras as T
SP = T.SP
stages = T.stages
import speakers as SPK
import segment_budget as SB
B = SB.B
_BUCKETS = {}


def buckets_of(meet_id, date):
    """預算型的天 → buckets（segment_budget 的 initial_kind 用）；其他天 []。"""
    term = int(meet_id.split("-")[1])
    if term not in _BUCKETS:
        _BUCKETS[term] = {}
        try:
            for r in B.inventory_rows(term):
                if r["buckets"]:
                    _BUCKETS[term][(r["meet"], r["date"])] = r["buckets"]
        except Exception:
            pass
    return _BUCKETS[term].get((meet_id, date)) or []


def norm_name(n):
    n = re.sub(r'^(?:登記)?(?:第[\d一二三四五六七八九十]+位|最後一位|下一位)', '', n or "")
    m = re.match(r'^([一-鿿]{1,2})委員([一-鿿]{1,3})', n)
    if m:
        return m.group(1) + m.group(2)
    return re.sub(r'[\s（(〔].*$|質詢$|發言$|委員|召委|先生|女士', '', n)


# ASR 側的點名：切分器的 CALL_LEG 加「請○○委員（提案）說明」（預算處理日的提案說明也是一位委員一輪，公報的段落標記這樣算）
CALL_ASR = re.compile(SB.CALL_LEG.pattern + r'|請(?:登記)?(?:第[\d一二三四五六七八九十]+[位號])?([一-鿿]{1,2}委員[一-鿿]{1,3}|[一-鿿]{2,4}委員)(?:提案)?說明')


def qa_sections_asr(ps, s):
    """ASR 側的委員詢答 section：主席點名（CALL_LEG）之後 6 段內第一位開口的立委，從點名那段起算一段。
    segment_budget.sections_of 要求點名後「下一個開口的」就是立委，ASR 常先出現官員寒暄或認不出的人，點名會被丟掉。"""
    a, b = s["start"], s["end"]
    secs = [{"name": "（宣告）", "start": a, "end": b, "tags": []}]
    i = a
    while i <= b:
        p = ps[i]
        if SB.is_chair_say(p) and CALL_ASR.search(p["text"]):
            nxt = next((j for j in range(i + 1, min(b, i + 6) + 1)
                        if ps[j].get("kind") == "say" and ps[j].get("new") and ps[j].get("speaker") not in (None, "主席")
                        and SPK.role_of(ps[j]["speaker"]) == "legislator"), None)
            if nxt is not None and secs[-1]["name"] != ps[nxt]["speaker"]:
                secs[-1]["end"] = i - 1
                secs.append({"name": ps[nxt]["speaker"], "start": i, "end": b, "tags": []})
                i = nxt
        i += 1
    return [x for x in secs if x["end"] >= x["start"]]


R_REPORT_CALL = re.compile(r'請[^。，]{0,16}?(?:部長|主委|主任委員|次長|署長|局長|首長|董事長|院長|秘書長|總裁|處長|所長|代表|機關)[^。，]{0,12}?(?:業務|專案|機關)?報告(?!事項)'
                           r'|(?:進行|開始)(?:機關|業務|預算|列席機關)?報告(?!事項)|請列席機關報告')


def report_sections_asr(ps, s):
    """ASR 側的機關報告 section：主席「請○○報告」之後 8 段內第一位開口的非立委、非主席、有名字的人（官員），從點名那段起算。"""
    a, b = s["start"], s["end"]
    secs = [{"name": "（宣告）", "start": a, "end": b, "tags": []}]
    i = a
    while i <= b:
        p = ps[i]
        if SB.is_chair_say(p) and R_REPORT_CALL.search(p["text"]):
            nxt = next((j for j in range(i + 1, min(b, i + 8) + 1)
                        if ps[j].get("kind") == "say" and ps[j].get("new") and ps[j].get("speaker") not in (None, "主席", "在場人員")
                        and SPK.role_of(ps[j]["speaker"]) not in ("legislator", "chair")), None)
            if nxt is not None and secs[-1]["name"] != ps[nxt]["speaker"]:
                secs[-1]["end"] = i - 1
                secs.append({"name": ps[nxt]["speaker"], "start": i, "end": b, "tags": []})
                i = nxt
        i += 1
    return [x for x in secs if x["end"] >= x["start"]]


PROC_HINT = re.compile(r'宣讀[^。]{0,40}(?:提案|預算)|預算(?:案)?之?處理|處理預算提案|逐案處理')


def is_case_call(t):
    t = t.strip()
    return bool(SB.CASE.search(t) or SB.CASE_BARE.match(t) or CASE_BARE_ASR.match(t))


def sessions_asr(ps):
    """ASR 側的 session：不用預算日型別當起點（ASR 沒有公報標頭，initial_kind 會直接判成預算處理）；
    主席沒說「請○○報告」而官員直接開講的（連講 ≥300 字、在第一個詢答之前），補一段機關報告。"""
    ss = SB.sessions_of(ps, [])
    # 主席沒說「現在進行詢答」但一路在點名（一段裡 ≥3 次）→ 那一段從第一次點名起算改成委員詢答
    # （法案審查的聯席會議整天被判成討論事項、業務報告日被判成報告事項，點名都在裡面）
    new = []
    for s in ss:
        if s["kind"] in ("qa", "process", "freeze", "motion"):
            new.append(s); continue
        calls = [i for i in range(s["start"], s["end"] + 1) if SB.is_chair_say(ps[i]) and CALL_ASR.search(ps[i]["text"])]
        if len(calls) >= 3:
            k = calls[0]
            if k > s["start"]:
                new.append({**s, "end": k - 1})
            new.append({"name": "委員詢答", "kind": "qa", "start": k, "end": s["end"], "synth": True})
        else:
            new.append(s)
    ss = new
    # 預算處理日：主席一路在宣告案號（一段裡 ≥5 個不同案號的宣告）→ 那一段從第一次宣告起算改成預算提案處理
    # （ASR 沒有「進行…之處理」那句或聽錯，整天被吃進報告事項／詢答；往前 30 段內有「宣讀…提案」的從那句起）
    new = []
    for s in ss:
        if s["kind"] in ("process", "freeze"):
            new.append(s); continue
        cases = [i for i in range(s["start"], s["end"] + 1) if SB.is_chair_say(ps[i]) and is_case_call(ps[i]["text"])]
        nums = {SB.num(m.group(1)) for i in cases for m in [re.search(r'第\s*[（(]?(' + SB.NUM + r')', ps[i]["text"])] if m}
        if len(nums) >= 5:                 # 不同案號 ≥5（法規審查日主席反覆說「第一案」不算）
            k = cases[0]
            k = next((j for j in range(max(s["start"], k - 30), k) if SB.is_chair_say(ps[j]) and PROC_HINT.search(ps[j]["text"])), k)
            if k > s["start"]:
                new.append({**s, "end": k - 1})
            new.append({"name": "預算提案處理", "kind": "process", "start": k, "end": s["end"], "synth": True})
        else:
            new.append(s)
    ss = new
    first_qa = next((s["start"] for s in ss if s["kind"] == "qa"), len(ps))
    if not any(s["kind"] == "report" for s in ss):
        k = next((i for i, p in enumerate(ps[:first_qa]) if p.get("kind") == "say" and p.get("new") and p.get("speaker")
                  and p["speaker"] not in ("主席", "在場人員") and SPK.role_of(p["speaker"]) not in ("legislator", "chair")
                  and len(p.get("text") or "") >= 300), None)
        if k is not None:
            new = []
            for s in ss:
                if s["start"] <= k <= s["end"] and s["kind"] in ("report_items", "discuss"):
                    if k > s["start"]:
                        new.append({**s, "end": k - 1})
                    new.append({"name": "機關報告", "kind": "report", "start": k, "end": s["end"], "synth": True})
                else:
                    new.append(s)
            ss = new
    return ss


def report_sections_synth(ps, s):
    """合成出來的機關報告 session：每位連講 ≥300 字的官員一段。"""
    a, b = s["start"], s["end"]
    secs, cur = [], None
    for i in range(a, b + 1):
        p = ps[i]
        if p.get("kind") == "say" and p.get("new") and p.get("speaker") not in (None, "主席", "在場人員") \
                and SPK.role_of(p["speaker"]) not in ("legislator", "chair") and len(p.get("text") or "") >= 300 and (not secs or secs[-1]["name"] != p["speaker"]):
            if secs:
                secs[-1]["end"] = i - 1
            secs.append({"name": p["speaker"], "start": i, "end": b, "tags": []})
    return secs or [{"name": "（宣告）", "start": a, "end": b, "tags": []}]


# ASR 側的案號宣告：主席段以「第N案」開頭（前面可帶 好／那／OK）就算，後面不必接標點（公報寫「第129案，劉委員不在」，
# ASR 是「第129案劉建國委員不在」）；後面接 至／到／跟／為… 的是區間或清單，接「…等人提案」的是宣讀提案清單，都不算。
CASE_BARE_ASR = re.compile(r'^(?:再來|接下來|好|那|OK|那我們|我們|好那)?[，,]?((?:第\s*[（(]?)?' + SB.NUM + r'[）)]?\s*案(?:\s*[至到]\s*第?\s*' + SB.NUM + r'\s*案)?)'
                           r'(?!\s*[至到跟及和與、併為之號])(?![^。]{0,200}(?:等|之|人)[，,]?提案(?!說明))')
DECISION_HEAD = re.compile(r'^(?:再來|接下來|好|那|OK|那我們|我們|好那)?[，,]?第\s*' + SB.NUM + r'\s*案[，,]?\s*(?:改|照|凍結|減列|刪減|修正|保留|撤|不予|通過|均|維持|併案)')


READ_LINE = re.compile(r'萬元|千元|億元|(?:等|人)[，,]?提案(?!說明)|提案人|為[。，]?$|部分為|為第|款第|第[^。]{0,4}項|無劣數|無列數|宣讀完畢|主決議(?:的)?內容')   # 宣讀清單的一句


def reading_mask(ps, a, b):
    """段落 a..b 裡主席宣讀清單的段落 index（見 process_sections_asr 的說明）。"""
    masked = []
    reading = False
    for i in range(a, b + 1):
        p = ps[i]
        if p.get("kind") in ("say", "reading") and (T.is_reader(p.get("speaker") or "") or re.match(r'宣讀人員\d*[：:]', p.get("text") or "")):
            # LLM 版把宣讀改標成「宣讀人員」：整段是清單，不切段；後面接著的主席段若還像清單（LLM 沒改到的）也一起算
            masked.append(i)
            reading = not re.search(r'宣讀完畢', p.get("text") or "")
            continue
        if p.get("speaker") != "主席" or p.get("kind") != "say":
            reading = False
            continue
        if reading:
            t = p.get("text") or ""
            if READ_LINE.search(t):
                masked.append(i)
            else:
                reading = False                # 宣讀完接著主席自己宣告「第一案，請外交部說明」，中間不一定換人
            if re.search(r'宣讀完畢', t):
                reading = False
        elif SB.READ_CMD.search(p.get("text") or ""):
            reading = True
    # 前後都是宣讀人員的主席段（LLM 沒改到標籤的宣讀，常是語音辨識迴圈）也算宣讀
    rd = lambda j: a <= j <= b and ps[j].get("kind") in ("say", "reading") and re.match(r'宣讀人員\d*[：:]', ps[j].get("text") or "")
    masked += [i for i in range(a + 1, b) if i not in masked and ps[i].get("speaker") == "主席" and rd(i - 1) and rd(i + 1)]
    return sorted(masked)


def process_sections_asr(ps, s, orgs):
    """ASR 側的預算提案處理／凍結案處理 section：segment_budget.sections_of 原樣，只把 CASE_BARE 換成上面的容錯版。"""
    # 宣讀預算數及提案：公報是主席「請宣讀…」之後、下一位發言人之前都標成宣讀（不切段）；ASR 每句都是新的一段（R6／R8 拆的），
    # 宣讀狀態傳不下去，清單裡的「第二案至第十案，第一幕一般行政為」被當成案號宣告。比照公報：「請宣讀…」之後連續的主席段
    # 裡像清單的句子（金額、「…等提案」、「…為。」、款項目，READ_LINE）到「宣讀完畢」、換人或第一句不像清單的為止，暫時標成 reading 再切（2026-10-29，11-5-36-14 05-21）
    masked = reading_mask(ps, s["start"], s["end"])
    for i in masked:
        ps[i]["kind"] = "reading"
    keep = SB.CASE_BARE
    SB.CASE_BARE = CASE_BARE_ASR
    try:
        secs = SB.sections_of(ps, s, orgs)
    finally:
        SB.CASE_BARE = keep
        for i in masked:
            ps[i]["kind"] = "say"
    # ASR 常在討論中途或裁示時再念一次案號（「第四案的部分…」「第4案凍結200萬」），中間夾了別的案名就會再開一段。
    # 前 3 個案 section 內同號的併回前一段；裁示句開頭（「第N案改主決議」）的放寬到前 10 個。
    # （公報版同號重開：距離 ≤3 有 51 次／2,640，距離 ≥10 有 304 次，多是換機關後案號重編，所以遠的不併）
    out, seen = [], []
    mode = os.environ.get("ASR_CASE_MERGE", "3")      # 3＝同號在前 3 個內併回（裁示句前 10）；0＝不併；same＝只併段名相同的（公報版本來就 skip）
    for sec in secs:
        k = SB.case_range(sec["name"]) if re.fullmatch(r'第.+案', sec["name"]) else None
        if k and out and mode != "0":
            lo = k[0]
            back = 10 if DECISION_HEAD.match(ps[sec["start"]]["text"].strip()) else 3
            if mode == "same":
                back = 3; lo = sec["name"]
            if lo in seen[-back:]:
                out[-1]["end"] = sec["end"]
                out[-1]["tags"] = sorted(set(out[-1]["tags"]) | set(sec["tags"]))
                continue
        if k:
            seen.append(sec["name"] if mode == "same" else k[0])
        out.append(sec)
    return out


def segment_day(ps, buckets, orgs, asr=False):
    """一天的段落串 → session（含 sections）。公報版走 segment_budget 原樣；ASR 版用上面的容錯版。預覽網站也用這個。"""
    ss = sessions_asr(ps) if asr else SB.sessions_of(ps, buckets)
    for s in ss:
        s["sections"] = (qa_sections_asr(ps, s) if (asr and s["kind"] == "qa") else
                         report_sections_synth(ps, s) if (asr and s.get("synth") and s["kind"] == "report") else
                         report_sections_asr(ps, s) if (asr and s["kind"] == "report") else
                         process_sections_asr(ps, s, orgs) if (asr and s["kind"] in ("process", "freeze")) else SB.sections_of(ps, s, orgs))
    return ss


def day_profile(ps, buckets, orgs, asr=False):
    ss = segment_day(ps, buckets, orgs, asr)
    kinds, qa_secs, report_secs, qa_who = [], [], 0, []
    for s in ss:
        kinds.append(s["kind"])
        if s["kind"] == "qa":
            for sec in s["sections"]:
                if sec["name"].startswith("（"):
                    continue
                qa_secs.append(norm_name(sec["name"]))
                c = collections.Counter(p["speaker"] for p in ps[sec["start"]:sec["end"] + 1]
                                        if p.get("kind") == "say" and p.get("speaker") and SPK.role_of(p["speaker"]) == "legislator")
                qa_who.append(norm_name(c.most_common(1)[0][0]) if c else "")
        if s["kind"] == "report":
            report_secs += sum(1 for sec in s["sections"] if not sec["name"].startswith("（"))
    turns = sum(1 for p in ps if p.get("kind") == "say" and p.get("new") and p.get("speaker"))
    return {"kinds": kinds, "qa_secs": qa_secs, "qa_who": qa_who, "report_secs": report_secs, "turns": turns, "n_paras": len(ps)}


def compare(meet_id, fix=False, verbose=True):
    m = T.load_meet(meet_id)
    orgs = SB.org_names(m) if m else []
    # 公報版：每份文件一天
    gz_days = {}
    for r in m.get("公報發言紀錄") or []:
        md = r.get("meetingDate"); md = md if isinstance(md, list) else [md]
        for lc in r.get("agenda_lcidc_ids") or []:
            gz_days.setdefault(lc, md[0] if md else None)
    gz = {}
    for lc, date in sorted(gz_days.items()):
        if not stages.has_doc(lc) and not stages.blocks(lc):
            continue
        ps = SB.paragraphs(lc)
        prof = day_profile(ps, buckets_of(meet_id, date), orgs)
        gz.setdefault(date, []).append(prof)
    # ASR 版：每天一份假文件（轉接層），走同一條路
    pseudo, docs = T.build_pseudo_meet(meet_id, fix=fix)
    T.install(pseudo, docs)
    asr = {}
    by_date = collections.defaultdict(list)
    for lc in docs:
        by_date[lc.split("_")[1]].append(lc)
    for date, lcs in sorted(by_date.items()):
        ps = []
        for lc in sorted(lcs):
            ps += SB.paragraphs(lc)
        asr[date] = day_profile(ps, buckets_of(meet_id, date), orgs, asr=True)
    rows = []
    for date in sorted(set(gz) | set(asr)):
        g = gz.get(date); a = asr.get(date)
        gk = [k for prof in (g or []) for k in prof["kinds"]]
        gq = [x for prof in (g or []) for x in prof["qa_who"]]
        gqn = [x for prof in (g or []) for x in prof["qa_secs"]]
        aq = a["qa_who"] if a else []
        both = sum((collections.Counter(x for x in gq if x) & collections.Counter(x for x in aq if x)).values())
        rows.append({"date": date, "gz_kinds": gk, "asr_kinds": a["kinds"] if a else None,
                     "gz_qa": len(gqn), "asr_qa": len(a["qa_secs"]) if a else None, "qa_both": both,
                     "gz_report": sum(prof["report_secs"] for prof in (g or [])), "asr_report": a["report_secs"] if a else None,
                     "gz_turns": sum(prof["turns"] for prof in (g or [])), "asr_turns": a["turns"] if a else None,
                     "gz_who": gq, "asr_who": aq,
                     "note": ("公報這天沒文件" if not g else "") + ("；AI 這天沒影片／逐字稿" if not a else "")})
    out = {"meet_id": meet_id, "title": (m or {}).get("會議標題"), "days": rows, "fix_stats": pseudo.get("_fix_stats"), "chair": pseudo.get("_dropped", {}).get("主席由程序句推定")}
    if verbose:
        print(f"\n== {meet_id} {out['title'] or ''}  {'規則層' if fix else '原始'}  主席推定 {out['chair'] or '—'}")
        for r in rows:
            print(f"  {r['date']}  session 公報 {'→'.join(r['gz_kinds']) or '–'} | AI {'→'.join(r['asr_kinds'] or []) or '–'}")
            print(f"           詢答 section 公報 {r['gz_qa']} / AI {r['asr_qa']} / 都有 {r['qa_both']}   機關報告 {r['gz_report']}/{r['asr_report']}   發言輪次 {r['gz_turns']}/{r['asr_turns']}  {r['note']}")
    return out


