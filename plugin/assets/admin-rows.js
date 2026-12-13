(() => {
    document.addEventListener('click', event => {
        const button = event.target.closest('[data-csgs-add-row], [data-csgs-remove-row]');
        const editor = button?.closest('[data-csgs-rows]');
        if (!editor) {
            return;
        }
        const list = editor.querySelector('[data-csgs-row-list]');
        const add = editor.querySelector('[data-csgs-add-row]');
        const limit = Number(editor.dataset.csgsRows);
        if (button.hasAttribute('data-csgs-remove-row')) {
            button.closest('[data-csgs-row]').remove();
            add.disabled = false;
            add.focus();
        } else if (list.children.length < limit) {
            const fragment = editor.querySelector('[data-csgs-row-template]').content.cloneNode(true);
            const index = editor.dataset.csgsRowsNext;
            editor.dataset.csgsRowsNext = String(Number(index) + 1);
            for (const field of fragment.querySelectorAll('[name]')) {
                field.name = field.name.replace('__row__', index);
            }
            const focus = fragment.querySelector('input, select, textarea');
            list.append(fragment);
            add.disabled = list.children.length >= limit;
            focus?.focus();
        }
    });
})();
