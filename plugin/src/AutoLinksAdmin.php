<?php

declare(strict_types=1);

namespace Csgs\Seo;

use WP_Error;

final class AutoLinksAdmin
{
    private const PAGE = 'csgs-seo-autolinks';
    private ?array $form = null;
    private string $error = '';

    public function register(): void
    {
        add_action('admin_menu', [$this, 'menu']);
        add_action('admin_post_csgs_seo_autolink_preview', [$this, 'preview']);
        add_action('add_meta_boxes', static function (string $type): void {
            if (in_array($type, Settings::types(), true)) {
                add_meta_box('csgs-seo-autolinks', 'Links automáticos', static function (\WP_Post $post): void {
                    wp_nonce_field('csgs_autolinks_' . $post->ID, 'csgs_autolinks_nonce', false);
                    echo '<label><input name="csgs_autolinks_off" type="checkbox" value="1"'
                        . checked(AutoLinks::disabled($post->ID), true, false) . '> Desativar neste conteúdo</label>';
                }, $type, 'side');
            }
        });
        add_action('save_post', static function (int $id): void {
            $nonce = $_POST['csgs_autolinks_nonce'] ?? null;
            if (is_string($nonce) && wp_verify_nonce($nonce, 'csgs_autolinks_' . $id)
                && current_user_can('edit_post', $id) && !wp_is_post_revision($id) && !wp_is_post_autosave($id)) {
                $off = ($_POST['csgs_autolinks_off'] ?? '') === '1';
                if (AutoLinks::disabled($id) !== $off) {
                    update_post_meta($id, AutoLinks::DISABLED, $off ? '1' : '0');
                }
            }
        });
    }

    public function menu(): void
    {
        $page = add_submenu_page('csgs-seo', 'Links automáticos', 'Links automáticos', 'seo_maxxing_links', self::PAGE, [$this, 'page']);
        if ($page) {
            add_action('load-' . $page, [$this, 'save']);
        }
    }

    public function save(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            return;
        }
        $this->requireAccess();
        check_admin_referer(self::PAGE);
        $this->form = [
            'enabled' => $this->input('enabled') === '1',
            'limit' => $this->input('limit'),
            'excluded' => $this->input('excluded'),
            'types' => array_values(array_intersect(Settings::types(), array_filter((array) ($_POST['types'] ?? []), 'is_string'))),
            'term_ids' => $this->input('term_ids'),
            'classes' => $this->input('classes'),
            'headings' => $this->input('headings') === '1',
            'case_sensitive' => $this->input('case_sensitive') === '1',
            'partial' => $this->input('partial') === '1',
            'rules' => $this->input('rules'),
        ];
        $options = $this->validate($this->form);
        if ($options instanceof WP_Error) {
            $this->error = $options->get_error_message();
            return;
        }
        if ($options !== AutoLinks::options() && !update_option(AutoLinks::OPTION, $options, false)) {
            $this->error = 'Não foi possível salvar os mapas.';
            return;
        }
        wp_safe_redirect(add_query_arg('updated', '1', $this->url()));
        exit;
    }

    public function preview(): void
    {
        $this->requireAccess();
        check_admin_referer(AutoLinks::PREVIEW);
        $input = $this->input('post_id');
        $id = ctype_digit($input) ? (int) $input : 0;
        $post = AutoLinks::publicPost($id);
        if (!$post || !current_user_can('edit_post', $id)) {
            wp_die('Informe o ID de um conteúdo publicado e público que você possa editar.', '', ['response' => 400]);
        }
        wp_safe_redirect(add_query_arg(AutoLinks::PREVIEW, wp_create_nonce(AutoLinks::PREVIEW . '_' . $id), get_permalink($post)));
        exit;
    }

    public function page(): void
    {
        $this->requireAccess();
        $form = $this->form;
        if ($form === null) {
            $form = AutoLinks::options();
            $rules = [];
            foreach ($form['maps'] as $map) {
                $post = AutoLinks::publicPost($map['id']);
                $rules[] = implode(' | ', [$post ? get_permalink($post) : $map['url'], ...$map['terms']]);
            }
            $form['rules'] = implode("\n", $rules);
            $form['excluded'] = implode(', ', $form['excluded']);
            $form['term_ids'] = implode(', ', $form['term_ids']);
            $form['classes'] = implode(', ', $form['classes']);
        }
        echo '<div class="wrap"><h1>Links automáticos</h1>';
        if ($this->error !== '') {
            echo '<div class="notice notice-error"><p>' . esc_html($this->error) . '</p></div>';
        } elseif (isset($_GET['updated'])) {
            echo '<div class="notice notice-success"><p>Mapas salvos.</p></div>';
        }
        echo '<form method="post" action="' . esc_url($this->url()) . '">';
        wp_nonce_field(self::PAGE);
        echo '<p><label><input type="checkbox" name="enabled" value="1"' . checked($form['enabled'], true, false)
            . '> Inserir links automáticos no site</label></p>';
        echo '<p><label for="csgs-autolink-limit">Máximo de links por página</label> '
            . '<input id="csgs-autolink-limit" type="number" name="limit" min="1" max="10" required value="'
            . esc_attr((string) $form['limit']) . '"></p>';
        echo '<p><label for="csgs-autolink-excluded">IDs de conteúdos excluídos</label><br>'
            . '<input class="regular-text" id="csgs-autolink-excluded" name="excluded" value="' . esc_attr($form['excluded'])
            . '" aria-describedby="csgs-autolink-excluded-help"><br>'
            . '<span class="description" id="csgs-autolink-excluded-help">Separe os IDs por vírgulas.</span></p>';
        echo '<fieldset><legend>Excluir tipos de conteúdo</legend>';
        foreach (Settings::types() as $type) {
            printf('<label><input type="checkbox" name="types[]" value="%s"%s> %s</label> ',
                esc_attr($type), checked(in_array($type, $form['types'], true), true, false),
                esc_html(get_post_type_object($type)->labels->name));
        }
        echo '</fieldset>';
        foreach (['term_ids' => 'Excluir conteúdos pelos IDs de categorias, tags ou outros termos',
            'classes' => 'Ignorar trechos com estas classes CSS (sem ponto)'] as $key => $label) {
            printf('<p><label>%s<br><input class="regular-text" name="%s" value="%s"></label> Separe por vírgulas.</p>',
                esc_html($label), $key, esc_attr($form[$key]));
        }
        foreach (['headings' => 'Permitir links nos títulos H1 a H6', 'case_sensitive' => 'Diferenciar maiúsculas e minúsculas',
            'partial' => 'Permitir correspondência dentro de palavras'] as $key => $label) {
            printf('<p><label><input type="checkbox" name="%s" value="1"%s> %s</label></p>', $key, checked($form[$key], true, false), esc_html($label));
        }
        echo '<p><label for="csgs-autolink-rules">Mapas de palavras-chave</label><br>'
            . '<textarea class="large-text code" id="csgs-autolink-rules" name="rules" rows="10" maxlength="25000" '
            . 'aria-describedby="csgs-autolink-rules-help">' . esc_textarea($form['rules']) . '</textarea>'
            . '<span class="description" id="csgs-autolink-rules-help">Um destino público do site por linha. '
            . 'Use o formato <code>/pagina/ | palavra-chave | variação opcional</code>. '
            . 'O limite é de 100 termos. Cada destino recebe até um link por página.</span></p>';
        submit_button('Salvar alterações');
        echo '</form><hr><h2>Prévia</h2><p>Use os mapas salvos para destacar as inserções em um conteúdo publicado, '
            . 'mesmo com a inserção no site desativada.</p><form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        wp_nonce_field(AutoLinks::PREVIEW);
        echo '<input type="hidden" name="action" value="csgs_seo_autolink_preview">'
            . '<label for="csgs-autolink-post">ID do conteúdo</label> '
            . '<input type="number" id="csgs-autolink-post" name="post_id" min="1" required> ';
        submit_button('Abrir prévia', 'secondary', 'submit', false);
        echo '</form></div>';
    }

    private function validate(array $form): array|WP_Error
    {
        if (!preg_match('/^(?:[1-9]|10)$/D', $form['limit']) || strlen($form['rules']) > 25000 || strlen($form['excluded']) > 4000) {
            return new WP_Error('limits', 'Confira os limites de caracteres e o máximo de 1 a 10 links por página.');
        }
        $excluded = [];
        foreach (preg_split('/[\s,]+/', $form['excluded'], -1, PREG_SPLIT_NO_EMPTY) as $id) {
            if (!ctype_digit($id) || (int) $id < 1 || strlen($id) > 18 || count($excluded) >= 200) {
                return new WP_Error('excluded', 'Informe até 200 IDs de conteúdos válidos.');
            }
            $excluded[(int) $id] = (int) $id;
        }
        $termsExcluded = [];
        foreach (preg_split('/[\s,]+/', $form['term_ids'], -1, PREG_SPLIT_NO_EMPTY) as $term) {
            if (!ctype_digit($term) || strlen($term) > 18 || count($termsExcluded) >= 200 || !get_term((int) $term) instanceof \WP_Term) {
                return new WP_Error('term_ids', 'Informe até 200 IDs de termos existentes.');
            }
            $termsExcluded[] = (int) $term;
        }
        $classes = preg_split('/[\s,]+/', $form['classes'], -1, PREG_SPLIT_NO_EMPTY);
        if (count($classes) > 30 || array_filter($classes, static fn ($value) => !preg_match('/^[\w-]{1,80}$/D', $value))) {
            return new WP_Error('classes', 'Informe até 30 classes com letras, números, hífen ou sublinhado.');
        }
        $maps = [];
        $used = [];
        foreach (preg_split('/\r\n|\n|\r/', $form['rules']) as $index => $rule) {
            if (trim($rule) === '') {
                continue;
            }
            $parts = array_map('trim', explode('|', $rule));
            $input = array_shift($parts);
            $url = LinkExtractor::absoluteUrl($input, home_url('/'));
            $id = !str_contains($input, '#') && AutoLinks::destinationKey($url) !== '' ? url_to_postid($url) : 0;
            $post = AutoLinks::publicPost($id);
            if (!$post || isset($maps[$id]) || !$parts) {
                return new WP_Error('rule', sprintf('Linha %d. Informe um destino público do site ainda não mapeado e uma palavra-chave.', $index + 1));
            }
            $terms = [];
            foreach ($parts as $part) {
                $term = trim(preg_replace('/\s+/u', ' ', $part) ?? '');
                $key = $form['case_sensitive'] ? $term : mb_strtolower($term, 'UTF-8');
                if (!preg_match('/[\p{L}\p{N}]/u', $term) || strlen($term) > 100 || isset($used[$key]) || count($used) >= 100) {
                    return new WP_Error('term', sprintf('Linha %d. Use termos únicos de até 100 bytes, com pelo menos uma letra ou número.', $index + 1));
                }
                $used[$key] = true;
                $terms[] = $term;
            }
            $maps[$id] = ['id' => $id, 'url' => get_permalink($post), 'terms' => $terms];
        }
        unset($form['rules']);
        return array_replace($form, ['limit' => (int) $form['limit'], 'excluded' => array_values($excluded),
            'term_ids' => $termsExcluded, 'classes' => $classes, 'maps' => array_values($maps)]);
    }

    private function requireAccess(): void
    {
        if (!current_user_can('seo_maxxing_links')) {
            wp_die('Sem permissão para gerenciar links automáticos.', '', ['response' => 403]);
        }
    }

    private function input(string $key): string
    {
        return is_string($_POST[$key] ?? null) ? wp_unslash($_POST[$key]) : '';
    }

    private function url(): string
    {
        return add_query_arg('page', self::PAGE, admin_url('admin.php'));
    }
}
