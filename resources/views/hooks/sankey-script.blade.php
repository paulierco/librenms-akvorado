<script>
(function () {
    'use strict';
    // Self-contained vector renderer: no external JavaScript or CDN. Values are
    // installed as text nodes (never inserted as HTML) and queries are server scoped.
    const ns='http://www.w3.org/2000/svg';
    const palette=['#198bca','#e96570','#28a486','#9469db','#e79e38','#2973e1','#d76fa9','#62a448','#14adc8','#bc7064','#657fcb','#c68b29'];
    // SVG fills are hardcoded, so dark mode must supply its own inks and halo stroke.
    // Read them from the panel's CSS variables (dark overrides live in panel.blade.php).
    function svgTheme(root) {
        const v = getComputedStyle(root);
        const pick = (name, fallback) => {
            const value = v.getPropertyValue(name).trim();
            return value === '' ? fallback : value;
        };
        return {
            heading: pick('--akv-ink', '#42556e'),
            label: pick('--akv-ink', '#26374c'),
            halo: pick('--akv-card-bg', '#f8fafc'),
            edge: pick('--akv-card-bg', '#ffffff')
        };
    }
    function svgEl(tag,attributes,text){
        const item=document.createElementNS(ns,tag);
        Object.entries(attributes||{}).forEach(([name,value])=>item.setAttribute(name,String(value)));
        if(text!==undefined)item.textContent=String(text);
        return item;
    }
    function bps(n){
        return n>=1e12?(n/1e12).toFixed(2)+' Tbps':n>=1e9?(n/1e9).toFixed(2)+' Gbps':n>=1e6?(n/1e6).toFixed(2)+' Mbps':n>=1e3?(n/1e3).toFixed(1)+' Kbps':n.toFixed(0)+' bps';
    }
    function validAddress(value){
        return /^\d{1,3}(?:\.\d{1,3}){3}$/.test(value) || (/^[0-9a-f:.]+$/i.test(value) && value.includes(':'));
    }
    function action(dimension,value,ports){
        // Placeholders must never become drill targets: the unresolved-interface label and
        // Akvorado's Other remainder are aggregates, not clickable identities.
        if(!value || value==='Other' || value==='source port unknown' || value==='destination port unknown')return null;
        if(dimension==='SrcAddr' && validAddress(value))return ['src',value];
        if(dimension==='DstAddr' && validAddress(value))return ['dst',value];
        if(dimension==='DstPort'){
            // Akvorado labels known ports as "443/https"; only the number is a filter value.
            const port=/^(\d{1,5})(?:\/\S{1,64})?$/.exec(value);
            return port && Number(port[1])<=65535?['dst_port',String(Number(port[1]))]:null;
        }
        if((dimension==='InIfName' || dimension==='OutIfName') && Object.prototype.hasOwnProperty.call(ports,value) && Number.isSafeInteger(Number(ports[value])) && Number(ports[value])>0)return ['port',String(ports[value])];
        return null;
    }
    function truncate(value,length){return value.length<=length?value:value.slice(0,length-1)+'…';}
    function render(root,raw){
        const t=svgTheme(root);
        const frame=root.querySelector('[data-akv-sankey]');if(!frame || !raw || !raw.diagram)return;
        const diagram=raw.diagram, ports=raw.ports||{}, portLabels=raw.portLabels||{};
        function displayFor(dim,name){
            if((dim==='DstPort' || dim==='SrcPort') && Object.prototype.hasOwnProperty.call(portLabels,name) && portLabels[name] && portLabels[name].display){
                return String(portLabels[name].display);
            }
            return name;
        }
        function tooltipFor(dim,name){
            if((dim==='DstPort' || dim==='SrcPort') && Object.prototype.hasOwnProperty.call(portLabels,name) && portLabels[name] && portLabels[name].tooltip){
                return ' · '+String(portLabels[name].tooltip);
            }
            return '';
        }
        const dimensions=Array.isArray(diagram.dimensions)?diagram.dimensions:[];
        const rows=Array.isArray(diagram.rows)?diagram.rows:[];
        const stages=dimensions.length;
        if(stages<2 || stages>4 || rows.length===0)return;
        const layers=dimensions.map(()=>new Map());
        const links=new Map();
        let total=0;
        rows.slice(0,40).forEach(row=>{
            const w=Number(row.bps),values=row.values;
            if(!Number.isFinite(w)||w<=0||w>1e16||!Array.isArray(values)||values.length!==stages)return;
            total+=w;
            for(let i=0;i<stages;i++){
                const name=String(values[i]).slice(0,120);
                if(!layers[i].has(name))layers[i].set(name,{name,weight:0,index:i});
                layers[i].get(name).weight+=w;
            }
            for(let i=0;i<stages-1;i++){
                const from=String(values[i]).slice(0,120),to=String(values[i+1]).slice(0,120);
                const key=JSON.stringify([i,from,to]);
                if(!links.has(key))links.set(key,{stage:i,from,to,weight:0});
                links.get(key).weight+=w;
            }
        });
        if(total<=0)return;
        const maxNodes=Math.max(...layers.map(col=>col.size));
        const top=50,bottom=28,gap=22,nodeW=14,minNodeH=14;
        const W=1150,H=Math.max(480,Math.min(1020,Math.round(maxNodes*(minNodeH+gap+14)+top+bottom+40)));
        const svg=frame.querySelector('svg');svg.replaceChildren();
        svg.setAttribute('viewBox','0 0 '+W+' '+H);
        const series=layers.map(layer=>Array.from(layer.values()).sort((a,b)=>b.weight-a.weight||a.name.localeCompare(b.name)));
        const availH=H-top-bottom;
        function stageScale(nodes){
            const usable=Math.max(40,availH-Math.max(0,nodes.length-1)*gap);
            let s=usable/total;
            for(let iter=0;iter<6;iter++){
                let fixedH=0,flexWeight=0;
                nodes.forEach(n=>{
                    if(n.weight*s<minNodeH)fixedH+=minNodeH;
                    else flexWeight+=n.weight;
                });
                if(flexWeight<=0)return 0.00000000000001;
                const rem=usable-fixedH;
                if(rem<=0)return 0.00000000000001;
                s=Math.max(0.00000000000001,rem/flexWeight);
            }
            return s;
        }
        const scale=Math.max(0.00000000000001,Math.min(...series.map(stageScale)));
        const stageX=i=>25+i*(W-75)/(stages-1);
        const lookup=layers.map(()=>new Map());
        series.forEach((nodes,stage)=>{
            nodes.forEach(node=>{
                node.rawHeight=node.weight*scale;
                node.height=Math.max(minNodeH,node.rawHeight);
            });
            const occupied=nodes.reduce((sum,node)=>sum+node.height,0)+Math.max(0,nodes.length-1)*gap;
            let current=top+Math.max(0,(availH-occupied)/2);
            nodes.forEach((node,j)=>{
                node.y=current;node.x=stageX(stage);
                node.leftUsed=0;node.rightUsed=0;
                node.leftTotal=0;node.rightTotal=0;
                node.color=palette[(j+stage*3)%palette.length];
                lookup[stage].set(node.name,node);
                current+=node.height+gap;
            });
            const headingX = stage === stages - 1 ? stageX(stage) + nodeW : (stage > 0 ? stageX(stage) + nodeW / 2 : stageX(stage));
            const headingAnchor = stage === stages - 1 ? 'end' : (stage > 0 ? 'middle' : 'start');
            svg.appendChild(svgEl('text',{x:headingX,y:24,'font-size':13,'font-weight':700,'text-anchor':headingAnchor,fill:t.heading},dimensions[stage]));
        });
        const under=svgEl('g',{'fill-opacity':'.42'});
        const edges=Array.from(links.values()).sort((a,b)=>a.stage-b.stage || series[a.stage].findIndex(n=>n.name===a.from)-series[b.stage].findIndex(n=>n.name===b.from) || b.weight-a.weight);
        // Pre-compute each edge's visual ribbon thickness so thin flows sit vertically centered inside relaxed node bars.
        edges.forEach(edge=>{
            const from=lookup[edge.stage].get(edge.from),to=lookup[edge.stage+1].get(edge.to);
            if(!from||!to)return;
            edge.thickness=Math.max(1.2,edge.weight*scale);
            from.rightTotal+=edge.thickness;
            to.leftTotal+=edge.thickness;
        });
        series.forEach(nodes=>nodes.forEach(node=>{
            node.rightFactor=node.rightTotal>node.height?(node.height/node.rightTotal):1;
            node.leftFactor=node.leftTotal>node.height?(node.height/node.leftTotal):1;
            node.rightUsed=Math.max(0,(node.height-node.rightTotal*node.rightFactor)/2);
            node.leftUsed=Math.max(0,(node.height-node.leftTotal*node.leftFactor)/2);
        }));
        const baseUrl=root.dataset.akvBaseUrl;
        function navigate(actions){
            if(!baseUrl || !actions.length)return;
            const url=new URL(baseUrl,window.location.href);
            url.searchParams.set('section','sankey');
            url.searchParams.set('sankey_view',String(root.dataset.akvSankeyView||'ports'));
            actions.forEach(([key,val])=>url.searchParams.set(key,val));
            window.location.assign(url.toString());
        }
        function interactive(element,actions,title){
            if(!baseUrl||!actions.length)return;
            element.style.cursor='pointer';element.setAttribute('role','link');element.setAttribute('tabindex','0');
            element.setAttribute('aria-label',title+' — filter investigation');
            element.addEventListener('click',()=>navigate(actions));
            element.addEventListener('keydown',e=>{if(e.key==='Enter' || e.key===' '){e.preventDefault();navigate(actions);}});
        }
        const ribbonRecords=[];
        edges.forEach(edge=>{
            const from=lookup[edge.stage].get(edge.from),to=lookup[edge.stage+1].get(edge.to);
            if(!from||!to)return;
            const tFrom=edge.thickness*from.rightFactor;
            const tTo=edge.thickness*to.leftFactor;
            const x1=from.x+nodeW,x2=to.x;
            const y1=from.y+from.rightUsed,y2=to.y+to.leftUsed;
            from.rightUsed+=tFrom;to.leftUsed+=tTo;
            const cx=x1+(x2-x1)*0.48;
            const path=`M${x1},${y1} C${cx},${y1} ${cx},${y2} ${x2},${y2} L${x2},${y2+tTo} C${cx},${y2+tTo} ${cx},${y1+tFrom} ${x1},${y1+tFrom} Z`;
            const ribbon=svgEl('path',{d:path,fill:from.color,stroke:'none'});
            const fromDisp=displayFor(dimensions[edge.stage],edge.from);
            const toDisp=displayFor(dimensions[edge.stage+1],edge.to);
            ribbon.appendChild(svgEl('title',{},fromDisp+' → '+toDisp+' · '+bps(edge.weight)));
            const actions=[action(dimensions[edge.stage],edge.from,ports),action(dimensions[edge.stage+1],edge.to,ports)].filter(Boolean);
            // One chart cannot select two different port IDs. A ribbon with
            // InIfName -> OutIfName defaults to its input endpoint; individual
            // node rectangles can still drill into either side.
            if(actions.length===2 && actions[0][0]==='port' && actions[1][0]==='port')actions.pop();
            interactive(ribbon,actions,fromDisp+' to '+toDisp);
            ribbon.addEventListener('mouseenter',()=>ribbon.setAttribute('fill-opacity','0.93'));
            ribbon.addEventListener('mouseleave',()=>ribbon.setAttribute('fill-opacity','0.42'));
            under.appendChild(ribbon);
            ribbonRecords.push({ribbon,stage:edge.stage,from:edge.from,to:edge.to});
        });
        svg.appendChild(under);
        const nodesGroup=svgEl('g');
        function highlightNode(stage,name){
            ribbonRecords.forEach(rec=>{
                const connected=(rec.stage===stage && rec.from===name) || (rec.stage===stage-1 && rec.to===name);
                rec.ribbon.setAttribute('fill-opacity',connected?'0.88':'0.12');
            });
        }
        function clearHighlight(){
            ribbonRecords.forEach(rec=>rec.ribbon.setAttribute('fill-opacity','0.42'));
        }
        series.forEach((nodes,stage)=>nodes.forEach(node=>{
            const g=svgEl('g');
            const y=node.y;
            const rect=svgEl('rect',{x:node.x,y,width:nodeW,height:node.height,rx:2.5,fill:node.color,stroke:t.edge,'stroke-width':.6});
            g.appendChild(rect);
            const isLast=stage===stages-1;
            const x=isLast?node.x-9:node.x+nodeW+9;
            const dispName=displayFor(dimensions[stage],node.name);
            const extraTip=tooltipFor(dimensions[stage],node.name);
            const label=svgEl('text',{x,y:y+node.height/2,'font-size':12,'font-weight':600,fill:t.label,'dominant-baseline':'middle','text-anchor':isLast?'end':'start',stroke:t.halo,'stroke-width':3,'paint-order':'stroke'},truncate(dispName,isLast?24:26));
            g.appendChild(label);
            g.appendChild(svgEl('title',{},dimensions[stage]+': '+dispName+' · '+bps(node.weight)+extraTip));
            interactive(g,[action(dimensions[stage],node.name,ports)].filter(Boolean),dimensions[stage]+' '+dispName);
            g.addEventListener('mouseenter',()=>highlightNode(stage,node.name));
            g.addEventListener('mouseleave',clearHighlight);
            nodesGroup.appendChild(g);
        }));
        svg.appendChild(nodesGroup);
    }
    document.querySelectorAll('.akv-viz').forEach(root=>{
        const container=root.querySelector('.akv-sankey-payload');if(!container)return;
        try { render(root,JSON.parse(container.textContent)); }
        catch(e){const frame=root.querySelector('[data-akv-sankey]');if(frame){frame.textContent='Unable to render Sankey visualization; ranked data remains available in the table below.';}}
    });
})();
</script>
