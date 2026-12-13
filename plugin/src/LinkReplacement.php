<?php

declare(strict_types=1);

namespace Csgs\Seo;

use WP_Error;
use WP_HTML_Tag_Processor;

final class LinkReplacement
{
    private const PREFIX = 'csgs_seo_link_batch_';
    private const LIMIT = 25;
    public const EVENT = 'csgs_seo_link_operation';

    public function __construct(private readonly LinkAudit $audit)
    {
    }

    public function preview(string $from, string $to, string $ids, string $position = '', bool $remove = false, string $anchor = '', bool $follow = false): string|WP_Error
    {
        if ($follow || trim($anchor)!=='') {
            if ($remove || !ctype_digit($ids) || !(int)$ids || !ctype_digit($position) || !(int)$position) {
                return new WP_Error('occurrence','Informe um único ID e a ocorrência para alterar a âncora ou o nofollow. Desmarque a remoção do link.');
            }
            try {
                $edit=LinkEdit::fine($from,$to,(int)$position,$anchor,$follow);
                return $this->prepare([(int)$ids=>[]],$from,$to?:$from,(int)$position,$edit);
            } catch (\InvalidArgumentException $error) {
                return new WP_Error('occurrence',$error->getMessage());
            }
        }
        $from = Settings::url($from);
        $to = $remove ? '' : Settings::url($to);
        if ($from === '' || (!$remove && ($to === '' || $from === $to))) {
            return new WP_Error('invalid_urls', 'Informe a URL atual e, para uma troca, um destino HTTP ou HTTPS diferente.');
        }
        $sources = $ids !== '' ? array_filter(wp_parse_id_list($ids)) : $this->audit->sourcesFor($from);
        $occurrence = $position === '' ? null : filter_var($position, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($occurrence === false || ($remove && $occurrence === null)
            || ($occurrence !== null && ($ids === '' || count($sources) !== 1))) {
            return new WP_Error('invalid_occurrence', 'Para selecionar uma ocorrência, informe um único ID e um número a partir de 1.');
        }
        return $this->prepare(array_fill_keys($sources, [$from => $to]), $from, $to, $occurrence);
    }

    public function previewCsv(array $rules): string|WP_Error
    {
        return $this->prepare($rules, '', '');
    }

    public function advanced(string $field, string $mode, string $from, string $to, string $ids, bool $sensitive): string|WP_Error
    {
        try {
            $edit = new LinkEdit($field, $mode, $from, $to, $sensitive);
            $sources = array_filter(wp_parse_id_list($ids));
            if (!$sources) {
                return new WP_Error('scope', 'Indique os IDs dos conteúdos para a troca avançada.');
            }
            return $this->prepare(array_fill_keys($sources, []), $from, $to, null, $edit);
        } catch (\InvalidArgumentException $error) {
            return new WP_Error('search', $error->getMessage());
        }
    }

    public function forget(array $ids): bool
    {
        global $wpdb;
        $ids = array_unique($ids);
        if (!$ids || count($ids) > 20 || !current_user_can('seo_maxxing_links')) {
            return false;
        }
        $names = [];
        foreach ($ids as $id) {
            $batch = $this->read($id);
            if (!$batch || !in_array($batch['state'], ['applied','partial','reverted'], true)) {
                return false;
            }
            $names[] = self::PREFIX . $id;
        }
        $slots = implode(',', array_fill(0, count($names), '%s'));
        return $wpdb->query($wpdb->prepare("DELETE FROM %i WHERE option_name IN ($slots)", [$wpdb->options, ...$names])) === count($names);
    }

    private function prepare(array $rules, string $from, string $to, ?int $occurrence = null, ?LinkEdit $edit = null): string|WP_Error
    {
        if (count($rules) > self::LIMIT) {
            return new WP_Error('batch_size', 'Selecione até 25 IDs de posts ou páginas por lote.');
        }
        $strict = $from === '';
        $batch = ['state' => 'preview', 'actor' => get_current_user_id(), 'created' => time(), 'from' => $from,
            'to' => $to, 'items' => []];
        if ($occurrence !== null) {
            $batch['occurrence'] = $occurrence;
        }
        $errors = [];
        if ($edit) {
            $batch['operation'] = $edit->field==='occurrence' ? 'Editar ocorrência' : ($edit->field === 'anchor' ? 'Âncora' : 'URL') . ' · ' . LinkEdit::MODES[$edit->mode];
        }
        foreach ($rules as $id => $targets) {
            if (!current_user_can('edit_post', $id) || !($before = $this->snapshot($id))) {
                $errors[] = "Conteúdo $id indisponível para edição.";
                continue;
            }
            $base = $before['permalink'];
            if (!$base) {
                $errors[] = "Conteúdo $id sem URL pública.";
                continue;
            }
            $after = $before;
            $counts = [];
            $total = 0;
            $position = 0;
            $replace = static function (string $href) use ($base, $targets, $occurrence, &$position, &$counts, &$total): ?string {
                $url = LinkExtractor::absoluteUrl($href, $base);
                if (!isset($targets[$url])) {
                    return null;
                }
                if ($occurrence !== null && ++$position !== $occurrence) {
                    return null;
                }
                $counts[$url] = ($counts[$url] ?? 0) + 1;
                ++$total;
                $fragment = explode('#', $href, 2)[1] ?? '';
                $destination = $targets[$url];
                return $destination . ($destination !== '' && $fragment !== '' ? '#' . $fragment : '');
            };
            $widgets = [];
            if ($edit) {
                $edit->base = $base;
                $edit->count = 0;
                $edit->examples = [];
                $replace = $edit;
            }
            if ($before['mode'] !== 'builder' || $occurrence === null) {
                $after['content'] = $this->html($before['content'], $replace);
            }
            if ($before['mode'] === 'builder') {
                $elements = json_decode($before['elementor'], false, 128);
                if (!is_array($elements)) {
                    $errors[] = "Conteúdo $id com documento Elementor inválido.";
                    continue;
                }
                $counts = [];
                $total = 0;
                if ($edit) {
                    $edit->count = 0;
                    $edit->examples = [];
                }
                $this->elements($elements, $replace, $total, $widgets);
                $after['elementor'] = wp_json_encode($elements, JSON_PRESERVE_ZERO_FRACTION, 128);
                if ($after['elementor'] === false) {
                    $errors[] = "Conteúdo $id com documento Elementor inválido.";
                    continue;
                }
            }
            if ($edit) {
                $total = $edit->count;
            }
            $changes = [];
            if ($strict) {
                foreach ($targets as $url => $destination) {
                    if (isset($counts[$url])) {
                        $changes[] = ['from' => $url, 'to' => $destination, 'count' => $counts[$url]];
                    } else {
                        $errors[] = "Conteúdo $id sem ocorrência editável para $url.";
                    }
                }
            }
            if ($total > 0) {
                $batch['items'][$id] = ['before' => $before, 'after' => $after, 'count' => $total,
                    'widgets' => $widgets, 'changes' => $changes, 'examples' => $edit?->examples ?? []];
            }
        }
        if ($strict && $errors) {
            return new WP_Error('csv_scope', implode("\n", array_slice($errors, 0, 50))
                . (count($errors) > 50 ? "\nMais problemas no lote: " . (count($errors) - 50) . '.' : ''));
        }
        if (!$batch['items']) {
            if ($edit && $edit->field==='occurrence') return new WP_Error('not_found','Ocorrência ausente ou sem alteração. Confira o ID, a posição e o estado do link.');
            if ($occurrence !== null && !$errors) {
                return new WP_Error('missing_occurrence', "Foram encontradas $position ocorrências editáveis da URL. Confira o número escolhido.");
            }
            return new WP_Error('empty', 'Nenhuma ocorrência editável. Confira a URL e os conteúdos selecionados.');
        }
        global $wpdb;
        $payload = wp_json_encode($batch);
        if ($payload === false || strlen($payload) > 8 * MB_IN_BYTES) {
            return new WP_Error('large_batch', 'Use menos conteúdos por lote. A prévia ultrapassou 8 MiB.');
        }
        $wpdb->query($wpdb->prepare(
            "DELETE FROM %i WHERE option_name LIKE %s AND CASE WHEN JSON_VALID(option_value) THEN
             JSON_UNQUOTE(JSON_EXTRACT(option_value,'$.state'))='preview' AND JSON_EXTRACT(option_value,'$.created')<%d END LIMIT 50",
            $wpdb->options, $wpdb->esc_like(self::PREFIX) . '%', time() - HOUR_IN_SECONDS,
        ));
        $id = wp_generate_uuid4();
        return $wpdb->insert($wpdb->options, ['option_name' => self::PREFIX . $id, 'option_value' => $payload,
            'autoload' => 'off']) === 1 ? $id : new WP_Error('storage', 'A prévia não pôde ser gravada.');
    }

    public function read(string $id, bool $lock = false): ?array
    {
        if (!wp_is_uuid($id)) {
            return null;
        }
        global $wpdb;
        $query = 'SELECT option_value FROM %i WHERE option_name=%s' . ($lock ? ' FOR UPDATE' : '');
        $value = $wpdb->get_var($wpdb->prepare($query, $wpdb->options, self::PREFIX . $id));
        $batch = is_string($value) ? json_decode($value, true) : null;
        return is_array($batch) && $batch['actor'] === get_current_user_id() ? $batch : null;
    }

    public function history(string $state = '', int $page = 1): array
    {
        global $wpdb;
        $filter = in_array($state, ['applied', 'partial', 'reverted'], true) ? [$state] : ['applied', 'partial', 'reverted'];
        $states = implode(',', array_fill(0, count($filter), '%s'));
        return $wpdb->get_results($wpdb->prepare(
            "SELECT option_name, JSON_UNQUOTE(JSON_EXTRACT(option_value,'$.state')) state,
                JSON_EXTRACT(option_value,'$.created') created, JSON_LENGTH(option_value,'$.items') contents,
                JSON_UNQUOTE(JSON_EXTRACT(option_value,'$.from')) old_url, JSON_UNQUOTE(JSON_EXTRACT(option_value,'$.to')) new_url
             FROM %i WHERE option_name LIKE %s AND CASE WHEN JSON_VALID(option_value) THEN
             JSON_EXTRACT(option_value,'$.actor')=%d AND JSON_UNQUOTE(JSON_EXTRACT(option_value,'$.state')) IN ($states)
             END ORDER BY option_id DESC LIMIT 21 OFFSET %d",
            [$wpdb->options, $wpdb->esc_like(self::PREFIX) . '%', get_current_user_id(), ...$filter, 20 * ($page - 1)],
        ), ARRAY_A) ?: [];
    }

    public function schedule(string $id, bool $undo, array $selected): true|WP_Error
    {
        $batch = $this->read($id);
        if (!$batch || !current_user_can('seo_maxxing_links') || (!$undo && $batch['state'] !== 'preview')
            || ($undo && !in_array($batch['state'], ['applied', 'partial'], true))) {
            return new WP_Error('state', 'Lote indisponível.');
        }
        $ids = array_values(array_intersect(array_keys($batch['items']), wp_parse_id_list($selected)));
        if (!$ids || !wp_schedule_single_event(time() + 5, self::EVENT, [$id, $batch['actor'], $undo, $ids])) {
            return new WP_Error('schedule', 'Selecione os conteúdos e confira se a operação já foi agendada.');
        }
        set_transient(self::EVENT . $id, 'Operação agendada. Atualize a página para acompanhar.', HOUR_IN_SECONDS);
        return true;
    }

    public function process(string $id, int $actor, bool $undo, array $ids): void
    {
        $previous = get_current_user_id();
        try {
            wp_set_current_user($actor);
            $result = current_user_can('seo_maxxing_links') ? $this->apply($id, $undo, $ids)
                : new WP_Error('access', 'Permissão de administrador revogada.');
            set_transient(self::EVENT . $id, is_wp_error($result) ? $result->get_error_message() : 'Operação concluída.', HOUR_IN_SECONDS);
        } finally {
            wp_set_current_user($previous);
        }
    }

    public function apply(string $id, bool $undo, array $selected): true|WP_Error
    {
        global $wpdb;
        $engines = $wpdb->get_col($wpdb->prepare(
            'SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME IN (%s,%s,%s)',
            $wpdb->posts, $wpdb->postmeta, $wpdb->options,
        ));
        if (count($engines) !== 3 || array_diff(array_map('strtolower', $engines), ['innodb'])
            || $wpdb->query('START TRANSACTION') === false) {
            return new WP_Error('transaction', 'A operação exige tabelas InnoDB disponíveis.');
        }
        $committed = false;
        try {
            $batch = $this->read($id, true);
            $expected = $undo ? 'applied' : 'preview';
            $done = $undo ? 'reverted' : 'applied';
            if (($batch['state'] ?? '') === $done || (!$undo && ($batch['state'] ?? '') === 'partial')) {
                return true;
            }
            if (!$batch || ($batch['state'] !== $expected && !($undo && $batch['state'] === 'partial'))
                || (!$undo && $batch['created'] < time() - HOUR_IN_SECONDS)) {
                return new WP_Error('state', 'Lote indisponível ou prévia expirada.');
            }
            if (!$undo) {
                $batch['items'] = array_intersect_key($batch['items'], array_fill_keys(wp_parse_id_list($selected), true));
            }
            $items = $batch['items'];
            if ($undo) {
                $items = array_diff_key($items, $batch['restored'] ?? []);
                if ($selected) {
                    $items = array_intersect_key($items, array_flip(wp_parse_id_list($selected)));
                }
            }
            if (!$items) {
                return new WP_Error('selection', 'Selecione pelo menos um conteúdo da prévia.');
            }
            ksort($items, SORT_NUMERIC);
            $check = $undo ? 'after' : 'before';
            $write = $undo ? 'before' : 'after';
            foreach ($items as $postId => $item) {
                if (!current_user_can('edit_post', $postId) || $this->snapshot($postId, true) !== $item[$check]) {
                    return new WP_Error('conflict', "O conteúdo $postId mudou ou não está disponível para edição. O lote foi preservado.");
                }
                if (!$this->write($postId, $item[$check], $item[$write])) {
                    return new WP_Error('storage', 'Falha de gravação. O lote foi preservado.');
                }
            }
            $batch['state'] = $done;
            if ($undo) {
                $batch['restored'] = ($batch['restored'] ?? []) + array_fill_keys(array_keys($items), time());
                if (count($batch['restored']) < count($batch['items'])) {
                    $batch['state'] = 'partial';
                }
            } else {
                $batch['applied_at'] = time();
            }
            if ($wpdb->update($wpdb->options, ['option_value' => wp_json_encode($batch)], ['option_name' => self::PREFIX . $id]) !== 1
                || $wpdb->query('COMMIT') === false) {
                return new WP_Error('storage', 'O lote não pôde ser concluído.');
            }
            $committed = true;
        } finally {
            if (!$committed) {
                $wpdb->query('ROLLBACK');
            }
        }
        $urls = [];
        foreach (array_keys($items) as $postId) {
            clean_post_cache($postId);
            wp_cache_delete($postId, 'post_meta');
            delete_post_meta($postId, '_elementor_element_cache');
            do_action('csgs_seo_link_content_changed', $postId);
            $urls[] = get_permalink($postId);
        }
        do_action('csgs_seo/sitemap/after_batch');
        if (is_callable([\Csgs\Seo\CacheEvents::class, 'renovar_urls'])) {
            \Csgs\Seo\CacheEvents::renovar_urls($urls);
        }
        return true;
    }

    public function snapshot(int $id, bool $lock = false): ?array
    {
        global $wpdb;
        $suffix = $lock ? ' FOR UPDATE' : '';
        $post = $wpdb->get_row($wpdb->prepare(
            "SELECT post_content,post_status,post_password,post_type,post_name,post_parent,post_author,post_date
             FROM %i WHERE ID=%d$suffix", $wpdb->posts, $id,
        ), ARRAY_A);
        if (!$post || $post['post_status'] !== 'publish' || $post['post_password'] !== ''
            || !in_array($post['post_type'], Settings::TYPES, true)) {
            return null;
        }
        $meta = $wpdb->get_results($wpdb->prepare(
            "SELECT meta_id,meta_key,meta_value FROM %i WHERE post_id=%d AND meta_key IN ('_elementor_data','_elementor_edit_mode')
             ORDER BY meta_id$suffix", $wpdb->postmeta, $id,
        ), ARRAY_A);
        if ($wpdb->last_error !== '' || count($meta) !== count(array_unique(array_column($meta, 'meta_key')))) {
            return null;
        }
        $meta = array_column($meta, null, 'meta_key');
        return ['content' => $post['post_content'], 'type' => $post['post_type'], 'permalink' => get_permalink($id),
            'route' => [$post['post_name'], $post['post_parent'], $post['post_author'], $post['post_date']],
            'mode' => $meta['_elementor_edit_mode']['meta_value'] ?? '', 'mode_id' => (int) ($meta['_elementor_edit_mode']['meta_id'] ?? 0),
            'elementor' => $meta['_elementor_data']['meta_value'] ?? '', 'elementor_id' => (int) ($meta['_elementor_data']['meta_id'] ?? 0)];
    }

    public function write(int $id, array $before, array $after): bool
    {
        global $wpdb;
        if ($before['elementor'] !== $after['elementor'] && $wpdb->update($wpdb->postmeta,
            ['meta_value' => $after['elementor']], ['meta_id' => $before['elementor_id']]) !== 1) {
            return false;
        }
        return $wpdb->update($wpdb->posts, ['post_content' => $after['content'], 'post_modified' => current_time('mysql'),
            'post_modified_gmt' => current_time('mysql', true)], ['ID' => $id]) !== false;
    }

    private function html(string $content, callable $replace): string
    {
        if ($replace instanceof LinkEdit) {
            return $replace->html($content, $replace->base);
        }
        $processor = new WP_HTML_Tag_Processor($content);
        while ($processor->next_tag('A')) {
            $href = $processor->get_attribute('href');
            if (is_string($href) && ($replacement = $replace($href)) !== null) {
                if ($replacement === '') {
                    foreach (['href', 'target', 'rel', 'download', 'ping', 'hreflang', 'type', 'referrerpolicy'] as $attribute) {
                        $processor->remove_attribute($attribute);
                    }
                } else {
                    $processor->set_attribute('href', $replacement);
                }
            }
        }
        return $processor->get_updated_html();
    }

    private function elements(array $elements, callable $replace, int &$total, array &$widgets): void
    {
        foreach ($elements as $element) {
            if (is_object($element->settings ?? null)) {
                $previous = $total;
                $this->settings($element->settings, $replace);
                if ($replace instanceof LinkEdit) {
                    $total = $replace->count;
                }
                $changed = $total - $previous;
                if ($changed > 0) {
                    $widgets[] = [
                        'name' => sanitize_key((string) ($element->widgetType ?? $element->elType ?? '')),
                        'id' => sanitize_key((string) ($element->id ?? '')),
                        'count' => $changed,
                    ];
                }
            }
            if (is_array($element->elements ?? null)) {
                $this->elements($element->elements, $replace, $total, $widgets);
            }
        }
    }

    private function settings(object|array &$settings, callable $replace): void
    {
        foreach ($settings as $key => &$value) {
            if (is_object($value) && LinkExtractor::isLinkControl((string) $key) && is_string($value->url ?? null)) {
                if ($replace instanceof LinkEdit && $replace->field==='occurrence') {
                    $replace->widget($settings,(string)$key,$value);
                    continue;
                }
                $replacement = $replace($value->url);
                if ($replacement !== null) {
                    $value->url = $replacement;
                }
            } elseif ((is_object($value) || is_array($value)) && !str_starts_with((string) $key, '__')) {
                $this->settings($value, $replace);
            } elseif (is_string($value) && LinkExtractor::isHtmlSetting((string) $key)) {
                $value = $this->html($value, $replace);
            }
        }
        unset($value);
    }
}
