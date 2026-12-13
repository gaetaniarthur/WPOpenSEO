<?php

declare(strict_types=1);

namespace Csgs\Seo;

final class Monitor404Admin
{
    public const PAGE = 'csgs-seo-monitor-404';
    private const CLEANUP = 'csgs_seo_prune_404';
    private const DELETE = 'csgs_seo_delete_404';
    private const EXPORT = 'csgs_seo_export_404';

    public function __construct(private readonly Monitor404 $monitor)
    {
    }

    public function register(): void
    {
        add_action('admin_menu', [$this, 'menu'], 12);
        add_action('admin_init', [$this, 'registerOption']);
        add_action('admin_post_' . self::CLEANUP, [$this, 'cleanup']);
        add_action('admin_post_' . self::DELETE, [$this, 'delete']);
        add_action('admin_post_' . self::EXPORT, [$this, 'export']);
    }

    public function menu(): void
    {
        $page = add_submenu_page('csgs-seo', 'Monitor 404', 'Monitor 404', 'seo_maxxing_monitor', self::PAGE, [$this, 'page']);
        if ($page) {
            add_action('load-' . $page, fn () => $this->filters($_GET));
        }
    }

    public function registerOption(): void
    {
        register_setting(self::PAGE, Monitor404::OPTION, [
            'type' => 'array', 'sanitize_callback' => [$this->monitor, 'sanitize'],
        ]);
    }

    public function page(): void
    {
        $this->requireAccess();
        echo '<div class="wrap"><h1>Monitor 404</h1>';
        settings_errors();
        $this->settings();
        $this->logs();
        echo '</div>';
    }

    private function settings(): void
    {
        $options = $this->monitor->options();
        $key = Monitor404::OPTION;
        if ($options['enabled'] && !$this->monitor->ready()) {
            echo '<div class="notice notice-error"><p>O armazenamento do Monitor 404 está indisponível.</p></div>';
        } elseif ($options['enabled'] && $options['detailed'] && !$this->monitor->detailsReady()) {
            echo '<div class="notice notice-error"><p>O modo detalhado está indisponível. A coleta de caminhos continua.</p></div>';
        }
        if ($options['enabled'] && (Settings::rankMathActive() || !(new Settings())->get()['enabled'])) {
            echo '<div class="notice notice-info"><p>A coleta depende do SEO Maxxing ativo como emissor do site.</p></div>';
        }
        printf('<form method="post" action="%s">', esc_url(admin_url('options.php')));
        settings_fields(self::PAGE);
        echo '<h2>Configurações</h2><table class="form-table"><tbody>';
        printf(
            '<tr><th scope="row"><label for="monitor-404-enabled">Monitor 404</label></th><td><input id="monitor-404-enabled" type="checkbox" name="%s[enabled]" value="1" %s aria-describedby="monitor-404-enabled-help"><p class="description" id="monitor-404-enabled-help">Registra os caminhos que retornam 404 quando o WordPress processa a visita.</p></td></tr>',
            esc_attr($key), checked($options['enabled'], true, false),
        );
        printf(
            '<tr><th scope="row"><label for="monitor-404-retention">Retenção em dias</label></th><td><input id="monitor-404-retention" type="number" name="%s[retention]" min="0" max="365" value="%d" class="small-text" aria-describedby="monitor-404-retention-help"><p class="description" id="monitor-404-retention-help">Prazo desde a última ocorrência. Use zero para manter apenas o limite de registros.</p></td></tr>',
            esc_attr($key), (int) $options['retention'],
        );
        printf(
            '<tr><th scope="row"><label for="monitor-404-limit">Limite de registros</label></th><td><input id="monitor-404-limit" type="number" name="%s[limit]" min="1" max="%d" value="%d" class="small-text"><p class="description">O monitor remove os caminhos menos recentes ao atingir o limite.</p></td></tr>',
            esc_attr($key), Monitor404::MAX_ROWS, (int) $options['limit'],
        );
        printf(
            '<tr><th scope="row"><label for="monitor-404-ignore">Caminhos a ignorar</label></th><td><textarea id="monitor-404-ignore" name="%s[ignore]" rows="4" class="large-text code" aria-describedby="monitor-404-ignore-help">%s</textarea><p class="description" id="monitor-404-ignore-help">Informe um caminho por linha. Use /caminho para ignorar um endereço ou /pasta/* para ignorar novos erros abaixo de um prefixo.</p></td></tr>',
            esc_attr($key), esc_textarea(implode("\n", $options['ignore'])),
        );
        printf('<tr><th scope="row"><label for="monitor-404-detailed">Coleta detalhada</label></th><td><input id="monitor-404-detailed" type="checkbox" name="%s[detailed]" value="1" %s aria-describedby="monitor-404-detailed-help"><p class="description" id="monitor-404-detailed-help">Registra o domínio de origem e o agente do navegador da ocorrência detalhada mais recente. A origem é armazenada sem caminho nem parâmetros.</p></td></tr>',
            esc_attr($key), checked($options['detailed'], true, false));
        printf('<tr><th scope="row"><label for="monitor-404-query">Parâmetros permitidos</label></th><td><textarea id="monitor-404-query" name="%s[query_keys]" rows="3" class="large-text code" aria-describedby="monitor-404-query-help">%s</textarea><p class="description" id="monitor-404-query-help">No modo detalhado, informe até 12 nomes, separados por vírgula ou linha, como utm_source. Os valores desses parâmetros distinguem registros do mesmo caminho. Use nomes de parâmetros que não carreguem dados pessoais.</p></td></tr>',
            esc_attr($key), esc_textarea(implode("\n", $options['query_keys'])));
        echo '</tbody></table>';
        submit_button('Salvar alterações', 'primary', 'submit', false);
        echo '</form>';
    }

    private function logs(): void
    {
        [$search, $order, $range] = $this->filters($_GET);
        $maxPage = (int) ceil(Monitor404::MAX_ROWS / Monitor404::PER_PAGE);
        $page = min($maxPage, max(1, (int) filter_var($_GET['paged'] ?? 1, FILTER_VALIDATE_INT)));
        $rows = $this->monitor->rows($search, $order, $page, Monitor404::PER_PAGE + 1, $range);
        $detailed = $this->monitor->options()['detailed'] && $this->monitor->detailsReady();
        $hasNext = count($rows) > Monitor404::PER_PAGE && $page < $maxPage;
        $editor = add_query_arg('page', Admin::REDIRECTS, admin_url('admin.php'));

        echo '<h2>Registros de erros 404</h2>';
        if (($_GET['cleaned'] ?? '') === '1') {
            echo '<div class="notice notice-success is-dismissible"><p>Limpeza do Monitor 404 executada.</p></div>';
        }
        if (($_GET['deleted'] ?? '') === '1') {
            echo '<div class="notice notice-success is-dismissible"><p>Registro excluído.</p></div>';
        }
        printf('<form method="get" action="%s"><input type="hidden" name="page" value="%s">',
            esc_url(admin_url('admin.php')), esc_attr(self::PAGE));
        printf('<label for="monitor-404-search">Buscar caminho</label> <input id="monitor-404-search" type="search" name="s" value="%s" aria-describedby="monitor-404-filter-help"> ',
            esc_attr($search));
        echo '<label for="monitor-404-sort">Ordenar por</label> <select id="monitor-404-sort" name="orderby" aria-describedby="monitor-404-filter-help">';
        printf('<option value="recent"%s>Mais recentes</option><option value="hits"%s>Mais ocorrências</option>',
            selected($order, 'recent', false), selected($order, 'hits', false));
        echo '</select> ';
        echo '<p><label>Data de referência <select name="when"><option value="last">Último acesso</option>'
            . '<option value="first"' . selected($range['when'], 'first', false) . '>Primeiro acesso</option></select></label> ';
        foreach (['date_from' => 'De', 'date_to' => 'Até'] as $field => $label) {
            printf('<label>%s <input type="date" name="%s" value="%s"></label> ', $label, $field, esc_attr($range[$field]));
        }
        printf('<label>Mínimo de ocorrências <input class="small-text" type="number" min="1" name="min_hits" value="%d"></label></p>', $range['min_hits']);
        echo '<p class="description">Dias completos no fuso do site (' . esc_html(wp_timezone_string())
            . '). O total de cada registro inclui todas as ocorrências retidas.</p>';
        submit_button('Filtrar', 'secondary', 'filter', false);
        echo '<p class="description" id="monitor-404-filter-help">Busque por parte do caminho e ordene pela última ocorrência ou pelo total de acessos.</p></form>';
        $endpoint = admin_url('admin-post.php');
        if ($rows) {
            $export = add_query_arg(['action' => self::EXPORT, 's' => rawurlencode($search), 'orderby' => $order] + $range, $endpoint);
            printf('<p><a class="button" href="%s">Exportar resultados em CSV</a></p>', esc_url(wp_nonce_url($export, self::EXPORT)));
            printf('<p><a href="%s">CSV resumido para planilha (ponto e vírgula, sem dados da visita)</a></p>',
                esc_url(wp_nonce_url(add_query_arg('format', 'summary', $export), self::EXPORT)));
        }
        echo '<table class="widefat striped" style="margin-top: 1em"><thead><tr><th scope="col">Caminho</th><th scope="col">Ocorrências</th><th scope="col">Primeiro acesso</th><th scope="col">Último acesso</th>';
        if ($detailed) {
            echo '<th scope="col">Origem da visita</th><th scope="col">Agente do navegador</th>';
        }
        echo '<th scope="col">Ações</th></tr></thead><tbody>';
        foreach (array_slice($rows, 0, Monitor404::PER_PAGE) as $row) {
            $displayPath = '/' . $row['path'] . (empty($row['query_string']) ? '' : '?' . $row['query_string']);
            printf('<tr data-404-path="%s"><td><code>%s</code></td><td>%s</td><td>%s</td><td>%s</td>',
                esc_attr($row['path']), esc_html($displayPath), esc_html(number_format_i18n((int) $row['hits'])),
                esc_html($this->formatDate($row['first_seen'])), esc_html($this->formatDate($row['last_seen'])));
            if ($detailed) {
                printf('<td>%s</td><td>%s</td>', esc_html($row['referer_origin']), esc_html($row['user_agent']));
            }
            printf('<td><a href="%s">Redirecionar</a>', esc_url(add_query_arg('from404', $row['path_hash'], $editor)));
            printf('<form method="post" action="%s"><input type="hidden" name="action" value="%s"><input type="hidden" name="record" value="%s"><input type="hidden" name="s" value="%s"><input type="hidden" name="orderby" value="%s">',
                esc_url($endpoint), esc_attr(self::DELETE), esc_attr($row['path_hash']), esc_attr($search), esc_attr($order));
            foreach ($range as $name => $value) {
                printf('<input type="hidden" name="%s" value="%s">', esc_attr($name), esc_attr((string) $value));
            }
            wp_nonce_field(self::DELETE . ':' . $row['path_hash'], '_wpnonce', false);
            printf('<button class="button-link-delete" type="submit" aria-label="%s">Excluir</button></form></td></tr>',
                esc_attr('Excluir registro ' . $displayPath));
        }
        if (!$rows) {
            printf('<tr><td colspan="%d">Nenhum erro 404 encontrado.</td></tr>', $detailed ? 7 : 5);
        }
        echo '</tbody></table>';

        if ($page > 1 || $hasNext) {
            $base = add_query_arg(['page' => self::PAGE, 's' => rawurlencode($search), 'orderby' => $order] + $range, admin_url('admin.php'));
            echo '<p>';
            if ($page > 1) {
                printf('<a class="button" href="%s">Página anterior</a> ', esc_url(add_query_arg('paged', $page - 1, $base)));
            }
            if ($hasNext) {
                printf('<a class="button" href="%s">Próxima página</a>', esc_url(add_query_arg('paged', $page + 1, $base)));
            }
            echo '</p>';
        }
        if ($this->monitor->ready()) {
            printf('<form method="post" action="%s"><input type="hidden" name="action" value="%s">',
                esc_url(admin_url('admin-post.php')), esc_attr(self::CLEANUP));
            wp_nonce_field(self::CLEANUP);
            submit_button('Limpar registros vencidos e excedentes', 'secondary');
            echo '</form>';
        }
    }

    public function export(): void
    {
        $this->requireAccess();
        check_admin_referer(self::EXPORT);
        [$search, $order, $range] = $this->filters($_GET);
        $summary = ($_GET['format'] ?? '') === 'summary';
        $separator = $summary ? ';' : ',';
        $stream = fopen('php://output', 'wb');
        if ($stream === false) {
            wp_die('Não foi possível iniciar a exportação.', '', ['response' => 500]);
        }
        nocache_headers();
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="csgs-monitor-404.csv"');
        header('X-Content-Type-Options: nosniff');
        fwrite($stream, "\xEF\xBB\xBF");
        $detailed = !$summary && $this->monitor->options()['detailed'] && $this->monitor->detailsReady();
        $columns = ['caminho', 'ocorrencias', 'primeiro_acesso_utc', 'ultimo_acesso_utc'];
        if ($detailed) {
            array_push($columns, 'parametros', 'origem', 'agente_navegador');
        }
        fputcsv($stream, $columns, $separator, '"', '', "\r\n");
        foreach ($this->monitor->rows($search, $order, 1, Monitor404::MAX_ROWS, $range) as $row) {
            $fields = ['/' . $row['path'], $row['hits'], $row['first_seen'], $row['last_seen']];
            if ($detailed) {
                array_push($fields, $row['query_string'], $row['referer_origin'], $row['user_agent']);
            }
            fputcsv($stream, array_map(LinkCsv::spreadsheetText(...), $fields), $separator, '"', '', "\r\n");
        }
        fclose($stream);
        exit;
    }

    public function delete(): void
    {
        $this->requireAccess();
        $hash = $_POST['record'] ?? '';
        if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !is_string($hash) || !preg_match('/^[0-9a-f]{64}$/D', $hash)) {
            wp_die('Registro inválido.', '', ['response' => 400]);
        }
        check_admin_referer(self::DELETE . ':' . $hash);
        [$search, $order, $range] = $this->filters($_POST);
        $deleted = $this->monitor->delete($hash);
        wp_safe_redirect(add_query_arg(['page' => self::PAGE, 's' => rawurlencode($search), 'orderby' => $order,
            'deleted' => $deleted ? '1' : '0'] + $range, admin_url('admin.php')), 303);
        exit;
    }

    private function filters(array $input): array
    {
        $search = $input['s'] ?? '';
        $search = is_string($search) ? wp_check_invalid_utf8(substr(wp_unslash($search), 0, Monitor404::MAX_PATH_LENGTH)) : '';
        $search = trim(preg_replace('/[\x00-\x1f\x7f]/', '', $search) ?? '');
        $range = ['when' => ($input['when'] ?? '') === 'first' ? 'first' : 'last',
            'min_hits' => max(1, (int) filter_var($input['min_hits'] ?? 1, FILTER_VALIDATE_INT))];
        foreach (['date_from', 'date_to'] as $key) {
            $day = $input[$key] ?? '';
            if ($day !== '' && (!is_string($day) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $day, $parts)
                || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]))) {
                wp_die('Data inválida.', '', ['response' => 400, 'back_link' => true]);
            }
            $range[$key] = $day;
        }
        if ($range['date_to'] && $range['date_from'] > $range['date_to']) {
            wp_die('A data inicial deve ser anterior ou igual à final.', '', ['response' => 400, 'back_link' => true]);
        }
        return [$search, ($input['orderby'] ?? '') === 'hits' ? 'hits' : 'recent', $range];
    }

    public function cleanup(): void
    {
        $this->requireAccess();
        check_admin_referer(self::CLEANUP);
        $this->monitor->prune();
        wp_safe_redirect(add_query_arg(['page' => self::PAGE, 'cleaned' => '1'], admin_url('admin.php')), 303);
        exit;
    }

    private function requireAccess(): void
    {
        if (!current_user_can('seo_maxxing_monitor')) {
            wp_die('Você não tem permissão para acessar o Monitor 404.', '', ['response' => 403]);
        }
    }

    private function formatDate(string $utc): string
    {
        return get_date_from_gmt($utc, get_option('date_format') . ' ' . get_option('time_format'));
    }
}
