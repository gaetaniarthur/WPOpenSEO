<?php

declare(strict_types=1);

namespace Csgs\Seo;

use WP_Error;

final class RedirectCsv
{
    private const EXPORT = 'csgs_seo_export_redirect_csv';
    private const PREVIEW = 'csgs_seo_preview_redirect_csv';
    private const APPLY = 'csgs_seo_apply_redirect_csv';
    private const MAX_BYTES = 2 * MB_IN_BYTES;
    private const FIELDS = ['rule_id', 'source', 'destination', 'match', 'code', 'active', 'ignore_case',
        'extra_sources', 'priority', 'category', 'starts', 'ends', 'preserve_query', 'trashed', 'automatic', 'extra_categories'];

    public function __construct(private readonly Redirects $redirects)
    {
    }

    public function register(): void
    {
        add_action('admin_post_' . self::EXPORT, [$this, 'export']);
        add_action('admin_post_' . self::PREVIEW, [$this, 'preview']);
        add_action('admin_post_' . self::APPLY, [$this, 'apply']);
    }

    public function panel(): void
    {
        $endpoint = admin_url('admin-post.php');
        $export = wp_nonce_url(add_query_arg('action', self::EXPORT, $endpoint), self::EXPORT);
        printf('<p><a class="button" href="%s">Exportar CSV</a></p>', esc_url($export));
        if (($_GET['csv_applied'] ?? '') === '1') {
            echo '<p role="status">Lote CSV aplicado.</p>';
        }
        $token = $_GET['redirect_csv'] ?? '';
        $batch = is_string($token) && wp_is_uuid($token) ? get_transient($this->key($token)) : false;
        if (is_array($batch)) {
            printf('<h3>Prévia do CSV</h3><p>%d regra(s) nova(s), %d alterada(s) e %d já iguais.</p>',
                $batch['created'], $batch['updated'], $batch['unchanged']);
            if ($batch['rules']) {
                $current = $this->redirects->rules();
                $fields = array_fill_keys(array_diff(self::FIELDS, ['rule_id']), true);
                echo '<ul>';
                foreach ($batch['rules'] as $id => $rule) {
                    $before = $current[$id] ?? null;
                    $label = $before ? sprintf('Atualizar %s → %s', $before['source'], $before['destination'] ?: $before['code']) : 'Criar regra';
                    printf('<li>%s. <code>%s</code> → <code>%s</code> (HTTP %d, origens: %d)',
                        esc_html($label), esc_html($rule['source']), esc_html($rule['destination'] ?: (string) $rule['code']),
                        $rule['code'], count($this->redirects->sources($rule)));
                    echo '<details><summary>Configuração da regra</summary>';
                    if ($before) {
                        printf('<p>Antes</p><pre>%s</pre>', esc_html((string) wp_json_encode(
                            array_intersect_key($before, $fields), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));
                    }
                    printf('<p>Depois</p><pre>%s</pre></details></li>', esc_html((string) wp_json_encode(
                        array_intersect_key($rule, $fields), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)));
                }
                echo '</ul>';
                printf('<form method="post" action="%s"><input type="hidden" name="action" value="%s"><input type="hidden" name="batch" value="%s">',
                    esc_url($endpoint), esc_attr(self::APPLY), esc_attr($token));
                wp_nonce_field(self::APPLY . ':' . $token);
                submit_button('Aplicar lote CSV');
                echo '</form>';
            }
        }
        printf('<form method="post" action="%s" enctype="multipart/form-data"><input type="hidden" name="action" value="%s">',
            esc_url($endpoint), esc_attr(self::PREVIEW));
        wp_nonce_field(self::PREVIEW);
        echo '<p><label>Arquivo CSV <input type="file" name="redirects" accept=".csv,text/csv" required></label></p>';
        echo '<p class="description">Use UTF-8. Para regras novas, informe o caminho em source e o destino em destination. Para atualizar uma regra, use todas as colunas do CSV exportado e mantenha o ID. Limite de 500 regras e 2 MiB.</p>';
        submit_button('Prévia da importação CSV', 'secondary');
        echo '</form>';
    }

    public function export(): void
    {
        $this->authorize();
        check_admin_referer(self::EXPORT);
        nocache_headers();
        header('Content-Type: text/csv; charset=UTF-8');
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: attachment; filename="csgs-seo-redirecionamentos.csv"');
        $stream = fopen('php://output', 'wb');
        fwrite($stream, "\xEF\xBB\xBF");
        fputcsv($stream, self::FIELDS, ',', '"', '', "\r\n");
        foreach ($this->redirects->rules() as $id => $rule) {
            $row = ['rule_id' => $id] + $rule;
            $row['extra_categories'] = wp_json_encode($rule['extra_categories'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $row['extra_sources'] = wp_json_encode($rule['extra_sources'] ?? [], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $fields = array_map(static function (string $key) use ($row): string {
                $value = $row[$key] ?? '';
                $text = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
                return self::escapedCell($text) ? "'" . $text : $text;
            }, self::FIELDS);
            fputcsv($stream, $fields, ',', '"', '', "\r\n");
        }
        fclose($stream);
        exit;
    }

    public function preview(): void
    {
        $this->authorizePost();
        check_admin_referer(self::PREVIEW);
        $upload = $_FILES['redirects'] ?? [];
        $path = $upload['tmp_name'] ?? null;
        if (($upload['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($path) || !is_uploaded_file($path)) {
            wp_die('Envie um arquivo CSV válido.', '', ['response' => 400, 'back_link' => true]);
        }
        $csv = file_get_contents($path, false, null, 0, self::MAX_BYTES + 1);
        $stored = get_option(Redirects::OPTION, null);
        $current = is_array($stored) ? $stored : [];
        $parsed = $this->parse(is_string($csv) ? $csv : '', $current);
        if (is_wp_error($parsed)) {
            wp_die(esc_html($parsed->get_error_message()), '', ['response' => 400, 'back_link' => true]);
        }
        $merged = array_replace($current, $parsed);
        $changes = array_filter($parsed, static function (array $rule, string $id) use ($current): bool {
            $before = $current[$id] ?? [];
            ksort($before);
            ksort($rule);
            return $rule !== $before;
        }, ARRAY_FILTER_USE_BOTH);
        $invalid = $this->redirects->checkRules($merged, array_keys($changes));
        if ($invalid) {
            wp_die(esc_html($invalid->get_error_message()), '', ['response' => 400, 'back_link' => true]);
        }
        $token = wp_generate_uuid4();
        $new = count(array_diff_key($changes, $current));
        if (!set_transient($this->key($token), ['hash' => $this->fingerprint($stored), 'rules' => $changes,
            'created' => $new, 'updated' => count($changes) - $new, 'unchanged' => count($parsed) - count($changes)], 15 * MINUTE_IN_SECONDS)) {
            wp_die('Não foi possível guardar a prévia.', '', ['response' => 500]);
        }
        $this->returnToPanel(['redirect_csv' => $token]);
    }

    public function apply(): void
    {
        $this->authorizePost();
        $token = $_POST['batch'] ?? '';
        if (!is_string($token) || !wp_is_uuid($token)) {
            wp_die('Prévia inválida.', '', ['response' => 400]);
        }
        check_admin_referer(self::APPLY . ':' . $token);
        $batch = get_transient($this->key($token));
        $stored = get_option(Redirects::OPTION, null);
        if (!is_array($batch) || !hash_equals($batch['hash'], $this->fingerprint($stored))) {
            wp_die('A prévia expirou ou as regras mudaram. Gere outra prévia.', '', ['response' => 409, 'back_link' => true]);
        }
        $merged = array_replace(is_array($stored) ? $stored : [], $batch['rules']);
        if ($this->redirects->checkRules($merged, array_keys($batch['rules'])) || !$this->redirects->store($stored, $merged)) {
            wp_die('O lote não foi aplicado. Gere outra prévia.', '', ['response' => 409, 'back_link' => true]);
        }
        delete_transient($this->key($token));
        $this->returnToPanel(['csv_applied' => '1']);
    }

    private function parse(string $csv, array $current): array|WP_Error
    {
        if ($csv === '' || strlen($csv) > self::MAX_BYTES || !preg_match('//u', $csv) || str_contains($csv, "\0")) {
            return new WP_Error('encoding', 'Use um arquivo CSV UTF-8 de até 2 MiB.');
        }
        $csv = str_starts_with($csv, "\xEF\xBB\xBF") ? substr($csv, 3) : $csv;
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, $csv);
        try {
            foreach ([',', ';'] as $separator) {
                rewind($stream);
                $header = fgetcsv($stream, null, $separator, '"', '');
                if (is_array($header) && in_array('source', $header, true) && in_array('destination', $header, true)
                    && count($header) === count(array_unique($header)) && !array_diff($header, self::FIELDS)) {
                    return $this->readRows($stream, $separator, $header, $current, $csv);
                }
            }
            return new WP_Error('header', 'Use o cabeçalho do CSV exportado ou as colunas source,destination.');
        } finally {
            fclose($stream);
        }
    }

    private function readRows(mixed $stream, string $separator, array $header, array $current, string $csv): array|WP_Error
    {
        $rules = [];
        $field = '(?:"(?:[^"]++|"")*+"|[^"\r\n' . $separator . ']*+)';
        for ($line = 2; ; ++$line) {
            $start = ftell($stream);
            $fields = fgetcsv($stream, null, $separator, '"', '');
            if ($fields === false) {
                break;
            }
            $record = substr($csv, $start, ftell($stream) - $start);
            if ($line > 501 || count($fields) !== count($header) || in_array(null, $fields, true)
                || !preg_match('~\A' . $field . '(?:' . $separator . $field . ')*(?:\r\n|\n|\r)?\z~D', $record)) {
                return new WP_Error('row', "Registro $line inválido ou limite de 500 regras excedido.");
            }
            $values = array_combine($header, array_map(static fn (string $field): string =>
                str_starts_with($field, "'") && self::escapedCell(substr($field, 1)) ? substr($field, 1) : $field, $fields));
            $id = strtolower(($values['rule_id'] ?? '') ?: wp_generate_uuid4());
            if (!wp_is_uuid($id) || isset($rules[$id])) {
                return new WP_Error('id', "Registro $line com ID inválido ou repetido.");
            }
            if (isset($current[$id]) && array_diff(self::FIELDS, $header, ['extra_categories'])) {
                return new WP_Error('fields', "Registro $line. Para atualizar uma regra, mantenha todas as colunas do CSV exportado.");
            }
            $values['extra_categories'] ??= wp_json_encode($current[$id]['extra_categories'] ?? []);
            $rule = $this->decodeRule($values);
            if (is_wp_error($rule)) {
                return new WP_Error('rule', "Registro $line. " . $rule->get_error_message());
            }
            if (isset($current[$id]['legacy'])) {
                $rule['legacy'] = $current[$id]['legacy'];
            }
            $rules[$id] = $rule;
        }
        return $rules ?: new WP_Error('empty', 'O arquivo precisa conter pelo menos uma regra.');
    }

    private function decodeRule(array $values): array|WP_Error
    {
        $values['extra_categories'] = json_decode($values['extra_categories'] ?: '[]', true, 3);
        if (!is_array($values['extra_categories']) || !array_is_list($values['extra_categories'])) {
            return new WP_Error('categories', 'Categorias adicionais inválidas.');
        }
        $extra = json_decode(($values['extra_sources'] ?? '') ?: '[]', true, 12);
        $starts = filter_var(($values['starts'] ?? '') ?: '0', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        $ends = filter_var(($values['ends'] ?? '') ?: '0', FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
        if (!is_array($extra) || !array_is_list($extra) || $starts === false || $ends === false || ($starts && $ends && $starts >= $ends)) {
            return new WP_Error('fields', 'Origens adicionais ou agendamento inválidos.');
        }
        foreach ($extra as &$source) {
            if (!is_array($source) || !in_array($source['ignore_case'] ?? false, [true, false, '0', '1'], true)) {
                return new WP_Error('fields', 'Origem adicional inválida.');
            }
            $source['ignore_case'] = in_array($source['ignore_case'] ?? false, [true, '1'], true) ? '1' : '0';
        }
        unset($source);
        foreach (['ignore_case', 'active', 'preserve_query', 'trashed', 'automatic'] as $key) {
            if (!in_array($values[$key] ?? '', ['', '0', '1'], true)) {
                return new WP_Error('flag', "Use 0 ou 1 na coluna $key.");
            }
        }
        $rule = $this->redirects->validate(['extra_sources' => $extra, 'starts' => '', 'ends' => ''] + $values
            + ['match' => 'exact', 'code' => '301', 'active' => '1']);
        if (!is_wp_error($rule)) {
            $rule['starts'] = $starts;
            $rule['ends'] = $ends;
            if (($values['automatic'] ?? '') === '1') {
                $rule['automatic'] = true;
            }
        }
        return $rule;
    }

    private static function escapedCell(string $text): bool
    {
        return preg_match("/^(?:['\t\r\n]|[\\p{Z}\\x00-\\x20\\x7f]*[=+@\\-＝＋＠－])/u", $text) === 1;
    }

    private function fingerprint(mixed $stored): string
    {
        return hash('sha256', serialize($stored));
    }

    private function key(string $token): string
    {
        return 'csgs_redirect_csv_' . get_current_user_id() . '_' . $token;
    }

    private function returnToPanel(array $args): never
    {
        wp_safe_redirect(add_query_arg(['page' => Admin::REDIRECTS] + $args, admin_url('admin.php')), 303);
        exit;
    }

    private function authorize(): void
    {
        if (!current_user_can('seo_maxxing_redirects')) {
            wp_die('Você não tem permissão para gerenciar redirecionamentos.', '', ['response' => 403]);
        }
    }

    private function authorizePost(): void
    {
        $this->authorize();
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
            wp_die('Use o formulário de importação.', '', ['response' => 405]);
        }
    }
}
