(() => {
    'use strict';
    for (const [editor, prefix] of [[window.inlineEditPost, 'post-'], [window.inlineEditTax, 'tag-']]) {
        if (!editor || typeof editor.edit !== 'function') continue;
        const previous = editor.edit;
        editor.edit = function (target) {
            const result = previous.apply(this, arguments);
            const id = typeof target === 'object' ? this.getId(target) : target;
            const origin = document.getElementById(prefix + id)?.querySelector('[data-sx-quick]');
            const box = document.getElementById('edit-' + id)?.querySelector('.sx-quick-edit');
            if (!origin || !box) return result;
            const row = JSON.parse(origin.dataset.sxQuick);
            box.querySelector('[name=sx_inline_nonce]').value = row.nonce;
            box.querySelector('[name=sx_revision]').value = row.revision;
            for (const el of box.querySelectorAll('[name^="sx_quick["]')) {
                const key = el.name.slice(9,-1);
                el.value = row.values[key] ?? '';
            }
            const lock = box.querySelector('[name=sx_quick_lock]');
            if (lock) lock.checked = row.lock;
            return result;
        };
    }
})();
