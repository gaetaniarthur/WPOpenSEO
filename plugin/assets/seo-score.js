(() => {
    const labels = {
        contentHasTOC: 'Índice de navegação', contentHasShortParagraphs: 'Parágrafos curtos',
        contentHasAssets: 'Imagens ou vídeos no conteúdo', keywordInTitle: 'Palavra-chave no título SEO',
        keywordInMetaDescription: 'Palavra-chave na meta descrição', keywordInPermalink: 'Palavra-chave na URL',
        keywordIn10Percent: 'Palavra-chave no início do conteúdo', keywordInContent: 'Palavra-chave no conteúdo',
        keywordInSubheadings: 'Palavra-chave nos subtítulos', keywordInImageAlt: 'Palavra-chave no texto alternativo',
        keywordDensity: 'Densidade da palavra-chave', keywordNotUsed: 'Palavra-chave principal inédita',
        lengthContent: 'Tamanho do conteúdo', lengthPermalink: 'Comprimento da URL', linksHasInternal: 'Links internos',
        linksHasExternals: 'Links externos', linksNotAllExternals: 'Link externo seguido',
        titleStartWithKeyword: 'Palavra-chave no começo do título', titleSentiment: 'Sentimento do título',
        titleHasPowerWords: 'Palavras de impacto no título', titleHasNumber: 'Número no título',
        hasProductSchema: 'Schema de produto', isReviewEnabled: 'Avaliações de produto habilitadas',
    };
    const secondary = new Set(['keywordInContent', 'lengthContent', 'keywordInSubheadings', 'keywordDensity', 'lengthPermalink',
        'linksHasExternals', 'linksNotAllExternals', 'linksHasInternal', 'titleSentiment', 'titleHasPowerWords',
        'titleHasNumber', 'contentHasTOC', 'contentHasShortParagraphs', 'contentHasAssets']);
    const omit = {
        front: ['contentHasTOC', 'keywordInPermalink', 'lengthPermalink', 'linksHasExternals', 'linksNotAllExternals',
            'titleSentiment', 'titleHasPowerWords', 'titleHasNumber'],
        blog: ['contentHasTOC', 'contentHasShortParagraphs', 'keywordIn10Percent', 'keywordInContent', 'keywordInSubheadings',
            'keywordDensity', 'lengthContent', 'linksHasInternal', 'linksHasExternals', 'linksNotAllExternals'],
        shop: ['keywordInSubheadings', 'linksHasExternals', 'linksNotAllExternals', 'linksHasInternal', 'titleSentiment',
            'titleHasNumber', 'contentHasTOC'],
    };
    const shortContent = { recommended: { boundary: 299, score: 8 }, belowRecommended: { boundary: 200, score: 5 },
        low: { boundary: 50, score: 2 } };
    const productContent = { recommended: { boundary: 200, score: 8 }, belowRecommended: { boundary: 150, score: 5 },
        medium: { boundary: 120, score: 4 }, belowMedium: { boundary: 100, score: 3 }, low: { boundary: 80, score: 2 } };

    async function analyze(input, wp, lodash) {
        const hooks = wp.hooks.createHooks();
        if (input.woo || input.context === 'front') {
            hooks.addFilter('rankMath_analysis_contentLength_boundaries', 'csgs-seo', () => input.woo ? productContent : shortContent);
        }
        const config = {
            ...input, links: {}, objectType: 'post', keywordIsNew: () => input.keywordIsNew,
            assessor: { powerWords: input.powerWords ?? [], diacritics: input.diacritics ?? {}, hasTOCPlugin: input.toc, isReviewEnabled: input.reviews, focusKeywordLink: '' },
        };
        const engine = globalThis.csgsSeoScoreEngine(config, { ...wp, hooks }, lodash);
        const analyzer = new engine.Analyzer({});
        const manager = new engine.ResultManager();
        const excluded = new Set([...(omit[input.context] ?? []), ...(input.shop ? omit.shop : [])]);
        const tests = Object.keys(labels).filter(test => !excluded.has(test)
            && (test !== 'hasProductSchema' || input.shop) && (test !== 'isReviewEnabled' || input.woo));
        const patterns = Object.entries(input.diacritics ?? {}).map(([letter, pattern]) => [letter, new RegExp(pattern, 'g')]);
        const letters = original => patterns.reduce((text, [letter, pattern]) => text.replace(pattern, letter), original);
        const content = input.content.replace(/&(?:amp|quot|#0*39);/g, entity =>
            entity === '&amp;' ? '&' : (entity === '&quot;' ? '"' : "'"));
        const rows = [];
        for (const [index, keyword] of input.keywords.entries()) {
            const paper = new engine.Paper('', { locale: input.localeFull });
            paper.setTitle(input.title);
            paper.setDescription(input.description);
            paper.setPermalink(input.slug);
            paper.setUrl(input.url);
            paper.setText(content);
            paper.setKeyword(letters(keyword));
            paper.setKeywords(input.keywords);
            paper.setSchema(input.schemas);
            paper.setThumbnail(input.thumbnail);
            paper.setThumbnailAltText(letters(input.thumbnailAlt));
            paper.setPostType(input.postType);
            const results = await analyzer.analyzeSome(index === 0 ? tests : tests.filter(test => secondary.has(test)), paper);
            rows.push({
                keyword, score: manager.refreshScore(results),
                tests: Object.fromEntries(Object.entries(results).map(([test, result]) => [test, {
                    earned: result.getScore() || 0,
                    maximum: result.getMaxScore(input.localeFull.split('_')[0]) || 0,
                    passed: Boolean(result.hasScore()),
                }])),
            });
        }
        return rows;
    }

    function element(tag, value) {
        const node = document.createElement(tag);
        node.textContent = value;
        return node;
    }

    function render(target, rows) {
        target.replaceChildren();
        for (const [index, row] of rows.entries()) {
            const section = document.createElement('details');
            section.open = index === 0;
            section.append(element('summary', (index === 0 ? 'Nota SEO recalculada' : 'Palavra-chave secundária')
                + ' • ' + row.keyword + ' • ' + row.score + '/100'));
            const list = document.createElement('ul');
            for (const [test, result] of Object.entries(row.tests)) {
                if (!result.maximum && test !== 'keywordNotUsed') {
                    continue;
                }
                list.append(element('li', labels[test] + ' — ' + (test === 'keywordNotUsed'
                    ? (result.passed ? 'Não utilizada em outro conteúdo' : 'Já utilizada em outro conteúdo')
                    : result.earned + '/' + result.maximum + ' pontos')));
            }
            section.append(list);
            target.append(section);
        }
    }

    function editorData(panel) {
        const isElementor = Boolean(panel.closest('#csgs-seo-editor-panel'));
        const store = globalThis.wp?.data?.select('core/editor');
        const page = globalThis.elementor?.settings?.page?.model;
        const featured = isElementor ? page?.get('post_featured_image')?.id : store?.getEditedPostAttribute?.('featured_media');
        const thumbnail = featured > 0 ? globalThis.wp?.data?.select('core')?.getMedia?.(Number(featured)) : null;
        if (!isElementor) {
            const visual = globalThis.tinymce?.get('content');
            const generatedSlug = store?.getEditedPostAttribute?.('generated_slug');
            return {
                title: store?.getEditedPostAttribute?.('title') ?? document.getElementById('title')?.value,
                slug: store?.getEditedPostAttribute?.('slug') || (generatedSlug === 'auto-draft' ? '' : generatedSlug),
                url: store?.getEditedPostAttribute?.('status') === 'auto-draft' ? '' : store?.getPermalink?.(),
                thumbnail, featured,
                content: store?.getEditedPostContent?.() ?? (visual && !visual.isHidden()
                    ? visual.getContent() : document.getElementById('content')?.value),
            };
        }
        let content;
        try {
            const frame = document.getElementById('elementor-preview-iframe');
            const root = frame?.contentDocument?.querySelector('[data-elementor-id="' + panel.dataset.post + '"]');
            if (root) {
                content = [...root.querySelectorAll('[data-element_type="widget"]')].map(widget => widget.innerHTML.trim()
                    .replace(/<div[^>]*class=["'][^"']*elementor-element-overlay[^"']*["'][^>]*>[^]*?<\/div>/gi, '')
                    .replace('–', '-')).join('');
            }
        } catch {
            // Cross-origin or unavailable previews fall back to the saved WordPress document.
        }
        return { title: page?.get('post_title'), slug: panel.closest('form')?.elements.csgs_seo_slug?.value,
            content, isElementor, thumbnail, featured };
    }

    document.addEventListener('click', async event => {
        const run = event.target.closest?.('[data-score-run]');
        const panel = run?.closest('[data-csgs-score]');
        if (!panel || run.disabled) {
            return;
        }
        const status = panel.querySelector('[data-score-status]');
        const result = panel.querySelector('[data-score-results]');
        run.disabled = true;
        status.textContent = 'Calculando…';
        result.replaceChildren();
        try {
            const form = panel.closest('form') ?? document;
            const editor = editorData(panel);
            const payload = new URLSearchParams({ action: 'csgs_seo_score_data', post_id: panel.dataset.post,
                _ajax_nonce: panel.dataset.nonce });
            for (const name of ['title', 'description', 'focus_keyword']) {
                const key = 'csgs_seo[' + name + ']';
                const field = form.querySelector('[name="' + key + '"]');
                if (field) {
                    payload.set('fields[' + name + ']', field.value);
                }
            }
            if (typeof editor.title === 'string') payload.set('document_title', editor.title);
            if (typeof editor.slug === 'string') payload.set('document_slug', editor.slug);
            const response = await fetch(panel.dataset.endpoint, { method: 'POST', credentials: 'same-origin', body: payload });
            const { success, data } = await response.json();
            if (!response.ok || !success) throw new Error(data?.message || 'Não foi possível carregar os dados de análise.');
            if (!data.keywords.length) {
                status.textContent = 'Informe a palavra-chave de foco para calcular a nota.';
                return;
            }
            const content = editor.content ?? data.content;
            if (content === null || content.length > 1048576) throw new Error('O conteúdo excede o tamanho aceito para análise.');
            if (data.builder && editor.content === undefined && !content.trim()) {
                throw new Error('Abra o conteúdo no Elementor e aguarde a prévia para analisar os widgets.');
            }
            let url = editor.url ?? data.url;
            if (editor.isElementor && data.context !== 'front') {
                url = url.replace(/\/$/, '');
            }
            // Rank Math feeds the decoded permalink to the editor's analyzer.
            url = globalThis.wp.url.safeDecodeURIComponent(url);
            const media = editor.thumbnail ? { thumbnail: editor.thumbnail.source_url, thumbnailAlt: editor.thumbnail.alt_text ?? '' }
                : (Number(editor.featured) === 0 ? { thumbnail: '', thumbnailAlt: '' } : {});
            const rows = await analyze({ ...data, ...media, content, url }, globalThis.wp, globalThis.lodash);
            render(result, rows);
            panel.dispatchEvent(new CustomEvent('csgs:score', { detail: { rows, labels } }));
            status.textContent = editor.content === undefined ? 'Análise do conteúdo salvo no WordPress.' : 'Análise do conteúdo no editor.';
        } catch (error) {
            status.textContent = error instanceof SyntaxError ? 'Atualize o editor para renovar a sessão de análise.' : error.message;
        } finally {
            run.disabled = false;
            panel.dispatchEvent(new Event('csgs:analysis-end'));
        }
    });

    globalThis.csgsSeoAnalyze = analyze;
})();
