/*
 * 公報閱讀器：每頁 HTML（pdftohtml 轉出）只載入這支 JS，頁首列、翻頁、章節、連回公報網頁、下載 PDF 都在這裡加。
 * 這冊的資料讀同一個資料夾的 index.json（靜態檔），平常不呼叫 LYAPI；
 * 只有使用者按「這頁的發言」時才向 LYAPI 查這一頁的發言（LYAPI 有限流，不能每看一頁就打一次）。
 * 網址：/gazette-reader/{公報編號}/{PDF 頁次}.html
 */
(function () {
  'use strict';
  var m = location.pathname.match(/\/([0-9]{7,8})\/([0-9]+)\.html$/);
  if (!m) return;
  var gid = m[1], page = parseInt(m[2], 10);
  var LYAPI = 'https://ly.govapi.tw/v2';
  var LYMEET = 'https://lymeet.openfun.app';

  function el(tag, attrs, kids) {
    var e = document.createElement(tag);
    Object.keys(attrs || {}).forEach(function (k) {
      if (k === 'text') e.textContent = attrs[k];
      else if (k === 'on') Object.keys(attrs.on).forEach(function (ev) { e.addEventListener(ev, attrs.on[ev]); });
      else e.setAttribute(k, attrs[k]);
    });
    (kids || []).forEach(function (c) { if (c) e.appendChild(typeof c === 'string' ? document.createTextNode(c) : c); });
    return e;
  }
  function pageUrl(n) { return n + '.html'; }

  /* 頁面依視窗寬度縮放（pdftohtml 的頁面是固定像素寬） */
  var pg = document.querySelector('body > div[id$="-div"]');
  var stage = null;
  if (pg) {
    stage = el('div', { 'class': 'gr-stage' });
    pg.parentNode.insertBefore(stage, pg);
    stage.appendChild(pg);
    document.body.classList.add('gr-ready');
    var fit = function () {
      var w = pg.offsetWidth, h = pg.offsetHeight;
      var s = Math.min(1, (document.documentElement.clientWidth - 16) / w);
      pg.style.transform = s < 1 ? 'scale(' + s + ')' : '';
      stage.style.width = Math.round(w * s) + 'px';
      stage.style.height = Math.round(h * s) + 'px';
    };
    fit();
    window.addEventListener('resize', fit);
  }

  fetch('index.json').then(function (r) { return r.json(); }).then(build).catch(function () {});

  function build(ix) {
    var total = ix.pages || page;
    var printed = ix.printed || [];
    var pp = printed[page - 1];
    // 印刷頁碼 → PDF 頁次
    var byPrinted = {};
    printed.forEach(function (p, i) { if (p != null && byPrinted[p] == null) byPrinted[p] = i + 1; });
    var pdfPageOf = function (p) { return byPrinted[p] || null; };

    // 這頁屬於哪個目錄項目（印刷頁碼落在起訖頁之間；封面、目次沒有）
    var ags = (ix.agendas || []).filter(function (a) { return a.page_start && pdfPageOf(a.page_start); });
    var curIdx = -1;
    if (pp != null) ags.forEach(function (a, i) { if (a.page_start <= pp && pp <= (a.page_end || a.page_start)) curIdx = i; });
    var cur = curIdx >= 0 ? ags[curIdx] : null;
    // 上一章、下一章：目錄項目的起始頁
    var prevAg = null, nextAg = null;
    ags.forEach(function (a) {
      var s = pdfPageOf(a.page_start);
      if (s < page && (!cur || a !== cur) && (!prevAg || pdfPageOf(prevAg.page_start) < s)) prevAg = a;
      if (s > page && (!nextAg || pdfPageOf(nextAg.page_start) > s)) nextAg = a;
    });
    if (cur && pdfPageOf(cur.page_start) < page) prevAg = cur;   // 在章節中間時，「上一章」先回到本章開頭

    // 下載 PDF：有章節 PDF 時連那一章並跳到那一頁，沒有時連整冊 PDF 的那一頁
    var chap = null;
    if (pp != null) (ix.chapters || []).forEach(function (c) { if (c.page_start <= pp) chap = c; });
    var pdfHref = chap ? chap.pdf_url + '#page=' + (pp - chap.page_start + 1) : ix.pdf_url + '#page=' + page;
    var mb = ix.pdf_size ? Math.round(ix.pdf_size / 1048576) : null;

    // 章節按鈕的滑鼠提示：章節名稱、公報頁碼、開會日期
    var agTip = function (a, lead) {
      if (!a) return null;
      var pages = '公報第 ' + a.page_start + (a.page_end && a.page_end !== a.page_start ? '–' + a.page_end : '') + ' 頁';
      var dates = (a.dates || []).filter(Boolean).map(function (d) { return d.replace(/-/g, '/'); }).join('、');
      return lead + '：' + a.subject + '\n' + pages + (dates ? '\n會議日期 ' + dates : '');
    };
    var btn = function (label, n, title) {
      return n ? el('a', { 'class': 'gr-btn', href: pageUrl(n), title: title || label, text: label })
        : el('span', { 'class': 'gr-btn', 'aria-disabled': 'true', text: label });
    };
    var jump = el('input', { type: 'text', inputmode: 'numeric', 'aria-label': '跳到公報頁碼', placeholder: pp != null ? String(pp) : '頁碼' });
    jump.addEventListener('keydown', function (e) {
      if (e.key !== 'Enter') return;
      var v = parseInt(jump.value, 10); if (!v) return;
      var n = pdfPageOf(v) || (v <= total ? v : null);
      if (n) location.href = pageUrl(n);
    });

    var toc = el('div', { 'class': 'gr-panel', hidden: '' }, [el('ol', {}, ags.map(function (a, i) {
      return el('li', { 'class': i === curIdx ? 'on' : '' }, [
        el('a', { href: pageUrl(pdfPageOf(a.page_start)), text: a.subject }),
        el('span', { 'class': 'gr-pp', text: '第 ' + a.page_start + (a.page_end && a.page_end !== a.page_start ? '–' + a.page_end : '') + ' 頁' })
      ]);
    }))]);
    var spk = el('div', { 'class': 'gr-panel', hidden: '' });
    var toggle = function (panel, other) { return function () { other.hidden = true; panel.hidden = !panel.hidden; if (panel === spk && !panel.hidden && !spk.dataset.loaded) loadSpeeches(); }; };

    var bar = el('div', { 'class': 'gr-bar', role: 'navigation', 'aria-label': '公報閱讀器' }, [
      el('div', { 'class': 'gr-row' }, [
        el('a', { 'class': 'gr-title', href: pageUrl(1), text: ix.title || ('公報 ' + gid) }),
        el('span', { 'class': 'gr-chap', title: cur ? cur.subject : '', text: cur ? cur.subject : (pp == null ? '封面、目次' : '') }),
      ]),
      el('div', { 'class': 'gr-row' }, [
        el('span', { 'class': 'gr-nav' }, [
          btn('‹ 上一章', prevAg ? pdfPageOf(prevAg.page_start) : null, agTip(prevAg, prevAg === cur ? '回到本章開頭' : '上一章')),
          btn('‹ 上一頁', page > 1 ? page - 1 : null),
          el('label', { 'class': 'gr-page' }, [
            pp != null ? '公報第' : '第', jump, '頁',
            el('span', { 'class': 'gr-muted', text: '（PDF ' + page + '／' + total + '）' })
          ]),
          btn('下一頁 ›', page < total ? page + 1 : null),
          btn('下一章 ›', nextAg ? pdfPageOf(nextAg.page_start) : null, agTip(nextAg, '下一章')),
          el('button', { type: 'button', 'class': 'gr-btn', on: { click: toggle(toc, spk) }, text: '目錄' })
          // 「這頁的發言」：LYAPI /speeches 還不能用公報頁碼篩選，先不放
        ]),
        el('span', { 'class': 'gr-links' }, [
          el('a', { 'class': 'gr-btn', href: ix.ppg_url, target: '_blank', rel: 'noopener', text: '連回公報網頁 ↗' }),
          el('a', { 'class': 'gr-btn', href: pdfHref, target: '_blank', rel: 'noopener', title: chap ? '這一章的 PDF' : '整冊 PDF' + (mb ? '（' + mb + 'MB）' : ''), text: '下載 PDF ↗' })
        ])
      ]),
      toc, spk
    ]);
    document.body.insertBefore(bar, document.body.firstChild);

    document.addEventListener('keydown', function (e) {
      if (e.target.closest && e.target.closest('input, textarea')) return;
      if (e.key === 'ArrowLeft' && page > 1) location.href = pageUrl(page - 1);
      if (e.key === 'ArrowRight' && page < total) location.href = pageUrl(page + 1);
    });

    /* 這頁的發言：按了才查 LYAPI，連回 lymeet 那場會議、那一段 */
    function loadSpeeches() {
      spk.dataset.loaded = '1';
      if (pp == null) { spk.textContent = '這頁沒有公報頁碼（封面或目次）。'; return; }
      spk.textContent = '載入中…';
      var qs = '公報編號=' + gid + '&公報起始頁=' + pp + '&limit=200&output_fields=發言編號&output_fields=會議代碼&output_fields=發言者&output_fields=區塊種類';
      fetch(LYAPI + '/speeches?' + encodeURI(qs)).then(function (r) { return r.json(); }).then(function (d) {
        var rows = (d.speeches || []).filter(function (s) { return s.發言者 && s.區塊種類 === '發言'; });
        spk.textContent = '';
        if (!rows.length) { spk.textContent = '這頁沒有收錄到發言。'; return; }
        var seen = {}, items = [];
        rows.forEach(function (s) {
          var k = s.會議代碼 + '|' + s.發言者; if (seen[k]) return; seen[k] = 1;
          items.push(el('li', {}, [el('a', { href: LYMEET + '/meet/' + encodeURIComponent(s.會議代碼) + '#' + s.發言編號, target: '_blank', rel: 'noopener', text: s.發言者 }), el('span', { 'class': 'gr-pp', text: s.會議代碼 })]));
        });
        spk.appendChild(el('ul', {}, items));
      }).catch(function () { spk.textContent = '暫時查不到發言，請稍後再試。'; });
    }
  }
})();
