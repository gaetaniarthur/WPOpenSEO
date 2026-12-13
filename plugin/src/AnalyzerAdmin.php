<?php

declare(strict_types=1);

namespace Csgs\Seo;

use Csgs\Seo\AnalyzerHistory as History;
use Csgs\Seo\SeoAnalyzer as Analyzer;

final class AnalyzerAdmin
{
    private const PAGE = 'csgs-seo-analyzer';
    private const TABS = ['site'=>'Meu site','competitor'=>'Concorrente','compare'=>'Comparar','history'=>'Histórico'];

    public function register(): void
    {
        add_action('admin_menu',function (): void {
            add_submenu_page('csgs-seo','SEO Analyzer','SEO Analyzer','seo_maxxing_analyzer',self::PAGE,[$this,'page']);
        },12);
        add_action('admin_post_csgs_analyze',[$this,'handle']);
    }

    private function url(array $args=[]): string
    {
        return add_query_arg(['page'=>self::PAGE]+$args,admin_url('admin.php'));
    }

    private function input(string $key,array $data): string
    {
        return is_string($data[$key] ?? null) ? trim(wp_unslash($data[$key])) : '';
    }

    private function form(string $op,array $args=[]): void
    {
        printf('<form method="post" class="csgs-filters" action="%s">',esc_url(admin_url('admin-post.php')));
        foreach (['action'=>'csgs_analyze','op'=>$op]+$args as $name=>$value) {
            printf('<input type="hidden" name="%s" value="%s">',esc_attr($name),esc_attr($value));
        }
        wp_nonce_field('csgs_analyze','_wpnonce',false);
    }

    private function access(): void
    {
        if (!current_user_can('seo_maxxing_analyzer')) {
            wp_die('Acesso negado.','',['response'=>403]);
        }
    }

    public function handle(): void
    {
        $this->access();
        check_admin_referer('csgs_analyze');
        $op = $this->input('op',$_POST);
        $id = $this->input('id',$_POST);
        if ($op==='export') {
            $reports = History::all();
            $right = $this->input('right',$_POST);
            if (!isset($reports[$id]) || ($right && !isset($reports[$right]))) {
                wp_die('Análise indisponível.','',['response'=>404]);
            }
            $this->csv($reports[$id],$reports[$right] ?? null);
        }
        if (!in_array($op,['site','competitor'],true)) {
            wp_die('Ação inválida.','',['response'=>400]);
        }
        try {
            $report = (new Analyzer())->run($this->input('url',$_POST),$op==='site');
            $args = ['view'=>$op,'id'=>History::save($report)];
        } catch (\RuntimeException $e) {
            set_transient('csgs_analysis_error_'.get_current_user_id(),$e->getMessage(),60);
            $args = ['view'=>$op,'failed'=>1];
        }
        wp_safe_redirect($this->url($args));
        exit;
    }

    private function csv(array $left,?array $right): never
    {
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="seo-analyzer.csv"');
        $out = fopen('php://output','w');
        $write = static function (array $values) use ($out) {
            fputcsv($out,array_map(static fn($v)=>preg_match('/^\s*[=+\-@]/u',(string) $v)?"'".$v:$v,$values),';','"','');
        };
        $write(['Amostra','Origem','URL','Data UTC','Nota','Grupo','Teste','Estado','Evidência','Ação','Motor','Peso']);
        foreach (['A'=>$left,'B'=>$right] as $key=>$report) {
            if (!$report) {
                continue;
            }
            foreach ($report['checks'] as $id=>$row) {
                $write([$key,$report['source'],$report['url'],gmdate('c',$report['date']),$report['score'],
                    Analyzer::GROUPS[$row['group']],Analyzer::LABELS[$id],Analyzer::STATES[$row['status']],$row['detail'],$row['fix'],
                    $report['engine']??'',$row['weight']??'']);
            }
            foreach ($report['unmapped']??[] as $id=>$row) {
                $write([$key,$report['source'],$report['url'],gmdate('c',$report['date']),'',$row['group'],$id,
                    $row['status'],'Histórico sem avaliação','','','']);
            }
        }
        fclose($out);
        exit;
    }

    private function label(array $report): string
    {
        return self::TABS[$report['kind']].' · '.wp_date('d/m/Y H:i:s',$report['date']).' · '.$report['source'].' · '.$report['url'];
    }

    private function archive(array $reports): void
    {
        echo '<p>Até 20 análises por origem e tipo de página. O histórico importado mantém os estados originais, sem recalcular a nota.</p>';
        if (!$reports) {
            echo '<p>Nenhuma análise salva.</p>';
            return;
        }
        echo '<table class="widefat striped"><thead><tr><th>Amostra</th><th>Nota</th><th>Testes</th><th>Falhas</th><th>Ações</th></tr></thead><tbody>';
        foreach ($reports as $id=>$report) {
            $counts = array_count_values(array_column($report['checks'],'status'));
            printf('<tr><td><a href="%s">%s</a></td><td data-title="Nota">%s</td><td data-title="Testes">%d</td><td data-title="Falhas">%d</td><td><a href="%s">Comparar</a></td></tr>',
                esc_url($this->url(['view'=>$report['kind'],'id'=>$id])),esc_html($this->label($report)),
                $report['score'] ?? '—',count($report['checks']),$counts['fail'] ?? 0,esc_url($this->url(['view'=>'compare','id'=>$id])));
        }
        echo '</tbody></table>';
    }

    private function select(string $name,string $label,array $options,string $value): void
    {
        printf('<label>%s<select name="%s">',esc_html($label),esc_attr($name));
        foreach ($options as $key=>$title) {
            printf('<option value="%s" %s>%s</option>',esc_attr($key),selected($key,$value,false),esc_html($title));
        }
        echo '</select></label>';
    }

    private function display(array $reports,string $view): void
    {
        $compare = $view==='compare';
        $main = $this->input('id',$_GET);
        $other = $this->input('right',$_GET);
        $filtered = array_filter($reports,static fn($r)=>$compare || $r['kind']===$view);
        if (!isset($filtered[$main])) {
            $main = array_key_first($filtered);
        }
        if (!$compare) {
            $own = $view==='site';
            $this->form($view);
            printf('<label>%s<input name="url" type="url" maxlength="2048" required value="%s" placeholder="https://exemplo.com/"></label>
                <button class="button button-primary">Analisar agora</button></form>',
                $own?'Página pública deste site':'Página pública do concorrente',
                esc_attr($own?home_url('/'):($filtered[$main]['url'] ?? '')));
            echo '<p>Uma página por execução, sem parâmetros. A análise lê o HTML, o robots.txt e um sitemap. No próprio site, pode incluir uma amostra de recursos estáticos e o domínio alternativo autorizado.</p>';
            if ($own) {
                echo '<a href="'.esc_url(ServicesAdmin::url('analyzer')).'">Configurar verificação de domínio</a>';
            }
        }
        if (!$main || ($compare && count($reports)<2)) {
            echo '<p>'.($compare?'Salve pelo menos duas análises para comparar.':'Nenhuma análise salva para esta origem.').'</p>';
            return;
        }
        $left = $filtered[$main];
        $right = null;
        if ($compare) {
            if (!isset($reports[$other]) || $main===$other) {
                $others = array_diff_key($reports,[$main=>true]);
                $other = array_key_first(array_filter($others,static fn($r)=>$r['kind']!==$left['kind'])) ?? array_key_first($others);
            }
            $right = $reports[$other];
        }
        $status = $this->input('state',$_GET);
        $group = $this->input('group',$_GET);
        $diff = $compare && $this->input('diff',$_GET)==='1';
        printf('<form class="csgs-filters" method="get"><input type="hidden" name="page" value="%s"><input type="hidden" name="view" value="%s">',self::PAGE,esc_attr($view));
        $labels = array_map([$this,'label'],$filtered);
        $this->select('id',$compare?'Amostra A':'Resultado salvo',$labels,$main);
        if ($compare) {
            $this->select('right','Amostra B',$labels,$other);
        }
        $this->select('group','Categoria',[''=>'Todas']+Analyzer::GROUPS,$group);
        $this->select('state','Estado',[''=>'Todos']+Analyzer::STATES,$status);
        if ($compare) {
            printf('<label><span><input type="checkbox" name="diff" value="1" %s> Estados diferentes</span></label>',checked($diff,true,false));
        }
        echo '<button class="button">Exibir</button></form>';
        foreach (['A'=>$left,'B'=>$right] as $key=>$report) {
            if (!$report) {
                continue;
            }
            $counts = array_count_values(array_column($report['checks'],'status'));
            echo '<p><strong>'.($compare?$key.' · ':'').esc_html($this->label($report)).'</strong></p><div class="csgs-indicators">';
            echo '<div>Nota local<strong>'.($report['score']===null?'—':$report['score'].'/100').'</strong></div>';
            foreach (Analyzer::STATES as $state=>$title) {
                printf('<div>%s<strong>%d</strong></div>',$title,$counts[$state] ?? 0);
            }
            echo '</div>';
            if (isset($report['engine'])) {
                echo '<p>Versão do motor '.esc_html($report['engine']).'</p>';
            }
            if (!empty($report['unmapped'])) {
                echo '<details><summary>'.count($report['unmapped']).' testes históricos fora da nota</summary><ul>';
                foreach ($report['unmapped'] as $name=>$row) {
                    echo '<li>'.esc_html($name.' · '.$row['group'].' · '.$row['status']).'</li>';
                }
                echo '</ul></details>';
            }
        }
        echo '<p>A nota pondera os testes locais aplicáveis. Resultados informativos ficam fora do cálculo. Os critérios do Rank Math podem diferir.</p>';
        if (!$compare && ($left['kind']??'')==='site' && ($left['checks']['mobile_snapshot']['status']??'')==='ok') {
            $sample=PageSpeed::latest($left['url']);
            if ($sample && ($uri=PageSpeed::shot($sample['sample_id']))) {
                echo '<details><summary>Captura móvel mais recente</summary><img style="max-width:320px" alt="Captura do PageSpeed" src="'.esc_attr($uri).'"></details>';
            }
        }
        echo '<details><summary>Limites da amostra</summary><p>As prévias usam cortes por caracteres. O tempo mede uma leitura do servidor. A análise não renderiza JavaScript nem executa PageSpeed, Safe Browsing ou testes de minificação de arquivos externos. A análise da página inicial inclui até 100 posts e páginas recentes e o índice local de links.</p></details>';
        $this->form('export',['id'=>$main,'right'=>$compare?$other:'']);
        echo '<button class="button">Exportar CSV completo</button></form>';
        $seen = 0;
        foreach (Analyzer::GROUPS as $cat=>$title) {
            if ($group!=='' && $group!==$cat) {
                continue;
            }
            $open = false;
            foreach ($left['checks']+($right['checks'] ?? []) as $id=>$item) {
                $a = $left['checks'][$id] ?? null;
                $b = $right['checks'][$id] ?? null;
                $sa = $a['status'] ?? '';
                $sb = $b['status'] ?? '';
                if ($item['group']!==$cat || ($status!=='' && $status!==$sa && $status!==$sb) || ($diff && $sa===$sb)) {
                    continue;
                }
                if (!$open) {
                    echo '<h2>'.$title.'</h2><table class="widefat striped"><thead><tr><th>Verificação</th>';
                    echo $compare?'<th>A</th><th>B</th><th>Comparação</th>':'<th>Resultado e recomendação</th>';
                    echo '</tr></thead><tbody>';
                    $open = true;
                }
                $seen++;
                echo '<tr><th scope="row">'.esc_html(Analyzer::LABELS[$id]).'</th>';
                foreach ($compare?[$a,$b]:[$a] as $index=>$row) {
                    echo $compare ? '<td data-title="'.($index?'B':'A').'">' : '<td>';
                    if (!$row) {
                        echo 'Não avaliado</td>';
                        continue;
                    }
                    printf('<strong>%s</strong> · %s',Analyzer::STATES[$row['status']],esc_html($row['detail']));
                    if ($row['fix']) {
                        echo '<details><summary>Como corrigir</summary>'.esc_html($row['fix']).'</details>';
                    }
                    echo '</td>';
                }
                if ($compare) {
                    echo '<td>'.(!$a || !$b?'Sem par':($sa===$sb?'Mesmo estado':'Estado diferente')).'</td>';
                }
                echo '</tr>';
            }
            if ($open) {
                echo '</tbody></table>';
            }
        }
        if (!$seen) {
            echo '<p>Nenhum teste corresponde aos filtros.</p>';
        }
    }

    public function page(): void
    {
        $this->access();
        $view = $this->input('view',$_GET);
        $view = isset(self::TABS[$view])?$view:'site';
        echo '<div class="wrap csgs-console csgs-analyzer"><h1>SEO Analyzer</h1>';
        if (isset($_GET['failed'])) {
            $key = 'csgs_analysis_error_'.get_current_user_id();
            echo '<div class="notice notice-error"><p>'.esc_html(get_transient($key) ?: 'Falha na análise.').' Histórico anterior preservado.</p></div>';
            delete_transient($key);
        }
        echo '<nav aria-label="Análise técnica">';
        foreach (self::TABS as $key=>$title) {
            printf('<a class="button %s" href="%s">%s</a>',$key===$view?'button-primary':'',esc_url($this->url(['view'=>$key])),$title);
        }
        echo '</nav>';
        $reports = History::all();
        if ($view==='history') {
            $this->archive($reports);
        } else {
            $this->display($reports,$view);
        }
        echo '</div>';
    }
}
