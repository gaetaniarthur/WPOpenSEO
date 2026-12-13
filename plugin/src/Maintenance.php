<?php

declare(strict_types=1);

namespace Csgs\Seo;

require_once __DIR__.'/RobotsInspector.php';
require_once __DIR__.'/LocalVersions.php';

final class Maintenance
{
    private const PAGE='csgs-seo-tools';
    private const LOG='sx_local_events';

    public static function register(): void
    {
        add_action('admin_menu',static function() {
            add_submenu_page('csgs-seo','Diagnóstico de SEO','Diagnóstico','seo_maxxing_tools',self::PAGE,[self::class,'page']);
        });
        add_action('seo_maxxing/diagnostic',[self::class,'record'],10,2);
        LocalVersions::register();
    }

    public static function record(string $key,int $code): void
    {
        $events=(array)get_option(self::LOG,[]);
        $events[]=['at'=>time(),'kind'=>substr(sanitize_key($key),0,50),'code'=>$code];
        update_option(self::LOG,array_slice($events,-40),false);
    }

    public static function run(string $op): void
    {
        if (!current_user_can('seo_maxxing_tools')) throw new \RuntimeException('Acesso restrito.');
        switch ($op) {
            case 'sitemap':
                if (!current_user_can('seo_maxxing_sitemap')) throw new \RuntimeException('Acesso ao sitemap necessário.');
                do_action('csgs_seo/sitemap/after_batch');
                break;
            case 'links':
                if (!current_user_can('seo_maxxing_links')) throw new \RuntimeException('Acesso aos links necessário.');
                $audit=new LinkAudit(new LinkExtractor());
                if (!$audit->start()) throw new \RuntimeException('O índice não pôde ser iniciado.');
                break;
            case 'snapshot': LocalVersions::capture();break;
            case 'restore':
                if (!isset($_POST['confirm']) || !is_string($_POST['version']??null)) throw new \RuntimeException('Confirme a versão.');
                LocalVersions::restore(wp_unslash($_POST['version']));break;
            default:throw new \RuntimeException('Ferramenta indisponível.');
        }
        self::record($op,200);
    }

    public static function page(): void
    {
        if (!current_user_can('seo_maxxing_tools')) wp_die('Acesso restrito.','',['response'=>403]);
        $doc=RobotsInspector::document();
        $path='/';$agent='Googlebot';$result=null;
        echo '<div class="wrap"><h1>Diagnóstico e manutenção</h1>';
        if (($_SERVER['REQUEST_METHOD']??'GET')==='POST') {
            check_admin_referer('sx_tools');
            try {
                $op=sanitize_key($_POST['sx_action']??'');
                if ($op==='robots') {
                    $path=trim(wp_unslash((string)($_POST['path']??'')));
                    $agent=trim(wp_unslash((string)($_POST['agent']??'')));
                    $result=RobotsInspector::inspect($doc['text'],$agent,$path);
                } else {
                    self::run($op);
                    echo '<div class="notice notice-success"><p>Ação concluída.</p></div>';
                }
            } catch (\Throwable $e) {
                self::record('admin_action',400);
                echo '<div class="notice notice-error"><p>'.esc_html($e instanceof \RuntimeException || $e instanceof \InvalidArgumentException?$e->getMessage():'Revise a operação solicitada.').'</p></div>';
            }
        }
        $version=get_file_data(SEO_MAXXING_ENTRY,['v'=>'Version']);
        $diagnostic=['Plugin'=>$version['v'],'WordPress'=>get_bloginfo('version'),'PHP'=>PHP_VERSION,
            'Cache de objetos persistente'=>wp_using_ext_object_cache()?'Sim':'Não',
            'Visibilidade do site'=>get_option('blog_public')?'Público':'Indexação desencorajada',
            'Emissor SEO'=>Settings::rankMathActive()?'Rank Math':((new Settings())->get()['enabled']?'SEO Maxxing':'Desativado'),
            'Cron por visita'=>defined('DISABLE_WP_CRON') && DISABLE_WP_CRON?'Desativado':'Ativado'];
        foreach (['Search Console'=>SearchConsole::EVENT,'GA4'=>Analytics::EVENT,'IndexNow'=>IndexNow::EVENT,'Serviços'=>ServiceStore::EVENT] as $label=>$event) {
            $next=wp_next_scheduled($event);
            $diagnostic[$label]=$next?wp_date('d/m/Y H:i',$next).($next<time()-600?' · em atraso':''):'Sem agendamento';
        }
        echo '<table class="widefat striped"><tbody>';
        foreach ($diagnostic as $label=>$v) printf('<tr><th scope="row">%s</th><td>%s</td></tr>',esc_html($label),esc_html($v));
        echo '</tbody></table><h2>Eventos recentes</h2><p>Somente data, operação e código. Sem URLs, mensagens de terceiros ou chaves.</p>';
        foreach (array_reverse((array)get_option(self::LOG,[])) as $row)
            printf('<p>%s · %s · %d</p>',esc_html(wp_date('d/m/Y H:i',$row['at'])),esc_html($row['kind']),$row['code']);
        echo '<h2>Teste de robots.txt</h2><p>'.esc_html($doc['source']).'. Uma regra servida diretamente pelo servidor ou CDN pode ser diferente.</p>';
        printf('<textarea class="large-text code" aria-label="Regras disponíveis" readonly rows="6">%s</textarea>',esc_textarea($doc['text']));
        echo '<form method="post">';wp_nonce_field('sx_tools');
        printf('<p><label>Agente <input name="agent" value="%s"></label> <label>Caminho <input name="path" value="%s"></label> <button name="sx_action" value="robots" class="button">Testar caminho</button></p></form>',esc_attr($agent),esc_attr($path));
        if ($result) printf('<p><strong>%s</strong> · linha %d · %s</p>',$result['allowed']?'Permitido':'Bloqueado',$result['line'],esc_html($result['rule']));
        echo '<h2>Manutenção</h2><form method="post">';wp_nonce_field('sx_tools');
        if (current_user_can('seo_maxxing_sitemap')) echo '<button class="button" value="sitemap" name="sx_action">Invalidar cache dos sitemaps</button> ';
        if (current_user_can('seo_maxxing_links')) echo '<button class="button" value="links" name="sx_action">Refazer índice de links</button>';
        echo '</form>';
        if (LocalVersions::allowed()) {
            echo '<h2>Versão instalada</h2><p>Uma cópia temporária dos arquivos deste plugin pode ser mantida neste servidor. O sistema pode expirar a cópia. A troca de versão não restaura o banco. Use também Recuperação para os dados.</p><form method="post">';
            wp_nonce_field('sx_tools');
            echo '<button class="button" value="snapshot" name="sx_action">Substituir cópia pela versão atual</button></form>';
            if ($v=LocalVersions::current()) {
                echo '<form method="post">';wp_nonce_field('sx_tools');
                printf('<input type="hidden" name="version" value="%s"><p><label><input type="checkbox" name="confirm" required> Confirmo substituir os arquivos pela cópia %s de %s</label> <button class="button" value="restore" name="sx_action">Restaurar arquivos</button></p></form>',esc_attr($v['version']),esc_html($v['version']),esc_html(wp_date('d/m/Y H:i',$v['time'])));
            }
        }
        echo '</div>';
    }
}
