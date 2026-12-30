#!/usr/bin/env python3
"""從公報文字（pdftotext -layout）抽出會議：內文標題「立法院第N屆第M會期…會議紀錄／議事錄」＋後面的時間、地點、主席。
由 restore-meet-from-gazette.py 呼叫；單獨用：gazette_meet.py out.jsonl 公報txt...
每個出現位置輸出一行；彙整、跳號檢查、對公報目次在 restore-meet-from-gazette.py。"""
import datetime
import json
import re
import sys

COMMITTEES = {
    '內政': 15, '外交及僑務': 16, '科技及資訊': 17, '國防': 18, '經濟': 19, '財政': 20,
    '預算及決算': 21, '教育及文化': 22, '交通': 23, '司法': 24, '法制': 25,
    '社會福利及衛生環境': 26, '程序': 27, '紀律': 28, '修憲': 29, '經費稽核': 30,
    '外交及國防': 35, '司法及法制': 36,
    # 改名的委員會沿用現行代號（Ronny 2026-12-27，跟立法院慣例一樣）
    '衛生環境及勞工': 26, '衛生環境及社會福利': 26, '內政及民族': 15, '經濟及能源': 19,
    '社會福利及環境衛生': 26,  # 公報誤植
}
FW = str.maketrans('０１２３４５６７８９', '0123456789')
CN = {'一': 1, '二': 2, '三': 3, '四': 4, '五': 5, '六': 6, '七': 7, '八': 8, '九': 9, '十': 10}

HEAD = re.compile(r'^立法院第(\d+)屆第(\d+)會?期(.*?)(會議紀錄|會議議事錄|會議議事紀錄|議事錄|紀錄|會議（秘密會議）議事錄|會議（秘密會議）紀錄)$')
DATE = re.compile(r'(?:中華民國)?(\d+)年(\d+)月(\d+)日')


WD = '一二三四五六日'


def parse_dates(t):
    """「中華民國98年12月14日（星期一）、16日（星期三）」→ [(日期, 是否用星期改過年份)]。
    年份可能是民國或西元；星期對不上時試前後一年（公報偶有年份印錯）。"""
    out = []
    y = mo = None
    for m in re.finditer(r'(?:(\d+)年)?(?:(\d+)月)?(\d+)(?:日(?:[（(]星期(.)[)）])?|(?=[（(]星期(.)[)）]))', t):
        if m[1]:
            y = int(m[1])
        if m[2]:
            mo = int(m[2])
        if y is None or mo is None:
            continue
        yy = y if y > 1911 else y + 1911
        try:
            d = datetime.date(yy, mo, int(m[3]))
        except ValueError:
            continue
        fixed = False
        wd = m[4] or m[5]
        if wd and wd in WD and d.weekday() != WD.index(wd):
            for dy in (1, -1):
                try:
                    d2 = d.replace(year=yy + dy)
                except ValueError:
                    continue
                if d2.weekday() == WD.index(wd):
                    d, fixed = d2, True
                    break
        out.append((d.isoformat(), fixed))
    return out


def norm(s):
    return re.sub(r'\s+', '', s).translate(FW)


def head_norm(line):
    """標題的寫法差異：第 6 屆有「第一次聯席會議」（國字會次）、「(秘密會議)」（半形括號）"""
    def cn(m):
        t = m[1]
        n = CN[t] if len(t) == 1 else (10 + CN[t[1]] if t[0] == '十' else CN[t[0]] * 10 + (CN[t[2]] if len(t) == 3 else 0))
        return f'第{n}次'
    line = re.sub(r'第([一二三四五六七八九十]{1,3})次', cn, line)
    return line.replace('(', '（').replace(')', '）')


def committee_codes(names):
    # 「經濟、財政兩委員會」「內政委員會、經濟委員會」「經濟及交通四委員會」→ 代號；委員會名稱本身也有「及」，對不到才拆
    names = re.sub(r'[兩二三四五六七八2-9]?委員會?$', '', names)
    codes = []
    for n in re.split(r'[、，,]', names):
        n = re.sub(r'委員會?', '', n).strip()
        if not n:
            continue
        if n in COMMITTEES:
            codes.append(COMMITTEES[n])
            continue
        # 「經濟及交通」：從各個「及／與」切開，兩邊都是委員會才算
        for i, ch in enumerate(n):
            if ch in '及與' and n[:i] in COMMITTEES and n[i + 1:] in COMMITTEES:
                codes += [COMMITTEES[n[:i]], COMMITTEES[n[i + 1:]]]
                break
        else:
            return None
    return codes or None


def classify(term, sess, body):
    """body 是「會期」和「會議紀錄」之間的字。回傳 (種類, 代碼, 會次, 委員會代號)"""
    body = re.sub(r'(全體委員會?|委員會?|會議?)$', '', body)
    m = re.fullmatch(r'第(\d+)次', body)
    if m:
        return '院會', f'院會-{term}-{sess}-{m[1]}', int(m[1]), None
    m = re.fullmatch(r'第(\d+)次臨時會第(\d+)次', body)
    if m:
        return '臨時會院會', f'臨時會院會-{term}-{sess}-{m[1]}-{m[2]}', int(m[2]), None
    # 臨時會的委員會、聯席會議、全院委員會：「第1次臨時會經濟委員會第1次全體委員會議」→ 臨時會委員會-屆-會期-臨時會次-代號-會次
    m = re.fullmatch(r'第(\d+)次臨時會(.+)', body)
    if m and not re.fullmatch(r'第\d+次', m[2]):
        mtype, code, no, codes = classify(term, sess, m[2])
        if code:
            p = code.split('-')
            code = '-'.join(['臨時會' + p[0], p[1], p[2], m[1]] + p[3:])
            return '臨時會' + mtype, code, no, codes
        return mtype, None, no, codes
    m = re.fullmatch(r'第(\d+)次全院(?:委員)?', body)
    if m:
        return '全院委員會', f'全院委員會-{term}-{sess}-{m[1]}', int(m[1]), None
    if '公聽' in body:
        return '公聽會', None, None, None
    if '黨團協商' in body:
        return '黨團協商', None, None, None
    if '談話' in body:
        return '其他會議', None, None, None   # 全院委員談話會：跟 ppg 時期一樣歸其他會議（2026-12-29 Ronny）
    # 第 6 屆總預算分組審查：「審查95年度中央政府總預算案第11組第1次」「…附屬單位預算及綜計表（營業部分）第3組第1次聯席」，
    # 標題沒有委員會，restore-meet-from-gazette.py 用主席和組別推委員會
    # 有些標題寫了是哪幾個委員會聯席：「…第12組第1次會議（衛生環境及社會福利、預算及決算、內政及民族三委員會聯席）」
    # 「國防、外交及僑務兩委員會聯席會議審查97年度中央政府總預算案第4組第3次」，就用標題的委員會
    m = re.fullmatch(r'(?:(.+?)聯席會議)?審查.*?預算.*?第(\d+)組第(\d+)次(?:聯席)?(?:會議)?(?:[（(](.+?)聯席[）)])?', body)
    if m:
        named = m[4] or m[1]
        return '委員會預算審查', None, int(m[3]), (committee_codes(named) if named else None)
    m = re.fullmatch(r'(.+?)委員會審查.*?預算.*?第(\d+)次', body)
    if m:
        codes = committee_codes(m[1])
        return '委員會預算審查', None, int(m[2]), codes
    # 「預算及決算委員會」是委員會名稱（第 6 屆以前），不是預算審查
    if '預算' in body.replace('預算及決算', ''):
        return '預算審查', None, None, None
    m = re.fullmatch(r'(.+?)第(\d+)次聯席(?:委員)?', body) or re.fullmatch(r'(.+?)聯席會?(?:議)?第(\d+)次', body)
    if m:
        codes = committee_codes(m[1])
        if codes:
            return '聯席會議', f'聯席會議-{term}-{sess}-{",".join(map(str, codes))}-{m[2]}', int(m[2]), codes
        return '聯席會議', None, int(m[2]), None
    m = re.fullmatch(r'(.+?)(?:委員會?)?第(\d+)次(?:全體|全|全員)?(?:委員)?(?:秘密)?', body)
    if m and '、' not in m[1]:
        codes = committee_codes(m[1])
        if codes and len(codes) == 1:
            return '委員會', f'委員會-{term}-{sess}-{codes[0]}-{m[2]}', int(m[2]), codes
    return '其他', None, None, None


def parse_book(path):
    gid = re.search(r'(\d{7})\.txt$', path)[1]
    text = open(path, encoding='utf-8', errors='replace').read()
    pages = text.split('\f')
    in_index = False
    for pno, page in enumerate(pages, 1):
        lines = page.split('\n')
        if '本期委員發言紀錄索引' in norm(page) and pno > 3:
            # 書末索引頁：標題後面接事由和頁次，不是內文
            pass
        for i, raw in enumerate(lines):
            # 第 6 屆早期的內文標題前面有編號：「十一、立法院第 6 屆第 1 會期內政及民族委員會第 10 次全體委員會議紀錄」；
            # 同一冊有秘密會議時院會紀錄用大寫編號：「壹、立法院第 7 屆第 2 會期第 2 次秘密會議紀錄」「貳、…第 14 次會議紀錄」
            line = re.sub(r'^[一二三四五六七八九十壹貳參肆伍陸柒捌玖拾]+、(?=立法院第)', '', norm(raw))
            if not line.startswith('立法院第'):
                continue
            line = head_norm(line)
            # 標題太長斷成兩行：接下一行再試
            cand = [line]
            if i + 1 < len(lines):
                cand.append(head_norm(line + norm(lines[i + 1])))
            for c in cand:
                m = HEAD.match(c)
                if m:
                    break
            else:
                continue
            term, sess, body, kind = int(m[1]), int(m[2]), m[3], m[4]
            # 一個標題寫兩場會議：「…第8次全體委員會議、…第1次聯席委員會議紀錄」→ 拆開各算一場
            parts = [p for p in re.split(r'(?<=會議)[、；]?(?=.+第\d+次)', body) if p]
            for part in parts:
                yield from make_records(gid, pno, c, kind, term, sess, part, lines, i)


def make_records(gid, pno, c, kind, term, sess, body, lines, i):
            mtype, code, no, codes = classify(term, sess, body)
            # 後面幾行找時間、地點、主席；書末索引則是事由與（頁次：…）
            after = [norm(x) for x in lines[i + 1:i + 16]]
            # 時間太長換行：接到「地點」「主席」之前的行
            for k, a in enumerate(after):
                if a.startswith('時間'):
                    j = k + 1
                    # 續行之間可能夾空行（例：院會-7-1-1 議事錄 0970201 第 228 頁「2 月 26 日」前後都空一行）
                    while j < len(after) and (not after[j] or not re.match(r'^(地點|主席|出席|列席|委員出席|立法院)', after[j]) and re.match(r'^(中華民國)?[\d年月日、（）()星期一二三四五六上下午中時分至及]+$', after[j])):
                        after[k] += after[j]
                        after[j] = ''
                        j += 1
                    break
            rec = {
                'gid': gid, 'page': pno, 'title': c, 'kind': '議事錄' if '議事' in kind else '紀錄',
                '屆': term, '會期': sess, '種類': mtype, '會議代碼': code, '會次': no, '委員會代號': codes,
            }
            where = 'toc' if pno <= 3 else 'body'
            for a in after:
                if a.startswith('立法院第'):
                    # 下一個標題（例：紀錄後面接上次會議的議事錄），不要拿它的時間
                    break
                if a.startswith('時間') and '時間' not in rec:
                    rec['時間'] = a[2:].lstrip('：')
                    ds = parse_dates(rec['時間'])
                    rec['日期'] = [d for d, _ in ds]
                    if any(f for _, f in ds):
                        rec['日期依星期修正'] = True
                elif a.startswith('地點') and '地點' not in rec:
                    rec['地點'] = a[2:].lstrip('：')
                elif a.startswith('主席') and '主席' not in rec and not a.startswith('主席：'):
                    rec['主席'] = a[2:].lstrip('：')
                elif '頁次' in a:
                    where = 'index'
                    pm = re.search(r'頁次：?([\d０-９]+)[－-]([\d０-９]+)', a.translate(FW))
                    if pm:
                        rec['頁碼'] = [int(pm[1]), int(pm[2])]
            # 前 3 頁不一定是目次：院會紀錄常從第 2、3 頁開始（例：院會-7-5-16 在 0994601 第 2 頁），標題後面有「時間」就是內文
            if where == 'toc' and '時間' in rec:
                where = 'body'
            rec['位置'] = where
            yield rec


def main():
    out = open(sys.argv[1], 'w')
    for path in sys.argv[2:]:
        for rec in parse_book(path):
            out.write(json.dumps(rec, ensure_ascii=False) + '\n')


if __name__ == '__main__':
    main()
