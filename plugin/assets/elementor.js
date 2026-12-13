document.addEventListener('DOMContentLoaded', () => {
    const fallbackOpener = document.getElementById('csgs-seo-elementor-open');
    const fallback = document.getElementById('csgs-seo-elementor');
    const panel = document.getElementById('csgs-seo-editor-panel');
    if (!panel || typeof fallback.showModal !== 'function') {
        return;
    }

    const form = panel.querySelector('form');
    const snippet = panel.querySelector('#csgs-seo-elementor-snippet');
    const submit = panel.querySelector('[type="submit"]');
    const status = panel.querySelector('.csgs-seo-editor-footer [role="status"]');
    const defaults = JSON.parse(panel.dataset.defaults);
    const variables = JSON.parse(panel.dataset.variables);
    const description = form.querySelector('#elementor-seo-description');
    const multiline = document.createElement('textarea');
    for (const name of ['id', 'name', 'class', 'aria-describedby'])
        multiline.setAttribute(name, description.getAttribute(name));
    multiline.value = description.value;
    description.replaceWith(multiline);
    const fields = [...form.elements].filter(
        (field) => field.name === 'csgs_seo_slug' || /^csgs_seo(?:_page_schema)?\[[\w-]+\]$/.test(field.name),
    );
    const fieldValue = (field) => (field.type === 'checkbox' ? field.checked : field.value);
    const currentValues = () => Object.fromEntries(fields.map((field) => [field.name, fieldValue(field)]));
    const display = (value) =>
        value
            .replace(/%[a-z_]+%/g, (token) => variables[token] ?? token)
            .replace(/\s+/g, ' ')
            .trim();
    const documentMatches = (active = window.elementor?.documents?.getCurrentId?.()) =>
        !active || String(active) === form.elements.post_id.value;
    const snapshot = (values) => JSON.stringify(values);
    let lastSaved = snapshot(currentValues());
    // Only page form values belong to the editor history. Keep nonces, snapshots,
    // saved redirection rules and separately published templates out of it.
    const undo = [],
        redo = [];
    let recorded = lastSaved,
        restoring = false,
        lastInput,
        lastTime = 0;
    function historyButton(label, source, target) {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.textContent = label;
        btn.disabled = true;
        btn.addEventListener('click', () => {
            if (pending || !source.length || !documentMatches()) return;
            target.push(recorded);
            recorded = source.pop();
            const values = JSON.parse(recorded);
            restoring = true;
            try {
                for (const field of fields) {
                    field[field.type === 'checkbox' ? 'checked' : 'value'] = values[field.name];
                }
                panel.dispatchEvent(new CustomEvent('csgs:restored', { detail: values }));
                form.dispatchEvent(new Event('input', { bubbles: true }));
                lastInput = undefined;
            } finally {
                restoring = false;
                refreshHistory();
            }
        });
        return btn;
    }
    const undoButton = historyButton('Desfazer', undo, redo);
    const redoButton = historyButton('Refazer', redo, undo);
    submit.after(undoButton, redoButton);
    function refreshHistory() {
        undoButton.disabled = !undo.length;
        redoButton.disabled = !redo.length;
        status.parentNode.classList.toggle('has-history', !!(undo.length || redo.length));
    }
    function remember(field) {
        const now = Date.now(),
            current = snapshot(currentValues());
        if (restoring || current === recorded) return;
        if (
            field !== lastInput ||
            now - lastTime > 600 ||
            !['text', 'url', 'textarea', 'number'].includes(field.type)
        ) {
            undo.push(recorded);
            if (undo.length > 30) undo.shift();
        }
        lastInput = field;
        lastTime = now;
        recorded = current;
        redo.length = 0;
        refreshHistory();
    }
    let permalink = defaults.permalink;
    let savedSlug = defaults.slug;
    let navigation;
    let previousNativeTab;
    let pending;
    let snippetOpener;

    function imageUrl(value) {
        try {
            const url = new URL(value.trim());
            return ['http:', 'https:'].includes(url.protocol) ? url.href : '';
        } catch {
            return '';
        }
    }

    function renderPreview(preview) {
        for (const node of panel.querySelectorAll('[data-preview]')) {
            node.textContent = preview[node.dataset.preview];
        }
        for (const image of panel.querySelectorAll('[data-preview-image]')) {
            const url = imageUrl(preview[image.dataset.previewImage]);
            if (url) {
                image.src = url;
            } else {
                image.removeAttribute('src');
            }
            image.hidden = !url;
        }
        for (const card of panel.querySelectorAll('[data-social-network="twitter"]')) {
            card.dataset.card = preview.card;
        }
        panel.dispatchEvent(new CustomEvent('csgs:preview', { detail: preview }));
        for (const counter of snippet.querySelectorAll('[data-counter]')) {
            const count = [...preview[counter.dataset.counter]].length;
            counter.textContent = `${count} / ${counter.dataset.limit}`;
            counter.toggleAttribute('data-over-limit', count > Number(counter.dataset.limit));
        }
    }

    function previewPermalink() {
        const draft = form.elements.csgs_seo_slug?.value.trim();
        if (!draft || draft === savedSlug || !permalink) {
            return permalink;
        }
        const url = new URL(permalink);
        const path = url.pathname.split('/');
        const slot = path.findLastIndex((segment) => decodeURIComponent(segment) === savedSlug);
        if (slot !== -1) {
            const normalized = draft
                .normalize('NFD')
                .replace(/\p{M}/gu, '')
                .toLowerCase()
                .replace(/[^\p{L}\p{N}\s_-]/gu, '')
                .replace(/\s+/g, '-');
            path[slot] = encodeURIComponent(normalized || savedSlug);
            url.pathname = path.join('/');
        }
        return url.href;
    }

    function livePreview() {
        const postTitle = window.elementor?.settings?.page?.model?.get('post_title');
        if (typeof postTitle === 'string' && postTitle.trim() !== '') {
            variables['%title%'] = postTitle;
        }
        const title = display(form.elements['csgs_seo[title]'].value) || defaults.title;
        const description = display(form.elements['csgs_seo[description]'].value) || defaults.description;
        const socialTitle =
            display(form.elements['csgs_seo[social_title]'].value) ||
            (defaults.social_title === defaults.title ? title : defaults.social_title);
        const initialSocialDescription =
            defaults.social_description === defaults.description || defaults.description === 'Sem meta descrição'
                ? description
                : defaults.social_description;
        const socialDescription =
            display(form.elements['csgs_seo[social_description]'].value) || initialSocialDescription;
        const twitterTitle =
            display(form.elements['csgs_seo[twitter_title]'].value) ||
            (defaults.twitter_title === defaults.social_title ? socialTitle : defaults.twitter_title);
        const twitterDescription =
            display(form.elements['csgs_seo[twitter_description]'].value) ||
            (defaults.twitter_description === defaults.social_description
                ? socialDescription
                : defaults.twitter_description);
        const socialImage = imageUrl(form.elements['csgs_seo[social_image]'].value) || defaults.social_image;
        const twitterImage =
            imageUrl(form.elements['csgs_seo[twitter_image]'].value) ||
            (defaults.twitter_has_own_image ? defaults.twitter_image : socialImage);
        const card =
            form.elements['csgs_seo[card]'].value ||
            defaults.preferred_card ||
            (twitterImage ? 'summary_large_image' : 'summary');
        renderPreview({
            permalink: previewPermalink(),
            title,
            description,
            social_title: socialTitle,
            social_description: socialDescription,
            social_image: socialImage,
            twitter_title: twitterTitle,
            twitter_description: twitterDescription,
            twitter_image: twitterImage,
            card,
        });
    }

    function closeSidebar() {
        if (snippet.open) {
            snippet.close();
        }
        navigation?.parentElement?.classList.remove('csgs-seo-sidebar-visible');
        const entry = navigation?.querySelector('[data-csgs-seo-entry]');
        entry?.classList.remove('elementor-active');
        entry?.setAttribute('aria-pressed', 'false');
        previousNativeTab?.classList.add('elementor-active');
        previousNativeTab = undefined;
        fallback.append(panel);
    }

    function nativeTabClick(event) {
        if (event.target.closest('[data-tab]')) {
            closeSidebar();
        }
    }

    function mountNavigation() {
        const next = document.getElementById('elementor-panel-elements-navigation');
        // Elementor can replace just the tabs without replacing the navigation node.
        if (next === navigation && (!next || next.querySelector('[data-csgs-seo-entry]'))) {
            return;
        }
        if (navigation && (navigation !== next || panel.parentElement === navigation.parentElement)) {
            closeSidebar();
        }
        navigation = next;
        const globals = navigation?.querySelector('[data-tab="global"]');
        if (!globals || navigation.querySelector('[data-csgs-seo-entry]')) {
            return;
        }
        const entry = document.createElement('button');
        entry.type = 'button';
        entry.dataset.csgsSeoEntry = '';
        entry.className = 'elementor-component-tab elementor-panel-navigation-tab csgs-seo-editor-entry';
        entry.textContent = panel.dataset.tabLabel;
        entry.setAttribute('aria-controls', panel.id);
        entry.setAttribute('aria-pressed', 'false');
        globals.after(entry);
        fallbackOpener.hidden = true;
        entry.addEventListener('click', (event) => {
            event.stopPropagation();
            if (!documentMatches()) {
                return;
            }
            if (fallback.open) {
                fallback.close();
            }
            previousNativeTab ??= navigation.querySelector('[data-tab].elementor-active');
            previousNativeTab?.classList.remove('elementor-active');
            navigation.parentElement.append(panel);
            navigation.parentElement.classList.add('csgs-seo-sidebar-visible');
            entry.classList.add('elementor-active');
            entry.setAttribute('aria-pressed', 'true');
            livePreview();
            panel.dispatchEvent(new Event('csgs:opened'));
        });
        navigation.addEventListener('click', nativeTabClick, true);
    }

    async function persist() {
        if (pending) {
            return pending;
        }
        if (!documentMatches()) {
            status.textContent = 'Abra este documento diretamente para editar o SEO dele.';
            return;
        }
        const submitted = currentValues();
        submit.disabled = true;
        status.textContent = 'Salvando…';
        pending = fetch(form.getAttribute('action'), {
            method: 'POST',
            credentials: 'same-origin',
            body: new URLSearchParams(new FormData(form)),
        })
            .then(async (response) => {
                const data = await response.json();
                if (!response.ok || !data.success) {
                    throw new Error(data.data?.message || 'Não foi possível salvar o SEO.');
                }
                form.elements.csgs_seo_snapshot.value = data.data.snapshot;
                if (data.data.schema_snapshot) {
                    form.elements.csgs_seo_page_schema_snapshot.value = data.data.schema_snapshot;
                }
                permalink = data.data.preview.permalink;
                savedSlug = data.data.preview.slug;
                form.elements.csgs_seo_original_slug.value = savedSlug;
                const saved = {};
                for (const field of fields) {
                    const { name } = field;
                    const key = name.slice(name.indexOf('[') + 1, -1);
                    const values = name.startsWith('csgs_seo_page_schema[')
                        ? data.data.schema_fields
                        : data.data.fields;
                    const value = name === 'csgs_seo_slug' ? savedSlug : (values?.[key] ?? '');
                    const property = field.type === 'checkbox' ? 'checked' : 'value';
                    saved[name] = property === 'checked' ? Boolean(value) : String(value);
                    if (fieldValue(field) === submitted[name]) {
                        field[property] = saved[name];
                    }
                }
                lastSaved = snapshot(saved);
                recorded = snapshot(currentValues());
                lastInput = undefined;
                if (snapshot(currentValues()) === lastSaved) {
                    renderPreview(data.data.preview);
                    status.textContent = 'SEO salvo.';
                } else {
                    livePreview();
                    status.textContent = 'Há alterações de SEO por salvar.';
                }
            })
            .catch((error) => {
                if (documentMatches()) window.$e?.internal?.('document/save/set-is-modified', { status: true });
                status.textContent =
                    error instanceof TypeError
                        ? 'Falha de conexão. Suas alterações estão no editor. Tente salvar novamente.'
                        : error instanceof SyntaxError
                          ? 'Não foi possível salvar o SEO. Reabra o editor se a sessão tiver expirado.'
                          : error.message;
            })
            .finally(() => {
                pending = undefined;
                submit.disabled = false;
            });
        return pending;
    }

    function registerNativeSave() {
        const commands = window.$e;
        const After = commands?.modules?.hookUI?.After;
        if (!After || !commands.hooks?.registerUIAfter) {
            return;
        }
        class SaveSeoAfterDocument extends After {
            getCommand() {
                return 'document/save/save';
            }
            getId() {
                return 'csgs-seo-save-after-document';
            }
            getConditions(args = {}) {
                return (
                    args.status !== 'autosave' &&
                    documentMatches(args.document?.id) &&
                    snapshot(currentValues()) !== lastSaved
                );
            }
            apply() {
                return persist();
            }
        }
        commands.hooks.registerUIAfter(new SaveSeoAfterDocument());
    }

    form.addEventListener('input', (event) => {
        remember(event.target);
        livePreview();
        if (snapshot(currentValues()) !== lastSaved) {
            status.textContent = 'Há alterações de SEO por salvar.';
            if (documentMatches() && !window.elementor?.documents?.getCurrent?.()?.editor?.isChanged) {
                window.$e?.internal?.('document/save/set-is-modified', { status: true });
            }
        } else {
            status.textContent = '';
        }
    });
    form.addEventListener('submit', (event) => {
        event.preventDefault();
        void persist();
    });
    for (const tab of panel.querySelectorAll('[data-seo-tab]')) {
        tab.addEventListener('click', () => {
            panel.querySelector('[data-seo-tab][aria-pressed="true"]').setAttribute('aria-pressed', 'false');
            tab.setAttribute('aria-pressed', 'true');
            for (const section of panel.querySelectorAll('[data-seo-section]')) {
                section.hidden = section.dataset.seoSection !== tab.dataset.seoTab;
            }
            if (tab.dataset.seoTab === 'social' && !snippet.open) {
                panel.querySelector('[data-open-snippet="social"]').click();
                snippetOpener = tab;
            }
        });
    }
    for (const mode of snippet.querySelectorAll('[data-preview-mode]')) {
        mode.addEventListener('click', () => {
            snippet.querySelector('[data-preview-mode][aria-pressed="true"]').setAttribute('aria-pressed', 'false');
            mode.setAttribute('aria-pressed', 'true');
            snippet.dataset.mode = mode.dataset.previewMode;
        });
    }
    function selectSnippetTab(name) {
        for (const tab of snippet.querySelectorAll('[data-snippet-tab]')) {
            tab.setAttribute('aria-pressed', String(tab.dataset.snippetTab === name));
        }
        for (const section of snippet.querySelectorAll('[data-snippet-section]')) {
            section.hidden = section.dataset.snippetSection !== name;
        }
    }
    for (const tab of snippet.querySelectorAll('[data-snippet-tab]')) {
        tab.addEventListener('click', () => selectSnippetTab(tab.dataset.snippetTab));
    }
    fallbackOpener.addEventListener('click', () => {
        fallback.showModal();
        livePreview();
        panel.dispatchEvent(new Event('csgs:opened'));
    });
    fallback.querySelector('[data-close]').addEventListener('click', () => fallback.close());
    for (const button of panel.querySelectorAll('[data-open-snippet]')) {
        button.addEventListener('click', () => {
            snippetOpener = button;
            selectSnippetTab(button.dataset.openSnippet);
            livePreview();
            snippet.showModal();
        });
    }
    snippet.querySelector('[data-close-snippet]').addEventListener('click', () => snippet.close());
    snippet.addEventListener('close', () => {
        // Closing a native dialog can dispatch "close" after focus has already moved.
        if (!snippet.open && (!document.activeElement || document.activeElement === document.body))
            snippetOpener?.focus();
    });
    fallback.addEventListener('close', () => fallbackOpener.focus());
    window.addEventListener(
        'keydown',
        (event) => {
            if (
                event.key === 'Escape' &&
                !panel.querySelector('.seo-builder[open]') &&
                (snippet.open || fallback.open)
            ) {
                event.preventDefault();
                event.stopImmediatePropagation();
                (snippet.open ? snippet : fallback).close();
            }
        },
        true,
    );

    panel.addEventListener('csgs:refresh', livePreview);
    fallbackOpener.hidden = false;
    mountNavigation();
    const shell = document.getElementById('elementor-panel') || document.body;
    new MutationObserver(mountNavigation).observe(shell, { childList: true, subtree: true });
    if (window.$e?.modules?.hookUI?.After) {
        registerNativeSave();
    } else if (window.jQuery) {
        window.jQuery(window).one('elementor:init', registerNativeSave);
    }
});
