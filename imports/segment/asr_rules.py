#!/usr/bin/env python3
"""第 3 步規則層：修 ASR 段落串，讓院會切分器的正規式比得到。不用 LLM。

原則（交接包第五節、DECISIONS 2026-10-14）：只准改寫既有語句、不准新增內容；人名只在候選封閉時改；補句界只碰固定句型。
規則來源：第 1 步混淆表 `findings/asr/align/report-tables.md` 表 E／F，與 baseline 讀過的兩場（11-5-4、11-5-22）。

四層，順序固定：
  R1 簡轉繁（整段簡體時所有正規式失效）                       — 全部段落
  R2 固定程序詞的封閉替換（國事論壇→國是論壇…）               — 只動「主席」段落（委員發言裡的「諮詢」「團體」是真的）
  R3 補句界：固定句型前後補「。」、句型內多出來的「，」拿掉、案號改國字  — 只動「主席」段落
  R4 點名句的人名改成接著發言的立委（pyannote 的名字），同姓才改    — 候選封閉
  （之後加的：R3b 併回被切斷的點名、R5 程序句歸主席、R6 主席句拆段、R7 內文人名、
   R8 預算處理日逐案拆段＋處置詞替換——只在 committee=True 時，2026-10-19）

用法（當模組）：fix_paragraphs(paras) → 原地修改 paras[i]["text"]，回傳統計 Counter。
指令列：python3 findings/asr/scripts/asr_rules.py 院會-11-5-22   # 印修了哪些（抽查用）
"""
import collections, json, os, re, sys

try:
    try:
        import zhconv
    except ImportError:                  # 用 python3 -I 跑時不會載入 user site-packages，手動補上
        import site
        sys.path.append(site.getusersitepackages())
        import zhconv
    def s2t(t):
        return zhconv.convert(t, "zh-tw")
except ImportError:                      # 沒裝 zhconv 時只換最常見的幾個字，至少讓關鍵詞比得到
    _MAP = str.maketrans("议报项质询对长统议员会决进时间为开继续现处里们国", "議報項質詢對長統議員會決進時間為開繼續現處裡們國")
    def s2t(t):
        return t.translate(_MAP)

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
import speakers as SPK

# ── R2：封閉替換（只在主席段落）。(pattern, repl)；pattern 可用 lookaround 收窄語境 ──
R2 = [
    (r'國[事際師]論壇', '國是論壇'),
    (r'考驗事項|討論是項|討論四項', '討論事項'),
    (r'報告[四時]項|包括四項', '報告事項'),
    (r'質疑事項', '質詢事項'),
    (r'(?<![立司])(?:報告委員會|報告會|報言會|報應會|報告議會|抱怨會|報議會|法院會|發言會|花園會|包圓會)(?=[，。]|我們|現在|報告|進行|進入|處理|請|依|本|上午|下午|今天|表決|討論|有|現有|民進|國民|台灣|臺灣)', '報告院會'),
    (r'[暨計記繼][民明]表決|近民投票表決', '記名表決'),
    (r'統一權(?:之)?行使', '同意權之行使'),
    (r'[禁進逕][服覆負赴付]二讀', '逕付二讀'),
    (r'(?<![附應響])(?:附議案|副議案|複議案)', '復議案'),
    (r'提出(?:附議|副議|複議)', '提出復議'),
    (r'重複表決', '重付表決'),
    (r'(?:進行|繼續|完成)刪讀', lambda m: m.group(0).replace('刪讀', '三讀')),
    (r'主[條調部]討論|主部條討論', '逐條討論'),
    (r'二賭', '二讀'),
    (r'宣[誉譽]|選讀(?=第|審查|協商|提案|議事|本|完畢|更正|朝野)', '宣讀'),
    (r'施政諮詢', '施政質詢'),
    (r'(請[^，。]{1,14}委員|請[^，。]{1,8}|繼續|進行|開始|排定|本日|上午|下午|書面|的)[織經會請]?諮詢', lambda m: m.group(1) + '質詢'),
    (r'織諮詢', '之質詢'),
    (r'組(?:織)?諮詢', '組質詢'),
    (r'(?<=[之的])諮詢', '質詢'),
    (r'(?<=黨)團體(?=照|不通過|通過|所提|提案|提議|要|建請|針對|修正|再修正|的|不|案)', '團提議'),
    (r'(?:初期|初席|出現|數學|這場|再查|再場)(?=(?:委員|為人|人數)?\d+[位人票])', '出席'),
    (r'出席為人', '出席委員'),
    (r'暫程(?=\d)', '贊成'),
    (r'表決結束(?=出席|在場|\d)', '表決結果'),
    (r'(?:體暫|早案|遭案|詔案|體贊|詐案|召喚|照樣)通過', '照案通過'),
    (r'修正動力|修正同意|修正綜藝', '修正動議'),
    (r'說明提案子去', '說明提案旨趣'),
    (r'會診(?:總)?報告', '彙整報告'),
    (r'尋答', '詢答'),
    (r'不安通過', '本案通過'),
    (r'禁一審查', '進行審查'),
]
R2 = [(re.compile(p), r) for p, r in R2]

# ── R3：補句界 ──
CN_DIGITS = "零一二三四五六七八九"


def int2cn(n):
    n = int(n)
    if n == 0:
        return "零"
    if n < 10:
        return CN_DIGITS[n]
    if n < 20:
        return "十" + (CN_DIGITS[n % 10] if n % 10 else "")
    if n < 100:
        return CN_DIGITS[n // 10] + "十" + (CN_DIGITS[n % 10] if n % 10 else "")
    h, r = divmod(n, 100)
    s = CN_DIGITS[h] + "百"
    if r == 0:
        return s
    if r < 10:
        return s + "零" + CN_DIGITS[r]
    return s + int2cn(r)


# 句型內多出來的逗號（2 秒版把一句切成幾段，轉接層用「，」接起來）
R3_GLUE = [
    (r'討論事項，第', '討論事項第'),
    (r'(第[一二三四五六七八九十百零\d]{1,6})，(案|條|款)', r'\1\2'),
    (r'(進行|進入|處理)，(討論事項|報告事項|國是論壇|臨時提案|復議案|表決|記名表決)', r'\1\2'),
    (r'報告，(表決結果|院會)', r'報告\1'),
    (r'表決，結果', '表決結果'),
    (r'(出席|在場|贊成|反對)(?:委員|人數)?，(\d+)', r'\1\2'),
    (r'國是，論壇', '國是論壇'),
    (r'(請)，([^，。]{2,8}委員)，(質詢|發言)', r'\1\2\3'),
    (r'([^，。]{2,8}委員)，(質詢|發言|請準備)', r'\1\2'),
    (r'(現在|我們|繼續)，(進行|進入|處理|休息|開會|散會)', r'\1\2'),
    (r'繼續，開會', '繼續開會'),
    (r'報告院會(?=我們|現在|繼續|進行|進入|處理|回頭|回到|本|請|接下來|依)', '報告院會，'),
    (r'再回頭', '回頭再'),
    (r'委員請(?=質詢|發言|詢問)', '委員'),
]
# 委員會主席的點名常沒有動詞：「有請下一位郭玉琴委員」「邀請下一位盧縣一委員」「請吳麗瓦委員進行詢答」→ 統一成「請Ｘ委員質詢」
# （切分器 CALL_LEG 要動詞）。這組在 R5 之前對**全部**段落套用，點名句黏在委員段落裡時 R5 才切得出來。
CALL_NORM = [
    # 「下一位質詢的委員是柯志恩柯委員」「下一位委員楊瓊瓔委員」「下一位巡打的委員吳佩玉委員」
    (r'下一位(?:[^，。]{0,4}?(?:質詢|發言|詢答|巡打|諮詢))?的?委員(?:是)?(?:我們)?[，,]?(?!質詢|發言)((?:(?![位長部署司局處次秘委員])[一-鿿]){2,4})(?:[一-鿿]委員|委員)(?!質詢|發言|詢問)', r'請\1委員質詢'),
    (r'下一位(?:[^，。]{0,4}?(?:質詢|發言|詢答|巡打|諮詢))的?委員是(?:我們)?((?:(?![位長部署司局處次秘委員])[一-鿿]){2,4})(?=[，。,]|$)', r'請\1委員質詢'),
    # 「下一位林月琴委員」「我們下一位葛如今委員的質詢」「以上我們下一位葉元之委員」（沒有請、常沒有質詢；2026-10-29 待核 L3 抽讀）
    (r'下一位(?:我們)?(?:有請)?[，,]?((?:(?![位長部署司局處次秘委員是的詢質])[一-鿿]){2,4})委員(?!會|們|請準備|提案|說明|報告|補充|回答|回應)(?:的質詢|進行詢答|質詢)?', r'請\1委員質詢'),
    # 「下一位有請，許忠信委員進行詢答」「接下來我們有請，羅庭偉」：有請後面多一個逗號
    (r'(?:有請|邀請)[，,]((?:(?![位長部署司局處次秘委員的詢質])[一-鿿]){2,4})委員(?!會|們|請準備|提案|說明|報告|補充|回答|回應)(?:的質詢|進行詢答|質詢)?', r'請\1委員質詢'),
    # 「接下來吳佩奕委員質詢」（沒有請）
    (r'(?:接下來|再來|然後)((?:(?![位長部署司局處次秘委員])[一-鿿]){2,4})委員(?=質詢|發言|詢問)', r'請\1委員'),
    (r'(?:有請|邀請|我們請|請)(?:登記)?(?:下一位|第[\d一二三四五六七八九十]+[位號]|最後一位)?(?:發言的委員|發言的|質詢的|我們的?|這個|這位)?(?!問|各位|所有|在場|全體|多位|每位|其他|這位|那位)((?:(?![位長部署司局處次秘委員])[一-鿿]){2,4})委員(?!質詢|發言|詢問|請準備|的|提案說明|報告|說明|補充|回答|答復|回應|們|會|您|你|對)', r'請\1委員質詢'),
    (r'請([一-鿿]{2,4})委員進行詢答', r'請\1委員質詢'),
    # 「請本委員會最帥的林沛祥委員來詢答」「請○○委員來詢答」（2026-10-29 L3 第二輪，11-5-36-3）
    (r'請(?:[^，。]{0,8}?的)?((?:(?![位長部署司局處次秘委員])[一-鿿]){2,4})委員(?:來)?(?:進行)?詢答', r'請\1委員質詢'),
    (r'請([一-鿿]{1,2})委員([一-鿿]{1,3})進行詢答', r'請\1委員\2質詢'),
]
CALL_NORM = [(re.compile(p), r) for p, r in CALL_NORM]
R3_GLUE = [(re.compile(p), r) for p, r in R3_GLUE]
# 要自成一句的句型：前後補「。」
CASE_SENT = re.compile(r'((?:報告院會，?)?(?:我們|現在|繼續|接下來|接著|回頭|回到|再|首先)*(?:進行|進入|處理)?討論事項第[一二三四五六七八九十百零\d]{1,6}案)')
R3_SENT = [
    CASE_SENT,
    re.compile(r'((?:報告院會，?)?(?:我們|現在|繼續)*(?:進行|進入)(?:報告事項|討論事項|國是論壇|臨時提案|同意權之行使事項?)(?![第之以前]))'),
    re.compile(r'((?:報告院會，?)?(?:我們|現在)*(?:報告事項|討論事項|臨時提案)(?:均已|都已|已經|已|全部)?處理完畢)'),
    re.compile(r'((?:報告院會，?)?(?:我們|現在)*(?:報告|宣讀|宣布)?表決結果[：:]?(?:在場|出席)(?:委員|人數|人員)?\d+[位人票](?:委員)?，?贊成(?:者)?\d+[位人票](?:委員)?，?反對(?:者)?\d+[位人票](?:委員)?(?:，?棄權\d+[位人票])?(?:，?贊成者?(?:多數|少數))?)'),
    re.compile(r'((?:報告院會，?)?(?:我們|現在)*(?:開始)?(?:進行)(?:重付)?(?:記名|舉手|點名)?表決)'),
    re.compile(r'((?:我們|現在)+(?:休息|散會|繼續開會)(?:\d+分鐘)?(?![室區時間]))|(休息\d+分鐘)|((?:現在|本次會議進行到此為止，?)散會)'),
    re.compile(r'(請[^，。]{1,14}?委員(?:[^，。]{0,8}?)(?:質詢|發言|詢問))'),
    # 委員會：機關報告起點（切分器 REPORT_START 要單獨一句、句裡不能有「報告事項」「議事錄」）
    re.compile(r'((?:現在|我們|接下來|首先)*(?:進行|開始)(?:機關|業務|預算|列席機關)?報告(?!事項))'),
    re.compile(r'((?:現在|我們|接下來|首先)*請[^，。]{1,16}?(?:部長|主委|主任委員|次長|署長|局長|首長|董事長|院長|秘書長|總裁|處長|所長)[^，。]{0,12}?(?:進行)?(?:業務|專案|機關)?報告(?!事項))'),
    re.compile(r'((?:現在|我們|接下來)*(?:進行|開始)(?:綜合)?詢答|詢答時間[^，。]{0,20})'),
]
CASE_NO = re.compile(r'(討論事項)第(\d{1,3})案')
CASE_NO_BARE = re.compile(r'(進行|進入|處理)第(\d{1,3})案')


def fix_text_r2(t):
    n = 0
    for rx, r in R2:
        t, k = rx.subn(r, t)
        n += k
    return t, n


def fix_text_r3(t):
    n = 0
    for rx, r in R3_GLUE:
        t, k = rx.subn(r, t); n += k
    for rx in R3_SENT:
        t, k = rx.subn(lambda m: "。" + next(g for g in m.groups() if g) + "。", t); n += k
    t, k = CASE_NO.subn(lambda m: m.group(1) + "第" + int2cn(m.group(2)) + "案", t); n += k
    if not re.search(r'預算|提案|宣讀第|更正|併案|並案', t):
        t, k = CASE_NO_BARE.subn(lambda m: m.group(1) + "第" + int2cn(m.group(2)) + "案", t); n += k
    # 清標點：「，。」「。，」→「。」；連續句號合一；開頭的句號去掉
    t = re.sub(r'[，。]*。[，。]*', '。', t)
    t = re.sub(r'^[。，]+', '', t)
    return t, n


def given_name(label):
    """「羅委員智強」→「羅智強」；「鄭天財Sra Kacaw委員」→「鄭天財」。"""
    m = re.match(r'^([一-鿿]{1,2})委員([一-鿿]{1,3})', label)
    if m:
        return m.group(1) + m.group(2)
    m = re.match(r'^([一-鿿]{2,4})', label)
    return m.group(1) if m else ""


try:
    try:
        from pypinyin import pinyin as _pinyin, Style as _Style
    except ImportError:
        import site
        sys.path.append(site.getusersitepackages())
        from pypinyin import pinyin as _pinyin, Style as _Style
    def lazy_pinyin(name, heteronym=True):
        return _pinyin(name, style=_Style.NORMAL, heteronym=heteronym)
except ImportError:
    lazy_pinyin = None

Q_NAME = re.compile(r'請(?:登記)?(?:第[\d一二三四五六七八九十]+位|最後一位|下一位)?'
                    r'(?:(?P<a>[一-鿿]{1,2})委員(?P<b>[一-鿿]{1,3})?|(?P<n>[一-鿿]{2,4})委員)(?:請)?(?P<v>質詢|發言|詢問)')
_PY = {}


def pinyin(name):
    """每個字的讀音集合（多音字全部收：柏＝bai／bo）。"""
    if name not in _PY:
        _PY[name] = [set(x) for x in lazy_pinyin(name, heteronym=True)] if lazy_pinyin else [{c} for c in name]
    return _PY[name]


def name_match(asr, real, strict=False):
    """ASR 聽到的名字 vs 候選真名：字數相同，每個字的讀音有交集、或很像（cun／chun）。strict：每個字都要有交集。"""
    import difflib
    if not asr or not real:
        return False
    if asr == real:
        return True
    pa, pr = pinyin(asr), pinyin(real)
    if len(pa) != len(pr):
        return False
    eq = sum(1 for x, y in zip(pa, pr) if x & y)
    if eq == len(pa):
        return True
    if strict:
        return False
    near = sum(1 for x, y in zip(pa, pr) if not (x & y) and max(difflib.SequenceMatcher(None, a, b).ratio() for a in x for b in y) >= 0.6)
    return eq + near == len(pa) and eq >= len(pa) - 1


def fix_names(paras):
    """R4：主席點名句「請Ｘ委員質詢／發言」的Ｘ，改成 pyannote 給的名字。候選封閉：先看接下來 4 段內發言的立委（拼音相同或只差
    一個很像的音節），再看整天有發言的立委（拼音要完全相同）。改成「姓名委員」寫法。"""
    day = []
    for q in paras:
        if SPK.role_of(q["label"]) == "legislator":
            g = given_name(q["label"])
            if g and g not in day:
                day.append(g)
    n = 0
    for i, p in enumerate(paras):
        if p["label"] != "主席":
            continue
        nxt = []
        for q in paras[i + 1:i + 5]:
            if SPK.role_of(q["label"]) == "legislator":
                g = given_name(q["label"])
                if g and g not in nxt:
                    nxt.append(g)
        t = p["text"]
        for m in list(Q_NAME.finditer(t))[::-1]:
            asr = (m.group("a") or "") + (m.group("b") or "") if m.group("a") else m.group("n")
            real = next((c for c in nxt if name_match(asr, c)), None)
            if real is None and len(asr) == 1:                      # 「請陳委員質詢」只有姓
                real = next((c for c in nxt if c[0] == asr), None)
            if real is None:
                real = next((c for c in day if name_match(asr, c, strict=True)), None)
            if real is None or real == asr:
                continue
            t = t[:m.start()] + "請" + real + "委員" + m.group("v") + t[m.end():]
            n += 1
        p["text"] = t
    return n


# ── R5：程序句型一律歸主席（3 月版 20 秒長段把「謝謝Ａ委員，請Ｂ委員質詢」黏在Ａ的段落裡）──
CHAIR_SPAN = re.compile(
    r'(?:(?:好|好的|謝謝)[，]?){0,2}'
    r'(?:謝謝[^，。]{2,12}?(?:委員|院長|部長)?(?:的)?(?:質詢|諮詢|發言|說明|報告)[，]?)?'
    r'(?:謝謝[^，。]{2,10}[，]?)?'
    r'(?:接下來|下一位|我們接下來|我們|現在|最後)?[，]?'
    r'請(?:登記)?(?:第[\d一二三四五六七八九十]+位|最後一位|下一位)?[^，。]{1,12}?委員(?:[^，。]{0,4}?)(?:質詢|諮詢|發言|詢問)'
    r'(?:[，]?[^，。]{1,12}?委員請準備)?'
    r'|(?:今天|現在|我們)*繼續進行[^，。]{0,8}?(?:質詢|諮詢)[^，。]{0,40}?(?:請[^，。]{1,12}?委員(?:[^，。]{0,4}?)(?:質詢|諮詢))?'
    r'|(?:報告院會[，]?)?(?:我們|現在|繼續)*(?:進行|進入|處理)討論事項第[^，。]{1,6}案'
    r'|(?:報告院會[，]?)?(?:報告)?表決結果[，：]?(?:在場|出席)(?:委員|人數)?\d+[位人票][^。]{0,40}?(?:多數|少數|通過)'
    r'|(?:報告院會[，]?)?(?:我們|現在)+(?:休息|散會|繼續開會)(?:\d+分鐘)?'
    r'|(?:報告院會[，]?)?(?:我們|現在)*進行(?:報告事項|國[是事]論壇|臨時提案|施政質詢|記名表決)'
    r'|詢答時間\d+分鐘')


def split_chair_spans(paras):
    """非主席段落裡找到主席的程序句（長度 ≤90 字）就切成 [前][主席句][後]；[後] 若接著是另一位立委的段落就給那位。"""
    out, n = [], 0
    for i, p in enumerate(paras):
        if p["label"] == "主席":
            out.append(p); continue
        t = p["text"]
        m = CHAIR_SPAN.search(t)
        if not m or m.end() - m.start() > 90:
            out.append(p); continue
        a, b = m.start(), m.end()
        while b < len(t) and t[b] in "，。":
            b += 1
        dur = max(p["end"] - p["start"], 0.01); L = max(len(t), 1)
        ta, tb = p["start"] + dur * a / L, p["start"] + dur * b / L
        head, span, tail = t[:a].strip("，"), t[a:b], t[b:].strip("，")
        if head:
            out.append({**p, "text": head + "。", "end": ta})
        out.append({**p, "label": "主席", "raw": "主席(程序句)", "text": span if span.endswith("。") else span + "。", "start": ta, "end": tb})
        if tail:
            nxt = paras[i + 1] if i + 1 < len(paras) else None
            owner = nxt["label"] if nxt and nxt["label"] != "主席" and nxt["ivod"] == p["ivod"] else p["label"]
            out.append({**p, "label": owner, "text": tail if tail.endswith("。") else tail + "。", "start": tb})
        n += 1
    return out, n


# ── R6：主席段在表決結果／表決起點／案號宣告／點名句前拆段（切分器抓表決以段為單位）──
R6_BREAK = re.compile(r'(?<=。)(?=(?:報告院會，?|報告委員會，?)?(?:我們|現在|繼續|接下來|接著|回頭|回到|再|首先)*(?:(?:報告|宣讀|宣布)?表決結果|(?:開始)?進行(?:重付)?(?:記名|舉手|點名)?表決|(?:進行|進入|處理)?討論事項第|請[^，。]{1,14}?委員(?:[^，。]{0,8}?)(?:質詢|發言|詢問)'
                      r'|(?:進行|開始)(?:機關|業務|預算|列席機關)?報告(?!事項)|請[^，。]{1,16}?(?:部長|主委|主任委員|次長|署長|局長|首長|董事長|院長|秘書長|總裁|處長|所長)[^，。]{0,12}?(?:進行)?(?:業務|專案|機關)?報告(?!事項)|(?:進行|開始)(?:綜合)?詢答|詢答時間))')


def split_chair_sentences(paras):
    """主席段落裡每個表決結果／表決起點／案號宣告／點名句各自成一段（公報一段一句，切分器以段為單位抓表決）。"""
    out, n = [], 0
    for p in paras:
        if p["label"] != "主席":
            out.append(p); continue
        parts = [x for x in R6_BREAK.split(p["text"]) if x]
        if len(parts) <= 1:
            out.append(p); continue
        dur = max(p["end"] - p["start"], 0.01); L = max(len(p["text"]), 1); pos = 0
        for x in parts:
            a, b = p["start"] + dur * pos / L, p["start"] + dur * (pos + len(x)) / L
            out.append({**p, "text": x, "start": a, "end": b}); pos += len(x)
        n += len(parts) - 1
    return out, n


# ── R7：內文裡的「○○○委員」「○委員○○」，用當天有發言的立委名單（pyannote）拼音比對換掉（全部音節都要對得上）──
MENTION_STOP = {"各位", "所有", "多位", "黨團", "召集", "全體", "本院", "幾位", "每位", "其他", "這位", "那位", "位", "請", "謝謝", "謝", "我們", "各", "兩位", "三位", "登記", "下一位", "最後", "一位"}


def fix_mentions(paras):
    day = []
    for q in paras:
        if SPK.role_of(q["label"]) == "legislator":
            g = given_name(q["label"])
            if g and g not in day:
                day.append(g)
    if not day:
        return 0
    by_len = collections.defaultdict(list)
    for g in day:
        by_len[len(g)].append(g)
    n = 0
    for p in paras:
        t = p["text"]
        out, pos = [], 0
        for m in re.finditer(r'委員', t):
            a = m.start()
            if a < pos:
                continue
            done = False
            # 姓名委員：往前取 4／3／2 字
            for L in (4, 3, 2):
                if a - L < 0:
                    continue
                cand = t[a - L:a]
                if not re.fullmatch(r'[一-鿿]+', cand) or cand in MENTION_STOP or cand in day:
                    continue
                real = next((g for g in by_len.get(L, []) if name_match(cand, g, strict=True)), None)
                if real:
                    out.append(t[pos:a - L] + real); pos = a; n += 1; done = True
                    break
            if done:
                continue
            # 姓委員名：姓 1 字＋委員＋名 1–3 字，後面接質詢／發言／的／標點
            mm = re.match(r'([一-鿿]{1,3})(?=質詢|發言|詢問|的|，|。|請|謝|說|提|所|也|剛|你|您|跟|和|及|、)', t[m.end():])
            if a >= 1 and mm:
                surname, given = t[a - 1], mm.group(1)
                cand = surname + given
                if cand not in day and surname not in MENTION_STOP:
                    real = next((g for g in by_len.get(len(cand), []) if name_match(cand, g, strict=True)), None)
                    if real:
                        out.append(t[pos:a - 1] + real + "委員"); pos = m.end() + len(given); n += 1
        out.append(t[pos:])
        p["text"] = "".join(out)
    return n


# ── R3b：點名句被 pyannote 的段界切成兩半：主席段尾「接下來我們有請」＋下一段開頭「沈發惠委員…」→ 併回主席段成「請沈發惠委員質詢」──
TAIL_CALL = re.compile(r'(?:接下來|下一位|再來|現在|我們)[^，。]{0,8}?(?:有請|邀請|請|邀|歡迎)?[，。]?$')
HEAD_NAME = re.compile(r'^([一-鿿]{2,4}|[一-鿿]{1,2}委員[一-鿿]{1,3})委員?(?:質詢|發言|詢問|進行詢答)?[，。]?')


def join_split_calls(paras):
    n = 0
    for i in range(len(paras) - 1):
        p, q = paras[i], paras[i + 1]
        if not TAIL_CALL.search(p["text"][-16:]):
            continue
        if p["label"] != "主席" and q["label"] != "主席":
            continue
        m = HEAD_NAME.match(q["text"])
        if not m or m.group(1) in MENTION_STOP:
            continue
        name = m.group(1)
        mm = re.match(r'^([一-鿿]{1,2})委員([一-鿿]{1,3})$', name)
        if mm:
            name = mm.group(1) + mm.group(2)
        if p["label"] == "主席":
            p["text"] = p["text"].rstrip("，。") + "，請" + name + "委員質詢。"
            q["text"] = q["text"][m.end():].lstrip("，。") or "。"
        else:
            # 句尾「接下來請。」被 pyannote 標給部長、名字在下一段主席段開頭（2026-10-29，聯席會議-11-5-20,35-1）：點名句放進主席段
            q["text"] = "請" + name + "委員質詢。" + (q["text"][m.end():].lstrip("，。"))
        n += 1
    return n


# ── R8（只用在委員會）：預算處理日的逐案裁示。ASR 把「…通過第二案請行政單位說明第三案…」黏成一段，切分器一段只認一個案號，
#    而公報是一句一段（「第2案，請行政單位說明。」）。主席段在案號宣告前拆段，「第N案請」補逗號；
#    主席宣讀提案清單（「第六案中區國稅局增列345億元委員賴世保等三人提案第七案…」）不拆。──
R8_CASE = re.compile(r'(?:(?:好|那|OK)[，,]?)?(?:現在|接下來|接著|再來|我們)*(?:進行|處理|續審|繼續審查|進入|先看|看一下|來看|我們看)?第\s*[（(]?[0-9０-９一二三四五六七八九十百零〇兩]+[）)]?\s*案')   # 看 只收 CASE 認得的四種（「我們就看第5案」拆出「看第5案」反而比不到）
R8_LIST = re.compile(r'(?:等|之|人)[，,]?提案(?!說明)|連署')
R8_BARE = re.compile(r'(?:(?<=通過)|(?<=[，,])|(?<=好))(?:好[，,]?)?(?:[0-9]{1,3}|[一二三四五六七八九十百零]{1,5})案(?=[，,。]?(?:遵照|通過|改|修正|凍結|減列|刪減|撤|保留|不予|照列|照案|各位|有沒有|[，,。]|$))')   # 「通過33案，陸委員33案」「遵照辦理通過79案」：沒有「第」的逐案裁示（2026-10-29，11-5-23-15）
R8_RESOLUTION = re.compile(r'提案人')      # 主決議宣讀（「第155案115年度外交部…提案人委員王定宇等人」）：公報是「第155案。」自成一段再接內文
R8_JOIN = re.compile(r'(?:至|到|跟|和|及|與|、|併|併入|就是|以|討論事項)$')   # 「討論事項第一案」是法案議程，不拆（切分器要同一句看到「草案」）
R2_BUDGET = [(re.compile(p), r) for p, r in [
    (r'改[組祖舉]決議', '改主決議'), (r'(?<=[，。、\d萬元並])[組祖舉]決議', '主決議'),
    (r'(?:動結|洞結|凍捷|動捷|棟結)', '凍結'),
    (r'(?<![檢])(?:檢列|簡列|甄列|剪列)', '減列'),
    (r'(?:招案|找案|趙案)通過', '照案通過'),
    (r'第\s*([0-9０-９一二三四五六七八九十百零〇]+)\s*[到至]\s*第?\s*([0-9０-９一二三四五六七八九十百零〇]+)\s*案', r'第\1案到第\2案'),   # 「第12到15案」→ 公報寫法
    (r'(?:病案|並案|丙案)處理', '併案處理'),
    (r'第(\d{1,3})-(\d{1,3})案', lambda m: f'第{m.group(1)}案到第{m.group(2)}案' if int(m.group(2)) > int(m.group(1)) else m.group(0)),   # 「第12-20案」是區間；「第128-1案」是子案不動
]]


def split_budget_cases(paras):
    out, n = [], 0
    for p in paras:
        if p["label"] != "主席":
            out.append(p); continue
        t = p["text"]
        for rx, r in R2_BUDGET:
            t = rx.sub(r, t)
        ms = sorted(list(R8_CASE.finditer(t)) + [m for m in R8_BARE.finditer(t) if not re.search(r'第\s*$', t[max(0, m.start() - 2):m.start()])],
                    key=lambda m: m.start())
        cuts = []
        for k, m in enumerate(ms):
            nxt = ms[k + 1].start() if k + 1 < len(ms) else min(len(t), m.end() + 60)
            if R8_LIST.search(t[m.end():nxt]) or R8_JOIN.search(t[max(0, m.start() - 4):m.start()]):
                continue
            if m.start() > 0:
                cuts.append(m.start())
        if not cuts and ms and ms[0].start() == 0 and R8_RESOLUTION.search(t[ms[0].end():]) and len(t) - ms[0].end() > 40 \
                and not R8_LIST.search(t[ms[0].end():(ms[1].start() if len(ms) > 1 else len(t))]):
            cuts = [ms[0].end()]
        t = re.sub(r'(第\s*[0-9０-９一二三四五六七八九十百零〇兩]+\s*案)(?=請)', r'\1，', t) if not cuts else t
        if not cuts:
            p["text"] = t; out.append(p); continue
        dur = max(p["end"] - p["start"], 0.01); L = max(len(t), 1)
        for k, m in enumerate(ms):
            nxt = ms[k + 1].start() if k + 1 < len(ms) else len(t)
            if (m.start() in cuts or m.start() == 0) and R8_RESOLUTION.search(t[m.end():nxt]) and nxt - m.end() > 40 and not R8_LIST.search(t[m.end():nxt]):
                cuts.append(m.end())
        cuts = sorted(set(cuts))
        bounds = [0] + cuts + [len(t)]
        for a, b in zip(bounds, bounds[1:]):
            x = t[a:b].strip("，, ")
            if not x:
                continue
            x = re.sub(r'(第\s*[0-9０-９一二三四五六七八九十百零〇兩]+\s*案)(?=請)', r'\1，', x)
            out.append({**p, "text": x if x.endswith("。") else x + "。", "start": p["start"] + dur * a / L, "end": p["start"] + dur * b / L})
        n += len(cuts)
    return out, n


# ── R10：法案名（2026-10-30，E 法案名只 20%）：議程／會議事由裡的法名核心（「學校衛生法」「菸害防制法」）用拼音在全文找同音／近音的寫法換回來。
#    候選封閉（當天議程），全部音節都要對得上（允許 1 個音節只差聲母或韻母），只動漢字、長度相同。──
def laws_of_meet(m):
    """meet → 法名核心清單（去條號與「修正草案」尾巴，≥3 字、以 法／條例 結尾）。"""
    raw = set()
    for x in (m or {}).get("議事網資料") or []:
        for a in (x.get("關係文書") or {}).get("議案") or []:
            t = a.get("標題") or ""
            raw |= set(re.findall(r'「([^」]{3,40})」', t)) | set(re.findall(r'[一-鿿]{2,30}?(?:法|條例)(?:施行細則)?(?:部分條文)?(?:修正)?草案', t))
    for x in (m or {}).get("會議資料") or []:
        t = x.get("會議事由") or ""
        raw |= set(re.findall(r'「([^」]{3,40})」', t)) | set(re.findall(r'[一-鿿]{2,30}?(?:法|條例)(?:施行細則)?(?:部分條文)?(?:修正)?草案', t))
    out = set()
    for x in raw:
        c = re.sub(r'第[一二三四五六七八九十百零\d].*$', '', x)
        c = re.sub(r'(?:施行細則)?(?:部分條文)?(?:條文)?(?:修正)?(?:草案)?$', '', c)
        c = re.sub(r'^(?:中華民國|本院|委員[一-鿿]{2,4}等\d+人擬具)', '', c)
        if 3 <= len(c) <= 20 and re.search(r'(?:法|條例|辦法|規程|規則)$', c) and re.fullmatch(r'[一-鿿]+', c):
            out.add(c)
    return sorted(out, key=len, reverse=True)


def _near(a, b):
    if a == b:
        return True
    strip = lambda x: x.replace("zh", "z").replace("ch", "c").replace("sh", "s").replace("ng", "n")
    return strip(a) == strip(b) or a[1:] == b[1:] or (a[:1] == b[:1] and a[-2:] == b[-2:])


def fix_law_names(paras, laws):
    if not laws:
        return 0
    try:
        from pypinyin import lazy_pinyin
    except ImportError:
        return 0
    targets = [(law, lazy_pinyin(law)) for law in laws]
    n = 0
    for p in paras:
        t = p["text"]
        if not t:
            continue
        py = lazy_pinyin(list(t))                       # 逐字；非漢字也會回原字
        out = list(t); changed = False
        for law, lp in targets:
            L = len(law)
            for i in range(len(t) - L + 1):
                seg = "".join(out[i:i + L])
                if seg == law or not re.fullmatch(r'[一-鿿]+', seg):
                    continue
                if seg[-1] != law[-1] and py[i + L - 1] != lp[-1]:
                    continue                            # 尾字（法／條例）要同音才算
                miss = sum(1 for a, b in zip(py[i:i + L], lp) if a != b)
                if miss == 0 or (miss == 1 and all(_near(a, b) for a, b in zip(py[i:i + L], lp))):
                    out[i:i + L] = list(law); changed = True; n += 1
        if changed:
            p["text"] = "".join(out)
    return n


# ── R11（2026-10-30）：全文封閉替換。來源 findings/asr/r2-auto.json——gap_taxonomy.py --all 從公報↔ASR 對齊挖出來的混淆對，
#    條件：≥5 次、跨 ≥3 天、ASR 字串在全部公報口說全文出現 0 次（換了不會傷到正確的字）、只從非樣本天挖（6 天樣本留作 hold-out）。
#    對全部段落做（不限主席），在 R1 簡轉繁之後。──
_R11 = None


def r11_pairs():
    global _R11
    if _R11 is None:
        fn = os.path.join(os.path.dirname(os.path.abspath(__file__)), "data", "asr-r2-auto.json")
        try:
            rows = json.load(open(fn, encoding="utf-8"))
        except Exception:
            rows = []
        _R11 = [(x["asr"], x["gz"]) for x in sorted(rows, key=lambda x: -len(x["asr"]))]
    return _R11


# ── R12：國營事業公司名公報用「台」不用「臺」（2026-11-04 學習迴圈第 1 輪，10 天考卷 7 個關鍵字全因此沒命中）──
# 只放考卷裡實測過的三個；台鹽／台肥／台船等未驗證不加。臺鐵、臺灣維持「臺」。
R12 = [("臺電", "台電"), ("臺糖", "台糖"), ("臺水", "台水"),
       # 2026-11-05 學習迴圈第 3 輪：「無異議通過」聽成「無意通過」在 3 個會議日出現（11-5-15-15、院會-11-5-10、11-5-26-9），達「≥3 天才加」門檻
       ("無意通過", "無異議通過")]


def fix_state_enterprises(paras):
    n = 0
    for p in paras:
        t = p["text"]
        for a, g in R12:
            if a in t:
                t = t.replace(a, g); n += 1
        p["text"] = t
    return n


def fix_auto_pairs(paras):
    n = 0
    pairs = r11_pairs()
    for p in paras:
        t = p["text"]
        for a, g in pairs:
            if a in t:
                t = t.replace(a, g); n += 1
        p["text"] = t
    return n


def fix_paragraphs(paras, log=None, committee=False, laws=None):
    stats = collections.Counter()
    for p in paras:
        t = s2t(p["text"])
        if t != p["text"]:
            stats["R1 簡轉繁"] += 1
        p["text"] = t
    stats["R11 全文封閉替換"] += fix_auto_pairs(paras)
    stats["R12 國營事業用台"] += fix_state_enterprises(paras)
    for p in paras:
        for rx, r in CALL_NORM:
            p["text"], k = rx.subn(r, p["text"]); stats["R3 點名句正規化"] += k
    stats["R3b 併回被切斷的點名"] += join_split_calls(paras)
    new_paras, k = split_chair_spans(paras)
    stats["R5 程序句歸主席"] += k
    paras[:] = new_paras                  # 原地換掉，呼叫端拿同一個 list
    for p in paras:
        t0 = p["text"]; t = t0
        if p["label"] == "主席":
            t, k = fix_text_r2(t); stats["R2 替換"] += k
            t, k = fix_text_r3(t); stats["R3 句界"] += k
        if log is not None and t != t0:
            log.append((t0, t))
        p["text"] = t
    stats["R4 人名"] += fix_names(paras)
    stats["R7 內文人名"] += fix_mentions(paras)
    stats["R10 法案名"] += fix_law_names(paras, laws)
    new_paras, k = split_chair_sentences(paras)
    stats["R6 主席句拆段"] += k
    paras[:] = new_paras
    if committee:
        new_paras, k = split_budget_cases(paras)
        stats["R8 預算逐案拆段"] += k
        paras[:] = new_paras
    return stats


if __name__ == "__main__":
    sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
    import ivod_to_paras as T
    mid = sys.argv[1] if len(sys.argv) > 1 else "院會-11-5-22"
    for date, ivods in T.meet_ivods(mid).items():
        paras = T.day_paras(ivods)
        log = []
        st = fix_paragraphs(paras, log)
        print(f"== {mid} {date}: {dict(st)}")
        for a, b in log[:25]:
            print("  原:", a[:90]); print("  修:", b[:90])
