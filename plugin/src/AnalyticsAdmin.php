<?php

declare(strict_types=1);

namespace Csgs\Seo;

use Csgs\Seo\AnalyticsStore as Store;

final class AnalyticsAdmin
{
    private const PAGE = 'csgs-seo-ga4';
    private const TABS = ['history'=>'Histórico','day'=>'Datas','page'=>'Páginas','source'=>'Origens','settings'=>'Conexão e coleta','tag'=>'Tag e consentimento'];
    private const MESSAGES = [
        'connected'=>'Conta conectada. Escolha a propriedade.', 'streams'=>'Selecione o fluxo Web.',
        'saved'=>'Configuração salva.', 'forgot'=>'Conexão removida deste WordPress. A instalação da tag tem configuração independente.',
        'queued'=>'Coleta agendada.', 'progress'=>'Etapa concluída. O relatório anterior continua disponível durante a coleta.',
        'completed'=>'Relatório atualizado.', 'retry'=>'Falha temporária. Nova tentativa agendada.',
        'failed'=>'A operação falhou. Confira as permissões, a conexão e os dados informados.',
        'empty'=>'Nenhum lote pendente.', 'busy'=>'Coleta em andamento.', 'wait'=>'Aguarde a próxima tentativa.',
        'paused'=>'Confira a autorização e o fluxo Web.', 'canceled'=>'Coleta cancelada.',
    ];

    public function __construct(private Analytics $analytics)
    {
    }

    public function register(): void
    {
        add_action('admin_menu',function (): void {
            add_submenu_page('csgs-seo','Google Analytics 4','Google Analytics 4','seo_maxxing_analytics',self::PAGE,[$this,'page']);
        },12);
        add_action('admin_post_csgs_ga4',[$this,'handle']);
        add_action('admin_post_csgs_ga4_callback',[$this,'callback']);
    }

    private function access(): void
    {
        if (!current_user_can('seo_maxxing_analytics')) {
            wp_die('Acesso negado.','',['response'=>403]);
        }
    }

    private function input(array $args,string $key): string
    {
        return is_string($args[$key] ?? null) ? trim(wp_unslash($args[$key])) : '';
    }

    private function url(array $args): string
    {
        return add_query_arg(['page'=>self::PAGE]+$args,admin_url('admin.php'));
    }

    private function finish(string $msg,string $view='settings'): never
    {
        wp_safe_redirect($this->url(['result'=>$msg,'view'=>$view]),303);
        exit;
    }

    public function callback(): void
    {
        $this->access();
        header('Referrer-Policy: no-referrer');
        try {
            $this->analytics->client->authorize($this->input($_GET,'state'),$this->input($_GET,'code'));
            $this->analytics->cancel();
            wp_unschedule_hook(Analytics::EVENT);
            delete_option(Analytics::CONFIG);
            delete_option(AnalyticsClient::STREAMS);
            $this->analytics->client->accounts();
            $this->finish('connected');
        } catch (\Throwable $e) {
            $this->finish('failed');
        }
    }

    public function handle(): void
    {
        $this->access();
        if ($_SERVER['REQUEST_METHOD']!=='POST') {
            wp_die('Use POST.','',['response'=>405]);
        }
        $op = $this->input($_POST,'op');
        check_admin_referer('csgs_ga4_'.$op);
        $api = $this->analytics->client;
        try {
            switch ($op) {
                case 'connect':
                    wp_redirect($api->authorization(),303);
                    exit;
                case 'forget':
                    $this->analytics->disconnect();
                    $this->finish('forgot');
                case 'refresh':
                    $api->accounts();
                    $this->finish('connected');
                case 'streams':
                    $api->streams($this->input($_POST,'property'));
                    $this->finish('streams');
                case 'select':
                    $this->analytics->select($this->input($_POST,'property'),$this->input($_POST,'stream'),isset($_POST['auto']),
                        isset($_POST['detail']),(int)$this->input($_POST,'retention'));
                    $this->finish('saved');
                case 'history':
                    $this->history(true);
                    exit;
                case 'collect':
                    $this->analytics->queue($this->input($_POST,'start'),$this->input($_POST,'end'),
                        sanitize_text_field($this->input($_POST,'path')),sanitize_text_field($this->input($_POST,'source')));
                    $this->finish('queued');
                case 'cancel':
                    if (!isset($_POST['confirm'])) {
                        break;
                    }
                    $this->analytics->cancel();
                    $this->finish('canceled');
                case 'run':
                    $this->finish($this->analytics->work());
                case 'tag':
                    AnalyticsTag::configure(wp_unslash($_POST));
                    $this->finish('saved','tag');
                case 'export':
                    $this->export();
            }
        } catch (\Throwable $error) {
            $this->finish('failed',$op==='tag'?'tag':'settings');
        }
        $this->finish('failed');
    }

    private function form(string $op): void
    {
        printf('<form method="post" action="%s"%s><input type="hidden" name="action" value="csgs_ga4"><input type="hidden" name="op" value="%s"><input type="hidden" name="_wpnonce" value="%s">',
            esc_url(admin_url('admin-post.php')),$op==='tag'?' data-csgs-settings':'',esc_attr($op),esc_attr(wp_create_nonce('csgs_ga4_'.$op)));
    }

    private function end(string $text,bool $primary=false): void
    {
        submit_button($text,$primary?'primary':'secondary','',false);
        echo '</form>';
    }

    private function settings(): void
    {
        $api = $this->analytics->client;
        echo '<h2>Autorização de leitura</h2><p>Habilite as APIs Google Analytics Admin e Data. Cadastre o retorno no cliente OAuth do tipo aplicativo Web.</p>';
        printf('<p><code>%s</code></p>',esc_html($api::callback()));
        if (!$api->configured()) {
            echo '<p>Defina <code>CSGS_GA4_CLIENT_ID</code> e <code>CSGS_GA4_CLIENT_SECRET</code> na configuração privada do WordPress. Use HTTPS ou loopback e Sodium.</p>';
        } else {
            $this->form('connect');
            $this->end($api->connected()?'Reconectar conta':'Conectar ao Google',true);
        }
        if (get_option($api::TOKEN)) {
            $this->form('forget');
            $this->end('Desconectar deste WordPress');
        }
        if (!$api->connected()) {
            return;
        }
        $this->form('refresh');
        $this->end('Atualizar propriedades');
        $properties = get_option($api::PROPERTIES,[]);
        if (!$properties) {
            echo '<p>Nenhuma propriedade disponível. Confira a conta e as permissões.</p>';
            return;
        }
        $config = $this->analytics->config();
        $streams = get_option($api::STREAMS,[]);
        $this->form('streams');
        echo '<label>Conta e propriedade <select name="property" required><option value="">Selecione</option>';
        foreach ($properties as $id=>$name) {
            printf('<option value="%s" %s>%s (%s)</option>',esc_attr($id),selected($id,$streams['property'] ?? $config['property'] ?? '',false),
                esc_html($name),esc_html($id));
        }
        echo '</select></label> ';
        $this->end('Buscar fluxos Web');
        if (!empty($streams['items'])) {
            $this->form('select');
            printf('<input type="hidden" name="property" value="%s">',esc_attr($streams['property']));
            echo '<label>Fluxo Web <select name="stream" required><option value="">Selecione</option>';
            foreach ($streams['items'] as $id=>$item) {
                printf('<option value="%s" %s>%s</option>',esc_attr($id),selected($id,$config['stream'] ?? '',false),
                    esc_html($item['name'].' · '.$item['url'].' · '.$item['measurement']));
            }
            echo '</select></label><p><label><input type="checkbox" name="auto" '.checked(!empty($config['auto']),true,false).'> Atualizar diariamente os últimos 30 dias completos e os 30 anteriores</label></p>';
            printf('<p><label><input type="checkbox" name="detail" %s> Coletar detalhes diários por página e origem. Consome mais cota e armazenamento.</label></p>',checked(!empty($config['detail']),true,false));
            printf('<p><label>Reter histórico por <input name="retention" type="number" min="0" max="3650" value="%d"> dias</label> · Zero mantém tudo. Mínimo de 90 dias quando ativado. O descarte é feito na próxima coleta completa.</p>',(int)($config['retention']??0));
            $this->end('Salvar fluxo',true);
        } elseif ($streams) {
            echo '<p>Não há fluxos Web disponíveis nesta propriedade.</p>';
        }
        if (!$config) {
            return;
        }
        $state = $this->analytics->state();
        $time = static fn($n)=>$n ? wp_date('d/m/Y H:i',$n) : '—';
        echo '<h2>Coleta</h2>';
        printf('<p><strong>%s</strong> · %s · %s</p>',esc_html($properties[$config['property']] ?? 'Sem acesso'),
            esc_html($config['name']),esc_html($config['timezone']));
        printf('<p>Última tentativa %s · Último sucesso %s · Erro %s · Saldo diário de tokens da API %s</p>',
            esc_html($time($state['attempt'] ?? 0)),esc_html($time($state['success'] ?? 0)),esc_html(($state['error'] ?? 0) ?: '—'),
            esc_html($state['remaining'] ?? '—'));
        if ($job = $state['job'] ?? []) {
            printf('<p>Etapa %d de 7 · %s a %s · Próxima execução a partir de %s</p>',
                $job['phase']+1,esc_html($job['start']),esc_html($job['end']),esc_html($time($job['due'])));
            $this->form('run');
            $this->end('Processar próxima etapa',true);
            $this->form('cancel');
            echo '<label><input name="confirm" required type="checkbox"> Descartar lote em andamento</label> ';
            $this->end('Cancelar coleta');
        } else {
            echo '<p>Até 90 dias por pedido. A coleta personalizada substitui a anterior somente após a última etapa. Os filtros distinguem maiúsculas.</p>';
            $this->form('collect');
            printf('<label>De <input required type="date" name="start" value="%s"></label> <label>Até <input required type="date" name="end" value="%s"></label>',
                $this->analytics->date(28),$this->analytics->date(1));
            echo '<p><label>Página contém <input name="path" placeholder="/servicos/"></label> <label>Origem / mídia contém <input name="source" placeholder="/ organic"></label></p>';
            $this->end('Agendar coleta personalizada',true);
        }
    }

    private function tag(): void
    {
        $options = AnalyticsTag::options();
        echo '<h2>Tag de medição</h2><p>A coleta de relatórios funciona sem instalar a tag. Se o GTM ou outro plugin já mede o site, mantenha esta opção desligada.</p>';
        $this->form('tag');
        echo '<table class="form-table"><tr><th>Instalação</th><td><label><input type="checkbox" name="enabled" '
            .checked($options['enabled'],true,false).'> Ativar após consentimento de estatísticas</label></td></tr>';
        printf('<tr><th><label for="ga-id">ID de medição</label></th><td><input id="ga-id" name="measurement" placeholder="G-…" value="%s"></td></tr>',esc_attr($options['id']));
        echo '<tr><th>Visitantes</th><td><label><input type="checkbox" name="logged" '.checked($options['logged'],true,false).'> Excluir todos os usuários conectados</label></td></tr>';
        echo '<tr><th>Excluir funções</th><td>';
        foreach (wp_roles()->roles as $role=>$info) {
            printf('<label><input type="checkbox" name="roles[]" value="%s" %s> %s</label> ',esc_attr($role),
                checked(in_array($role,$options['roles'],true),true,false),esc_html(translate_user_role($info['name'])));
        }
        printf('</td></tr><tr><th><label for="ga-paths">Excluir caminhos</label></th><td><textarea id="ga-paths" class="large-text" rows="4" name="paths">%s</textarea><p>Um prefixo iniciado por / em cada linha.</p></td></tr></table>',esc_textarea(implode("\n",$options['paths'])));
        echo '<p>O gerenciador de consentimento precisa informar a autorização. Sem sinal positivo, o navegador não carrega a tag. Confira a integração no README.</p>';
        submit_button('Salvar tag e exclusões');
        echo '</form>';
    }

    private function selection(array $input): array
    {
        $state = $this->analytics->state();
        $slot = $this->input($input,'report') ?: (isset($state['daily'])?'daily':(isset($state['manual'])?'manual':'legacy'));
        $view = $this->input($input,'view');
        $view = in_array($view,['day','page','source'],true)?$view:'day';
        $filters = [];
        if (in_array($slot,['daily','manual'],true) && isset($state[$slot])) {
            return [$slot,$view,$state[$slot]['dataset'],[],$state[$slot]];
        }
        foreach (['start','end','path','source'] as $key) {
            $v = sanitize_text_field($this->input($input,$key));
            $filters[$key] = in_array($key,['start','end'],true) && !SearchConsoleStore::day($v) ? '' : $v;
        }
        return ['legacy',$view,Store::LEGACY,$filters,[]];
    }

    private static function label(string $value): string
    {
        return $value===''?'Orgânico sem origem detalhada':$value;
    }

    private function export(): never
    {
        [$slot,$view,$dataset,$filters,$job] = $this->selection($_POST);
        nocache_headers();
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="analytics.csv"');
        $fp = fopen('php://output','w');
        fputcsv($fp,['Fonte','Início','Fim',self::TABS[$view],'Visualizações','Sessões','Usuários'],';','"','');
        for ($offset=0;;$offset+=500) {
            $rows = Store::report($dataset,$view,$filters,500,$offset);
            foreach ($rows as $row) {
                $label = self::label($row['label']);
                fputcsv($fp,[$slot==='legacy'?'Rank Math':'GA4',$job['start'] ?? $filters['start'],$job['end'] ?? $filters['end'],
                    preg_match('/^\s*[=+@-]/u',$label)?"'".$label:$label,$row['views'],$row['sessions'],$row['users']],';','"','');
            }
            if (count($rows)<500) {
                break;
            }
        }
        fclose($fp);
        exit;
    }

    private function history(bool $csv=false): void
    {
        $params=$csv?$_POST:$_GET;
        $f=[];
        foreach (['mode','path','source','start','end'] as $key) $f[$key]=sanitize_text_field($this->input($params,$key));
        $config=$this->analytics->config();
        if ($csv) {
            nocache_headers();
            header('Content-Type: text/csv; charset=UTF-8');
            header('Content-Disposition: attachment; filename="ga4-history.csv"');
            $out=fopen('php://output','w');
            fputcsv($out,['Data','Página','Origem','Visualizações','Sessões','Usuários'],';','"','');
            for ($offset=0;;$offset+=500) {
                $rows=AnalyticsHistory::rows($config,$f,$offset,500);
                foreach ($rows as $row) fputcsv($out,array_map(static fn($v)=>preg_match('/^\s*[=+\-@]/u',(string)$v)?"'".$v:$v,$row),';','"','');
                if (count($rows)<500) break;
            }
            fclose($out);
            return;
        }
        echo '<h2>Histórico diário do fluxo</h2><p>As coletas completas sem filtros atualizam as datas consultadas e preservam os demais dias. Os filtros de página e origem usam somente dias coletados com detalhes. Usuários e sessões por página podem se repetir.</p>';
        printf('<form method="get" class="csgs-filters"><input type="hidden" name="page" value="%s"><input type="hidden" name="view" value="history">',self::PAGE);
        echo '<label>Exibir <select name="mode">';
        foreach (['day'=>'Totais','organic'=>'Orgânico','detail'=>'Detalhado'] as $key=>$name)
            printf('<option value="%s" %s>%s</option>',$key,selected($key,$f['mode'],false),$name);
        echo '</select></label>';
        foreach (['start'=>'De','end'=>'Até','path'=>'Página contém','source'=>'Origem contém'] as $key=>$name)
            printf('<label>%s <input type="%s" name="%s" value="%s"></label>',$name,in_array($key,['start','end'],true)?'date':'text',$key,esc_attr($f[$key]));
        echo '<button class="button">Filtrar</button></form>';
        $p=max(1,min(1000000,(int)$this->input($params,'paged')));
        $rows=AnalyticsHistory::rows($config,$f,($p-1)*50,51);
        if (!$rows) { echo '<p>Nenhum dado para este recorte.</p>';return; }
        $this->form('history');
        foreach ($f as $k=>$v) printf('<input type="hidden" name="%s" value="%s">',$k,esc_attr($v));
        $this->end('Exportar CSV');
        echo '<table class="widefat striped"><thead><tr><th>Dia</th><th>Página</th><th>Origem</th><th>Visualizações</th><th>Sessões</th><th>Usuários</th></tr></thead><tbody>';
        foreach (array_slice($rows,0,50) as $row) {
            echo '<tr>';
            foreach ($row as $v) echo '<td>'.esc_html((string)$v).'</td>';
            echo '</tr>';
        }
        echo '</tbody></table>';
        foreach ([-1=>'Anterior',1=>'Próxima'] as $step=>$title) {
            if ($step<0 ? $p>1 : count($rows)>50)
                printf('<a class="button" href="%s">%s</a>',esc_url($this->url(['view'=>'history','paged'=>$p+$step]+$f)),$title);
        }
    }

    private function report(): void
    {
        [$slot,$view,$dataset,$filters,$job] = $this->selection($_GET);
        $legacy = $slot==='legacy';
        $state = $this->analytics->state();
        $args = ['report'=>$slot,'view'=>$view]+$filters;
        echo '<nav aria-label="Fonte do Analytics">';
        foreach (['legacy'=>'Histórico do Rank Math','daily'=>'GA4 diário','manual'=>'GA4 personalizado'] as $name=>$text) {
            if ($name==='legacy' || isset($state[$name])) {
                printf('<a href="%s" class="button %s">%s</a>',esc_url($this->url(['report'=>$name,'view'=>$view])),
                    $slot===$name?'button-primary':'',$text);
            }
        }
        echo '</nav>';
        if ($legacy) {
            printf('<form method="get" class="csgs-filters"><input type="hidden" name="page" value="%s"><input type="hidden" name="view" value="%s"><input type="hidden" name="report" value="legacy">',self::PAGE,esc_attr($view));
            foreach (['start'=>'De','end'=>'Até','path'=>'Página contém'] as $key=>$text) {
                printf('<label>%s<input type="%s" name="%s" value="%s"></label>',$text,in_array($key,['start','end'],true)?'date':'text',$key,esc_attr($filters[$key]));
            }
            echo '<label>Origem<select name="source"><option value="">Todas as origens</option>';
            foreach (Store::report(Store::LEGACY,'source',[],500) as $row) {
                $value = $row['label']===''?'(organic)':$row['label'];
                printf('<option value="%s" %s>%s</option>',esc_attr($value),selected($filters['source'],$value,false),
                    esc_html(self::label($row['label'])));
            }
            echo '</select></label><button class="button" type="submit">Filtrar</button></form><p>Arquivo do Rank Math · Datas originais. Sessões e usuários únicos indisponíveis.</p>';
        } else {
            $config = $this->analytics->config();
            printf('<p><strong>%s</strong> · %s a %s · %s · Página %s · Origem %s</p>',esc_html($config['name']),
                esc_html($job['start']),esc_html($job['end']),esc_html($config['timezone']),esc_html($job['path'] ?: 'todas'),esc_html($job['source'] ?: 'todas'));
            echo '<p>Para mudar o período ou os filtros, abra Conexão e coleta. Os totais vêm de consultas independentes para evitar contagens repetidas.</p>';
            if ($job['threshold'] || $job['sampled'] || $job['other']) {
                echo '<p>A API sinalizou limiar de privacidade, amostragem ou agrupamento em outros.</p>';
            }
        }
        $total = Store::report($dataset,'total',$filters)[0] ?? [];
        $latest = Store::report($dataset,'day',$filters,1)[0]['label'] ?? '—';
        $prev = [];
        if (!$legacy) {
            $prev = Store::report($dataset,'prevtotal')[0] ?? [];
            printf('<p>Comparação com %s a %s</p>',esc_html($job['prevStart']),esc_html($job['prevEnd']));
        } elseif ($filters['start'] && $filters['end'] && $filters['start']<=$filters['end']) {
            [$from,$until] = Analytics::previous($filters['start'],$filters['end']);
            $prev = Store::report($dataset,'total',['start'=>$from,'end'=>$until]+$filters)[0] ?? [];
            printf('<p>Comparação com %s a %s</p>',esc_html($from),esc_html($until));
        }
        echo '<div class="csgs-indicators">';
        foreach (['views'=>'Visualizações','sessions'=>'Sessões','users'=>'Usuários'] as $key=>$name) {
            $value = $total[$key] ?? null;
            printf('<div>%s<strong>%s</strong>',$name,self::number($value));
            if (isset($prev[$key]) && $value!==null) {
                printf('<small>Variação %+d</small>',$value-$prev[$key]);
            }
            echo '</div>';
        }
        echo '</div><p>Última data com dados · ' . esc_html($latest) . '</p>';
        if ($view==='day') {
            $days = array_reverse(Store::report($dataset,'day',$filters,60));
            if (count($days)>1) {
                $peak = max(1,...array_column($days,'views'));
                echo '<figure class="csgs-trend"><figcaption>Visualizações · até 60 datas com dados</figcaption><div>';
                foreach ($days as $day) {
                    $desc = $day['label'].' · '.$day['views'].' visualizações';
                    printf('<span role="img" aria-label="%s" title="%s" style="height:%d%%"></span>',esc_attr($desc),esc_attr($desc),max(1,round($day['views']*100/$peak)));
                }
                printf('</div><small>%s<span>%s</span></small></figure>',esc_html($days[0]['label']),esc_html(end($days)['label']));
            }
        }
        $page = max(1,min(100000,(int) $this->input($_GET,'paged')));
        $rows = Store::report($dataset,$view,$filters,26,($page-1)*25);
        if ($rows) {
            $this->form('export');
            foreach ($args as $key=>$value) {
                printf('<input type="hidden" name="%s" value="%s">',esc_attr($key),esc_attr($value));
            }
            $this->end('Exportar CSV filtrado');
            echo '<table class="widefat striped"><thead><tr><th>'.self::TABS[$view].'</th><th>Visualizações</th><th>Sessões</th><th>Usuários</th></tr></thead><tbody>';
            foreach (array_slice($rows,0,25) as $row) {
                $delta = isset($row['earlier']) ? sprintf(' <small>(%+d)</small>',$row['views']-$row['earlier']) : '';
                printf('<tr><td>%s</td><td>%s%s</td><td>%s</td><td>%s</td></tr>',esc_html(self::label($row['label'])),
                    self::number($row['views']),$delta,self::number($row['sessions']),self::number($row['users']));
            }
            echo '</tbody></table>';
        } else {
            echo '<p>Nenhum registro para este período e filtros.</p>';
        }
        foreach ([-1=>'Anterior',1=>'Próxima'] as $step=>$text) {
            if ($step<0 ? $page>1 : count($rows)>25) {
                printf('<a class="button" href="%s">%s</a> ',esc_url($this->url($args+['paged'=>$page+$step])),$text);
            }
        }
    }

    private static function number(mixed $v): string
    {
        return $v===null?'—':number_format((float) $v,0,',','.');
    }

    public function page(): void
    {
        $this->access();
        $view = $this->input($_GET,'view');
        $view = isset(self::TABS[$view])?$view:'day';
        $result = $this->input($_GET,'result');
        echo '<div class="wrap csgs-console"><h1>Google Analytics 4</h1>';
        if (isset(self::MESSAGES[$result])) {
            echo '<div class="notice notice-info"><p>'.esc_html(self::MESSAGES[$result]).'</p></div>';
        }
        [$slot,,,$filters] = $this->selection($_GET);
        echo '<nav aria-label="Relatórios do Analytics">';
        foreach (self::TABS as $name=>$title) {
            printf('<a class="button %s" href="%s" %s>%s</a>',$name===$view?'button-primary':'',
                esc_url($this->url(['view'=>$name,'report'=>$slot]+$filters)),$name===$view?'aria-current="page"':'',$title);
        }
        echo '</nav>';
        match ($view) {
            'history'=>$this->history(),
            'settings'=>$this->settings(),
            'tag'=>$this->tag(),
            default=>$this->report(),
        };
        echo '</div>';
    }
}
