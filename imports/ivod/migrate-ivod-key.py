#!/usr/bin/env python3
"""IVOD 代碼遷移（2026-12-25，一次性）：本地檔名與 ES ivod 的 _id 從純數字改成 full-{編號}／clip-{編號}（見 IVodParser.php）。

舊的純數字依 50000 判斷（< 50000 是 Full，其他是 Clip）：改代碼當時 Full 最大 17941、Clip 最小 86191，不會判錯。

  python3 migrate-ivod-key.py files [--dry]   # 改本地檔名（html、ivod-data、ivod-transcript、ivod-pyannote、ivod-gazette、
                                              # ivod-gazette-align、ivod-asr-jobs、wav、wav-cache），刪 segment 的 IVOD 快取
  python3 migrate-ivod-key.py es [--dry]      # ES：ivod → 新 index ivod_v2（_id 改代碼、加 key），刪舊 index、alias ivod 指到新的；
                                              # speaker_identity 的 recent_clips 加 ivod_key mapping

執行前要先停 IVOD 相關的 cron（/tmp/lycron-ivod.pause）與 whisper-transcript 迴圈，而且 asr-tool 沒有在途的 job。
"""
import json, os, re, sys, time

import requests

HERE = os.environ.get('IVOD_HERE') or os.path.dirname(os.path.abspath(__file__))   # IVOD_HERE：對別的目錄試跑 --dry
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
sys.path.insert(0, os.path.join(HERE, '..', 'segment'))
import ivod_key  # noqa: E402
import lyapi_es as E  # noqa: E402

DIRS = ['html', 'ivod-data', 'ivod-transcript', 'ivod-pyannote', 'ivod-gazette', 'ivod-gazette-align', 'ivod-asr-jobs', 'wav']
NUM = re.compile(r'^(\d+)(\..+)?$')


def migrate_files(dry):
    for d in DIRS + ['wav-cache']:
        path = os.path.join(HERE, d)
        if not os.path.isdir(path):
            print(f'{d}: 不存在，略過')
            continue
        n = skip = 0
        for name in os.listdir(path):
            m = NUM.match(name)
            if not m:
                continue
            new = ivod_key.normalize(m.group(1)) + (m.group(2) or '')
            src, dst = os.path.join(path, name), os.path.join(path, new)
            if os.path.exists(dst):
                print(f'  {d}/{new} 已存在，{name} 不動', file=sys.stderr)
                skip += 1
                continue
            if not dry:
                os.rename(src, dst)
            n += 1
            if n % 2000 == 0:       # infra：照 load 門檻（> 25 暫停、< 20 繼續），ivod-pyannote 在 data-20t-1
                th = 25
                while os.getloadavg()[0] > th or os.path.exists('/srv/config/slowdown'):
                    th = 20
                    time.sleep(30)
        print(f'{d}: 改名 {n} 個{"（dry）" if dry else ""}，衝突 {skip} 個', flush=True)
    for c in ['asr-ivod-index.json', 'asr-llm-ivods.json']:
        p = os.path.join(HERE, '..', 'segment', '.cache', c)
        if os.path.exists(p):
            print(f'刪快取 segment/.cache/{c}')
            if not dry:
                os.remove(p)


def es(method, path, body=None, **kw):
    c = E.config()
    r = requests.request(method, f"{c['url']}/{path}", json=body, auth=E._auth(), timeout=kw.pop('timeout', 120), **kw)
    if r.status_code >= 400:
        raise RuntimeError(f'{method} {path}: {r.status_code} {r.text[:500]}')
    return r.json()


SCRIPT = """
def id = Long.parseLong(String.valueOf(ctx._source.id));
def t = ctx._source.type;
if (t == null) { t = id < 50000 ? 'Full' : 'Clip'; }
ctx._id = (t == 'Full' ? 'full-' : 'clip-') + id;
ctx._source.key = ctx._id;
"""


def migrate_es(dry):
    old, new = E.index_name('ivod'), E.index_name('ivod_v2')
    aliases = es('GET', f'_alias/{old}', timeout=30) if requests.head(f"{E.config()['url']}/_alias/{old}", auth=E._auth()).status_code == 200 else {}
    if aliases:
        print(f'{old} 已經是 alias（{list(aliases)}），ES 遷移做過了')
        return
    m = es('GET', f'{old}/_mapping')[old]['mappings']
    m.setdefault('properties', {})['key'] = {'type': 'keyword'}
    cnt = es('GET', f'{old}/_count')['count']
    print(f'{old}: {cnt} 筆；建 {new}（mapping 沿用，加 key: keyword）')
    if dry:
        print('dry：不動 ES')
        return
    es('PUT', new, {'settings': {'number_of_replicas': 0, 'refresh_interval': '-1'}, 'mappings': m})
    t = es('POST', '_reindex?wait_for_completion=false&requests_per_second=400',
           {'source': {'index': old, 'size': 200}, 'dest': {'index': new}, 'script': {'lang': 'painless', 'source': SCRIPT}})['task']
    print(f'reindex task {t}', flush=True)
    while True:
        st = es('GET', f'_tasks/{t}')
        s = st['task']['status']
        print(f'  {time.strftime("%H:%M:%S")} {s.get("created", 0) + s.get("updated", 0)}/{s.get("total")}', flush=True)
        if st.get('completed'):
            if st.get('error') or (st.get('response') or {}).get('failures'):
                raise RuntimeError(json.dumps(st.get('error') or st['response']['failures'])[:1000])
            break
        time.sleep(30)
    es('PUT', f'{new}/_settings', {'index': {'refresh_interval': None, 'number_of_replicas': None}})
    es('POST', f'{new}/_refresh')
    n2 = es('GET', f'{new}/_count')['count']
    dup = cnt - n2
    print(f'{new}: {n2} 筆（舊 {cnt}，差 {dup}）')
    if n2 != cnt:
        raise RuntimeError('筆數不同（可能有 Full/Clip 同代碼），停下來檢查，舊 index 不刪')
    # 舊 index 先留一份（infra：驗證通過後至少留到隔天再刪，出事可以把 alias 切回去）。
    # alias 不能跟 index 同名，所以用 _clone（硬連結，幾乎不佔空間、不用重算）留成 ivod_v1_backup 再刪原 index
    bak = E.index_name('ivod_v1_backup')
    es('PUT', f'{old}/_settings', {'index.blocks.write': True})
    es('POST', f'{old}/_clone/{bak}', timeout=600)
    print(f'舊 index 留成 {bak}')
    es('DELETE', old)
    es('POST', '_aliases', {'actions': [{'add': {'index': new, 'alias': old}}]})
    print(f'刪 {old}，alias {old} → {new}')
    si = E.index_name('speaker_identity')
    es('PUT', f'{si}/_mapping', {'properties': {'recent_clips': {'type': 'nested', 'properties': {'ivod_key': {'type': 'keyword'}}}}})
    print(f'{si}: recent_clips 加 ivod_key mapping')


if __name__ == '__main__':
    if len(sys.argv) < 2 or sys.argv[1] not in ('files', 'es'):
        print(__doc__)
        sys.exit(1)
    dry = '--dry' in sys.argv
    (migrate_files if sys.argv[1] == 'files' else migrate_es)(dry)
