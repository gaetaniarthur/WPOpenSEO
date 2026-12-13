(() => {
    'use strict';
    let bookmark;
    // Remember an existing selection without editing the live document or triggering a save.
    function remember() {
        const tiny = window.tinymce?.activeEditor;
        if (tiny?.hasFocus() && !tiny.selection.isCollapsed()) {
            bookmark = { tiny, range: tiny.selection.getBookmark(2, true), html: tiny.getContent() };
            return;
        }
        const el = document.activeElement;
        if (el?.matches('textarea#content, .elementor-control-editor textarea.wp-editor-area') && el.selectionStart < el.selectionEnd) {
            bookmark = { el, start: el.selectionStart, end: el.selectionEnd, text: el.value };
            return;
        }
        const editor = window.wp?.data?.select?.('core/block-editor');
        if (!editor) return;
        const start = editor.getSelectionStart(), end = editor.getSelectionEnd();
        if (start?.clientId && start.clientId === end?.clientId && start.attributeKey === end.attributeKey &&
            Number.isInteger(start.offset) && Number.isInteger(end.offset) && start.offset !== end.offset &&
            ['content', 'value'].includes(start.attributeKey)) {
            const block = editor.getBlock(start.clientId);
            if (block && ['core/paragraph', 'core/heading', 'core/list-item', 'core/quote'].includes(block.name)) {
                bookmark = { start, end, block, html: String(block.attributes[start.attributeKey]) };
            }
        }
    }
    function insert(item) {
        const b = bookmark;
        bookmark = undefined;
        if (b?.tiny && b.tiny.getContent() === b.html && !b.tiny.removed) {
            b.tiny.focus();
            b.tiny.selection.moveToBookmark(b.range);
            if (b.tiny.selection.isCollapsed()) return false;
            b.tiny.undoManager.transact(() => b.tiny.execCommand('mceInsertLink', false, { href: item.url }));
            b.tiny.fire('change');
            return true;
        }
        if (b?.block && window.wp?.richText) {
            const { clientId, attributeKey } = b.start;
            const current = wp.data.select('core/block-editor').getBlock(clientId);
            if (!current || String(current.attributes[attributeKey]) !== b.html) return false;
            const rich = wp.richText.create({ html: b.html });
            const left = Math.min(b.start.offset, b.end.offset), right = Math.max(b.start.offset, b.end.offset);
            if (right > rich.text.length || rich.formats.slice(left, right).some(parts => parts?.some(f => f.type === 'core/link'))) return false;
            const changed = wp.richText.applyFormat(rich, { type: 'core/link', attributes: { url: item.url } }, left, right);
            wp.data.dispatch('core/block-editor').updateBlockAttributes(clientId, { [attributeKey]: wp.richText.toHTMLString({ value: changed }) });
            return true;
        }
        if (b?.el?.isConnected && b.text === b.el.value) {
            const text = b.text.slice(b.start,b.end);
            if (!text || /[<>]/.test(text)) return false;
            const link = document.createElement('a');
            link.href = item.url;
            link.textContent = text;
            b.el.focus();
            b.el.setSelectionRange(b.start,b.end);
            if (!document.execCommand('insertText',false,link.outerHTML)) {
                b.el.setRangeText(link.outerHTML,b.start,b.end,'end');
                b.el.dispatchEvent(new Event('input', { bubbles: true }));
            }
            return true;
        }
        return false;
    }
    const button = (text,action) => {
        const b=document.createElement('button');
        b.type='button';
        b.className='button button-small';
        b.textContent=text;
        b.addEventListener('click',action);
        return b;
    };
    function bind(node) {
        if (node.dataset.ready) return;
        node.dataset.ready='1';
        const list=node.querySelector('[data-items]'), state=node.querySelector('[role=status]'), pref=node.querySelector('[data-pref]');
        let serial=0, request;
        const reload = async (save=false) => {
            const n=++serial;
            if (request) request.abort();
            request = new AbortController();
            const data=new URLSearchParams({action:'sx_editor_links',post_id:node.dataset.id,nonce:node.dataset.nonce});
            if (save) data.set('preference',pref.value);
            state.textContent='Consultando…';
            list.replaceChildren();
            pref.disabled=save;
            try {
                const response=await fetch(node.dataset.ajax,{method:'POST',body:data,signal:request.signal,credentials:'same-origin'});
                const result=await response.json();
                if (!node.isConnected || serial!==n) return;
                if (!result.success) throw new Error();
                for (const item of result.data.items) {
                    const li=document.createElement('li'), title=document.createElement('strong'), url=document.createElement('a');
                    title.textContent=item.text;
                    url.textContent=item.url;
                    url.href=item.url;
                    url.target='_blank';
                    url.rel='noreferrer';
                    url.style.overflowWrap='anywhere';
                    const copy=async text=>{
                        try {
                            await navigator.clipboard.writeText(text);
                            state.textContent='Copiado.';
                        } catch { state.textContent='Selecione o texto ou a URL e copie manualmente.'; }
                    };
                    li.append(title,document.createElement('br'),url,document.createElement('br'),
                        button('Copiar URL',()=>copy(item.url)), ' ',button('Copiar texto',()=>copy(item.text)), ' ',
                        button('Inserir',()=>{
                            try {
                                if (insert(item)) { state.textContent='Link inserido na seleção. Salve no editor.'; return; }
                            } catch {}
                            state.textContent='Selecione um trecho no editor visual ou use Copiar URL.';
                        }));
                    list.append(li);
                }
                state.textContent=result.data.disabled?'Sugestões desativadas.':list.childElementCount?
                    (save?'Preferência salva.':''):'Nenhum pilar elegível sem link neste conteúdo.';
            } catch (e) {
                if (e.name!=='AbortError' && n===serial) state.textContent='Não foi possível obter as sugestões. Atualize e tente novamente.';
            } finally { if (n===serial) pref.disabled=false; }
        };
        node.addEventListener('pointerdown',remember,true);
        node.addEventListener('toggle',()=>{ if (node.open) reload(); });
        pref.addEventListener('change',()=>reload(true));
        node.querySelector('[data-reload]').addEventListener('click',()=>reload());
        if (node.open) reload();
    }
    function boot() {
        document.querySelectorAll('.sx-suggest').forEach(bind);
        document.addEventListener('focusout',e=>{ if (e.target.matches?.('textarea')) remember(); },true);
        window.wp?.data?.subscribe?.(() => {
            if (document.activeElement?.closest?.('.sx-suggest')) return;
            if (window.wp?.data?.select('core/block-editor')?.getSelectedBlockClientId()) remember();
        }, 'core/block-editor');
        window.tinymce?.on?.('AddEditor', e => {
            e.editor.on('SelectionChange',()=>{ if (!e.editor.selection.isCollapsed()) remember(); });
        });
    }
    if (document.readyState==='loading') document.addEventListener('DOMContentLoaded',boot);
    else boot();
})();
