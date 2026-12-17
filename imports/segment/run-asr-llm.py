#!/usr/bin/env python3
"""AI 修正版（asr_llm.py 的 LLM 整理層）自動跑：找出要整理的會議日，export → 每片一次 claude -p → assemble → asr_segment.py --index。

挑選條件（一場會議的一天）：
  - 30 天內（--days）
  - 有 Full 影片的 AI 逐字稿，而且整天完成：本機 ivod-data 當天這場的 Full 影片全部有 whisperx、沒有還在錄的（沒有結束時間），
    最後一支影片結束超過 1 小時（--grace，避免中午休息、下午還要續開時先跑了上午）
  - 這場會議沒有公報逐字稿（本機 imports/gazette/speech-state 沒有對到這場的公報文件；不打 LYAPI）
  - 還沒有 AI 修正版：asr-llm/{會議代碼}/{日期}/{版本}/done.json 不存在，或記錄的影片清單跟現在不一樣（下午又多了一支影片 → 整天重跑）

版本：沒給 --version 時每場會議各自決定（asr_llm.version_for）：審總預算案的會議用 終結版-3（加本日預算科目），其他用 終結版-2。
已經有舊版、要升級的會議日排在最後；但有新會議日的會議，它要升級的日子緊接在新日子後面跑。
整場要同一版（lymeet、speech_ai 都取整場編號最大的終結版），所以一場會議有舊版的日子還沒升級完時，先不寫進 meet_ai_transcript，
全部升級完那一輪才寫；這段期間 lymeet 繼續顯示舊版。

LLM 這一步用 claude -p（Claude Code 的 claude.ai 登入，算訂閱額度，不是 API 計費）：
  system＝prompt.md、stdin＝chunk-NN.txt、不給任何工具、不存 session；一次只跑一片（主機記憶體有上限，不要平行）。
  每片的 token 用量記在 asr-llm/usage.jsonl。一片失敗重試一次，還是失敗這天就不組裝，下次再補（已完成的片不重跑）。

用法
  .venv/bin/python run-asr-llm.py --dry-run            # 只列出會跑哪些會議日
  .venv/bin/python run-asr-llm.py                      # 全部跑
  .venv/bin/python run-asr-llm.py 委員會-11-6-22-13     # 只跑指定會議（仍照上面條件挑日期）
cron：cron/5min/asr-llm.php（影片轉錄完成後最快 5 分鐘＋--grace 就開始；沒有要跑的會議日時幾秒就結束）
"""
import argparse, datetime, glob, json, os, re, shutil, subprocess, sys, time

HERE = os.path.dirname(os.path.abspath(__file__))
sys.path.insert(0, HERE)
import asr_llm  # noqa: E402
sys.path.insert(0, "/srv/config/slowdown-lib")
try:
    import slowdown  # 全站降速旗標（openfun-infra docs/slowdown-flag.md）：亮著就結束這一輪，下一輪 cron 再接著做，不卡著佔檔案鎖
except ImportError:
    slowdown = None
SLOWED = []

PY = sys.executable
USAGE_LOG = os.path.join(asr_llm.OUT_DIR, "usage.jsonl")
RUN_LOG = os.path.join(asr_llm.OUT_DIR, "run.log")          # cron 也寫這裡（固定位置）
CHUNK_TIMEOUT = 600      # 一片最多 10 分鐘，超過就砍掉算失敗
COOLDOWN = os.path.join(asr_llm.OUT_DIR, "cooldown")   # 有失敗後 1 小時內不跑（5 分鐘一次的 cron，登入過期時才不會每 5 分鐘通知一次）
MAX_FAILS = 3            # 同一片累計失敗幾次就不再試（記在 fails.json，刪掉該檔可重試）
LAST_ERR = []
TZ = datetime.timezone(datetime.timedelta(hours=8))


def log(*a):
    line = " ".join([datetime.datetime.now(TZ).strftime("%m-%d %H:%M:%S")] + [str(x) for x in a])
    print(line, flush=True)
    with open(RUN_LOG, "a", encoding="utf-8") as f:
        f.write(line + "\n")


def claude_bin():
    """cron 的 PATH 沒有 ~/.local/bin：環境變數 CLAUDE_BIN → PATH → 執行者家目錄的 ~/.local/bin/claude（絕對路徑）。"""
    import pwd
    home = pwd.getpwuid(os.getuid()).pw_dir
    return os.environ.get("CLAUDE_BIN") or shutil.which("claude") or os.path.join(home, ".local", "bin", "claude")


def parse_t(s):
    try:
        return datetime.datetime.fromisoformat(s) if s else None
    except ValueError:
        return None


IVOD_CACHE = os.path.join(HERE, ".cache", "asr-llm-ivods.json")   # {檔名: [mtime, 會議代碼, 日期, 開始, 結束, 有 whisperx]}


def day_ivods(since):
    """本機 ivod-data → {(會議代碼, 日期): [Full 影片 ...]}，只取 since 之後的日期。
    每 5 分鐘跑一次：ivod-data 檔案很大，只重讀修改時間變了的（快取在 .cache/asr-llm-ivods.json）。"""
    try:
        cache = json.load(open(IVOD_CACHE))
    except Exception:
        cache = {}
    out, changed = {}, False
    for fn in glob.glob(os.path.join(HERE, "..", "ivod", "ivod-data", "*.json")):
        key, mt = os.path.basename(fn), os.path.getmtime(fn)
        c = cache.get(key)
        if not c or c[0] != mt:
            try:
                d = json.load(open(fn, encoding="utf-8"))
            except Exception:
                continue
            mid = (d.get("meet") or {}).get("id") if d.get("type") == "Full" else None
            c = cache[key] = [mt, mid, d.get("date"), d.get("start_time"), d.get("end_time"),
                              bool((d.get("transcript") or {}).get("whisperx"))]
            changed = True
        _, mid, date, st, en, wx = c
        if not mid or (date or "") < since:
            continue
        out.setdefault((mid, date), []).append({"id": int(key[:-5]), "start": parse_t(st), "end": parse_t(en), "whisperx": wx})
    if changed:
        os.makedirs(os.path.dirname(IVOD_CACHE), exist_ok=True)
        json.dump(cache, open(IVOD_CACHE + ".tmp", "w"))
        os.replace(IVOD_CACHE + ".tmp", IVOD_CACHE)
    return out


GZ_STATE = os.path.join(HERE, "..", "gazette", "speech-state")        # import-speech 每份公報文件的狀態檔（meets＝對到的會議）
GZ_CACHE = os.path.join(HERE, ".cache", "asr-llm-gazette-meets.json")  # {檔名: [mtime, [會議代碼…]]}


def gazette_meets():
    """有公報發言的會議代碼（讀本機 speech-state，不打 LYAPI；只重讀修改時間變了的檔）。
    以會議為單位：公報出來 lymeet 就只顯示公報版，這場會議的每一天都不用再做 AI 修正版。"""
    try:
        cache = json.load(open(GZ_CACHE))
    except Exception:
        cache = {}
    out, changed, seen = set(), False, set()
    for fn in glob.glob(os.path.join(GZ_STATE, "*.json")):
        key, mt = os.path.basename(fn), os.path.getmtime(fn)
        seen.add(key)
        c = cache.get(key)
        if not c or c[0] != mt:
            try:
                meets = json.load(open(fn, encoding="utf-8")).get("meets") or []
            except Exception:
                continue
            c = cache[key] = [mt, meets]
            changed = True
        out.update(c[1])
    if changed or set(cache) - seen:
        cache = {k: v for k, v in cache.items() if k in seen}
        os.makedirs(os.path.dirname(GZ_CACHE), exist_ok=True)
        json.dump(cache, open(GZ_CACHE + ".tmp", "w"))
        os.replace(GZ_CACHE + ".tmp", GZ_CACHE)
    return out


def day_dir(meet_id, date, version):
    return os.path.join(asr_llm.OUT_DIR, meet_id, date, version)


def legacy_ivods(meet_id, date, version):
    """手動跑過、已有 result.json 的：manifest 每段記的影片編號。"""
    d = day_dir(meet_id, date, version)
    if not os.path.exists(os.path.join(d, "result.json")):
        return None
    m = json.load(open(os.path.join(d, "manifest.json")))
    return m.get("ivods") or sorted({p["ivod"] for p in m["paragraphs"] if p.get("ivod") is not None})


_VER = {}


def version_of(args, mid):
    if args.version:
        return args.version
    if mid not in _VER:
        _VER[mid] = asr_llm.version_for(mid)
    return _VER[mid]


def older_done(mid, date, version):
    """這天有沒有比 version 舊的終結版已完成（有 → 這次是升級）"""
    n = asr_llm.version_num(version)
    return any(asr_llm.version_num(os.path.basename(os.path.dirname(f))) < n
               for f in glob.glob(os.path.join(asr_llm.OUT_DIR, mid, date, "終結版-*", "done.json")))


def pending_upgrade(mid, version):
    """這場會議有舊版完成、但 version 還沒完成的日子"""
    out = []
    for dd in glob.glob(os.path.join(asr_llm.OUT_DIR, mid, "*")):
        date = os.path.basename(dd)
        if older_done(mid, date, version) and not os.path.exists(os.path.join(dd, version, "done.json")):
            out.append(date)
    return sorted(out)


def candidates(args):
    now = datetime.datetime.now(TZ)
    since = (now - datetime.timedelta(days=args.days)).strftime("%Y-%m-%d")
    out, skipped = [], []
    gz = gazette_meets()
    for (mid, date), vs in sorted(day_ivods(since).items(), key=lambda x: (x[0][1], x[0][0])):
        if args.meets and mid not in args.meets:
            continue
        if mid in gz:
            continue
        ver = version_of(args, mid)
        ids = sorted(v["id"] for v in vs)
        done = os.path.join(day_dir(mid, date, ver), "done.json")
        if os.path.exists(done) and json.load(open(done)).get("ivods") == ids:
            continue
        if not os.path.exists(done) and legacy_ivods(mid, date, ver) == ids:
            # 這支程式之前（session 裡手動跑）就整理好的：補 done.json，不重跑
            if not args.dry_run:
                json.dump({"ivods": ids, "legacy": True}, open(done, "w", encoding="utf-8"))
            continue
        if not all(v["whisperx"] for v in vs):
            skipped.append((mid, date, "AI 轉錄還沒完成"))
            continue
        if any(not v["end"] or not v["start"] or v["end"] <= v["start"] for v in vs):
            skipped.append((mid, date, "影片還在錄"))
            continue
        last = max(v["end"] for v in vs)
        if now - last < datetime.timedelta(minutes=args.grace):
            skipped.append((mid, date, f"最後一支影片 {last:%H:%M} 結束，未滿 {args.grace} 分鐘"))
            continue
        out.append((mid, date, ids, ver, older_done(mid, date, ver)))
    # 新會議日先跑；升級的排後面，但跟新會議日同一場的升級緊接著跑（不然那場要等全部升級完才能寫進索引）
    new_meets = {o[0] for o in out if not o[4]}
    out.sort(key=lambda o: (o[4] and o[0] not in new_meets, o[4], o[1], o[0]))
    return out, skipped


def run_chunks(d, deadline):
    """每片一次 claude -p，一次一個。回傳 (失敗片數, 是否因時間上限停下)。
    逐字稿是外部內容：--tools "" 不給任何工具（不能跑指令、讀寫檔），只讀 stdin、輸出文字。"""
    prompt = os.path.join(d, "prompt.md")
    fn_fails = os.path.join(d, "fails.json")
    fails_n = json.load(open(fn_fails)) if os.path.exists(fn_fails) else {}
    fails = 0
    for chunk in sorted(glob.glob(os.path.join(d, "chunk-*.txt"))):
        k = re.search(r"chunk-(\d+)", chunk).group(1)
        out = os.path.join(d, f"out-{k}.json")
        if os.path.exists(out):
            continue
        if fails_n.get(k, 0) >= MAX_FAILS:
            log(f"  片 {k} 已失敗 {fails_n[k]} 次，不再試")   # 之前已通知過，不算這一輪的失敗，免得每 3 小時通知一次
            continue
        if time.time() > deadline:
            return fails, True
        if slowdown and slowdown.active():
            SLOWED.append(k)
            return fails, True
        for attempt in (1, 2):
            t0 = time.time()
            p = None
            try:
                p = subprocess.run([claude_bin(), "-p", "--system-prompt-file", prompt, "--tools", "",
                                    "--output-format", "json", "--no-session-persistence", "--strict-mcp-config"],
                                   stdin=open(chunk, encoding="utf-8"), capture_output=True, text=True,
                                   cwd=d, timeout=CHUNK_TIMEOUT)
                r = json.loads(p.stdout)
                if r.get("is_error"):
                    raise ValueError(str(r.get("result"))[:200])
                arr = extract_json(r.get("result") or "")
            except Exception as e:
                LAST_ERR[:] = [f"{os.path.relpath(d, asr_llm.OUT_DIR)} 片 {k}：{str(e)[:300]} {((p.stderr or '') if p else '')[:200]}"]
                log(f"  片 {k} 第 {attempt} 次失敗：{str(e)[:300]}")
                fails_n[k] = fails_n.get(k, 0) + 1
                json.dump(fails_n, open(fn_fails, "w"))
                if fails_n[k] >= MAX_FAILS:
                    break
                continue
            json.dump(arr, open(out, "w", encoding="utf-8"), ensure_ascii=False, indent=1)
            u = r.get("usage") or {}
            rec = {"time": datetime.datetime.now(TZ).isoformat(timespec="seconds"), "dir": os.path.relpath(d, asr_llm.OUT_DIR),
                   "chunk": k, "sec": round(time.time() - t0), "usage": u, "cost_usd": r.get("total_cost_usd"),
                   "model": list((r.get("modelUsage") or {}).keys())}
            open(USAGE_LOG, "a", encoding="utf-8").write(json.dumps(rec, ensure_ascii=False) + "\n")
            log(f"  片 {k}：{len(arr)} 段 {rec['sec']}s 輸出 {u.get('output_tokens')} tokens")
            break
        if not os.path.exists(out):
            fails += 1
    return fails, False


def extract_json(txt):
    txt = txt.strip()
    m = re.search(r"```(?:json)?\s*(\[.*\])\s*```", txt, re.S)
    if m:
        txt = m.group(1)
    else:
        a, b = txt.find("["), txt.rfind("]")
        if a >= 0 and b > a:
            txt = txt[a:b + 1]
    arr = json.loads(txt)
    if not isinstance(arr, list):
        raise ValueError("輸出不是 JSON 陣列")
    return arr


def main():
    ap = argparse.ArgumentParser()
    ap.add_argument("meets", nargs="*", help="只跑這些會議代碼")
    ap.add_argument("--days", type=int, default=30)
    ap.add_argument("--grace", type=int, default=60, help="最後一支影片結束後等幾分鐘才算整天完成")
    ap.add_argument("--version", default=None, help="指定版本（預設每場會議自己決定，見檔頭）")
    ap.add_argument("--dry-run", action="store_true")
    ap.add_argument("--max-minutes", type=int, default=90, help="這一輪最多跑多久（到了就不開新的片，下一輪接著做）")
    args = ap.parse_args()

    if not args.dry_run:
        # 手動跑和 cron 同時跑會變成兩個 claude -p、搶同一片：用檔案鎖，拿不到就直接結束
        import fcntl
        global _LOCK
        _LOCK = open(os.path.join(asr_llm.OUT_DIR, ".lock"), "w")
        try:
            fcntl.flock(_LOCK, fcntl.LOCK_EX | fcntl.LOCK_NB)
        except OSError:
            print("另一個 run-asr-llm.py 正在跑，這次不跑")
            return 0
    if not args.dry_run and not args.meets and os.path.exists(COOLDOWN) and time.time() < os.path.getmtime(COOLDOWN):
        return 0
    if not args.dry_run and slowdown and slowdown.active():
        return 0               # 降速中：這一輪不開始（安靜結束，旗標拿掉後的下一輪 cron 再跑）
    todo, skipped = candidates(args)
    if args.dry_run:
        for mid, date, why in skipped:
            log(f"略過 {mid} {date}：{why}")
    if not todo and not args.dry_run:
        return 0               # 5 分鐘一次，沒事就安靜結束，不寫 log

    def state(m, d, ver):
        dd = day_dir(m, d, ver)
        if not os.path.exists(os.path.join(dd, "manifest.json")):
            return "還沒 export"
        return f"{len(glob.glob(os.path.join(dd, 'out-*.json')))}/{len(glob.glob(os.path.join(dd, 'chunk-*.txt')))} 片已完成"
    log(f"要整理 {len(todo)} 個會議日" + "".join(f"\n  {m} {d} {ver}{'（升級）' if up else ''}（{state(m, d, ver)}）" for m, d, _, ver, up in todo))
    if args.dry_run or not todo:
        return 0

    deadline = time.time() + args.max_minutes * 60
    failed, index, stopped = [], [], False
    for mid, date, ids, ver, _up in todo:
        if time.time() > deadline:
            stopped = True
            break
        d = day_dir(mid, date, ver)
        done = os.path.join(d, "done.json")
        prev = json.load(open(done)) if os.path.exists(done) else None
        man = os.path.join(d, "manifest.json")
        # 影片清單變了（或從沒 export 過）：清掉舊的片和輸出重新 export
        if prev or not os.path.exists(man) or json.load(open(man)).get("ivods") not in (None, ids):
            for f in glob.glob(os.path.join(d, "*")):
                os.remove(f)
        if not os.path.exists(man):
            log(f"{mid} {date}：export")
            asr_llm.export(mid, date, ver)
            m = json.load(open(man))
            m["ivods"] = ids
            json.dump(m, open(man, "w", encoding="utf-8"), ensure_ascii=False, indent=1)
        log(f"{mid} {date}：LLM {len(glob.glob(os.path.join(d, 'chunk-*.txt')))} 片")
        nfail, stopped = run_chunks(d, deadline)
        if stopped:
            break
        if nfail:
            failed.append((mid, date))
            break          # 有一片失敗就先停（多半是登入過期或額度用完，其他片也會失敗），冷卻後再試
        asr_llm.assemble(mid, date, ver)
        json.dump({"ivods": ids, "time": datetime.datetime.now(TZ).isoformat(timespec="seconds")},
                  open(done, "w", encoding="utf-8"))
        if (mid, ver) not in index:
            index.append((mid, ver))

    for ver in dict.fromkeys(v for _, v in index):
        mids = []
        for mid, v in index:
            if v != ver:
                continue
            left = pending_upgrade(mid, ver)
            if left:
                log(f"{mid}：還有 {len(left)} 天沒升級到 {ver}（{' '.join(left)}），整場升級完才寫進 meet_ai_transcript")
            else:
                mids.append(mid)
        if mids:
            log(f"寫進 meet_ai_transcript（{ver}）：" + " ".join(mids))
            subprocess.run([PY, os.path.join(HERE, "asr_segment.py"), *mids, "--versions", ver, "--index"],
                           check=True, cwd=HERE)
    if stopped:
        log("全站降速旗標亮著，這一輪先停，下一輪 cron 再接著做" if SLOWED else f"到了這一輪的時間上限 {args.max_minutes} 分鐘，剩下的下一輪接著做")
    if failed:
        open(COOLDOWN, "w").close()
        os.utime(COOLDOWN, (time.time() + 3600, time.time() + 3600))
        # 非 0 結束 → run.php 記進 logs-cron → cron/5min/post-error-to-slack.php 把最後 10 行 stdout 發到 Slack
        log("AI 修正版有失敗（下一輪再補；同一片失敗 3 次就不再試）：" + " ".join(f"{m} {d}" for m, d in failed))
        if LAST_ERR:
            log("最後一個錯誤：" + LAST_ERR[0] + "（如果是登入過期，在主機上用 srwang 執行 claude 重新登入）")
        return 1
    return 0


if __name__ == "__main__":
    sys.exit(main())
