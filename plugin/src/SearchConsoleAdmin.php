<?php

declare(strict_types=1);

namespace Csgs\Seo;

use Csgs\Seo\SearchConsoleStore as Store;

final class SearchConsoleAdmin
{
    private const PAGE = 'csgs-seo-search-console';
    private const ACTION = 'csgs_gsc';
    private const TABS = ['day'=>'Datas','page'=>'Páginas','term'=>'Consultas','country'=>'Países','inspection'=>'Inspeções','settings'=>'Conexão e fila'];
    private const MSG = [
        'connected'=>'Conta conectada. Selecione a propriedade.', 'saved'=>'Preferências salvas.',
        'forgot'=>'Autorização removida deste WordPress. Para revogar o acesso, use a conta Google.',
        'queued'=>'Solicitação incluída na fila. Endereços e datas repetidos são agrupados.',
        'processed'=>'Lote processado.', 'empty'=>'Nenhum item pronto neste momento.', 'canceled'=>'Fila cancelada.',
        'quota'=>'Limite diário de inspeções atingido.', 'retry'=>'Falha temporária. Nova tentativa agendada.',
        'failed'=>'Operação interrompida. Confira a autorização, a propriedade e os valores informados.',
        'busy'=>'Já existe uma coleta em andamento.', 'paused'=>'Escolha uma propriedade autorizada.',
        'invalid'=>'Confira as datas, as URLs e a conexão.', 'refreshed'=>'Propriedades atualizadas.',
    ];

    public function __construct(private SearchConsole $gsc)
    {
    }

    public function register(): void
    {
        add_action('admin_menu', function (): void {
            add_submenu_page('csgs-seo','Google Search Console','Search Console','seo_maxxing_search',self::PAGE,[$this,'page']);
        },12);
        add_action('admin_post_' . self::ACTION,[$this,'handle']);
        add_action('admin_post_csgs_gsc_callback',[$this,'callback']);
    }

    private function access(): void
    {
        if (!current_user_can('seo_maxxing_search')) {
            wp_die('Acesso negado.','',['response'=>403]);
        }
    }

    private function input(string $key, ?array $source = null): string
    {
        $value = ($source ?? $_GET)[$key] ?? '';
        return is_string($value) ? trim(wp_unslash($value)) : '';
    }

    private function url(array $args = []): string
    {
        return add_query_arg(['page'=>self::PAGE]+$args,admin_url('admin.php'));
    }

    private function finish(string $message): never
    {
        wp_safe_redirect($this->url(['view'=>'settings','result'=>$message]),303);
        exit;
    }

    public function callback(): void
    {
        $this->access();
        header('Referrer-Policy: no-referrer');
        try {
            $this->gsc->client->authorize($this->input('state'),$this->input('code'));
            $this->gsc->pause();
            $this->gsc->client->properties();
            $this->finish('connected');
        } catch (\Throwable $error) {
            $this->finish('failed');
        }
    }

    public function handle(): void
    {
        $this->access();
        if ($_SERVER['REQUEST_METHOD']!=='POST') {
            wp_die('Use POST.','',['response'=>405]);
        }
        $op = $this->input('op',$_POST);
        check_admin_referer(self::ACTION . $op);
        try {
            switch ($op) {
                case 'connect':
                    wp_redirect($this->gsc->client->authorization(),303);
                    exit;
                case 'forget':
                    $this->gsc->pause();
                    $this->gsc->client->forget();
                    $this->finish('forgot');
                case 'refresh':
                    $this->gsc->client->properties();
                    $this->finish('refreshed');
                case 'select':
                    $this->gsc->select($this->input('property',$_POST),isset($_POST['auto']),
                        (int)$this->input('inspect_limit',$_POST),(int)$this->input('inspect_days',$_POST) ?: 30);
                    $this->finish('saved');
                case 'sync':
                    $this->gsc->range($this->input('start',$_POST),$this->input('end',$_POST));
                    $this->finish('queued');
                case 'inspect':
                    $urls = preg_split('/\R/',$this->input('urls',$_POST));
                    $this->gsc->queue('inspect',array_filter(array_map('trim',$urls),'strlen'));
                    $this->finish('queued');
                case 'run':
                    $this->finish($this->gsc->work());
                case 'cancel':
                    if (!isset($_POST['confirm']) || !$this->gsc->property()) {
                        break;
                    }
                    $this->gsc->cancel();
                    $this->finish('canceled');
                case 'export':
                    $this->export();
            }
        } catch (\Throwable $e) {
            $this->finish($e->getCode() ? 'failed' : 'invalid');
        }
        $this->finish('invalid');
    }

    private function form(string $op): void
    {
        printf('<form method="post" action="%s"><input type="hidden" name="action" value="%s"><input type="hidden" name="op" value="%s"><input type="hidden" name="_wpnonce" value="%s">',
            esc_url(admin_url('admin-post.php')),self::ACTION,esc_attr($op),esc_attr(wp_create_nonce(self::ACTION . $op)));
    }

    private function submit(string $text, bool $primary = false): void
    {
        submit_button($text,$primary?'primary':'secondary','',false);
        echo '</form>';
    }

    private function settings(): void
    {
        $client = $this->gsc->client;
        echo '<h2>Autorização do Google</h2><p>O acesso é somente para leitura. Use um cliente OAuth para aplicativo da Web e cadastre o retorno abaixo.</p>';
        printf('<p><code>%s</code></p>',esc_html($client::callback()));
        if (!$client->configured()) {
            echo '<p>Defina <code>CSGS_GSC_CLIENT_ID</code> e <code>CSGS_GSC_CLIENT_SECRET</code> na configuração privada do WordPress. Use HTTPS ou localhost e habilite a extensão Sodium.</p>';
        } else {
            $this->form('connect');
            $this->submit($client->connected()?'Reconectar conta':'Conectar ao Google',true);
        }
        if (get_option($client::TOKEN)) {
            $this->form('forget');
            $this->submit('Desconectar deste WordPress');
        }
        if (!$client->connected()) {
            return;
        }
        $this->form('refresh');
        $this->submit('Atualizar propriedades');
        $sites = get_option($client::PROPERTIES,[]);
        if (!$sites) {
            echo '<p>Nenhuma propriedade compatível com o endereço do WordPress. Confira o acesso no Google e a verificação de propriedade em Padrões do site.</p>';
            return;
        }
        $this->form('select');
        echo '<p><label>Propriedade <select name="property" required><option value="">Selecione</option>';
        foreach ($sites as $site) {
            printf('<option value="%s" %s>%s</option>',esc_attr($site),selected($this->gsc->property(),$site,false),esc_html($site));
        }
        echo '</select></label></p><p><label><input type="checkbox" name="auto" ' . checked(get_option(SearchConsole::AUTO),1,false) . '> Coletar desempenho diariamente pelo WP-Cron</label></p>';
        $inspection=SearchConsole::inspections();
        printf('<p><label>Inspeções automáticas por dia <input type="number" min="0" max="100" name="inspect_limit" value="%d"></label> <label>Renovar após <input type="number" min="1" max="365" name="inspect_days" value="%d"> dias</label></p>',$inspection['limit'],$inspection['days']);
        echo '<p class="description">Zero desativa a inspeção automática. O WP-Cron prioriza páginas públicas indexáveis sem inspeção, modificadas ou antigas. A inspeção consulta o estado da URL no Google.</p>';
        $this->submit('Salvar propriedade',true);
        if (!$this->gsc->property()) {
            return;
        }
        $status = $this->gsc->status();
        echo '<h2>Sincronização</h2>';
        if ($scan=$status['discovery']??null) printf('<p>Última seleção em %s · %d páginas examinadas · %d inspeções na fila</p>',esc_html($scan['day']),$scan['scanned'],$scan['queued']);
        foreach (['metrics'=>'Desempenho','inspect'=>'Inspeção'] as $kind=>$name) {
            $item = $status[$kind] ?? [];
            $date = static fn($key)=>empty($item[$key]) ? '—' : wp_date('d/m/Y H:i',$item[$key]);
            printf('<p><strong>%s</strong> · Última tentativa %s · Último sucesso %s · Erro %s</p>',
                $name,esc_html($date('attempt')),esc_html($date('success')),esc_html(($item['error'] ?? 0) ?: '—'));
        }
        $this->form('sync');
        printf('<p><label>De <input required type="date" name="start" value="%s"></label> <label>Até <input required type="date" name="end" value="%s"></label></p>',
            SearchConsole::date(29),SearchConsole::date(2));
        $this->submit('Coletar até 90 dias');
        $this->form('inspect');
        echo '<h2>Inspecionar URLs</h2><p><label>Até 100 endereços completos deste site, um por linha<textarea class="large-text" name="urls" rows="4" required></textarea></label></p>';
        $this->submit('Agendar inspeções');
        $jobs = $this->gsc->jobs();
        $used = ($status['quota']['day'] ?? '')===SearchConsole::date(0) ? $status['quota']['used'] : 0;
        printf('<h2>Fila</h2><p>%d tarefas · %d de 2.000 inspeções reservadas hoje pelo plugin nesta propriedade.</p>',count($jobs),$used);
        $this->form('run');
        $this->submit('Processar agora');
        if ($jobs) {
            echo '<details><summary>Conferir tarefas</summary><ul>';
            foreach ($jobs as $job) {
                printf('<li>%s · %s</li>',esc_html($job->target),$job->attempts>=4?'Interrompida. Reenvie a solicitação.':esc_html(wp_date('d/m/Y H:i',$job->due)));
            }
            echo '</ul></details>';
            $this->form('cancel');
            echo '<label><input type="checkbox" name="confirm" required> Descartar tarefas pendentes</label> ';
            $this->submit('Cancelar fila');
        }
    }

    private function report(array $input): array
    {
        $view = $this->input('view',$input);
        $scope = $this->input('source',$input)==='legacy' || !$this->gsc->property() ? Store::LEGACY : $this->gsc->scope();
        $filters = [];
        foreach (['start','end','term','path','country','coverage','verdict'] as $key) {
            $value = sanitize_text_field($this->input($key,$input));
            if (in_array($key,['start','end'],true) && $value && !Store::day($value)) {
                $value = '';
            }
            $filters[$key==='path'?'page':$key] = $value;
        }
        $filters['history'] = $this->input('history',$input)==='1';
        if ($scope===Store::LEGACY) {
            $filters['country'] = '';
            if ($view==='country') {
                $view = 'day';
            }
        }
        return [$scope,isset(self::TABS[$view]) ? $view : 'day',$filters];
    }

    private function rows(string $scope,string $view,array $filters,int $offset,int $limit): array
    {
        return $view==='inspection' ? Store::inspections($scope,$filters,$offset,$limit)
            : Store::performance($scope,$filters,$view,$offset,$limit);
    }

    private function export(): never
    {
        [$scope,$view,$filters] = $this->report($_POST);
        nocache_headers();
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="search-console.csv"');
        $fp = fopen('php://output','w');
        $inspect = $view==='inspection';
        fputcsv($fp,$inspect ? ['Fonte','Data','Página','Veredito','Cobertura','Detalhes'] :
            ['Fonte',self::TABS[$view],'Cliques','Impressões','CTR (%)','Posição'], ';','"','');
        for ($offset=0;;$offset+=500) {
            $rows = $this->rows($scope,$view,$filters,$offset,500);
            foreach ($rows as $r) {
                $values = [$scope===Store::LEGACY ? 'Rank Math' : $this->gsc->property()];
                foreach ($inspect ? ['observed','page','verdict','coverage','detail'] : ['label','clicks','impressions','ctr','position_value'] as $key) {
                    $v = (string) $r[$key];
                    $values[] = preg_match('/^\s*[=+@-]/u',$v) ? "'" . $v : $v;
                }
                fputcsv($fp,$values,';','"','');
            }
            if (count($rows)<500) {
                break;
            }
        }
        fclose($fp);
        exit;
    }

    private function detail(array $row, bool $legacy): void
    {
        $data = json_decode($row['detail'],true);
        $index = $data['indexStatusResult'] ?? [];
        $rich = $data['richResultsResult'] ?? [];
        echo '<details><summary>Ver inspeção</summary><dl>';
        foreach (['indexingState'=>'Indexação','pageFetchState'=>'Busca da página','robotsTxtState'=>'Robots.txt',
            'lastCrawlTime'=>'Último rastreamento','crawledAs'=>'Agente','googleCanonical'=>'Canônica do Google',
            'userCanonical'=>'Canônica declarada','sitemap'=>'Sitemaps','referringUrls'=>'Páginas de referência'] as $key=>$label) {
            $value = $index[$key] ?? '';
            printf('<dt><strong>%s</strong></dt><dd>%s</dd>',$label,esc_html(is_array($value)?implode(' · ',$value):$value));
        }
        printf('<dt>Resultados avançados</dt><dd>%s</dd></dl>',esc_html($rich['verdict'] ?? '—'));
        foreach ($rich['detectedItems'] ?? [] as $group) {
            printf('<p>%s · %d item(ns)</p>',esc_html($group['richResultType'] ?? ''),count($group['items'] ?? []));
        }
        if (isset($data['raw_api_response']) && is_string($data['raw_api_response'])) {
            echo '<details><summary>Resposta original do Search Console</summary><pre>' . esc_html($data['raw_api_response']) . '</pre></details>';
            unset($data['raw_api_response']);
        }
        echo '<details><summary>Dados da inspeção</summary><pre>' . esc_html(wp_json_encode($data, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES)) . '</pre></details>';
        if (!$legacy && $this->gsc->client->connected()) {
            $this->form('inspect');
            printf('<input type="hidden" name="urls" value="%s">',esc_attr($row['page']));
            $this->submit('Inspecionar novamente');
        }
        echo '</details>';
    }

    private function trend(string $scope, array $filters): void
    {
        $days = array_reverse(Store::performance($scope,$filters,'day',0,60));
        if (count($days)<2) {
            return;
        }
        $peak = max(1,...array_column($days,'impressions'));
        echo '<figure class="csgs-trend"><figcaption>Impressões por dia · até 60 datas com dados</figcaption><div>';
        foreach ($days as $day) {
            $description = $day['label'] . ' · ' . $day['impressions'] . ' impressões · ' . $day['clicks'] . ' cliques';
            printf('<span role="img" aria-label="%s" title="%s" style="height:%d%%"></span>',
                esc_attr($description),esc_attr($description),max(1,round(100*$day['impressions']/$peak)));
        }
        printf('</div><small>%s <span>%s</span></small></figure>',esc_html($days[0]['label']),esc_html(end($days)['label']));
    }

    private function presence(string $scope, array $filters, array $args): void
    {
        $stats = Store::inspections($scope,$filters,0,0,true);
        if (!$stats) {
            return;
        }
        $counts = [];
        foreach ($stats as $row) {
            $counts[$row['verdict']] = ($counts[$row['verdict']] ?? 0) + (int) $row['total'];
        }
        echo '<div class="csgs-indicators">';
        foreach ($counts as $verdict=>$total) {
            printf('<div>%s<strong>%d</strong></div>',esc_html($verdict),$total);
        }
        echo '</div><p>Última inspeção · ' . esc_html(max(array_column($stats,'newest'))) . '</p>';
        echo '<details><summary>Distribuição por cobertura</summary><ul>';
        foreach ($stats as $row) {
            $url = $this->url(array_replace($args,['coverage'=>$row['coverage'],'verdict'=>$row['verdict']]));
            printf('<li><a href="%s">%s · %s</a> (%d)</li>',esc_url($url),esc_html($row['verdict']),esc_html($row['coverage']),$row['total']);
        }
        echo '</ul></details>';
    }

    public function page(): void
    {
        $this->access();
        [$scope,$view,$filters] = $this->report($_GET);
        $legacy = $scope===Store::LEGACY;
        $source = $legacy?'legacy':'google';
        $inspect = $view==='inspection';
        $page = max(1,min(100000,(int) $this->input('paged')));
        echo '<div class="wrap csgs-console"><h1>Google Search Console</h1>';
        $msg = $this->input('result');
        if (isset(self::MSG[$msg])) {
            echo '<div class="notice notice-info"><p>' . esc_html(self::MSG[$msg]) . '</p></div>';
        }
        echo '<nav aria-label="Relatórios do Google">';
        foreach (self::TABS as $tab=>$label) {
            if ($tab==='country' && $legacy) {
                continue;
            }
            printf('<a class="button %s" href="%s" %s>%s</a> ', $tab===$view?'button-primary':'',
                esc_url($this->url(['view'=>$tab,'source'=>$source])),$tab===$view?'aria-current="page"':'',$label);
        }
        echo '</nav>';
        if ($view==='settings') {
            $this->settings();
            echo '</div>';
            return;
        }
        $args = ['view'=>$view,'source'=>$source];
        echo '<form method="get" class="csgs-filters"><input type="hidden" name="page" value="' . self::PAGE . '">';
        printf('<input type="hidden" name="view" value="%s">',esc_attr($view));
        echo '<label>Fonte<select name="source">';
        if ($this->gsc->property()) {
            printf('<option value="google" %s>%s</option>',selected($source,'google',false),esc_html($this->gsc->property()));
        }
        printf('<option value="legacy" %s>Histórico do Rank Math</option></select></label>',selected($legacy,true,false));
        $fields = ['start'=>'De','end'=>'Até','path'=>'Página'] + ($inspect ? ['verdict'=>'Veredito','coverage'=>'Cobertura'] :
            (['term'=>'Consulta'] + ($legacy ? [] : ['country'=>'País (3 letras)'])));
        foreach ($fields as $key=>$label) {
            $v = $filters[$key==='path'?'page':$key];
            $args[$key] = $v;
            printf('<label>%s<input type="%s" name="%s" value="%s"></label>', $label,
                in_array($key,['start','end'],true)?'date':'text', $key,esc_attr($v));
        }
        if ($inspect) {
            $args['history'] = (int) $filters['history'];
            echo '<label>Exibição<select name="history"><option value="0">Última por URL</option><option value="1" '
                . selected($filters['history'],true,false) . '>Histórico completo</option></select></label>';
        }
        echo '<button class="button" type="submit">Filtrar</button></form>';
        echo $legacy ? '<p>Arquivo do Rank Math · Datas originais preservadas. A origem não informa o país.</p>'
            : '<p>Google · Datas de desempenho no fuso do Pacífico. Inspeções em UTC.</p>';
        if (!$inspect) {
            $summary = Store::performance($scope,$filters,'all')[0] ?? [];
            echo '<div class="csgs-indicators">';
            foreach (['clicks'=>'Cliques','impressions'=>'Impressões','ctr'=>'CTR','position_value'=>'Posição média'] as $key=>$name) {
                $value = isset($summary[$key]) ? number_format((float) $summary[$key],in_array($key,['ctr','position_value'],true)?2:0,',','.') . ($key==='ctr'?'%':'') : '—';
                printf('<div>%s<strong>%s</strong></div>',$name,esc_html($value));
            }
            echo '</div><p>Última data com dados · ' . esc_html($summary['newest'] ?? '—') . ' · Totais das linhas disponíveis.</p>';
        } else {
            echo '<p>A inspeção mostra a versão conhecida pelo Google. Repetir a consulta não solicita indexação.</p>';
            $this->presence($scope,$filters,$args);
        }
        if ($view==='day') {
            $this->trend($scope,$filters);
        }
        $rows = $this->rows($scope,$view,$filters,($page-1)*25,26);
        if (!$rows) {
            echo '<p>Nenhum registro para estes filtros. Confira a fonte e o período ou abra Conexão e fila.</p>';
        } else {
            $this->form('export');
            foreach ($args as $key=>$v) {
                printf('<input type="hidden" name="%s" value="%s">',esc_attr($key),esc_attr($v));
            }
            $this->submit('Exportar CSV filtrado');
            echo '<table class="widefat striped"><thead><tr>';
            echo $inspect ? '<th>Data</th><th>Página</th><th>Veredito</th><th>Cobertura</th><th>Detalhes</th>'
                : '<th>' . self::TABS[$view] . '</th><th>Cliques</th><th>Impressões</th><th>CTR</th><th>Posição</th>';
            if ($view==='term') {
                $tracked = RankTracker::tracked(array_column($rows,'label'));
                echo '<th>Rank Tracker</th>';
            }
            echo '</tr></thead><tbody>';
            foreach (array_slice($rows,0,25) as $row) {
                if ($inspect) {
                    printf('<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>',esc_html($row['observed']),
                        esc_html($row['page']),esc_html($row['verdict']),esc_html($row['coverage']));
                    $this->detail($row,$legacy);
                    echo '</td></tr>';
                } else {
                    printf('<tr><td>%s</td><td>%d</td><td>%d</td><td>%s%%</td><td>%s</td>',
                        esc_html($row['label']),$row['clicks'],$row['impressions'],number_format((float) $row['ctr'],2,',','.'),
                        number_format((float) $row['position_value'],2,',','.'));
                    if ($view==='term') {
                        $term = (string) $row['label'];
                        $target = $legacy?'legacy':'live';
                        $id = $tracked[hash('sha256',mb_strtolower($term))] ?? 0;
                        echo '<td>';
                        if ($id) {
                            $url = add_query_arg(['page'=>'csgs-seo-rank-tracker','source'=>$target,'id'=>$id,
                                'start'=>$filters['start'],'end'=>$filters['end'],'url'=>$filters['page'],'country'=>$filters['country']],admin_url('admin.php'));
                            printf('<a href="%s">Ver histórico</a>',esc_url($url));
                        } elseif ($term!=='' && mb_strlen($term)<=255) {
                            printf('<form method="post" action="%s"><input type="hidden" name="action" value="csgs_rank">
                                <input type="hidden" name="op" value="track"><input type="hidden" name="source" value="%s">
                                <input type="hidden" name="query" value="%s">',esc_url(admin_url('admin-post.php')),$target,esc_attr($term));
                            wp_nonce_field('csgs_rank','_wpnonce',false);
                            echo '<button class="button button-small">Acompanhar</button></form>';
                        }
                        echo '</td>';
                    }
                    echo '</tr>';
                }
            }
            echo '</tbody></table>';
        }
        foreach ([-1=>'Anterior',1=>'Próxima'] as $direction=>$name) {
            if ($direction<0 ? $page>1 : count($rows)>25) {
                printf('<a class="button" href="%s">%s</a> ',esc_url($this->url($args+['paged'=>$page+$direction])),$name);
            }
        }
        echo '</div>';
    }
}
