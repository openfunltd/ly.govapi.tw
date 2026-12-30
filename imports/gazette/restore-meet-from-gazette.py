#!/usr/bin/env python3
"""從公報 PDF 文字還原沒有開放資料的會議（第 7 屆以前）：
  1. gazette_meet.py：內文標題「立法院第N屆第M會期…會議紀錄／議事錄」與後面的時間、地點、主席，每個出現位置一筆
  2. 彙整成每個會議代碼一筆（日期、出現在哪些公報），列出跳號
  3. gazette_toc.py 抽出公報目次，對到會議；沒有會次的公聽會、黨團協商、委員會預算審查、全院委員談話會（其他會議）另外產生會議，
     代碼規則見 docs/meet-id.md（「種類-開會日期[-委員會代號]」，同一天第二場起加 -2、-3）
公報文字是 gazette-txt/{公報編號}.txt（pdftotext -layout）。寫進 meet-data／meet-sub-data 的是 imports/meet/import-meet-from-gazette.php。
用法：restore-meet-from-gazette.py 屆 起公報編號 訖公報編號 [輸出目錄]
  例：restore-meet-from-gazette.py 7 0970101 1010101
  輸出：{輸出目錄}/term{屆}-occ.jsonl（出現位置）、term{屆}-meets.jsonl（會議）、term{屆}-agendas.jsonl（公報目次，帶對到的會議代碼）
  輸出目錄預設 gazette-meet/"""
import collections
import glob
import json
import os
import re
import sys

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, HERE)
from gazette_meet import classify, committee_codes, norm  # noqa: E402
import gazette_meet  # noqa: E402
import gazette_toc  # noqa: E402


def budget_group_committees(occ):
    """第 6 屆總預算分組審查（「審查95年度中央政府總預算案第11組第1次會議」）標題沒有委員會，照審查機關推委員會（Ronny 2026-12-29）：
    0. 標題寫了哪幾個委員會聯席（「…第12組第1次會議（衛生環境及社會福利、預算及決算、內政及民族三委員會聯席）」）就用標題的；
    1. 主席是同一會期哪個委員會的主席（內文委員會紀錄的「主席」欄），聯席會議有好幾位主席就取聯集；
    2. 主席對不到：用同一會期、同一類（總預算／附屬單位預算營業／非營業）、同一組其他場最常見的委員會；
    3. 都沒有：總預算第 N 組照委員會順序是代號 N+14（第 1 組內政及民族 15 … 第 12 組衛生環境及社會福利 26，
       第 6 屆第 2、4、6 會期主席推出來的都符合，審查機關也對得上：第 10 組司法院、法務部，第 11 組總統府）。
    結果寫進 r['委員會代號']，r['預算分組'] 記類別和組別（同一天同一委員會可能開總預算和附屬單位預算兩種分組會議）"""
    def names(c):
        c = re.sub(r'：.*', '', c or '').strip('（）()')
        return [re.sub(r'(召集)?委員', '', x) for x in re.split(r'[、，,]', c) if x]
    chair = collections.defaultdict(collections.Counter)
    for r in occ:
        if r['位置'] == 'body' and r['種類'] == '委員會' and r.get('主席') and r['委員會代號']:
            for n in names(r['主席']):
                chair[(r['屆'], r['會期'], n)][r['委員會代號'][0]] += 1
    groups = []
    for r in occ:
        if r['種類'] != '委員會預算審查':
            continue
        m = re.search(r'審查\d*年度(.*?)第(\d+)組第\d+次', r['title'])
        if not m:
            continue
        kind = '附屬營業' if re.search(r'[（(]營', m[1]) else ('附屬非營業' if '非營' in m[1] else '總預算')
        r['預算分組'] = f'{kind}第{m[2]}組'
        if r['委員會代號']:   # 標題寫了哪幾個委員會聯席
            continue
        codes = set()
        for n in names(r.get('主席')):
            if chair.get((r['屆'], r['會期'], n)):
                codes.add(chair[(r['屆'], r['會期'], n)].most_common(1)[0][0])
        groups.append((r, (r['屆'], r['會期'], kind, int(m[2])), codes))
    major = collections.defaultdict(collections.Counter)
    for r, key, codes in groups:
        for c in codes:
            major[key][c] += 1
    for r, key, codes in groups:
        if not codes and major[key]:
            codes = {major[key].most_common(1)[0][0]}
        if not codes and key[2] == '總預算' and 1 <= key[3] <= 12:
            codes = {key[3] + 14}
        r['委員會代號'] = sorted(codes) or None


def aggregate(R):
    """每個會議代碼一筆；回傳 (會議 dict, 統計文字)"""
    # 聯席會議的委員會順序：第一個是召集委員會，會次也是各召集委員會分開編，所以「內政、司法及法制第1次」和
    # 「司法及法制、內政第1次」可能是兩場（例：聯席會議-7-6-15,36-1 是 2010-11-08，-36,15-1 是 11-18，IVOD 也是兩場）。
    # 內文標題照印的順序；同一組委員會、同一會次的不同順序，日期有重疊才當成同一場（以內文最常見的順序為準）；
    # 但同一天兩個委員會各自召集的話，主席不同（召集委員會的召集委員主持）就是兩場（例：聯席會議-7-1-36,15-1 主席吳清池、
    # -15,36-1 主席李嘉進，都是 2008-05-12，地點也不同）。
    # 目次、索引列的順序常跟內文不同：同一組委員會、同一會次只有一場時對到那一場
    def skey(r):
        return (r['屆'], r['會期'], tuple(sorted(map(str, r['委員會代號']))), r['會次'])


    body_orders = collections.defaultdict(lambda: collections.defaultdict(lambda: {'n': 0, 'dates': set(), 'chairs': set()}))
    for r in R:
        if r['種類'] == '聯席會議' and r['會議代碼'] and r['位置'] == 'body':
            o = body_orders[skey(r)][','.join(map(str, r['委員會代號']))]
            o['n'] += 1
            o['dates'].update(r.get('日期') or [])
            if r['kind'] == '紀錄' and r.get('主席'):
                o['chairs'].add(r['主席'])
    canon = {}          # 原代碼 → 採用的代碼
    groups_of = {}      # skey → [採用的代碼, ...]
    for k, orders in body_orders.items():
        clusters = []   # [[order, ...], dates, chairs]
        for order, o in sorted(orders.items(), key=lambda kv: -kv[1]['n']):
            for c in clusters:
                if (not o['dates'] or not c[1] or (o['dates'] & c[1])) and not (o['chairs'] and c[2] and not (o['chairs'] & c[2])):
                    c[0].append(order)
                    c[1] |= o['dates']
                    c[2] |= o['chairs']
                    break
            else:
                clusters.append([[order], set(o['dates']), set(o['chairs'])])
        groups_of[k] = []
        for orders_in, _, _ in clusters:
            rep = f"聯席會議-{k[0]}-{k[1]}-{orders_in[0]}-{k[3]}"
            groups_of[k].append(rep)
            for order in orders_in:
                canon[f"聯席會議-{k[0]}-{k[1]}-{order}-{k[3]}"] = rep
    for r in R:
        if r['種類'] == '聯席會議' and r['會議代碼'] and r['位置'] != 'body' and r['會議代碼'] not in canon:
            reps = groups_of.get(skey(r), [])
            if len(reps) == 1:
                canon[r['會議代碼']] = reps[0]
    meets = {}
    for r in R:
        code = canon.get(r['會議代碼'], r['會議代碼'])
        if code and code != r['會議代碼']:
            r['委員會代號'] = [int(x) if x.isdigit() else x for x in code.split('-')[3].split(',')]
        if not code:
            continue
        m = meets.setdefault(code, {'會議代碼': code, '種類': r['種類'], '屆': r['屆'], '會期': r['會期'], '會次': r['會次'],
                                    '委員會代號': r['委員會代號'], '標題': set(), '日期': set(), '來源': set(), '紀錄': False, '議事錄': False})
        m['標題'].add(r['title'])
        if r['位置'] == 'body':
            m[r['kind']] = True
            m['日期'].update(r.get('日期', []))
            m.setdefault('_日期', {'紀錄': set(), '議事錄': set()})[r['kind']].update(r.get('日期', []))
            if r.get('日期依星期修正'):
                m['日期依星期修正'] = True
        m['來源'].add(f"{r['gid']}:{r['page']}:{r['位置']}")
    # 紀錄和議事錄日期對不起來時以議事錄為準：紀錄標題偶有印錯（例：0985901 第 252 頁把「審查99年度中央政府總預算案內政委員會
    # 第3次會議」印成「內政委員會第3次全體委員會議」，委員會-7-4-15-3 多出 10/21；委員會-7-7-36-5 紀錄年份印成 98 年）；
    # 多天的院會分兩冊刊登時，各冊紀錄的日期都在議事錄裡，不受影響。對不上的日期記在「日期衝突」，人工看
    conflicts = 0
    for m in meets.values():
        d = m.pop('_日期', None)
        if d and d['議事錄'] and d['紀錄'] - d['議事錄']:
            m['日期衝突'] = sorted(d['紀錄'] - d['議事錄'])
            m['日期'] = set(d['議事錄'])
            conflicts += 1
    for m in meets.values():
        for k in ('標題', '日期', '來源'):
            m[k] = sorted(m[k])
    report = []
    # 跳號
    groups = collections.defaultdict(set)
    for m in meets.values():
        code_key = m['會議代碼'].rsplit('-', 1)[0]
        if m['種類'] == '聯席會議' and m.get('委員會代號'):
            # 會次跟著召集委員會（排第一個）與參加的委員會組合走，其餘委員會的排列順序公報各期不一定一樣
            # （例：第7屆第3會期內政召集五委員會，第1次寫「內政、經濟、財政、交通、司法及法制」、第2次寫「內政、司法及法制、財政、交通及經濟」）
            cs = m['委員會代號']
            code_key = f"聯席會議-{m['屆']}-{m['會期']}-{cs[0]}+" + ','.join(map(str, sorted(cs[1:])))
        key = (m['屆'], m['會期'], m['種類'], code_key)
        groups[key].add(m['會次'])
    total_missing = 0
    rows = []
    for key in sorted(groups, key=lambda k: (k[0], k[1], k[2], k[3])):
        nos = groups[key]
        missing = [n for n in range(1, max(nos) + 1) if n not in nos]
        total_missing += len(missing)
        rows.append((key, len(nos), max(nos), missing))
    report.append(fmt('會議數', len(meets), collections.Counter(m['種類'] for m in meets.values())))
    report.append(fmt('沒有日期', sum(1 for m in meets.values() if not m['日期']), '只在索引或目次', sum(1 for m in meets.values() if not m['紀錄'] and not m['議事錄'])))
    report.append(fmt('跳號合計', total_missing, '紀錄與議事錄日期衝突', conflicts))
    for key, n, mx, missing in rows:
        if missing:
            report.append(fmt(key[3], f'有 {n} 場、最大第 {mx} 次，缺', missing[:20]))
    return meets, report


def fmt(*a):
    return ' '.join(map(str, a))


def link(agendas, occ, meets):
    """公報目次對到會議；回傳另外產生的會議（公聽會、黨團協商、委員會預算審查、其他會議）與統計文字。agendas 直接加上會議代碼、對應方式"""
    report = []
    # 依（委員會代號集合, 日期）、（種類, 日期）找會議
    by_comm_date = collections.defaultdict(list)
    by_type_date = collections.defaultdict(list)
    for code, m in meets.items():
        for d in m['日期']:
            if m['委員會代號']:
                by_comm_date[(tuple(sorted(map(str, m['委員會代號']))), d)].append(code)
            by_type_date[(m['種類'], d)].append(code)

    title_re = re.compile(r'立法院第(\d+)屆第(\d+)會期(.*?)(?:會議)?(?:紀錄|議事錄)')


    def code_from_title(t):
        m = title_re.search(norm(t or ''))
        if not m:
            return None
        return classify(int(m[1]), int(m[2]), m[3])[1]


    # 公聽會、黨團協商：從內文標題（公聽會）與目錄（黨團協商）產生
    extra = {}
    seq = collections.Counter()


    def kind_free(t):
        """去掉標題結尾的「會議紀錄」「議事錄」等，同一場會議的紀錄和議事錄才比得起來"""
        return re.sub(r'(會議)?(（秘密會議）)?(議事)?(紀錄|議事錄|錄)$', '', t)


    def new_code(kind, date, comm):
        base = f'{kind}-{date}' + (f'-{",".join(map(str, comm))}' if comm else '')
        seq[base] += 1
        return base if seq[base] == 1 else f'{base}-{seq[base]}'


    hearings = {}
    for r in occ:
        if r['種類'] != '公聽會' or r['位置'] != 'body' or not r.get('日期'):
            continue
        key = (kind_free(r['title']), r['日期'][0])
        if key in hearings:
            # 同一場的紀錄和議事錄（標題只差結尾）：併成一場，不另編 -2
            extra[hearings[key]]['標題'].append(r['title'])
            extra[hearings[key]]['來源'].append(f"{r['gid']}:{r['page']}:body")
            continue
        m = title_re.search(r['title'])
        comm = None
        cm = re.match(r'(.+?委員會?)', m[3]) if m else None
        if cm:
            comm = committee_codes(cm[1])
        code = new_code('公聽會', r['日期'][0], comm)
        hearings[key] = code
        extra[code] = {'會議代碼': code, '種類': '公聽會', '屆': r['屆'], '會期': r['會期'], '委員會代號': comm,
                       '日期': r['日期'], '標題': [r['title']], '來源': [f"{r['gid']}:{r['page']}:body"]}

    budget_group_committees(occ)
    # 第 7 屆第 1 會期委員會審查總預算的會議另外編次，沒有會議代碼：同樣用「種類-日期-委員會代號」
    for r in occ:
        if r['種類'] != '委員會預算審查' or r['位置'] != 'body' or not r.get('日期') or not r['委員會代號']:
            continue
        # 同一場的紀錄和議事錄標題寫法常不同（「總預算案」「總預算」、有沒有年度），用屆、會期、委員會、會次、日期判斷
        key = ('預算', r['屆'], r['會期'], tuple(r['委員會代號']), r['會次'], r['日期'][0], r.get('預算分組'))
        if key in hearings:
            extra[hearings[key]]['標題'].append(r['title'])
            extra[hearings[key]]['來源'].append(f"{r['gid']}:{r['page']}:body")
            continue
        code = new_code('委員會預算審查', r['日期'][0], r['委員會代號'])
        hearings[key] = code
        extra[code] = {'會議代碼': code, '種類': '委員會預算審查', '屆': r['屆'], '會期': r['會期'], '委員會代號': r['委員會代號'],
                       '會次': r['會次'], '日期': r['日期'], '標題': [r['title']], '來源': [f"{r['gid']}:{r['page']}:body"]}
        for d in r['日期']:
            by_comm_date[(tuple(sorted(map(str, r['委員會代號']))), d)].append(code)

    # 全院委員談話會（休會期間商討是否召開臨時會）：沒有會次，歸「其他會議」，代碼「其他會議-開會日期」（docs/meet-id.md）
    for r in occ:
        if r['種類'] != '其他會議' or r['位置'] != 'body' or not r.get('日期'):
            continue
        # 同一場的紀錄和議事錄標題寫法不同（「全院委員談話會會議紀錄」「談話會議事錄」），用屆、會期、日期判斷
        key = ('談話會', r['屆'], r['會期'], r['日期'][0])
        if key in hearings:
            extra[hearings[key]]['標題'].append(r['title'])
            extra[hearings[key]]['來源'].append(f"{r['gid']}:{r['page']}:body")
            continue
        code = new_code('其他會議', r['日期'][0], None)
        hearings[key] = code
        extra[code] = {'會議代碼': code, '種類': '其他會議', '屆': r['屆'], '會期': r['會期'], '委員會代號': None,
                       '日期': r['日期'], '標題': [r['title']], '來源': [f"{r['gid']}:{r['page']}:body"]}

    # 依頁碼：每冊內文的會議紀錄標題（PDF 頁）
    body_heads = collections.defaultdict(list)
    for r in occ:
        if r['位置'] == 'body':
            body_heads[r['gid']].append(r)
    code_of_occ = {}
    for key, code in hearings.items():
        code_of_occ[key] = code


    def code_by_pages(a):
        lo, hi = a['PDF頁']
        heads = [r for r in body_heads[a['公報編號']] if lo <= r['page'] <= hi]
        for kind in ('紀錄', '議事錄'):
            for r in heads:
                if r['kind'] != kind:
                    continue
                d0 = (r.get('日期') or [None])[0]
                code = r['會議代碼'] or code_of_occ.get((kind_free(r['title']), d0)) \
                or code_of_occ.get(('談話會', r['屆'], r['會期'], d0)) \
                    or code_of_occ.get(('預算', r['屆'], r['會期'], tuple(r['委員會代號'] or []), r['會次'], d0))
                if code:
                    # 召集委員會不同的兩場（例：聯席會議-7-1-20,22-1 和 -22,20-1）都在會議清單裡，內文標題寫哪個就是哪個；
                    # 不在清單裡（委員會排列順序跟彙整採用的不同）才換成採用的代碼
                    return code if code in meets else canon.get(code, code)
        return None


    # 聯席會議的委員會順序以彙整結果為準
    canon = {}
    for code, m in meets.items():
        if '聯席會議' in m['種類']:
            p = code.split('-')
            key = '-'.join(p[:-2] + [','.join(sorted(p[-2].split(',')))] + p[-1:])
            canon[key] = code
    _canon_raw = dict(canon)
    canon = {}
    for r in occ:
        c = r['會議代碼']
        if c and '聯席會議' in r['種類']:
            p = c.split('-')
            key = '-'.join(p[:-2] + [','.join(sorted(p[-2].split(',')))] + p[-1:])
            if key in _canon_raw:
                canon[c] = _canon_raw[key]

    linked = collections.Counter()
    for a in agendas:
        code = None
        how = None
        t = a['類別代碼']
        if t in (1, 2, 4, 9, 25) and a.get('會議'):
            code, how = code_from_title(a['會議']), '目次會議標題'
        elif t == 5:
            code, how = code_from_title(a['案由']), '議事錄標題'
        elif t == 3:
            cm = re.match(r'^(.+?委員會)(?:會議|議|聯席|公聽)', a['案由'])
            comm = committee_codes(cm[1]) if cm else None
            if comm:
                cands = []
                for d in a['會議日期']:
                    cands += by_comm_date.get((tuple(sorted(map(str, comm))), d), [])
                cands = sorted(set(cands))
                if len(cands) == 1:
                    code, how = cands[0], '委員會＋日期'
                elif len(cands) > 1:
                    how = '委員會＋日期對到多場'
                    a['候選會議'] = cands
                if not code and '公聽會' in a['案由'] and a['會議日期']:
                    hs = [c for c in extra if c.startswith(f"公聽會-{a['會議日期'][0]}")]
                    if len(hs) == 1:
                        code, how = hs[0], '公聽會日期'
        elif t == 8 and a['會議日期']:
            code = new_code('黨團協商', a['會議日期'][0], None)
            how = '黨團協商'
            extra[code] = {'會議代碼': code, '種類': '黨團協商', '屆': None, '會期': None, '委員會代號': None,
                           '日期': a['會議日期'], '標題': [a['案由']], '召集': a.get('召集'), '來源': [a['公報議程編號']]}
        if t in (1, 2, 3, 4, 9, 25):
            pcode = code_by_pages(a)
            if pcode:
                if code and code != pcode:
                    a['日期或標題對到'] = code
                code, how = pcode, '頁碼'
        if code and code not in meets and code not in extra:
            how = (how or '') + '（會議清單沒有）'
        a['會議代碼'] = code
        a['對應方式'] = how
        linked[(t, how)] += 1

    for k, v in sorted(linked.items(), key=lambda kv: (kv[0][0] or 0, str(kv[0][1]))):
        report.append(fmt('目次類別', k[0], k[1], v))
    report.append(fmt('另外產生', collections.Counter(m['種類'] for m in extra.values())))
    return extra, report


def main():
    term, lo, hi = int(sys.argv[1]), sys.argv[2], sys.argv[3]
    out_dir = sys.argv[4] if len(sys.argv) > 4 else os.path.join(HERE, 'gazette-meet')
    os.makedirs(out_dir, exist_ok=True)
    books = [p for p in sorted(glob.glob(os.path.join(HERE, 'gazette-txt', '*.txt')))
             if re.fullmatch(r'\d{7}', os.path.basename(p)[:-4]) and lo <= os.path.basename(p)[:-4] <= hi]
    occ = [r for p in books for r in gazette_meet.parse_book(p) if r['屆'] == term]
    agendas = [a for p in books for a in gazette_toc.parse_book(p)]
    meets, report = aggregate([dict(r) for r in occ])
    extra, report2 = link(agendas, occ, meets)
    for code, m in extra.items():
        m['另外產生'] = True
        m['標題'] = list(dict.fromkeys(m['標題']))
        meets[code] = m
    with open(os.path.join(out_dir, f'term{term}-occ.jsonl'), 'w') as f:
        for r in occ:
            f.write(json.dumps(r, ensure_ascii=False) + '\n')
    with open(os.path.join(out_dir, f'term{term}-meets.jsonl'), 'w') as f:
        for code in sorted(meets):
            f.write(json.dumps(meets[code], ensure_ascii=False) + '\n')
    with open(os.path.join(out_dir, f'term{term}-agendas.jsonl'), 'w') as f:
        for a in agendas:
            f.write(json.dumps(a, ensure_ascii=False) + '\n')
    print(f'公報 {len(books)} 冊，出現位置 {len(occ)} 筆，目次 {len(agendas)} 條')
    print('\n'.join(report + report2))


if __name__ == '__main__':
    main()
