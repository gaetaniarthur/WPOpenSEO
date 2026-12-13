(() => {
    const display = document.getElementById('html-sitemap-display');
    const titles = document.getElementById('html-sitemap-titles');
    const sort = document.getElementById('html-sitemap-sort');
    const pageRow = document.getElementById('html-sitemap-page-row');
    const shortcodeRow = document.getElementById('html-sitemap-shortcode-row');

    function updateDisplay() {
        pageRow.hidden = display.value !== 'page';
        shortcodeRow.hidden = display.value !== 'shortcode';
    }

    function updateSort() {
        const alphabetical = sort.querySelector('option[value="alphabetical"]');
        alphabetical.disabled = titles.value === 'seo_titles';
        if (alphabetical.disabled && sort.value === 'alphabetical') {
            sort.value = 'published';
        }
    }

    display.addEventListener('change', updateDisplay);
    titles.addEventListener('change', updateSort);
    updateDisplay();
    updateSort();
})();
