(() => {
    const { createElement, Fragment } = wp.element;
    const { RichTextToolbarButton } = wp.blockEditor;
    const { applyFormat, getActiveFormat, registerFormatType, unregisterFormatType, store } = wp.richText;
    const type = 'core/link';
    const marker = 'data-schema-attribute';
    const original = wp.data.select(store).getFormatType(type);
    if (!original?.edit || original.attributes?.[marker]) {
        return;
    }

    function linkAt(value, offset) {
        return value.formats[offset]?.find(format => format.type === type);
    }

    function selection(value) {
        const format = getActiveFormat(value, type);
        if (!format) {
            return null;
        }
        let start = value.start;
        if (start === value.end && linkAt(value, start) !== format) {
            start--;
        }
        if (linkAt(value, start) !== format) {
            return null;
        }
        let end = start + 1;
        while (linkAt(value, start - 1) === format) start--;
        while (linkAt(value, end) === format) end++;
        return value.end <= end ? { format, start, end } : null;
    }

    function applyMarker(value, format, markerValue, start, end) {
        const attributes = { ...format.attributes };
        if (markerValue) {
            attributes[marker] = markerValue;
        } else {
            delete attributes[marker];
        }
        return applyFormat(value, { ...format, attributes }, start, end);
    }

    function LinkEditor(props) {
        const { value, onChange, isVisible = true } = props;
        const link = selection(value);
        const saved = link?.format.attributes?.[marker];
        const tokens = new Set((saved || '').split(/\s+/).filter(Boolean));

        function preserveMarker(nextValue) {
            if (saved) {
                const changed = linkAt(nextValue, link.start);
                if (changed && changed.attributes?.[marker] !== saved) {
                    let end = link.start + 1;
                    while (linkAt(nextValue, end) === changed) end++;
                    nextValue = applyMarker(nextValue, changed, saved, link.start, end);
                }
            }
            onChange(nextValue);
        }

        function toggle(property) {
            if (tokens.has(property)) tokens.delete(property);
            else tokens.add(property);
            onChange(applyMarker(value, link.format, [...tokens].join(' '), link.start, link.end));
        }

        return createElement(Fragment, null,
            createElement(original.edit, { ...props, onChange: preserveMarker }),
            isVisible && link && [
                ['about', 'Schema do link: assunto principal'],
                ['mentions', 'Schema do link: menção'],
            ].map(([property, title]) => createElement(RichTextToolbarButton, {
                key: property,
                title,
                isActive: tokens.has(property),
                onClick: () => toggle(property),
            })));
    }

    unregisterFormatType(type);
    registerFormatType(type, {
        ...original,
        attributes: { ...original.attributes, [marker]: marker },
        edit: LinkEditor,
    });
})();
