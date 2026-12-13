(() => {
    'use strict';
    const make=(tag,text='')=>{ const el=document.createElement(tag); el.textContent=text; return el; };
    const button=(text,fn)=>{ const b=make('button',text); b.type='button'; b.className='button'; b.onclick=fn; return b; };
    function chart(root,data) {
        root.replaceChildren();
        const heading=make('p',data.unit+' · '+({day:'diário',week:'semanal',month:'mensal'}[data.granularity])+
            ' · '+data.provider+(data.cached?' · em cache':''));
        const rows=data.points;
        const svg=document.createElementNS('http://www.w3.org/2000/svg','svg');
        svg.setAttribute('viewBox','0 0 520 230');
        svg.style.cssText='width:100%;height:auto;max-width:760px';
        svg.setAttribute('role','img');
        svg.setAttribute('aria-label',data.unit+' · '+data.query.terms.join(', '));
        const ceiling=data.scale==='relative-100'?100:Math.max(1,...rows.flatMap(r=>r.values).filter(v=>v!=null));
        function line(points,color,width=2) {
            if (!points.length) return;
            const el=document.createElementNS(svg.namespaceURI,'polyline');
            el.setAttribute('points',points.join(' '));
            el.setAttribute('stroke',color);
            el.setAttribute('stroke-width',String(width));
            el.setAttribute('fill','none');
            svg.append(el);
        }
        for (let n=0;n<5;n++) line(['10,'+(10+50*n),'510,'+(10+50*n)],'#c3c4c7',1);
        root.append(heading,svg,make('p',rows[0].date+' — '+rows.at(-1).date));
        data.query.terms.forEach((term,i)=>{
            const color=['#2271b1','#b32d2e','#8c6100','#714c91','#426479'][i];
            let points=[];
            const valid=[];
            rows.forEach((row,j)=>{
                const value=row.values[i];
                if (value==null) { line(points,color); points=[]; return; }
                valid.push(value);
                points.push((10+500*j/(rows.length-1))+','+(210-200*value/ceiling));
            });
            line(points,color);
            const legend=make('p',term+' · '+(valid.length?'Pico '+Math.max(...valid).toLocaleString('pt-BR'):'Sem amostras'));
            legend.style.cssText='padding-left:8px;border-left:4px solid '+color;
            root.append(legend);
        });
        const table=make('table'), summary=make('details'), header=make('tr');
        summary.append(make('summary','Ver valores e datas'));
        for (const label of ['Data',...data.query.terms]) header.append(make('th',label));
        table.append(header);
        for (const point of rows) {
            const tr=make('tr');
            for (const value of [point.date,...point.values]) tr.append(make('td',value==null?'—':String(value)));
            table.append(tr);
        }
        summary.style.cssText='max-height:220px;overflow:auto';
        summary.append(table);
        root.append(summary);
    }

    function attach({config,controls,root,region,period,inputs,link,modal=false}) {
        if (!config) return;
        const meta=config.dataset;
        const category=make('input');
        category.type='number'; category.min=0; category.max=99999; category.value='0';
        category.style.maxWidth='90px';
        const granularity=make('select');
        for (const [value,label] of [['auto','Automática'],['day','Diária'],['week','Semanal'],['month','Mensal']])
            granularity.add(new Option(label,value));
        const label=(text,input)=>{ const el=make('label',text+' '); el.append(input); return el; };
        const result=make('div'), status=make('p'), saved=make('select');
        status.setAttribute('role','status');
        saved.setAttribute('aria-label','Consultas salvas para esta página');
        saved.hidden=true;
        let request, revision=0, timer;
        const selected=()=>inputs.flatMap(i=>i.value.split(',')).map(t=>t.trim()).filter(Boolean);
        const payload=(operation,manual=false)=>{
            const body=new URLSearchParams({action:'sx_trends',post_id:meta.trendsId,nonce:meta.token,operation,
                region:region.value,period:period.value,category:category.value,granularity:granularity.value,manual:manual?'1':'0'});
            for (const term of selected()) body.append('terms[]',term);
            return body;
        };
        const post=async (body,signal)=>{
            const response=await fetch(meta.url,{method:'POST',credentials:'same-origin',body,signal});
            const json=await response.json();
            if (!json.success) throw Error(typeof json.data==='string'?json.data:'Atualize o editor e tente novamente.');
            return json.data;
        };
        const list=async (operation='list')=>{
            try {
                const history=await post(payload(operation));
                saved.replaceChildren(new Option('Consultas salvas',''));
                history.forEach((q,n)=>saved.add(new Option(q.terms.join(', ')+' · '+(q.region||'Mundo')+' · '+q.period,String(n))));
                saved.hidden=history.length===0;
                saved.onchange=()=>{
                    const q=history[saved.value];
                    if (!q) return;
                    inputs.forEach((input,i)=>{input.value=inputs.length===1?q.terms.join(', '):q.terms[i]||'';});
                    if (region.tagName==='SELECT' && ![...region.options].some(o=>o.value===q.region))
                        region.add(new Option(q.region,q.region));
                    region.value=q.region; period.value=q.period; category.value=q.category; granularity.value=q.granularity;
                    refresh();
                };
                if (operation==='save') status.textContent='Consulta salva.';
            } catch(e) { if (operation==='save') status.textContent=e.message; }
        };
        function cancel() {
            clearTimeout(timer);
            revision++;
            request?.abort();
        }
        async function compare(manual) {
            cancel();
            const n=revision;
            request=new AbortController();
            status.textContent='Consultando o provedor autorizado…';
            result.replaceChildren();
            try {
                if (period.value==='all' && meta.start!=='1') throw Error('O provedor selecionado não oferece dados desde 2004.');
                const data=await post(payload('compare',manual),request.signal);
                if (n!==revision || !config.isConnected || !root.isConnected) return;
                chart(result,data);
                status.textContent='A escala vale somente para esta consulta.';
            } catch(e) {
                if (n===revision && e.name!=='AbortError') status.textContent=e.message;
            }
        }
        function refresh() {
            cancel();
            result.replaceChildren();
            const terms=selected();
            if (terms.length) {
                const url=new URL('https://trends.google.com/trends/explore');
                url.search=new URLSearchParams({q:terms.join(','),date:period.value,geo:region.value,cat:category.value,hl:'pt-BR'});
                link.href=url.href;
            } else link.removeAttribute('href');
            if (!terms.length) {status.textContent='Informe pelo menos um termo.'; return;}
            if (terms.length>5) {status.textContent='Use até cinco termos.'; return;}
            if (meta.enabled!=='1') {status.textContent='Consulta automática inativa. O link externo continua disponível.'; return;}
            status.textContent=meta.auto==='1'?'A consulta enviará apenas os termos e as opções escolhidas.':'Use Consultar para enviar os termos ao provedor.';
            if (meta.auto==='1') timer=setTimeout(()=>compare(false),600);
        }
        controls.append(label('Categoria',category),' ',label('Granularidade',granularity),make('br'));
        if (meta.enabled==='1') controls.append(button('Consultar',()=>compare(true)),' ');
        controls.append(button('Salvar consulta',()=>list('save')),saved);
        root.prepend(status,result);
        const changed=()=>refresh();
        for (const item of [region,period,category,granularity,...inputs]) item.addEventListener('input',changed);
        for (const item of [region,period,granularity]) item.addEventListener('change',changed);
        if (modal) {
            root.closest('dialog')?.addEventListener('close',cancel,{once:true});
            root.querySelector('input[type=file]')?.addEventListener('change',()=>{cancel();result.replaceChildren();status.textContent='Dados locais do arquivo CSV.';});
        }
        list();
        refresh();
    }
    window.SeoMaxxingTrends={attach};
    const init=()=>document.querySelectorAll('.sx-trends-box').forEach(box=>{
        box.addEventListener('toggle',()=>{
            if (!box.open || box.dataset.bound) return;
            box.dataset.bound='1';
            const find=key=>box.querySelector('[data-'+key+']');
            attach({config:box,controls:find('controls'),root:find('chart'),inputs:[find('words')],
                region:find('region'),period:find('period'),link:find('open')});
        });
    });
    if (document.readyState==='loading') document.addEventListener('DOMContentLoaded',init);
    else init();
})();
