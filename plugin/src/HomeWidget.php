<?php
declare(strict_types=1);

namespace Csgs\Seo;

final class HomeWidget
{
    private const CACHE = 'sx_home_summary_v1';
    private const EVENT = 'sx_home_refresh';

    public function __construct(private SearchConsole $search, private Analytics $analytics) {}

    public function register(): void
    {
        add_action(self::EVENT, [$this, 'refresh']);
        add_action('wp_dashboard_setup', function () {
            if (!current_user_can('edit_posts')) return;
            wp_add_dashboard_widget('sx_dashboard', 'SEO Maxxing', [$this, 'render']);
            if (!wp_next_scheduled(self::EVENT)) wp_schedule_event(time(), 'hourly', self::EVENT);
        });
    }

    private function identity(): string
    {
        $ga = $this->analytics->config();
        return hash('sha256', serialize([$this->search->scope(), $ga['property'] ?? '', $ga['stream'] ?? '', home_url('/')]));
    }

    // Only the scheduled worker touches reporting tables. Never call Google here.
    public function refresh(): void
    {
        global $wpdb;
        $data = ['time'=>time(), 'identity'=>$this->identity()];
        if (Modules::enabled('search') && SearchConsoleStore::ready()) {
            $scope = $this->search->property() ? $this->search->scope() : SearchConsoleStore::LEGACY;
            $data['legacy'] = $scope === SearchConsoleStore::LEGACY;
            $table = SearchConsoleStore::table('metrics');
            $end = $wpdb->get_var($wpdb->prepare('SELECT MAX(day) FROM %i WHERE scope=%s', $table, $scope));
            if ($end) $data['search'] = $this->periods($table, $scope, $end);
            foreach (SearchConsoleStore::inspections($scope, [], 0, 0, true) as $item) {
                if ($item['verdict'] === 'FAIL') $data['failed'] = ($data['failed'] ?? 0) + (int)$item['total'];
            }
        }
        if (Modules::enabled('analytics') && AnalyticsStore::ready()) {
            $job = $this->analytics->state()['daily'] ?? [];
            if (!empty($job['dataset'])) {
                $values = $wpdb->get_results($wpdb->prepare(
                    "SELECT dimension,SUM(sessions) AS total FROM %i WHERE dataset=%s
                     AND dimension IN ('organic','prevorganic') GROUP BY dimension", AnalyticsStore::table(), $job['dataset']), OBJECT_K);
                if (isset($values['organic']->total)) {
                    $data['ga'] = [$job['start'], $job['end'], $values['organic']->total, $values['prevorganic']->total ?? null];
                }
            }
        }
        $monitor = new Monitor404();
        if (Modules::enabled('monitor') && $monitor->ready() && $monitor->options()['enabled']) {
            $data['missing'] = (int)$wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM %i WHERE last_seen >= %s',
                $monitor->table(), gmdate('Y-m-d H:i:s', time()-7*DAY_IN_SECONDS)));
        }
        if (Modules::enabled('reports') && ServiceStore::ready()) {
            foreach (PageSpeed::DEVICES as $device=>$label) {
                $row = $wpdb->get_row($wpdb->prepare('SELECT score,measured_at FROM %i WHERE device=%s AND measured_at IS NOT NULL ORDER BY measured_at DESC LIMIT 1',
                    ServiceStore::table('speed'), $device));
                if (isset($row->score)) $data['speed'][$label] = [(int)$row->score, substr($row->measured_at,0,10)];
            }
        }
        update_option(self::CACHE, $data, false);
    }

    private function periods(string $table, string $scope, string $end): array
    {
        global $wpdb;
        $date = new \DateTimeImmutable($end, new \DateTimeZone('UTC'));
        $start = $date->modify('-29 days')->format('Y-m-d');
        $from = $date->modify('-59 days')->format('Y-m-d');
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT (day >= %s) AS recent,COUNT(DISTINCT day) AS days,SUM(clicks) AS clicks,
             SUM(impressions) AS impressions,100*SUM(clicks)/NULLIF(SUM(impressions),0) AS ctr,
             SUM(ranking*impressions)/NULLIF(SUM(impressions),0) AS position_value
             FROM %i WHERE scope=%s AND day BETWEEN %s AND %s GROUP BY recent",
             $start, $table, $scope, $from, $end), OBJECT_K);
        // Compare the same queries, weighted by impressions. A new term isn't a ranking gain.
        $terms = $wpdb->get_row($wpdb->prepare(
            "SELECT COUNT(CASE WHEN cur BETWEEN 1 AND 100 THEN 1 END) AS present_count,
                COUNT(CASE WHEN prior BETWEEN 1 AND 100 THEN 1 END) AS past_count,
                COUNT(CASE WHEN ROUND(cur,1)<ROUND(prior,1) THEN 1 END) AS improved,
                COUNT(CASE WHEN ROUND(cur,1)>ROUND(prior,1) THEN 1 END) AS declined
             FROM (SELECT term,
                SUM(IF(day>=%s,ranking*impressions,0))/NULLIF(SUM(IF(day>=%s,impressions,0)),0) AS cur,
                SUM(IF(day<%s,ranking*impressions,0))/NULLIF(SUM(IF(day<%s,impressions,0)),0) AS prior
                FROM %i WHERE scope=%s AND day BETWEEN %s AND %s AND term<>'' GROUP BY term) AS positions",
            $start, $start, $start, $start, $table, $scope, $from, $end));
        if (isset($rows[1])) $rows[1]->terms = $terms->present_count ?? null;
        if (isset($rows[0])) $rows[0]->terms = $terms->past_count ?? null;
        $days = $wpdb->get_results($wpdb->prepare(
            'SELECT day,SUM(clicks) AS clicks FROM %i WHERE scope=%s AND day BETWEEN %s AND %s GROUP BY day ORDER BY day',
            $table, $scope, $start, $end), OBJECT_K);
        $series = [];
        for ($i=29;$i>=0;$i--) $series[] = $days[$date->modify("-$i days")->format('Y-m-d')]->clicks ?? null;
        $previous = (($rows[1]->days ?? 0)==30 && ($rows[0]->days ?? 0)==30) ? (array)$rows[0] : [];
        return ['start'=>$start,'end'=>$end,'now'=>(array)($rows[1] ?? []),'previous'=>$previous,'series'=>$series,
            'improved'=>(int)($terms->improved ?? 0),'declined'=>(int)($terms->declined ?? 0),
            'legacy'=>$scope===SearchConsoleStore::LEGACY];
    }

    private static function range(string $start, string $end): string
    {
        return gmdate('d/m', strtotime($start.' UTC')).' – '.gmdate('d/m/Y', strtotime($end.' UTC'));
    }

    private static function metric(string $label, $value, $before, int $precision=0, string $suffix='', bool $inverse=false): void
    {
        echo '<div><span>'.esc_html($label).'</span><strong>';
        echo $value===null ? '—' : esc_html(number_format_i18n((float)$value,$precision).$suffix);
        echo '</strong>';
        if ($value!==null && $before>0) {
            $change = round(100*($value-$before)/$before,1);
            $class = ($inverse ? -$change : $change);
            printf('<small class="%s">%s%s%%</small>', $class<0?'down':($class>0?'up':''),
                $change>0?'+':'',esc_html(number_format_i18n($change,1)));
        }
        echo '</div>';
    }

    private static function chart(array $values): void
    {
        $max = max(1,max($values));
        echo '<svg viewBox="0 0 300 42" role="img" aria-label="Cliques por dia, do mais antigo ao mais recente" width="100%">';
        foreach ($values as $i=>$value) {
            if ($value===null) continue;
            $height = max(1,(int)round(40*$value/$max));
            printf('<rect x="%d" y="%d" width="7" height="%d" rx="1" fill="%s"><title>%d cliques</title></rect>',
                1+10*$i,41-$height,$height,$value?'currentColor':'#a7aaad',$value);
        }
        echo '</svg>';
    }

    private static function link(string $page, string $text): void
    {
        printf('<a href="%s">%s</a>',esc_url(admin_url('admin.php?page=csgs-seo-'.$page)),esc_html($text));
    }

    private static function allowed(string $module): bool
    {
        return current_user_can('seo_maxxing_'.$module) && Modules::enabled($module);
    }

    public function render(): void
    {
        if (!current_user_can('edit_posts')) return;
        $data = get_option(self::CACHE,[]);
        if (($data['identity'] ?? '') !== $this->identity()) $data = [];
        $search = self::allowed('search');
        $analytics = self::allowed('analytics');
        $reports = self::allowed('reports');
        $monitor = self::allowed('monitor');
        echo <<<'CSS'
<style>
#sx_dashboard .sx-home{color:#1d2327;font-variant-numeric:tabular-nums;line-height:1.5;container-type:inline-size}
#sx_dashboard .sx-heading,#sx_dashboard .sx-links{display:flex;flex-wrap:wrap;align-items:center;gap:6px 12px}
#sx_dashboard .sx-heading{justify-content:space-between;padding:10px 0 0;border-top:1px solid #e2e4e7;margin-top:12px}
#sx_dashboard .sx-heading:first-child{border:0;margin:0;padding:0}
#sx_dashboard .sx-links:not(:empty){margin-top:12px}
#sx_dashboard .sx-home a{text-decoration:none}
#sx_dashboard .sx-home a:hover{text-decoration:underline}
#sx_dashboard .sx-heading a{font-weight:600}
#sx_dashboard .sx-home span,#sx_dashboard .sx-home small{font-size:12px;color:#50575e}
#sx_dashboard .sx-grid{display:grid;grid-template-columns:repeat(6,minmax(0,1fr));gap:12px 6px;margin:14px 0 6px}
#sx_dashboard .sx-grid>div{grid-column:span 2}
#sx_dashboard .sx-grid>div:nth-child(-n+2){grid-column:span 3}
#sx_dashboard .sx-grid span{display:block}
#sx_dashboard .sx-home strong{font-size:18px;letter-spacing:-.4px;margin-right:6px;overflow-wrap:anywhere}
#sx_dashboard .sx-grid>div:nth-child(-n+2) strong{font-size:23px}
#sx_dashboard .sx-home .up{color:#135e96}
#sx_dashboard .sx-home .down{color:#a32918}
#sx_dashboard .sx-home svg{display:block;color:#3977a5;margin-bottom:4px}
#sx_dashboard .sx-organic span{margin-right:12px}
@container(max-width:320px){#sx_dashboard .sx-grid>div{grid-column:span 3}#sx_dashboard .sx-grid>div:last-child{grid-column:span 6}}
</style>
CSS;
        echo '<div class="sx-home">';
        if (!$data && ($search || $analytics || $monitor || $reports)) {
            echo '<p>Aguardando o primeiro resumo do cron do WordPress.</p>';
        }
        if ($data && $data['time'] < time()-2*HOUR_IN_SECONDS && ($search || $analytics || $monitor || $reports)) {
            echo '<p>Resumo desatualizado. Confira o cron do WordPress.</p>';
        }
        if ($search && !empty($data['search']['now'])) {
            $s = $data['search'];
            $now = $s['now'];
            echo '<div class="sx-heading">';
            self::link('search-console'.($s['legacy']?'&source=legacy':''),$s['legacy']?'Histórico importado':'Search Console');
            echo '<span>'.esc_html(self::range($s['start'],$s['end'])).'</span></div>';
            if (strtotime($s['end'].' UTC') < time()-7*DAY_IN_SECONDS) {
                echo '<small>Último dado há mais de 7 dias. Confira a coleta.</small>';
            }
            echo '<div class="sx-grid">';
            foreach (['clicks'=>'Cliques','impressions'=>'Impressões','ctr'=>'CTR','position_value'=>'Posição média','terms'=>'Termos no top 100'] as $key=>$label) {
                self::metric($label,$now[$key],$s['previous'][$key] ?? null,$key==='ctr'?2:($key==='position_value'?1:0),$key==='ctr'?'%':'',$key==='position_value');
            }
            echo '</div>';
            self::chart($s['series']);
            echo '<small>Cliques por dia · '.($s['previous']?'variações sobre os 30 dias anteriores':(int)$now['days'].'/30 dias com dados · sem comparação').'</small>';
            if ($s['previous'] && ($s['improved'] || $s['declined'])) {
                printf('<div>Termos em comum · %d em alta · %d em queda</div>',$s['improved'],$s['declined']);
            }
        } elseif ($search && $data) {
            self::link('search-console','Verificar coleta do Search Console');
        }
        if ($analytics) {
            echo '<div class="sx-heading">';
            self::link('ga4','Google Analytics 4');
            if (isset($data['ga'])) {
                [$from,$to,$value,$previous] = $data['ga'];
                echo '<span>'.esc_html(self::range($from,$to)).'</span></div><div class="sx-organic">';
                self::metric('Sessões orgânicas',$value,$previous);
            } elseif ($data) echo '<span>Sem coleta diária</span>';
            echo '</div>';
        }
        if ($reports && !empty($data['speed'])) {
            echo '<div class="sx-heading">';
            self::link('services&tab=speed','PageSpeed');
            foreach ($data['speed'] as $device=>[$score,$day]) {
                printf('<span title="%s">%s <b>%d</b>/100</span>',esc_attr($day),esc_html($device),$score);
            }
            echo '</div>';
        }
        echo '<div class="sx-links">';
        if ($monitor && isset($data['missing'])) self::link('monitor-404',$data['missing'].' URLs com 404 em 7 dias');
        if ($search && !empty($data['failed'])) self::link('search-console&view=inspection'.(($data['legacy'] ?? false)?'&source=legacy':''),$data['failed'].' URLs com falha na inspeção');
        if ($reports && $data && empty($data['speed'])) self::link('services&tab=speed','Configurar PageSpeed');
        if (self::allowed('rank')) self::link('rank-tracker','Posições e variações');
        echo '</div><div class="sx-heading">';
        self::link('dashboard','Abrir painel de SEO →');
        if ($data && ($search || $analytics || $monitor || $reports)) echo '<small>Resumo de '.esc_html(wp_date('d/m H:i',$data['time'])).'</small>';
        echo '</div></div>';
    }
}
