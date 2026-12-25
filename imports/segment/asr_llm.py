#!/usr/bin/env python3
"""AI 逐字稿的 LLM 整理層（版本「終結版-N」）：轉接層＋規則層之後的段落，交給 LLM 依 asr-llm-skill/{版本}.md 修字、改說話者、
在換人處拆段、對照議事日程案由修宣讀、刪幻聽，再走同一套切分器（asr_segment.py 的終結版版本）。

做法照 research-ly-meet 產品二 LLM 整理（llm_cleanup_export／run／assemble、llm_overrides，James 2026-11），
差別：說話者可以改、一段可以拆成幾片（輸出 pieces），名單另加當天議事日程案由；立委名單讀 LYAPI。

流程（一場會議的一天）：
  export   → asr-llm/{會議代碼}/{日期}/{版本}/prompt.md（skill＋當天名單）、chunk-NN.txt（每片約 6,000 字，前面附 2 段上文）、manifest.json
  LLM      → 每片一個對話：system＝prompt.md、user＝chunk-NN.txt，輸出 JSON 陣列存 out-NN.json
             （目前在 Claude Code session 裡用子代理跑；之後有 API 金鑰時只換這一步）
  assemble → 檢查 out-*.json（段號齊全、標籤在名單裡、跟原文相似度），不合格的段退回原文，寫 result.json
  asr_segment.py 院會-11-6-6 --versions 終結版-1 → load() 把 result.json 填進 ivod_to_paras.LLM_OVERRIDE 再切

段落序號 i＝ivod_to_paras.day_paras → asr_rules.fix_paragraphs 之後的順序，跟 build_pseudo_meet 同一條路徑；
轉接層或規則層改了，段數對不上，要重新 export＋跑 LLM（manifest 記了段數與每段開頭，load 時會檢查）。

用法
  .venv/bin/python asr_llm.py export 院會-11-6-6 2026-11-06
  .venv/bin/python asr_llm.py assemble 院會-11-6-6 2026-11-06 [--version 終結版-1]
  .venv/bin/python asr_llm.py status 院會-11-6-6
"""
import argparse, collections, difflib, glob, hashlib, json, os, re, sys, urllib.parse, urllib.request

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, HERE)
import budget_terms  # noqa: E402

OUT_DIR = os.path.join(HERE, "asr-llm")
SKILL_DIR = os.path.join(HERE, "asr-llm-skill")      # 每個版本一份 skill：{版本}.md
OFFICIALS = os.path.join(HERE, "data", "asr-llm-officials.md")
CACHE = os.path.join(HERE, ".cache")
LYAPI = "https://v2.ly.govapi.tw"
VERSION = "終結版-2"
CHUNK_CHARS = 6000
CONTEXT_PARAS = 2
FIXED_LABELS = {"主席", "宣讀人員", "在場人員"}
# 法案俗稱（公報寫法；議程標題裡不會有，口語常講）。research-ly-meet llm_cleanup_export.LAW_ALIASES
LAW_ALIASES = ["打詐新四法", "海纜七法", "國安五法", "財劃法", "核管法", "選罷法", "公投法", "勞基法", "所得稅法", "憲訴法", "國籍法",
               "兩岸條例", "核子反應器設施管制法", "總預算案", "追加預算案", "特別預算案", "特別條例"]
# 常被提到、但不在議場的國家領導人（職稱, 姓名, 起, 迄；迄 None = 至今）。只用來修文字裡的人名，不當說話者標籤。
# 只收第 11 屆（2024-02-01）起；人事異動時補一列。司法院 2024-11-01 起、監察院 2026-08-01 起正副院長出缺
HEADS = [
    ("總統", "蔡英文", None, "2024-05-19"), ("總統", "賴清德", "2024-05-20", None),
    ("副總統", "賴清德", None, "2024-05-19"), ("副總統", "蕭美琴", "2024-05-20", None),
    ("行政院院長", "陳建仁", None, "2024-05-19"), ("行政院院長", "卓榮泰", "2024-05-20", None),
    ("行政院副院長", "鄭文燦", None, "2024-05-19"), ("行政院副院長", "鄭麗君", "2024-05-20", None),
    ("立法院院長", "韓國瑜", "2024-02-01", None), ("立法院副院長", "江啟臣", "2024-02-01", None),
    ("司法院院長", "許宗力", None, "2024-10-31"), ("司法院代理院長", "謝銘洋", "2024-11-01", None),
    ("考試院院長", "黃榮村", None, "2024-08-31"), ("考試院院長", "周弘憲", "2024-09-01", None),
    ("監察院院長", "陳菊", None, "2025-01-31"), ("監察院代理院長", "李鴻鈞", "2025-02-01", "2026-07-31"),
]


def heads_today(date):
    """會議當天在任的領導人「職稱：姓名」，以及第 11 屆起卸任的（口語常說「前總統」「前院長」）。"""
    now = [f"{t}：{n}" for t, n, a, b in HEADS if (a or "") <= date and (b is None or b >= date)]
    former = [f"{t}：{n}" for t, n, a, b in HEADS if b is not None and b < date]
    return now, former


PROC_EXTRA = ["主決議", "凍結", "減列", "照列", "照案通過", "保留", "撤案", "併案", "復議", "逕付二讀", "修正動議", "附帶決議", "臨時提案",
              "詢答", "質詢", "備詢", "議事錄", "宣讀", "解凍", "動支", "書面報告", "專案報告", "公聽會", "黨團協商", "朝野協商", "散會", "休息",
              "繼續開會", "出席", "贊成", "反對", "棄權", "記名表決", "表決結果", "國是論壇", "討論事項", "報告事項", "無異議通過", "交付審查",
              "交付黨團協商", "已足法定人數", "未足法定人數", "清點人數", "按鈴", "表決卡"]


BUDGET_VERSION = "終結版-3"   # 審總預算案的會議用這版（加「本日預算科目」，budget_terms.py）


def version_num(version):
    return int(re.sub(r"\D", "", version) or 0)


def version_for(meet_id):
    """這場會議用哪個版本：有哪一天的會議事由審總預算案就用 BUDGET_VERSION，其他照 VERSION。
    整場同一版（lymeet、speech_ai 都是整場取編號最大的終結版，同一場混用版本會缺天）"""
    import ivod_to_paras as T
    try:
        return BUDGET_VERSION if budget_terms.is_budget_meet(T.load_meet(meet_id)) else VERSION
    except Exception:
        return VERSION


def day_dir(meet_id, date, version=VERSION):
    return os.path.join(OUT_DIR, meet_id, date, version)


def skill_path(version):
    return os.path.join(SKILL_DIR, f"{version}.md")


# ── 名單 ──

def legislators(term):
    """LYAPI /legislators?屆=N，快取在 .cache（換屆、遞補時刪掉重抓）。"""
    fn = os.path.join(CACHE, f"asr-llm-legislators-{term}.json")
    if not os.path.exists(fn):
        url = f"{LYAPI}/legislators?" + urllib.parse.urlencode({"屆": term, "limit": 500})
        with urllib.request.urlopen(url, timeout=60) as r:
            rows = json.load(r)["legislators"]
        os.makedirs(CACHE, exist_ok=True)
        json.dump(rows, open(fn, "w", encoding="utf-8"), ensure_ascii=False)
    return json.load(open(fn, encoding="utf-8"))


def gazette_name(name):
    """公報寫法：姓＋委員＋名；複姓張廖、高金；原住民族名（含拉丁字母）寫「全名委員」。"""
    if re.search(r'[A-Za-z]', name):
        return re.sub(r'[‧・·]', ' ', name) + "委員"
    for sur in ("張廖", "高金", "范姜", "歐陽", "司馬"):
        if name.startswith(sur) and len(name) > len(sur) + 1:
            return sur + "委員" + name[len(sur):]
    return name[0] + "委員" + name[1:]


def roster_today(term, date):
    d8 = date.replace("-", "/")
    out = []
    for x in legislators(term):
        if (x.get("到職日") or "") <= d8 and (not x.get("離職日期") or x["離職日期"] >= d8):
            out.append({"姓名": x["委員姓名"], "黨籍": x.get("黨籍"), "公報寫法": gazette_name(x["委員姓名"])})
    return sorted(out, key=lambda r: r["姓名"])


def official_labels():
    """附錄 B 官員名單 → 公報寫法（姓＋職稱＋名）集合，assemble 檢查標籤用。"""
    out = set()
    for line in open(OFFICIALS, encoding="utf-8"):
        m = re.match(r'^- (\S+?)（([^）]+)）', line)
        if not m:
            continue
        name = m.group(1)
        for title in re.split(r'[、，]', m.group(2)):
            title = title.strip()
            if title and len(name) >= 2:
                out.add(name[0] + title + name[1:])
    return out


def agenda_items(m, date):
    """議事網資料裡這一天的關係文書議案 [(類別, 標題)]；議事網日期是「115年11月06日 (五) …」。"""
    y, mo, d = date.split("-")
    roc = f"{int(y) - 1911}年{mo}月{d}日"
    rows, all_rows = [], []
    for x in m.get("議事網資料") or []:
        items = [((a.get("類別") or ""), re.sub(r'\s+', '', a.get("標題") or "")) for a in ((x.get("關係文書") or {}).get("議案") or [])]
        all_rows += items
        if str(x.get("日期") or "").startswith(roc):
            rows += items
    rows = rows or all_rows
    seen, out = set(), []
    for r in rows:
        if r[1] and r not in seen:
            seen.add(r); out.append(r)
    return out


MEETINFO = "https://www.ly.gov.tw/Pages/MeetInfo.aspx?nodeid=45028&InfoType=meetingid&meetingid={}"


def speaker_signup(m):
    """立法院全球資訊網「委員發言名單」：公聽會也列學者專家，依登記順序。meetingid 取自議事網資料「會議影片」連結
    （ivod.ly.gov.tw/Demand/Meetvod?Meet=…）；一場多天就有多個。透過專案 proxy（config 的 https_proxy）抓，快取在 .cache/。
    回傳 [姓名]（去重、保持順序）。"""
    import subprocess, html as H
    ids = []
    for x in m.get("議事網資料") or []:
        for l in x.get("連結") or []:
            q = re.search(r'[?&]Meet=(\w+)', l.get("連結") or "")
            if q and q.group(1) not in ids:
                ids.append(q.group(1))
    if not ids:
        # 議事網資料還沒有影片連結（議事網頁面晚抓）：改取 IVOD 影片頁裡的 lym_id（同一個 meetingid）
        import ivod_to_paras as T
        for day in T.meet_ivods(m.get("會議代碼")).values():
            for d in day:
                fn = os.path.join(HERE, "..", "ivod", "html", f"full-{d['IVOD_ID']}.html")   # meet_ivods 只有 Full；檔名是 IVOD 代碼
                q = re.search(r'"lym_id":"(\d+)"', open(fn, encoding="utf-8", errors="replace").read()) if os.path.exists(fn) else None
                if q and q.group(1) not in ids:
                    ids.append(q.group(1))
    names = []
    for mid in ids:
        fn = os.path.join(CACHE, f"meetinfo-{mid}.html")
        # 還沒散會的名單會變，不用快取
        if (not os.path.exists(fn) or os.path.getsize(fn) < 10000
                or "散會" not in open(fn, encoding="utf-8", errors="replace").read()):
            php = ('include "' + os.path.join(HERE, "..", "..", "init.inc.php") + '"; '
                   'system("curl -s -4 --max-time 60 -o " . escapeshellarg($argv[1]) . " " . escapeshellarg($argv[2]));')
            subprocess.run(["php", "-r", php, fn, MEETINFO.format(mid)], check=False)
        if not os.path.exists(fn):
            continue
        t = open(fn, encoding="utf-8", errors="replace").read()
        t = H.unescape(re.sub(r'<[^>]+>', '\n', re.sub(r'<script.*?</script>', '', t, flags=re.S)))
        i = t.find("不在場/不發言")
        for line in t[i:].splitlines() if i >= 0 else []:
            q = re.match(r'^\s*\d{4}\s+(\S+)\s*$', line)
            if q:
                nm = re.sub(r'[（(][^）)]*[）)]$', '', q.group(1))      # 「陳冠廷(書面)」：書面發言
                if nm and nm not in names:
                    names.append(nm)
            elif line.strip() == ":::":
                break
    return names


def expert_label_ok(label, experts):
    """學者專家的標籤：姓＋職稱＋名（楊教授泰順），名字要在發言登記名單裡。"""
    for n in experts:
        for k in (1, 2):                      # 複姓：陳張教授培倫
            if len(n) > k and label.startswith(n[:k]) and label.endswith(n[k:]) and re.fullmatch(r'[一-鿿]{1,6}', label[k:len(label) - len(n) + k]):
                return True
    return False


def proc_terms():
    import asr_rules
    terms = {r for _, r in asr_rules.R2 if isinstance(r, str) and re.fullmatch(r'[一-鿿]{2,10}', r)}
    return sorted(terms | set(PROC_EXTRA))


# ── export ──

def day_paragraphs(meet_id, date):
    """跟 ivod_to_paras.build_pseudo_meet 同一條路徑：day_paras → asr_rules.fix_paragraphs。回傳 (meet, ivods, paras)。"""
    import ivod_to_paras as T
    import asr_rules
    m = T.load_meet(meet_id)
    ivods = T.meet_ivods(meet_id).get(date) or []
    if not ivods:
        raise SystemExit(f"{meet_id} {date} 沒有 Full 影片的 AI 逐字稿")
    T.DROPPED.clear()
    paras = T.day_paras(ivods)
    asr_rules.fix_paragraphs(paras, committee=not meet_id.startswith("院會"), laws=asr_rules.laws_of_meet(m))
    return m, ivods, paras


def officials_today(ivods):
    import speakers as SPK
    import ivod_to_paras as T
    out = set()
    for d in ivods:
        for p in (d.get("transcript") or {}).get("pyannote") or []:
            n = (p.get("speaker_name") or "").strip()
            if not n or n in FIXED_LABELS or n in T.CHAIR_NAMES or T.is_reader(n) or n.startswith("SPEAKER") or SPK.role_of(n) == "legislator":
                continue
            out.add(n)
    return sorted(out)


def skill_text(version):
    s = open(skill_path(version), encoding="utf-8").read()
    return s.split("\n---\n", 1)[1].strip() if "\n---\n" in s else s.strip()


def export(meet_id, date, version=VERSION):
    import asr_rules
    m, ivods, paras = day_paragraphs(meet_id, date)
    term = m.get("屆")
    info = m.get("會議資料") or [{}]
    info = next((x for x in info if x.get("日期") == date), info[0])
    roster = roster_today(term, date)
    offs = officials_today(ivods)
    laws = sorted(set(asr_rules.laws_of_meet(m) or [])) + LAW_ALIASES
    agenda = agenda_items(m, date)
    leg_names = {r["姓名"] for r in roster}
    signup = speaker_signup(m)
    experts = [n for n in signup if not any(l.startswith(n) for l in leg_names)]
    sp = lambda s: re.sub(r'[\s　]+', ' ', s or "").strip()
    budget = budget_terms.section(m, date) if version_num(version) >= 3 else ""
    lists = [
        "# 名單（公報前就有的資料；修人名、法案名、機關名、程序用語、說話者標籤只能用這裡的寫法）",
        "",
        f"## 會議\n{sp(info.get('會議名稱'))}（{date}）\n會議事由：{sp(info.get('會議事由'))}",
        "",
        "## 立法委員名單（會議當天在職；格式：姓名｜黨籍｜公報寫法，說話者標籤用公報寫法）",
        "\n".join(f"- {r['姓名']}｜{r['黨籍']}｜{r['公報寫法']}" for r in roster),
        "",
        "## 今日發言登記名單（立法院全球資訊網「委員發言名單」，依登記順序；含學者專家）",
        "、".join(signup) or "（無）",
        "",
        "## 今日學者專家（發言登記名單裡不是立委的人）",
        ("、".join(experts) + "\n"
         "- 學者專家的名字跟官員一樣處理：文字裡（主席點名、致謝、自我介紹）的人名，姓或名至少一字同音就**必須**換成這裡的寫法（楊太順→楊泰順、長桂美→仉桂美）。\n"
         "- 說話者標籤：點名句或自我介紹講得出職稱的，用「姓＋職稱＋名」（例：楊教授泰順、鄭助理教授光倫、黃研究員崇祐），名字只准用這裡的寫法；講不出職稱的標 `在場人員`。\n"
         "- 公聽會大多照登記順序發言，主席點名對不上時可參考順序，但以實際內容為準。") if experts else "（無）",
        "",
        "## 國家領導人（會議當天在任；通常不在場，只用來修文字裡提到的人名，例：賴慶德總統→賴清德總統；不當說話者標籤）",
        "、".join(heads_today(date)[0]),
        "卸任：" + ("、".join(heads_today(date)[1]) or "（無）"),
        "",
        "## 今日語者辨識認到的官員與列席人員（公報寫法）",
        "、".join(offs) or "（無）",
        "",
        "## 本日議程相關法案",
        "、".join(laws) or "（無）",
        "",
        "## 程序用語",
        "、".join(proc_terms()),
        "",
        *(["## 本日預算科目（第五節；預算書寫法，只列名稱）", budget or "（無）", ""] if version_num(version) >= 3 else []),
        "## 議事日程案由（宣讀段對照用；第三節）",
        "\n".join(f"- 〔{k}〕{t}" for k, t in agenda) or "（無）",
        "",
        open(OFFICIALS, encoding="utf-8").read().strip(),
    ]
    prompt = skill_text(version) + "\n\n" + "\n".join(lists) + "\n"
    d = day_dir(meet_id, date, version)
    os.makedirs(d, exist_ok=True)
    for f in glob.glob(os.path.join(d, "chunk-*.txt")):
        os.remove(f)
    open(os.path.join(d, "prompt.md"), "w", encoding="utf-8").write(prompt)
    rows = [{"i": i, "label": p["label"], "start": round(p["start"], 1), "end": round(p["end"], 1), "ivod": p["ivod"], "text": p["text"]}
            for i, p in enumerate(paras)]
    chunks, cur, size = [], [], 0
    for r in rows:
        if cur and size + len(r["text"]) > CHUNK_CHARS:
            chunks.append(cur); cur, size = [], 0
        cur.append(r["i"]); size += len(r["text"])
    if cur:
        chunks.append(cur)
    fmt = lambda r: f'[{r["i"]}] ({r["label"]}) {hms(r["start"])}–{hms(r["end"])} {r["text"]}'
    for k, ids in enumerate(chunks, 1):
        ctx = rows[max(0, ids[0] - CONTEXT_PARAS):ids[0]]
        body = []
        if ctx:
            body += ["上文（只供判斷說話者，不要輸出）：", *[fmt(r) for r in ctx], ""]
        body += [f"請整理下列 {len(ids)} 段（編號 {ids[0]}–{ids[-1]}），照第五節格式輸出 JSON 陣列：", *[fmt(rows[i]) for i in ids]]
        open(os.path.join(d, f"chunk-{k:02d}.txt"), "w", encoding="utf-8").write("\n".join(body) + "\n")
    manifest = {"meet_id": meet_id, "date": date, "n": len(rows), "version": version, "skill_sha": sha(skill_path(version)), "chunks": [[c[0], c[-1]] for c in chunks],
                "heads": [r["text"][:20] for r in rows], "paragraphs": rows}
    json.dump(manifest, open(os.path.join(d, "manifest.json"), "w", encoding="utf-8"), ensure_ascii=False, indent=1)
    print(f"{d}: 段落 {len(rows)}、字 {sum(len(r['text']) for r in rows)}、{len(chunks)} 片；立委 {len(roster)}、今日官員 {len(offs)}、"
          f"法名 {len(laws)}、案由 {len(agenda)}、發言登記 {len(signup)}（專家 {len(experts)}）；prompt {len(prompt)} 字")


def hms(sec):
    sec = int(sec); return f"{sec // 3600:d}:{sec % 3600 // 60:02d}:{sec % 60:02d}"


def sha(fn):
    return hashlib.sha1(open(fn, "rb").read()).hexdigest()[:10]


# ── assemble ──

_PUNCT = re.compile(r'[\s　，。、？！：；,.?!:;「」『』（）()…～~\-]+')


def is_loop_collapse(before, after):
    """迴圈重複句刪到只留一次（research-ly-meet llm_overrides.is_loop_collapse）。"""
    a = _PUNCT.sub("", after); b = _PUNCT.sub("", before)
    if not a or len(a) >= len(b):
        return False
    k = b.count(a)
    return k >= 3 and len(a) * k >= 0.8 * len(b)


def agenda_cover(text, agenda):
    """改後文字有多少比例是議事日程案由的原文（去掉「一、」編號後逐字出現）。"""
    t = _PUNCT.sub("", text)
    if not t:
        return 0
    # 宣讀常只念案由的一部分（「委員王美惠等16人擬具『災害防救法部分條文修正草案』」），拿整條案由、
    # 引號裡的法案名、「委員○○等N人」三種片段去比，標出改後文字裡被案由片段蓋到的字
    pieces = set()
    for _, title in agenda:
        core = _PUNCT.sub("", re.sub(r'^[一二三四五六七八九十百零]+、', '', title))
        pieces.add(core)
        pieces |= {_PUNCT.sub("", x) for x in re.findall(r'「([^」]{4,})」', title)}
        pieces |= set(re.findall(r'委員[一-鿿A-Za-z]{2,12}等\d+人', title))
    covered = [False] * len(t)
    for pc in pieces:
        if len(pc) < 6:
            continue
        for mm in re.finditer(re.escape(pc), t):
            covered[mm.start():mm.end()] = [True] * len(pc)
    return sum(covered) / len(t)


def parse_out(fn):
    t = open(fn, encoding="utf-8").read().strip()
    t = re.sub(r'^```(?:json)?\s*|\s*```$', '', t)
    return {int(x["i"]): x for x in json.loads(t)}


def assemble(meet_id, date, version=VERSION, min_ratio=0.5):
    import ivod_to_paras as T
    d = day_dir(meet_id, date, version)
    man = json.load(open(os.path.join(d, "manifest.json"), encoding="utf-8"))
    m = T.load_meet(meet_id)
    agenda = agenda_items(m, date)
    allowed = FIXED_LABELS | {r["公報寫法"] for r in roster_today(m.get("屆"), date)} | official_labels()
    allowed |= {p["label"] for p in man["paragraphs"]}          # 原本 pyannote 給的標籤也算（今日官員）
    legs = [r["姓名"] for r in roster_today(m.get("屆"), date)]
    experts = [n for n in speaker_signup(m) if not any(l.startswith(n) for l in legs)]
    got = {}
    for k in range(1, len(man["chunks"]) + 1):
        fn = os.path.join(d, f"out-{k:02d}.json")
        if os.path.exists(fn):
            try:
                got.update(parse_out(fn))
            except Exception as e:
                print(f"  {fn} 不是 JSON：{repr(e)[:100]}")
    stats = collections.Counter()
    rows = []
    for p in man["paragraphs"]:
        x = got.get(p["i"])
        row = {"i": p["i"], "label": p["label"], "before": p["text"], "pieces": None, "status": "missing"}
        if x is None:
            stats["缺段（用原文）"] += 1; rows.append(row); continue
        pieces = x.get("pieces")
        if pieces is None and "text" in x:
            pieces = [{"label": x.get("label") or p["label"], "text": x["text"]}]
        pieces = [{"label": (q.get("label") or p["label"]).strip(), "text": (q.get("text") or "").strip()} for q in (pieces or [])]
        pieces = [q for q in pieces if q["text"]]
        if not pieces:
            if x.get("drop"):
                row.update(pieces=[], status="drop", note=x.get("drop")); stats["幻聽刪段"] += 1
            else:
                stats["空輸出（用原文）"] += 1
            rows.append(row); continue
        for q in pieces:
            if q["label"] not in allowed and not expert_label_ok(q["label"], experts):
                stats["標籤不在名單（改回原標籤）"] += 1
                row.setdefault("bad_labels", []).append(q["label"])
                q["label"] = p["label"]
        after = "".join(q["text"] for q in pieces)
        ratio = difflib.SequenceMatcher(None, p["text"], after, autojunk=False).ratio()
        status = "ok"
        if ratio < min_ratio:
            if is_loop_collapse(p["text"], after):
                status = "loop"
            elif agenda_cover(after, agenda) >= 0.5 and ratio >= 0.2:
                status = "agenda"
            else:
                stats["相似度過低（用原文）"] += 1
                row.update(status="rejected", ratio=round(ratio, 2), rejected=pieces)
                rows.append(row); continue
        row.update(pieces=pieces, status=status, ratio=round(ratio, 2))
        if x.get("note"):
            row["note"] = x["note"]
        stats[{"ok": "整理段", "loop": "迴圈段只留一次", "agenda": "照議事日程案由改"}[status]] += 1
        if len(pieces) > 1:
            stats["拆段"] += 1
        if any(q["label"] != p["label"] for q in pieces):
            stats["改說話者"] += 1
        if after != p["text"]:
            stats["文字有改"] += 1
        rows.append(row)
    out = {"meet_id": meet_id, "date": date, "version": version, "n": man["n"], "heads": man["heads"], "skill_sha": man["skill_sha"],
           "stats": dict(stats), "paragraphs": rows}
    fn = os.path.join(d, "result.json")
    json.dump(out, open(fn, "w", encoding="utf-8"), ensure_ascii=False, indent=1)
    print(fn, dict(stats))
    return out


# ── load（asr_segment.py 用）──

_CN_DIGIT = {"零": 0, "〇": 0, "一": 1, "二": 2, "兩": 2, "三": 3, "四": 4, "五": 5, "六": 6, "七": 7, "八": 8, "九": 9}
_CN_NUM = "[零〇一二兩三四五六七八九十百]+"


def cn_int(s):
    """國字數字 → 整數（十六、二十九、一百零五、三百一十）；不是數字回 None"""
    if s.isdigit():
        return int(s)
    total, cur = 0, 0
    for ch in s:
        if ch in _CN_DIGIT:
            cur = cur * 10 + _CN_DIGIT[ch] if cur and s[s.index(ch) - 1] in _CN_DIGIT else _CN_DIGIT[ch]
        elif ch == "十":
            total += (cur or 1) * 10
            cur = 0
        elif ch == "百":
            total += (cur or 1) * 100
            cur = 0
        else:
            return None
    return total + cur


_CASE_RE = re.compile(r"(第?)((?:" + _CN_NUM + r"|[0-9]+)(?:\s*(?:、|，|,|到|至|跟|和|及|與)\s*第?(?:" + _CN_NUM + r"|[0-9]+))*)\s*(?=案)")


def case_numbers(text):
    """案號寫法照公報：國字改阿拉伯數字（第十一案→第11案、二十九案→29案、第五案，第六案還有十一，十二案→…11，12案）。
    「第」照原文不加不刪；不帶「第」的「一案」「兩案」（這一案、兩案）是量詞不改"""
    def num(m):
        if not m.group(1) and re.fullmatch(r"[一兩]", m.group(2)):
            return m.group(0)
        def one(x):
            v = cn_int(x.group(0))
            return str(v) if v is not None else x.group(0)
        return m.group(1) + re.sub(_CN_NUM, one, m.group(2))
    return _CASE_RE.sub(num, text)


def load(meet_id, version=VERSION):
    """把這場會議各天的 result.json 填進 ivod_to_paras.LLM_OVERRIDE：{(會議代碼, 日期): {i: [pieces] 或 []}}。回傳有整理的日期。"""
    import ivod_to_paras as T
    dates = []
    for fn in sorted(glob.glob(os.path.join(OUT_DIR, meet_id, "*", version, "result.json"))):
        r = json.load(open(fn, encoding="utf-8"))
        key = (r["meet_id"], r["date"])
        T.LLM_OVERRIDE[key] = {x["i"]: [dict(pc, text=case_numbers(pc.get("text") or "")) for pc in x["pieces"]]
                               for x in r["paragraphs"] if x.get("pieces") is not None}
        T.LLM_OVERRIDE_N[key] = r["n"]
        T.LLM_OVERRIDE_MODEL[key] = version
        T.LLM_OVERRIDE_HEADS[key] = r.get("heads")
        dates.append(r["date"])
    return dates


def status(meet_id):
    for d in sorted(glob.glob(os.path.join(OUT_DIR, meet_id, "*", "*"))):
        man = os.path.join(d, "manifest.json")
        if not os.path.exists(man):
            continue
        n = len(json.load(open(man, encoding="utf-8"))["chunks"])
        outs = len(glob.glob(os.path.join(d, "out-*.json")))
        done = "已組裝" if os.path.exists(os.path.join(d, "result.json")) else "未組裝"
        print(f"{os.path.relpath(d, OUT_DIR)}：{outs}/{n} 片有輸出，{done}")


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("cmd", choices=["export", "assemble", "status"])
    ap.add_argument("meet_id")
    ap.add_argument("dates", nargs="*")
    ap.add_argument("--version", default=VERSION)
    a = ap.parse_args()
    if a.cmd == "status":
        return status(a.meet_id)
    for date in a.dates:
        export(a.meet_id, date, a.version) if a.cmd == "export" else assemble(a.meet_id, date, a.version)


if __name__ == "__main__":
    main()
