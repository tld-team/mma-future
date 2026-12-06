const {test}=require('node:test');
const assert=require('node:assert/strict');
const {readFileSync}=require('node:fs');
const path=require('node:path');
const {JSDOM,VirtualConsole}=require('jsdom');
const asset=name=>readFileSync(path.join(__dirname,'../../wp-content/plugins/mma-future-data-engine/assets/'+name),'utf8');
const scripts=[asset('community.js'),asset('community-poster.js'),asset('community-editor.js')];
const wait=ms=>new Promise(resolve=>setTimeout(resolve,ms));
const flush=async()=>{await wait(80);await new Promise(setImmediate);};

const page=size=>`<div data-mmafc-editor data-size="${size}">
  <nav><div data-mmafc-boards><button type="button" data-mmafc-board="male">Men’s Top 100 <span data-mmafc-board-count></span></button><button type="button" data-mmafc-board="female">Women’s Top 100 <span data-mmafc-board-count></span></button></div>
  <select data-mmafc-board-select><option value="">Choose a division</option><option value="lightweight">Lightweight</option><option value="middleweight">Middleweight</option></select></nav>
  <p data-mmafc-editor-note hidden></p>
  <div data-mmafc-stale hidden><p data-mmafc-stale-text></p><button type="button" data-mmafc-confirm>My list is still current</button></div>
  <h2 data-mmafc-list-title>Men’s Top 100</h2><p data-mmafc-total></p><ol data-mmafc-picks></ol>
  <div data-mmafc-fill hidden><span data-mmafc-fill-label></span><button type="button" data-mmafc-fill-to="10">Top 10</button><button type="button" data-mmafc-fill-to="30">Top 30</button><button type="button" data-mmafc-fill-to="100">Top 100</button></div>
  <section data-mmafc-field-zone><input type="search" data-mmafc-field-search><ul data-mmafc-field></ul><p data-mmafc-field-status></p><button type="button" data-mmafc-field-more hidden>Show more fighters</button></section>
  <p data-mmafc-live></p>
  <div data-mmafc-share hidden><p data-mmafc-share-text></p><a data-mmafc-share-link href=""></a><button type="button" data-mmafc-share-copy hidden>Copy link</button><p data-mmafc-share-status></p></div>
  <section data-mmafc-poster hidden>
    <label><input type="radio" name="s" value="10" data-mmafc-poster-size checked></label><label><input type="radio" name="s" value="30" data-mmafc-poster-size></label><label><input type="radio" name="s" value="50" data-mmafc-poster-size></label><label><input type="radio" name="s" value="all" data-mmafc-poster-size></label>
    <button type="button" data-mmafc-poster-make>Create image</button><button type="button" data-mmafc-poster-png hidden>PNG</button><button type="button" data-mmafc-poster-jpg hidden>JPG</button><button type="button" data-mmafc-poster-share hidden>Share</button>
    <p data-mmafc-poster-status></p><div data-mmafc-poster-preview></div>
  </section>
  <p data-mmafc-save-status></p><button type="button" data-mmafc-reset hidden>Reset</button><button type="button" data-mmafc-save>Save list</button>
</div>`;
const LEADING=[275,242,215,193,175,160,148,139,132,127,122,117,112,108,104,100,96,92,88,85,82];
const POINTS=Array.from({length:100},(_,i)=>i<21?LEADING[i]:100-i);
const ranked=n=>({fighter_id:n,display_name:'Fighter '+n,permalink:'https://site.test/fighters/'+n+'/',image:null,weight_class:'light_heavyweight',record:{wins:5,losses:1,draws:0},rank:n});
const listed=(n,extra={})=>({fighter_id:n,display_name:'Fighter '+n,permalink:'https://site.test/fighters/'+n+'/',image_url:'',weight_class:'light_heavyweight',record:'5-1',official_rank:n,eligible:true,note:'',...extra});
const overview=(counts={})=>['male','female','lightweight','middleweight'].map(board=>({board,label:board,scoring:board==='male'||board==='female',count:counts[board]||0,stale:false}));
const list=(ids,revision=1,extra={})=>{
  const board=extra.board||'male',scoring=board==='male'||board==='female';
  return{board,label:board,title:(board==='female'?'Women’s':board==='male'?'Men’s':'Lightweight')+' Top 100',scoring,revision,size:100,points:scoring?POINTS:[],counts:scoring,counts_from:null,reason:scoring?'':'private',stale:false,expiring:false,expires_at:null,lists:overview({[board]:ids.length}),field:{board,exclude:[]},items:ids.map(id=>typeof id==='number'?listed(id):id),...extra};
};
const reply=(status,body)=>({ok:status>=200&&status<300,status,text:async()=>typeof body==='string'?body:JSON.stringify(body),json:async()=>body});
const field=(page=1,count=15,pages=1)=>reply(200,{items:Array.from({length:count},(_,i)=>ranked((page-1)*count+i+1)),page,total_pages:pages});

function setup(handler,before,options={}){
  const virtualConsole=new VirtualConsole(); // jsdom has no canvas; its "not implemented" notes are noise here.
  const dom=new JSDOM(page(options.size||100),{url:options.url||'https://site.test/account/my-rankings/',runScripts:'outside-only',pretendToBeVisual:true,virtualConsole});const win=dom.window;const calls=[];
  win.mmafCommunity={ajaxUrl:'https://site.test/wp-admin/admin-ajax.php',restUrl:'https://site.test/wp-json/mma-future/v1/community/',rankingsUrl:'https://site.test/wp-json/mma-future/v1/rankings',profileBase:'https://site.test/fan/',profileFormUrl:'https://site.test/account/profile/'};
  win.mmafPosterConfig={logoUrl:'https://site.test/logo.png',site:'site.test',name:'Nikola'};
  win.fetch=async(url,opts={})=>{calls.push({url:String(url),options:opts});return handler(String(url),opts,calls);};
  if(before)before(win);
  scripts.forEach(script=>win.eval(script));
  const doc=win.document;
  return{dom,win,doc,calls,
    picks:()=>[...doc.querySelectorAll('[data-mmafc-picks] [data-id]')].map(row=>Number(row.getAttribute('data-id'))),
    fieldIds:()=>[...doc.querySelectorAll('[data-mmafc-field] [data-id]')].map(row=>Number(row.getAttribute('data-id'))),
    click:(id,act)=>doc.querySelector('[data-mmafc-editor] [data-id="'+id+'"] [data-act="'+act+'"]').click(),
    q:sel=>doc.querySelector(sel),
    status:()=>doc.querySelector('[data-mmafc-save-status]').textContent,
    live:()=>doc.querySelector('[data-mmafc-live]').textContent};
}
const routes=(saved,extra)=>(url,options,calls)=>{
  if(url.includes('admin-ajax'))return reply(200,{success:true,data:{loggedIn:true,nonce:'nonce-1',handle:'nikola',key:'reader-key'}});
  const custom=extra&&extra(url,options,calls);if(custom)return custom;
  const m=/\/community\/lists\/([a-z_]+)$/.exec(url);
  if(m&&(!options.method||options.method==='GET')){const value=typeof saved==='function'?saved(m[1]):saved;return reply(200,value.board===m[1]?value:list([],0,{board:m[1]}));}
  if(url.includes('/rankings?'))return field();
  throw Error('Unexpected request '+url);
};

test('shows the saved picks, one open place after them, and the points each place earns',async()=>{
  const t=setup(routes(list([3,1,7])));
  try{
    await flush();
    assert.deepEqual(t.picks(),[3,1,7]);
    const rows=[...t.doc.querySelectorAll('[data-mmafc-picks] > li')];assert.equal(rows.length,4,'three picks and the next place');
    assert.ok(rows[3].classList.contains('mmafc-row--empty'));assert.equal(rows[3].querySelector('.mmafc-row__points').textContent,'+1.93');
    assert.deepEqual(rows.slice(0,3).map(r=>r.querySelector('.mmafc-row__points').textContent),['+2.75','+2.42','+2.15']);
    assert.ok(!t.fieldIds().some(id=>[3,1,7].includes(id)));assert.equal(t.fieldIds().length,12);
    assert.equal(t.q('[data-mmafc-total]').textContent,'3 of 100 · adds 7.32 points to the fan ranking');
    assert.match(rows[0].querySelector('.mmafc-row__meta').textContent,/Light Heavyweight · 5-1 · Official #3/);
    assert.equal(t.status(),'');
    assert.match(t.calls.find(c=>c.url.includes('/rankings?')).url,/board=male&per_page=50&page=1$/);
    assert.ok(t.calls.some(c=>c.url.endsWith('/community/lists/male')));
    assert.equal(t.q('[data-mmafc-board="male"]').getAttribute('aria-pressed'),'true');assert.equal(t.q('[data-mmafc-board="male"] [data-mmafc-board-count]').textContent,'3');
    const fill=t.q('[data-mmafc-fill]');assert.equal(fill.hidden,false);assert.match(fill.textContent,/Fill the rest/);
  }finally{t.dom.window.close();}
});

test('buttons reorder, add at the end and remove, and the change is announced',async()=>{
  const t=setup(routes(list([3,1,7])));
  try{
    await flush();
    t.click(7,'up');assert.deepEqual(t.picks(),[3,7,1]);await wait(60);assert.equal(t.live(),'Fighter 7 moved to position 2.');
    assert.equal(t.doc.activeElement.getAttribute('data-act'),'up','focus stays on the control that was used');
    t.click(7,'up');assert.deepEqual(t.picks(),[7,3,1]);assert.equal(t.doc.activeElement.getAttribute('data-act'),'drag','at the top, focus moves to the handle because Up is unavailable');
    t.click(5,'add');assert.deepEqual(t.picks(),[7,3,1,5]);assert.ok(!t.fieldIds().includes(5));await wait(60);assert.equal(t.live(),'Fighter 5 added at position 4.');
    t.click(3,'remove');assert.deepEqual(t.picks(),[7,1,5]);assert.ok(t.fieldIds().includes(3));await wait(60);assert.equal(t.live(),'Fighter 3 removed from your list.');
    assert.equal(t.status(),'Unsaved changes');assert.equal(t.q('[data-mmafc-reset]').hidden,false);
    t.click(5,'remove');t.click(7,'down');t.click(3,'add');t.click(3,'up');t.click(3,'up');t.click(7,'down');
    assert.deepEqual(t.picks(),[3,1,7]);assert.equal(t.status(),'','returning to the saved order is not a change');assert.equal(t.q('[data-mmafc-reset]').hidden,true);
  }finally{t.dom.window.close();}
});

test('a full list takes nobody new until the reader makes room',async()=>{
  const t=setup(routes(list([1,2,3,4,5])),null,{size:5});
  try{
    await flush();
    assert.equal(t.doc.querySelectorAll('[data-mmafc-picks] > li').length,5,'no open place on a full list');
    assert.equal(t.q('[data-mmafc-editor] [data-id="9"] [data-act="add"]').disabled,true);
    assert.equal(t.q('[data-mmafc-field-status]').textContent,'Your list is full. Remove a fighter to add another.');
    assert.equal(t.q('[data-mmafc-fill]').hidden,true);
    t.click(5,'remove');t.click(9,'add');assert.deepEqual(t.picks(),[1,2,3,4,9]);
  }finally{t.dom.window.close();}
});

test('the keys move a fighter from its handle: arrows by one, Page Up and Down by ten, Home and End to the ends',async()=>{
  const ids=Array.from({length:25},(_,i)=>i+20);
  const t=setup(routes(list(ids)));
  const press=(id,key)=>{const handle=t.q('[data-mmafc-picks] [data-id="'+id+'"] [data-act="drag"]');handle.focus();const event=new t.win.KeyboardEvent('keydown',{key,bubbles:true,cancelable:true});handle.dispatchEvent(event);return event;};
  try{
    await flush();
    assert.equal(press(21,'ArrowUp').defaultPrevented,true);assert.equal(t.picks()[0],21);
    assert.equal(t.doc.activeElement,t.q('[data-mmafc-picks] [data-id="21"] [data-act="drag"]'));
    press(21,'PageDown');assert.equal(t.picks().indexOf(21),10);
    press(21,'PageUp');assert.equal(t.picks().indexOf(21),0);
    press(21,'End');assert.equal(t.picks().indexOf(21),24);
    press(21,'ArrowDown');assert.equal(t.picks().indexOf(21),24,'a fighter cannot move past the last filled place');
    press(21,'Home');assert.equal(t.picks().indexOf(21),0);
    const fieldHandle=t.q('[data-mmafc-field] [data-id="3"] [data-act="drag"]');const event=new t.win.KeyboardEvent('keydown',{key:'ArrowUp',bubbles:true,cancelable:true});fieldHandle.dispatchEvent(event);
    assert.equal(event.defaultPrevented,false,'a fighter in the field is added with its button, not the keys');
  }finally{t.dom.window.close();}
});

test('saving sends the order to the list with the revision it started from',async()=>{
  const t=setup(routes(list([3,1,7],4),(url,options)=>url.endsWith('/lists/male')&&options.method==='POST'?reply(200,list([1,3,7],5)):null),win=>win.localStorage.setItem('mmafc-top10:reader-key','{"revision":2,"picks":[]}'));
  try{
    await flush();
    assert.equal(t.win.localStorage.getItem('mmafc-top10:reader-key'),null,'the draft of the old single Top 10 is dropped');
    t.click(1,'up');assert.ok(t.win.localStorage.getItem('mmafc-list:male:reader-key'),'an unsaved order is kept in the browser');
    t.q('[data-mmafc-save]').click();await flush();
    const save=t.calls.find(c=>c.options.method==='POST');assert.deepEqual(JSON.parse(save.options.body),{fighter_ids:[1,3,7],revision:4});assert.equal(save.options.headers['X-WP-Nonce'],'nonce-1');
    assert.equal(t.status(),'List saved');assert.equal(t.win.localStorage.getItem('mmafc-list:male:reader-key'),null);assert.equal(t.q('[data-mmafc-reset]').hidden,true);
    assert.equal(t.q('[data-mmafc-share]').hidden,false,'a saved list offers the profile it shows on');
    assert.equal(t.q('[data-mmafc-share-link]').getAttribute('href'),'https://site.test/fan/nikola/');
    t.click(7,'up');t.q('[data-mmafc-save]').click();await flush();
    assert.equal(JSON.parse(t.calls.filter(c=>c.options.method==='POST')[1].options.body).revision,5,'the next save starts from the new revision');
  }finally{t.dom.window.close();}
});

test('a save from a stale copy explains itself, and Reset loads what is stored',async()=>{
  let stored=list([3,1,7],4);
  const t=setup(routes(()=>stored,(url,options)=>url.endsWith('/lists/male')&&options.method==='POST'?reply(409,{code:'mmafc_conflict',message:'This list was changed in another tab or on another device. Reload to see the latest version.',data:{status:409}}):null));
  try{
    await flush();
    t.click(1,'up');t.q('[data-mmafc-save]').click();await flush();
    assert.match(t.status(),/changed in another tab/);assert.deepEqual(t.picks(),[1,3,7],'the reader’s order stays on screen');
    stored=list([9,8],6);t.q('[data-mmafc-reset]').click();await flush();
    assert.deepEqual(t.picks(),[9,8]);assert.equal(t.status(),'');assert.equal(t.win.localStorage.getItem('mmafc-list:male:reader-key'),null);
  }finally{t.dom.window.close();}
});

test('an unsaved order is restored after a reload, unless the stored list has moved on',async()=>{
  const draft=revision=>win=>win.localStorage.setItem('mmafc-list:male:reader-key',JSON.stringify({revision,picks:[{id:7,name:'Fighter 7',url:'',image:'',division:'',record:'',official:7,eligible:true,note:''},{id:3,name:'Fighter 3',url:'',image:'',division:'',record:'',official:3,eligible:true,note:''}]}));
  const same=setup(routes(list([3,1,7],4)),draft(4));
  const moved=setup(routes(list([3,1,7],5)),draft(4));
  const broken=setup(routes(list([3,1,7],4)),win=>win.localStorage.setItem('mmafc-list:male:reader-key','{"revision":4,"picks":[{"id":"<img>"}]}'));
  try{
    await flush();
    assert.deepEqual(same.picks(),[7,3]);assert.equal(same.status(),'Restored your unsaved changes');assert.equal(same.q('[data-mmafc-reset]').hidden,false);
    assert.deepEqual(moved.picks(),[3,1,7]);assert.equal(moved.win.localStorage.getItem('mmafc-list:male:reader-key'),null);
    assert.deepEqual(broken.picks(),[3,1,7],'a draft that is not a list of fighters is discarded');
  }finally{same.dom.window.close();moved.dom.window.close();broken.dom.window.close();}
});

test('switching lists loads that list and its field, and an unsaved draft waits for the reader to come back',async()=>{
  const lists={male:list([3,1,7],4),female:list([21,22],2,{board:'female'}),lightweight:list([5],1,{board:'lightweight'})};
  const t=setup(routes(board=>lists[board],(url,options)=>url.endsWith('/lists/lightweight')&&options.method==='POST'?reply(200,list([5,6],2,{board:'lightweight'})):null));
  try{
    await flush();
    t.click(1,'up');
    t.q('[data-mmafc-board="female"]').click();await flush();
    assert.deepEqual(t.picks(),[21,22]);assert.equal(t.status(),'');
    assert.equal(t.q('[data-mmafc-list-title]').textContent,'Women’s Top 100');assert.equal(t.win.location.search,'?list=female');
    assert.equal(t.q('[data-mmafc-board="female"]').getAttribute('aria-pressed'),'true');assert.equal(t.q('[data-mmafc-board="male"]').getAttribute('aria-pressed'),'false');
    assert.match(t.calls.filter(c=>c.url.includes('/rankings?')).pop().url,/board=female&per_page=50/);
    const select=t.q('[data-mmafc-board-select]');select.value='lightweight';select.dispatchEvent(new t.win.Event('change',{bubbles:true}));await flush();
    assert.deepEqual(t.picks(),[5]);assert.equal(t.q('[data-mmafc-picks] .mmafc-row__points'),null,'a private list earns no points');
    assert.equal(t.q('[data-mmafc-total]').textContent,'1 of 100 picked');
    assert.match(t.q('[data-mmafc-editor-note]').textContent,/^Division lists are private/);
    t.click(6,'add');t.q('[data-mmafc-save]').click();await flush();
    assert.equal(t.status(),'List saved');assert.equal(t.q('[data-mmafc-share]').hidden,true,'a private list has no public page to share');
    t.q('[data-mmafc-board="male"]').click();await flush();
    assert.deepEqual(t.picks(),[1,3,7]);assert.equal(t.status(),'Restored your unsaved changes');assert.equal(t.win.location.search,'');
  }finally{t.dom.window.close();}
});

test('the address picks the list to open, and an unknown list falls back to the men’s',async()=>{
  const lists={male:list([1]),female:list([21],1,{board:'female'})};
  const women=setup(routes(board=>lists[board]),null,{url:'https://site.test/account/my-rankings/?list=female'});
  const unknown=setup(routes(board=>lists[board]),null,{url:'https://site.test/account/my-rankings/?list=overall'});
  try{
    await flush();
    assert.deepEqual(women.picks(),[21]);assert.ok(women.calls.some(c=>c.url.endsWith('/lists/female')));
    assert.deepEqual(unknown.picks(),[1]);assert.ok(!unknown.calls.some(c=>c.url.endsWith('/lists/overall')));
  }finally{women.dom.window.close();unknown.dom.window.close();}
});

test('the official order fills an empty list, or the rest of a started one, skipping who cannot go on it',async()=>{
  const official=reply(200,{items:Array.from({length:100},(_,i)=>ranked(i+1)),page:1,total_pages:1});
  const fillRoute=(url)=>url.includes('per_page=100')?official:null;
  const empty=setup(routes(list([],0,{field:{board:'male',exclude:[4]}}),fillRoute));
  const started=setup(routes(list([50,2]),fillRoute));
  try{
    await flush();
    assert.match(empty.q('[data-mmafc-fill]').textContent,/Start from the official order/);
    empty.q('[data-mmafc-fill-to="10"]').click();await flush();
    assert.deepEqual(empty.picks(),[1,2,3,5,6,7,8,9,10,11]);assert.equal(empty.status(),'Unsaved changes');
    assert.equal(empty.q('[data-mmafc-fill-to="10"]').disabled,true);assert.equal(empty.q('[data-mmafc-fill-to="30"]').disabled,false);
    started.q('[data-mmafc-fill-to="10"]').click();await flush();
    assert.deepEqual(started.picks(),[50,2,1,3,4,5,6,7,8,9]);await wait(60);assert.match(started.live(),/^Added 8 fighters in official order, places 3 to 10\./);
  }finally{empty.dom.window.close();started.dom.window.close();}
});

test('a list left alone for a year says so, and confirming it brings it back without touching unsaved work',async()=>{
  let stored=list([3,1],4,{stale:true,counts:false,reason:'stale'});
  const t=setup(routes(()=>stored,(url,options)=>{if(url.endsWith('/lists/male/confirm')&&options.method==='POST'){stored=list([3,1],4,{expires_at:'2027-12-06T10:00:00+00:00'});return reply(200,stored);}return null;}));
  const soon=setup(routes(list([3,1],4,{expiring:true,expires_at:'2026-12-20T10:00:00+00:00'})));
  try{
    await flush();
    const box=t.q('[data-mmafc-stale]');assert.equal(box.hidden,false);assert.match(t.q('[data-mmafc-stale-text]').textContent,/no longer counts in the fan ranking/);
    assert.equal(t.q('[data-mmafc-editor-note]').hidden,true,'the stale box explains it; no second note');
    t.click(1,'up');t.q('[data-mmafc-confirm]').click();await flush();
    assert.ok(t.calls.some(c=>c.url.endsWith('/lists/male/confirm')));assert.equal(box.hidden,true);
    assert.deepEqual(t.picks(),[1,3]);assert.equal(t.q('[data-mmafc-reset]').hidden,false);
    assert.equal(soon.q('[data-mmafc-stale]').hidden,false);assert.match(soon.q('[data-mmafc-stale-text]').textContent,/stops counting in the fan ranking on .*2026/);
  }finally{t.dom.window.close();soon.dom.window.close();}
});

test('fighters the list cannot take are left out of the field, and a pick that no longer scores says why',async()=>{
  const t=setup(routes(list([listed(2,{eligible:false,official_rank:null,note:'Signed with the UFC'}),1],3,{field:{board:'male',exclude:[5,6]}})));
  try{
    await flush();
    assert.ok(!t.fieldIds().includes(5)&&!t.fieldIds().includes(6));
    const row=t.q('[data-mmafc-picks] [data-id="2"]');assert.equal(row.querySelector('.mmafc-row__note').textContent,'Signed with the UFC');assert.equal(row.querySelector('.mmafc-row__points'),null);assert.ok(row.classList.contains('mmafc-row--muted'));
    assert.equal(t.q('[data-mmafc-total]').textContent,'2 of 100 · adds 2.42 points to the fan ranking','only places that score are counted');
  }finally{t.dom.window.close();}
});

test('a reader without a profile is sent to set one up after saving, since there is no page to share yet',async()=>{
  const t=setup((url,options,calls)=>{
    if(url.includes('admin-ajax'))return reply(200,{success:true,data:{loggedIn:true,nonce:'nonce-1',handle:null,key:'reader-key'}});
    if(url.endsWith('/lists/male')&&options.method==='POST')return reply(200,list([1],1));
    return routes(list([],0))(url,options,calls);
  });
  try{
    await flush();
    t.click(1,'add');t.q('[data-mmafc-save]').click();await flush();
    assert.equal(t.q('[data-mmafc-share]').hidden,false);
    const link=t.q('[data-mmafc-share-link]');assert.equal(link.getAttribute('href'),'https://site.test/account/profile/');assert.equal(link.textContent,'Set up profile');
  }finally{t.dom.window.close();}
});

test('a list that does not count says why, and a new account is told when its picks start to count',async()=>{
  const email=setup(routes(list([1],1,{counts:false,reason:'email'})));
  const staff=setup(routes(list([1],1,{counts:false,reason:'staff'})));
  const fresh=setup(routes(list([1,2],1,{counts_from:'2030-01-02T10:00:00+00:00'})));
  const settled=setup(routes(list([1,2],1)));
  try{
    await flush();
    const note=t=>t.q('[data-mmafc-editor-note]');
    assert.equal(note(email).hidden,false);assert.match(note(email).textContent,/^Confirm your email address .* no need to save again\.$/);
    assert.match(note(staff).textContent,/^Staff accounts can keep lists/);
    assert.match(note(fresh).textContent,/^Your picks join the fan ranking on .*2030.*You can build and save your lists now\.$/);
    assert.equal(note(settled).hidden,true);
    assert.equal(email.q('[data-mmafc-total]').textContent,'1 of 100 picked');
  }finally{[email,staff,fresh,settled].forEach(t=>t.dom.window.close());}
});

test('the field searches after a pause and loads further pages on request',async()=>{
  const handler=(url)=>url.includes('q=won')?reply(200,{items:[ranked(40)],page:1,total_pages:1}):(url.includes('page=2')?field(2,15,2):field(1,15,2));
  const paged=setup((url,options,calls)=>url.includes('/rankings?')?handler(url):routes(list([1]))(url,options,calls));
  try{
    await flush();
    const more=paged.q('[data-mmafc-field-more]');assert.equal(more.hidden,false);assert.equal(paged.fieldIds().length,14);
    more.click();await flush();assert.equal(paged.fieldIds().length,29);assert.equal(more.hidden,true);
    const search=paged.q('[data-mmafc-field-search]');search.value=' won ';search.dispatchEvent(new paged.win.Event('input',{bubbles:true}));
    await wait(380);await flush();
    assert.deepEqual(paged.fieldIds(),[40]);assert.match(paged.calls[paged.calls.length-1].url,/page=1&q=won$/);
  }finally{paged.dom.window.close();}
});

test('the poster is offered for a saved list, waits for unsaved changes, and hands over the saved eligible picks',async()=>{
  const items=[listed(3),listed(2,{eligible:false,official_rank:null,note:'Retired'}),...Array.from({length:12},(_,i)=>listed(i+10))];
  const t=setup(routes(list(items)));
  const none=setup(routes(list([],0)));
  try{
    await flush();
    const box=t.q('[data-mmafc-poster]');assert.equal(box.hidden,false);assert.equal(none.q('[data-mmafc-poster]').hidden,true,'nothing saved, nothing to picture');
    const size=v=>t.q('[data-mmafc-poster-size][value="'+v+'"]');
    assert.equal(size('10').disabled,false);assert.equal(size('30').disabled,true,'13 eligible picks: Top 30 would only repeat the whole list');assert.equal(size('all').disabled,false);
    let given=null;
    t.win.mmafPoster.render=async opts=>{given=opts;return{canvas:{toDataURL:()=>'data:image/png;base64,AAAA',width:1080,height:1350},title:'Men’s Top 10',handle:'nikola',board:'male',count:10,created:opts.now};};
    t.click(3,'down');const make=t.q('[data-mmafc-poster-make]');
    assert.equal(make.disabled,true);assert.match(t.q('[data-mmafc-poster-status]').textContent,/^Save your changes first/);
    t.click(3,'up');assert.equal(make.disabled,false);
    make.click();await flush();
    assert.equal(given.board,'male');assert.equal(given.size,'10');assert.equal(given.handle,'nikola');assert.equal(given.site,'site.test');assert.equal(given.logoUrl,'https://site.test/logo.png');
    assert.deepEqual([...given.items].map(f=>f.id),[3,10,11,12,13,14,15,16,17,18,19,20,21],'only eligible picks, in saved order');
    assert.equal(t.q('[data-mmafc-poster-preview] img').getAttribute('src'),'data:image/png;base64,AAAA');
    assert.equal(t.q('[data-mmafc-poster-png]').hidden,false);assert.equal(t.q('[data-mmafc-poster-jpg]').hidden,false);
    assert.equal(t.q('[data-mmafc-poster-status]').textContent,'Your image is ready.');
  }finally{t.dom.window.close();none.dom.window.close();}
});
