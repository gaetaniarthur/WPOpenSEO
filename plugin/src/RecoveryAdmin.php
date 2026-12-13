<?php

declare(strict_types=1);

namespace Csgs\Seo;

use RuntimeException;

final class RecoveryAdmin
{
    private const PAGE='csgs-seo-recovery';
    private static array $preview=[];
    private static string $result='';
    private static string $error='';

    public static function register(): void
    {
        add_action(Restore::EVENT,[Restore::class,'worker']);
        add_action('admin_menu',static function ():void {
            if (is_multisite() && !is_super_admin()) {
                return;
            }
            $hook=add_submenu_page('csgs-seo','Transferência e recuperação','Recuperação','manage_options',self::PAGE,[self::class,'page']);
            add_action('load-'.$hook,[self::class,'handle']);
        },20);
        if (defined('WP_CLI') && WP_CLI) {
            \WP_CLI::add_command('csgs-seo recovery',[self::class,'cli'],[
                'shortdesc'=>'Exporta, prepara e reverte lotes de SEO. Use --user com um administrador.',
                'synopsis'=>'<action> [--file=<path>] [--id=<id>] [--groups=<names>] [--mapping=<json>] [--objects=<types>] [--fields=<names>] [--ids=<list>] [--exact] [--apply] [--background]',
            ]);
        }
    }

    public static function cli(array $args,array $flags): void
    {
        try {
            Restore::authorize();
            $action=$args[0];
            $id=$flags['id']??'';
            $key=(string)getenv('SEO_MAXXING_TRANSFER_KEY');
            $groups=isset($flags['groups'])?explode(',',$flags['groups']):array_keys(TransferPackage::GROUPS);
            $csv=in_array($action,['csv-export','csv-preview'],true);
            if ($csv || in_array($action,['export','preview'],true)) {
                $file=$flags['file']??'';
                $dir=realpath(dirname($file));
                if (!$file || !$dir || is_link($file) || str_contains($file,'://') || !str_ends_with($file,$csv?'.csv':'.ndjson')
                    || str_starts_with(trailingslashit(wp_normalize_path($dir)),trailingslashit(wp_normalize_path(realpath(ABSPATH))))) {
                    throw new RuntimeException('Informe um arquivo .ndjson ou .csv compatível com a ação, fora da raiz do WordPress.');
                }
                if ($action==='export' || $action==='csv-export') {
                    $f=fopen('php://temp','w+b');
                    $info=$csv?['groups'=>['objects'=>EditorialCsv::export($f,
                        explode(',',$flags['objects']??'post'),explode(',',$flags['fields']??'title,description'),
                        $flags['ids']??'')]]:(new TransferPackage())->export($f,$key,$groups);
                    $mask=umask(0077);
                    try {
                        $dst=@fopen($file,'xb');
                    } finally {
                        umask($mask);
                    }
                    if (!$dst || stream_copy_to_stream($f,$dst)!==fstat($f)['size']) {
                        throw new RuntimeException('Escolha um caminho novo com espaço disponível.');
                    }
                    fclose($dst);
                    $data=$info['groups'];
                } else {
                    $data=$csv?Restore::editorial(fopen($file,'rb')):(new Restore())->preview(fopen($file,'rb'),$key,$groups,isset($flags['exact']),
                        json_decode($flags['mapping']??'{}',true,32,JSON_THROW_ON_ERROR));
                    unset($data['map'],$data['destinations'],$data['samples']);
                }
            } else {
                $data=match ($action) {
                    'apply'=>isset($flags['apply'])?Restore::apply($id,isset($flags['background'])):Restore::owned($id)['body'],
                    'reverse'=>isset($flags['apply'])?['reverted'=>Restore::reverse($id)]:Restore::owned($id)['body'],
                    'undo'=>ChangeJournal::rollback($id,isset($flags['apply'])),
                    'list'=>array_map(static fn($row)=>[$row['token'],$row['status'],$row['body']['kind'],$row['body']['count']],
                        WorkStore::listing('batch',100)),
                    default=>throw new RuntimeException('Use export, csv-export, preview, csv-preview, apply, reverse, list ou undo.'),
                };
                unset($data['map'],$data['destinations'],$data['samples']);
            }
            \WP_CLI::line(WorkStore::json($data));
        } catch (\Throwable $e) {
            \WP_CLI::error(self::message($e));
        }
    }

    private static function message(\Throwable $e): string
    {
        return $e instanceof RuntimeException?$e->getMessage():'Não foi possível validar esses dados. Confira o arquivo e o formato.';
    }

    public static function handle(): void
    {
        if (($_SERVER['REQUEST_METHOD']??'')!=='POST') {
            return;
        }
        check_admin_referer(self::PAGE);
        try {
            Restore::authorize();
            $input=wp_unslash($_POST);
            $action=$input['sx_action']??'';
            $key=trim($input['key']??'');
            $id=$input['id']??'';
            $groups=$input['groups']??[];
            switch ($action) {
                case 'csv-export':
                    $stream=fopen('php://temp','w+b');
                    EditorialCsv::export($stream,$input['objects']??[],$input['columns']??[],$input['ids']??'');
                    nocache_headers();
                    header('Content-Type: text/csv; charset=utf-8');
                    header('Content-Disposition: attachment; filename="seo-editorial-'.gmdate('Ymd-His').'.csv"');
                    fpassthru($stream);
                    exit;
                case 'csv-preview':
                    $upload=$_FILES['sx_csv']??[];
                    if (($upload['error']??1)!==UPLOAD_ERR_OK || !is_uploaded_file($upload['tmp_name'])
                        || !str_ends_with(strtolower($upload['name']),'.csv')) {
                        throw new RuntimeException('Envie o CSV editorial dentro do limite do servidor.');
                    }
                    self::$preview=Restore::editorial(fopen($upload['tmp_name'],'rb'));
                    break;
                case 'export':
                    $stream=fopen('php://temp','w+b');
                    (new TransferPackage())->export($stream,$key,$groups);
                    nocache_headers();
                    header('Content-Type: application/x-ndjson; charset=utf-8');
                    header('Content-Disposition: attachment; filename="seo-maxxing-'.gmdate('Ymd-His').'.ndjson"');
                    fpassthru($stream);
                    exit;
                case 'preview':
                    $upload=$_FILES['sx_file']??[];
                    if (($upload['error']??1)!==UPLOAD_ERR_OK || !is_uploaded_file($upload['tmp_name'])
                        || !str_ends_with($upload['name'],'.ndjson')) {
                        throw new RuntimeException('Forneça o pacote .ndjson dentro do limite de envio deste servidor.');
                    }
                    $manual=[];
                    foreach (preg_split('/\R/',trim($input['mapping']??'')) as $line) {
                        if ($line==='') {
                            continue;
                        }
                        if (!preg_match('/^((?:user|post|term):[1-9]\d*)\s*=\s*(\d+)$/D',trim($line),$pair)) {
                            throw new RuntimeException('Associação inválida.');
                        }
                        $manual[$pair[1]]=(int)$pair[2];
                    }
                    self::$preview=(new Restore())->preview(fopen($upload['tmp_name'],'rb'),$key,$groups,isset($input['exact']),$manual);
                    break;
                case 'apply':
                    $plan=Restore::apply($id,isset($input['background']));
                    self::$result=$plan['parts']===$plan['next']?'Gravações concluídas. Consulte os totais da restauração.':'Agendado. Atualize esta página para acompanhar.';
                    break;
                case 'reverse':
                    self::$result='Alterações revertidas — '.Restore::reverse($id);
                    break;
                case 'check':
                    $check=ChangeJournal::rollback($id);
                    self::$result='Cópia conferida. Alterações reversíveis — '.$check['changes'];
                    self::$preview=['undo'=>$id,'signature'=>WorkStore::sign($check['_fingerprint'].$id.get_current_user_id())];
                    break;
                case 'undo':
                    $check=ChangeJournal::rollback($id);
                    if (!hash_equals(WorkStore::sign($check['_fingerprint'].$id.get_current_user_id()),$input['signature']??'')) {
                        throw new RuntimeException('O estado mudou. Verifique a cópia novamente.');
                    }
                    ChangeJournal::rollback($id,true);
                    self::$result='Lote revertido e nova cópia registrada.';
                    break;
                case 'forget':
                    ChangeJournal::forget($id);
                    self::$result='Cópia já revertida excluída.';
                    break;
            }
        } catch (\Throwable $e) {
            self::$error=self::message($e);
        }
    }

    private static function form(string $action,string $id=''): void
    {
        echo '<form method="post" enctype="multipart/form-data">';
        wp_nonce_field(self::PAGE);
        printf('<input type="hidden" name="sx_action" value="%s"><input type="hidden" name="id" value="%s">',esc_attr($action),esc_attr($id));
    }

    private static function groups(): void
    {
        echo '<fieldset><legend>Grupos e suas dependências</legend>';
        foreach (TransferPackage::GROUPS as $value=>$label) {
            printf('<label><input type="checkbox" name="groups[]" value="%s" checked> %s</label> &nbsp; ',esc_attr($value),esc_html($label));
        }
        echo '</fieldset>';
    }

    private static function button(string $action,string $id,string $label): void
    {
        self::form($action,$id);
        if ($action==='apply') {
            echo '<label><input type="checkbox" name="background" checked> Em segundo plano</label> ';
        }
        echo '<button class="button">'.esc_html($label).'</button></form>';
    }

    private static function state(string $state): string
    {
        return ['done'=>'Concluída','running'=>'Em andamento','paused'=>'Pausada','undoing'=>'Revertendo',
            'undone'=>'Revertida','applied'=>'Aplicada','preview'=>'Aguardando confirmação'][$state]??$state;
    }

    private static function progress(array $item, bool $linksReady): void
    {
        $d=$item['body'];
        $n=static fn(string $key):int=>array_sum(array_column($d['totals'],$key));
        $read=$n('new')+$n('identical')+$n('different')+$n('ignored');
        $written=$d['written']??($d['parts']===$d['next']?$d['changes']:0);
        $pending=in_array($item['status'],['running','paused'],true)?max(0,$d['changes']-$written):0;
        $label=self::state($item['status']);
        if ($n('ignored')) {
            $label.=' com exclusões';
        }
        printf('<h3>%s · %s</h3><p>%s UTC · <code>%s</code> · %d/%d partes</p>',
            esc_html($d['origin']),esc_html($label),gmdate('d/m/Y H:i:s',(int)$item['modified']),
            esc_html($item['token']),$d['next'],$d['parts']);
        printf('<p>Lidos %d · Gravados %d · Removidos %d · Pendentes %d · Preservados %d · Ignorados %d · Divergentes na prévia %d · Campos privados omitidos %d</p>',
            $read,$written,$d['removed']??0,$pending,$read-$d['changes']-$n('ignored'),$n('ignored'),$n('different'),array_sum($d['omitted']));
        if ($written && array_intersect(array_keys($d['totals']),['site','metadata','links','schema'])) {
            echo '<p>O XML e o KML são renovados na leitura. A pontuação é recalculada no editor.';
            if (array_intersect(array_keys($d['totals']),['metadata','links','schema'])) {
                echo $linksReady?' Índice de links atualizado.':' Reconstrução do índice de links pendente.';
            }
            echo '</p>';
        }
        if ($item['status']==='paused') {
            echo '<p>Confira permissões e referências. Se os objetos mudaram, desfaça o lote antes de gerar outra prévia.</p>';
        }
    }

    public static function page(): void
    {
        Restore::authorize();
        echo '<div class="wrap"><h1>Transferência e recuperação</h1>';
        if (self::$error || self::$result) {
            echo '<div class="notice notice-'.(self::$error?'error':'info').' inline"><p>'.esc_html(self::$error?:self::$result).'</p></div>';
        }
        if (isset(self::$preview['undo'])) {
            self::form('undo',self::$preview['undo']);
            echo '<input type="hidden" name="signature" value="'.esc_attr(self::$preview['signature']).'"><button class="button button-primary">Confirmar reversão do lote conferido</button></form>';
        }
        if (isset(self::$preview['missing'])) {
            echo '<h2>Associações necessárias</h2><p>Complete as associações e repita a prévia.</p><ul>';
            foreach (self::$preview['missing'] as $key=>$ref) {
                echo '<li><code>'.esc_html($key).'</code> '.esc_html($ref['type'].' · '.$ref['path']).'</li>';
            }
            echo '</ul>';
        } elseif (isset(self::$preview['totals'])) {
            $d=self::$preview;
            printf('<h2>Prévia de %s</h2><p>%s · %d alterações. Serviços transferidos ficam pausados.</p>',esc_html($d['origin']),
                $d['exact']?'Substituir os valores selecionados':'Preencher lacunas',$d['changes']);
            echo '<table class="widefat striped"><thead><tr><th>Grupo</th><th>Novos</th><th>Idênticos</th><th>Divergentes</th><th>Ignorados</th><th>A gravar</th></tr></thead><tbody>';
            foreach ($d['totals'] as $group=>$counts) {
                echo '<tr><th>'.esc_html(TransferPackage::GROUPS[$group]).'</th>';
                foreach ($counts as $n) {
                    echo '<td>'.(int)$n.'</td>';
                }
                echo '</tr>';
            }
            echo '</tbody></table><p>Campos privados omitidos — '.(int)array_sum($d['omitted']).'. XML, KML, índice de links e pontuações são derivados.</p>';
            if (!empty($d['csv'])) {
                printf('<h3>%d %s</h3><p>Amostra dos primeiros 50 objetos com mudanças.</p>',$d['fields'],$d['fields']===1?'campo alterado':'campos alterados');
                echo '<table class="widefat striped"><thead><tr><th>Objeto</th><th>Campo</th><th>Antes</th><th>Depois</th></tr></thead><tbody>';
                foreach ($d['samples'] as $obj=>$fields) {
                    foreach ($fields as $col=>[$before,$after]) {
                        printf('<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>',
                            esc_html($obj),esc_html(EditorialCsv::FIELDS[$col]),esc_html($before),esc_html($after));
                    }
                }
                echo '</tbody></table>';
            }
            if ($d['changes']) {
                self::form('apply',$d['id']);
                echo '<p><label><input type="checkbox" name="background" value="1"> Processar em segundo plano</label> '
                    .'<button class="button button-primary">Aplicar restauração</button></p></form>';
            }
        }
        echo '<h2>CSV editorial</h2><p>Edite os campos de SEO deste site. Mantenha o cabeçalho e as quatro primeiras colunas. Uma célula vazia preserva o valor. Digite <code>[remover]</code> para excluir um campo. Use 1 ou 0 para pilar e diretivas opcionais.</p>';
        self::form('csv-export');
        echo '<fieldset><legend>Objetos</legend>';
        foreach (EditorialCsv::OBJECTS as $key=>$label) {
            printf('<label><input type="checkbox" name="objects[]" value="%s" %s> %s</label> &nbsp; ',
                esc_attr($key),checked($key,'post',false),esc_html($label));
        }
        echo '</fieldset><p><label>IDs opcionais de um único tipo <input name="ids" type="text" placeholder="12, 15, 43"></label></p><fieldset><legend>Campos</legend>';
        foreach (EditorialCsv::FIELDS as $key=>$label) {
            printf('<label style="display:inline-block;margin:5px 12px 5px 0"><input type="checkbox" name="columns[]" value="%s" %s> %s</label> ',
                esc_attr($key),checked(in_array($key,['title','description','focus_keyword'],true),true,false),esc_html($label));
        }
        echo '</fieldset><p><button class="button">Baixar CSV editorial</button></p></form>';
        self::form('csv-preview');
        echo '<p><label>CSV em UTF-8, até 20.000 registros e 16 MiB <input type="file" name="sx_csv" accept=".csv" required></label>'
            .' <button class="button">Conferir alterações</button></p></form>';
        echo '<h2>Exportar SEO</h2><p>Guarde a chave separada do arquivo. A assinatura detecta alterações. O conteúdo do arquivo é legível e pode incluir métricas privadas.</p>';
        self::form('export');
        self::groups();
        printf('<p><label>Chave de transferência <input class="large-text code" type="text" readonly name="key" value="%s"></label></p>',esc_attr(bin2hex(random_bytes(32))));
        echo '<label><input type="checkbox" required> Guardei a chave em local seguro</label> <button class="button">Baixar pacote</button></form>';
        echo '<h2>Restaurar em outro site ou neste</h2><p>O conteúdo e os arquivos de mídia devem existir no destino. Confirme a origem antes de importar. Credenciais e envios pendentes ficam de fora.</p>';
        self::form('preview');
        self::groups();
        echo '<p><input type="file" name="sx_file" accept=".ndjson" required> <label>Chave <input name="key" type="password" autocomplete="off" required></label></p>
            <label>Associações manuais, uma por linha. Exemplo <code>user:4=9</code>. Use zero para ignorar o registro dependente.
            <br><textarea name="mapping" rows="3" class="regular-text code"></textarea></label>
            <p><label><input type="checkbox" name="exact"> Substituir valores divergentes nos registros escolhidos. Por padrão, preencher somente lacunas.</label></p>
            <button class="button button-primary">Gerar prévia</button></form>';
        echo '<h2>Restaurações</h2><p>Os totais registram as gravações originais, inclusive quando revertidas. Se o agendador estiver inativo, desmarque a opção de segundo plano e use Retomar.</p>';
        $linksReady=(new LinkAudit(new LinkExtractor()))->extracted();
        $number=max(1,(int)($_GET['sx_restore']??1));
        $restores=WorkStore::listing('restore',10,null,null,($number-1)*10,get_current_user_id());
        foreach ($restores as $item) {
            if ((int)$item['actor']!==get_current_user_id() || $item['status']==='preview') {
                continue;
            }
            $d=$item['body'];
            self::progress($item,$linksReady);
            if (in_array($item['status'],['running','paused'],true)) {
                self::button('apply',$item['token'],'Retomar');
            }
            if ($d['changes'] && $item['status']!=='undone') {
                self::button('reverse',$item['token'],'Desfazer restauração inteira');
            }
        }
        if ($number>1) {
            echo '<a href="'.esc_url(add_query_arg('sx_restore',$number-1)).'">Restaurações anteriores</a> ';
        }
        if (count($restores)===10) {
            echo '<a href="'.esc_url(add_query_arg('sx_restore',$number+1)).'">Outras restaurações</a>';
        }
        echo '<h2>Cópias privadas</h2><p>Protegidas com as chaves deste WordPress. Conserve essas chaves no backup seguro do servidor. Exclua apenas lotes já revertidos.</p>
            <table class="widefat striped"><thead><tr><th>UTC</th><th>Lote</th><th>Usuário</th><th>Operações</th><th>Tamanho</th><th>Estado</th><th>Ação</th></tr></thead><tbody>';
        $page=max(1,(int)($_GET['sx_page']??1));
        $items=WorkStore::listing('batch',25,null,null,($page-1)*25);
        foreach ($items as $row) {
            $b=$row['body'];
            printf('<tr><td>%s</td><td>%s<br><code>%s</code></td><td>%d</td><td>%d</td><td>%s</td><td>%s</td><td>',
                gmdate('Y-m-d H:i',(int)$row['created']),esc_html($b['kind']),esc_html($row['token']),$row['actor'],$b['count'],
                esc_html(size_format($b['bytes'])),esc_html(self::state($row['status'])));
            if ($row['status']==='undone') {
                self::button('forget',$row['token'],'Excluir cópia');
            } elseif ($b['kind']!=='restore') {
                self::button('check',$row['token'],'Verificar e revisar');
            }
            echo '</td></tr>';
        }
        echo '</tbody></table><p>';
        if ($page>1) {
            echo '<a href="'.esc_url(add_query_arg('sx_page',$page-1)).'">Anteriores</a> ';
        }
        if (count($items)===25) {
            echo '<a href="'.esc_url(add_query_arg('sx_page',$page+1)).'">Próximos</a>';
        }
        echo '</p></div>';
    }
}
