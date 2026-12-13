<?php

declare(strict_types=1);

namespace Csgs\Seo;

/** WordPress admin for map configuration, document-level reviews and private downloads. */
final class LinkCenter
{
    private const PAGE='csgs-seo-maps';
    private const LABELS=['planning'=>'Preparando prévia','writing'=>'Aplicando','undoing'=>'Desfazendo','preview'=>'Prévia',
        'completed'=>'Concluído','paused'=>'Pausado','cancelled'=>'Cancelado','undone'=>'Desfeito','partial'=>'Parcial',
        'skipped'=>'Ignorado','ready'=>'Pronto','applied'=>'Aplicado','conflict'=>'Conflito','undo-conflict'=>'Conflito na reversão',
        'restored'=>'Restaurado','pending'=>'Pendente','failed'=>'Falha','queued'=>'Na fila','formatting'=>'Gerando arquivo'];
    private const REASONS=['incompatible'=>'Estrutura incompatível','excluded'=>'Excluído ou sem permissão',
        'destination'=>'Próprio destino ou endereço alterado','linked'=>'Já contém o link','unmatched'=>'Sem trecho compatível',
        'oversized'=>'Documento excede o limite de 5 MB para cópia','unselected'=>'Fora da seleção','unavailable'=>'Indisponível'];
    private const MODES=['manual'=>'Aplicação manual','dynamic'=>'Na exibição, sem gravar','save'=>'Gravar após salvar no editor'];
    private string $result='';
    private string $error='';
    private string $run='';
    private array $imports=[];

    public function __construct(private MapJobs $jobs,private LinkExports $exports)
    {
    }

    public function register(): void
    {
        add_action('admin_menu',function ():void {
            $hook=add_submenu_page('csgs-seo','Mapas de palavras-chave','Mapas de links','seo_maxxing_links',self::PAGE,[$this,'page']);
            add_action('load-'.$hook,[$this,'handle']);
        },20);
    }

    public function handle(): void
    {
        if (($_SERVER['REQUEST_METHOD']??'')!=='POST') {
            return;
        }
        check_admin_referer(self::PAGE);
        KeywordMaps::admin();
        $input=wp_unslash($_POST);
        $id=sanitize_text_field($input['id']??'');
        $op=$input['sx_action']??'';
        try {
            switch ($op) {
                case 'save':
                    KeywordMaps::save($input['rule']??[],$id,(int)($input['version']??0));
                    $this->result='Mapa salvo. As prévias antigas continuam no histórico.';
                    break;
                case 'preferences':
                    $preferences=[];
                    foreach (Settings::types() as $type) {
                        $preferences[$type]=['enabled'=>isset($input['types'][$type]['enabled']),'focus'=>isset($input['types'][$type]['focus'])];
                    }
                    update_option(LinkEditor::OPTION,$preferences,false);
                    $this->result='Preferências salvas.';
                    break;
                case 'bulk':
                    $n=KeywordMaps::bulk($input['selection']??[],$input['operation']??'');
                    $this->result='Mapas processados — '.$n;
                    break;
                case 'imports':
                case 'import':
                    $this->imports=KeywordMaps::imports($op==='import');
                    break;
                case 'preview':
                    $ids=trim($input['ids']??'');
                    if ($ids!=='' && (!preg_match('/^[\d,\s]+$/D',$ids) || !array_filter(wp_parse_id_list($ids)))) {
                        throw new \RuntimeException('Informe os IDs das origens separados por vírgulas.');
                    }
                    $this->run=$this->jobs->start($id,$ids===''?[]:wp_parse_id_list($ids));
                    $this->result='Prévia enfileirada.';
                    break;
                case 'step':
                case 'apply':
                case 'cancel':
                case 'resume':
                case 'undo':
                    $this->run=$id;
                    if ($op==='step') {
                        $this->jobs->step($id);
                    } else {
                        MapJobs::command($id,$op,($input['scope']??'all')==='selected'?($input['ids']??[]):null);
                    }
                    $this->result='Estado da execução atualizado.';
                    break;
                case 'export':
                    $this->exports->start($input['kind'],$input['format'],$input['columns']??[],$input['filters']??[]);
                    $this->result='Exportação solicitada. O arquivo ficará disponível por 24 horas.';
                    break;
                case 'file-step':
                    $this->exports->step($id);
                    $this->result='Processamento do arquivo atualizado.';
                    break;
                case 'file-cancel':
                    LinkExports::cancel($id);
                    $this->result='Arquivo e partes removidos.';
                    break;
            }
        } catch (\Throwable $e) {
            $this->error=$e instanceof \RuntimeException?$e->getMessage():'Confira o formato e o estado dos dados enviados.';
        }
    }

    private function form(string $action,string $id=''): void
    {
        echo '<form method="post">';
        wp_nonce_field(self::PAGE);
        printf('<input name="sx_action" type="hidden" value="%s"><input name="id" type="hidden" value="%s">',esc_attr($action),esc_attr($id));
    }

    private function button(string $action,string $id,string $text): void
    {
        $this->form($action,$id);
        echo '<button class="button">'.esc_html($text).'</button></form>';
    }

    private function link(array $params,string $label): void
    {
        printf('<a href="%s">%s</a> ',esc_url(add_query_arg(['page'=>self::PAGE]+$params,admin_url('admin.php'))),esc_html($label));
    }

    private function formMap(array $map): void
    {
        $this->form('save',$map['id']??'');
        echo '<h2>'.($map?'Editar mapa':'Criar mapa').'</h2>';
        printf('<input type="hidden" name="version" value="%d">',(int)($map['version']??0));
        echo '<table class="form-table"><tbody>';
        foreach (['name'=>'Nome da regra','keyword'=>'Expressão principal','url'=>'URL de destino','description'=>'Descrição',
            'variations'=>'Variações manuais, uma por linha','categories'=>'Categorias separadas por vírgula',
            'limit'=>'Máximo por origem','priority'=>'Prioridade','excluded'=>'Excluir IDs de conteúdos','term_ids'=>'Excluir IDs de termos',
            'types'=>'Excluir tipos de conteúdo','classes'=>'Ignorar classes CSS'] as $key=>$title) {
            $value=$map[$key]??($key==='limit'?1:($key==='priority'?0:''));
            if (is_array($value)) {
                $value=implode($key==='variations'?"\n":', ',$value);
            }
            printf('<tr><th><label for="sx-map-%s">%s</label></th><td>',$key,esc_html($title));
            if ($key==='variations' || $key==='description') {
                printf('<textarea class="large-text" name="rule[%1$s]" id="sx-map-%1$s" rows="4">%2$s</textarea>',$key,esc_textarea((string)$value));
            } else {
                printf('<input type="%s" id="sx-map-%s" name="rule[%s]" class="regular-text" value="%s" %s>',
                    in_array($key,['priority','limit'],true)?'number':'text',$key,$key,esc_attr((string)$value),
                    in_array($key,['keyword','url'],true)?'required':'');
            }
            echo '</td></tr>';
        }
        echo '</tbody></table><p><label>Modo <select name="rule[mode]">';
        foreach (self::MODES as $key=>$label) {
            printf('<option value="%s"%s>%s</option>',$key,selected($map['mode']??'manual',$key,false),esc_html($label));
        }
        echo '</select></label></p>';
        foreach (['enabled'=>'Ativo','case_sensitive'=>'Diferenciar maiúsculas','partial'=>'Aceitar parte da palavra',
            'headings'=>'Incluir títulos','repeat'=>'Repetir até o limite','approve_overlap'=>'Confirmar termos em comum com outros mapas'] as $key=>$title) {
            printf('<label><input type="checkbox" name="rule[%s]" value="1"%s> %s</label> &nbsp; ',$key,checked(!empty($map[$key]),true,false),esc_html($title));
        }
        echo '<p class="description">Na exibição e no salvamento, prioridades maiores têm precedência. Conteúdos que já apontam para o destino são ignorados. A gravação automática exige um administrador editando a origem.</p>';
        submit_button('Salvar mapa');
        echo '</form>';
    }

    private function catalog(array $all): void
    {
        echo '<h2>Mapas de palavras-chave</h2>';
        $this->link(['edit'=>'new'],'Criar mapa');
        $this->link([],'Todos');
        $this->link(['archived'=>1],'Arquivados');
        $this->form('bulk');
        echo '<p><select name="operation"><option value="enable">Ativar</option><option value="disable">Desativar</option>
        <option value="duplicate">Duplicar</option><option value="archive">Arquivar</option><option value="restore">Desarquivar pausado</option></select>
        <button class="button">Aplicar aos selecionados</button></p>
        <table class="widefat striped"><thead><tr><th>Mapa e versão</th><th>Expressão e destino</th><th>Modo</th><th>Estado</th><th>Ações</th></tr></thead><tbody>';
        foreach ($all as $id=>$map) {
            if (!empty($_GET['archived'])!==$map['archived']) {
                continue;
            }
            printf('<tr><td><label><input type="checkbox" name="selection[%s]" value="%d"> %s · v%d</label><br>%s</td>
                <td>%s · %d variações<br>%s</td><td>%s</td><td>%s</td><td>',esc_attr($id),$map['version'],esc_html($map['name']),
                $map['version'],esc_html(implode(', ',$map['categories'])),esc_html($map['keyword']),count($map['variations']),
                esc_html($map['url']),esc_html(self::MODES[$map['mode']]),$map['archived']?'Arquivado':($map['enabled']?'Ativo':'Pausado'));
            if (!$map['archived']) {
                $this->link(['edit'=>$id],'Editar');
                $this->link(['map'=>$id],'Executar');
            }
            $this->link(['map'=>$id],'Histórico');
            echo '</td></tr>';
        }
        echo '</tbody></table></form><h2>Importar regras existentes</h2>';
        $this->button('imports','','Conferir regras locais e do Rank Math');
        if ($this->imports) {
            echo '<ul>';
            foreach ($this->imports as $item) {
                echo '<li>'.esc_html($item['name'].' · '.$item['url'].' · '.$item['state']).
                    ($item['overlap']?' · Termos em comum com '.esc_html(implode(', ',$item['overlap'])):'').'</li>';
            }
            echo '</ul>';
            $this->button('import','','Importar os mapas válidos e manter pausados');
        }
        echo '<h2>Sugestões no editor</h2>';
        $this->form('preferences');
        foreach (Settings::types() as $name) {
            $pref=LinkEditor::defaults($name);
            printf('<p><strong>%1$s</strong> <label><input type="checkbox" name="types[%2$s][enabled]" value="1" %3$s> Sugerir pilares</label>
            <label><input type="checkbox" name="types[%2$s][focus]" value="1" %4$s> Preferir primeira palavra-chave ao título</label></p>',
            esc_html(get_post_type_object($name)->labels->name),esc_attr($name),checked($pref['enabled'],true,false),checked($pref['focus'],true,false));
        }
        echo '<button class="button">Salvar preferências</button></form>';
    }

    private function history(array $map): void
    {
        echo '<h2>'.esc_html($map['name']).'</h2>';
        if (!$map['archived']) {
            $this->form('preview',$map['id']);
            echo '<p><label>IDs de origem <input name="ids" class="regular-text" placeholder="Em branco para todos os posts e páginas"></label>
                <button class="button button-primary">Preparar prévia</button></p></form>';
        }
        echo '<h3>Histórico por mapa</h3>';
        $rows=WorkStore::listing('map-run',1000,$map['id']);
        usort($rows,static fn($a,$b)=>$b['created']<=>$a['created']);
        foreach ($rows as $row) {
            $this->link(['map'=>$map['id'],'run'=>$row['token']],gmdate('Y-m-d H:i:s',(int)$row['created']).' UTC · v'.$row['body']['map']['version'].
                ' · '.self::LABELS[$row['status']].' · '.$row['body']['changed'].' aplicados');
            echo '<br>';
        }
    }

    private function review(string $id): void
    {
        $run=MapJobs::owned($id);
        $d=$run['body'];
        $status=$run['status'];
        printf('<h2>%s · %s</h2><p>Último avanço em %s UTC. Origens %d · Revisadas %d · Elegíveis %d · Aplicadas %d · Ignoradas %d · Falhas %d · Conflitos %d · Restauradas %d · Conflitos ao desfazer %d.</p>',
            esc_html($d['map']['name']),esc_html(self::LABELS[$status]),gmdate('Y-m-d H:i:s',(int)$run['modified']),$d['total'],$d['previewed'],
            $d['available'],$d['changed'],$d['ignored'],$d['failures'],$d['conflicts'],$d['restored'],$d['undo_conflicts']);
        $this->link(['map'=>$run['parent_id'],'run'=>$id],'Atualizar progresso');
        if (in_array($status,MapJobs::ACTIVE,true)) {
            $this->button('step',$id,'Processar próxima parte agora');
        }
        if (in_array($status,[...MapJobs::ACTIVE,'preview','paused'],true)) {
            $this->button('cancel',$id,'Cancelar execução');
        }
        if (in_array($status,['paused','cancelled'],true)) {
            $this->button('resume',$id,'Retomar');
        }
        if (in_array($status,['completed','cancelled','partial'],true) && $d['changed']>$d['restored']) {
            $this->button('undo',$id,'Desfazer alterações desta execução');
        }
        $page=max(1,(int)($_GET['part']??1));
        $items=WorkStore::listing('map-item',30,$id,null,($page-1)*30);
        $canApply=MapJobs::canApply($run);
        if ($canApply) {
            $this->form('apply',$id);
        } elseif ($status==='preview') {
            echo '<p>'.($d['available']?'Ative o mapa em modo manual ou ao salvar e gere uma nova prévia para gravar os links.':
                'Nenhuma origem elegível nesta prévia. Confira os motivos na tabela.').'</p>';
        }
        echo '<table class="widefat striped"><thead><tr><th>Origem</th><th>Estado</th><th>Antes e depois</th></tr></thead><tbody>';
        foreach ($items as $item) {
            $body=$item['body'];
            $pid=$body['post'];
            echo '<tr><td>';
            if ($canApply && $item['status']==='ready') {
                printf('<input type="checkbox" name="ids[]" value="%d" aria-label="Selecionar %d"> ',$pid,$pid);
            }
            echo esc_html('#'.$pid.' '.get_the_title($pid)).'</td><td>'.esc_html(self::LABELS[$item['status']]??$item['status']);
            if (isset($body['reason'])) {
                echo ' · '.esc_html(self::REASONS[$body['reason']]??$body['reason']);
            }
            echo '</td><td>';
            if (current_user_can('edit_post',$pid)) {
                foreach (($body['examples']??[]) as [$old,$new]) {
                    echo '<del>'.esc_html($old).'</del><br><ins>'.esc_html($new).'</ins><br>';
                }
            }
            echo '</td></tr>';
        }
        echo '</tbody></table>';
        if ($canApply) {
            echo '<p><button class="button" name="scope" value="selected">Aplicar aos selecionados desta página</button>
            <button class="button" name="scope" value="all">Aplicar a todos os elegíveis</button></p></form>';
        }
        if ($page>1) {
            $this->link(['run'=>$id,'part'=>$page-1],'Anterior');
        }
        if (count($items)===30) {
            $this->link(['run'=>$id,'part'=>$page+1],'Próxima');
        }
    }

    private function files(): void
    {
        echo '<h2>Exportações em segundo plano</h2><p>As linhas são congeladas no início do processamento. Acesso privado durante 24 horas.</p>';
        foreach (LinkExports::COLUMNS as $kind=>$columns) {
            $this->form('export');
            echo '<fieldset><legend><strong>'.($kind==='links'?'Links':'Posts e páginas').'</strong></legend>';
            printf('<input type="hidden" name="kind" value="%s">',$kind);
            foreach ($columns as $col) {
                printf('<label><input type="checkbox" checked name="columns[]" value="%1$s">%1$s</label> ',$col);
            }
            echo '<p><label>Origem <input type="number" min="1" name="filters[source]"></label> ';
            if ($kind==='links') {
                echo '<label>Destino <input type="number" min="1" name="filters[target]"></label>
                    <select name="filters[kind]" aria-label="Tipo"><option value="">Todos os links</option><option value="internal">Internos</option><option value="external">Externos</option></select>
                    <select name="filters[status]" aria-label="Estado"><option value="">Todos os estados</option>';
                foreach (LinkAudit::STATUSES as $val=>$text) {
                    printf('<option value="%s">%s</option>',esc_attr($val),esc_html($text));
                }
                echo '</select>';
            } else {
                echo '<label><input type="checkbox" name="filters[orphans]"> Apenas órfãos</label>';
            }
            echo ' <select name="format" aria-label="Formato"><option value="csv">CSV</option><option value="json">JSON</option>
                <option value="xls">XLS (tabela HTML)</option></select> <button class="button">Gerar arquivo</button></p></fieldset></form>';
        }
        foreach (WorkStore::listing('link-export',50) as $item) {
            if ((int)$item['actor']!==get_current_user_id() || $item['body']['expires']<=time()) {
                continue;
            }
            $id=$item['token'];
            $d=$item['body'];
            printf('<p>%s · %s · %s · %d/%d linhas · %s UTC</p>',esc_html($d['kind']),esc_html(strtoupper($d['format'])),
                esc_html(self::LABELS[$item['status']]),$d['done'],$d['total'],gmdate('Y-m-d H:i',(int)$item['modified']));
            if ($item['status']==='ready') {
                printf('<form method="post" action="%s"><input type="hidden" name="action" value="sx_links_download"><input type="hidden" name="id" value="%s">',
                    esc_url(admin_url('admin-post.php')),esc_attr($id));
                wp_nonce_field('sx_download_'.$id);
                echo '<button class="button">Baixar arquivo</button></form>';
            } else {
                $this->button('file-step',$id,'Processar próxima parte');
            }
            $this->button('file-cancel',$id,'Cancelar e apagar arquivo');
        }
    }

    public function page(): void
    {
        KeywordMaps::admin();
        echo '<div class="wrap"><h1>Mapas e exportações de links</h1>';
        $this->link([],'Mapas e sugestões');
        $this->link(['files'=>1],'Exportações');
        if ($this->result || $this->error) {
            printf('<div class="notice notice-%s inline"><p>%s</p></div>',$this->error?'error':'info',esc_html($this->error?:$this->result));
        }
        if (defined('DISABLE_WP_CRON') && DISABLE_WP_CRON) {
            echo '<p>O cron interno está desativado. É possível processar cada parte manualmente.</p>';
        }
        $maps=KeywordMaps::all();
        $edit=sanitize_text_field(wp_unslash($_GET['edit']??''));
        $map=sanitize_text_field(wp_unslash($_GET['map']??''));
        $run=$this->run?:sanitize_text_field(wp_unslash($_GET['run']??''));
        try {
            if (!empty($_GET['files'])) {
                $this->files();
            } elseif ($edit) {
                $this->formMap($maps[$edit]??[]);
            } else {
                if ($run) {
                    $this->review($run);
                }
                if (isset($maps[$map])) {
                    $this->history($maps[$map]);
                } elseif (!$run) {
                    $this->catalog($maps);
                }
            }
        } catch (\Throwable $e) {
            echo '<p>'.esc_html($e instanceof \RuntimeException?$e->getMessage():'Falha na leitura do histórico.').'</p>';
        }
        echo '</div>';
    }
}
