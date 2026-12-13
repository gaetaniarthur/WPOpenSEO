<?php

declare(strict_types=1);

namespace Csgs\Seo;

use Csgs\Seo\RankTracker as Tracker;
use Csgs\Seo\SearchConsoleStore as Store;

final class RankTrackerAdmin
{
    private const PAGE = 'csgs-seo-rank-tracker';
    private const MOVES = ['won'=>'Ganharam','lost'=>'Perderam','stable'=>'Estáveis','single'=>'Uma data','none'=>'Sem posição'];
    private const SORT = ['impressions'=>'Impressões','clicks'=>'Cliques','position'=>'Posição média','last'=>'Última posição','period_delta'=>'Variação entre períodos','mean_ctr'=>'CTR médio','delta'=>'Maior ganho','ctr'=>'CTR'];

    public function __construct(private SearchConsole $console)
    {
    }

    public function register(): void
    {
        add_action('admin_menu',function (): void {
            add_submenu_page('csgs-seo','Rank Tracker','Rank Tracker','seo_maxxing_rank',self::PAGE,[$this,'page']);
        },12);
        add_action('admin_post_csgs_rank',[$this,'handle']);
    }

    private function access(): void
    {
        if (!current_user_can('seo_maxxing_rank')) {
            wp_die('Acesso negado.','',['response'=>403]);
        }
    }

    private function input(array $data,string $key): string
    {
        return is_string($data[$key] ?? null) ? sanitize_text_field(wp_unslash($data[$key])) : '';
    }

    private function selection(array $data): array
    {
        $f = [];
        foreach (['source','start','end','q','group','active','movement','country','device','url','sort','id'] as $key) {
            $f[$key] = $this->input($data,$key);
        }
        foreach (['start','end'] as $key) {
            if ($f[$key]!=='' && !Store::day($f[$key])) {
                wp_die('Data inválida.','',['response'=>400]);
            }
        }
        if ($f['end'] && $f['start']>$f['end']) {
            wp_die('O início deve anteceder o fim.','',['response'=>400]);
        }
        $f['source'] = $f['source'] ?: ($this->console->property() ? 'live' : 'legacy');
        $f['sort'] = isset(self::SORT[$f['sort']]) ? $f['sort'] : 'impressions';
        $scope = $f['source']==='live' ? $this->console->scope() : Store::LEGACY;
        return [$scope,$f];
    }

    private function url(array $args=[]): string
    {
        return add_query_arg(['page'=>self::PAGE]+array_filter($args,static fn($v)=>$v!==''),admin_url('admin.php'));
    }

    public function handle(): void
    {
        $this->access();
        check_admin_referer('csgs_rank');
        [$scope,$f] = $this->selection($_POST);
        $op = $this->input($_POST,'op');
        $group = $this->input($_POST,'collection');
        $count = 0;
        if ($op==='export') {
            $this->export(Tracker::report($scope,$f));
        } elseif ($op==='track') {
            $term = $this->input($_POST,'query');
            if ($term==='' || mb_strlen($term)>255) {
                wp_die('Consulta inválida.','',['response'=>400]);
            }
            $count = Tracker::add($term);
            $f['id'] = (int) (Tracker::tracked([$term])[hash('sha256',mb_strtolower($term))] ?? 0);
        } elseif ($op==='add') {
            $text = is_string($_POST['terms'] ?? null) ? wp_unslash($_POST['terms']) : '';
            $terms = array_unique(array_filter(array_map('sanitize_text_field',preg_split('/[,\r\n]+/',$text)),'strlen'));
            if (!$terms || count($terms)>500 || mb_strlen($group)>100 || max(array_map('mb_strlen',$terms))>255) {
                wp_die('Informe de 1 a 500 termos de até 255 caracteres e uma coleção de até 100 caracteres.');
            }
            foreach ($terms as $term) {
                $count += Tracker::add($term,$group);
            }
        } elseif ($op==='focus') {
            $id = absint($this->input($_POST,'post_id'));
            if (!current_user_can('edit_post',$id) || !in_array(get_post_type($id),Settings::types(),true)) {
                wp_die('Conteúdo inválido.','',['response'=>403]);
            }
            $count = Tracker::focus($id,isset($_POST['secondary']));
        } elseif ($op==='auto') {
            $types = array_values(array_intersect(Settings::types(),array_filter((array) ($_POST['types'] ?? []),'is_string')));
            update_option(Tracker::AUTO,['types'=>$types,'secondary'=>isset($_POST['secondary'])],false);
        } elseif ($op==='bulk') {
            $action = $this->input($_POST,'operation');
            if ($action==='remove' && empty($_POST['confirm'])) {
                wp_die('Marque a confirmação de exclusão.','',['response'=>400]);
            }
            $count = Tracker::change(array_filter((array) ($_POST['ids'] ?? []),'is_scalar'),$action,$group);
        }
        wp_safe_redirect($this->url(['saved'=>$op==='auto'?'auto':(string) $count]+$f));
        exit;
    }

    private function export(array $rows): never
    {
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="rank-tracker.csv"');
        $out = fopen('php://output','w');
        $write = static function ($values) use ($out) {
            fputcsv($out,array_map(static fn($x)=>is_string($x) && preg_match('/^\s*[=+\-@]/u',$x) ? "'".$x : $x,$values),';','"','');
        };
        $write(['Termo','Coleção','Ativo','Início observado','Fim observado','Inicial','Final','Ganho','Média','Média anterior','Cliques','Impressões','CTR (%)','Páginas','Posição do período','Final anterior','Variação entre períodos','CTR médio (%)']);
        foreach ($rows as $r) {
            $has = (bool) $r['days'];
            $write([$r['term'],$r['collection'],$r['active'],array_key_first($r['days']),array_key_last($r['days']),
                $r['first'],$r['last'],$r['delta'],$r['position'],$r['previous']['position'],$has?$r['clicks']:null,
                $has?$r['impressions']:null,$r['ctr'],$has?count($r['pages']):null,$r['period_position'],$r['prior_last'],$r['period_delta'],$r['mean_ctr']]);
        }
        fclose($out);
        exit;
    }

    private function form(string $op,array $fields=[]): void
    {
        printf('<form method="post" action="%s">',esc_url(admin_url('admin-post.php')));
        foreach (['action'=>'csgs_rank','op'=>$op]+$fields as $key=>$value) {
            printf('<input type="hidden" name="%s" value="%s">',esc_attr($key),esc_attr((string) $value));
        }
        wp_nonce_field('csgs_rank','_wpnonce',false);
    }

    private function management(): void
    {
        echo '<h2>Adicionar palavras-chave</h2>';
        $this->form('add');
        echo '<label>Uma por linha ou separadas por vírgula<br><textarea class="large-text" name="terms" rows="4" required></textarea></label>
            <p><label>Coleção <input name="collection" maxlength="100" placeholder="Sem categoria"></label>
            <button class="button button-primary">Adicionar</button></p></form>
            <h2>Importar palavras-chave de foco</h2>';
        $this->form('focus');
        echo '<label>ID do conteúdo <input type="number" min="1" name="post_id" required></label>
            <label><input type="checkbox" name="secondary"> Incluir secundárias</label>
            <button class="button">Importar para Foco</button></form>';
        $config = get_option(Tracker::AUTO,[]);
        echo '<h2>Inclusão automática</h2><p>Ao publicar ou atualizar, incluir termos na coleção Foco. Desmarque todos para desativar.</p>';
        $this->form('auto');
        foreach (Settings::types() as $type) {
            printf('<label><input type="checkbox" name="types[]" value="%s" %s> %s</label> ',esc_attr($type),
                checked(in_array($type,$config['types'] ?? [],true),true,false),esc_html(get_post_type_object($type)->labels->name ?? $type));
        }
        printf('<p><label><input type="checkbox" name="secondary" %s> Incluir secundárias</label></p>',checked(!empty($config['secondary']),true,false));
        echo '<button class="button button-primary">Salvar preferências</button></form>
            <p>Termos repetidos mantêm coleção e estado. Pausar retira o termo do filtro de ativos. A coleta geral do Search Console continua e preserva o histórico.</p>';
    }

    private static function number($value,int $decimals=2): string
    {
        return $value===null ? '—' : number_format($value,$decimals,',','.');
    }

    private function filters(array $f): void
    {
        global $wpdb;
        $groups = $wpdb->get_col($wpdb->prepare('SELECT DISTINCT collection FROM %i ORDER BY collection',Tracker::table()));
        $choices = [
            'source'=>['legacy'=>'Histórico Rank Math','live'=>'Search Console'],
            'group'=>[''=>'Todas']+array_combine($groups,$groups),
            'active'=>[''=>'Todos','1'=>'Ativos','0'=>'Pausados'],
            'movement'=>[''=>'Todas']+self::MOVES,
            'device'=>[''=>'Todos','desktop'=>'Computador','mobile'=>'Celular','tablet'=>'Tablet'],
            'sort'=>self::SORT,
        ];
        $changed = array_filter(array_diff_key($f,array_flip(['source','id','sort'])),static fn($v)=>$v!=='');
        printf('<details %s><summary>Filtros e período · %s</summary>',($changed && !$f['id'])?'open':'',
            esc_html($choices['source'][$f['source']] ?? 'Histórico Rank Math'));
        echo '<form method="get" class="csgs-filters"><input type="hidden" name="page" value="'.self::PAGE.'">';
        if ($f['id']) {
            printf('<input type="hidden" name="id" value="%d">',(int) $f['id']);
        }
        foreach (['source'=>'Origem','start'=>'De','end'=>'Até','q'=>'Palavra-chave','group'=>'Coleção','active'=>'Estado',
            'movement'=>'Variação','url'=>'Página contém','country'=>'País (ex. bra)','device'=>'Dispositivo','sort'=>'Ordenar por'] as $key=>$label) {
            echo '<label>'.$label;
            if (isset($choices[$key])) {
                echo '<select name="'.$key.'">';
                foreach ($choices[$key] as $v=>$text) {
                    printf('<option value="%s" %s>%s</option>',esc_attr((string) $v),selected($f[$key],$v,false),
                        esc_html($text==='uncategorized'?'Sem categoria':(string) $text));
                }
                echo '</select>';
            } else {
                printf('<input type="%s" name="%s" value="%s">',in_array($key,['start','end'],true)?'date':'search',$key,esc_attr($f[$key]));
            }
            echo '</label>';
        }
        echo '<button class="button button-primary">Filtrar</button><a class="button" href="'.esc_url($this->url()).'">Limpar</a></form></details>';
    }

    private function metrics(array $r,bool $has=true): void
    {
        printf('<td>%s</td><td>%s</td><td>%s</td><td>%s</td>',self::number($r['position']),
            self::number($has?$r['clicks']:null,0),self::number($has?$r['impressions']:null,0),
            $r['ctr']===null?'—':self::number($r['ctr']).'%');
    }

    private function detail(array $r): void
    {
        echo '<h2>'.esc_html($r['term']).'</h2>';
        echo '<table class="widefat striped"><thead><tr><th>Período</th><th>Posição média</th><th>Cliques</th><th>Impressões</th><th>CTR</th></tr></thead><tbody>';
        foreach (['Atual'=>$r,'Anterior'=>$r['previous']] as $title=>$stats) {
            echo '<tr><td>'.$title.'</td>';
            $this->metrics($stats,$stats['position']!==null);
            echo '</tr>';
        }
        echo '</tbody></table>';
        if (!$r['days']) {
            echo '<p>Sem dados para o recorte.</p>';
            return;
        }
        $days = array_slice($r['days'],-90,null,true);
        $peak = max(1,...array_column($days,'position'));
        echo '<figure class="csgs-trend"><figcaption>Posição média diária · barras maiores indicam posições melhores · últimas 90 datas com dados</figcaption><div>';
        foreach ($days as $date=>$day) {
            $label = $date.' · '.self::number($day['position']);
            printf('<span role="img" aria-label="%s" title="%s" style="height:%d%%"></span>',esc_attr($label),esc_attr($label),
                $day['position']===null ? 0 : round(100*($peak+1-$day['position'])/$peak));
        }
        echo '</div><small>'.esc_html(array_key_first($days)).'<span>'.esc_html(array_key_last($days)).'</span></small></figure>';
        foreach (['pages'=>'Página','days'=>'Data'] as $key=>$title) {
            echo '<table class="widefat striped"><thead><tr><th>'.$title.'</th><th>Posição média</th><th>Cliques</th><th>Impressões</th><th>CTR</th></tr></thead><tbody>';
            foreach (array_reverse($r[$key],true) as $label=>$item) {
                echo '<tr><td>'.esc_html((string) $label).'</td>';
                $this->metrics($item);
                echo '</tr>';
            }
            echo '</tbody></table>';
        }
    }

    private function listing(array $rows,array $f): void
    {
        $counts = array_count_values(array_column($rows,'movement'));
        $dates = [];
        foreach ($rows as $row) {
            $dates += $row['days'];
        }
        if ($dates) {
            $days = array_keys($dates);
            printf('<p>%s a %s · %d datas com dados · %d termos com posição · %s impressões · %s cliques</p>',
                esc_html(min($days)),esc_html(max($days)),count($days),count($rows)-($counts['none'] ?? 0),
                self::number(array_sum(array_column($rows,'impressions')),0),self::number(array_sum(array_column($rows,'clicks')),0));
        }
        echo '<div class="csgs-indicators">';
        foreach (['total'=>'Termos']+self::MOVES as $key=>$label) {
            printf('<div>%s<strong>%d</strong></div>',$label,$key==='total'?count($rows):($counts[$key] ?? 0));
        }
        echo '</div>';
        if (!$rows) {
            echo '<p>Nenhum termo neste filtro. Use Gerenciar para adicionar palavras-chave.</p>';
            return;
        }
        $page = min((int) ceil(count($rows)/25),max(1,(int) $this->input($_GET,'paged')));
        $this->form('export',$f);
        echo '<button class="button">Exportar CSV filtrado</button></form>';
        echo '<p class="description">Ganho compara o início e o fim da janela. A variação compara a posição final com a do período anterior, usando 100 quando ausente. Valores negativos nessa coluna indicam melhora. A posição diária é ponderada por impressões. O CTR médio usa a média das taxas de cada linha e o CTR geral usa os totais.</p>';
        $this->form('bulk',$f);
        echo '<table class="widefat striped csgs-rank-list"><thead><tr><th class="check-column"><input type="checkbox" aria-label="Selecionar página"></th>
            <th>Palavra-chave</th><th>Coleção</th><th>Inicial</th><th>Final</th><th>Ganho</th><th>Média</th><th>Cliques</th>
            <th>Impressões</th><th>CTR</th><th>Páginas</th><th>Média anterior</th><th>Final anterior</th><th>Variação entre períodos</th><th>CTR médio</th></tr></thead><tbody>';
        foreach (array_slice($rows,($page-1)*25,25) as $r) {
            printf('<tr><th class="check-column"><input type="checkbox" name="ids[]" value="%d" aria-label="%s"></th>
                <td><a href="%s">%s</a>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td>',
                $r['id'],esc_attr($r['term']),esc_url($this->url(['id'=>$r['id']]+$f)),esc_html($r['term']),$r['active']?'':' · Pausado',
                esc_html($r['collection']==='uncategorized'?'Sem categoria':$r['collection']),self::number($r['first']),
                self::number($r['last']),($r['delta']>0?'+':'').self::number($r['delta']));
            $this->metrics($r,(bool) $r['days']);
            echo '<td>'.($r['days']?count($r['pages']):'—').'</td><td>'.self::number($r['previous']['position']).'</td><td>'.
                self::number($r['prior_last']).'</td><td>'.self::number($r['period_delta']).'</td><td>'.self::number($r['mean_ctr']).'</td></tr>';
        }
        echo '</tbody></table><p><select name="operation" aria-label="Ação em lote">
            <option value="pause">Pausar</option><option value="activate">Ativar</option>
            <option value="move">Mover para coleção</option><option value="remove">Excluir</option></select>
            <input name="collection" aria-label="Coleção de destino" placeholder="Coleção de destino" maxlength="100">
            <label><input type="checkbox" name="confirm"> Confirmar exclusão</label> <button class="button">Aplicar aos selecionados</button></p></form>';
        foreach ([-1=>'Anterior',1=>'Próxima'] as $step=>$label) {
            if ($step<0 ? $page>1 : $page*25<count($rows)) {
                printf('<a class="button" href="%s">%s</a> ',esc_url($this->url(['paged'=>$page+$step]+$f)),$label);
            }
        }
    }

    public function page(): void
    {
        $this->access();
        [$scope,$f] = $this->selection($_GET);
        $manage = $this->input($_GET,'view')==='manage';
        echo '<div class="wrap csgs-console"><h1>Rank Tracker</h1>';
        $saved = $this->input($_GET,'saved');
        if ($saved!=='') {
            echo '<div class="notice notice-info"><p>'.($saved==='auto'?'Preferências salvas.':'Termos alterados · '.(int) $saved).'</p></div>';
        }
        printf('<nav><a class="button %s" href="%s">Posições</a><a class="button %s" href="%s">Gerenciar</a>
            <a class="button" href="%s">Search Console</a></nav>',$manage?'':'button-primary',esc_url($this->url()),
            $manage?'button-primary':'',esc_url($this->url(['view'=>'manage'])),esc_url(admin_url('admin.php?page=csgs-seo-search-console')));
        if ($manage) {
            $this->management();
        } else {
            $this->filters($f);
            if ($scope===Store::LEGACY && ($f['country']!=='' || $f['device']!=='')) {
                echo '<p>O histórico do Rank Math não contém país ou dispositivo. Deixe ambos sem filtro para consultar esses dados.</p>';
            } elseif ($scope!==Store::LEGACY && !$this->console->property()) {
                echo '<p>Selecione uma propriedade no Search Console para consultar novas coletas.</p>';
            }
            echo '<p>Posição média ponderada por impressões. O ganho compara a primeira e a última posição observada. Selecione as duas datas para comparar períodos.</p>';
            $rows = Tracker::report($scope,$f);
            if ($f['id']) {
                echo '<a href="'.esc_url($this->url(['id'=>'']+$f)).'">← Voltar à lista filtrada</a>';
                if ($rows) {
                    $this->detail(reset($rows));
                } else {
                    echo '<p>Termo indisponível.</p>';
                }
            } else {
                $this->listing($rows,$f);
            }
        }
        echo '</div>';
    }
}
