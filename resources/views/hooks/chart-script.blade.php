<script>
(function () {
    'use strict';
    const colors = ['#2486ed','#12a987','#7d58dd','#eea73d','#e75b6b','#13b7d9','#7b8b9f','#ca71bb'];
    const roots = Array.from(document.querySelectorAll('.akv-viz[data-akv-initialized="false"]'));
    // Charts are canvas-drawn, so CSS alone cannot theme them. Read the palette from the
    // container's CSS variables (the plugin sets dark values under <html class="dark">),
    // with light fallbacks so the chart still draws if variables are unavailable.
    function theme(root) {
        const v = getComputedStyle(root);
        const pick = (name, fallback) => {
            const value = v.getPropertyValue(name).trim();
            return value === '' ? fallback : value;
        };
        return {
            surface: pick('--akv-card-bg', '#ffffff'),
            ink: pick('--akv-ink', '#1f2d42'),
            muted: pick('--akv-muted', '#7a8285'),
            rule: pick('--akv-rule', '#e8edf4'),
            donutHole: pick('--akv-card-bg', '#ffffff')
        };
    }
    function finite(v) { return Number.isFinite(Number(v)) ? Math.max(0, Number(v)) : 0; }
    function niceNumber(v, kind) {
        if (kind === 'percent') {
            return v.toFixed(Number.isInteger(v) ? 0 : 2)+'%';
        }
        if (kind === 'pps') {
            return v >= 1e6 ? (v/1e6).toFixed(2)+' Mpps' : v >= 1000 ? (v/1000).toFixed(1)+' kpps' : v.toFixed(0)+' pps';
        }
        if (kind === 'fps') {
            return v >= 1e6 ? (v/1e6).toFixed(2)+' Mfps' : v >= 1000 ? (v/1000).toFixed(1)+' kfps' : v.toFixed(0)+' fps';
        }
        if (kind === 'bytes') {
            return v >= 1e12 ? (v/1e12).toFixed(2)+' TB' : v >= 1e9 ? (v/1e9).toFixed(2)+' GB' : v >= 1e6 ? (v/1e6).toFixed(1)+' MB' : v >= 1000 ? (v/1000).toFixed(1)+' kB' : v.toFixed(0)+' B';
        }
        return v >= 1e12 ? (v/1e12).toFixed(2)+' Tbps' : v >= 1e9 ? (v/1e9).toFixed(2)+' Gbps' : v >= 1e6 ? (v/1e6).toFixed(1)+' Mbps' : v >= 1000 ? (v/1000).toFixed(1)+' Kbps' : v.toFixed(0)+' bps';
    }
    let tzMode = 'utc';
    try {
        if (typeof localStorage !== 'undefined' && localStorage.getItem('akv_tz_mode') === 'local') {
            tzMode = 'local';
        }
    } catch (e) { /* storage unavailable */ }
    let mirrorMode = false;
    try {
        if (typeof localStorage !== 'undefined' && localStorage.getItem('akv_mirror_mode') === '1') {
            mirrorMode = true;
        }
    } catch (e) { /* storage unavailable */ }
    function pad2(n) { return n < 10 ? '0' + n : String(n); }
    function parseUtcLabel(str) {
        const m = String(str || '').match(/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2}(?::\d{2})?)\s*UTC$/);
        if (!m) return null;
        const iso = m[1] + 'T' + (m[2].length === 5 ? m[2] + ':00' : m[2]) + 'Z';
        const d = new Date(iso);
        return isNaN(d.getTime()) ? null : d;
    }
    function formatLabel(str, full) {
        if (tzMode === 'local') {
            const d = parseUtcLabel(str);
            if (d) {
                const date = d.getFullYear() + '-' + pad2(d.getMonth() + 1) + '-' + pad2(d.getDate());
                const time = pad2(d.getHours()) + ':' + pad2(d.getMinutes());
                return full ? (date + ' ' + time + ' Local') : (pad2(d.getMonth() + 1) + '-' + pad2(d.getDate()) + ' ' + time);
            }
        }
        if (full) return String(str || '');
        const txt = String(str || '').replace(/ UTC$/, '');
        return txt.length >= 16 ? txt.substring(5, 16) : txt;
    }
    function stamp(str) { return formatLabel(str, false); }
    function setupCanvas(canvas, h) {
        const bounds = canvas.getBoundingClientRect();
        const width = Math.max(210, bounds.width || 300);
        const height = h || Math.max(190, bounds.height || 252);
        const dpr = Math.min(2, window.devicePixelRatio || 1);
        canvas.width = Math.round(width*dpr); canvas.height = Math.round(height*dpr);
        const ctx=canvas.getContext('2d'); ctx.setTransform(dpr,0,0,dpr,0,0);
        return {ctx,width,height};
    }
    function chartFor(root,name,data,stacked,redrawHooks) {
        const container=root.querySelector('[data-akv-chart="'+name+'"]');
        if (!container || !data || !Array.isArray(data.series) || !data.series.length || !Array.isArray(data.labels) || data.labels.length < (data.lines ? 1 : 2)) return;
        const canvas=container.querySelector('canvas');
        const tooltip=container.querySelector('.akv-tooltip');
        const legend=root.querySelector('[data-akv-legend="'+name+'"]');
        const active=data.series.map(()=>true);
        const series=data.series.map((s,i)=>({
            label:String(s.label),
            values:s.values.map(value=>(s.lineOnly || s.previous || data.lines) && value===null ? null : finite(value)).slice(0,data.labels.length),
            color:(typeof s.color === 'string' && s.color !== '') ? s.color : colors[(Number.isInteger(s.colorIndex) && s.colorIndex >= 0 ? s.colorIndex : i)%colors.length],
            colorVar:(typeof s.colorVar === 'string' && s.colorVar !== '') ? s.colorVar : null,
            lineOnly:s.lineOnly===true || s.previous===true || data.lines===true,
            dashed:s.previous===true || s.dashed===true,
            side:s.side || null
        }));
        let hover=-1;
        let dragStart=-1,dragEnd=-1;
        const timestamps = Array.isArray(data.timestamps) ? data.timestamps : [];
        const canZoom = (name === 'main' || name === 'hosts') && !!root.dataset.akvBaseUrl
            && timestamps.length === data.labels.length
            && timestamps.every(v => Number.isFinite(Number(v)) && Number(v) > 946684800);
        if (canZoom && canvas.setAttribute) {
            canvas.setAttribute('data-akv-zoomable', '1');
        }

        const xLeft=65,xRight=14,yTop=14,yBottom=32;
        const xAt=(i,n,w)=>(xLeft+(w-xLeft-xRight)*(n===1 ? .5 : i/(n-1)));
        const isOutSeries = (s, i) => {
            if (s.side === 'out') return true;
            if (s.side === 'in') return false;
            const lbl = String(s.label || '').toLowerCase();
            if (lbl.includes('outif') || lbl.includes('egress')) return true;
            if (lbl.includes('inif') || lbl.includes('ingress')) return false;
            return i === 1;
        };
        function draw() {
            const th=theme(container);
            const containerStyle=getComputedStyle(container);
            const seriesColor=(s)=> {
                if (s.colorVar) {
                    const cv = containerStyle.getPropertyValue(s.colorVar).trim();
                    if (cv !== '') return cv;
                }
                return s.color;
            };
            const {ctx,width:w,height:h}=setupCanvas(canvas,252);
            const n=data.labels.length, pH=h-yTop-yBottom;
            ctx.fillStyle=th.surface;ctx.fillRect(0,0,w,h);
            const forceMirror = data.forceMirror === true || (canvas.dataset && canvas.dataset.akvForceMirror === '1');
            const mirrored = name === 'main' && data.canMirror === true && (forceMirror || mirrorMode === true) && !stacked;
            const totals=Array(n).fill(0);
            series.forEach((s,i)=>{if(active[i])s.values.forEach((v,j)=>{if(j<n) totals[j]+=v;});});
            const maxY=Math.max(1,stacked?Math.max(...totals):Math.max(...series.flatMap((s,i)=>active[i]?s.values:[]),1));
            const scaleMax=data.unit==='percent' ? 100 : maxY*1.13;
            const yAt=(v)=> mirrored ? (yTop + pH * 0.5 * (1 - v / scaleMax)) : (yTop + pH * (1 - v / scaleMax));
            const zeroY = mirrored ? (yTop + pH * 0.5) : (yTop + pH);
            ctx.lineWidth=1;ctx.font='11px sans-serif';ctx.textBaseline='middle';
            if (mirrored) {
                for(let i=-2;i<=2;i++){
                    const value=scaleMax*i/2,y=yAt(value);
                    ctx.strokeStyle=i===0 ? th.muted : th.rule;
                    ctx.beginPath();ctx.moveTo(xLeft,y);ctx.lineTo(w-xRight,y);ctx.stroke();
                    ctx.fillStyle=th.muted;ctx.textAlign='right';ctx.fillText(niceNumber(Math.abs(value),data.unit),xLeft-8,y);
                }
            } else {
                for(let i=0;i<=4;i++){
                    const value=scaleMax*i/4,y=yAt(value);
                    ctx.strokeStyle=th.rule;ctx.beginPath();ctx.moveTo(xLeft,y);ctx.lineTo(w-xRight,y);ctx.stroke();
                    ctx.fillStyle=th.muted;ctx.textAlign='right';ctx.fillText(niceNumber(value,data.unit),xLeft-8,y);
                }
            }
            const ticks=Math.min(5,n-1,Math.max(1,Math.floor((w-xLeft-xRight)/95)));
            for(let j=0;j<=ticks;j++){
                const ix=ticks===0 ? 0 : Math.round((n-1)*j/ticks),x=xAt(ix,n,w);
                ctx.fillStyle=th.muted;ctx.textAlign=ticks===0?'center':j===0?'left':j===ticks?'right':'center';
                ctx.fillText(stamp(data.labels[ix]),x,h-12);
            }
            const bottom=Array(n).fill(0);
            series.forEach((s,i)=>{
                if (!active[i]) return;
                const sign = mirrored && isOutSeries(s, i) ? -1 : 1;
                const sColor = seriesColor(s);
                if (s.lineOnly) {
                    ctx.beginPath();
                    let drawing=false;
                    s.values.forEach((value,j)=>{
                        if(value===null){drawing=false;return;}
                        const x=xAt(j,n,w),y=yAt(sign*value);
                        if(drawing)ctx.lineTo(x,y);else ctx.moveTo(x,y);
                        drawing=true;
                    });
                    ctx.setLineDash(s.dashed ? [5,4] : []);
                    ctx.strokeStyle=sColor;ctx.lineWidth=1.8;ctx.stroke();ctx.setLineDash([]);
                    if (data.lines) {
                        ctx.fillStyle=sColor;
                        s.values.forEach((value,j)=>{
                            if(value!==null){
                                ctx.beginPath();ctx.arc(xAt(j,n,w),yAt(sign*value),2,0,Math.PI*2);ctx.fill();
                            }
                        });
                    }
                    return;
                }
                const top=s.values.map((v,j)=>sign*v+(stacked?bottom[j]||0:0));
                const base=stacked?bottom:Array(n).fill(0);
                ctx.beginPath();
                ctx.moveTo(xAt(0,n,w),stacked ? yAt(base[0]) : zeroY);
                for(let j=0;j<n;j++)ctx.lineTo(xAt(j,n,w),yAt(top[j]||0));
                for(let j=n-1;j>=0;j--)ctx.lineTo(xAt(j,n,w),stacked ? yAt(base[j]||0) : zeroY);
                ctx.closePath();ctx.fillStyle=sColor+(stacked?'a6':'20');ctx.fill();
                ctx.beginPath();top.forEach((v,j)=>{if(j===0)ctx.moveTo(xAt(j,n,w),yAt(v||0));else ctx.lineTo(xAt(j,n,w),yAt(v||0));});
                ctx.strokeStyle=sColor;ctx.lineWidth=1.8;ctx.stroke();
                if(stacked)for(let j=0;j<n;j++)bottom[j]=top[j]||0;
            });
            // Draw subtle 95th-percentile reference line(s) on the main traffic chart.
            if (name === 'main') {
                const drawP95 = (val, label, sign) => {
                    if (!Number.isFinite(Number(val)) || Number(val) <= 0) return;
                    const y = yAt(sign * Number(val));
                    if (y < yTop + 4 || y > h - yBottom - 4) return;
                    ctx.save && ctx.save();
                    ctx.setLineDash([6, 4]);
                    ctx.strokeStyle = '#d97706';
                    ctx.lineWidth = 1.2;
                    ctx.beginPath(); ctx.moveTo(xLeft, y); ctx.lineTo(w - xRight, y); ctx.stroke();
                    ctx.setLineDash([]);
                    ctx.font = 'bold 10px sans-serif';
                    ctx.fillStyle = '#d97706';
                    ctx.textAlign = 'right';
                    ctx.fillText(label + ' ' + niceNumber(Number(val), data.unit), w - xRight - 4, y - 6);
                    ctx.restore && ctx.restore();
                };
                if (mirrored) {
                    drawP95(data.p95In, 'P95 In', 1);
                    drawP95(data.p95Out, 'P95 Out', -1);
                } else if (data.p95) {
                    drawP95(data.p95, 'P95', 1);
                }
            }
            if(dragStart>=0 && dragEnd>=0) {
                const x1=xAt(Math.min(dragStart,dragEnd),n,w),x2=xAt(Math.max(dragStart,dragEnd),n,w);
                ctx.fillStyle='rgba(36,134,237,0.16)';ctx.fillRect(x1,yTop,Math.max(2,x2-x1),pH);
                ctx.strokeStyle='#2486ed';ctx.strokeRect(x1,yTop,Math.max(2,x2-x1),pH);
            }
            if (hover>=0 && hover<n) {
                const x=xAt(hover,n,w);
                ctx.beginPath();ctx.setLineDash([4,4]);ctx.moveTo(x,yTop);ctx.lineTo(x,h-yBottom);ctx.strokeStyle='#7b8ba4';ctx.stroke();ctx.setLineDash([]);
            }
        }
        series.forEach((s,i)=>{
            const b=document.createElement('button');b.type='button';b.className='akv-legend-item';b.setAttribute('aria-pressed','true');
            if(typeof s.title==='string' && s.title!==''){b.setAttribute('data-akv-tip',s.title);b.setAttribute('aria-description',s.title);}
            const dot=document.createElement('span');
            const dotColor=s.colorVar ? ('var('+s.colorVar+', '+s.color+')') : s.color;
            dot.className=data.lines ? 'akv-line-key' : 'akv-dot';
            if(data.lines){
                dot.style.borderTopColor=dotColor;
                dot.style.borderTopStyle=s.dashed ? 'dashed' : 'solid';
            }else{
                dot.style.backgroundColor=dotColor;
            }
            b.appendChild(dot);
            b.appendChild(document.createTextNode(s.label));
            b.addEventListener('click',()=>{active[i]=!active[i];b.setAttribute('aria-pressed',String(active[i]));draw();});
            if(legend)legend.appendChild(b);
        });
        function pointerToIndex(e) {
            const rect=canvas.getBoundingClientRect();
            const ix=Math.round((e.clientX-rect.left-xLeft)/Math.max(1,rect.width-xLeft-xRight)*(data.labels.length-1));
            return Math.max(0,Math.min(data.labels.length-1,ix));
        }
        function navigateZoom(startIndex,endIndex) {
            if (!canZoom) return;
            const a=Math.min(Number(timestamps[startIndex]),Number(timestamps[endIndex]));
            const b=Math.max(Number(timestamps[startIndex]),Number(timestamps[endIndex]));
            const click=Math.abs(endIndex-startIndex)<2;
            // Click: center a ten-minute investigation, drag: use selected bounds.
            let start=click?a-300:a;
            let end=click?a+300:b;
            const current=Math.floor(Date.now()/1000);
            if(end>current)end=current;
            if(end-start<300)start=end-300;
            var maxSpan=Number(root.dataset.akvMaxSpan)||604800;
            var maxRet=Number(root.dataset.akvMaxRet)||691200;
            if(end-start>maxSpan)start=end-maxSpan;
            if(start<current-maxRet)start=current-maxRet;
            if(end-start<300 || end<=start)return;
            const url=new URL(root.dataset.akvBaseUrl,window.location.href);
            url.searchParams.set('start',String(Math.round(start)));
            url.searchParams.set('end',String(Math.round(end)));
            url.searchParams.set('section','traffic');
            window.location.assign(url.toString());
        }
        if(canZoom){
            canvas.addEventListener('pointerdown',function(e){
                if(e.button!==0 || e.pointerType==='touch')return;
                dragStart=pointerToIndex(e);dragEnd=dragStart;
                if(canvas.setPointerCapture)canvas.setPointerCapture(e.pointerId);
                draw();
            });
            canvas.addEventListener('pointermove',function(e){
                if(dragStart<0)return;dragEnd=pointerToIndex(e);draw();
            });
            canvas.addEventListener('pointerup',function(e){
                if(dragStart<0)return;
                const start=dragStart,end=pointerToIndex(e);
                dragStart=-1;dragEnd=-1;draw();navigateZoom(start,end);
            });
            canvas.addEventListener('pointercancel',function(){dragStart=-1;dragEnd=-1;draw();});
        }
        canvas.addEventListener('mousemove',function(e){
            const rect=canvas.getBoundingClientRect(),w=rect.width;
            hover=pointerToIndex(e);
            const lines=[formatLabel(data.labels[hover], true)];
            series.forEach((s,i)=>{
                if(!active[i])return;
                const value=s.values[hover];
                lines.push(s.label+': '+(s.lineOnly && value==null ? 'Unavailable' : niceNumber(value||0,data.unit)));
            });
            tooltip.textContent=lines.join('\n');tooltip.style.display='block';
            tooltip.style.left=Math.min(w-190,Math.max(10,e.clientX-rect.left+12))+'px';
            tooltip.style.top=Math.max(8,e.clientY-rect.top-60)+'px';
            draw();
        });
        canvas.addEventListener('mouseleave',()=>{hover=-1;tooltip.style.display='none';draw();});
        if('ResizeObserver' in window){new ResizeObserver(()=>draw()).observe(container);}else{window.addEventListener('resize',draw);}
        if('MutationObserver' in window && document.documentElement){new MutationObserver(()=>draw()).observe(document.documentElement,{attributes:true,attributeFilter:['class']});}
        if(Array.isArray(redrawHooks))redrawHooks.push(draw);
        draw();
    }
    function donutFor(root,items) {
        const container=root.querySelector('[data-akv-donut]');if(!container || !Array.isArray(items) || !items.length)return;
        const canvas=container.querySelector('canvas');
        const legend=root.querySelector('[data-akv-donut-legend]');
        const safe=items.filter(it=>finite(it.value)>0).slice(0,8);
        const total=safe.reduce((s,x)=>s+finite(x.value),0);if(!total)return;
        const exploded=new Set();
        const anim=safe.map(()=>0);
        let focusIdx=-1;
        let hoverIdx=-1;
        let rafId=null;
        const slices=[];
        let cursor=0;
        safe.forEach((item,i)=>{
            const sweep=2*Math.PI*finite(item.value)/total;
            const start=-Math.PI/2+cursor;
            slices.push({
                index:i, item, value:finite(item.value),
                pct:(100*finite(item.value)/total),
                relStart:cursor, relEnd:cursor+sweep,
                start, end:start+sweep, mid:start+sweep/2,
                color:colors[i%colors.length]
            });
            cursor+=sweep;
        });
        function metrics(){
            const bounds=canvas.getBoundingClientRect();
            const rawW=bounds.width||240, rawH=bounds.height||240;
            const size=Math.max(160,Math.round(Math.min(rawW,rawH)));
            return {size, cx:size/2, cy:size/2, rOuter:size*0.33, rInner:size*0.33*0.60, explodePx:Math.max(9,size*0.055)};
        }
        const legendRows=[];
        function syncLegend(){
            legendRows.forEach((row,i)=>{
                if(row.classList)row.classList.toggle('is-selected', exploded.has(i));
            });
        }
        function draw(){
            const th=theme(canvas);
            const {size,cx,cy,rOuter,rInner,explodePx}=metrics();
            const dpr=Math.min(2,window.devicePixelRatio||1);
            canvas.width=Math.round(size*dpr); canvas.height=Math.round(size*dpr);
            const ctx=canvas.getContext('2d');
            ctx.setTransform(dpr,0,0,dpr,0,0);
            ctx.clearRect(0,0,size,size);
            slices.forEach((s,i)=>{
                const offset=explodePx*anim[i];
                const sx=cx+Math.cos(s.mid)*offset;
                const sy=cy+Math.sin(s.mid)*offset;
                const isHover=i===hoverIdx;
                ctx.beginPath();
                ctx.arc(sx,sy,isHover?rOuter+2.5:rOuter,s.start,s.end);
                ctx.arc(sx,sy,rInner,s.end,s.start,true);
                ctx.closePath();
                ctx.fillStyle=s.color;
                ctx.fill();
                ctx.strokeStyle=isHover?th.ink:th.surface;
                ctx.lineWidth=isHover?2:1.5;
                ctx.stroke();
            });
            slices.forEach((s,i)=>{
                if(anim[i]<0.5)return;
                const labelR=rOuter+explodePx*anim[i]+15;
                const lx=Math.min(size-22,Math.max(22,cx+Math.cos(s.mid)*labelR));
                const ly=Math.min(size-10,Math.max(10,cy+Math.sin(s.mid)*labelR));
                const pctText=s.pct.toFixed(1)+'%';
                ctx.font='bold 11px sans-serif';
                ctx.textAlign='center';
                ctx.textBaseline='middle';
                ctx.lineWidth=3;
                ctx.strokeStyle=th.surface;
                ctx.strokeText(pctText,lx,ly);
                ctx.fillStyle=th.ink;
                ctx.fillText(pctText,lx,ly);
            });
            const activeSlice=focusIdx>=0 && exploded.has(focusIdx) ? slices[focusIdx] : null;
            const centerTop=activeSlice ? niceNumber(activeSlice.value,'l3bps') : niceNumber(total,'l3bps');
            const centerSub=activeSlice
                ? (activeSlice.item.displayLabel ? String(activeSlice.item.displayLabel) : String(activeSlice.item.label)+(activeSlice.item.service?' ('+String(activeSlice.item.service)+')':''))
                : 'ranked flows';
            ctx.textAlign='center';
            ctx.textBaseline='middle';
            ctx.fillStyle=th.ink;
            ctx.font='bold 14px sans-serif';
            ctx.fillText(centerTop,cx,cy-6);
            ctx.fillStyle=th.muted;
            ctx.font='10px sans-serif';
            const shortSub=centerSub.length>18 ? centerSub.slice(0,17)+'…' : centerSub;
            ctx.fillText(shortSub,cx,cy+10);
        }
        function animate(){
            if(typeof requestAnimationFrame!=='function'){
                slices.forEach((_,i)=>{ anim[i]=exploded.has(i)?1:0; });
                draw();
                return;
            }
            if(rafId!==null)cancelAnimationFrame(rafId);
            const step=()=>{
                let moving=false;
                for(let i=0;i<anim.length;i++){
                    const target=exploded.has(i)?1:0;
                    const diff=target-anim[i];
                    if(Math.abs(diff)<0.02){ anim[i]=target; }
                    else { anim[i]+=diff*0.28; moving=true; }
                }
                draw();
                rafId=moving ? requestAnimationFrame(step) : null;
            };
            rafId=requestAnimationFrame(step);
        }
        function hitSlice(e){
            const rect=canvas.getBoundingClientRect();
            const px=e.clientX-rect.left, py=e.clientY-rect.top;
            const {cx,cy,rOuter,rInner,explodePx}=metrics();
            for(let i=0;i<slices.length;i++){
                const s=slices[i];
                const offset=explodePx*anim[i];
                const dx=px-(cx+Math.cos(s.mid)*offset);
                const dy=py-(cy+Math.sin(s.mid)*offset);
                const dist=Math.hypot(dx,dy);
                if(dist>=rInner && dist<=rOuter){
                    const rel=(Math.atan2(dy,dx)+Math.PI/2+Math.PI*2)%(Math.PI*2);
                    if(rel>=s.relStart && rel<=s.relEnd)return i;
                }
            }
            if(Math.hypot(px-cx,py-cy)<rInner)return -2;
            return -1;
        }
        function toggleSlice(idx){
            if(idx<0 || idx>=slices.length)return;
            if(exploded.has(idx)){
                exploded.delete(idx);
                const remaining=Array.from(exploded);
                focusIdx=remaining.length ? remaining[remaining.length-1] : -1;
            }else{
                exploded.add(idx);
                focusIdx=idx;
            }
            syncLegend();
            animate();
        }
        canvas.addEventListener('mousemove',function(e){
            const hit=hitSlice(e);
            if(canvas.style)canvas.style.cursor=(hit>=0 || (hit===-2 && exploded.size>0)) ? 'pointer' : 'default';
            const nextHover=hit>=0 ? hit : -1;
            if(nextHover!==hoverIdx){
                hoverIdx=nextHover;
                if(hoverIdx>=0){
                    const s=slices[hoverIdx];
                    const lbl=s.item.displayLabel ? String(s.item.displayLabel) : String(s.item.label)+(s.item.service?' ('+String(s.item.service)+')':'');
                    const srcNote=(typeof s.item.tooltip==='string' && s.item.tooltip!=='') ? ' · '+s.item.tooltip : '';
                    canvas.title=lbl+' — '+niceNumber(s.value,'l3bps')+' ('+s.pct.toFixed(1)+'%)'+srcNote+' · Click to pop out';
                }else{
                    canvas.title='';
                }
                draw();
            }
        });
        canvas.addEventListener('mouseleave',function(){
            if(hoverIdx!==-1){ hoverIdx=-1; canvas.title=''; draw(); }
        });
        canvas.addEventListener('click',function(e){
            const hit=hitSlice(e);
            if(hit===-2 && exploded.size>0){
                exploded.clear(); focusIdx=-1; syncLegend(); animate();
                return;
            }
            if(hit>=0){ toggleSlice(hit); }
        });
        safe.forEach((item,i)=>{
            const row=document.createElement('div');row.className='akv-row';
            const left=document.createElement('span');
            const dotBtn=document.createElement('button');
            dotBtn.type='button';dotBtn.className='akv-donut-dot-btn';
            dotBtn.title='Pop out '+String(item.label)+' slice';
            dotBtn.setAttribute('aria-label','Toggle '+String(item.label)+' slice pop-out');
            const dot=document.createElement('span');dot.className='akv-dot';dot.style.backgroundColor=colors[i%colors.length];
            dotBtn.appendChild(dot);
            dotBtn.addEventListener('click',()=>toggleSlice(i));
            left.appendChild(dotBtn);
            const text=item.displayLabel ? String(item.displayLabel) : String(item.label)+(item.service ? ' ('+String(item.service)+')' : '');
            const tip=(typeof item.tooltip==='string' && item.tooltip!=='') ? item.tooltip : '';
            if(typeof item.url==='string' && item.url!==''){
                const a=document.createElement('a');a.className='akv-donut-link';a.setAttribute('data-akv-filter-link','');a.href=item.url;a.textContent=text;
                if(tip!==''){a.setAttribute('data-akv-tip',tip);a.setAttribute('aria-description',tip);}
                left.appendChild(a);
            }else{
                const lblSpan=document.createElement('span');lblSpan.textContent=text;
                if(tip!==''){lblSpan.setAttribute('tabindex','0');lblSpan.setAttribute('data-akv-tip',tip);lblSpan.setAttribute('aria-description',tip);}
                left.appendChild(lblSpan);
            }
            if(item.canName && item.namePort){
                const nBtn=document.createElement('button');
                nBtn.type='button';
                nBtn.className='akv-name-port-btn';
                nBtn.setAttribute('data-akv-name-port','');
                nBtn.setAttribute('data-proto',String(item.nameProto||''));
                nBtn.setAttribute('data-port',String(item.namePort));
                nBtn.setAttribute('aria-label','Name port '+String(item.namePort)+' in Settings');
                nBtn.textContent='Name this port';
                left.appendChild(nBtn);
            }
            const right=document.createElement('strong');right.textContent=(100*finite(item.value)/total).toFixed(1)+'%';
            row.appendChild(left);row.appendChild(right);
            legendRows.push(row);
            if(legend)legend.appendChild(row);
        });
        if('ResizeObserver' in window){new ResizeObserver(draw).observe(container);}
        if('MutationObserver' in window && document.documentElement){new MutationObserver(draw).observe(document.documentElement,{attributes:true,attributeFilter:['class']});}
        draw();
    }
    roots.forEach(root=>{
        root.dataset.akvInitialized='true';
        const tabs=Array.from(root.querySelectorAll('[data-akv-tab]'));
        const sections=Array.from(root.querySelectorAll('[data-akv-section]'));
        function syncLinksForSection(section) {
            const rewrite = function(link){
                if(!link || typeof link.href!=='string')return;
                try{
                    const target=new URL(link.href,window.location.href);
                    if(section==='traffic')target.searchParams.delete('section');
                    else target.searchParams.set('section',section);
                    link.href=target.toString();
                }catch(e){/* preserve link if a browser cannot parse it */}
            };
            root.querySelectorAll('a[data-akv-filter-link]').forEach(rewrite);
            const deviceTab=typeof root.closest==='function' ? root.closest('[data-akv-device-tab]') : null;
            if(deviceTab && typeof deviceTab.querySelectorAll==='function'){
                deviceTab.querySelectorAll('a[data-akv-sync-section]').forEach(rewrite);
            }
        }
        function activate(section) {
            if(!['traffic','charts','talkers','flows','health','sankey'].includes(section))section='traffic';
            if(tabs.length){
                const deviceTab=typeof root.closest==='function' ? root.closest('[data-akv-device-tab]') : null;
                if(deviceTab && typeof deviceTab.querySelectorAll==='function'){
                    deviceTab.querySelectorAll('[data-akv-current-section]').forEach(field=>{field.value=section;});
                }
            }
            tabs.forEach(tab=>{
                tab.setAttribute('aria-selected',String(tab.dataset.akvTab===section));
            });
            const matchSection = section === 'charts' ? 'traffic' : section;
            sections.forEach(node=>{
                node.hidden = !String(node.dataset.akvSection||'').split(' ').includes(matchSection);
            });
            if('Event' in window)window.dispatchEvent(new Event('resize'));
        }
        tabs.forEach(tab=>tab.addEventListener('click',function(){
            const section=tab.dataset.akvTab;
            if(section==='sankey' && root.dataset.akvSankeyLoaded!=='true' && root.dataset.akvBaseUrl){
                const url=new URL(root.dataset.akvBaseUrl,window.location.href);
                url.searchParams.set('section','sankey');
                url.searchParams.set('sankey_view','ports');
                window.location.assign(url.toString());
                return;
            }
            activate(section);
            if(window.location && window.location.href){
                syncLinksForSection(section);
            }
            if(window.history && window.history.replaceState) {
                const url=new URL(window.location.href);
                if(section==='traffic')url.searchParams.delete('section');
                else url.searchParams.set('section',section);
                window.history.replaceState(null,'',url.toString());
                // Update navigation URL used by click-to-zoom without losing filters.
                if(root.dataset.akvBaseUrl){const base=new URL(root.dataset.akvBaseUrl,window.location.href);
                    if(section==='traffic')base.searchParams.delete('section');
                    else base.searchParams.set('section',section);
                    root.dataset.akvBaseUrl=base.toString();}
            }
        }));
        activate(root.dataset.akvInitialSection||'traffic');
        if(tabs.length && window.location && window.location.href){
            syncLinksForSection(root.dataset.akvInitialSection||'traffic');
        }
        const copyButton=root.querySelector('[data-akv-copy]');
        if(copyButton){copyButton.addEventListener('click',async function(){
            const input=root.querySelector('.akv-query-preview');if(!input)return;
            try{
                if(navigator.clipboard && navigator.clipboard.writeText){
                    await navigator.clipboard.writeText(input.value);
                    copyButton.textContent='Copied';
                }else{input.focus();input.select();copyButton.textContent='Selected — press Ctrl+C';}
            }catch(e){input.focus();input.select();copyButton.textContent='Selected — press Ctrl+C';}
        });}

        const redrawHooks = [];
        const tzBtn = root.querySelector('[data-akv-tz-toggle]');
        if (tzBtn) {
            const syncTz = () => {
                tzBtn.textContent = tzMode === 'local' ? 'Time: Local' : 'Time: UTC';
                tzBtn.setAttribute('aria-pressed', String(tzMode === 'local'));
            };
            syncTz();
            tzBtn.addEventListener('click', function () {
                tzMode = tzMode === 'local' ? 'utc' : 'local';
                try { if (typeof localStorage !== 'undefined') localStorage.setItem('akv_tz_mode', tzMode); } catch (e) {}
                syncTz();
                redrawHooks.forEach(fn => fn());
            });
        }
        const mirrorBtn = root.querySelector('[data-akv-mirror-toggle]');
        if (mirrorBtn) {
            const syncMirror = () => {
                mirrorBtn.textContent = mirrorMode ? 'Mirrored In/Out ✓' : 'Mirror In/Out';
                mirrorBtn.setAttribute('aria-pressed', String(mirrorMode));
            };
            syncMirror();
            mirrorBtn.addEventListener('click', function () {
                mirrorMode = !mirrorMode;
                try { if (typeof localStorage !== 'undefined') localStorage.setItem('akv_mirror_mode', mirrorMode ? '1' : '0'); } catch (e) {}
                syncMirror();
                redrawHooks.forEach(fn => fn());
            });
        }
        const refreshNowBtn = root.querySelector('[data-akv-refresh-now]');
        if (refreshNowBtn) {
            refreshNowBtn.addEventListener('click', function () {
                if (window.location && typeof window.location.reload === 'function') window.location.reload();
            });
        }
        const refreshSelect = root.querySelector('[data-akv-refresh]');
        const refreshBadge = root.querySelector('[data-akv-refresh-countdown]');
        if (refreshSelect) {
            const storageKey = 'akv_refresh_' + (refreshSelect.dataset.akvDeviceId || '0');
            let timerId = null;
            let remaining = 0;
            let chartHovered = false;
            root.querySelectorAll('.akv-chart-wrap, .akv-donut-wrap, .akv-sankey-frame').forEach(el => {
                if (typeof el.addEventListener === 'function') {
                    el.addEventListener('mouseenter', () => { chartHovered = true; });
                    el.addEventListener('mouseleave', () => { chartHovered = false; });
                }
            });
            const isTyping = () => {
                const active = document.activeElement;
                if (!active || !active.tagName) return false;
                const tag = String(active.tagName).toUpperCase();
                return tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || !!active.isContentEditable;
            };
            const renderCountdown = (paused) => {
                if (!refreshBadge) return;
                if (remaining <= 0) {
                    refreshBadge.hidden = true;
                    refreshBadge.textContent = '';
                    return;
                }
                refreshBadge.hidden = false;
                refreshBadge.textContent = paused ? 'paused' : (remaining + 's');
            };
            const applyRefresh = (seconds) => {
                if (timerId !== null) { clearInterval(timerId); timerId = null; }
                const secs = [60, 300].includes(Number(seconds)) ? Number(seconds) : 0;
                refreshSelect.value = String(secs);
                remaining = secs;
                renderCountdown(false);
                if (secs > 0 && typeof setInterval === 'function') {
                    timerId = setInterval(() => {
                        if (typeof document.hidden === 'boolean' && document.hidden) return;
                        if (chartHovered || isTyping()) {
                            renderCountdown(true);
                            return;
                        }
                        remaining--;
                        renderCountdown(false);
                        if (remaining <= 0) {
                            clearInterval(timerId);
                            timerId = null;
                            if (window.location && typeof window.location.reload === 'function') window.location.reload();
                        }
                    }, 1000);
                }
            };
            try {
                if (typeof sessionStorage !== 'undefined') {
                    const saved = sessionStorage.getItem(storageKey);
                    if (saved) applyRefresh(Number(saved));
                }
            } catch (e) {}
            refreshSelect.addEventListener('change', function () {
                const secs = Number(refreshSelect.value) || 0;
                try { if (typeof sessionStorage !== 'undefined') sessionStorage.setItem(storageKey, String(secs)); } catch (e) {}
                applyRefresh(secs);
            });
        }
        // Keyboard shortcuts on the Device tab: 1-5 switch sub-tabs, [ / ] step window, r reloads.
        if (tabs.length && typeof document.addEventListener === 'function' && !window.__akvShortcutsBound) {
            window.__akvShortcutsBound = true;
            document.addEventListener('keydown', function (e) {
                if (e.ctrlKey || e.metaKey || e.altKey) return;
                const active = document.activeElement;
                if (active && active.tagName) {
                    const tag = String(active.tagName).toUpperCase();
                    if (tag === 'INPUT' || tag === 'TEXTAREA' || tag === 'SELECT' || active.isContentEditable) return;
                }
                if (e.key >= '1' && e.key <= '5') {
                    // Option A hides the Classic .akv-nav tabs; skip 1-5 so shortcuts cannot desync outer tabs or Copy link.
                    if (root.dataset.akvLayout === 'option_a') return;
                    const targetTab = tabs[Number(e.key) - 1];
                    if (targetTab && typeof targetTab.click === 'function') { e.preventDefault(); targetTab.click(); }
                } else if (e.key === '[' || e.key === ']') {
                    const deviceTab = typeof root.closest === 'function' ? root.closest('[data-akv-device-tab]') : null;
                    const sel = e.key === '[' ? 'a[data-akv-step-prev]' : 'a[data-akv-step-next]';
                    const stepLink = deviceTab && typeof deviceTab.querySelector === 'function' ? deviceTab.querySelector(sel) : null;
                    if (stepLink && stepLink.href && window.location && typeof window.location.assign === 'function') {
                        e.preventDefault();
                        window.location.assign(stepLink.href);
                    }
                } else if (e.key === 'r' && window.location && typeof window.location.reload === 'function') {
                    e.preventDefault();
                    window.location.reload();
                }
            });
        }

        // "Who talks to whom" By source / By destination switch (zero reload, keyboard accessible, URL-synced).
        const whoTabs = Array.from(root.querySelectorAll('[data-akv-who-by]'));
        const whoPanels = Array.from(root.querySelectorAll('[data-akv-who-panel]'));
        if (whoTabs.length && whoPanels.length) {
            const syncWhoBy = function (chosen) {
                const deviceTab = typeof root.closest === 'function' ? root.closest('[data-akv-device-tab]') : null;
                const syncInput = function (field) {
                    if (!field) return;
                    if (chosen === 'destination') {
                        field.value = 'destination';
                        field.disabled = false;
                    } else {
                        field.value = '';
                        field.disabled = true;
                    }
                };
                root.querySelectorAll('[data-akv-current-who-by]').forEach(syncInput);
                if (deviceTab && typeof deviceTab.querySelectorAll === 'function') {
                    deviceTab.querySelectorAll('[data-akv-current-who-by]').forEach(syncInput);
                }
                if (window.location && window.location.href) {
                    const rewriteLink = function (link) {
                        if (!link || typeof link.href !== 'string') return;
                        try {
                            const target = new URL(link.href, window.location.href);
                            if (chosen === 'destination') target.searchParams.set('who_by', 'destination');
                            else target.searchParams.delete('who_by');
                            link.href = target.toString();
                        } catch (e) { /* preserve link */ }
                    };
                    root.querySelectorAll('a[data-akv-filter-link], a[data-akv-who-more-link]').forEach(rewriteLink);
                    if (deviceTab && typeof deviceTab.querySelectorAll === 'function') {
                        deviceTab.querySelectorAll('a[data-akv-sync-section]').forEach(rewriteLink);
                    }
                    try {
                        if (root.dataset.akvBaseUrl) {
                            const base = new URL(root.dataset.akvBaseUrl, window.location.href);
                            if (chosen === 'destination') base.searchParams.set('who_by', 'destination');
                            else base.searchParams.delete('who_by');
                            root.dataset.akvBaseUrl = base.toString();
                        }
                    } catch (e) { /* preserve base URL */ }
                }
            };
            const setWhoBy = function (mode, syncUrl) {
                const chosen = mode === 'destination' ? 'destination' : 'source';
                whoTabs.forEach(function (btn) {
                    const active = btn.dataset.akvWhoBy === chosen;
                    btn.setAttribute('aria-selected', String(active));
                    btn.tabIndex = active ? 0 : -1;
                });
                whoPanels.forEach(function (panelEl) {
                    panelEl.hidden = panelEl.dataset.akvWhoPanel !== chosen;
                });
                syncWhoBy(chosen);
                if (syncUrl && window.history && window.history.replaceState && window.location && window.location.href) {
                    try {
                        const url = new URL(window.location.href);
                        if (chosen === 'destination') {
                            url.searchParams.set('who_by', 'destination');
                        } else {
                            url.searchParams.delete('who_by');
                        }
                        window.history.replaceState(null, '', url.toString());
                    } catch (e) { /* preserve URL if unparseable */ }
                }
            };
            whoTabs.forEach(function (btn, idx) {
                btn.addEventListener('click', function () {
                    setWhoBy(btn.dataset.akvWhoBy, true);
                });
                btn.addEventListener('keydown', function (ev) {
                    let targetIdx = null;
                    if (ev.key === 'ArrowRight' || ev.key === 'ArrowDown') {
                        targetIdx = (idx + 1) % whoTabs.length;
                    } else if (ev.key === 'ArrowLeft' || ev.key === 'ArrowUp') {
                        targetIdx = (idx - 1 + whoTabs.length) % whoTabs.length;
                    } else if (ev.key === 'Home') {
                        targetIdx = 0;
                    } else if (ev.key === 'End') {
                        targetIdx = whoTabs.length - 1;
                    } else if (ev.key === 'Enter' || ev.key === ' ') {
                        ev.preventDefault();
                        setWhoBy(btn.dataset.akvWhoBy, true);
                        return;
                    }
                    if (targetIdx !== null && whoTabs[targetIdx]) {
                        ev.preventDefault();
                        whoTabs[targetIdx].focus();
                        setWhoBy(whoTabs[targetIdx].dataset.akvWhoBy, true);
                    }
                });
            });
        }

        // Inline port search filter inside Port health tab picker.
        const healthPortFilter = root.querySelector('[data-akv-health-port-filter]');
        const healthPortSelect = root.querySelector('[data-akv-health-port-select]');
        if (healthPortFilter && healthPortSelect && healthPortSelect.options) {
            const origOpts = Array.from(healthPortSelect.options).map(o => ({ value: o.value, text: o.text }));
            healthPortFilter.addEventListener('input', function () {
                const needle = String(healthPortFilter.value || '').trim().toLowerCase();
                const current = healthPortSelect.value;
                healthPortSelect.innerHTML = '';
                origOpts.forEach((opt, idx) => {
                    if (idx === 0 || needle === '' || opt.text.toLowerCase().includes(needle)) {
                        const el = document.createElement('option');
                        el.value = opt.value;
                        el.textContent = opt.text;
                        if (opt.value === current) el.selected = true;
                        healthPortSelect.appendChild(el);
                    }
                });
            });
        }

        try {
            const data=JSON.parse(root.querySelector('.akv-chart-payload').textContent);
            chartFor(root,'main',data.main,false,redrawHooks);
            chartFor(root,'hosts',data.hosts,true,redrawHooks);
            chartFor(root,'ports',data.ports,true,redrawHooks);
            chartFor(root,'rankings',data.rankings,true,redrawHooks);
            chartFor(root,'member_in',data.member_in,false,redrawHooks);
            chartFor(root,'member_out',data.member_out,false,redrawHooks);
            chartFor(root,'history_in',data.in,false,redrawHooks);
            chartFor(root,'history_out',data.out,false,redrawHooks);
            chartFor(root,'exporter_health',data.exporterHealth,false,redrawHooks);
            donutFor(root,data.donut);
        } catch(err) { /* charts are optional; do not break the LibreNMS page */ }
    });
})();
</script>
