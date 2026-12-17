const {test} = require('node:test');
const assert = require('node:assert/strict');
const {readFileSync} = require('node:fs');
const {execFileSync} = require('node:child_process');
const path = require('node:path');
const {JSDOM} = require('jsdom');
const php = process.env.MMAF_TEST_PHP || 'php';
const fixture = path.join(__dirname, 'fixture.php');
const script = readFileSync(path.join(__dirname, '../../wp-content/plugins/mma-future-data-engine/assets/event-calendar.js'), 'utf8');
const fixtureResponse = params => execFileSync(php, [fixture, String(params)], {encoding:'utf8'});
const dataFor = url => JSON.parse(fixtureResponse(new URL(url).searchParams));
const flush = async () => { await new Promise(setImmediate); await new Promise(setImmediate); };
const dateFor = day => `2027-05-${String(day).padStart(2,'0')}`;
function setup(day = 5, params = {}, beforeInit) {
  const query = new URLSearchParams({calendar_month:'2027-05',calendar_date:dateFor(day),calendar_tz:'Europe/Belgrade',...params});
  const dom = new JSDOM(fixtureResponse(query), {url:`http://127.0.0.1:8098/fixture.php?${query}`,runScripts:'outside-only'});
  const win = dom.window;
  const requests = [];
  win.fetch = async url => { requests.push(new URL(url)); return {ok:true,json:async()=>dataFor(url)}; };
  if (beforeInit) beforeInit(win);
  win.HTMLElement.prototype.scrollIntoView = function () { win.lastScrollTarget = this; };
  win.eval(script);
  return {dom,win,doc:win.document,requests,close:()=>win.close()};
}
const events = doc => [...doc.querySelectorAll('[data-calendar-event]')];
const action = (doc, name) => doc.querySelector(`[data-calendar-action="${name}"]`);
const selectDay = async (doc, day) => { doc.querySelector(`[data-calendar-date="${dateFor(day)}"]`).click(); await flush(); };

for (const [day,total] of [[1,0],[2,1],[3,3],[4,4],[5,19],[6,23]]) {
  test(`${total} events: SSR, progressive loading, totals and unique access to every event`, async () => {
    const t = setup(day);
    try {
      assert.equal(events(t.doc).length, Math.min(3,total));
      assert.equal(t.doc.querySelectorAll('details[open]').length,0);
      assert.equal(t.doc.querySelector('.mmaf-calendar__total').textContent, `${total} ${total===1?'event':'events'}`);
      let rounds = 0;
      while (action(t.doc,'more')) {
        action(t.doc,'more').click();
        // Repeated activation while loading must not duplicate the request.
        action(t.doc,'more')?.click();
        await flush();
        assert.ok(++rounds < 10);
      }
      assert.equal(events(t.doc).length,total);
      assert.equal(new Set(events(t.doc).map(el=>el.dataset.calendarEvent)).size,total);
      assert.equal(t.requests.length, Math.max(0,Math.ceil(total/3)-1));
      assert.ok(t.requests.every(url=>url.searchParams.get('per_page')==='3'));
      if (total) assert.equal(t.doc.querySelector('.mmaf-calendar__count').textContent,`Showing ${total} of ${total}`);
      if (total>3) {
        action(t.doc,'fewer').click();
        assert.equal(events(t.doc).length,3);
        assert.equal(t.doc.querySelectorAll('details[open]').length,0);
        assert.equal(t.doc.activeElement.tagName,'SUMMARY');
        assert.equal(t.win.lastScrollTarget,t.doc.querySelector('[data-calendar-day]'));
        action(t.doc,'more').click(); await flush();
        assert.equal(events(t.doc).length,6 > total ? total : 6);
      }
    } finally { t.close(); }
  });
}

test('single open detail, fighter/source links, unknown time and empty card', async()=>{
  const t=setup();
  try {
    const [first,second]=events(t.doc);
    first.open=true; first.dispatchEvent(new t.win.Event('toggle'));
    second.open=true; second.dispatchEvent(new t.win.Event('toggle'));
    assert.equal(first.open,false); assert.equal(second.open,true);
    assert.ok(first.querySelector('.mmaf-calendar__bouts a').href.endsWith('/fighters/example-a/'));
    assert.equal(first.querySelectorAll('.mmaf-calendar__bouts a[target="_blank"]').length,9);
    assert.match(second.textContent,/Time TBC/); assert.match(second.textContent,/Fight card to be confirmed/);
    assert.equal(second.querySelector('time').dateTime,dateFor(5));
    await selectDay(t.doc,4);
    assert.equal(t.doc.querySelectorAll('details[open]').length,0);
    assert.equal(events(t.doc).length,3);
  } finally {t.close();}
});

test('append failure retains entries and open details, restores retry focus and retries same page',async()=>{
  let fail=true;
  const t=setup(5,{},win=>{win.fetch=async url=>{if(fail)throw Error('offline');return{ok:true,json:async()=>dataFor(url)}}});
  try {
    events(t.doc)[0].open=true;
    action(t.doc,'more').click(); await flush();
    assert.equal(events(t.doc).length,3); assert.equal(events(t.doc)[0].open,true);
    assert.match(t.doc.querySelector('[data-calendar-feedback]').textContent,/could not be loaded/);
    assert.equal(t.doc.activeElement.dataset.calendarAction,'more');
    assert.equal(t.doc.querySelector('[data-calendar-day]').hasAttribute('aria-busy'),false);
    fail=false; action(t.doc,'more').click(); await flush();
    assert.equal(events(t.doc).length,6); assert.equal(t.doc.querySelector('[data-calendar-feedback]').textContent,'');
  }finally{t.close();}
});

test('a late day response cannot replace a newer selected day',async()=>{
  const pending=[];
  const t=setup(3,{},win=>{win.fetch=url=>new Promise(resolve=>pending.push({url,resolve}));});
  try{
    t.doc.querySelector(`[data-calendar-date="${dateFor(5)}"]`).click();
    t.doc.querySelector(`[data-calendar-date="${dateFor(6)}"]`).click();
    pending[1].resolve({ok:true,json:async()=>dataFor(pending[1].url)}); await flush();
    pending[0].resolve({ok:true,json:async()=>dataFor(pending[0].url)}); await flush();
    assert.match(t.doc.querySelector('.mmaf-calendar__day-heading h3').textContent,/May 6/);
    assert.equal(t.doc.querySelector('.mmaf-calendar__total').textContent,'23 events');
    assert.ok(events(t.doc).every(el=>Number(el.dataset.calendarEvent)>=600));
    assert.equal(new URL(t.win.location.href).searchParams.get('calendar_date'),dateFor(6));
  }finally{t.close();}
});

test('late month response and pending day cannot overwrite newer navigation',async()=>{
  const pending=[];
  const t=setup(3,{},win=>{win.fetch=url=>new Promise(resolve=>pending.push({url,resolve}));});
  try{
    t.doc.querySelector(`[data-calendar-date="${dateFor(5)}"]`).click();
    action(t.doc,'next').click(); action(t.doc,'next').click();
    pending[2].resolve({ok:true,json:async()=>dataFor(pending[2].url)}); await flush();
    pending[1].resolve({ok:true,json:async()=>dataFor(pending[1].url)});
    pending[0].resolve({ok:true,json:async()=>dataFor(pending[0].url)}); await flush();
    assert.equal(t.doc.querySelector('.mmaf-calendar__month').textContent,'July 2027');
    assert.equal(events(t.doc).length,0);
    assert.match(t.doc.querySelector('[data-calendar-day]').textContent,/Select an available day/);
    assert.equal(t.doc.querySelector('[data-calendar-grid]').inert,false);
  }finally{t.close();}
});

test('month/day errors are recoverable and pending coverage remains visible',async()=>{
  let fail=true;
  const t=setup(3,{},win=>{win.fetch=async url=>({ok:!fail,json:async()=>dataFor(url)})});
  try{
    await selectDay(t.doc,7); assert.ok(action(t.doc,'retry-day'));
    fail=false; action(t.doc,'retry-day').click(); await flush();
    assert.match(t.doc.querySelector('[data-calendar-day]').textContent,/details may still change/);
    fail=true; action(t.doc,'next').click(); await flush(); assert.ok(action(t.doc,'retry-month'));
    fail=false; action(t.doc,'retry-month').click(); await flush();
    assert.equal(t.doc.querySelector('.mmaf-calendar__month').textContent,'June 2027');
  }finally{t.close();}
});

test('six-week grid, keyboard navigation, URL preservation and pagination reset',async()=>{
  const t=setup(5,{calendar_page:'2',campaign:'test'});
  try{
    assert.equal(t.doc.querySelectorAll('.mmaf-calendar__grid tbody tr').length,6);
    assert.equal(events(t.doc)[0].dataset.calendarEvent,'503');
    assert.equal(t.doc.querySelector('.mmaf-calendar__count').textContent,'Showing 4–6 of 19');
    action(t.doc,'first').click(); await flush(); assert.equal(events(t.doc)[0].dataset.calendarEvent,'500');
    const date=t.doc.querySelector(`[data-calendar-date="${dateFor(5)}"]`);
    date.focus(); date.dispatchEvent(new t.win.KeyboardEvent('keydown',{key:'ArrowRight',bubbles:true}));
    assert.equal(t.doc.activeElement.dataset.calendarDate,dateFor(6));
    await selectDay(t.doc,6);
    const url=new URL(t.win.location.href); assert.equal(url.searchParams.get('campaign'),'test'); assert.equal(url.searchParams.has('calendar_page'),false);
  }finally{t.close();}
});

test('timezone selection resets to today and uses the selected zone in both requests',async()=>{
  const t=setup();
  try{
    const select=t.doc.querySelector('[data-calendar-timezone]'); select.value='Asia/Tokyo'; select.dispatchEvent(new t.win.Event('change')); await flush();
    assert.equal(t.requests.length,2); assert.ok(t.requests.every(url=>url.searchParams.get('timezone')==='Asia/Tokyo'));
    assert.equal(t.win.localStorage.getItem('mmafCalendarTimezone'),'Asia/Tokyo');
    assert.equal(new URL(t.win.location.href).searchParams.get('calendar_date'),new Intl.DateTimeFormat('en-CA',{timeZone:'Asia/Tokyo',year:'numeric',month:'2-digit',day:'2-digit'}).format(new Date()));
  }finally{t.close();}
});

test('blocked browser storage does not prevent enhancement',()=>{
  const t=setup(5,{},win=>Object.defineProperty(win,'localStorage',{get(){throw Error('blocked')}}));
  try{assert.ok(action(t.doc,'more'));assert.equal(events(t.doc).length,3);}finally{t.close();}
});

test('server fallback pages are linked and clamp out-of-range requests',()=>{
  const query=new URLSearchParams({calendar_month:'2027-05',calendar_date:dateFor(5),calendar_page:'2',calendar_tz:'Asia/Tokyo',nojs:'1'});
  const dom=new JSDOM(fixtureResponse(query),{url:'http://127.0.0.1:8098/fixture.php'});
  try{
    const links=[...dom.window.document.querySelectorAll('.mmaf-calendar__pagination a')];
    assert.equal(links.length,2);
    assert.deepEqual(links.map(a=>new URL(a.href).searchParams.get('calendar_page')),['1','3']);
    assert.ok(links.every(a=>new URL(a.href).searchParams.get('calendar_tz')==='Asia/Tokyo'));
    assert.equal(dom.window.document.querySelectorAll('details').length,3);
    assert.equal(dom.window.document.querySelectorAll('script').length,0);
    query.set('calendar_page','999');
    const last=new JSDOM(fixtureResponse(query));
    assert.equal(last.window.document.querySelectorAll('details').length,1);
    assert.match(last.window.document.querySelector('.mmaf-calendar__count').textContent,/19–19 of 19/);
    last.window.close();
  }finally{dom.window.close();}
});

const target = doc => doc.querySelector('.mmaf-calendar__event.is-target');
const flat = html => html.replace(/>\s+</g, '><').trim();
const toggle = (t, details, open) => { details.open = open; details.dispatchEvent(new t.win.Event('toggle')); };

test('an email deep link (calendar_event) opens that event on the page that lists it', () => {
  // 507 is the 8th of 19 events on May 5: page 3 of three-event pages.
  const t = setup(5, {calendar_event:'507'});
  try {
    assert.equal(t.doc.querySelector('[data-calendar-day]').dataset.page, '3');
    assert.deepEqual(events(t.doc).map(el => el.dataset.calendarEvent), ['506','507','508']);
    assert.equal(t.doc.querySelector('.mmaf-calendar__count').textContent, 'Showing 7–9 of 19');
    const card = t.doc.getElementById('mmaf-event-507');
    assert.equal(card, target(t.doc));
    assert.equal(card.open, true);
    assert.equal(card.hasAttribute('name'), false, 'the linked card leaves the exclusive group so opening another card cannot close it');
    assert.deepEqual([...t.doc.querySelectorAll('details[open]')], [card]);
    assert.equal(t.win.lastScrollTarget, card);
    assert.equal(t.requests.length, 0, 'the server markup is kept');
    assert.ok(events(t.doc).every(el => el.id === `mmaf-event-${el.dataset.calendarEvent}`));
  } finally { t.close(); }
});

test('the linked card stays open until the reader closes it, then joins the accordion again', async () => {
  const t = setup(5, {calendar_event:'501'});
  try {
    const card = target(t.doc);
    assert.equal(card.dataset.calendarEvent, '501');
    const first = events(t.doc)[0];
    toggle(t, first, true);
    assert.equal(card.open, true); assert.equal(first.open, true);
    action(t.doc, 'more').click(); await flush();
    assert.equal(events(t.doc).length, 6);
    assert.ok(events(t.doc).slice(3).every(el => el.id === `mmaf-event-${el.dataset.calendarEvent}`), 'appended cards carry the same stable ids');
    action(t.doc, 'fewer').click();
    assert.equal(events(t.doc).length, 3);
    assert.equal(card.open, true, '"Show fewer" leaves the untouched linked card open');
    assert.equal(first.open, false);
    toggle(t, card, false);
    assert.equal(target(t.doc), null);
    assert.equal(card.getAttribute('name'), first.getAttribute('name'));
    toggle(t, card, true); toggle(t, first, true);
    assert.equal(card.open, false, 'once touched, it behaves like any other card');
  } finally { t.close(); }
});

test('a saved time zone does not reload a deep link, and moving on drops the event from the URL', async () => {
  const t = setup(5, {calendar_event:'502'}, win => {
    win.localStorage.setItem('mmafCalendarTimezone', 'Asia/Tokyo');
    win.history.replaceState({}, '', win.location.href + '#mmaf-event-502');
  });
  try {
    assert.equal(t.requests.length, 0);
    assert.equal(t.doc.querySelector('[data-calendar-timezone]').value, 'Europe/Belgrade');
    assert.ok(target(t.doc));
    await selectDay(t.doc, 6);
    const url = new URL(t.win.location.href);
    assert.equal(url.searchParams.has('calendar_event'), false);
    assert.equal(url.hash, '');
    assert.equal(target(t.doc), null);
  } finally { t.close(); }
});

test('a deep link to an event the day no longer lists explains why', () => {
  const t = setup(4, {calendar_event:'999'});
  try {
    assert.equal(target(t.doc), null);
    assert.equal(t.doc.querySelector('[data-calendar-day]').dataset.page, '1');
    assert.match(t.doc.querySelector('[data-calendar-day]').textContent, /no longer listed on this day/);
  } finally { t.close(); }
});

test('calendar_date without calendar_month opens that date\'s month', () => {
  const query = new URLSearchParams({calendar_date:'2027-06-08', calendar_tz:'Europe/Belgrade', calendar_event:'801'});
  const dom = new JSDOM(fixtureResponse(query));
  try {
    const doc = dom.window.document;
    assert.equal(doc.querySelector('.mmaf-calendar').dataset.month, '2027-06');
    assert.equal(doc.querySelector('.mmaf-calendar__month').textContent, 'June 2027');
    assert.match(doc.querySelector('.mmaf-calendar__day-heading h3').textContent, /June 8, 2027/);
    assert.equal(doc.querySelector('.mmaf-calendar__event.is-target').id, 'mmaf-event-801');
    assert.doesNotMatch(doc.querySelector('[data-calendar-day]').textContent, /Select an available day/);
  } finally { dom.window.close(); }
});

test('bout rows: matchup with links, weight class, and a reminder in its own column; Follow sits beside each fighter', () => {
  const t = setup(5);
  try {
    const [first, , postponed] = events(t.doc);
    const row = first.querySelector('.mmaf-calendar__bout:nth-child(2)');
    assert.deepEqual([...row.children].map(el => el.className), ['mmaf-calendar__matchup','mmaf-calendar__weight','mmaf-calendar__bout-actions']);
    const fighters = row.querySelectorAll('.mmaf-calendar__matchup > .mmaf-calendar__fighter');
    assert.equal(fighters.length, 2);
    assert.equal(row.querySelector('.mmaf-calendar__matchup > b').textContent, 'vs');
    assert.deepEqual([...fighters].map(el => el.querySelector('a').textContent), ['Fighter A 2','Fighter B 2']);
    assert.deepEqual([...fighters].map(el => el.querySelector('[data-mmaf-follow]').dataset.mmafFollow), ['1001','2001']);
    assert.equal(row.querySelector('.mmaf-calendar__weight').textContent, 'Lightweight');
    const reminder = row.querySelector('.mmaf-calendar__bout-actions > .mmaf-calendar__reminder');
    assert.equal(reminder.dataset.mmafReminder, '5001');
    assert.equal(reminder.getAttribute('aria-pressed'), 'false');
    assert.equal(reminder.textContent, 'Remind me');
    assert.equal(first.querySelector('.mmaf-calendar__bout').querySelectorAll('[data-mmaf-follow]').length, 1, 'a fighter without an id gets no Follow button');
    const third = first.querySelector('.mmaf-calendar__bout:nth-child(3)');
    assert.deepEqual([...third.querySelectorAll('[data-mmaf-follow]:not([hidden])')].map(el => el.dataset.mmafFollow), ['1002'], 'a fighter who is not on the ranking gets no visible Follow button');
    const existing = third.querySelector('[data-mmaf-follow="2002"]');
    assert.ok(existing && existing.hidden && existing.dataset.mmafFollowExisting === 'reveal', 'his existing followers get a hidden button the script reveals, to unfollow');
    assert.equal(postponed.querySelectorAll('[data-mmaf-reminder]').length, 0, 'postponed events offer no reminders');
  } finally { t.close(); }
});

test('client-rendered cards match the server markup', async () => {
  const server = new JSDOM(fixtureResponse(new URLSearchParams({calendar_month:'2027-05', calendar_date:dateFor(5), calendar_tz:'Europe/Belgrade'})));
  const t = setup(5, {calendar_page:'2'}, win => { win.mmafNotifications = {featureEnabled:true}; });
  try {
    action(t.doc, 'first').click(); await flush();
    const expected = [...server.window.document.querySelectorAll('[data-calendar-event]')].map(el => flat(el.outerHTML));
    assert.equal(expected.length, 3);
    assert.deepEqual(events(t.doc).map(el => flat(el.outerHTML)), expected);
  } finally { t.close(); server.window.close(); }
});

test('postponed events carry a badge; the place is shown once', async () => {
  const t = setup(5);
  try {
    const [first, , postponed] = events(t.doc);
    assert.equal(postponed.querySelector('.mmaf-calendar__summary .mmaf-calendar__badge').textContent, 'Postponed');
    assert.equal(first.querySelector('.mmaf-calendar__badge'), null);
    assert.equal(first.querySelectorAll('.mmaf-calendar__meta').length, 1);
    assert.equal(first.querySelector('.mmaf-calendar__summary .mmaf-calendar__meta').textContent, 'Event Arena · Belgrade, Serbia');
    action(t.doc, 'more').click(); await flush();
    assert.equal(events(t.doc)[5].querySelector('.mmaf-calendar__badge').textContent, 'Postponed');
  } finally { t.close(); }
});

test('the page size comes from the server', async () => {
  const t = setup(5);
  try {
    assert.equal(t.doc.querySelector('.mmaf-calendar').dataset.pageSize, '3');
  } finally { t.close(); }
  const five = setup(5, {}, win => { win.document.querySelector('.mmaf-calendar').dataset.pageSize = '5'; });
  try {
    assert.equal(action(five.doc, 'more').textContent, 'Show 5 more');
    action(five.doc, 'more').click(); await flush();
    assert.equal(five.requests[0].searchParams.get('per_page'), '5');
  } finally { five.close(); }
});

test('the legend explains every day state', () => {
  const t = setup(5);
  try {
    assert.deepEqual([...t.doc.querySelectorAll('.mmaf-calendar__legend i')].map(i => i.className), ['is-past','is-covered','is-partial','is-manual','is-uncovered','is-today','is-selected']);
  } finally { t.close(); }
});

test('past days with events open their results; a past day without events stays closed', async () => {
  const t = setup(5, {}, win => { win.mmafNotifications = {featureEnabled:true}; });
  try {
    assert.equal(t.doc.querySelector(`[data-calendar-date="${dateFor(1)}"]`), null, 'nothing was listed on May 1');
    const cell = t.doc.querySelector(`td[data-date="${dateFor(4)}"]`);
    assert.ok(cell.classList.contains('is-past'));
    await selectDay(t.doc, 4);
    assert.equal(events(t.doc).length, 3);
    assert.ok(events(t.doc).every(el => el.classList.contains('is-past')));
    assert.equal(t.doc.querySelectorAll('.mmaf-calendar__event time').length, 0, 'a past card shows its result state, not a start time');
    assert.equal(t.doc.querySelectorAll('[data-mmaf-reminder]').length, 0, 'no reminders for what has happened');
    // Server markup for the past day matches what the script draws.
    const server = new JSDOM(fixtureResponse(new URLSearchParams({calendar_month:'2027-05', calendar_date:dateFor(4), calendar_tz:'Europe/Belgrade'})));
    try {
      assert.deepEqual(events(t.doc).map(el => flat(el.outerHTML)), [...server.window.document.querySelectorAll('[data-calendar-event]')].map(el => flat(el.outerHTML)));
    } finally { server.window.close(); }
  } finally { t.close(); }
});

test('a final card marks each winner, shows the outcome, and says it is final', () => {
  const t = setup(4);
  try {
    const [final, pending, postponed] = events(t.doc);
    assert.equal(final.querySelector('.mmaf-calendar__state').textContent, 'Final');
    assert.match(final.querySelector('.mmaf-calendar__when-closed').textContent, /View results/);
    const rows = [...final.querySelectorAll('.mmaf-calendar__bout')];
    assert.deepEqual([...rows[0].querySelectorAll('.mmaf-calendar__fighter')].map(el => el.className), ['mmaf-calendar__fighter is-winner', 'mmaf-calendar__fighter is-loser']);
    assert.match(rows[0].querySelector('.mmaf-calendar__fighter.is-winner').textContent, /Fighter A 1W\(winner\)/);
    assert.equal(rows[0].querySelector('.mmaf-calendar__result').textContent, 'KO/TKO (Punches) · R2 · 3:14');
    assert.equal(rows[1].querySelector('.is-winner a').textContent, 'Fighter B 2');
    assert.equal(rows[2].querySelectorAll('.is-winner, .is-loser').length, 0, 'a draw has no winner');
    assert.equal(rows[8].querySelector('.mmaf-calendar__result').textContent, 'Cancelled');
    assert.deepEqual([...rows[0].children].map(el => el.className), ['mmaf-calendar__matchup','mmaf-calendar__weight','mmaf-calendar__result']);
    assert.equal(pending.querySelector('.mmaf-calendar__state').textContent, 'Result pending');
    assert.match(pending.querySelector('.mmaf-calendar__note').textContent, /once they are confirmed/);
    assert.equal(postponed.querySelector('.mmaf-calendar__state'), null, 'a postponed card did not take place, so it has no result state');
    assert.equal(postponed.querySelector('.mmaf-calendar__badge').textContent, 'Postponed');
    assert.equal(postponed.querySelectorAll('.mmaf-calendar__result').length, 0);
  } finally { t.close(); }
});

test('partial, pending and stale results say so per bout', async () => {
  const t = setup(4);
  try {
    action(t.doc, 'more').click(); await flush();
    const partial = events(t.doc)[3];
    assert.equal(partial.querySelector('.mmaf-calendar__state').textContent, 'Results incoming');
    const results = [...partial.querySelectorAll('.mmaf-calendar__result')];
    assert.equal(results.filter(el => !el.classList.contains('is-open')).length, 4);
    assert.ok(results.slice(4).every(el => el.classList.contains('is-open') && el.textContent === 'Result pending'));
    await selectDay(t.doc, 3);
    const stale = events(t.doc)[0];
    assert.equal(stale.querySelector('.mmaf-calendar__state').textContent, 'No result recorded');
    assert.ok([...stale.querySelectorAll('.mmaf-calendar__result')].every(el => el.textContent === 'No result recorded'));
  } finally { t.close(); }
});

test('a bout recorded after the card was announced is listed with its result', () => {
  const t = setup(2);
  try {
    const rows = [...events(t.doc)[0].querySelectorAll('.mmaf-calendar__bout')];
    const late = rows[rows.length - 1];
    assert.equal(late.querySelector('.mmaf-calendar__weight').textContent, 'Featherweight · Not on the announced card');
    assert.equal(late.querySelector('.is-winner').textContent, 'Late Fighter BW(winner)');
    assert.equal(late.querySelector('.is-loser a').getAttribute('href'), '/fighters/late-a/');
  } finally { t.close(); }
});

test('a deep link to a past event opens its results card', () => {
  const t = setup(4, {calendar_event:'400'});
  try {
    assert.equal(target(t.doc).id, 'mmaf-event-400');
    assert.equal(target(t.doc).open, true);
    assert.doesNotMatch(t.doc.querySelector('[data-calendar-day]').textContent, /no longer listed/);
  } finally { t.close(); }
});
