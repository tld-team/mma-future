const {test}=require('node:test');
const assert=require('node:assert/strict');
const {readFileSync}=require('node:fs');
const path=require('node:path');
const {JSDOM}=require('jsdom');
const script=readFileSync(path.join(__dirname,'../../wp-content/plugins/mma-future-data-engine/assets/push.js'),'utf8');
const flush=async(ms=60)=>{await new Promise(resolve=>setTimeout(resolve,ms));await new Promise(setImmediate);};
const KEY='BP4z9KsN6nGRTbVYI_c7VJSPQTBtkgcy27mlmlMoZIIgDll6e3vCYLocInmYWAmS6TlzAC8wEqKK6PBru3jl7A8';
const ACCOUNT='<section data-mmaf-push data-state="loading"><div data-push-when="off" hidden><button data-mmaf-push-enable>Turn on for this device</button></div><div data-push-when="on" hidden><span data-mmaf-push-devices></span><input type="checkbox" data-mmaf-push-pref="fights" disabled><input type="checkbox" data-mmaf-push-pref="reminders" disabled><button data-mmaf-push-test>Send a test</button><button data-mmaf-push-disable>Turn off</button></div><div data-push-when="ios-install" hidden>steps</div><p data-push-when="denied" hidden>blocked</p><p data-push-when="unsupported" hidden>no</p><p data-mmaf-push-message></p></section>';
const json=data=>({ok:true,status:200,json:async()=>data,text:async()=>JSON.stringify(data)});

function keyBytes(text){const b=Buffer.from(text.replace(/-/g,'+').replace(/_/g,'/'),'base64');return new Uint8Array(b);}

/**
 * A browser with push: a service worker container, a push manager and a Notification permission, all recorded.
 * options.push=false leaves PushManager out (iPhone Safari outside the Home Screen).
 */
function setup(html,{permission='default',answer='granted',push=true,ua='Mozilla/5.0 (Linux; Android 14) Chrome/131.0 Mobile Safari/537.36',subscribed=false,handler}={}){
  const dom=new JSDOM('<body>'+html+'</body>',{url:'https://site.test/account/',runScripts:'outside-only'});const win=dom.window;const calls=[];const log=[];
  Object.defineProperty(win.navigator,'userAgent',{value:ua,configurable:true});
  let subscription=subscribed?makeSub():null;
  function makeSub(){return{endpoint:'https://fcm.googleapis.com/fcm/send/device-1',options:{applicationServerKey:keyBytes(KEY).buffer},toJSON(){return{endpoint:this.endpoint,keys:{p256dh:'P256',auth:'AUTH'}};},unsubscribe:async()=>{log.push('unsubscribe');subscription=null;return true;}};}
  const pushManager={getSubscription:async()=>subscription,subscribe:async(opts)=>{log.push(['subscribe',opts.userVisibleOnly,opts.applicationServerKey.length]);subscription=makeSub();return subscription;}};
  const reg={pushManager};
  if(push){
    win.PushManager=function(){};
    Object.defineProperty(win.navigator,'serviceWorker',{value:{register:async(url,opts)=>{log.push(['register',url,opts.scope]);return reg;},ready:Promise.resolve(reg),getRegistration:async()=>(subscription||log.length?reg:undefined)},configurable:true});
    win.Notification={permission,requestPermission:async()=>{log.push('permission');win.Notification.permission=answer;return answer;}};
  }
  win.mmafPush={ajaxUrl:'https://site.test/wp-admin/admin-ajax.php',restUrl:'https://site.test/wp-json/mma-future/v1/notifications/push',swUrl:'https://site.test/?mmaf_push_sw=1',scope:'/',publicKey:KEY,accountUrl:'https://site.test/account/',cookie:'mmaf_push_device',cookiePath:'/'};
  win.fetch=async(url,options={})=>{calls.push({url:String(url),options});return(handler||defaultHandler)(String(url),options);};
  win.eval(script);
  return{dom,win,doc:win.document,calls,log};
}
function defaultHandler(url,options){
  if(url.includes('admin-ajax'))return json({success:true,data:{loggedIn:true,nonce:'n1',userId:7}});
  if(url.endsWith('/subscriptions')&&options.method==='POST')return json({device:'a'.repeat(64),preferences:{fights:true,reminders:true}});
  if(url.endsWith('/subscriptions')&&options.method==='DELETE')return json({ok:true});
  if(url.endsWith('/preferences'))return json({preferences:{fights:false,reminders:true}});
  if(url.endsWith('/test'))return json({message:'Sent. It should appear on this device in a few seconds.'});
  if(url.endsWith('/notifications/push'))return json({preferences:{fights:true,reminders:false},devices:[{device:'a'},{device:'b'}]});
  throw Error('Unexpected request '+url);
}
const shown=doc=>[...doc.querySelectorAll('[data-push-when]')].filter(p=>!p.hidden).map(p=>p.getAttribute('data-push-when'));

test('nothing is asked or sent on page load while the reader has not decided',async()=>{
  const t=setup('<button data-mmaf-follow="5">Follow</button>');
  try{await flush();assert.deepEqual(t.log,[],'no permission prompt and no service worker before a click');assert.equal(t.calls.length,0,'no request on load');}finally{t.dom.window.close();}
});

test('turning push on asks the browser, subscribes with the site key and registers the device',async()=>{
  const t=setup(ACCOUNT);
  try{
    await flush();assert.deepEqual(shown(t.doc),['off']);
    t.doc.querySelector('[data-mmaf-push-enable]').click();await flush();
    assert.equal(t.log[0],'permission','the browser prompt comes from the click');
    assert.deepEqual(t.log[1],['register','https://site.test/?mmaf_push_sw=1','/']);
    assert.deepEqual(t.log[2],['subscribe',true,65]);
    const save=t.calls.find(c=>c.url.endsWith('/subscriptions'));
    assert.equal(save.options.headers['X-WP-Nonce'],'n1');
    const body=JSON.parse(save.options.body);
    assert.equal(body.endpoint,'https://fcm.googleapis.com/fcm/send/device-1');assert.equal(body.p256dh,'P256');assert.equal(body.auth,'AUTH');assert.equal(body.platform,'android');assert.equal(body.browser,'chrome');
    assert.match(t.doc.cookie,/mmaf_push_device=a{64}/);
    assert.deepEqual(shown(t.doc),['on']);
    assert.equal(t.doc.querySelector('[data-mmaf-push-pref="fights"]').checked,true);assert.equal(t.doc.querySelector('[data-mmaf-push-pref="reminders"]').checked,false);
    assert.equal(t.doc.querySelector('[data-mmaf-push-devices]').textContent,'Push is on for 2 of your devices.');
    assert.equal(t.doc.querySelector('[data-mmaf-push-message]').textContent,'Push is on for this device.');
  }finally{t.dom.window.close();}
});

test('a refused permission says how to undo it and stores nothing',async()=>{
  const t=setup(ACCOUNT,{answer:'denied'});
  try{await flush();t.doc.querySelector('[data-mmaf-push-enable]').click();await flush();assert.match(t.doc.querySelector('[data-mmaf-push-message]').textContent,/blocked for this site/);assert.ok(!t.calls.some(c=>c.url.endsWith('/subscriptions')));assert.deepEqual(shown(t.doc),['denied']);}finally{t.dom.window.close();}
});

test('iPhone Safari outside the Home Screen gets the install steps, not a button that cannot work',async()=>{
  const t=setup(ACCOUNT,{push:false,ua:'Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 Version/18.1 Mobile/15E148 Safari/604.1'});
  try{await flush();assert.deepEqual(shown(t.doc),['ios-install']);}finally{t.dom.window.close();}
});

test('a browser without push says so',async()=>{
  const t=setup(ACCOUNT,{push:false,ua:'Mozilla/5.0 (X11; Linux) Gecko/20100101 Firefox/100.0'});
  try{await flush();assert.deepEqual(shown(t.doc),['unsupported']);}finally{t.dom.window.close();}
});

test('switching a group off saves it and turning off removes this device',async()=>{
  const t=setup(ACCOUNT,{permission:'granted',subscribed:true});
  try{
    t.doc.cookie='mmaf_push_device='+'a'.repeat(64)+'; path=/';
    await flush();assert.deepEqual(shown(t.doc),['on']);
    const box=t.doc.querySelector('[data-mmaf-push-pref="fights"]');box.checked=false;box.dispatchEvent(new t.win.Event('change',{bubbles:true}));await flush();
    assert.deepEqual(JSON.parse(t.calls.find(c=>c.url.endsWith('/preferences')).options.body),{fights:false});
    t.doc.querySelector('[data-mmaf-push-test]').click();await flush();
    assert.equal(t.doc.querySelector('[data-mmaf-push-message]').textContent,'Sent. It should appear on this device in a few seconds.');
    t.doc.querySelector('[data-mmaf-push-disable]').click();await flush();
    assert.ok(t.log.includes('unsubscribe'));
    assert.deepEqual(JSON.parse(t.calls.find(c=>c.options.method==='DELETE').options.body),{endpoint:'https://fcm.googleapis.com/fcm/send/device-1'});
    assert.doesNotMatch(t.doc.cookie,/mmaf_push_device=a/);
    assert.deepEqual(shown(t.doc),['off']);
  }finally{t.dom.window.close();}
});

test('a device that already allowed push is registered again for whoever is signed in',async()=>{
  const t=setup('',{permission:'granted',subscribed:true});
  try{await flush();const save=t.calls.find(c=>c.url.endsWith('/subscriptions'));assert.ok(save,'the subscription is synced on load');assert.equal(JSON.parse(save.options.body).endpoint,'https://fcm.googleapis.com/fcm/send/device-1');}finally{t.dom.window.close();}
});

test('after a follow, one quiet note offers push; "Not now" closes it for a month',async()=>{
  const t=setup('<button data-mmaf-follow="5" aria-pressed="false">Follow</button>');
  try{
    const button=t.doc.querySelector('[data-mmaf-follow]');
    button.click();button.setAttribute('aria-pressed','true');await flush(1300);
    const note=t.doc.querySelector('.mmaf-push-prompt');
    assert.ok(note,'the note appears after the follow is confirmed');
    assert.equal(note.querySelector('.mmaf-push-prompt__yes').textContent,'Turn on');
    assert.deepEqual(t.log,[],'the browser prompt waits for "Turn on"');
    note.querySelector('.mmaf-push-prompt__no').click();
    assert.equal(t.doc.querySelector('.mmaf-push-prompt'),null);
    button.setAttribute('aria-pressed','false');button.click();button.setAttribute('aria-pressed','true');await flush(1300);
    assert.equal(t.doc.querySelector('.mmaf-push-prompt'),null,'no second note within the month');
  }finally{t.dom.window.close();}
});

test('unfollowing never shows the note',async()=>{
  const t=setup('<button data-mmaf-follow="5" aria-pressed="true">Following</button>');
  try{const button=t.doc.querySelector('[data-mmaf-follow]');button.click();button.setAttribute('aria-pressed','false');await flush(1300);assert.equal(t.doc.querySelector('.mmaf-push-prompt'),null);}finally{t.dom.window.close();}
});
