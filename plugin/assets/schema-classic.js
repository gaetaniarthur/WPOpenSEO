(($, links) => {
    if (!links || typeof links.buildHtml !== 'function') return;
    const marker = 'data-schema-attribute';
    const options = ['about', 'mentions'];
    const getAttrs = links.getAttrs;
    const buildHtml = links.buildHtml;
    let fields;
    let previous = [];

    $(document).on('wplink-open', () => {
        if (!fields) {
            fields = $('<div id="csgs-link-schema"><span>Schema</span> ' +
                '<label><input type="checkbox" value="about"> Assunto</label> ' +
                '<label><input type="checkbox" value="mentions"> Menção</label></div>');
            $('#link-options').append(fields);
        }
        const editor = links.isMCE() && window.tinymce?.get(window.wpActiveEditor);
        const anchor = editor && (editor.getBody().querySelector('a[data-wplink-edit="true"]')
            || editor.dom.getParent(editor.selection.getNode(), 'a[href]'));
        previous = (anchor && anchor.getAttribute(marker) || '').split(/\s+/).filter(Boolean);
        fields.find('input').each(function () {
            this.checked = previous.includes(this.value);
        });
    });

    links.getAttrs = function (...args) {
        const attrs = getAttrs.apply(this, args);
        if (!fields) return attrs;
        const values = previous.filter(value => !options.includes(value));
        for (const input of fields.find('input:checked')) values.push(input.value);
        if (values.length || previous.length) attrs[marker] = values.join(' ') || null;
        return attrs;
    };

    // O editor de texto monta a tag a partir de href e target. O TinyMCE usa getAttrs diretamente.
    links.buildHtml = function (attrs) {
        const html = buildHtml.call(this, attrs);
        const values = options.filter(value => attrs[marker]?.split(' ').includes(value));
        return values.length ? html.replace(/>$/, ' ' + marker + '="' + values.join(' ') + '">') : html;
    };
})(window.jQuery, window.wpLink);
