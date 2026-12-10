(function () {
  'use strict';
  var cfg = window.mmafCommunity || {};
  var lib = window.mmafCommunityApi;
  var root = document.querySelector('[data-mmafc-editor]');
  if (!root || !lib) return;

  var SIZE = Number(root.getAttribute('data-size')) || 100;
  // On a men's or a women's list only the first OFFICIAL places count; the rest is the reader's extended list.
  var OFFICIAL = Number(root.getAttribute('data-official-size')) || 30;
  var PER_PAGE = 50, PAGE_STEP = 10;
  var SCORING = ['male', 'female'];
  // A private list is "{category}-{n}"; a division on its own is the single division list of earlier releases.
  var BOARD = /^([a-z_]+)(?:-([1-9][0-9]{0,3}))?$/;
  var part = function (name) { return root.querySelector('[data-mmafc-' + name + ']'); };
  var picksEl = part('picks'), fieldEl = part('field'), fieldZone = part('field-zone'), totalEl = part('total'), noteEl = part('editor-note');
  var statusEl = part('save-status'), saveBtn = part('save'), resetBtn = part('reset'), titleEl = part('list-title');
  var moreBtn = part('field-more'), searchEl = part('field-search'), fieldStatus = part('field-status'), liveEl = part('live');
  var posterOpen = part('poster-open'), staleBox = part('stale'), staleText = part('stale-text'), confirmBtn = part('confirm');
  var posterBox = part('poster'), shareBox = part('share');
  var privateBox = part('private-lists'), privateEmpty = part('private-empty'), newOpen = part('new-open'), newForm = part('new'), newCategory = part('new-category'), newName = part('new-name'), newStatus = part('new-status');
  var officialTag = part('official-tag'), privateTag = part('private-tag'), ruleEl = part('official-rule'), toolsBox = part('private-tools'), toolsStatus = part('tools-status');
  var renameOpen = part('rename-open'), renameForm = part('rename'), renameName = part('rename-name'), deleteBtn = part('delete');
  var ICON = {
    up: '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 15l6-6 6 6"/></svg>',
    down: '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 9l6 6 6-6"/></svg>',
    remove: '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M6 6l12 12M18 6L6 18"/></svg>',
    add: '<svg viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M12 5v14M5 12h14"/></svg>',
    drag: '<svg viewBox="0 0 24 24" width="16" height="16" fill="currentColor" aria-hidden="true"><circle cx="9" cy="6" r="1.6"/><circle cx="15" cy="6" r="1.6"/><circle cx="9" cy="12" r="1.6"/><circle cx="15" cy="12" r="1.6"/><circle cx="9" cy="18" r="1.6"/><circle cx="15" cy="18" r="1.6"/></svg>'
  };
  var state = { board: initialBoard(), label: '', title: '', name: '', categoryLabel: '', scoring: true, picks: [], saved: [], revision: 0, points: [], counts: true, reason: '', exclude: [], field: [], page: 0, pages: 1, query: '', dirty: false, storageKey: null, saving: false, loadingField: false, loaded: false, poster: null, posterShown: false };
  var fieldRequest = 0, listRequest = 0, searchTimer = null, focusAfter = null, drag = null;

  /* ---------- boards: the men's and the women's list are official, every other list is private ---------- */
  function categoryOf(board) { var m = BOARD.exec(board || ''); return m ? m[1] : board; }
  function categories() { return newCategory ? Array.prototype.map.call(newCategory.options, function (o) { return o.value; }) : []; }
  function knownBoard(board) {
    if (SCORING.indexOf(board) >= 0) return true;
    var m = BOARD.exec(board || '');
    return !!m && categories().indexOf(m[1]) >= 0 && (!!m[2] || SCORING.indexOf(m[1]) < 0);
  }
  function initialBoard() {
    var match = /[?&]list=([a-z_]+(?:-[0-9]{1,4})?)(?:&|$)/.exec(window.location.search);
    return match && knownBoard(match[1]) ? match[1] : 'male';
  }
  function remember(board) {
    if (!window.history || !window.history.replaceState) return;
    var url = window.location.pathname + (board === 'male' ? '' : '?list=' + board) + window.location.hash;
    try { window.history.replaceState(null, '', url); } catch (e) { /* the address is a convenience */ }
  }
  function markBoards() {
    Array.prototype.forEach.call(root.querySelectorAll('[data-mmafc-board]'), function (b) {
      var on = b.getAttribute('data-mmafc-board') === state.board;
      b.setAttribute('aria-pressed', on ? 'true' : 'false'); b.classList.toggle('is-current', on);
    });
  }
  // The official lists with how many fighters each holds, and a tab for every private list the reader keeps.
  function showOverview(lists) {
    var privates = [];
    (lists || []).forEach(function (l) {
      if (l.private) { privates.push(l); return; }
      var button = root.querySelector('[data-mmafc-boards] [data-mmafc-board="' + l.board + '"]');
      if (!button) return;
      var count = button.querySelector('[data-mmafc-board-count]');
      if (count) count.textContent = l.count ? String(l.count) : '';
      button.classList.toggle('is-stale', !!l.stale);
    });
    if (privateBox) {
      privateBox.textContent = '';
      privates.forEach(function (l) {
        var b = node('button', 'mmafc-filter__link mmafc-filter__link--private'); b.type = 'button'; b.setAttribute('data-mmafc-board', l.board);
        b.appendChild(node('span', 'mmafc-lists__name', l.label));
        if (l.count) b.appendChild(node('span', 'mmafc-lists__count', String(l.count)));
        if (l.category_label) b.title = l.category_label;
        privateBox.appendChild(b);
      });
    }
    if (privateEmpty) privateEmpty.hidden = privates.length > 0;
    markBoards();
  }

  /* ---------- data ---------- */
  function pretty(value) { return String(value || '').replace(/_/g, ' ').replace(/\b[a-z]/g, function (c) { return c.toUpperCase(); }); }
  function fromList(item) {
    return { id: Number(item.fighter_id), name: item.display_name || 'Fighter no longer listed', url: item.permalink || '', image: item.image_url || '', division: pretty(item.weight_class), record: item.record || '', official: item.official_rank || null, eligible: !!item.eligible, note: item.note || '' };
  }
  function fromRanking(item) {
    var r = item.record || {}, record = r.wins == null ? '' : r.wins + '-' + r.losses + (r.draws ? '-' + r.draws : '');
    return { id: Number(item.fighter_id), name: item.display_name || '', url: item.permalink || '', image: (item.image && item.image.url) || '', division: pretty(item.weight_class), record: record, official: item.rank || null, eligible: true, note: '' };
  }
  function ids(list) { return list.map(function (f) { return f.id; }); }
  function sameOrder(a, b) { return a.length === b.length && a.every(function (f, i) { return f.id === b[i].id; }); }
  function pickIndex(id) { return ids(state.picks).indexOf(id); }
  function find(id) { var i = pickIndex(id); if (i >= 0) return state.picks[i]; return state.field.filter(function (f) { return f.id === id; })[0] || null; }
  function full() { return state.picks.length >= SIZE; }
  // Points are kept in hundredths on the server; the reader sees them with two decimals.
  function pointsAt(index) { return index < OFFICIAL ? Number(state.points[index]) || 0 : 0; }
  // Below the official Top 30 of a men's or a women's list: the extended list, which earns nothing.
  function extended(index) { return state.scoring && index >= OFFICIAL; }
  function shown(hundredths) { return (hundredths / 100).toFixed(2); }
  function allowed(f) { return state.exclude.indexOf(f.id) < 0; }

  /* ---------- drafts: an unsaved list survives a reload, a failed save or a switch to another list ---------- */
  function draftKey(board) { return state.storageKey ? 'mmafc-list:' + (board || state.board) + ':' + state.storageKey : null; }
  function storeDraft() {
    var key = draftKey(); if (!key) return;
    try { if (state.dirty) window.localStorage.setItem(key, JSON.stringify({ revision: state.revision, picks: state.picks })); else window.localStorage.removeItem(key); } catch (e) { /* storage is optional */ }
  }
  function readDraft() {
    var key = draftKey(); if (!key) return null;
    try {
      var draft = JSON.parse(window.localStorage.getItem(key) || 'null');
      var valid = draft && draft.revision === state.revision && Array.isArray(draft.picks) && draft.picks.length <= SIZE && draft.picks.every(function (f) { return f && Number.isInteger(f.id) && f.id > 0 && typeof f.name === 'string'; });
      if (!valid) { window.localStorage.removeItem(key); return null; }
      return draft.picks;
    } catch (e) { return null; }
  }
  // The single Top 10 kept its draft under one key. Its list has been split by gender, so that draft can't be applied.
  function dropOldDraft() { try { if (state.storageKey) window.localStorage.removeItem('mmafc-top10:' + state.storageKey); } catch (e) { /* storage is optional */ } }

  /* ---------- rendering ---------- */
  function node(tag, className, text) { var n = document.createElement(tag); if (className) n.className = className; if (text != null) n.textContent = text; return n; }
  function button(action, label, icon) { var b = node('button', 'mmafc-iconbtn'); b.type = 'button'; b.setAttribute('data-act', action); b.setAttribute('aria-label', label); b.innerHTML = icon; return b; }
  function portrait(f) {
    if (!f.image) return node('span', 'mmafc-row__img mmafc-row__img--empty');
    var img = node('img', 'mmafc-row__img'); img.src = f.image; img.alt = ''; img.width = 40; img.height = 40; img.loading = 'lazy'; return img;
  }
  function body(f, meta) {
    var wrap = node('span', 'mmafc-row__body'), name;
    if (f.url) { name = node('a', 'mmafc-row__name', f.name); name.href = f.url; name.target = '_blank'; name.rel = 'noopener'; } else { name = node('span', 'mmafc-row__name', f.name); }
    wrap.appendChild(name); wrap.appendChild(node('span', 'mmafc-row__meta', meta.filter(Boolean).join(' · ')));
    return wrap;
  }
  function pickRow(f, index) {
    var row = node('li', 'mmafc-row mmafc-row--pick' + (f.eligible ? '' : ' mmafc-row--muted') + (extended(index) ? ' mmafc-row--extended' : '')); row.setAttribute('data-id', f.id);
    row.appendChild(node('span', 'mmafc-row__pos', String(index + 1)));
    row.appendChild(portrait(f));
    row.appendChild(body(f, [f.division, f.record, f.official ? 'Official #' + f.official : '']));
    if (!f.eligible) row.appendChild(node('span', 'mmafc-row__note', f.note || 'Not ranked right now'));
    else if (state.scoring && !extended(index)) row.appendChild(node('span', 'mmafc-row__points', '+' + shown(pointsAt(index))));
    var actions = node('span', 'mmafc-row__actions');
    var up = button('up', 'Move ' + f.name + ' up', ICON.up), down = button('down', 'Move ' + f.name + ' down', ICON.down);
    up.disabled = index === 0; down.disabled = index === state.picks.length - 1;
    actions.appendChild(up); actions.appendChild(down); actions.appendChild(button('remove', 'Remove ' + f.name + ' from your list', ICON.remove));
    row.appendChild(actions);
    var handle = button('drag', 'Reorder ' + f.name + ', position ' + (index + 1) + ' of ' + state.picks.length, ICON.drag); handle.className += ' mmafc-row__handle';
    row.appendChild(handle);
    return row;
  }
  // One open place after the last pick: a list of 100 empty rows would bury the field.
  function nextRow(index) {
    var row = node('li', 'mmafc-row mmafc-row--empty' + (extended(index) ? ' mmafc-row--extended' : ''));
    row.appendChild(node('span', 'mmafc-row__pos', String(index + 1)));
    row.appendChild(node('span', 'mmafc-row__body mmafc-row__open', index === 0 ? 'Add your first fighter from the field' : (extended(index) ? 'Next place on your extended list' : 'Next place')));
    if (state.scoring && !extended(index)) row.appendChild(node('span', 'mmafc-row__points', '+' + shown(pointsAt(index))));
    return row;
  }
  // The line under place 30: everything above it is the official Top 30, everything below is the reader's own business.
  function cutRow() {
    var row = node('li', 'mmafc-cut');
    row.setAttribute('data-mmafc-cut', '');
    row.appendChild(node('span', 'mmafc-cut__title', 'Extended list'));
    row.appendChild(node('span', 'mmafc-cut__text', 'Places ' + (OFFICIAL + 1) + '–' + SIZE + ' don’t count toward the fan ranking'));
    return row;
  }
  function fieldRow(f) {
    var row = node('li', 'mmafc-row mmafc-row--field'); row.setAttribute('data-id', f.id);
    row.appendChild(node('span', 'mmafc-row__pos', f.official ? '#' + f.official : '–'));
    row.appendChild(portrait(f));
    row.appendChild(body(f, [f.division, f.record]));
    var actions = node('span', 'mmafc-row__actions'), add = button('add', 'Add ' + f.name + ' to your list', ICON.add);
    add.disabled = full(); actions.appendChild(add); row.appendChild(actions);
    var handle = button('drag', 'Drag ' + f.name + ' into your list', ICON.drag); handle.className += ' mmafc-row__handle'; handle.tabIndex = -1; // The Add button is the keyboard path.
    row.appendChild(handle);
    return row;
  }
  function renderPicks() {
    picksEl.textContent = '';
    var n = state.picks.length;
    state.picks.forEach(function (f, i) { if (extended(i) && i === OFFICIAL) picksEl.appendChild(cutRow()); picksEl.appendChild(pickRow(f, i)); });
    if (!full()) { if (extended(n) && n === OFFICIAL) picksEl.appendChild(cutRow()); picksEl.appendChild(nextRow(n)); }
    var total = state.picks.reduce(function (sum, f, i) { return sum + (f.eligible ? pointsAt(i) : 0); }, 0);
    // A private list says which ranking it draws on, in words, where an official list says what it is worth.
    if (!state.scoring) { var from = source(); totalEl.textContent = n ? n + ' of ' + SIZE + ' picked' + (from ? ' from ' + from : '') : (from ? 'Fighters from ' + from : ''); return; }
    if (!n) { totalEl.textContent = ''; return; }
    var count = n > OFFICIAL ? OFFICIAL + ' official + ' + (n - OFFICIAL) + ' extended' : n + ' of ' + OFFICIAL + ' official places';
    totalEl.textContent = state.counts ? count + ' · adds ' + shown(total) + ' points to the fan ranking' : count;
  }
  function renderField() {
    var picked = ids(state.picks), rows = state.field.filter(function (f) { return picked.indexOf(f.id) < 0 && allowed(f); });
    fieldEl.textContent = '';
    rows.forEach(function (f) { fieldEl.appendChild(fieldRow(f)); });
    moreBtn.hidden = state.page >= state.pages;
    if (state.loadingField) return;
    if (full()) fieldStatus.textContent = 'Your list is full. Remove a fighter to add another.';
    else fieldStatus.textContent = rows.length ? '' : (state.query ? 'No fighters match “' + state.query + '”.' : (state.field.length ? 'Every fighter shown is already on your list.' : ''));
  }
  function setStatus(text, kind) { statusEl.textContent = text; statusEl.className = 'mmafc-savebar__status' + (kind ? ' is-' + kind : ''); }
  function announce(text) { liveEl.textContent = ''; window.setTimeout(function () { liveEl.textContent = text; }, 30); }
  function render() {
    renderPicks(); renderField(); renderPoster();
    resetBtn.hidden = !state.dirty;
    if (state.dirty) setStatus('Unsaved changes', 'dirty');
    if (focusAfter) {
      var target = root.querySelector('[data-id="' + focusAfter.id + '"] [data-act="' + focusAfter.act + '"]');
      if (!target || target.disabled) target = root.querySelector('[data-id="' + focusAfter.id + '"] [data-act="drag"]') || root.querySelector('[data-id="' + focusAfter.id + '"] [data-act="add"]');
      if (target) target.focus();
      focusAfter = null;
    }
  }

  /* ---------- changes ---------- */
  function commit(picks, message) {
    state.picks = picks; state.dirty = !sameOrder(picks, state.saved);
    if (!state.dirty) setStatus('', '');
    render(); storeDraft();
    if (message) announce(message);
  }
  // Put a fighter at an index. A full list takes nobody new: the reader chooses who makes room.
  function place(f, index, act) {
    var picks = state.picks.slice(), from = pickIndex(f.id);
    if (from < 0 && full()) { announce('Your list is full. Remove a fighter to add ' + f.name + '.'); return; }
    if (from >= 0) picks.splice(from, 1);
    index = Math.max(0, Math.min(index, picks.length));
    picks.splice(index, 0, f);
    if (from === index) { render(); return; }
    focusAfter = { id: f.id, act: act || 'drag' };
    commit(picks, f.name + (from >= 0 ? ' moved to position ' : ' added at position ') + (index + 1) + (extended(index) ? ', below your official Top ' + OFFICIAL : '') + '.');
  }
  function removePick(f) {
    var index = pickIndex(f.id); if (index < 0) return;
    var picks = state.picks.slice(); picks.splice(index, 1);
    var next = picks[index] || picks[index - 1];
    focusAfter = next ? { id: next.id, act: 'remove' } : null;
    if (state.field.every(function (x) { return x.id !== f.id; }) && f.eligible && !state.query) state.field.push(f); // Keep it reachable until the field is reloaded.
    commit(picks, f.name + ' removed from your list.');
  }

  /* ---------- server ---------- */
  function applyServer(data) {
    state.revision = Number(data.revision) || 0; state.points = data.points || []; state.scoring = data.scoring !== false; state.counts = data.counts !== false;
    state.reason = data.reason || ''; state.label = data.label || ''; state.title = data.title || state.title;
    state.name = data.name || ''; state.categoryLabel = data.category_label || '';
    state.exclude = ((data.field && data.field.exclude) || []).map(Number);
    state.saved = (data.items || []).map(fromList); state.picks = state.saved.slice(); state.dirty = false;
    if (titleEl && data.title) titleEl.textContent = data.title;
    showOverview(data.lists); showNote(data); showStale(data); showKind();
  }
  function source() {
    var category = categoryOf(state.board);
    if (category === 'male') return 'the men’s ranking';
    if (category === 'female') return 'the women’s ranking';
    return state.categoryLabel ? 'the ' + state.categoryLabel + ' ranking' : '';
  }
  // Official or private: the tag beside the title, the Top 30 rule, and the tools only a private list has.
  function showKind() {
    if (officialTag) officialTag.hidden = !state.scoring;
    if (privateTag) privateTag.hidden = state.scoring;
    if (ruleEl) ruleEl.hidden = !state.scoring;
    if (toolsBox) toolsBox.hidden = state.scoring;
    closeRename();
    if (toolsStatus) toolsStatus.textContent = '';
  }
  function showNote(data) {
    var from = state.scoring && state.counts && data.counts_from ? new Date(data.counts_from) : null;
    if (from && isNaN(from.getTime())) from = null;
    var text = '';
    if (!state.scoring) text = ''; // The heading of the private lists already says they are unseen and earn nothing.
    else if (state.reason === 'email') text = 'Confirm your email address to have your lists count toward the fan ranking. Your picks start counting as soon as you do, with no need to save again.';
    else if (state.reason === 'staff') text = 'Staff accounts can keep lists, but only readers’ lists count toward the fan ranking.';
    else if (!state.counts && state.reason !== 'stale') text = 'You can keep lists with this account, but only reader accounts with a confirmed email count toward the fan ranking.';
    else if (from) text = 'Your picks join the fan ranking on ' + from.toLocaleString(undefined, { dateStyle: 'medium', timeStyle: 'short' }) + '. New accounts wait a short while, so a batch of fresh accounts cannot move the ranking at once. You can build and save your lists now.';
    noteEl.textContent = text; noteEl.hidden = !text;
  }
  // A list left alone for a year stops counting until its owner saves it or says it still stands.
  function showStale(data) {
    if (!staleBox) return;
    var date = data.expires_at ? new Date(data.expires_at) : null, when = date && !isNaN(date.getTime()) ? date.toLocaleDateString(undefined, { dateStyle: 'long' }) : '';
    if (data.stale) staleText.textContent = 'This list hasn’t been saved or confirmed for over a year, so it no longer counts in the fan ranking. Save a change or confirm it’s still your list to bring it back.';
    else if (data.expiring) staleText.textContent = 'This list stops counting in the fan ranking' + (when ? ' on ' + when : ' soon') + ', a year after it was last saved. Confirm it’s still your list to keep it counting for another year.';
    staleBox.hidden = !(data.stale || data.expiring);
  }
  function load(discard) {
    var run = ++listRequest, board = state.board;
    setStatus('Loading your list…', '');
    return lib.session().then(function (s) { state.storageKey = s.key || null; dropOldDraft(); return lib.api('lists/' + board); }).then(function (data) {
      if (run !== listRequest) return;
      state.loaded = true; applyServer(data);
      var draft = discard ? null : readDraft();
      if (discard) storeDraft();
      if (draft && !sameOrder(draft, state.saved)) { state.picks = draft; state.dirty = true; render(); setStatus('Restored your unsaved changes', 'dirty'); }
      else { setStatus('', ''); render(); }
    }).catch(function (error) {
      if (run !== listRequest) return;
      // A private list deleted on another device, or a link to one that never existed: back to the men's list.
      if (error.status === 404 && board !== 'male') { openList('male'); return; }
      setStatus(error.message, 'error'); render();
    });
  }
  function save() {
    if (state.saving) return;
    var board = state.board;
    state.saving = true; saveBtn.setAttribute('aria-busy', 'true'); setStatus('Saving…', '');
    lib.api('lists/' + board, { method: 'POST', json: { fighter_ids: ids(state.picks), revision: state.revision } }).then(function (data) {
      if (board !== state.board) return;
      applyServer(data); storeDraft(); render();
      setStatus(state.picks.length ? 'List saved' : 'List cleared', 'saved');
      if (state.picks.length && state.scoring) showShare(); else if (shareBox) shareBox.hidden = true;
    }).catch(function (error) {
      if (board !== state.board) return;
      setStatus(error.fields && error.fields.fighters ? error.fields.fighters : error.message, 'error'); resetBtn.hidden = false;
    }).finally(function () { state.saving = false; saveBtn.removeAttribute('aria-busy'); });
  }
  function confirmList() {
    var board = state.board;
    confirmBtn.disabled = true;
    lib.api('lists/' + board + '/confirm', { method: 'POST', json: {} }).then(function (data) {
      if (board !== state.board) return;
      var keep = state.dirty ? state.picks : null; // Confirming leaves the stored order alone, so unsaved work stays on screen.
      applyServer(data);
      if (keep) { state.picks = keep; state.dirty = !sameOrder(keep, state.saved); }
      render(); announce('Your list counts in the fan ranking again.');
      setStatus('List confirmed', 'saved');
    }).catch(function (error) { setStatus(error.message, 'error'); }).finally(function () { confirmBtn.disabled = false; });
  }
  // After a save: where the list now shows, and a link to pass around. Without a profile there is no page to share yet.
  function showShare() {
    if (!shareBox) return;
    var link = part('share-link'), copy = part('share-copy'), text = part('share-text'), status = part('share-status');
    lib.session().then(function (s) {
      var url = s && s.handle && cfg.profileBase ? cfg.profileBase + encodeURIComponent(s.handle) + '/' : '';
      if (url) {
        text.textContent = 'It’s on your public profile for other fans to see: ' + url;
        link.textContent = 'View your profile'; link.href = url;
        copy.hidden = !(window.navigator && window.navigator.clipboard);
        copy.onclick = function () { window.navigator.clipboard.writeText(url).then(function () { status.textContent = 'Link copied.'; }, function () { status.textContent = 'Copy the link from the line above.'; }); };
      } else {
        text.textContent = 'Set up your profile to show your lists on a public page you can share.';
        link.textContent = 'Set up profile'; link.href = cfg.profileFormUrl || '/account/profile/';
        copy.hidden = true;
      }
      var image = part('share-image'); if (image) image.hidden = !posterOpen || posterOpen.hidden;
      status.textContent = ''; shareBox.hidden = false;
    });
  }
  function rankingsUrl(page, perPage, query) {
    // The field is the official board of the list's category: a private list has no board of its own.
    return cfg.rankingsUrl + (cfg.rankingsUrl.indexOf('?') < 0 ? '?' : '&') + 'board=' + encodeURIComponent(categoryOf(state.board)) + '&per_page=' + perPage + '&page=' + page + (query ? '&q=' + encodeURIComponent(query) : '');
  }
  function getRankings(url) {
    return fetch(url, { credentials: 'same-origin' }).then(function (r) { return r.json().then(function (data) { if (!r.ok) throw new Error(data.message || 'The field couldn’t be loaded.'); return data; }); });
  }
  function loadField(page) {
    var run = ++fieldRequest;
    state.loadingField = true; fieldStatus.textContent = 'Loading fighters…';
    getRankings(rankingsUrl(page, PER_PAGE, state.query)).then(function (data) {
      if (run !== fieldRequest) return;
      var items = (data.items || []).map(fromRanking);
      state.field = page === 1 ? items : state.field.concat(items.filter(function (f) { return state.field.every(function (x) { return x.id !== f.id; }); }));
      state.page = Number(data.page) || page; state.pages = Number(data.total_pages) || 1;
      state.loadingField = false; fieldStatus.textContent = ''; render();
    }).catch(function (error) { if (run === fieldRequest) { state.loadingField = false; fieldStatus.textContent = error.message + ' Try again.'; moreBtn.hidden = false; } });
  }
  function switchTo(board) {
    if (!knownBoard(board) || board === state.board) { markBoards(); return; }
    openList(board);
  }
  function openList(board) {
    endDrag(false);
    state.board = board; state.picks = []; state.saved = []; state.field = []; state.page = 0; state.pages = 1; state.dirty = false; state.loaded = false;
    state.query = ''; if (searchEl) searchEl.value = '';
    if (shareBox) shareBox.hidden = true;
    if (staleBox) staleBox.hidden = true;
    clearPoster(); remember(board); markBoards(); render();
    load(false); loadField(1);
  }

  /* ---------- the poster: a picture of the saved list, drawn in the browser ---------- */
  function posterItems() { return state.saved.filter(function (f) { return f.eligible; }); }
  function posterPart(name) { return posterBox && posterBox.querySelector('[data-mmafc-poster-' + name + ']'); }
  function posterSize() { var checked = posterBox.querySelector('[data-mmafc-poster-size]:checked'); return checked ? checked.value : 'all'; }
  // The panel opens from the button beside the list's title, so it is found without scrolling past the field.
  function renderPoster() {
    if (!posterBox) return;
    var poster = window.mmafPoster, count = posterItems().length, usable = !!poster && poster.supported() && state.loaded;
    if (posterOpen) posterOpen.hidden = !usable;
    if (!usable) { posterBox.hidden = true; return; }
    posterBox.hidden = !state.posterShown;
    if (posterOpen) posterOpen.setAttribute('aria-expanded', state.posterShown ? 'true' : 'false');
    // A size longer than the list would only repeat "Whole list", so it is switched off.
    var radios = posterBox.querySelectorAll('[data-mmafc-poster-size]'), checkedOff = false;
    Array.prototype.forEach.call(radios, function (r) {
      var off = r.value !== 'all' && Number(r.value) > count;
      r.disabled = off; if (off && r.checked) checkedOff = true;
    });
    if (checkedOff || !posterBox.querySelector('[data-mmafc-poster-size]:checked')) {
      var first = Array.prototype.filter.call(radios, function (r) { return !r.disabled; })[0];
      if (first) first.checked = true;
    }
    var make = posterPart('make'), status = posterPart('status'), reason = '';
    if (!count) reason = 'Save your list first: the poster shows your saved list.';
    else if (state.dirty) reason = 'Save your changes first: the poster shows your saved list.';
    // The button says by itself whether there is something to picture, before anyone opens the panel.
    if (posterOpen) {
      var hint = part('poster-open-hint');
      posterOpen.classList.toggle('is-waiting', !!reason);
      if (hint) hint.textContent = !count ? 'Save a list to make your poster' : (state.dirty ? 'Save your changes first' : 'Your ranking, ready to post anywhere');
    }
    make.disabled = !!reason;
    if (reason) status.textContent = reason;
    else if (/^Save your (list|changes) first/.test(status.textContent)) status.textContent = '';
  }
  function clearPoster() {
    state.poster = null;
    ['png', 'jpg', 'share'].forEach(function (k) { var b = posterPart(k); if (b) b.hidden = true; });
    var preview = posterPart('preview'); if (preview) preview.textContent = '';
  }
  function makePoster() {
    var poster = window.mmafPoster, status = posterPart('status'), make = posterPart('make');
    if (!poster || state.dirty) return;
    make.disabled = true; make.setAttribute('aria-busy', 'true'); status.textContent = 'Creating your poster…'; clearPoster();
    var board = state.board;
    lib.session().then(function (s) {
      var pc = window.mmafPosterConfig || {};
      return poster.render({ board: board, label: state.label, listName: state.scoring ? '' : state.name, items: posterItems(), size: posterSize(), handle: s && s.handle ? s.handle : '', name: pc.name || '', site: pc.site || window.location.host, logoUrl: pc.logoUrl || '', now: new Date() });
    }).then(function (made) {
      if (board !== state.board) return;
      state.poster = made;
      var preview = posterPart('preview'), img = node('img', 'mmafc-poster__image');
      img.src = made.canvas.toDataURL('image/png'); img.alt = 'Preview of your ' + made.title + ' poster'; img.width = made.canvas.width; img.height = made.canvas.height;
      preview.textContent = ''; preview.appendChild(img);
      posterPart('png').hidden = false; posterPart('jpg').hidden = false;
      posterPart('share').hidden = !poster.canShare();
      status.textContent = 'Your poster is ready.';
    }).catch(function () { status.textContent = 'The poster couldn’t be created in this browser. Try again, or use another browser.'; })
      .finally(function () { make.removeAttribute('aria-busy'); renderPoster(); });
  }
  function exportPoster(type) {
    var poster = window.mmafPoster, made = state.poster, status = posterPart('status');
    if (!poster || !made) return;
    var ext = type === 'image/jpeg' ? 'jpg' : 'png';
    poster.blob(made.canvas, type === 'share' ? 'image/png' : type).then(function (blob) {
      var key = made.fileKey || made.board, name = poster.fileName(made.handle, key, made.count, made.created, ext);
      if (type === 'share') return poster.share(blob, poster.fileName(made.handle, key, made.count, made.created, 'png'), made.title).then(function () { status.textContent = ''; });
      poster.download(blob, name); status.textContent = 'Downloaded ' + name + '.';
    }).catch(function (error) { if (!error || error.name !== 'AbortError') status.textContent = 'The poster couldn’t be saved. Try again.'; });
  }
  function togglePoster(show) {
    state.posterShown = show; renderPoster();
    if (!show) return;
    if (posterBox.scrollIntoView) posterBox.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    var make = posterPart('make'); if (!make.disabled) make.focus({ preventScroll: true });
  }
  if (posterBox) {
    if (posterOpen) posterOpen.addEventListener('click', function () { togglePoster(!state.posterShown); });
    var posterClose = posterPart('close'), shareImage = part('share-image');
    if (posterClose) posterClose.addEventListener('click', function () { togglePoster(false); if (posterOpen) posterOpen.focus(); });
    // Just saved is when a reader most wants the picture, so the saved note offers it too.
    if (shareImage) shareImage.addEventListener('click', function () { togglePoster(true); });
    posterPart('make').addEventListener('click', makePoster);
    posterPart('png').addEventListener('click', function () { exportPoster('image/png'); });
    posterPart('jpg').addEventListener('click', function () { exportPoster('image/jpeg'); });
    posterPart('share').addEventListener('click', function () { exportPoster('share'); });
    posterBox.addEventListener('change', function (e) { if (e.target.hasAttribute('data-mmafc-poster-size')) clearPoster(); });
  }

  /* ---------- private lists: start one, name it, delete it ---------- */
  function fieldError(error, keys) {
    var fields = error.fields || {};
    for (var i = 0; i < keys.length; i++) { if (fields[keys[i]]) return fields[keys[i]]; }
    return error.message;
  }
  function toggleNew(show) {
    if (!newForm) return;
    newForm.hidden = !show;
    if (newOpen) newOpen.setAttribute('aria-expanded', show ? 'true' : 'false');
    if (newStatus) newStatus.textContent = '';
    if (show) { if (newCategory && categories().indexOf(categoryOf(state.board)) >= 0) newCategory.value = categoryOf(state.board); newName.value = ''; newCategory.focus(); }
  }
  function createList(e) {
    e.preventDefault();
    var submit = part('new-create'); if (submit && submit.disabled) return;
    if (submit) submit.disabled = true;
    newStatus.textContent = 'Creating your list…';
    lib.api('lists', { method: 'POST', json: { category: newCategory.value, name: newName.value } }).then(function (data) {
      toggleNew(false);
      openList(data.board); // An unsaved order on the list being left waits in the browser, as with any switch.
      announce('“' + data.title + '” created. Add fighters from the field.');
    }).catch(function (error) { newStatus.textContent = fieldError(error, ['name', 'category']); })
      .finally(function () { if (submit) submit.disabled = false; });
  }
  function closeRename() {
    if (renameForm) renameForm.hidden = true;
    if (renameOpen) renameOpen.setAttribute('aria-expanded', 'false');
  }
  function renameList(e) {
    e.preventDefault();
    var board = state.board;
    lib.api('lists/' + board + '/rename', { method: 'POST', json: { name: renameName.value } }).then(function (data) {
      if (board !== state.board) return;
      // Only the name changes: the order on screen, saved or not, is left alone.
      state.name = data.name || ''; state.title = data.title || state.title;
      if (titleEl) titleEl.textContent = state.title;
      showOverview(data.lists); closeRename();
      toolsStatus.textContent = 'Renamed.';
    }).catch(function (error) { toolsStatus.textContent = fieldError(error, ['name']); });
  }
  function deleteList() {
    var board = state.board;
    if (SCORING.indexOf(board) >= 0 || !window.confirm('Delete “' + state.title + '” and its ' + state.saved.length + ' saved picks? This can’t be undone.')) return;
    deleteBtn.disabled = true;
    lib.api('lists/' + board, { method: 'DELETE' }).then(function () {
      if (board !== state.board) return;
      state.dirty = false; storeDraft(); // Its draft goes with it.
      openList('male');
      announce('List deleted.');
    }).catch(function (error) { toolsStatus.textContent = fieldError(error, ['fighters']); })
      .finally(function () { deleteBtn.disabled = false; });
  }
  if (newOpen && newForm) {
    newOpen.addEventListener('click', function () { toggleNew(newForm.hidden); });
    newForm.addEventListener('submit', createList);
    var newCancel = part('new-cancel'); if (newCancel) newCancel.addEventListener('click', function () { toggleNew(false); newOpen.focus(); });
  }
  if (renameOpen && renameForm) {
    renameOpen.addEventListener('click', function () {
      var show = renameForm.hidden;
      renameForm.hidden = !show; renameOpen.setAttribute('aria-expanded', show ? 'true' : 'false');
      if (show) { renameName.value = state.title; renameName.focus(); renameName.select(); }
    });
    renameForm.addEventListener('submit', renameList);
    var renameCancel = part('rename-cancel'); if (renameCancel) renameCancel.addEventListener('click', function () { closeRename(); renameOpen.focus(); });
  }
  if (deleteBtn) deleteBtn.addEventListener('click', deleteList);

  /* ---------- drag and drop (pointer events; the buttons and keys do the same without it) ---------- */
  function clearMarks() {
    Array.prototype.forEach.call(picksEl.querySelectorAll('.is-drop-before,.is-drop-into'), function (n) { n.classList.remove('is-drop-before', 'is-drop-into'); });
    picksEl.classList.remove('is-drop-end'); fieldZone.classList.remove('is-drop');
  }
  // Row midpoints are measured once per drag, in page coordinates, so a long list costs nothing per pointer move.
  function measure() {
    drag.rows = Array.prototype.filter.call(picksEl.children, function (r) { return r !== drag.row && r.classList.contains('mmafc-row'); }); // Not the line under place 30.
    drag.mids = drag.rows.map(function (r) { var b = r.getBoundingClientRect(); return b.top + window.pageYOffset + b.height / 2; });
  }
  function trackDrag() {
    if (!drag) return;
    drag.ghost.style.top = (drag.y - drag.offset) + 'px';
    clearMarks();
    var box = picksEl.getBoundingClientRect(), pageY = drag.y + window.pageYOffset;
    if (drag.y >= box.top - 24 && drag.y <= box.bottom + 8 && (drag.fromPicks || !full())) {
      var index = 0;
      for (var i = 0; i < drag.mids.length; i++) { if (pageY > drag.mids[i]) index = i + 1; else break; }
      index = Math.min(index, drag.fromPicks ? state.picks.length - 1 : state.picks.length);
      drag.target = { index: index };
      var rows = drag.rows;
      if (rows[index]) rows[index].classList.add(rows[index].classList.contains('mmafc-row--empty') ? 'is-drop-into' : 'is-drop-before'); else picksEl.classList.add('is-drop-end');
    } else if (drag.fromPicks && drag.y > box.bottom + 8) { drag.target = { remove: true }; fieldZone.classList.add('is-drop'); }
    else { drag.target = null; }
  }
  function scrollWhileDragging() {
    if (!drag) return;
    var edge = 72, step = drag.y < edge ? -14 : (drag.y > window.innerHeight - edge ? 14 : 0);
    if (step) { window.scrollBy(0, step); trackDrag(); }
    drag.frame = window.requestAnimationFrame(scrollWhileDragging);
  }
  function endDrag(apply) {
    if (!drag) return;
    var done = drag; drag = null;
    window.cancelAnimationFrame(done.frame);
    try { done.handle.releasePointerCapture(done.pointerId); } catch (e) { /* already released */ }
    done.ghost.remove(); done.row.classList.remove('is-dragging'); root.classList.remove('is-sorting'); clearMarks();
    if (!apply || !done.target) return;
    if (done.target.remove) removePick(done.f); else place(done.f, done.target.index, 'drag');
  }
  root.addEventListener('pointerdown', function (e) {
    var handle = e.target.closest('[data-act="drag"]');
    if (!handle || e.button > 0 || drag) return;
    var row = handle.closest('.mmafc-row'), f = row && find(Number(row.getAttribute('data-id')));
    if (!f) return;
    e.preventDefault();
    var box = row.getBoundingClientRect(), ghost = row.cloneNode(true);
    ghost.classList.add('mmafc-row--ghost'); ghost.removeAttribute('data-id'); ghost.setAttribute('aria-hidden', 'true');
    ghost.style.width = box.width + 'px'; ghost.style.left = box.left + 'px'; ghost.style.top = box.top + 'px';
    root.appendChild(ghost); row.classList.add('is-dragging'); root.classList.add('is-sorting');
    drag = { f: f, row: row, ghost: ghost, handle: handle, pointerId: e.pointerId, offset: e.clientY - box.top, y: e.clientY, fromPicks: pickIndex(f.id) >= 0, target: null, frame: 0, rows: [], mids: [] };
    measure();
    try { handle.setPointerCapture(e.pointerId); } catch (err) { /* capture is a refinement */ }
    scrollWhileDragging();
  });
  root.addEventListener('pointermove', function (e) { if (drag && e.pointerId === drag.pointerId) { drag.y = e.clientY; trackDrag(); } });
  root.addEventListener('pointerup', function (e) { if (drag && e.pointerId === drag.pointerId) endDrag(true); });
  root.addEventListener('pointercancel', function (e) { if (drag && e.pointerId === drag.pointerId) endDrag(false); });

  /* ---------- buttons and keyboard ---------- */
  root.addEventListener('click', function (e) {
    var board = e.target.closest('[data-mmafc-board]');
    if (board) { switchTo(board.getAttribute('data-mmafc-board')); return; }
    var control = e.target.closest('[data-act]'); if (!control || control.disabled) return;
    var row = control.closest('.mmafc-row'), f = row && find(Number(row.getAttribute('data-id'))), act = control.getAttribute('data-act');
    if (!f) return;
    var index = pickIndex(f.id);
    if (act === 'up') place(f, index - 1, 'up');
    else if (act === 'down') place(f, index + 1, 'down');
    else if (act === 'remove') removePick(f);
    else if (act === 'add') place(f, state.picks.length, 'drag');
  });
  var KEYS = { ArrowUp: -1, ArrowDown: 1, PageUp: -PAGE_STEP, PageDown: PAGE_STEP, Home: -Infinity, End: Infinity };
  root.addEventListener('keydown', function (e) {
    if (e.key === 'Escape' && drag) { endDrag(false); return; }
    var handle = e.target.closest && e.target.closest('[data-act="drag"]'); if (!handle) return;
    var row = handle.closest('.mmafc-row'), f = row && find(Number(row.getAttribute('data-id'))), index = f ? pickIndex(f.id) : -1;
    if (index < 0 || !Object.prototype.hasOwnProperty.call(KEYS, e.key)) return;
    e.preventDefault();
    place(f, Math.max(0, Math.min(state.picks.length - 1, index + KEYS[e.key])), 'drag');
  });
  if (confirmBtn) confirmBtn.addEventListener('click', confirmList);
  saveBtn.addEventListener('click', save);
  resetBtn.addEventListener('click', function () { load(true); });
  moreBtn.addEventListener('click', function () { loadField(state.page >= state.pages ? state.page : state.page + 1); });
  searchEl.addEventListener('input', function () { window.clearTimeout(searchTimer); searchTimer = window.setTimeout(function () { state.query = searchEl.value.trim(); loadField(1); }, 300); });
  window.addEventListener('beforeunload', function (e) { if (state.dirty) { e.preventDefault(); e.returnValue = ''; } });

  markBoards();
  load(false);
  loadField(1);
})();
