<?php

declare(strict_types=1);

namespace Csgs\Seo;

final class BlockSettings
{
    public const OPTION = 'csgs_seo_blocks';
    private const PAGE = 'csgs-seo-blocks';
    private const NAMES = ['faq' => 'FAQ', 'howto' => 'Passo a passo', 'toc' => 'Índice de conteúdo'];
    private const TAGS = ['h2', 'h3', 'h4', 'h5', 'h6', 'p', 'div', 'strong'];
    private const LISTS = ['ordered' => 'Numerada', 'unordered' => 'Marcadores', 'none' => 'Sem marcadores'];
    private const DEFAULTS = [
        'faq' => ['title' => 'Perguntas frequentes', 'listStyle' => 'none', 'titleWrapper' => 'h3', 'sizeSlug' => 'thumbnail'],
        'howto' => ['title' => 'Passo a passo', 'listStyle' => 'ordered', 'titleWrapper' => 'strong', 'sizeSlug' => 'full', 'mainSizeSlug' => 'full'],
        'toc' => ['title' => 'Neste conteúdo', 'listStyle' => 'ordered', 'titleWrapper' => 'strong', 'excludeLevels' => [], 'minLevel' => 2, 'maxLevel' => 3],
    ];

    public static function register(): void
    {
        add_action('admin_menu', static function (): void {
            add_submenu_page('csgs-seo', 'Blocos Gutenberg', 'Blocos Gutenberg', 'seo_maxxing_blocks', self::PAGE, [self::class, 'page']);
        }, 12);
        add_action('admin_init', static function (): void {
            register_setting(self::PAGE, self::OPTION, ['type' => 'array', 'sanitize_callback' => [self::class, 'sanitize']]);
        });
        foreach (['add_option_', 'update_option_', 'delete_option_'] as $prefix) {
            add_action($prefix . self::OPTION, static fn () => do_action('csgs_seo_schema_models_changed'));
        }
    }

    public static function sizes(): array
    {
        $names = ['full' => 'Original', 'thumbnail' => 'Miniatura', 'medium' => 'Média', 'large' => 'Grande'];
        $sizes = get_intermediate_image_sizes();
        return $names + array_combine($sizes, $sizes);
    }

    public static function sanitize(mixed $values): array
    {
        $result = self::DEFAULTS;
        $sizes = self::sizes();
        foreach (self::DEFAULTS as $kind => $options) {
            foreach ($options as $key => $fallback) {
                $v = $values[$kind][$key] ?? $fallback;
                $result[$kind][$key] = match ($key) {
                    'title' => is_string($v) ? (sanitize_text_field($v) ?: $fallback) : $fallback,
                    'listStyle' => is_string($v) && isset(self::LISTS[$v]) ? $v : $fallback,
                    'titleWrapper' => self::tag($v, $fallback),
                    'excludeLevels' => array_values(array_filter(range(1, 6), static fn ($n) =>
                        in_array($n, (array) $v, true) || in_array((string) $n, (array) $v, true))),
                    'minLevel', 'maxLevel' => is_numeric($v) ? min(6, max(1, (int) $v)) : $fallback,
                    default => is_string($v) && isset($sizes[$v]) ? $v : $fallback,
                };
            }
        }
        $result['toc']['maxLevel'] = max($result['toc']['minLevel'], $result['toc']['maxLevel']);
        return $result;
    }

    public static function get(): array
    {
        return self::sanitize(get_option(self::OPTION, []));
    }

    public static function tag(mixed $value, string $fallback): string
    {
        return in_array($value, self::TAGS, true) ? $value : $fallback;
    }

    public static function classes(mixed $value): string
    {
        $tokens = preg_split('/\s+/', is_string($value) ? trim($value) : '', -1, PREG_SPLIT_NO_EMPTY);
        $classes = implode(' ', array_unique(array_filter(array_map('sanitize_html_class', $tokens))));
        return $classes === '' ? '' : ' class="' . esc_attr($classes) . '"';
    }

    public static function attributes(): array
    {
        return array_fill_keys(['titleWrapper', 'headingTag', 'listCssClasses', 'titleCssClasses', 'contentCssClasses', 'textAlign'], ['type' => 'string']);
    }

    public static function supports(): array
    {
        return ['html' => false, 'anchor' => true, 'align' => true,
            'color' => ['link' => true, 'gradients' => true], 'spacing' => ['margin' => true, 'padding' => true],
            'typography' => ['fontSize' => true, 'lineHeight' => true]];
    }

    public static function wrapper(array $attributes): string
    {
        $anchor = SchemaBlocks::anchor($attributes['anchor'] ?? '');
        $align = $attributes['textAlign'] ?? '';
        $extra = $anchor !== '' ? ['id' => $anchor] : [];
        if (in_array($align, ['left', 'center', 'right', 'justify'], true)) {
            $extra['style'] = 'text-align:' . $align;
        }
        return get_block_wrapper_attributes($extra);
    }

    public static function page(): void
    {
        $settings = self::get();
        echo '<div class="wrap"><h1>Blocos Gutenberg</h1><p>Os padrões se aplicam quando o bloco não tem uma escolha própria. O HTML preservado na migração permanece intacto até a primeira edição.</p>';
        settings_errors();
        echo '<form method="post" action="options.php">';
        settings_fields(self::PAGE);
        $levels = array_combine(range(1, 6), ['H1', 'H2', 'H3', 'H4', 'H5', 'H6']);
        foreach (self::NAMES as $kind => $heading) {
            echo '<h2>' . esc_html($heading) . '</h2><table class="form-table">';
            foreach ($settings[$kind] as $key => $value) {
                $name = self::OPTION . '[' . $kind . '][' . $key . ']';
                $label = ['title' => 'Título padrão', 'listStyle' => 'Estilo de lista', 'titleWrapper' => $kind === 'toc' ? 'Tag do título' : 'Tag dos itens',
                    'sizeSlug' => 'Imagens dos itens', 'mainSizeSlug' => 'Imagem principal', 'minLevel' => 'Nível inicial',
                    'maxLevel' => 'Nível final', 'excludeLevels' => 'Excluir níveis'][$key];
                printf('<tr><th scope="row">%s</th><td>', esc_html($label));
                if ($key === 'title') {
                    printf('<input class="regular-text" aria-label="%s" name="%s" value="%s">', esc_attr($label), esc_attr($name), esc_attr($value));
                } elseif ($key === 'excludeLevels') {
                    foreach ($levels as $level => $text) {
                        printf('<label><input type="checkbox" name="%s[]" value="%d" %s> %s</label> ',
                            esc_attr($name), $level, checked(in_array($level, $value, true), true, false), esc_html($text));
                    }
                } else {
                    $options = match ($key) {
                        'listStyle' => self::LISTS,
                        'titleWrapper' => array_combine(self::TAGS, array_map('strtoupper', self::TAGS)),
                        'minLevel', 'maxLevel' => $levels,
                        default => self::sizes(),
                    };
                    printf('<select aria-label="%s" name="%s">', esc_attr($label), esc_attr($name));
                    foreach ($options as $id => $text) {
                        printf('<option value="%s" %s>%s</option>', esc_attr((string) $id), selected($value, $id, false), esc_html($text));
                    }
                    echo '</select>';
                }
                echo '</td></tr>';
            }
            echo '</table>';
        }
        submit_button('Salvar padrões dos blocos');
        echo '</form></div>';
    }
}
