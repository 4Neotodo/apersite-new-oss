'use strict';

// Run the real persistent-player source with deterministic platform doubles.
// This is not a browser/autoplay-policy, network, audio-decoding or visual test.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const test = require('node:test');
const vm = require('node:vm');
const filename = path.resolve(__dirname, '../app/wp-content/themes/apersite-theme/assets/js/music-player.js');
const source = fs.readFileSync(filename, 'utf8');
const flush = () => new Promise((resolve) => setImmediate(resolve));

class Events {
    constructor() { this.listeners = new Map(); }
    addEventListener(type, callback, options = {}) {
        const settings = typeof options === 'boolean' ? {capture: options} : options;
        const entries = this.listeners.get(type) || [];
        entries.push({callback, capture: Boolean(settings.capture), once: Boolean(settings.once)});
        this.listeners.set(type, entries);
    }
    invoke(event, capture) {
        for (const entry of [...(this.listeners.get(event.type) || [])]) {
            if (entry.capture !== capture) continue;
            event.currentTarget = this; entry.callback(event);
            if (entry.once) this.listeners.set(event.type, this.listeners.get(event.type).filter((value) => value !== entry));
        }
    }
    dispatchEvent(event) {
        event.target ||= this;
        this.invoke(event, true); this.invoke(event, false);
        return !event.defaultPrevented;
    }
}
class Element extends Events {
    constructor(tag = 'div') {
        super(); this.tagName = tag.toUpperCase(); this.children = []; this.parentElement = null;
        this.attributes = new Map(); this.dataset = {}; this.textContent = ''; this.title = '';
        this.hidden = false; this.disabled = false; this.inert = false; this.value = ''; this.offsetHeight = 80;
        this.styles = new Map(); this.classes = new Set();
        this.style = {setProperty:(name,value)=>this.styles.set(name,value),removeProperty:(name)=>this.styles.delete(name)};
        this.classList = {add:(name)=>this.classes.add(name),remove:(name)=>this.classes.delete(name),contains:(name)=>this.classes.has(name)};
    }
    setAttribute(name, value) { this.attributes.set(name, String(value)); }
    getAttribute(name) { return this.attributes.get(name) ?? null; }
    removeAttribute(name) { this.attributes.delete(name); }
    detach() {
        if (this.parentElement) this.parentElement.children = this.parentElement.children.filter((node)=>node!==this);
        this.parentElement = null;
    }
    append(...nodes) { for (const node of nodes) { node.detach(); node.parentElement = this; this.children.push(node); } }
    before(node) { const parent=this.parentElement; node.detach(); node.parentElement=parent; parent.children.splice(parent.children.indexOf(this),0,node); }
    after(node) { const parent=this.parentElement; node.detach(); node.parentElement=parent; parent.children.splice(parent.children.indexOf(this)+1,0,node); }
    contains(node) { for(let item=node;item;item=item.parentElement) if(item===this)return true; return false; }
    matches(selector) {
        return selector.split(',').some((part)=>{
            part=part.trim();
            const data=part.match(/^\[([^\]]+)\]$/);
            if(data)return this.attributes.has(data[1]);
            if(part==='input[type="range"]')return this.tagName==='INPUT'&&this.getAttribute('type')==='range';
            return this.tagName===part.toUpperCase();
        });
    }
    closest(selector) { for(let node=this;node;node=node.parentElement)if(node.matches(selector))return node;return null; }
    querySelectorAll(selector) {
        const found=[];
        for(const child of this.children){if(child.matches(selector))found.push(child);found.push(...child.querySelectorAll(selector));}
        return found;
    }
    querySelector(selector) { return this.querySelectorAll(selector)[0]||null; }
    getBoundingClientRect() { return {left:20,top:100,width:300,height:40,right:320,bottom:140}; }
    focus() { this.focused=true; }
}
class Video extends Element {
    constructor() { super('video');this.paused=true;this.ended=false;this.muted=false;this.volume=1; }
}
class Clock {
    constructor(){this.now=0;this.next=1;this.timers=new Map();}
    set(callback,delay=0){const id=this.next++;this.timers.set(id,{callback,due:this.now+delay});return id;}
    clear(id){this.timers.delete(id);}
    async advance(milliseconds){
        const until=this.now+milliseconds;
        for(;;){const next=[...this.timers].filter(([,timer])=>timer.due<=until).sort((a,b)=>a[1].due-b[1].due||a[0]-b[0])[0];
            if(!next)break;this.now=next[1].due;this.timers.delete(next[0]);next[1].callback();await flush();}
        this.now=until;await flush();
    }
}
const playlist = [
    {id:'alpha',title:'Alpha',artist:'One',src:'http://localhost:8080/audio/alpha.mp3'},
    {id:'beta',title:'Beta',artist:'Two',src:'http://localhost:8080/audio/beta.mp3'},
    {id:'gamma',title:'Gamma',artist:'Three',src:'http://localhost:8080/audio/gamma.mp3'},
];

function harness({playResults=[],entry='http://localhost:8080/',endpoint='http://localhost:8080/wp-json/aper/v1/music',saved={},hover=false}={}) {
    const document=new Events(),window=new Events(),clock=new Clock(),requests=[],audios=[];
    document.documentElement=new Element('html');document.documentElement.clientWidth=1425;
    document.body=new Element('body');document.documentElement.append(document.body);
    const main=new Element('main'),player=new Element('aside'),outside=new Element('button'),controls={};
    player.setAttribute('data-music-player','');player.dataset={context:'paper',musicEndpoint:endpoint};
    document.body.append(main,player,outside);
    for(const name of ['play','play-icon','previous','next','shuffle','progress','time','drag-handle','volume-toggle','volume-panel','volume','mute','status']) {
        const element=new Element(['progress','volume'].includes(name)?'input':'button');
        element.setAttribute(`data-music-${name}`,'');if(element.tagName==='INPUT')element.setAttribute('type','range');
        player.append(element);controls[name]=element;
    }
    controls['volume-panel'].hidden=true;
    document.querySelector=(selector)=>selector==='meta[name="aper-site-root"]'?{content:'http://localhost:8080/'}:document.documentElement.querySelector(selector);
    document.querySelectorAll=(selector)=>{
        assert.equal(selector,'main video');return document.documentElement.querySelectorAll('video').filter((video)=>video.closest('main'));
    };
    document.createComment=()=>new Element('#comment');
    const query=new Events();query.matches=false;
    const hoverQuery=new Events();hoverQuery.matches=hover;
    window.matchMedia=(value)=>value==='(hover: hover) and (pointer: fine)'?hoverQuery:query;window.innerHeight=900;
    const location=new URL(entry),storage=new Map([['apersite:music:v1',JSON.stringify(saved)]]);
    class Audio extends Events {
        constructor(){super();this.paused=true;this.ended=false;this.currentTime=0;this.duration=NaN;this.volume=1;this.muted=false;this.playCalls=0;this.loadCalls=0;this.pauseCalls=0;this.src='';this.generation=0;audios.push(this);}
        play(){
            this.playCalls++;const outcome=playResults.shift(),generation=this.generation;
            if(outcome instanceof Error)return Promise.reject(outcome);
            if(outcome?.then)return outcome.then(()=>{
                if(generation!==this.generation)throw new DOMException('Interrupted by pause','AbortError');
                this.paused=false;this.dispatchEvent({type:'playing'});
            });
            this.paused=false;this.dispatchEvent({type:'playing'});return Promise.resolve();
        }
        pause(){this.generation++;this.pauseCalls++;const playing=!this.paused;this.paused=true;if(playing)this.dispatchEvent({type:'pause'});}
        load(){this.loadCalls++;this.currentTime=0;this.duration=NaN;this.ended=false;}
    }
    const fetch=(url,options)=>new Promise((resolve,reject)=>{
        const request={url,options,resolve,reject};requests.push(request);
        options.signal.addEventListener('abort',()=>reject(new DOMException('Aborted','AbortError')),{once:true});
    });
    const math=Object.create(Math);math.random=()=>0.5;
    const context=vm.createContext({window,document,location,Element,HTMLVideoElement:Video,Audio,fetch,URL,AbortController,DOMException,
        sessionStorage:{getItem:key=>storage.get(key)??null,setItem:(key,value)=>storage.set(key,value)},Math:math,
        setTimeout:(callback,delay)=>clock.set(callback,delay),clearTimeout:id=>clock.clear(id),console});
    const execute=()=>vm.runInContext(source,context,{filename});execute();
    const dispatch=(target,type,properties={})=>{
        const event={type,target,isTrusted:false,defaultPrevented:false,stopped:false,
            preventDefault(){this.defaultPrevented=true;},stopPropagation(){this.stopped=true;},...properties};
        const route=[];for(let node=target;node;node=node.parentElement)route.push(node);
        if(target instanceof Element)route.push(document);
        for(const node of [...route].reverse()){node.invoke(event,true);if(event.stopped)return event;}
        for(const node of route){node.invoke(event,false);if(event.stopped)break;}
        return event;
    };
    const respond=async(tracks=playlist,request=requests.at(-1))=>{request.resolve({ok:true,json:async()=>({tracks})});await flush();};
    return {window,document,main,player,outside,controls,audios,requests,clock,dispatch,respond,execute,
        api:window.aperMusicPlayer,start:()=>clock.advance(0),state:()=>window.aperMusicPlayer.getState(),click:name=>dispatch(controls[name],'click',{isTrusted:true})};
}

test('API, mount and page events are available while playlist fetch remains pending',async()=>{
    const h=harness();assert.ok(h.api);assert.equal(h.requests.length,0);assert.equal(h.audios.length,1);
    const viewer=new Element('section');h.main.append(viewer);h.api.mount(viewer,{context:'viewer'});
    await h.start();h.document.dispatchEvent({type:'apersite:pageenter'});h.api.restore();
    assert.equal(h.state().playlistState,'loading');assert.equal(h.player.parentElement,h.document.body);
    assert.equal(h.requests.length,1);assert.equal(h.audios[0].playCalls,0);assert.equal(h.audios[0].preload,'none');
});
test('document startup defaults to a random track and shuffle, retaining only volume preferences',async()=>{
    const h=harness({saved:{id:'alpha',time:65,shuffled:false,wasPlaying:false,volume:.4,muted:true}});
    await h.start();await h.respond();assert.equal(h.state().trackId,'beta');assert.equal(h.state().shuffled,true);
    assert.equal(h.state().playing,true);assert.equal(h.state().time,0);assert.equal(h.audios[0].volume,.4);assert.equal(h.audios[0].muted,true);
    h.click('next');await flush();assert.notEqual(h.state().trackId,'beta');assert.equal(h.audios[0].playCalls,2);
});
test('loading can be manually cancelled before completion without a later surprise start',async()=>{
    const h=harness();await h.start();h.click('play');assert.equal(h.controls.play.getAttribute('aria-label'),'播放音乐');
    await h.respond();assert.equal(h.state().available,true);assert.equal(h.audios[0].playCalls,0);
    h.dispatch(h.outside,'click',{isTrusted:true});await flush();assert.equal(h.audios[0].playCalls,0);
    h.click('play');await flush();assert.equal(h.state().playing,true);
});
test('loading cancellation may be explicitly reversed before the same fetch resolves',async()=>{
    const h=harness();await h.start();h.click('play');h.click('play');await h.respond();
    assert.equal(h.requests.length,1);assert.equal(h.audios[0].playCalls,1);
});
test('NotAllowed rejection waits for an eligible trusted page gesture',async()=>{
    const h=harness({playResults:[new DOMException('Gesture needed','NotAllowedError')]});await h.start();await h.respond();
    assert.equal(h.state().autoplayBlocked,true);assert.equal(h.state().playing,false);
    h.dispatch(h.outside,'click');h.dispatch(h.outside,'keydown',{isTrusted:true,key:'Tab'});
    const input=new Element('input');h.main.append(input);h.dispatch(input,'click',{isTrusted:true});
    h.dispatch(h.outside,'keydown',{isTrusted:true,key:'a',ctrlKey:true});await flush();assert.equal(h.audios[0].playCalls,1);
    h.dispatch(h.outside,'click',{isTrusted:true});await flush();assert.equal(h.audios[0].playCalls,2);assert.equal(h.state().playing,true);assert.equal(h.state().autoplayBlocked,false);
});
test('eligible trusted keyboard gesture can unlock a policy-blocked random selection',async()=>{
    const h=harness({playResults:[new DOMException('Gesture needed','NotAllowedError')]});await h.start();await h.respond();
    h.dispatch(h.outside,'keydown',{isTrusted:true,key:'Enter'});await flush();assert.equal(h.state().playing,true);
});
test('manual pause cancels policy-blocked auto-unlock intent',async()=>{
    const h=harness({playResults:[new DOMException('Gesture needed','NotAllowedError')]});await h.start();await h.respond();h.api.pause();
    h.dispatch(h.outside,'click',{isTrusted:true});h.dispatch(h.outside,'keydown',{isTrusted:true,key:'Enter'});await flush();
    assert.equal(h.audios[0].playCalls,1);assert.equal(h.state().playing,false);assert.equal(h.state().autoplayBlocked,false);
});
test('a cancelled pending play cannot re-arm autoplay when its old rejection arrives',async()=>{
    let rejectPlay;const pending=new Promise((resolve,reject)=>{rejectPlay=reject;});
    const h=harness({playResults:[pending]});await h.start();await h.respond();h.click('play');
    rejectPlay(new DOMException('Late policy rejection','NotAllowedError'));await flush();
    h.dispatch(h.outside,'click',{isTrusted:true});await flush();
    assert.equal(h.audios[0].playCalls,1);assert.equal(h.state().playing,false);assert.equal(h.state().autoplayBlocked,false);
});
test('non-policy playback failure needs explicit player retry, not an unrelated page click',async()=>{
    const h=harness({playResults:[new DOMException('Decode failure','NotSupportedError')]});await h.start();await h.respond();
    assert.equal(h.state().autoplayBlocked,false);h.dispatch(h.outside,'click',{isTrusted:true});await flush();assert.equal(h.audios[0].playCalls,1);
    h.click('play');await flush();assert.equal(h.audios[0].playCalls,2);assert.equal(h.requests.length,1);assert.equal(h.state().playing,true);
});
test('30-second playlist timeout stays local and exposes one player retry',async()=>{
    const h=harness();await h.start();await h.clock.advance(29999);assert.equal(h.requests[0].options.signal.aborted,false);
    await h.clock.advance(1);assert.equal(h.requests[0].options.signal.aborted,true);assert.equal(h.state().playlistState,'error');
    assert.equal(h.controls.play.disabled,false);assert.equal(h.controls.play.getAttribute('aria-label'),'重新载入音乐');
    h.api.restore();h.document.dispatchEvent({type:'apersite:pageenter'});assert.equal(h.requests.length,1);
    h.click('play');assert.equal(h.requests.length,2);await h.respond();assert.equal(h.state().playing,true);assert.equal(h.audios.length,1);
});
test('HTTP failure can be retried without constructing another Audio',async()=>{
    const h=harness();await h.start();h.requests[0].resolve({ok:false});await flush();assert.equal(h.state().playlistState,'error');
    h.click('play');await h.respond();assert.equal(h.audios.length,1);assert.equal(h.state().playlistState,'ready');
});
test('canonical localhost playlist URL follows an actual 127.0.0.1 document origin',async()=>{
    const h=harness({entry:'http://127.0.0.1:8080/'});await h.start();
    assert.equal(h.requests[0].url,'http://127.0.0.1:8080/wp-json/aper/v1/music');assert.equal(h.requests[0].options.credentials,'same-origin');
});
test('an unrelated endpoint is rejected locally while player API remains available',async()=>{
    const h=harness({endpoint:'https://unrelated.invalid/music'});await h.start();assert.equal(h.requests.length,0);
    assert.equal(h.state().playlistState,'error');assert.ok(h.api.mount);assert.equal(h.audios[0].playCalls,0);
});
test('same Audio, selected track and elapsed time survive pageenter, mounts and duplicate script evaluation',async()=>{
    const h=harness();await h.start();await h.respond();const audio=h.audios[0],id=h.state().trackId;
    audio.currentTime=42;const viewer=new Element('section');h.main.append(viewer);
    h.api.mount(viewer,{context:'fullscreen',controlsVisible:false});h.document.dispatchEvent({type:'apersite:pageenter'});h.api.restore();h.execute();await flush();
    assert.equal(h.audios.length,1);assert.equal(h.requests.length,1);assert.equal(h.state().trackId,id);assert.equal(h.state().time,42);
    assert.equal(h.state().playing,true);assert.equal(audio.playCalls,1);assert.equal(audio.loadCalls,1);assert.equal(h.player.parentElement,h.document.body);
});
test('audible video pauses active music and resumes it conditionally at the same position',async()=>{
    const h=harness();await h.start();await h.respond();const audio=h.audios[0];audio.currentTime=28;
    const video=new Video();h.main.append(video);video.paused=false;h.dispatch(video,'play');
    assert.equal(h.state().playing,false);assert.equal(h.state().resumeAfterVideo,true);assert.equal(audio.currentTime,28);
    video.paused=true;h.dispatch(video,'pause');await flush();assert.equal(h.state().playing,true);assert.equal(audio.currentTime,28);assert.equal(audio.loadCalls,1);
});
test('manual pause during a video cancels conditional resume',async()=>{
    const h=harness();await h.start();await h.respond();const video=new Video();h.main.append(video);video.paused=false;h.dispatch(video,'play');
    h.click('play');video.paused=true;h.dispatch(video,'pause');await flush();
    assert.equal(h.state().resumeAfterVideo,false);assert.equal(h.state().playing,false);assert.equal(h.audios[0].playCalls,1);
});
test('video already audible before playlist completion defers startup until video stops',async()=>{
    const h=harness();const video=new Video();h.main.append(video);video.paused=false;await h.start();await h.respond();
    assert.equal(h.audios[0].playCalls,0);assert.equal(h.state().resumeAfterVideo,true);
    video.paused=true;h.dispatch(video,'ended');await flush();assert.equal(h.state().playing,true);
});
test('muted video does not interrupt music, while unmuting and page removal reconcile state',async()=>{
    const h=harness();await h.start();await h.respond();const video=new Video();h.main.append(video);video.paused=false;video.muted=true;h.dispatch(video,'play');
    assert.equal(h.state().playing,true);video.muted=false;h.dispatch(video,'volumechange');assert.equal(h.state().playing,false);
    video.detach();h.document.dispatchEvent({type:'apersite:pageenter'});await flush();assert.equal(h.state().playing,true);assert.equal(h.requests.length,1);
});
test('empty playlist leaves page events and volume controls usable',async()=>{
    const h=harness();await h.start();await h.respond([]);
    assert.equal(h.state().playlistState,'empty');assert.equal(h.state().count,0);assert.equal(h.controls.play.disabled,true);
    assert.equal(h.controls.volume.disabled,false);assert.equal(h.audios[0].playCalls,0);h.document.dispatchEvent({type:'apersite:pageenter'});h.api.restore();
    assert.equal(h.requests.length,1);assert.equal(h.state().context,'paper');
});
test('unusable media URLs are filtered before assigning the Audio source',async()=>{
    const h=harness();await h.start();await h.respond([{id:'bad',title:'Bad',src:'javascript:alert(1)'}]);
    assert.equal(h.state().playlistState,'empty');assert.equal(h.audios[0].src,'');assert.equal(h.audios[0].playCalls,0);
});

test('random button changes to a different track immediately and preserves playback intent',async()=>{
    const h=harness();await h.start();await h.respond();const audio=h.audios[0];
    for(let i=0;i<8;i++){
        const before=h.state().trackId;h.click('shuffle');await flush();
        assert.notEqual(h.state().trackId,before);assert.equal(h.state().playing,true);
        assert.equal(h.audios.length,1);assert.equal(h.audios[0],audio);
    }
    h.click('play');const calls=audio.playCalls,before=h.state().trackId;
    h.click('shuffle');await flush();assert.notEqual(h.state().trackId,before);
    assert.equal(h.state().playing,false);assert.equal(audio.playCalls,calls);
    assert.equal(h.controls.shuffle.getAttribute('aria-pressed'),null);
});

test('one-track random button is disabled and does not restart the only song',async()=>{
    const h=harness();await h.start();await h.respond([playlist[0]]);h.audios[0].currentTime=23;
    assert.equal(h.controls.shuffle.disabled,true);h.click('shuffle');
    assert.equal(h.audios[0].currentTime,23);assert.equal(h.audios[0].loadCalls,1);
});

test('desktop speaker mutes and restores without pausing or resetting, including zero volume',async()=>{
    const h=harness({hover:true});await h.start();await h.respond();h.audios[0].currentTime=23;
    const calls=h.audios[0].playCalls;h.click('volume-toggle');
    assert.equal(h.state().muted,true);assert.equal(h.state().playing,true);assert.equal(h.state().time,23);
    h.click('volume-toggle');assert.equal(h.state().muted,false);assert.equal(h.state().volume,.7);
    h.controls.volume.value='36';h.dispatch(h.controls.volume,'input');
    h.controls.volume.value='0';h.dispatch(h.controls.volume,'input');
    assert.equal(h.player.dataset.muted,'true');h.click('volume-toggle');
    assert.equal(h.state().volume,.36);assert.equal(h.player.dataset.muted,'false');
    assert.equal(h.audios[0].playCalls,calls);assert.equal(h.state().time,23);
});

test('touch opens volume settings without muting and panel mute preserves playback',async()=>{
    for(const hover of [false,true]){
        const h=harness({hover});await h.start();await h.respond();
        h.dispatch(h.controls['volume-toggle'],'pointerdown',{pointerType:'touch'});h.click('volume-toggle');
        assert.equal(h.controls['volume-panel'].hidden,false);assert.equal(h.state().muted,false);
        h.click('mute');assert.equal(h.state().muted,true);assert.equal(h.state().playing,true);
        h.click('mute');assert.equal(h.state().muted,false);
    }
});

test('volume hover bridge, outside close and keyboard slider entry remain usable',async()=>{
    const h=harness({hover:true});await h.start();await h.respond();
    h.dispatch(h.controls['volume-toggle'],'pointerenter',{pointerType:'mouse'});
    assert.equal(h.controls['volume-panel'].hidden,false);
    h.dispatch(h.controls['volume-toggle'],'pointerleave',{pointerType:'mouse'});await h.clock.advance(100);
    h.dispatch(h.controls['volume-panel'],'pointerenter',{pointerType:'mouse'});await h.clock.advance(200);
    assert.equal(h.controls['volume-panel'].hidden,false);
    h.dispatch(h.outside,'pointerdown');assert.equal(h.controls['volume-panel'].hidden,true);
    const key=h.dispatch(h.controls['volume-toggle'],'keydown',{key:'ArrowUp'});
    assert.equal(key.defaultPrevented,true);assert.equal(h.controls['volume-panel'].hidden,false);
    assert.equal(h.controls.volume.focused,true);
    h.dispatch(h.controls['volume-toggle'],'keydown',{key:'Escape'});
    assert.equal(h.controls['volume-panel'].hidden,true);assert.equal(h.controls['volume-toggle'].focused,true);
});
