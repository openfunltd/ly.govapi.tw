#!/usr/bin/env python3
"""
公報發言 ↔ Full 影片 AI 逐字稿（whisperx）對齊，找出每則發言實際開始的時間。

公報只有少數時鐘戳記（「（9時21分）」、休息／繼續開會），其餘發言的時間是往前沿用最近的戳記（interpolated），
一段兩小時的院會可能全部標成同一個時間。Full 影片有 AI 逐字稿的會議，拿逐字稿把發言一則一則對回去。

  1. 一場會議（同一份公報文件所屬的會議）所有有逐字稿的 Full 依開始時間串成一條時間軸
     （跨天續會也在同一條上；不用公報文件的日期挑影片，續會文件的日期常是最後一天）。
  2. 逐字稿轉繁體（OpenCC）、「第七款」轉「第7款」，其他數字兩邊都拿掉（公報「107位」、逐字稿「一百零七位」）。
  3. 每則發言取開頭 40 字：雙字詞投票找候選起點，再用 SequenceMatcher 驗證相似度。
     同一份文件裡只往後找（下一則不能比上一則早），視窗 40 分鐘（16 字以下的短句 3 分鐘），候選位置相似度差不多時取最早的；視窗內找不到（休息、跨天）時，
     16 字以上的句子可以往後整條找（相似度要 0.7 以上，制式短句不拿來重新定錨）。
  4. 只對「發言」「主席程序」：附件、表決名單、標題不是念出來的；報告事項「一併宣讀」的那串
     「請問院會…有無異議」實際上沒念，對不到是對的。

結果存 speech-time-align/{lcidc}.json，key 是 block_line-block_part（不用 seq：parser 改版 seq 會變），
附發言文字的 md5 前 10 碼給 import-speech 核對。import-speech 建發言時套用：對到的標 time_source=ai-transcript，
沒對到的在前後兩個對到的點之間依字數內插。

使用：
  python3 align-speech-time.py                       # 有逐字稿、輸入有變的文件全部重算
  python3 align-speech-time.py 1156001_00002         # 指定文件
  meet_id=院會-11-5-18 python3 align-speech-time.py  # 指定會議
  force=1 / dry=1（只印統計不寫檔）/ show=1（列出每則對齊結果）
"""

import bisect, collections, datetime, glob, hashlib, json, os, re, sys
from difflib import SequenceMatcher

import opencc

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, os.path.join(HERE, '..', 'segment'))
import lyapi_es  # noqa: E402

IVOD_DIR = os.path.join(HERE, '..', 'ivod')
STATE_DIR = os.path.join(HERE, 'speech-state')
OUT_DIR = os.path.join(HERE, 'speech-time-align')
VERSION = 3

QLEN = 40            # 每則發言拿開頭幾個字去找
WIN_SEC = 2400       # 定錨後往後找的視窗
WIN_SHORT = 180      # 16 字以下的短句只往後找 3 分鐘
TH = 0.45            # 視窗內接受的相似度（16 字以上）
TH_SHORT = 0.75      # 16 字以下的短句
TH_FIRST = 0.7       # 每份文件第一個定錨點
TH_REANCHOR = 0.7    # 視窗外重新定錨
WEAK_LEN = 30        # 短於這個字數、或相似度低於 WEAK_SC 的對齊點是「弱定錨」：
WEAK_SC = 0.8        #   後面的長句若在它之前對得上，就判定它對錯（主席「謝謝○委員」這類制式句常跳到後面）
WEAK_MAX_DROP = 2
GAP_NARROW = 180     # 第二輪：前後對齊點相隔 3 分鐘以內的夾縫放寬門檻
TH_GAP = 0.35
TH_GAP_SHORT = 0.55
SPOKEN = ('發言', '主席程序')

S2T = opencc.OpenCC('s2t')
STRIP = re.compile(r'[^一-鿿A-Za-z0-9]')
CN = {'零': 0, '〇': 0, '一': 1, '二': 2, '兩': 2, '三': 3, '四': 4, '五': 5, '六': 6, '七': 7, '八': 8, '九': 9}
R_DI = re.compile(r'第([零〇一二兩三四五六七八九十百千]+)')
R_NUM = re.compile(r'(?<!第)(?<![0-9])[0-9]+')


def cn2int(t):
    n, cur = 0, 0
    for ch in t:
        if ch in CN:
            cur = CN[ch]
        elif ch == '十':
            n += (cur or 1) * 10; cur = 0
        elif ch == '百':
            n += (cur or 1) * 100; cur = 0
        elif ch == '千':
            n += (cur or 1) * 1000; cur = 0
    return n + cur


def clean(s):
    s = R_DI.sub(lambda m: '第' + str(cn2int(m.group(1))), s or '')
    return STRIP.sub('', R_NUM.sub('', s))


# ───────────────────────── 時間軸 ─────────────────────────

def load_full(vid):
    """ivod-data/{id}.json → (開始時間 epoch, whisperx 句子)；沒有逐字稿回傳 None"""
    path = os.path.join(IVOD_DIR, 'ivod-data', f'{vid}.json')
    if not os.path.exists(path):
        return None
    d = json.load(open(path))
    segs = (d.get('transcript') or {}).get('whisperx') or []
    if not segs or not d.get('start_time'):
        return None
    return datetime.datetime.fromisoformat(d['start_time']).timestamp(), segs


class Timeline:
    """多支 Full 串成一條：clean 後的字串、每個字的絕對時間（秒）、出自哪支影片、雙字詞索引"""

    def __init__(self, vids):
        chars, times, owner = [], [], []
        self.starts = {}
        loaded = []
        for v in vids:
            f = load_full(v)
            if f:
                loaded.append((f[0], v, f[1]))
        for t0, v, segs in sorted(loaded):
            self.starts[v] = t0
            for s in sorted(segs, key=lambda s: s['start']):
                c = clean(S2T.convert(s.get('text') or ''))
                for k, ch in enumerate(c):
                    chars.append(ch)
                    times.append(t0 + s['start'] + (s['end'] - s['start']) * k / max(len(c), 1))
                    owner.append(v)
        self.text = ''.join(chars)
        self.times = times
        self.owner = owner
        self.idx = collections.defaultdict(list)
        for p in range(len(self.text) - 1):
            self.idx[self.text[p:p + 2]].append(p)

    def locate(self, q, lo, hi):
        """雙字詞投票找候選起點，再用 SequenceMatcher 驗證；回傳 (起點, 相似度)"""
        votes = collections.Counter()
        for k in range(len(q) - 1):
            for p in self.idx.get(q[k:k + 2], ()):
                if lo <= p - k < hi:
                    votes[(p - k) // 4] += 1
        if not votes:
            return None, 0.0
        score = {b: votes[b] + (votes.get(b - 1, 0) + votes.get(b + 1, 0)) * .5 for b in votes}
        top = sorted(score, key=lambda b: -score[b])[:6]
        cands = []
        for b in top:
            p = b * 4
            a0 = max(p - 4, 0)
            sm = SequenceMatcher(None, q, self.text[a0:p + int(len(q) * 1.3) + 4], autojunk=False)
            mb = sm.get_matching_blocks()
            sc = sum(m.size for m in mb) / len(q)
            blocks = [m for m in mb if m.size >= 3] or [m for m in mb if m.size]
            if blocks:
                p = max(a0 + blocks[0].b - blocks[0].a, 0)
            cands.append((p, sc))
        best = max(sc for p, sc in cands)
        # 相似度差不多的取最早的：發言是依序的，制式句（「謝謝○委員，請○委員質詢」）後面還會再出現
        return min((c for c in cands if c[1] >= best - 0.1), key=lambda c: c[0])


def align_doc(docs, tl):
    """一份文件的發言（依 seq）→ {seq: (位置, 相似度)}"""
    out = {}
    pos, last, anchored = 0, -1, False
    spos, weak = 0, []                       # 最後一個強定錨點之後的位置、之後的弱定錨點（seq）
    n = len(tl.text)
    for d in docs:
        if d.get('kind') not in SPOKEN:
            continue
        c = clean(d.get('text'))
        if len(c) < 4:
            continue

        def search(lo, hi):
            best = (None, 0.0, 0)
            for off in (0, QLEN, 2 * QLEN):       # 開頭比不到就試後面一段，起點往回推 off 個字
                q = c[off:off + QLEN]
                if len(q) < 6:
                    break
                p, sc = tl.locate(q, lo, hi)
                if p is not None and sc > best[1]:
                    best = (max(p - off, 0), sc, len(q))
                if best[1] >= 0.7:
                    break
            return best

        back = False
        if anchored:
            short = len(c) < 16              # 「謝謝」「是」這種到處都有，只在前一則後面一小段找
            hi = bisect.bisect_right(tl.times, tl.times[min(pos, n - 1)] + (WIN_SHORT if short else WIN_SEC))
            p, sc, ql = search(pos, hi)
            need = TH if ql >= 16 else TH_SHORT
            if (p is None or sc < need) and weak:
                # 前面有弱定錨點（制式短句、相似度不高）：可能是它對錯、往後跳了，從最後一個強定錨點後面再找一次
                p2, sc2, ql2 = search(spos, hi)
                # 一次最多推翻 2 個：表決時「報告院會，現有○○黨團提議重付表決」這種長制式句一再出現，不能拿來整串改寫
                if (p2 is not None and p2 < pos and ql2 >= 16 and sc2 >= TH_REANCHOR
                        and sum(1 for s in weak if out[s][0] >= p2) <= WEAK_MAX_DROP):
                    p, sc, need, back = p2, sc2, TH_REANCHOR, True
            if p is None or sc < need:
                p2, sc2, ql2 = search(pos, n)
                if p2 is not None and ql2 >= 16 and sc2 >= TH_REANCHOR:
                    p, sc, need = p2, sc2, TH_REANCHOR
        else:
            p, sc, ql = search(0, n)
            need = max(TH if ql >= 16 else TH_SHORT, TH_FIRST)
        if back:
            for s in weak:                   # 比這次還晚的弱定錨點都是錯的
                if out[s][0] >= p:
                    del out[s]
            weak = [s for s in weak if s in out]
            last = max((v[0] for v in out.values()), default=-1)
        if p is None or sc < need or p <= last:
            continue
        out[d['seq']] = (min(p, n - 1), sc)
        last = p
        pos = p + max(1, int(len(c) * 0.3))
        anchored = True
        if len(c) >= WEAK_LEN and sc >= WEAK_SC:
            spos, weak = pos, []
        else:
            weak.append(d['seq'])
    fill_gaps(docs, tl, out)
    return out


def fill_gaps(docs, tl, out):
    """第二輪：沒對到的發言夾在前後兩個對齊點之間，只在這段範圍內重找。
    範圍已經被前後對齊點限縮，門檻可以放寬；同一段夾縫裡的候選位置要依序遞增，取相似度總和最大的組合。
    文件開頭、結尾（只有一邊有對齊點）往外找一個視窗，用原本的門檻。"""
    n = len(tl.text)
    spoken = []
    for d in docs:
        if d.get('kind') not in SPOKEN:
            continue
        c = clean(d.get('text'))
        # 院會報告事項「項目：○○函…」一併宣讀、實際沒念，放寬門檻會對到別處
        if len(c) >= 4 and not (d.get('text') or '').startswith('項目：'):
            spoken.append((d['seq'], c))
    k = 0
    while k < len(spoken):
        if spoken[k][0] in out:
            k += 1
            continue
        j = k
        while j < len(spoken) and spoken[j][0] not in out:
            j += 1
        run = spoken[k:j]                    # 連續沒對到的一串
        pa = out[spoken[k - 1][0]][0] if k > 0 else None
        pb = out[spoken[j][0]][0] if j < len(spoken) else None
        if pa is None and pb is None:
            break
        if pa is not None and pb is not None:
            lo, hi = pa + 1, pb
            narrow = tl.times[pb] - tl.times[pa] <= GAP_NARROW
        elif pa is None:
            lo, hi = bisect.bisect_left(tl.times, tl.times[pb] - WIN_SEC), pb
            narrow = False
        else:
            lo, hi = pa + 1, bisect.bisect_right(tl.times, tl.times[pa] + WIN_SEC)
            narrow = False
        k = j
        if hi - lo < 2:
            continue
        cands = []                           # (seq, 位置, 相似度)
        for seq, c in run:
            best = (None, 0.0, 0)
            for off in (0, QLEN, 2 * QLEN):
                q = c[off:off + QLEN]
                if len(q) < 6 and off:
                    break
                if len(q) < 4:
                    break
                p, sc = tl.locate(q, lo, hi)
                if p is not None and sc > best[1]:
                    best = (max(p - off, 0), sc, len(q))
                if best[1] >= 0.7:
                    break
            p, sc, ql = best
            if narrow:
                need = TH_GAP if ql >= 16 else TH_GAP_SHORT
            else:
                need = TH if ql >= 16 else TH_SHORT
            if p is not None and sc >= need and lo <= p < hi:
                cands.append((seq, p, sc))
        # 依序遞增、相似度總和最大
        m = len(cands)
        if not m:
            continue
        best_sum = [c[2] for c in cands]
        prev = [-1] * m
        for a in range(m):
            for b in range(a):
                if cands[b][1] < cands[a][1] and best_sum[b] + cands[a][2] > best_sum[a]:
                    best_sum[a] = best_sum[b] + cands[a][2]
                    prev[a] = b
        a = max(range(m), key=lambda x: best_sum[x])
        while a >= 0:
            seq, p, sc = cands[a]
            out[seq] = (min(p, n - 1), sc)
            a = prev[a]


# ───────────────────────── 輸入 ─────────────────────────

def fulls_by_meet():
    """有 AI 逐字稿的 Full：meet_id → [ivod id]"""
    hits = lyapi_es.scroll_all('ivod', {
        'sort': [{'id': 'asc'}], '_source': ['id', 'meet.id'],
        'query': {'bool': {'must': [{'term': {'type.keyword': 'Full'}}, {'term': {'features.keyword': 'ai-transcript'}}]}},
    })
    out = collections.defaultdict(list)
    for h in hits:
        m = (h['_source'].get('meet') or {}).get('id')
        for mid in (m if isinstance(m, list) else [m]):
            if mid:
                out[mid].append(int(h['_source']['id']))
    return out


def speech_docs(lcidc):
    hits = lyapi_es.scroll_all('speech', {
        'sort': [{'seq': 'asc'}],
        '_source': ['seq', 'block_line', 'block_part', 'kind', 'text'],
        'query': {'term': {'lcidc_id': lcidc}},
    })
    return [h['_source'] for h in hits]


def signature(state, vids):
    parts = [VERSION, state.get('md5'), state.get('version')]
    for v in sorted(vids):
        f = os.path.join(IVOD_DIR, 'ivod-transcript', f'{v}.json')
        parts.append([v, int(os.path.getmtime(f)) if os.path.exists(f) else 0])
    return hashlib.md5(json.dumps(parts).encode()).hexdigest()


# ───────────────────────── 主程式 ─────────────────────────

def main():
    force, dry, show = bool(os.getenv('force')), bool(os.getenv('dry')), bool(os.getenv('show'))
    only_meet = os.getenv('meet_id')
    only = set(sys.argv[1:])
    os.makedirs(OUT_DIR, exist_ok=True)

    fmap = fulls_by_meet()
    targets = []
    for f in sorted(glob.glob(os.path.join(STATE_DIR, '*.json'))):
        lc = os.path.basename(f)[:-5]
        if only and lc not in only:
            continue
        st = json.load(open(f))
        meets = st.get('meets') or []
        if only_meet and only_meet not in meets:
            continue
        vids = sorted({v for m in meets for v in fmap.get(m, [])})
        if vids:
            targets.append((lc, st, vids))
    print(f'{len(targets)} 份文件所屬會議有 AI 逐字稿', file=sys.stderr)

    tl_cache = {}
    done = skipped = changed = 0
    tot_spoken = tot_hit = 0
    for lc, st, vids in targets:
        out_path = os.path.join(OUT_DIR, f'{lc}.json')
        sig = signature(st, vids)
        old = json.load(open(out_path)) if os.path.exists(out_path) else None
        if old and old.get('sig') == sig and not force:
            skipped += 1
            continue
        docs = speech_docs(lc)
        if not docs:
            continue
        key = tuple(vids)
        if key not in tl_cache:
            tl_cache.clear()                     # 文件依編號排序，同一場會議的會連在一起，只留一條
            tl_cache[key] = Timeline(vids)
        tl = tl_cache[key]
        if not tl.text:
            continue
        res = align_doc(docs, tl)
        items = {}
        for d in docs:
            r = res.get(d['seq'])
            if not r:
                continue
            p, sc = r
            v = tl.owner[p]
            t = tl.times[p]
            items[f"{d.get('block_line')}-{d.get('block_part') or 0}"] = {
                't': datetime.datetime.fromtimestamp(t).astimezone().isoformat(timespec='seconds'),
                'ivod_id': v, 'offset': int(t - tl.starts[v]), 'score': round(sc, 2),
                'h': hashlib.md5((d.get('text') or '').encode()).hexdigest()[:10],   # import-speech 核對發言文字沒變
            }
        spoken = sum(1 for d in docs if d.get('kind') in SPOKEN)
        tot_spoken += spoken; tot_hit += len(items)
        done += 1
        if show:
            for d in docs:
                if d.get('kind') not in SPOKEN:
                    continue
                it = items.get(f"{d.get('block_line')}-{d.get('block_part') or 0}")
                print(f"  {lc} {d['seq']:4d} {it['t'][5:19] if it else '--':14s} {it['score'] if it else '':4} {clean(d.get('text'))[:30]}")
        print(f'{lc} 發言 {spoken} 對到 {len(items)}（影片 {",".join(map(str, vids))}）', file=sys.stderr)
        if dry:
            continue
        if old and old.get('items') == items:
            old['sig'] = sig                     # 結果沒變只更新簽章，import-speech 看 items 判斷要不要重匯
            data = old
        else:
            data = {'lcidc_id': lc, 'version': VERSION, 'ivods': vids, 'sig': sig, 'items': items}
            changed += 1
        with open(out_path, 'w', encoding='utf-8') as f:
            json.dump(data, f, ensure_ascii=False, separators=(',', ':'))
    print(f'重算 {done} 份（結果有變 {changed}）、略過 {skipped}；發言 {tot_spoken} 對到 {tot_hit}', file=sys.stderr)


if __name__ == '__main__':
    main()
