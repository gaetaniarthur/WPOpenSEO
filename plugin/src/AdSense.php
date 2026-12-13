<?php

declare(strict_types=1);

namespace Csgs\Seo;

use RuntimeException;

final class AdSense
{
    public const OPTION='sx_adsense_selection';
    public const EVENT='sx_adsense_tick';
    public const PAGE='csgs-seo-adsense';
    public const RECORDS='sx_adsense_history';
    private const STATE='sx_adsense_status';

    public function __construct(public readonly AdSenseClient $client) {}

    public function register(): void
    {
        add_action('init',[$this,'schedule']);
        add_action(self::EVENT,[$this,'tick']);
        add_action('admin_menu',function() {
            add_submenu_page('csgs-seo','Receita do AdSense','AdSense','seo_maxxing_adsense',self::PAGE,[$this,'page']);
        });
        add_action('admin_post_sx_adsense',[$this,'handle']);
        add_action('admin_post_csgs_adsense_callback',[$this,'callback']);
    }

    public static function config(): array
    {
        return (array)get_option(self::OPTION,[])+['account'=>'','currency'=>'USD','auto'=>false,'share'=>''];
    }

    public function schedule(): void
    {
        $c=self::config();
        if ($c['auto'] && $c['account'] && Modules::enabled('adsense') && $this->client->connected()) {
            if (!wp_next_scheduled(self::EVENT)) wp_schedule_event(time()+120,'hourly',self::EVENT);
        } elseif (wp_next_scheduled(self::EVENT)) wp_unschedule_hook(self::EVENT);
    }

    private static function check(): void
    {
        if (!current_user_can('seo_maxxing_adsense')) throw new RuntimeException('Sem permissão.',403);
    }

    private static function shareKey(array $settings,array $report): string
    {
        return wp_hash(serialize([$settings['account'],$settings['currency'],get_current_blog_id(),$report['recipients']??[]]));
    }

    public static function canShare(array $report): bool
    {
        $c=self::config();
        return Modules::enabled('adsense') && $c['share']!=='' && $c['account']!=='' &&
            ($report['source']??'')==='current' && hash_equals($c['share'],self::shareKey($c,$report)) &&
            (wp_doing_cron() || current_user_can('seo_maxxing_adsense'));
    }

    public function select(array $input): void
    {
        self::check();
        $account=(string)($input['account']??'');
        $currency=strtoupper(trim((string)($input['currency']??'USD')));
        if (!$this->client->connected() || !AdSenseClient::valid($account) || !isset(get_option(AdSenseClient::PROPERTIES,[])[$account])
            || !preg_match('/^[A-Z]{3}$/D',$currency)) throw new RuntimeException('Selecione uma conta válida e a moeda de três letras.');
        $c=['account'=>$account,'currency'=>$currency,'auto'=>!empty($input['auto']),'share'=>''];
        if (!empty($input['share'])) {
            if (!current_user_can('seo_maxxing_reports') || !current_user_can('manage_options')) throw new RuntimeException('Sem permissão.',403);
            $report=SeoReports::config();
            if (empty($report['recipients']) || $report['source']!=='current' ||
                !hash_equals(self::recipientKey($report),(string)($input['group']??''))) throw new RuntimeException('Confira os destinatários.');
            $c['share']=self::shareKey($c,$report);
        }
        WorkStore::lock('adsense',function() use ($c) {
            $before=self::config();
            if ($c['account']!==$before['account'] || $c['currency']!==$before['currency']) delete_option(self::STATE);
            update_option(self::OPTION,$c,false);
            $this->schedule();
        });
    }

    private static function recipientKey(array $report): string
    {
        return wp_hash(serialize($report['recipients']));
    }

    private static function scope(array $c): string
    {
        return hash('sha256',$c['account'].'|'.$c['currency']);
    }

    public function collect(bool $manual=true,int $days=60): int
    {
        if ($manual) self::check();
        if (!Modules::enabled('adsense')) throw new RuntimeException('Módulo desativado.');
        return WorkStore::lock('adsense',function()use($days,$manual) {
            $c=self::config();
            $key=self::scope($c);
            $state=get_option(self::STATE,[]);
            $now=current_datetime();
            $until=$now->modify('-1 day')->format('Y-m-d');
            if (!$manual && (!$c['auto'] || ($state['end']??'')===$until || ($state['next']??0)>time())) return 0;
            if (!$c['account'] || !$this->client->connected()) throw new RuntimeException('Conecte e selecione uma conta.');
            $start=$now->modify('-'.max(1,min(366,$days)).' days')->format('Y-m-d');
            try {
                $data=$this->client->report($c['account'],$start,$until,$c['currency']);
                if (!$data['days']) throw new RuntimeException('Nenhuma data com receita disponível.',204);
                $history=(array)get_option(self::RECORDS,[]);
                $items=$data['days']+($history[$key]??[]);
                ksort($items);
                unset($history[$key]);
                $history[$key]=array_slice($items,-730,null,true);
                update_option(self::RECORDS,array_slice($history,-10,null,true),false);
                update_option(self::STATE,['time'=>time(),'start'=>$start,'end'=>$until,'warnings'=>$data['warnings'],'rows'=>count($data['days'])],false);
                return count($data['days']);
            } catch (\Throwable $e) {
                $state['error']=(int)$e->getCode()?:503;
                $state['next']=time()+($state['error']===429?6:1)*HOUR_IN_SECONDS;
                update_option(self::STATE,$state,false);
                throw $e;
            }
        });
    }

    public function tick(): void
    {
        try {$this->collect(false);} catch (\Throwable) { /* Status is displayed on the account page. */ }
    }

    public static function summary(array $range): array
    {
        $c=self::config();
        if (!$c['account'] || !Modules::enabled('adsense')) return [];
        $items=get_option(self::RECORDS,[])[self::scope($c)]??[];
        $items=array_filter($items,static fn($d)=>$d>=$range[0] && $d<=$range[1],ARRAY_FILTER_USE_KEY);
        if (!$items) return [];
        return ['currency'=>$c['currency'],'earnings'=>array_sum(array_column($items,'micros'))/1000000.0,
            'ad_views'=>array_sum(array_column($items,'views')),'ad_days'=>count($items),'records'=>$items];
    }

    public function disconnect(bool $purge=false): void
    {
        self::check();
        WorkStore::lock('adsense',function()use($purge) {
            wp_unschedule_hook(self::EVENT);
            $this->client->forget();
            delete_option(self::OPTION);
            delete_option(self::STATE);
            if ($purge) delete_option(self::RECORDS);
        });
    }

    private function finish(string $flag): never
    {
        wp_safe_redirect(add_query_arg(['page'=>self::PAGE,'status'=>$flag],admin_url('admin.php')),303);
        exit;
    }

    public function callback(): void
    {
        if (!current_user_can('seo_maxxing_adsense')) wp_die('Sem permissão.','',['response'=>403]);
        header('Referrer-Policy: no-referrer');
        try {
            WorkStore::lock('adsense',function() {
                $this->client->authorize((string)wp_unslash($_GET['state']??''),(string)wp_unslash($_GET['code']??''));
                delete_option(self::OPTION);
                delete_option(self::STATE);
                wp_unschedule_hook(self::EVENT);
                $this->client->accounts();
            });
            $this->finish('connected');
        } catch (\Throwable) { $this->finish('error'); }
    }

    public function handle(): void
    {
        if (!current_user_can('seo_maxxing_adsense') || $_SERVER['REQUEST_METHOD']!=='POST') wp_die('Sem permissão.','',['response'=>403]);
        $op=sanitize_key($_POST['op']??'');
        check_admin_referer('sx_adsense_'.$op);
        try {
            switch ($op) {
                case 'connect': wp_redirect($this->client->authorization(),303); exit;
                case 'accounts': $this->client->accounts(); break;
                case 'select': $this->select(wp_unslash($_POST)); break;
                case 'fetch': $this->collect(true,absint($_POST['days']??60)); break;
                case 'disconnect': $this->disconnect(!empty($_POST['purge'])); break;
                default: throw new RuntimeException();
            }
            $this->finish('ok');
        } catch (\Throwable $e) { $this->finish($e->getCode()===204?'empty':'error'); }
    }

    private static function form(string $op): void
    {
        printf('<form method="post" action="%s"><input type="hidden" name="action" value="sx_adsense"><input type="hidden" name="op" value="%s">',
            esc_url(admin_url('admin-post.php')),esc_attr($op));
        wp_nonce_field('sx_adsense_'.$op);
    }

    private static function end(string $label): void
    {
        submit_button($label,'secondary','submit',false);
        echo '</form>';
    }

    public static function dashboard(): void
    {
        if (!current_user_can('seo_maxxing_adsense') || !self::config()['account']) return;
        $dates=ReportData::windows(30);
        $data=self::summary($dates['current']);
        printf('<section class="csgs-directory"><h2>Receita estimada do AdSense</h2><div><a href="%s"><span class="dashicons dashicons-chart-area"></span><strong>%s</strong><span>%s</span></a></div></section>',
            esc_url(admin_url('admin.php?page='.self::PAGE)),esc_html($data?$data['currency'].' '.number_format_i18n($data['earnings'],2):'Sem dados'),
            esc_html(($data['ad_days']??0).' de 30 dias com dados · conta completa'));
    }

    public function page(): void
    {
        if (!current_user_can('seo_maxxing_adsense')) wp_die('Sem permissão.','',['response'=>403]);
        $c=self::config();
        $state=get_option(self::STATE,[]);
        echo '<div class="wrap"><h1>Google AdSense</h1><p>Receita estimada de toda a conta. O valor final pode mudar. As datas seguem o período de relatório do Google.</p>';
        $message=['ok'=>'Operação concluída.','connected'=>'Conta conectada.','empty'=>'Não há dados nesse intervalo.','error'=>'Operação não concluída. Confira a autorização, a moeda, o período e os destinatários.'];
        $flag=sanitize_key($_GET['status']??'');
        if (isset($message[$flag])) echo '<div class="notice notice-info"><p>'.esc_html($message[$flag]).'</p></div>';
        if (!$this->client->configured()) {
            echo '<p>Configure as constantes <code>SEO_MAXXING_ADSENSE_CLIENT_ID</code> e <code>SEO_MAXXING_ADSENSE_CLIENT_SECRET</code> no servidor, habilite a API AdSense Management e cadastre o retorno OAuth <code>'.esc_html(AdSenseClient::callback()).'</code>. Use HTTPS e Sodium.</p>';
        } elseif (!$this->client->connected()) {
            self::form('connect');self::end('Conectar ao AdSense em modo de leitura');
        } else {
            $accounts=get_option(AdSenseClient::PROPERTIES,[]);
            self::form('accounts');self::end('Atualizar lista de contas');
            if (!$accounts) echo '<p>Nenhuma conta disponível.</p>';
            else {
                self::form('select');
                echo '<p><label>Conta <select required name="account">';
                foreach ($accounts as $id=>$label) printf('<option value="%s"%s>%s</option>',esc_attr($id),selected($id,$c['account'],false),esc_html($label.' · '.$id));
                printf('</select></label> <label>Moeda <input class="small-text" name="currency" maxlength="3" pattern="[A-Za-z]{3}" required value="%s"></label></p>',esc_attr($c['currency']));
                printf('<p><label><input type="checkbox" name="auto" value="1"%s> Coletar diariamente os 60 dias anteriores</label></p>',checked($c['auto'],true,false));
                $report=SeoReports::config();
                if (current_user_can('manage_options') && current_user_can('seo_maxxing_reports') && $report['recipients'] && $report['source']==='current') {
                    printf('<input type="hidden" name="group" value="%s"><p><label><input type="checkbox" name="share" value="1"%s> Incluir receita nos relatórios para %s. Alterar a lista suspende a autorização.</label></p>',
                        esc_attr(self::recipientKey($report)),checked(self::canShare($report),true,false),esc_html(implode(', ',$report['recipients'])));
                }
                self::end('Salvar conta e automação');
            }
            if ($c['account']) {
                self::form('fetch');
                echo '<p><label>Dias anteriores <input type="number" min="1" max="366" value="60" name="days"></label></p>';
                self::end('Atualizar receita');
            }
        }
        if ($c['account']) {
            if (!empty($state['time'])) printf('<p>Última coleta em %s · %d dias retornados.</p>',esc_html(wp_date('d/m/Y H:i',$state['time'])),(int)$state['rows']);
            if (!empty($state['warnings'])) echo '<p>O Google retornou avisos. Confira a cobertura das datas.</p>';
            if (!empty($state['error'])) echo '<p>Última tentativa sem atualização. Código '.(int)$state['error'].'. O histórico foi preservado.</p>';
            $period=ReportData::windows(30);
            $a=self::summary($period['current']);$b=self::summary($period['previous']);
            $money=static fn($d)=>$d?$d['currency'].' '.number_format_i18n($d['earnings'],2):'Sem dados';
            printf('<h2>Últimos 30 dias · %s</h2><p>Período anterior · %s</p>',esc_html($money($a)),esc_html($money($b)));
            if ($a) {
                echo '<table class="widefat striped"><thead><tr><th>Dia</th><th>Receita estimada</th><th>Visualizações</th></tr></thead><tbody>';
                $max=max(1,...array_map('abs',array_column($a['records'],'micros')));
                foreach (array_reverse($a['records'],true) as $day=>$values) {
                    printf('<tr><td>%s</td><td><span style="display:inline-block;width:35%%;background:#e0e0e0" aria-hidden="true"><span style="display:block;height:8px;background:#50575e;width:%d%%"></span></span> %s</td><td>%s</td></tr>',
                        esc_html($day),(int)round(100*abs($values['micros'])/$max),esc_html($c['currency'].' '.number_format_i18n($values['micros']/1000000,2)),esc_html(number_format_i18n($values['views'])));
                }
                echo '</tbody></table>';
            }
        }
        if (get_option(AdSenseClient::TOKEN) || get_option(self::RECORDS)) {
            self::form('disconnect');
            echo '<p><label><input type="checkbox" name="purge" value="1"> Apagar também o histórico local de receita de todas as contas</label></p>';
            self::end('Desconectar localmente');
        }
        echo '</div>';
    }
}
