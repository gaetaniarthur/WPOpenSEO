(() => {
    const bar = document.querySelector('.csgs-bar');
    const wrap = document.querySelector('#wpbody-content > .wrap');
    if (!bar || !wrap) return;
    // WordPress relocates notices on DOM ready. Preserve error and warning banners.
    window.jQuery(() => {
        const notices = [...wrap.querySelectorAll(':scope > .e-notice--extended:not(.notice-error,.notice-warning,.error,.updated,[role=alert])')];
        if (!notices.length) return;
        const group = document.createElement('details');
        group.className = 'csgs-notices';
        const summary = document.createElement('summary');
        summary.textContent = 'Avisos do Elementor (' + notices.length + ')';
        notices[0].before(group);
        group.append(summary, ...notices);
    });
    const dialog = bar.querySelector('dialog');
    const open = bar.querySelector('[data-csgs-find]');
    const search = dialog.querySelector('input');
    const results = dialog.querySelector('section');
    const status = dialog.querySelector('[role=status]');
    const normalize = s => s.toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');
    const targets = new Map();
    function jump(el) {
        el.closest('details')?.setAttribute('open', '');
        if (el.tabIndex < 0) el.tabIndex = -1;
        el.focus({preventScroll: true});
        el.scrollIntoView({block: 'center'});
    }
    function index(el, label, context) {
        if (!label) return;
        const link = document.createElement('button');
        link.type = 'button';
        link.textContent = label;
        const hint = document.createElement('small');
        hint.textContent = context;
        link.append(hint);
        targets.set(link, el);
        link.addEventListener('click', () => {
            dialog.close();
            jump(el);
        });
        results.append(link);
    }
    const settings = [...wrap.querySelectorAll('form')].filter(f =>
        (f.hasAttribute('data-csgs-settings') || f.querySelector('input[name=option_page]')) && f.querySelector('.submit [type=submit]'));
    for (const form of settings) {
        for (const cell of form.querySelectorAll('.form-table td')) {
            const checks = cell.querySelectorAll('input[type=checkbox]');
            if (checks.length === 1 && !checks[0].name.endsWith('[]')) checks[0].classList.add('csgs-toggle');
        }
        const headings = [...form.querySelectorAll(':scope > h2')];
        if (headings.length > 1) {
            const layout = document.createElement('div');
            layout.className = 'csgs-layout';
            const nav = document.createElement('nav');
            nav.setAttribute('aria-label', 'Seções de configuração');
            form.before(layout);
            layout.append(nav, form);
            const links = headings.map((heading, i) => {
                const link = document.createElement('a');
                if (!heading.id) heading.id = 'csgs-section-' + i;
                link.href = '#' + heading.id;
                link.textContent = heading.textContent;
                link.addEventListener('click', () => {
                    heading.tabIndex = -1;
                    heading.focus({preventScroll:true});
                });
                nav.append(link);
                return link;
            });
            let current = -1;
            function highlight() {
                const atEnd = window.scrollY + innerHeight >= document.documentElement.scrollHeight - 2;
                let next = 0;
                headings.forEach((heading, i) => {
                    if (atEnd || heading.getBoundingClientRect().top <= 100) next = i;
                });
                if (current === next) return;
                links[current]?.removeAttribute('aria-current');
                links[next].setAttribute('aria-current', 'location');
                current = next;
            }
            window.addEventListener('scroll', highlight, {passive:true});
            window.addEventListener('resize', highlight);
            highlight();
            if (location.hash) headings.find(h => '#' + h.id === location.hash)?.scrollIntoView();
        }
        const save = form.querySelector('.submit');
        save.classList.add('csgs-save');
        const message = document.createElement('span');
        message.setAttribute('role', 'status');
        save.append(message);
        const initial = new URLSearchParams(new FormData(form)).toString();
        let dirty = false;
        const changed = () => {
            const next = initial !== new URLSearchParams(new FormData(form)).toString();
            if (next !== dirty) message.textContent = next ? 'Alterações não salvas' : '';
            dirty = next;
        };
        form.addEventListener('input', changed);
        form.addEventListener('change', changed);
        form.addEventListener('submit', event => {
            if (!event.defaultPrevented) dirty = false;
        });
        window.addEventListener('beforeunload', event => {
            if (dirty) {
                event.preventDefault();
                event.returnValue = true;
            }
        });
    }
    let section = 'Nesta tela';
    for (const el of wrap.querySelectorAll('h2:not(.screen-reader-text), .form-table th')) {
        const copy = el.cloneNode(true);
        copy.querySelectorAll('.csgs-seo-help, .screen-reader-text, input, button, select').forEach(n => n.remove());
        const label = copy.textContent.trim();
        if (el.matches('h2')) {
            section = label;
            index(el, label, 'Nesta tela');
        } else {
            const field = el.closest('tr').querySelector('input:not([type=hidden]),select,textarea');
            if (field) index(field, label, section);
        }
    }
    function filter() {
        const words = normalize(search.value.trim()).split(/\s+/);
        let count = 0;
        for (const item of results.children) {
            const text = normalize(item.firstChild.textContent + ' ' + (item.dataset.keywords || '') + ' ' + item.lastChild.textContent);
            const target = targets.get(item);
            item.hidden = (target && (!target.getClientRects().length || target.disabled)) || !words.every(w => text.includes(w));
            if (!item.hidden) count++;
        }
        status.textContent = count ? count + (count === 1 ? ' resultado' : ' resultados') : 'Nenhum resultado. Tente outro termo.';
        results.scrollTop = 0;
    }
    function show() {
        dialog.showModal();
        search.value = '';
        filter();
        search.focus();
    }
    open.hidden = false;
    open.addEventListener('click', show);
    dialog.querySelector('button').addEventListener('click', () => dialog.close());
    search.addEventListener('input', filter);
    document.addEventListener('keydown', event => {
        if (event.altKey && !event.ctrlKey && !event.metaKey && event.key.toLowerCase() === 'k' && !dialog.open) {
            event.preventDefault();
            show();
        }
    });
    dialog.addEventListener('keydown', event => {
        const visible = [...results.children].filter(el => !el.hidden);
        if (event.key === 'Enter' && event.target === search) {
            event.preventDefault();
            visible[0]?.click();
        } else if (['ArrowDown','ArrowUp'].includes(event.key)) {
            event.preventDefault();
            const pos = visible.indexOf(document.activeElement);
            const next = event.key === 'ArrowDown' ? pos + 1 : pos - 1;
            (visible[next] || search).focus();
        }
    });
    // Keep the original tables, events, inputs and relationships intact.
    if (document.body.classList.contains('csgs-tools')) {
        wrap.querySelectorAll('table.widefat:not(.form-table)').forEach(table => {
            const box = document.createElement('div');
            box.className = 'csgs-scroll';
            box.tabIndex = 0;
            box.setAttribute('role', 'region');
            box.setAttribute('aria-label', table.caption?.textContent || table.tHead?.innerText || 'Tabela de dados');
            table.before(box);
            box.append(table);
        });
    }
})();
