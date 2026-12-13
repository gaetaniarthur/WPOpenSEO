document.addEventListener('DOMContentLoaded', () => {
    if (!window.wp?.media) {
        return;
    }
    for (const button of document.querySelectorAll('[data-csgs-image-field]')) {
        button.hidden = false;
        button.addEventListener('click', () => {
            const field = document.getElementById(button.dataset.csgsImageField);
            const frame = wp.media({
                title: 'Selecionar imagem',
                button: {text: 'Usar esta imagem'},
                library: {type: 'image'},
                multiple: false,
            });
            const dialogs = [];
            for (let dialog = button.closest('dialog:modal'); dialog; dialog = dialog.parentElement.closest('dialog:modal')) {
                dialogs.push(dialog);
                dialog.close();
            }
            frame.on('select', () => {
                const image = frame.state().get('selection').first();
                if (image?.get('url') && field) {
                    field.value = image.get('url');
                    field.dispatchEvent(new Event('input', {bubbles: true}));
                    field.dispatchEvent(new Event('change', {bubbles: true}));
                }
            });
            frame.once('close', () => {
                frame.detach();
                for (const dialog of dialogs.reverse()) {
                    dialog.showModal();
                }
                button.focus();
            });
            requestAnimationFrame(() => frame.open());
        });
    }
});
