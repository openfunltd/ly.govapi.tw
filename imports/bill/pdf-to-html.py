#!/usr/bin/env python3
"""議案關係文書只有 PDF（沒有 doc）時，轉成跟 tika 一樣格式的 HTML，讓 BillParser::parseTikaBillDoc 照常解析對照表。

  python3 pdf-to-html.py a.pdf [b.pdf …] > out.html

關係文書的 PDF 是文字型（不是掃描）。對照表每一欄都有直線，條文之間的橫線是每欄各畫一段，
pdftotext -layout 會讓欄位錯位，所以改用座標：
- 直線（高 > 50）定欄；同一個 y 上各段橫線加起來涵蓋九成表寬才算分列線（只畫在某幾欄的短線不算）
- 表頭在直線上方（例：1060503070300200 表頭 y 350～369、直線從 371 開始），往上找最近一條涵蓋整張表的橫線當表格上緣
- 標題：同一頁表格上方、前一張表之後的文字（例：「審查會通過行政院函請審議「…」…條文對照表」），去掉空白
- 跨頁：下一頁的欄位位置一樣、頂端沒有分列線，就接在上一列後面
表格外的文字照行輸出成 <p>（BillParser 從 <p> 找院總號、案由等）。
2026-12-26 試 1060503070300200（82 頁，8 條）、1020523070201500、1041015070200800，條文與審查結果都切得出來
"""
import html
import re
import sys

import pymupdf

MARKER = '<meta name="X-TIKA:Parsed-By" content="org.apache.tika.parser.CompositeParser"/>'


def norm(s):
    # 中文字之間的空白（PDF 分散對齊，例：「審 查 會 通 過」）拿掉，英數之間的保留；
    # 條號後面的大空白（「第三十五條    汽車駕駛人」）換成全形空白，BillParser 靠它切條號
    s = re.sub(r'^(（[^）]{2,14}）)?(第[一二三四五六七八九十百零]+條(之[一二三四五六七八九十]+)?)\s+', lambda m: (m.group(1) or '') + m.group(2) + '\u3000', s.strip())
    s = re.sub(r'[ \t]+', ' ', s).strip()
    return re.sub(r'(?<=[^\x00-\x7f]) (?=[^\x00-\x7f])|(?<=[^\x00-\x7f]) (?=\d)|(?<=\d) (?=[^\x00-\x7f])', '', s)


def page_lines(words, x0=None, x1=float('inf'), y0=None, y1=float('inf')):
    """words → 依 y 分行的文字（可限定範圍）"""
    sel = [w for w in words if (x0 is None or x0 <= (w[0] + w[2]) / 2 < x1) and (y0 is None or y0 <= (w[1] + w[3]) / 2) and (w[1] + w[3]) / 2 < y1]
    lines = []
    for w in sorted(sel, key=lambda w: (w[1], w[0])):
        if lines and abs(lines[-1][0] - w[1]) < 3:
            lines[-1][1].append(w)
        else:
            lines.append([w[1], [w]])
    return [(y, ' '.join(x[4] for x in sorted(ws, key=lambda x: x[0]))) for y, ws in lines]


def cell_p(line):
    # 跟 doc 轉出來的一樣：「審查會：」「委員○○等N人提案：」這類標記是粗體（BillParser 靠它找審查會說明、各提案）
    m = re.match(r'^((審查會|[^：]{2,24}提案)：)(.*)$', line)
    if m:
        return f'<p><b>{html.escape(m.group(1))}</b>{html.escape(m.group(3))}</p>'
    return f'<p>{html.escape(line)}</p>'


def convert(paths):
    out, tables = [], []
    cur_table = cur_row = prev_cols = None
    for path in paths:
        doc = pymupdf.open(path)
        for p in doc:
            dr = p.get_drawings()
            words = p.get_text('words')
            vlines = [d['rect'] for d in dr if d['rect'].width < 2 and d['rect'].height > 50]
            vs = sorted({round(r.x0) for r in vlines})
            if len(vs) < 3:
                cur_table = cur_row = prev_cols = None
                for _, t in page_lines(words):
                    out.append(('p', t))
                continue
            width = vs[-1] - vs[0]
            # 上下緣用同一組 x 上的所有直線段（續頁最上面跨頁那段的直線很短，只看長線會漏掉）
            segs = [d['rect'] for d in dr if d['rect'].width < 2 and d['rect'].height > 3 and any(abs(d['rect'].x0 - x) < 2 for x in vs)]
            top = min(r.y0 for r in segs)
            bot = max(r.y1 for r in segs)
            # 有些頁的直線沒畫到最後一行：欄位範圍內、直線下方的字也算表格
            # 只接緊接在下面（行距 20pt 內）的字，頁尾頁碼（例：「委75」）不算
            for w in sorted((w for w in words if vs[0] <= (w[0] + w[2]) / 2 < vs[-1] and w[1] > bot - 5), key=lambda w: w[1]):
                if w[1] - bot > 20:
                    break
                bot = max(bot, w[3] + 1)
            cover = {}
            for d in dr:
                r = d['rect']
                if r.height < 2 and r.width > 5 and r.x0 >= vs[0] - 3 and r.x1 <= vs[-1] + 3:
                    cover[round(r.y0)] = cover.get(round(r.y0), 0) + r.width
            seps = sorted(y for y, w in cover.items() if w > 0.9 * width)
            # 表頭在直線上方：往上 40pt 內最近一條分列線當上緣
            above = [y for y in seps if top - 40 <= y < top - 1]
            if above:
                top = max(above)
            cuts = [top] + [y for y in seps if top + 3 < y < bot - 3] + [bot]
            # 表格上方的文字：標題（新表）或一般段落
            # 只取表格寬度範圍內的字（頁緣直排的「討 21」頁碼不算）
            pre = [t for y, t in page_lines(words, vs[0] - 5, vs[-1] + 5, y1=top) if not re.fullmatch(r'[^\d]{0,2}\s*\d+', t.strip())]
            continued = cur_table is not None and prev_cols == vs and not pre
            if not continued:
                title = norm(''.join(pre[-12:])) if pre else ''
                # 標題多欄排版（「審查會通過／委員○○提案／現行法」疊在中間）時，照行讀會把後面的字接在「對照表」後面
                # （1080102070300600：「…條文對照表現行法」），BillParser 要標題以「對照表」結尾才認
                if '對照表' in title:
                    title = title[:title.rindex('對照表') + 3]
                else:
                    # 標題在前幾頁（1070417070300500：「…條文對照表」之後接了兩頁提案委員名單才開始表格）：
                    # 往回找上一張表之後、最近一行有「對照表」的文字
                    for kind, v in reversed(out[-150:]):
                        if kind == 'table':
                            break
                        t = norm(v)
                        if '對照表' in t:
                            title = t[:t.rindex('對照表') + 3]
                            break
                for t in pre[:-12]:
                    out.append(('p', t))
                cur_table = {'title': title, 'rows': []}
                out.append(('table', cur_table))
                cur_row = None
            for i in range(len(cuts) - 1):
                cells = []
                for k in range(len(vs) - 1):
                    cells.append([norm(t) for _, t in page_lines(words, vs[k], vs[k + 1], cuts[i], cuts[i + 1]) if norm(t)])
                if not any(cells):
                    continue
                # 續頁第一段：第一欄不是「（修正通過）」這類審查結果、也不是「第○條」開頭，就是上一列跨頁的後半
                # （每頁表格頂端都有外框線，不能用線判斷）
                # 只看第一欄：第一欄是空的（其他欄還沒寫完）也是續列
                starts_row = cells[0] and re.match(r'^（[^）]{2,14}）|^第[一二三四五六七八九十百零]+條', cells[0][0])
                if i == 0 and continued and cur_row is not None and not starts_row:
                    cur_row[:] = [a + b for a, b in zip(cur_row, cells)]
                else:
                    cur_row = cells
                    cur_table['rows'].append(cur_row)
            for _, t in page_lines(words, vs[0] - 5, vs[-1] + 5, y0=bot):
                if not re.fullmatch(r'[^\d]{0,2}\s*\d+', t.strip()):
                    out.append(('p', t))
            prev_cols = vs
    h = ['<html><head>', MARKER, '</head><body>']
    for kind, v in out:
        if kind == 'p':
            h.append(f'<p>{html.escape(v)}</p>')
        else:
            ncol = max((len(r) for r in v['rows']), default=1)
            h.append('<table>')
            if v['title']:
                h.append(f'<tr><td colspan="{ncol}">{html.escape(v["title"])}</td></tr>')
            for r in v['rows']:
                h.append('<tr>' + ''.join('<td>' + ''.join(cell_p(x) for x in c) + '</td>' for c in r) + '</tr>')
            h.append('</table>')
    h.append('</body></html>')
    return '\n'.join(h)


if __name__ == '__main__':
    sys.stdout.write(convert(sys.argv[1:]))
