const {test}=require('node:test');
const assert=require('node:assert/strict');
const {readFileSync}=require('node:fs');
const path=require('node:path');
const {JSDOM,VirtualConsole}=require('jsdom');
const script=readFileSync(path.join(__dirname,'../../wp-content/plugins/mma-future-data-engine/assets/community-poster.js'),'utf8');

function load(){
  const dom=new JSDOM('<!doctype html><body></body>',{url:'https://site.test/account/my-rankings/',runScripts:'outside-only',virtualConsole:new VirtualConsole()});
  dom.window.eval(script);
  return{dom,poster:dom.window.mmafPoster};
}
const fighters=n=>Array.from({length:n},(_,i)=>({id:i+1,name:'Fighter '+(i+1),image:'https://site.test/f'+(i+1)+'.jpg',division:'Lightweight',record:'10-1',eligible:true}));
const plain=value=>JSON.parse(JSON.stringify(value));

// A 2D context that records what is written and drawn. Text is as wide as its characters at the current size.
function recorder(){
  const calls={text:[],images:[]};let size=16;
  const gradient={addColorStop(){}};
  const ctx=new Proxy({},{
    get(target,key){
      if(key==='calls')return calls;
      if(key==='measureText')return value=>({width:String(value).length*size*0.55});
      if(key==='fillText')return (value,x,y)=>calls.text.push({value:String(value),x,y,font:target.font});
      if(key==='drawImage')return (img,...args)=>calls.images.push({img,args});
      if(key==='createLinearGradient'||key==='createRadialGradient')return ()=>gradient;
      if(key in target)return target[key];
      return ()=>{};
    },
    set(target,key,value){target[key]=value;if(key==='font'){const m=/(\d+)px/.exec(value);if(m)size=Number(m[1]);}return true;}
  });
  return ctx;
}

test('the poster takes eligible picks only, cut to the chosen size and numbered again',()=>{
  const {dom,poster}=load();
  try{
    const items=fighters(40);items[1].eligible=false;items[5].eligible=false;
    const ten=plain(poster.select(items,'10'));
    assert.equal(ten.length,10);assert.deepEqual(ten.map(f=>f.name).slice(0,3),['Fighter 1','Fighter 3','Fighter 4']);assert.deepEqual(ten.map(f=>f.place),[1,2,3,4,5,6,7,8,9,10]);
    assert.equal(poster.select(items,'all').length,38);assert.equal(poster.select(items,'50').length,38,'a size longer than the list shows the whole list');
    assert.equal(poster.select(fighters(4),'30').length,4);
  }finally{dom.window.close();}
});

test('up to ten fighters is a 4:5 card in one column; more is a 9:16 story in two columns',()=>{
  const {dom,poster}=load();
  try{
    const ten=poster.layout(10),thirty=poster.layout(30),fifty=poster.layout(50),hundred=poster.layout(100);
    assert.deepEqual([ten.width,ten.height,ten.columns],[1080,1350,1]);assert.ok(ten.portraits&&ten.meta);
    assert.deepEqual([thirty.width,thirty.height,thirty.columns,thirty.per],[1080,1920,2,15]);assert.ok(thirty.portraits,'thirty still has room for faces');
    assert.equal(fifty.per,25);assert.ok(!fifty.portraits&&fifty.meta);
    assert.equal(hundred.per,50);assert.ok(!hundred.portraits&&!hundred.meta);
    [ten,thirty,fifty,hundred].forEach(spec=>assert.ok(spec.top+spec.per*spec.rowH<=spec.footer,'the rows end above the footer'));
    assert.ok(poster.layout(3).rowH<=100,'a short list keeps rows a sensible height');
  }finally{dom.window.close();}
});

test('the words: a title per list, who made it, that it is not official, and when',()=>{
  const {dom,poster}=load();
  try{
    const when=new Date(2026,11,6,14,5);
    assert.equal(poster.title('male','Men',30),'Men’s Top 30');assert.equal(poster.title('female','Women',10),'Women’s Top 10');assert.equal(poster.title('women_flyweight','Women’s Flyweight',8),'Women’s Flyweight Top 8');
    assert.equal(poster.stamp(when,'mmafuture.com'),'Created 6 Dec 2026, 14:05 · mmafuture.com');
    const said=plain(poster.words({board:'male',handle:'nikola',site:'mmafuture.com',now:when},10));
    assert.deepEqual(said,{title:'Men’s Top 10',tag:'FAN RANKING  ·  NOT OFFICIAL',by:'by @nikola',credit:'Personal fan ranking by @nikola',note:'Not the official MMA Future ranking',stamp:'Created 6 Dec 2026, 14:05 · mmafuture.com'});
    assert.equal(poster.words({board:'male',handle:'',name:'Nikola P.',now:when},10).credit,'Personal fan ranking by Nikola P.','an account without a profile signs with its name');
    assert.equal(poster.fileName('nikola_mma','women_flyweight',10,when,'jpg'),'mma-future-nikola-mma-women-flyweight-top-10-20261206-1405.jpg');
    assert.equal(poster.fileName('','male',100,when,'png'),'mma-future-fan-male-top-100-20261206-1405.png');
  }finally{dom.window.close();}
});

test('a private list the reader named is titled by that name, with its length beside the byline',()=>{
  const {dom,poster}=load();
  try{
    const when=new Date(2026,11,6,14,5);
    const said=plain(poster.words({board:'lightweight-2',label:'Lightweight',listName:' Prospects to watch ',handle:'nikola',site:'mmafuture.com',now:when},12));
    assert.deepEqual(said,{title:'Prospects to watch',tag:'FAN RANKING  ·  NOT OFFICIAL',by:'Top 12 · by @nikola',credit:'Personal fan ranking by @nikola',note:'Not the official MMA Future ranking',stamp:'Created 6 Dec 2026, 14:05 · mmafuture.com'});
    assert.equal(poster.words({board:'lightweight',label:'Lightweight',listName:'',handle:'nikola',now:when},8).title,'Lightweight Top 8','an unnamed division list keeps its division title');
    assert.equal(poster.words({board:'male',label:'Men',handle:'nikola',now:when},30).title,'Men’s Top 30','the official Top 30');
    assert.equal(poster.words({board:'male',label:'Men',handle:'nikola',now:when},64).title,'Men’s Top 64','and the extended list below it can be pictured too');
    // A long name steps down in size until it fits; only then is it cut.
    const long='A long name for private list';
    const ctx=recorder(),spec=poster.layout(12);
    poster.draw(ctx,spec,poster.words({board:'lightweight-2',listName:long,handle:'nikola',now:when},12),plain(poster.select(fighters(12),'all')),{logo:{width:636,height:443}});
    const drawn=ctx.calls.text.find(t=>t.value.startsWith('A long name'));
    assert.equal(drawn.value,long,'the whole name is drawn');assert.ok(Number(/(\d+)px/.exec(drawn.font)[1])<66,'in smaller type than a short title');
    const short=recorder();poster.draw(short,spec,poster.words({board:'male',handle:'nikola',now:when},12),plain(poster.select(fighters(12),'all')),{logo:{width:636,height:443}});
    assert.match(short.calls.text.find(t=>t.value==='Men’s Top 12').font,/66px/);
  }finally{dom.window.close();}
});

test('every size carries the logo, the personal-ranking note and the date, and long names are cut to fit',()=>{
  const {dom,poster}=load();
  try{
    const logo={width:636,height:443};
    for(const n of [10,30,50,100]){
      const items=plain(poster.select(fighters(n),'all'));items[0].name='Alexandre Pantoja Alexandre Pantoja Alexandre Pantoja Alexandre Pantoja';
      const spec=poster.layout(n),said=poster.words({board:'male',handle:'nikola',site:'mmafuture.com',now:new Date(2026,11,6,14,5)},n);
      const ctx=recorder(),images={1:{width:400,height:500}};
      poster.draw(ctx,spec,said,items,{logo,images});
      const texts=ctx.calls.text.map(t=>t.value);
      for(const line of ['Personal fan ranking by @nikola','Not the official MMA Future ranking','Created 6 Dec 2026, 14:05 · mmafuture.com','FAN RANKING  ·  NOT OFFICIAL','Men’s Top '+n])assert.ok(texts.includes(line),n+': '+line);
      const logos=ctx.calls.images.filter(i=>i.img===logo);assert.equal(logos.length,3,n+': header, watermark and footer logo');
      assert.equal(ctx.calls.images.some(i=>i.img===images[1]),spec.portraits,n+': portraits only where there is room');
      assert.ok(texts.includes(String(n)),n+': the last place is numbered');
      const long=texts.find(t=>t.startsWith('Alexandre'));assert.ok(long.endsWith('…'),n+': a long name is shortened');
      const footerTexts=ctx.calls.text.filter(t=>t.y>spec.footer);assert.ok(footerTexts.length>=3,n+': the note sits in the footer');
    }
  }finally{dom.window.close();}
});

test('without the logo image the poster still names MMA Future',()=>{
  const {dom,poster}=load();
  try{
    const ctx=recorder();
    poster.draw(ctx,poster.layout(3),poster.words({board:'female',handle:'ana',now:new Date(2026,0,2,9,3)},3),plain(poster.select(fighters(3),'all')),{});
    const texts=ctx.calls.text.map(t=>t.value);
    assert.ok(texts.filter(t=>t==='MMA FUTURE').length>=2);assert.ok(texts.includes('Created 2 Jan 2026, 09:03'));
  }finally{dom.window.close();}
});
