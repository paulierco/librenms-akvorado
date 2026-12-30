'use strict';

const assert=require('node:assert/strict');
const fs=require('node:fs');
const path=require('node:path');
const vm=require('node:vm');

const script=fs.readFileSync(path.join(__dirname,'..','resources','views','hooks','chart-script.blade.php'),'utf8')
    .match(/<script>([\s\S]*?)<\/script>/)[1];
const strokes=[];
const axisLabels=[];
class Context {
    setTransform() {}
    clearRect() {}
    fillRect() {}
    fillText(text) { axisLabels.push(text); }
    strokeText() {}
    fill() {}
    arc() {}
    closePath() {}
    beginPath() { this.path=[]; }
    moveTo(){ this.path.push('move'); }
    lineTo(){ this.path.push('line'); }
    setLineDash(dashes) { this.dashes=dashes; }
    stroke(){ strokes.push({color:this.strokeStyle, path:this.path, dashes:this.dashes}); }
}
const context=new Context();
const handlers={};
const canvas={
    getContext:()=>context,
    getBoundingClientRect:()=>({width:261, left:0, top:0}),
    addEventListener:(event,handler)=>{handlers[event]=handler;}
};
const tooltip={style:{}};
const wrap={querySelector:selector=>selector==='canvas'?canvas:tooltip};
const legend={appendChild(){}};
const chart={
    labels:['2026-11-21 12:00:00 UTC','2026-11-21 12:01:00 UTC','2026-11-21 12:02:00 UTC'],
    unit:'l2bps',
    lines:true,
    series:[
        {label:'LibreNMS SNMP', values:[100,null,50]},
        {label:'Akvorado L2', values:[0,10,0], dashed:true}
    ]
};
let chartName='history_in';
let payload={in:chart};
const root={
    dataset:{},
    querySelectorAll:()=>[],
    querySelector:selector=>({
        ['[data-akv-chart="'+chartName+'"]']:wrap,
        ['[data-akv-legend="'+chartName+'"]']:legend,
        '.akv-chart-payload':{textContent:JSON.stringify(payload)}
    })[selector]
};
const document={
    querySelectorAll:()=>[root],
    createElement:()=>({style:{},appendChild(){},setAttribute(){},addEventListener(){}}),
    createTextNode:text=>text
};
vm.runInNewContext(script,{document,window:{addEventListener(){}},getComputedStyle:()=>({getPropertyValue:()=>''})});
assert(strokes.some(({path})=>path.length===2 && path.every(op=>op==='move')),
    'the missing SNMP bucket breaks the line into separate points');
handlers.mousemove({clientX:156,clientY:25});
assert.match(tooltip.textContent,/LibreNMS SNMP: Unavailable/);
handlers.mousemove({clientX:65,clientY:25});
assert.match(tooltip.textContent,/Akvorado L2: 0 bps/);
console.log('PASS historical renderer breaks lines at gaps and labels measured zero');

chartName='exporter_health';
payload={exporterHealth:{
    labels:chart.labels,
    unit:'percent',
    lines:true,
    series:[
        {label:'Unknown ingress', values:[0,null,62.5]},
        {label:'Unknown egress', values:[1.23,0,50], dashed:true}
    ]
}};
axisLabels.length=0;
strokes.length=0;
vm.runInNewContext(script,{document,window:{addEventListener(){}},getComputedStyle:()=>({getPropertyValue:()=>''})});
assert.deepEqual(axisLabels.slice(0,5),['0%','25%','50%','75%','100%']);
assert(strokes.some(({path})=>path.length===2 && path.every(op=>op==='move')));
handlers.mousemove({clientX:156,clientY:25});
assert.match(tooltip.textContent,/Unknown ingress: Unavailable/);
handlers.mousemove({clientX:65,clientY:25});
assert.match(tooltip.textContent,/Unknown ingress: 0%/);
assert.match(tooltip.textContent,/Unknown egress: 1\.23%/);
console.log('PASS exporter history uses a fixed percent scale and distinguishes gaps from 0%');

chartName='history_in';
payload={in:{
    ...chart,
    series:[
        {label:'Port A SNMP', values:[200,75,100], colorIndex:0},
        {label:'Port A Akvorado L2', values:[50,24,55], colorIndex:0, dashed:true},
        {label:'Port B SNMP', values:[100,25,30], colorIndex:2},
        {label:'Port B Akvorado L2', values:[20,10,20], colorIndex:2, dashed:true}
    ]
}};
strokes.length=0;
vm.runInNewContext(script,{document,window:{addEventListener(){}},getComputedStyle:()=>({getPropertyValue:()=>''})});
const traces=strokes.filter(({path})=>path.length===3);
assert.equal(traces.length,4);
assert.equal(traces[0].color,traces[1].color);
assert.equal(traces[2].color,traces[3].color);
assert.notEqual(traces[0].color,traces[2].color);
assert.equal(traces[1].dashes.length,2);
assert.equal(traces[3].dashes.length,2);
console.log('PASS port comparison traces share each port color and distinguish flow estimates');

// Live dark-mode theme toggle via MutationObserver on <html>.
let themeBg='#ffffff';
let observedTarget=null;
let observerCallback=null;
const fillRectStyles=[];
const themeCtx=new Context();
themeCtx.fillRect=function(){ fillRectStyles.push(this.fillStyle); };
const themeCanvas={
    getContext:()=>themeCtx,
    getBoundingClientRect:()=>({width:261, left:0, top:0}),
    addEventListener:()=>{}
};
const themeWrap={querySelector:selector=>selector==='canvas'?themeCanvas:{style:{}}};
const themeRoot={
    dataset:{},
    querySelectorAll:()=>[],
    querySelector:selector=>({
        '[data-akv-chart="history_in"]':themeWrap,
        '[data-akv-legend="history_in"]':legend,
        '.akv-chart-payload':{textContent:JSON.stringify({in:chart})}
    })[selector]
};
class FakeMutationObserver {
    constructor(cb){ observerCallback=cb; }
    observe(target){ observedTarget=target; }
}
const htmlEl={className:''};
vm.runInNewContext(script,{
    document:{
        documentElement:htmlEl,
        querySelectorAll:()=>[themeRoot],
        createElement:()=>({style:{},appendChild(){},setAttribute(){},addEventListener(){}}),
        createTextNode:text=>text
    },
    window:{addEventListener(){}, MutationObserver:FakeMutationObserver},
    MutationObserver:FakeMutationObserver,
    getComputedStyle:()=>({getPropertyValue:(prop)=>prop==='--akv-card-bg'?themeBg:''})
});
assert.equal(observedTarget, htmlEl);
assert.equal(fillRectStyles[0], '#ffffff');
themeBg='#2e3338';
observerCallback();
assert.equal(fillRectStyles[fillRectStyles.length-1], '#2e3338');
console.log('PASS canvas charts re-read CSS theme variables when dark mode toggles');

// Timezone toggle (UTC -> Local) and clickable protocol/port donut legend with service names.
let tzClickHandler=null;
const tzBtn={textContent:'Time: UTC', setAttribute(){}, addEventListener:(ev,fn)=>{ if(ev==='click') tzClickHandler=fn; }};
const donutLinks=[];
const donutLegend={appendChild(row){ donutLinks.push(row); }};
const donutCanvas={getContext:()=>new Context(), getBoundingClientRect:()=>({width:185,height:185,left:0,top:0}), addEventListener:()=>{}};
const donutWrap={querySelector:()=>donutCanvas};
const tzAxisLabels=[];
const tzCtx=new Context();
tzCtx.fillText=text=>{ tzAxisLabels.push(text); };
const tzCanvas={getContext:()=>tzCtx, getBoundingClientRect:()=>({width:261,left:0,top:0}), addEventListener:()=>{}};
const tzWrap={querySelector:s=>s==='canvas'?tzCanvas:{style:{}}};
const tzRoot={
    dataset:{},
    querySelectorAll:()=>[],
    querySelector:selector=>({
        '[data-akv-chart="history_in"]':tzWrap,
        '[data-akv-legend="history_in"]':legend,
        '[data-akv-tz-toggle]':tzBtn,
        '[data-akv-donut]':donutWrap,
        '[data-akv-donut-legend]':donutLegend,
        '.akv-chart-payload':{textContent:JSON.stringify({
            in:chart,
            donut:[{label:'TCP/443', value:5000, service:'HTTPS', url:'/device/1/akvorado?proto=6&dst_port=443'}]
        })}
    })[selector]
};
const createdAnchors=[];
vm.runInNewContext(script,{
    document:{
        querySelectorAll:()=>[tzRoot],
        createElement:tag=>{
            const el={tag, style:{}, children:[], attrs:{}, appendChild(c){this.children.push(c);}, setAttribute(k,v){this.attrs[k]=v;}, addEventListener(){}};
            if(tag==='a') createdAnchors.push(el);
            return el;
        },
        createTextNode:text=>text
    },
    window:{addEventListener(){}},
    getComputedStyle:()=>({getPropertyValue:()=>''})
});
assert.equal(createdAnchors.length, 1);
assert.equal(createdAnchors[0].textContent, 'TCP/443 (HTTPS)');
assert.equal(createdAnchors[0].href, '/device/1/akvorado?proto=6&dst_port=443');
assert.equal(tzBtn.textContent, 'Time: UTC');
const beforeToggleCount=tzAxisLabels.length;
tzClickHandler();
assert.equal(tzBtn.textContent, 'Time: Local');
assert(tzAxisLabels.length > beforeToggleCount, 'toggling timezone redraws charts');
console.log('PASS timezone toggle redraws charts and donut legend links include service names');

// Interactive Protocol/Port donut: true 1:1 circle + click-to-explode pizza slice with outer percentage.
const donutTexts=[];
const donutArcs=[];
const donutHandlers={};
const dCtx=new Context();
dCtx.fillText=text=>{ donutTexts.push(text); };
dCtx.arc=(x,y,r)=>{ donutArcs.push({x,y,r}); };
const dCanvas={
    width:0, height:0, style:{},
    getContext:()=>dCtx,
    getBoundingClientRect:()=>({width:240, height:240, left:0, top:0}),
    addEventListener:(ev,fn)=>{ donutHandlers[ev]=fn; }
};
const dWrap={querySelector:()=>dCanvas};
const dRoot={
    dataset:{},
    querySelectorAll:()=>[],
    querySelector:selector=>({
        '[data-akv-donut]':dWrap,
        '[data-akv-donut-legend]':{appendChild(){}},
        '.akv-chart-payload':{textContent:JSON.stringify({
            donut:[
                {label:'UDP/51835', value:60000000},
                {label:'TCP/443', value:40000000, service:'HTTPS'}
            ]
        })}
    })[selector]
};
vm.runInNewContext(script,{
    document:{
        querySelectorAll:()=>[dRoot],
        createElement:()=>({style:{}, classList:{toggle(){}}, appendChild(){}, setAttribute(){}, addEventListener(){}}),
        createTextNode:text=>text
    },
    window:{addEventListener(){}},
    getComputedStyle:()=>({getPropertyValue:()=>''})
});
assert.equal(dCanvas.width, dCanvas.height, 'donut canvas keeps a strict 1:1 square aspect ratio');
assert(!donutTexts.some(t=>t.includes('%')), 'no percentage label is drawn on the donut before clicking a slice');
// First slice spans 0%..60% clockwise from 12 o'clock, so 3 o'clock (cx + 62, cy) hits slice 0.
donutTexts.length=0;
donutArcs.length=0;
donutHandlers.click({clientX:120+62, clientY:120});
assert(donutTexts.includes('60.0%'), 'clicking a slice pops it out and renders its percentage outside');
assert(donutTexts.includes('60.0 Mbps'), 'popped slice updates center readout to slice bitrate');
assert(donutArcs[0].x !== 120 || donutArcs[0].y !== 120, 'popped slice shifts outward from donut center');
// Clicking the popped slice again collapses it back in and hides the outer percentage.
donutTexts.length=0;
donutHandlers.click({clientX:120+62, clientY:120});
assert(!donutTexts.includes('60.0%'), 'clicking a popped slice again collapses it and hides outer percentage');
console.log('PASS donut draws a true 1:1 circle and toggles exploded pizza slices with outer percentages');

// v0.9.1 polish: legend dot button toggles slice pop-out, sub-tab sync rewrites top links, and keyboard shortcuts work safely.
const dotButtons=[];
const dotTexts=[];
const dotCtx=new Context();
dotCtx.fillText=t=>dotTexts.push(t);
const dotCanvas={width:0,height:0,style:{},title:'',getContext:()=>dotCtx,getBoundingClientRect:()=>({width:240,height:240,left:0,top:0}),addEventListener(){}};
const syncLink={href:'https://nms.test/device/5/akvorado?period=360'};
const stepPrevLink={href:'https://nms.test/device/5/akvorado?start=1000&end=2000'};
const tabClicks=[];
const tabBtns=['traffic','talkers','flows','sankey','health'].map(name=>{
    const el={dataset:{akvTab:name},attrs:{},handlers:{},setAttribute(k,v){this.attrs[k]=v;},addEventListener(ev,fn){this.handlers[ev]=fn;},click(){tabClicks.push(name); if(this.handlers.click)this.handlers.click();}};
    return el;
});
const fakeDeviceTab={
    querySelectorAll:s=>s==='a[data-akv-sync-section]'?[syncLink]:[],
    querySelector:s=>s==='a[data-akv-step-prev]'?stepPrevLink:null
};
const syncRoot={
    dataset:{akvInitialSection:'traffic',akvBaseUrl:'https://nms.test/device/5/akvorado?period=60'},
    closest:s=>s==='[data-akv-device-tab]'?fakeDeviceTab:null,
    querySelectorAll:s=>s==='[data-akv-tab]'?tabBtns:[],
    querySelector:s=>({
        '[data-akv-donut]':{querySelector:()=>dotCanvas},
        '[data-akv-donut-legend]':{appendChild(){}},
        '.akv-chart-payload':{textContent:JSON.stringify({donut:[{label:'TCP/443',value:2e12,service:'HTTPS'}]})}
    })[s]
};
let keydownHandler=null;
let navigatedTo=null;
let reloaded=false;
const fakeDoc={
    activeElement:{tagName:'BODY'},
    addEventListener:(ev,fn)=>{if(ev==='keydown')keydownHandler=fn;},
    querySelectorAll:()=>[syncRoot],
    createElement:tag=>{
        const el={tag,style:{},className:'',classList:{toggle(){}},handlers:{},appendChild(){},setAttribute(){},addEventListener(ev,fn){this.handlers[ev]=fn;}};
        if(tag==='button') dotButtons.push(el);
        return el;
    },
    createTextNode:t=>t
};
vm.runInNewContext(script,{
    URL,
    document:fakeDoc,
    window:{
        location:{href:'https://nms.test/device/5/akvorado?period=60', assign(u){navigatedTo=u;}, reload(){reloaded=true;}},
        history:{replaceState(){}},
        addEventListener(){}
    },
    getComputedStyle:()=>({getPropertyValue:()=>''})
});
assert(dotTexts.includes('2.00 Tbps'), 'niceNumber formats Tbps rates cleanly');
assert(dotButtons.length===1 && typeof dotButtons[0].handlers.click==='function', 'donut legend renders clickable swatch button');
dotTexts.length=0;
dotButtons[0].handlers.click();
assert(dotTexts.includes('100.0%'), 'clicking legend color swatch pops out its slice');
// Switch to Conversations tab via keyboard shortcut '3' and verify syncLink keeps section=flows.
keydownHandler({key:'3',preventDefault(){}});
assert(tabClicks.includes('flows') && syncLink.href.includes('section=flows'), 'sub-tab switch updates top time-pill/chip sync links');
// Keyboard '[' steps backward, ignored when typing in INPUT.
fakeDoc.activeElement={tagName:'INPUT'};
keydownHandler({key:'[',preventDefault(){}});
assert.equal(navigatedTo, null, 'keyboard shortcuts are ignored while focused in an input');
fakeDoc.activeElement={tagName:'BODY'};
keydownHandler({key:'[',preventDefault(){}});
assert.equal(navigatedTo, stepPrevLink.href, 'bracket shortcut navigates to previous window');
keydownHandler({key:'r',preventDefault(){}});
assert.equal(reloaded, true, 'r shortcut reloads page');
console.log('PASS v0.9.1 polish: Tbps formatting, legend dot slice pop-out, sub-tab link sync, and keyboard shortcuts');

// v0.11.0 features: fps unit formatting, P95 reference line, Mirror In/Out toggle, and Top talkers timeline.
const v11Texts=[];
let mirrorClick=null;
const mirrorBtn={textContent:'Mirror In/Out', attrs:{}, setAttribute(k,v){this.attrs[k]=v;}, addEventListener(ev,fn){if(ev==='click')mirrorClick=fn;}};
const v11Ctx=new Context();
v11Ctx.fillText=t=>v11Texts.push(t);
v11Ctx.save=()=>{};
v11Ctx.restore=()=>{};
const v11Canvas={width:0,height:0,style:{},getContext:()=>v11Ctx,getBoundingClientRect:()=>({width:420,height:252,left:0,top:0}),addEventListener(){}};
const v11Wrap={querySelector:s=>s==='canvas'?v11Canvas:{style:{}}};
const v11Root={
    dataset:{},
    querySelectorAll:()=>[],
    querySelector:s=>({
        '[data-akv-chart="main"]':v11Wrap,
        '[data-akv-legend="main"]':{appendChild(){}},
        '[data-akv-chart="rankings"]':v11Wrap,
        '[data-akv-legend="rankings"]':{appendChild(){}},
        '[data-akv-mirror-toggle]':mirrorBtn,
        '.akv-chart-payload':{textContent:JSON.stringify({
            main:{
                labels:['2026-12-05 19:00:00 UTC','2026-12-05 19:05:00 UTC','2026-12-05 19:10:00 UTC'],
                unit:'fps',
                canMirror:true,
                p95:2500,
                p95In:2500,
                p95Out:1200,
                series:[
                    {label:'Observed InIf', values:[1000,2500,2000]},
                    {label:'Observed OutIf', values:[500,1200,800]}
                ]
            },
            rankings:{
                labels:['2026-12-05 19:00:00 UTC','2026-12-05 19:05:00 UTC'],
                unit:'fps',
                series:[{label:'192.0.2.10', values:[1500,2000]}]
            }
        })}
    })[s]
};
vm.runInNewContext(script,{
    document:{
        querySelectorAll:()=>[v11Root],
        createElement:()=>({style:{},appendChild(){},setAttribute(){},addEventListener(){}}),
        createTextNode:t=>t
    },
    window:{addEventListener(){}},
    getComputedStyle:()=>({getPropertyValue:()=>''})
});
assert(v11Texts.some(t=>t.includes('kfps') || t.includes('fps')), 'chart formats fps rates cleanly');
assert(v11Texts.some(t=>t.includes('P95 2.5 kfps')), 'main chart draws P95 reference label');
v11Texts.length=0;
mirrorClick();
assert.equal(mirrorBtn.textContent, 'Mirrored In/Out ✓');
assert(v11Texts.some(t=>t.includes('P95 In 2.5 kfps')) && v11Texts.some(t=>t.includes('P95 Out 1.2 kfps')),
    'mirrored mode draws P95 In above and P95 Out below zero axis');
console.log('PASS v0.11.0 features: fps formatting, P95 reference lines, Mirror In/Out toggle, and talker timeline');

// v0.35.0 PR #19 fix #4: setWhoBy() keeps who_by synced on filter links, +N more links, sync-section links,
// and filter/port-selector hidden inputs, and removes who_by cleanly when "By source" is selected.
const whoFilterLink={href:'https://nms.test/device/5/akvorado?period=60&section=talkers&src=198.51.100.1'};
const whoMoreLink={href:'https://nms.test/device/5/akvorado?period=60&section=flows&src=198.51.100.1'};
const whoGroupMoreLink={href:'https://nms.test/device/5/akvorado?period=60&section=flows'};
const whoSyncLink={href:'https://nms.test/device/5/akvorado?period=360&section=talkers'};
const whoFormInput={name:'who_by', value:'', disabled:true};
const whoPortInput={name:'who_by', value:'', disabled:true};
const whoTabs=['source','destination'].map(mode=>({
    dataset:{akvWhoBy:mode},
    attrs:{},
    tabIndex:mode==='source'?0:-1,
    handlers:{},
    setAttribute(k,v){this.attrs[k]=v;},
    addEventListener(ev,fn){this.handlers[ev]=fn;},
    focus(){}
}));
const whoPanels=['source','destination'].map(mode=>({dataset:{akvWhoPanel:mode}, hidden:mode!=='source'}));
let whoHistoryUrl='https://nms.test/device/5/akvorado?period=60&section=talkers';
const whoDeviceTab={
    querySelectorAll:s=>{
        if(s.includes('data-akv-sync-section')) return [whoSyncLink];
        if(s.includes('data-akv-current-who-by')) return [whoFormInput];
        return [];
    }
};
const whoRoot={
    dataset:{akvInitialized:'false', akvInitialSection:'talkers', akvBaseUrl:'https://nms.test/device/5/akvorado?period=60&section=talkers'},
    closest:s=>s==='[data-akv-device-tab]'?whoDeviceTab:null,
    querySelectorAll:s=>{
        if(s==='[data-akv-who-by]') return whoTabs;
        if(s==='[data-akv-who-panel]') return whoPanels;
        if(s.includes('data-akv-filter-link') && s.includes('data-akv-who-more-link')) return [whoFilterLink, whoMoreLink, whoGroupMoreLink];
        if(s==='a[data-akv-filter-link]') return [whoFilterLink];
        if(s==='a[data-akv-who-more-link]') return [whoMoreLink, whoGroupMoreLink];
        if(s==='[data-akv-current-who-by]') return [whoPortInput];
        return [];
    },
    querySelector:()=>null
};
vm.runInNewContext(script,{
    URL,
    document:{
        activeElement:{tagName:'BODY'},
        addEventListener(){},
        querySelectorAll:()=>[whoRoot]
    },
    window:{
        location:{href:whoHistoryUrl},
        history:{replaceState(_s,_t,u){whoHistoryUrl=u;}},
        addEventListener(){}
    },
    getComputedStyle:()=>({getPropertyValue:()=>''})
});
// Switch to By destination
whoTabs[1].handlers.click();
assert(whoHistoryUrl.includes('who_by=destination'), 'URL includes who_by=destination');
assert(whoRoot.dataset.akvBaseUrl.includes('who_by=destination'), 'base URL includes who_by=destination');
assert(whoFilterLink.href.includes('who_by=destination'), 'filter link updated with who_by=destination');
assert(whoMoreLink.href.includes('who_by=destination'), 'peer +N more link updated with who_by=destination');
assert(whoGroupMoreLink.href.includes('who_by=destination'), 'group +N more link updated with who_by=destination');
assert(whoSyncLink.href.includes('who_by=destination'), 'top sync-section link updated with who_by=destination');
assert.equal(whoFormInput.value, 'destination', 'device tab filter form hidden input set to destination');
assert.equal(whoFormInput.disabled, false, 'device tab filter form hidden input enabled');
assert.equal(whoPortInput.value, 'destination', 'port selector hidden input set to destination');
assert.equal(whoPortInput.disabled, false, 'port selector hidden input enabled');
// Switch back to By source -> who_by removed everywhere!
whoTabs[0].handlers.click();
assert(!whoHistoryUrl.includes('who_by'), 'URL removes who_by for By source');
assert(!whoRoot.dataset.akvBaseUrl.includes('who_by'), 'base URL removes who_by for By source');
assert(!whoFilterLink.href.includes('who_by'), 'filter link removes who_by for By source');
assert(!whoMoreLink.href.includes('who_by'), 'peer +N more link removes who_by for By source');
assert(!whoGroupMoreLink.href.includes('who_by'), 'group +N more link removes who_by for By source');
assert(!whoSyncLink.href.includes('who_by'), 'top sync-section link removes who_by for By source');
assert.equal(whoFormInput.disabled, true, 'device tab filter form hidden input disabled for By source');
assert.equal(whoPortInput.disabled, true, 'port selector hidden input disabled for By source');
console.log('PASS v0.35.0 PR #19 fix #4: setWhoBy keeps who_by in sync across filter links, +N more links, and forms');
