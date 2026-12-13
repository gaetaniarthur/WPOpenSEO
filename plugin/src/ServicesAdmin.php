<?php

declare(strict_types=1);

namespace Csgs\Seo;

final class ServicesAdmin
{
    public const PAGE='csgs-seo-services';
    private const TABS=['reports'=>'Relatórios','speed'=>'PageSpeed','analyzer'=>'Auditoria','trends'=>'Google Trends'];
    private static string $notice='';
    private static string $error='';

    public static function register(): void
    {
        add_action('admin_menu',static function ():void {
            $hook=add_submenu_page('csgs-seo','Relatórios e desempenho','Relatórios e desempenho','seo_maxxing_reports',self::PAGE,[self::class,'page']);
            add_action('load-'.$hook,[self::class,'handle']);
        },20);
    }

    public static function handle(): void
    {
        if (($_SERVER['REQUEST_METHOD']??'')!=='POST') {
            return;
        }
        check_admin_referer(self::PAGE);
        Access::reports();
        $raw=wp_unslash($_POST);
        try {
            switch ($raw['sx_action']??'') {
                case 'reports':
                    SeoReports::configure($raw);
                    break;
                case 'speed':
                    PageSpeed::configure($raw);
                    break;
                case 'queue':
                    $id=absint($raw['post_id']??0);
                    $device=$raw['device']??'';
                    if (!PageSpeed::queue($id,$device,true)) {
                        throw new \RuntimeException('A página está na fila, em espera por cota ou fora das regras de coleta.');
                    }
                    self::$notice='Atualização solicitada. A execução respeita a cota diária.';
                    return;
                case 'speed-import':
                    $apply=isset($raw['confirm']);
                    $report=PageSpeed::importLegacy($apply);
                    self::$notice=($apply?'Importação concluída. ':'Prévia. ').$report['measurements'].' medições de origem.';
                    return;
                case 'analyzer':
                    $host=strtolower((string)wp_parse_url(home_url('/'),PHP_URL_HOST));
                    update_option(AnalyzerSignals::OPTION,['alias'=>isset($raw['alias'])?$host:''],false);
                    break;
                case 'trends':
                    Trends::configure($raw);
                    break;
                default:
                    throw new \RuntimeException('Ação inválida.');
            }
            self::$notice='Configurações salvas.';
        } catch (\Throwable $e) {
            self::$error=$e instanceof \RuntimeException?$e->getMessage():'Confira os campos e o estado da instalação.';
        }
    }

    private static function form(string $op): void
    {
        echo '<form method="post"><input type="hidden" name="sx_action" value="'.esc_attr($op).'">';
        wp_nonce_field(self::PAGE);
    }

    private static function check(string $label,string $name,bool $checked): void
    {
        printf('<label><input name="%s" type="checkbox" value="1"%s> %s</label> &nbsp; ',esc_attr($name),checked($checked,true,false),esc_html($label));
    }

    private static function field(string $label,string $name,mixed $value,string $type='text',string $limits=''): void
    {
        printf('<p><label for="sx-%1$s"><strong>%2$s</strong></label><br>',esc_attr($name),esc_html($label));
        if ($type==='textarea') {
            printf('<textarea id="sx-%1$s" name="%1$s" rows="3" class="large-text">%2$s</textarea>',esc_attr($name),esc_textarea($value));
        } else {
            printf('<input type="%1$s" id="sx-%2$s" name="%2$s" class="%3$s" value="%4$s" %5$s>',esc_attr($type),
                esc_attr($name),$type==='number'?'small-text':'regular-text',esc_attr((string)$value),$limits);
        }
        echo '</p>';
    }

    private static function select(string $name,string $label,array $items,mixed $current): void
    {
        printf('<label>%s <select name="%s">',esc_html($label),esc_attr($name));
        foreach ($items as $value=>$description) {
            printf('<option value="%s"%s>%s</option>',esc_attr((string)$value),selected($current,$value,false),esc_html($description));
        }
        echo '</select></label> &nbsp; ';
    }

    public static function url(string $tab): string
    {
        return add_query_arg(['page'=>self::PAGE,'tab'=>$tab],admin_url('admin.php'));
    }

    public static function dashboard(): void
    {
        if (!current_user_can('seo_maxxing_reports')) {
            return;
        }
        echo '<section class="csgs-directory"><h2>Últimas medições de desempenho</h2><div>';
        foreach (PageSpeed::DEVICES as $device=>$label) {
            $sample=ServiceStore::ready()?WorkStore::rows('SELECT * FROM %i WHERE device=%s ORDER BY measured_at DESC LIMIT 1',
                ServiceStore::table('speed'),$device)[0]??null:null;
            printf('<a href="%s"><span class="dashicons dashicons-performance" aria-hidden="true"></span><strong>%s · %s</strong><span>%s</span></a>',
                esc_url(self::url('speed')),esc_html($label),$sample?esc_html($sample['score'].'/100'):'Sem dados',
                esc_html($sample?$sample['requested'].' · '.$sample['measured_at'].' UTC':'Configurar medições do PageSpeed'));
        }
        echo '</div></section>';
    }

    public static function page(): void
    {
        Access::reports();
        $tab=sanitize_key($_GET['tab']??'reports');
        echo '<div class="wrap"><h1>Relatórios e desempenho</h1><nav class="nav-tab-wrapper">';
        foreach (self::TABS as $id=>$label) {
            printf('<a class="nav-tab%s" href="%s">%s</a>',$tab===$id?' nav-tab-active':'',esc_url(self::url($id)),esc_html($label));
        }
        echo '</nav>';
        if (self::$notice || self::$error) {
            printf('<div class="notice notice-%s inline"><p>%s</p></div>',self::$error?'error':'info',esc_html(self::$error?:self::$notice));
        }
        try {
            match ($tab) {
                'speed'=>self::speed(),'trends'=>self::trends(),'analyzer'=>self::analyzer(),default=>self::reports(),
            };
        } catch (\Throwable) {
            echo '<div class="notice notice-error"><p>Não foi possível ler as informações. Verifique as configurações e a disponibilidade local.</p></div>';
        }
        echo '</div>';
    }

    private static function reports(): void
    {
        $c=SeoReports::config();
        self::form('reports');
        echo '<h2>Entrega periódica por e-mail</h2>';
        self::check('Ativar envio pelo WordPress','enabled',$c['enabled']);
        self::field('Destinatários separados por vírgula','recipients',implode(', ',$c['recipients']));
        self::select('frequency','Frequência',SeoReports::RECURRENCE,$c['frequency']);
        self::select('days','Janela de comparação',[7=>'7 dias',15=>'15 dias',30=>'30 dias'],$c['days']);
        self::field('Primeira entrega','first',$c['first'],'date');
        self::field('Hora do envio no fuso do site · '.wp_timezone_string(),'hour',$c['hour'],'number','min="0" max="23"');
        echo '<p>Se uma execução for perdida, o próximo ciclo considera o período vencido mais recente. A aceitação pelo transporte não garante que a mensagem chegou à caixa de entrada.</p>';
        self::select('source','Fonte',['current'=>'Fontes atuais do site','legacy'=>'Histórico do Rank Math'],$c['source']);
        self::select('device','Dispositivo de pesquisa',[''=>'Todos','desktop'=>'Computador','mobile'=>'Celular','tablet'=>'Tablet'],$c['device']);
        self::field('País da pesquisa, código do Search Console','country',$c['country']);
        self::field('Filtrar páginas da pesquisa pelo trecho','page',$c['page']);
        self::field('Marca','brand',$c['brand']);
        self::field('Logotipo em HTTPS','logo',$c['logo'],'url');
        self::field('Assunto. Variáveis {site}, {inicio}, {fim}','subject',$c['subject']);
        self::field('Introdução','intro',$c['intro'],'textarea');
        self::field('Rodapé','footer',$c['footer'],'textarea');
        self::field('Texto do link do relatório','action_text',$c['action_text']);
        self::field('Destino do link','action_url',$c['action_url'],'url');
        self::select('layout','Apresentação',['standard'=>'Padrão','compact'=>'Compacta','summary'=>'Resumo sem listas de oportunidades'],$c['layout']);
        self::field('Largura em pixels','width',$c['width'],'number','min="480" max="960"');
        self::field('CSS do relatório','css',$c['css'],'textarea');
        echo '<p>Use .report, h1, h2, h3, p, th, td, table e .footer. Aceita cores hexadecimais, espaçamento em px e tipografia simples. Exemplo <code>h1 { color: #1d2327; font-size: 24px; } td { padding: 6px; }</code></p>';
        echo '<fieldset><legend>Seções</legend>';
        foreach (SeoReports::SECTIONS as $id=>$label) {
            printf('<label><input type="checkbox" name="sections[]" value="%s"%s> %s</label> &nbsp; ',
                esc_attr($id),checked(in_array($id,$c['sections'],true),true,false),esc_html($label));
        }
        echo '</fieldset>';
        submit_button('Salvar e visualizar');
        echo '</form>';
        $preview=SeoReports::preview();
        echo '<h2>Prévia até o último dia completo</h2><p>'.esc_html($preview['subject']).'</p>';
        echo wp_kses_post($preview['html']);
        echo '<h2>Histórico de entregas</h2><table class="widefat striped"><thead><tr><th>Período</th><th>Registro</th><th>Estado</th><th>Tentativas</th><th>Última tentativa em UTC</th></tr></thead><tbody>';
        $labels=['dispatching'=>'Em envio','sent'=>'Aceito pelo transporte','failed'=>'Falha','uncertain'=>'Incerto. Verifique o transporte antes de agir.'];
        foreach (SeoReports::history() as $r) {
            printf('<tr><td>%s</td><td>%s</td><td>%s</td><td>%d</td><td>%s</td></tr>',
                esc_html($r['period_start'].' — '.$r['period_end']),esc_html(substr($r['delivery_id'],0,10)),
                esc_html($labels[$r['status']]??$r['status']),$r['attempts'],esc_html($r['modified']));
        }
        echo '</tbody></table>';
    }

    private static function speed(): void
    {
        $c=PageSpeed::config();
        self::form('speed');
        echo '<h2>Medições do PageSpeed Insights</h2><p>Apenas os endereços públicos elegíveis são enviados ao Google. A chave opcional é lida no servidor por <code>SEO_MAXXING_PSI_KEY</code>.</p>';
        self::check('Ativar coletas','enabled',$c['enabled']);
        self::check('Incluir a página inicial','home',$c['home']);
        self::check('Incluir todos dos tipos selecionados','all',$c['all']);
        self::field('IDs de páginas ou posts separados por vírgula','ids',implode(', ',$c['ids']));
        foreach (['types'=>array_combine(Settings::types(),Settings::types()),'devices'=>PageSpeed::DEVICES] as $name=>$options) {
            echo '<p>';
            foreach ($options as $value=>$label) {
                printf('<label><input type="checkbox" name="%s[]" value="%s"%s> %s</label> &nbsp; ',esc_attr($name),esc_attr($value),
                    checked(in_array($value,$c[$name],true),true,false),esc_html($label));
            }
            echo '</p>';
        }
        self::field('Intervalo em dias','days',$c['days'],'number','min="1" max="90"');
        self::field('Máximo de requisições por dia UTC','daily',$c['daily'],'number','min="1" max="5000"');
        submit_button('Salvar coleta');
        echo '</form><h2>Atualizar um endereço</h2>';
        self::form('queue');
        echo '<label>ID do conteúdo, zero para a página inicial <input class="small-text" type="number" min="0" name="post_id" required></label> ';
        self::select('device','Dispositivo',PageSpeed::DEVICES,'mobile');
        echo '<button class="button">Solicitar atualização</button></form><h2>Agenda por dispositivo</h2>
            <table class="widefat striped"><thead><tr><th>URL</th><th>Dispositivo</th><th>Última tentativa UTC</th><th>Próxima UTC</th><th>Resultado</th></tr></thead><tbody>';
        foreach (WorkStore::listing('psi-job',500) as $job) {
            $d=$job['body'];
            printf('<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',esc_html($d['url']),
                esc_html(PageSpeed::DEVICES[$d['device']]),!empty($d['last'])?gmdate('Y-m-d H:i',$d['last']):'—',
                $job['due'] && $c['enabled']?gmdate('Y-m-d H:i',(int)$job['due']):'—',esc_html($d['message']??$job['status']));
        }
        echo '</tbody></table><h2>Medições anteriores</h2><table class="widefat striped"><thead><tr>
            <th>URL e destino final</th><th>Origem</th><th>Data UTC</th><th>Dispositivo</th><th>Nota</th><th>Métricas</th></tr></thead><tbody>';
        $history=PageSpeed::history(150);
        $prior=[];
        foreach (array_reverse($history) as $row) {
            $k=$row['url_hash'].$row['device'];
            $delta[$row['sample_id']]=isset($prior[$k])?(int)$row['score']-$prior[$k]:null;
            $prior[$k]=(int)$row['score'];
        }
        foreach ($history as $row) {
            $metrics=[];
            foreach (json_decode($row['metrics'],true)?:[] as $name=>$v) {
                $metrics[]=$name.' '.$v['value'].' '.$v['unit'];
            }
            $diff=$delta[$row['sample_id']];
            $stamp=$row['measured_at']?strtotime($row['measured_at'].' UTC'):0;
            printf('<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td>%d/100 %s</td><td>%s</td></tr>',
                esc_html($row['requested'].($row['final_url']!==$row['requested']?' → '.$row['final_url']:'')),
                esc_html($row['source'].' '.$row['engine']),esc_html(($stamp?$row['measured_at'].' · '.human_time_diff($stamp).' atrás':'Indisponível').
                    ($row['date_shared']?' · data compartilhada':'')),esc_html(PageSpeed::DEVICES[$row['device']]??'—'),$row['score'],
                $diff===null?'':esc_html(sprintf('(%+d)',$diff)),esc_html(implode(' · ',$metrics)));
        }
        echo '</tbody></table><h2>Importar medições antigas</h2>';
        self::form('speed-import');
        self::check('Aplicar importação após conferir a prévia','confirm',false);
        echo '<button class="button">Conferir medições do Rank Math</button></form>';
    }

    private static function analyzer(): void
    {
        $host=strtolower((string)wp_parse_url(home_url('/'),PHP_URL_HOST));
        $alias=str_starts_with($host,'www.')?substr($host,4):'www.'.$host;
        self::form('analyzer');
        echo '<h2>Domínio preferencial</h2>';
        self::check('Administro '.$host.' e '.$alias.' e autorizo a comparação da mesma página pública nos dois nomes.',
            'alias',(get_option(AnalyzerSignals::OPTION,[])['alias']??'')===$host);
        echo '<p>A auditoria usa até três recursos da própria página por categoria. A detecção de minificação é uma estimativa pela estrutura dos arquivos. A listagem de diretórios depende de evidência administrativa em <code>SEO_MAXXING_DIRECTORY_LISTING</code>.</p>';
        submit_button('Salvar auditoria');
        echo '</form><a class="button" href="'.esc_url(admin_url('admin.php?page=csgs-seo-analyzer')).'">Abrir SEO Analyzer</a>';
    }

    private static function trends(): void
    {
        $c=Trends::config();
        self::form('trends');
        echo '<h2>Tendências no editor</h2><p>Escolha uma fonte que você esteja autorizado a utilizar. Consultas ao provedor podem consumir sua cota. O link e o CSV do Elementor continuam disponíveis sem integração.</p>';
        self::select('provider','Fonte',['adapter'=>'Conector autorizado','serpapi'=>'SerpApi · Google Trends'],$c['provider']);
        echo '<p>O conector usa o filtro <code>seo_maxxing/trends_query</code>. Para a SerpApi defina <code>SEO_MAXXING_SERPAPI_KEY</code> somente no servidor.</p>';
        self::check('Ativar consultas pelo servidor','enabled',$c['enabled']);
        self::check('Comparar automaticamente ao abrir ou alterar o comparador de um conteúdo público','automatic',$c['automatic']);
        self::check('Atualizar diariamente as novas consultas salvas de conteúdos públicos','refresh',$c['refresh']);
        $fresh=(array)get_option('sx_trends_freshness',[]);
        printf('<p>%d comparações com resultado · %d com pendência. A cota diária é compartilhada com o editor.</p>',count(array_filter(array_column($fresh,'success'))),count(array_filter(array_column($fresh,'error'))));
        self::field('Manter resultados em cache por horas','hours',$c['hours'],'number','min="1" max="168"');
        self::field('Máximo de consultas por dia UTC','daily',$c['daily'],'number','min="1" max="5000"');
        submit_button('Salvar tendências');
        echo '</form>';
    }
}
