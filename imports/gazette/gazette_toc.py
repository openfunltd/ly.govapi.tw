#!/usr/bin/env python3
"""從公報文字（pdftotext -layout）的目次抽出公報目錄：每一條一筆（類別、會議日期、案由、起訖頁碼）。
由 restore-meet-from-gazette.py 呼叫；單獨用：gazette_toc.py out.jsonl 公報txt...
類別代碼沿用開放資料：1 院會、2 國是論壇、3 委員會、4 質詢事項、5 議事錄、7 發言紀錄索引、8 黨團協商紀錄、25 全院委員談話會"""
import json
import re
import sys

sys.path.insert(0, __file__.rsplit('/', 1)[0])
from gazette_meet import norm, parse_dates  # noqa: E402

SECTIONS = {
    '院會紀錄': 1, '委員會紀錄': 3, '質詢事項': 4, '議事錄': 5, '黨團協商紀錄': 8,
}
PAGES = re.compile(r'[（(]([\d０-９]+)(?:[～~－-]([\d０-９]+))?[）)]$')
BODY_HEADER = re.compile(r'立法院公報\s+第\s*\d+\s*卷\s*第\s*\d+\s*期')
DATE_LINE = re.compile(r'^[\d年月日、（）()星期一二三四五六日]+$')


def toc_lines(text):
    """回傳目次的每一行、目次頁數（內文第 1 頁 = PDF 第 目次頁數+1 頁）"""
    pages = text.split('\f')
    out = []
    n = 0
    for p in pages:
        if BODY_HEADER.search(p):
            break
        out += p.split('\n')
        n += 1
    return out, n


def page_map(text):
    """印刷頁碼 → PDF 頁（內文每頁最後一行是頁碼；中間有插頁時差值會變）"""
    out = {}
    for i, p in enumerate(text.split('\f'), 1):
        lines = [l.strip() for l in p.split('\n') if l.strip()]
        if lines and BODY_HEADER.search(lines[0]) and re.fullmatch(r'\d+', lines[-1]):
            out.setdefault(int(lines[-1]), i)
    return out


def to_pdf(pmap, offset, n):
    if n in pmap:
        return pmap[n]
    # 該頁沒抓到頁碼：用最近一個有頁碼的頁推
    near = [k for k in pmap if abs(k - n) <= 5]
    if near:
        k = min(near, key=lambda k: abs(k - n))
        return pmap[k] + (n - k)
    return n + offset


def page_offset(text):
    """PDF 頁 - 印刷頁碼：內文每頁最後一行是頁碼，取最常見的差"""
    import collections
    c = collections.Counter()
    for i, p in enumerate(text.split('\f'), 1):
        lines = [l.strip() for l in p.split('\n') if l.strip()]
        if lines and BODY_HEADER.search(lines[0]) and re.fullmatch(r'\d+', lines[-1]):
            c[i - int(lines[-1])] += 1
    return c.most_common(1)[0][0] if c else None


def parse_book(path):
    gid = re.search(r'(\d{7})\.txt$', path)[1]
    text = open(path, encoding='utf-8', errors='replace').read()
    section = None
    dates = []
    meeting = None
    buf = ''
    no = 0
    committee = None
    date_text = ''
    last_date = False
    lines, toc_pages = toc_lines(text)
    offset = page_offset(text)
    pmap = page_map(text)
    if offset is None:
        offset = toc_pages
    for raw in lines:
        line = norm(raw)
        if not line:
            continue
        was_date, last_date = last_date, False
        # 封面：英文刊名、卷期、總號
        if line.startswith('TheLegislativeYuanGazette') or re.fullmatch(r'第\d+卷第\d+期', line):
            continue
        # 早年封面資訊欄
        if re.match(r'^(本期冊別|本期期數|出版日期|發行|全年|訂購處|地址|電話|網址|中華郵政|印刷|定價|零售|國內|國外|GPN|ISSN)', line):
            continue
        # 「院會紀錄 97年2月29日（星期五）、3月4日（星期二） 頁次」：分類和日期在同一行
        sm = re.match(r'^(院會紀錄|委員會紀錄|議事錄|質詢事項|黨團協商紀錄)([\d年月日、（）()星期一二三四五六日]*)(頁次)?$', line)
        if sm and not buf and (sm[2] or sm[3]):
            section = sm[1]
            committee = None
            meeting = None
            date_text = sm[2] or ''
            dates = [d for d, _ in parse_dates(date_text)]
            last_date = True
            continue
        # 封面的總號、頁數（「3901 6 ~ 6」）
        if re.fullmatch(r'[\d~～]+', line):
            continue
        if line == '目次':
            buf = ''
            continue
        # 委員會紀錄：「內政委員會會議    一、審查…」名稱和案由中間隔一段空白；只有名稱的一行是多日會議，下面接日期
        cm = re.match(r'^\s*(\S+委員會會議|\S+委員會議)(?:\s{2,}(.*))?$', raw)
        if cm and not buf and section == '委員會紀錄':
            committee = norm(cm[1])
            if not cm[2]:
                buf = committee
                continue
        if not line or re.fullmatch(r'\d+(第.冊|全一冊)?', line) or line in ('頁次', '目次'):
            continue
        if line.startswith('中華民國') and '出版' in line:
            continue
        # 「104年12月16日（星期三）、…頁次」：日期行後面可能黏著「頁次」
        dl = line.replace('頁次', '')
        if (not buf or buf == committee) and dl and DATE_LINE.match(dl) and ('日' in dl or '星期' in dl):
            # 日期太長換行：接在上一行日期後面一起解析
            date_text = (date_text + dl) if was_date else dl
            dates = [d for d, _ in parse_dates(date_text)]
            last_date = True
            # 日期換行接續（「（星期五）」單獨一行）不覆蓋
            continue
        if not buf and line in SECTIONS:
            section = line
            committee = None
            dates = []
            meeting = None
            continue
        if not buf and re.match(r'^立法院第\d+屆.*(紀錄|議事錄)$', line):
            meeting = line
            continue
        if not buf and line in ('報告事項', '討論事項', '甲、行政院答復部分', '乙、本院委員質詢部分') and section != '質詢事項':
            # 院會的「討論事項」是小標；「報告事項……（1～40）」有頁碼的才算一條
            continue
        buf += line
        m = PAGES.search(buf)
        if not m:
            continue
        subject = re.sub(r'[…\.．·]{2,}', '', buf[:m.start()]).strip()
        start = int(m[1].translate(str.maketrans('０１２３４５６７８９', '0123456789')))
        end = int((m[2] or m[1]).translate(str.maketrans('０１２３４５６７８９', '0123456789')))
        buf = ''
        convener = None
        # 黨團協商紀錄：「國民黨黨團召集協商 103年5月26日（星期一）、… 案由」
        pm2 = re.match(r'^(\S+?黨團召集協商)((?:\d+年\d+月\d+日[（(]星期.[)）]、?)+)(.*)$', subject)
        if pm2:
            convener = pm2[1]
            dates = [d for d, _ in parse_dates(pm2[2])]
            subject = pm2[3]
        if section == '委員會紀錄' and committee and not re.match(r'^\S*委員會', subject):
            subject = committee + subject
        code = SECTIONS.get(section)
        if subject == '國是論壇':
            code = 2
        elif '發言紀錄索引' in subject:
            code = 7
        elif '談話會' in subject:
            code = 25
        elif subject == '質詢事項' or re.match(r'^[甲乙丙丁]、', subject):
            code = 4
        elif code == 1 and re.search(r'同意─$', subject):
            # 人事同意權案
            code = 9
        no += 1
        yield {
            '公報議程編號': f'{gid}_{no:05d}', '公報編號': gid, '目錄編號': no, '類別代碼': code,
            '分類': section, '會議': meeting, '會議日期': dates if code != 7 else [],
            '案由': subject, '召集': convener, '起始頁碼': start, '結束頁碼': end, '頁碼差': offset, 'PDF頁': [to_pdf(pmap, offset or toc_pages, start), to_pdf(pmap, offset or toc_pages, end)],
        }


def main():
    out = open(sys.argv[1], 'w')
    for path in sys.argv[2:]:
        for rec in parse_book(path):
            out.write(json.dumps(rec, ensure_ascii=False) + '\n')


if __name__ == '__main__':
    main()
