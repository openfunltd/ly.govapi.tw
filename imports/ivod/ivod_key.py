"""IVOD 代碼（見 IVodParser.php 的說明）：本地檔名、ES ivod 的 _id 一律用 full-{編號}／clip-{編號}。
舊的純數字：< 50000 當 Full、其他當 Clip。"""
import re

LEGACY_SPLIT = 50000
_RE = re.compile(r'^(full|clip)-(\d+)$', re.I)


def key(type_, id_):
    t = str(type_).lower()
    if t not in ('full', 'clip'):
        raise ValueError(f'unknown ivod type {type_}')
    return f'{t}-{int(id_)}'


def parse(k):
    """full-17941／clip-172731／舊的純數字 → ('Full'|'Clip', 數字)；格式不對回 None"""
    k = str(k)
    m = _RE.match(k)
    if m:
        return m.group(1).capitalize(), int(m.group(2))
    if k.isdigit():
        return ('Full' if int(k) < LEGACY_SPLIT else 'Clip'), int(k)
    return None


def normalize(k):
    p = parse(k)
    return key(*p) if p else None


def num(k):
    """代碼裡的數字（只放 Full 或只放 Clip 的欄位仍存數字，例如 speech.video.ivod_id）"""
    p = parse(k)
    return p[1] if p else None


def is_full(k):
    p = parse(k)
    return bool(p) and p[0] == 'Full'
