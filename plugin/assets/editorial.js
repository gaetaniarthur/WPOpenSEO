(() => {
    const section = document.querySelector('[data-editorial-score]');
    if (!section) return;

    const button = section.querySelector('[data-editorial-run]');
    const status = section.querySelector('[role="status"]');
    const rows = [...section.querySelectorAll('[data-id]')];

    async function request(row, action, fields) {
        const body = new URLSearchParams({ action, post_id: row.dataset.id, _ajax_nonce: row.dataset.nonce, ...fields });
        const response = await fetch(section.dataset.endpoint, { method: 'POST', credentials: 'same-origin', body });
        const result = await response.json();
        if (!response.ok || !result.success) {
            throw new Error(result.data?.message || 'Atualize a página e tente novamente.');
        }
        return result.data;
    }

    button.addEventListener('click', async () => {
        button.disabled = true;
        let saved = 0;
        for (const [index, row] of rows.entries()) {
            status.textContent = `Analisando ${index + 1} de ${rows.length}…`;
            const output = row.querySelector('[data-item-score]');
            output.textContent = '';
            try {
                const input = await request(row, 'csgs_seo_score_data', { saved_document: '1' });
                const url = globalThis.wp.url.safeDecodeURIComponent(input.url);
                const [primary] = await globalThis.csgsSeoAnalyze({ ...input, url }, globalThis.wp, globalThis.lodash);
                const result = await request(row, 'csgs_seo_score_save', { score: primary.score, snapshot: input.snapshot });
                saved++;
                output.textContent = `· Recalculada ${result.score}/100`;
            } catch (error) {
                output.textContent = '· ' + error.message;
            }
        }
        status.textContent = `${saved} de ${rows.length} notas gravadas.`;
        button.disabled = false;
    });
})();
