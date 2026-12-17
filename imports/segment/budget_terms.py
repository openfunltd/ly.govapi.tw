#!/usr/bin/env python3
"""AI 修正版（終結版-3 起）預算審查日的「本日預算科目」名單：會議事由審總預算案單位預算時，
列出當天各機關預算書上的科目寫法（目、節、分支計畫、計畫名稱、用途別），讓 LLM 把聽錯的科目名稱修成預算書寫法。

資料取自 OpenBudget 通用 API（https://budget.openfun.app/skill.md），這裡只負責從會議事由判斷年度與機關
（判斷規則跟 lymeet BudgetHelper::targets 同一套）：
  /api/agencies/中央                    機關清單
  /api/agency/中央/{機關id}?year=       科目（目、節、用途別）與工作計劃
  /api/plan/中央/歲出/{編號}/{年度}     分支計畫與說明（從說明抽「…計畫」全名）
只列名稱、不列金額。附屬單位預算（基金、國營事業）OpenBudget 沒有科目表，不列。審查會議用預算案（沒有才用法定預算）。
快取在 .cache/budget-*.json（7 天）。取不到資料時回空字串，export 照跑。

用法（測試）：.venv/bin/python budget_terms.py 委員會-11-6-23-10 2026-12-14
"""
import hashlib, json, os, re, sys, time, urllib.parse, urllib.request

HERE = os.path.dirname(os.path.abspath(__file__))
CACHE = os.path.join(HERE, ".cache")
API = "https://budget.openfun.app/api"
TTL = 7 * 86400
MAX_PLAN_NAMES = 40     # 每個機關從說明抽出的計畫名稱最多幾個（名單會跟每一片逐字稿一起送）


def fetch(path):
    url = API + path
    fn = os.path.join(CACHE, "budget-" + hashlib.md5(url.encode()).hexdigest() + ".json")
    if os.path.exists(fn) and os.path.getmtime(fn) > time.time() - TTL:
        try:
            return json.load(open(fn, encoding="utf-8"))
        except Exception:
            pass
    req = urllib.request.Request(url, headers={"User-Agent": "lyapi-asr-llm"})
    if os.environ.get("OPENFUN_TOKEN"):
        req.add_header("Authorization", "Bearer " + os.environ["OPENFUN_TOKEN"])
    for wait in (0, 10, 30):
        time.sleep(wait)
        try:
            with urllib.request.urlopen(req, timeout=60) as r:
                body = r.read()
            j = json.loads(body)
            os.makedirs(CACHE, exist_ok=True)
            open(fn, "wb").write(body)
            return j
        except urllib.error.HTTPError as e:
            if e.code != 429:
                break
        except Exception:
            break
    if os.path.exists(fn):
        return json.load(open(fn, encoding="utf-8"))
    return None


def q(s):
    return urllib.parse.quote(str(s), safe="")


def norm(s):
    return re.sub(r"[\s　]+", "", re.sub(r"[-─—－]", "－", str(s or "")))


def subject(meet, date):
    days = meet.get("會議資料") or []
    hit = [d for d in days if d.get("日期") == date]
    return (hit or days or [{}])[0].get("會議事由") or ""


def is_budget_meet(meet):
    """這場會議有沒有哪一天審總預算案（終結版-3 只用在這種會議）"""
    return any(re.search(r"\d{2,3}年度中央政府總預算", d.get("會議事由") or "") for d in (meet.get("會議資料") or []))


def targets(text):
    """會議事由 → (年度, [(機關, 只看哪幾目 or None)])。一行一案；附屬單位預算、追加／特別預算的行跳過。"""
    m = re.search(r"(\d{2,3})年度中央政府總預算", text)
    if not m:
        return None, []
    year = int(m.group(1))
    lst = fetch("/agencies/" + q("中央"))
    if not lst:
        return year, []
    forms = {}
    for a in lst["機關"]:
        if year not in (a.get("年度") or []):
            continue
        boss = re.sub(r"主管$", "", a.get("主管機關") or "")
        for f in (a["名稱"], boss + a["名稱"]):
            for g in (f, re.sub(r"及所屬$", "", f)):
                g = norm(g)
                if len(g) >= 3:
                    forms[g] = a
    forms = sorted(forms.items(), key=lambda x: -len(x[0]))
    out = {}
    for line in text.split("\n"):
        if "總預算" not in line and not re.match(r"^[（(]?[一二三四五六七八九十]+[、）)]", line):
            continue
        if re.search(r"附屬單位預算|追加預算|特別預算|基金|股份有限公司|營業部分", line) and "一般性補助款" not in line:
            continue
        l = norm(line)
        mm = re.search(r"一般性補助款－?(\S+?主管)第(\d+)目", l)
        if mm:
            key = norm("一般性補助款－" + mm.group(1))
            for f, a in forms:
                if f == key:
                    prev = out.get(a["機關id"], (a, []))[1] or []
                    out[a["機關id"]] = (a, prev + [int(mm.group(2))])
            continue
        for f, a in forms:
            p = l.find(f)
            if p >= 0:
                l = l[:p] + "＿" * len(f) + l[p + len(f):]
                out.setdefault(a["機關id"], (a, None))
    return year, list(out.values())


def plan_names(desc):
    """說明原文裡的計畫全名（「辦理『人工智慧治理與風險管理體系推動計畫』」）。PDF 原文夾換行、全形空白，先清掉"""
    t = re.sub(r"[\s　 ]+", "", desc or "")
    out = re.findall(r"「([^」]{4,40}?計畫)」", t)
    # 沒加引號、用編號列出的：「（3）無縫隙預報指引強化農、林、光電領域氣候風險管理計畫，」「2.辦理…計畫。」
    out += re.findall(r"(?:[（(]\d{1,2}[）)]|(?<![\d,])\d{1,2}\.)(?:辦理|推動|執行)?([^，。；：（(「」]{4,50}?計畫)(?=[，。；）)]|$)", t)
    return list(dict.fromkeys(out))


def section(meet, date):
    """這天的「本日預算科目」名單（markdown）；不是預算審查日或取不到資料回空字串"""
    try:
        year, tg = targets(subject(meet, date))
        if not tg:
            return ""
        blocks, uses = [], set()
        for a, only in tg:
            d = fetch(f"/agency/{q('中央')}/{q(a['機關id'])}?year={year}")
            k = ((d or {}).get("科目") or {})
            kind = "預算案" if k.get("預算案") else "法定預算"
            k = k.get(kind)
            if not k:
                continue
            code2mu, mu_lines, jie_lines = {}, [], []
            for x in k.get("目") or []:
                if only and int(x["目"]) not in only:
                    continue
                mu_lines.append(f"第{x['目']}目 {x['名稱']}")
                code2mu[x["編號"]] = True
                for y in x.get("節") or []:
                    jie_lines.append(f"第{x['目']}目第{y['節']}節 {y['名稱']}")
                    code2mu[y["編號"]] = True
            for u in k.get("用途別") or []:
                if len(u["名稱"]) >= 3:
                    uses.add(u["名稱"])
            branches, plans = [], []
            for w in d.get("工作計劃") or []:
                if not w.get("分支明細") or w.get("編號") not in code2mu:
                    continue
                p = fetch(f"/plan/{q('中央')}/{q('歲出')}/{q(w['編號'])}/{year}?kind={q(kind)}")
                for r in (p or {}).get("records") or []:
                    for x in r.get("明細") or []:
                        if int(x.get("層級", -1)) == 0:
                            if len(x["用途別名稱"]) >= 4 and x["用途別名稱"] not in branches:
                                branches.append(x["用途別名稱"])
                            for n in plan_names(x.get("說明")):
                                if n not in plans and n not in branches and len(plans) < MAX_PLAN_NAMES:
                                    plans.append(n)
            boss = a.get("主管機關") or ""
            blk = [f"### {a['名稱']}（{boss}）"]
            if mu_lines:
                blk.append("- 目：" + "；".join(mu_lines))
            if jie_lines:
                blk.append("- 節：" + "；".join(jie_lines))
            if branches:
                blk.append("- 分支計畫：" + "；".join(branches))
            if plans:
                blk.append("- 計畫名稱（預算書說明）：" + "；".join(plans))
            blocks.append("\n".join(blk))
        if not blocks:
            return ""
        return (f"{year} 年度中央政府總預算案，各機關預算書上的寫法（OpenBudget 整理；只列名稱）：\n\n" + "\n\n".join(blocks) +
                "\n\n### 用途別（各機關共用）\n" + "、".join(sorted(uses)))
    except Exception as e:
        print(f"budget_terms：{e}", file=sys.stderr)
        return ""


if __name__ == "__main__":
    sys.path.insert(0, HERE)
    import ivod_to_paras as T
    m = T.load_meet(sys.argv[1])
    s = section(m, sys.argv[2])
    print(s)
    print(f"\n（{len(s)} 字）", file=sys.stderr)
