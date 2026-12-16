const {test}=require('node:test');
const assert=require('node:assert/strict');
const {readFileSync}=require('node:fs');
const path=require('node:path');
const {JSDOM}=require('jsdom');
const script=readFileSync(path.join(__dirname,'../../wp-content/plugins/mma-future-data-engine/assets/notifications.js'),'utf8');
const flush=async()=>{await new Promise(resolve=>setTimeout(resolve,100));await new Promise(setImmediate);};

function setup(html,handler){
  const dom=new JSDOM(html,{url:'https://site.test/fighters/example/',runScripts:'outside-only'});const win=dom.window;const calls=[];
  win.mmafNotifications={ajaxUrl:'https://site.test/wp-admin/admin-ajax.php',restUrl:'https://site.test/wp-json/mma-future/v1/notifications/',loginUrl:'https://site.test/login/',accountUrl:'https://site.test/account/',featureEnabled:true};
  win.fetch=async(url,options={})=>{calls.push({url:String(url),options});return handler(String(url),options);};win.eval(script);return{dom,win,doc:win.document,calls};
}
const json=data=>({ok:true,json:async()=>data});

test('loads grouped follow state and keeps duplicate fighter buttons synchronized',async()=>{
  const t=setup('<button data-mmaf-follow="17"><span data-mmaf-follow-label>Follow fighter</span></button><button data-mmaf-follow="17"><span data-mmaf-follow-label>Follow fighter</span></button>',(url,options)=>{
    if(url.includes('admin-ajax'))return json({success:true,data:{loggedIn:true,nonce:'nonce'}});
    if(url.includes('/state'))return json({following:{17:true}});
    if(options.method==='DELETE')return json({fighter_id:17,following:false});
    throw Error('Unexpected request '+url);
  });
  try{await flush();const buttons=[...t.doc.querySelectorAll('[data-mmaf-follow]')];assert.ok(buttons.every(b=>b.getAttribute('aria-pressed')==='true'));buttons[0].click();await flush();assert.ok(buttons.every(b=>b.getAttribute('aria-pressed')==='false'));assert.equal(t.calls.filter(c=>c.url.includes('/state')).length,1);assert.equal(t.calls.filter(c=>c.options.method==='DELETE').length,1);const session=t.calls.find(c=>c.url.includes('admin-ajax'));assert.equal(session.url,'https://site.test/wp-admin/admin-ajax.php?action=mmaf_notification_session');assert.ok(!session.options.method||session.options.method==='GET','the session is read with a GET, so the write guard never holds it up');assert.equal(session.options.body,undefined);}finally{t.dom.window.close();}
});

test('reminder activation is idempotent in the UI',async()=>{
  const t=setup('<button data-mmaf-reminder="44">Remind me</button>',(url)=>{
    if(url.includes('admin-ajax'))return json({success:true,data:{loggedIn:true,nonce:'nonce'}});
    if(url.endsWith('/reminders'))return json({bout_id:44,active:true});
    if(url.includes('/state'))return json({following:{}});
    throw Error('Unexpected request '+url);
  });
  try{await flush();t.doc.querySelector('[data-mmaf-reminder]').click();await flush();assert.equal(t.doc.querySelector('[data-mmaf-reminder]').textContent,'Reminder set');}finally{t.dom.window.close();}
});

test('new AJAX-rendered fighter buttons receive state without embedding a cached user value',async()=>{
  let states=0;const t=setup('<div id="results"></div>',(url)=>{if(url.includes('admin-ajax'))return json({success:true,data:{loggedIn:true,nonce:'nonce'}});if(url.includes('/state')){states++;return json({following:{99:true}});}throw Error('Unexpected request '+url);});
  try{await flush();t.doc.querySelector('#results').innerHTML='<button data-mmaf-follow="99"><span data-mmaf-follow-label>Follow fighter</span></button>';await flush();assert.equal(t.doc.querySelector('[data-mmaf-follow]').getAttribute('aria-pressed'),'true');assert.equal(states,1);}finally{t.dom.window.close();}
});

test('unfollowing restores the button variant label',async()=>{
  const t=setup('<button data-mmaf-follow="5" data-mmaf-label-off="Follow"><span data-mmaf-follow-label>Follow</span></button><button data-mmaf-follow="5"><span data-mmaf-follow-label>Follow fighter</span></button>',(url,options)=>{
    if(url.includes('admin-ajax'))return json({success:true,data:{loggedIn:true,nonce:'nonce'}});
    if(url.includes('/state'))return json({following:{5:true}});
    if(options.method==='DELETE')return json({fighter_id:5,following:false});
    throw Error('Unexpected request '+url);
  });
  try{await flush();const [list,hero]=[...t.doc.querySelectorAll('[data-mmaf-follow]')];assert.equal(list.textContent,'Following');list.click();await flush();assert.equal(list.textContent,'Follow');assert.equal(hero.textContent,'Follow fighter');assert.ok(!list.classList.contains('is-following'));}finally{t.dom.window.close();}
});

test('a signed-in reader sees active reminders as "Reminder set" and can turn one off',async()=>{
  const html='<ol><li><button class="mmaf-calendar__reminder" data-mmaf-reminder="44" aria-pressed="false"><span data-mmaf-reminder-label>Remind me</span></button></li><li><button class="mmaf-calendar__reminder" data-mmaf-reminder="45" aria-pressed="false"><span data-mmaf-reminder-label>Remind me</span></button></li></ol><div id="more"></div>';
  const t=setup(html,(url,options)=>{
    if(url.includes('admin-ajax'))return json({success:true,data:{loggedIn:true,nonce:'nonce'}});
    if(url.endsWith('/reminders')&&!options.method)return json([{bout_id:'44',status:'active'}]);
    if(url.endsWith('/reminders/44')&&options.method==='DELETE')return json({bout_id:44,active:false});
    throw Error('Unexpected request '+url);
  });
  try{
    await flush();
    const [set,unset]=[...t.doc.querySelectorAll('[data-mmaf-reminder]')];
    assert.equal(set.textContent,'Reminder set');assert.equal(set.getAttribute('aria-pressed'),'true');assert.ok(set.classList.contains('is-set'));
    assert.equal(unset.textContent,'Remind me');assert.equal(unset.getAttribute('aria-pressed'),'false');
    // Cards the calendar adds later (Show more) get the same state without asking again.
    t.doc.querySelector('#more').innerHTML='<button data-mmaf-reminder="44" aria-pressed="false"><span data-mmaf-reminder-label>Remind me</span></button>';
    await flush();
    assert.equal(t.doc.querySelector('#more [data-mmaf-reminder]').textContent,'Reminder set');
    assert.equal(t.calls.filter(c=>c.url.endsWith('/reminders')).length,1);
    set.click();await flush();
    assert.equal(set.textContent,'Remind me');assert.equal(set.getAttribute('aria-pressed'),'false');
    assert.equal(t.doc.querySelector('#more [data-mmaf-reminder]').textContent,'Remind me','every button for the bout follows the change');
    assert.equal(t.calls.filter(c=>c.options.method==='DELETE').length,1);
  }finally{t.dom.window.close();}
});

test('signed-out readers do not ask for reminders',async()=>{
  const t=setup('<button data-mmaf-reminder="44" aria-pressed="false"><span data-mmaf-reminder-label>Remind me</span></button>',(url)=>{
    if(url.includes('admin-ajax'))return json({success:true,data:{loggedIn:false}});
    throw Error('Unexpected request '+url);
  });
  try{await flush();assert.equal(t.calls.length,1);assert.equal(t.doc.querySelector('[data-mmaf-reminder]').textContent,'Remind me');}finally{t.dom.window.close();}
});

test('a fighter off the ranking shows his button only to followers, and an unfollow there cannot be undone',async()=>{
  const t=setup('<button data-mmaf-follow="8" data-mmaf-follow-existing="reveal" hidden><span data-mmaf-follow-label>Follow</span></button><button data-mmaf-follow="9" data-mmaf-follow-existing="reveal" hidden><span data-mmaf-follow-label>Follow</span></button>',(url,options)=>{
    if(url.includes('admin-ajax'))return json({success:true,data:{loggedIn:true,nonce:'nonce'}});
    if(url.includes('/state'))return json({following:{8:true}});
    if(options.method==='DELETE')return json({fighter_id:8,following:false});
    throw Error('Unexpected request '+url);
  });
  try{await flush();const [followed,other]=[...t.doc.querySelectorAll('[data-mmaf-follow]')];assert.equal(followed.hidden,false);assert.equal(followed.textContent,'Following');assert.equal(other.hidden,true);
    followed.click();await flush();assert.equal(followed.textContent,'Unfollowed');assert.ok(followed.disabled);assert.equal(followed.hidden,false);
    t.doc.dispatchEvent(new t.win.Event('mmaf:content-updated'));await flush();assert.equal(followed.textContent,'Unfollowed');}finally{t.dom.window.close();}
});
