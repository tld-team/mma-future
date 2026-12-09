/*
 * Poster of a reader's own fan list: a PNG or JPG drawn in the browser, for social media or to send around.
 * Every poster carries the MMA Future logo twice (header and a faint watermark), says it is a personal fan ranking and
 * not the official one, and shows when it was made. Fighters who have left the official ranking are left out.
 * Any list can be pictured, at any length: the official Top 30, the extended list below it, and every private list.
 * The editor calls window.mmafPoster; layout, wording and file names are plain functions so they can be tested.
 */
(function () {
  'use strict';

  var W = 1080, MARGIN = 56, TOP = 290, FOOTER = 200;
  var COLOR = { canvas: '#0b1220', surface: '#111c2e', line: '#1e2b40', text: '#dce3ec', white: '#ffffff', muted: '#8da2bf', faint: '#6b7f99', brand: '#0047a8', glow: '#1d6fe0', gold: '#fbbf24' };
  var FONT = '"Sora", "Inter", "Segoe UI", system-ui, -apple-system, sans-serif';
  var MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];
  var NOTE = 'Not the official MMA Future ranking';
  var TAG = 'FAN RANKING  ·  NOT OFFICIAL';

  /** The fighters on the poster: eligible picks only, cut to the chosen size and numbered again from 1. */
  function select(items, size) {
    var eligible = (items || []).filter(function (f) { return f && f.eligible !== false; });
    var n = size === 'all' ? eligible.length : Math.min(eligible.length, Number(size) || eligible.length);
    return eligible.slice(0, n).map(function (f, i) { return { place: i + 1, name: f.name, image: f.image || '', division: f.division || '', record: f.record || '' }; });
  }

  /** Canvas size and row grid. Up to ten: a 4:5 portrait card in one column. More: a 9:16 story in two columns. */
  function layout(n) {
    n = Math.max(1, n);
    var single = n <= 10, height = single ? 1350 : 1920, columns = single ? 1 : 2;
    var per = single ? n : Math.ceil(n / 2), room = height - TOP - FOOTER;
    var rowH = Math.min(single ? 100 : 110, Math.floor(room / Math.max(per, single ? 6 : 1)));
    var colW = columns === 1 ? W - 2 * MARGIN : (W - 2 * MARGIN - 32) / 2;
    return { width: W, height: height, columns: columns, per: per, rowH: rowH, colW: colW, top: TOP, footer: height - FOOTER, portraits: rowH >= 80, meta: rowH >= 56 };
  }

  function lead(n) { return n < 10 ? '0' + n : String(n); }
  /** "Created 6 Dec 2026, 14:05 · mmafuture.com", in the reader's own time. */
  function stamp(date, site) {
    var d = date instanceof Date ? date : new Date(date);
    return 'Created ' + d.getDate() + ' ' + MONTHS[d.getMonth()] + ' ' + d.getFullYear() + ', ' + lead(d.getHours()) + ':' + lead(d.getMinutes()) + (site ? ' · ' + site : '');
  }
  function title(board, label, n) {
    var name = board === 'male' ? 'Men’s' : (board === 'female' ? 'Women’s' : (label || 'My'));
    return name + ' Top ' + n;
  }
  function byline(handle, name) { return handle ? '@' + handle : (name || 'an MMA Future reader'); }
  function slug(value) { return String(value || '').toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-+|-+$/g, ''); }
  /** mma-future-nikola-male-top-30-20261206-1405.png */
  function fileName(handle, board, n, date, ext) {
    var d = date instanceof Date ? date : new Date(date);
    var when = d.getFullYear() + lead(d.getMonth() + 1) + lead(d.getDate()) + '-' + lead(d.getHours()) + lead(d.getMinutes());
    return ['mma-future', slug(handle) || 'fan', slug(board) || 'list', 'top-' + n, when].join('-') + '.' + (ext || 'png');
  }
  /** The words every poster carries, whatever its size. A private list the reader has named is titled by that name. */
  function words(opts, n) {
    var by = byline(opts.handle, opts.name), named = String(opts.listName || '').trim();
    return { title: named || title(opts.board, opts.label, n), tag: TAG, by: (named ? 'Top ' + n + ' · ' : '') + 'by ' + by, credit: 'Personal fan ranking by ' + by, note: NOTE, stamp: stamp(opts.now || new Date(), opts.site) };
  }

  /* ---------- drawing ---------- */
  function font(weight, px) { return weight + ' ' + Math.round(px) + 'px ' + FONT; }
  function fit(ctx, text, max) {
    text = String(text || '');
    if (ctx.measureText(text).width <= max) return text;
    var lo = 0, hi = text.length;
    while (lo < hi) { var mid = Math.ceil((lo + hi) / 2); if (ctx.measureText(text.slice(0, mid) + '…').width <= max) lo = mid; else hi = mid - 1; }
    return text.slice(0, lo).replace(/\s+$/, '') + '…';
  }
  function rounded(ctx, x, y, w, h, r) {
    r = Math.min(r, h / 2, w / 2);
    ctx.beginPath(); ctx.moveTo(x + r, y); ctx.arcTo(x + w, y, x + w, y + h, r); ctx.arcTo(x + w, y + h, x, y + h, r); ctx.arcTo(x, y + h, x, y, r); ctx.arcTo(x, y, x + w, y, r); ctx.closePath();
  }
  function text(ctx, value, x, y, style, px, color, align, max) {
    ctx.font = font(style, px); ctx.fillStyle = color; ctx.textAlign = align || 'left'; ctx.textBaseline = 'alphabetic';
    ctx.fillText(max ? fit(ctx, value, max) : value, x, y);
  }
  function logo(ctx, img, x, y, h, alpha) {
    ctx.save(); ctx.globalAlpha = alpha;
    if (img && img.width) { ctx.drawImage(img, x, y, h * img.width / img.height, h); ctx.restore(); return h * img.width / img.height; }
    // Without the image, the name in type keeps the poster branded.
    text(ctx, 'MMA FUTURE', x, y + h * 0.7, '800', h * 0.42, COLOR.white, 'left'); ctx.restore();
    return h * 2.6;
  }
  function background(ctx, spec) {
    ctx.fillStyle = COLOR.canvas; ctx.fillRect(0, 0, spec.width, spec.height);
    var glow = ctx.createRadialGradient(spec.width * 0.85, 0, 0, spec.width * 0.85, 0, spec.width * 0.9);
    glow.addColorStop(0, 'rgba(29,111,224,0.38)'); glow.addColorStop(1, 'rgba(11,18,32,0)');
    ctx.fillStyle = glow; ctx.fillRect(0, 0, spec.width, spec.height);
    var floor = ctx.createLinearGradient(0, spec.height * 0.6, 0, spec.height);
    floor.addColorStop(0, 'rgba(0,71,168,0)'); floor.addColorStop(1, 'rgba(0,71,168,0.22)');
    ctx.fillStyle = floor; ctx.fillRect(0, 0, spec.width, spec.height);
  }
  function watermark(ctx, spec, img) {
    var w = spec.width * 0.78, h = img && img.width ? w * img.height / img.width : w * 0.4;
    var y = spec.top + (spec.footer - spec.top - h) / 2;
    logo(ctx, img, (spec.width - w) / 2, y, h, 0.06);
  }
  function header(ctx, spec, said, img) {
    var x = MARGIN + logo(ctx, img, MARGIN, 56, 118, 1) + 34, max = spec.width - MARGIN - x;
    text(ctx, said.tag, x, 98, '700', 24, COLOR.gold, 'left', max);
    // A long list name steps down in size before it is cut short.
    var px = 66; ctx.font = font('800', px);
    while (px > 42 && ctx.measureText(said.title).width > max) { px -= 4; ctx.font = font('800', px); }
    text(ctx, said.title, x, 170, '800', px, COLOR.white, 'left', max);
    text(ctx, said.by, x, 218, '600', 30, COLOR.muted, 'left', max);
    var rule = ctx.createLinearGradient(MARGIN, 0, spec.width - MARGIN, 0);
    rule.addColorStop(0, COLOR.glow); rule.addColorStop(1, 'rgba(29,111,224,0)');
    ctx.fillStyle = rule; ctx.fillRect(MARGIN, 250, spec.width - 2 * MARGIN, 4);
  }
  function portrait(ctx, img, x, y, d) {
    ctx.save(); ctx.beginPath(); ctx.arc(x + d / 2, y + d / 2, d / 2, 0, Math.PI * 2); ctx.closePath();
    ctx.fillStyle = COLOR.line; ctx.fill();
    if (img && img.width) {
      ctx.clip();
      var side = Math.min(img.width, img.height); // Head and shoulders: a square from the top of the photo.
      ctx.drawImage(img, (img.width - side) / 2, 0, side, side, x, y, d, d);
    }
    ctx.restore();
  }
  function row(ctx, spec, f, x, y, img) {
    var h = spec.rowH, gap = Math.max(4, Math.round(h * 0.1)), boxH = h - gap, top3 = f.place <= 3;
    ctx.save(); ctx.globalAlpha = 0.78; ctx.fillStyle = COLOR.surface; rounded(ctx, x, y, spec.colW, boxH, Math.min(16, boxH / 3)); ctx.fill(); ctx.restore();
    if (top3) { ctx.fillStyle = COLOR.gold; rounded(ctx, x, y, 6, boxH, 3); ctx.fill(); }
    var namePx = Math.max(15, Math.min(34, boxH * (spec.meta ? 0.34 : 0.56))), metaPx = Math.max(13, namePx * 0.68);
    var rankW = namePx * 2.1, cursor = x + 14;
    var mid = y + boxH / 2;
    text(ctx, String(f.place), cursor + rankW - 8, mid + namePx * 0.38, '800', namePx * 1.12, top3 ? COLOR.gold : COLOR.muted, 'right');
    cursor += rankW + 6;
    if (spec.portraits) { var d = boxH - 14; portrait(ctx, img, cursor, y + 7, d); cursor += d + 16; }
    var max = x + spec.colW - 16 - cursor;
    if (spec.meta) {
      text(ctx, f.name, cursor, mid - 2, '700', namePx, COLOR.white, 'left', max);
      text(ctx, [f.division, f.record].filter(Boolean).join(' · '), cursor, mid + metaPx + 4, '500', metaPx, COLOR.muted, 'left', max);
    } else {
      text(ctx, f.name, cursor, mid + namePx * 0.36, '700', namePx, COLOR.white, 'left', max);
    }
  }
  function footer(ctx, spec, said, img) {
    ctx.fillStyle = COLOR.line; ctx.fillRect(MARGIN, spec.footer + 22, spec.width - 2 * MARGIN, 2);
    var mark = img && img.width ? 74 * img.width / img.height : 190, max = spec.width - 2 * MARGIN - mark - 24;
    text(ctx, said.credit, MARGIN, spec.footer + 78, '700', 30, COLOR.text, 'left', max);
    text(ctx, said.note, MARGIN, spec.footer + 120, '700', 27, COLOR.gold, 'left', max);
    text(ctx, said.stamp, MARGIN, spec.footer + 162, '500', 21, COLOR.faint, 'left', max);
    logo(ctx, img, spec.width - MARGIN - mark, spec.footer + 64, 74, 0.92);
  }
  /** Draw a poster on any 2D context. `assets` holds the loaded logo and portraits (either may be missing). */
  function draw(ctx, spec, said, items, assets) {
    assets = assets || {};
    var images = assets.images || {};
    background(ctx, spec);
    watermark(ctx, spec, assets.logo);
    header(ctx, spec, said, assets.logo);
    items.forEach(function (f, i) {
      var column = Math.floor(i / spec.per), x = MARGIN + column * (spec.colW + 32), y = spec.top + (i % spec.per) * spec.rowH;
      row(ctx, spec, f, x, y, images[f.place]);
    });
    footer(ctx, spec, said, assets.logo);
  }

  /* ---------- browser glue ---------- */
  function loadImage(url, wait) {
    return new Promise(function (resolve) {
      if (!url) { resolve(null); return; }
      var img = new Image(), done = false, finish = function (value) { if (!done) { done = true; resolve(value); } };
      img.crossOrigin = 'anonymous'; // An image without CORS fails to load here instead of tainting the canvas.
      img.onload = function () { finish(img); }; img.onerror = function () { finish(null); };
      window.setTimeout(function () { finish(null); }, wait || 6000);
      img.src = url;
    });
  }
  function fontsReady() {
    if (!document.fonts || !document.fonts.load) return Promise.resolve();
    return Promise.all([document.fonts.load(font('800', 66)), document.fonts.load(font('500', 21))]).catch(function () {});
  }
  function supported() { var c = document.createElement('canvas'); return !!(c.getContext && c.toBlob); }
  function canShare() {
    try { return !!(navigator.canShare && navigator.share && navigator.canShare({ files: [new File([''], 'poster.png', { type: 'image/png' })] })); } catch (e) { return false; }
  }
  /** Make the poster. Resolves with the canvas and what the editor needs to name and share it. */
  function render(opts) {
    var items = select(opts.items, opts.size), spec = layout(items.length), now = opts.now || new Date();
    var said = words({ board: opts.board, label: opts.label, listName: opts.listName, handle: opts.handle, name: opts.name, site: opts.site, now: now }, items.length);
    var portraits = spec.portraits ? items.map(function (f) { return loadImage(f.image, 5000); }) : [];
    return Promise.all([loadImage(opts.logoUrl, 6000), Promise.all(portraits), fontsReady()]).then(function (loaded) {
      var canvas = document.createElement('canvas'); canvas.width = spec.width; canvas.height = spec.height;
      var ctx = canvas.getContext('2d');
      if (!ctx) throw new Error('Canvas is not available.');
      var images = {}; (loaded[1] || []).forEach(function (img, i) { if (img) images[i + 1] = img; });
      draw(ctx, spec, said, items, { logo: loaded[0], images: images });
      return { canvas: canvas, title: said.title, handle: opts.handle || opts.name || '', board: opts.board, fileKey: slug(opts.listName) || opts.board, count: items.length, created: now };
    });
  }
  function blob(canvas, type) {
    return new Promise(function (resolve, reject) { canvas.toBlob(function (b) { if (b) resolve(b); else reject(new Error('No image.')); }, type, 0.92); });
  }
  function download(data, name) {
    var url = URL.createObjectURL(data), a = document.createElement('a');
    a.href = url; a.download = name; a.rel = 'noopener'; document.body.appendChild(a); a.click(); a.remove();
    window.setTimeout(function () { URL.revokeObjectURL(url); }, 4000);
  }
  function share(data, name, heading) {
    return navigator.share({ files: [new File([data], name, { type: data.type || 'image/png' })], title: heading });
  }

  window.mmafPoster = { select: select, layout: layout, stamp: stamp, title: title, byline: byline, fileName: fileName, words: words, draw: draw, render: render, supported: supported, canShare: canShare, blob: blob, download: download, share: share };
})();
