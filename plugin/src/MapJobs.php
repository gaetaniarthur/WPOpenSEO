<?php

declare(strict_types=1);

namespace Csgs\Seo;

use RuntimeException;

/** A document, its encrypted before/after images and progress are committed together. */
final class MapJobs
{
    public const EVENT='csgs_seo_map_worker';
    public const ACTIVE=['planning','writing','undoing'];
    private LinkReplacement $writer;
    private static bool $busy=false;
    private static array $queued=[];

    public function __construct(private readonly LinkAudit $audit)
    {
        $this->writer=new LinkReplacement($audit);
    }

    public function register(): void
    {
        add_action(self::EVENT,[$this,'worker']);
        add_action('wp_after_insert_post',function (int $id,\WP_Post $p):void {
            if (!is_admin() || !isset($_POST['action']) || $_POST['action']!=='editpost' ||
                empty($_POST['_wpnonce']) || !wp_verify_nonce(sanitize_text_field(wp_unslash($_POST['_wpnonce'])),'update-post_'.$id)) {
                return;
            }
            $this->automatic($id);
        },90,2);
        foreach (Settings::TYPES as $type) {
            add_action('rest_after_insert_'.$type,function (\WP_Post $post,\WP_REST_Request $request):void {
                if (in_array($request->get_method(),['POST','PUT','PATCH'],true) && $request->has_param('content')
                    && !str_contains($request->get_route(),'/autosaves')) {
                    $this->automatic($post->ID);
                }
            },90,2);
        }
        add_action('elementor/editor/after_save',function (int $id):void {
            if (wp_doing_ajax() && isset($_POST['action']) && $_POST['action']==='elementor_ajax') {
                $this->automatic($id);
            }
        },90);
    }

    public function automatic(int $id): void
    {
        if (self::$busy || isset(self::$queued[$id]) || (defined('DOING_AUTOSAVE') && DOING_AUTOSAVE)
            || (defined('WP_IMPORTING') && WP_IMPORTING) || (defined('WP_CLI') && WP_CLI)
            || wp_doing_cron() || wp_is_post_revision($id) || wp_is_post_autosave($id)
            || !current_user_can('seo_maxxing_links') || !current_user_can('edit_post',$id) || !AutoLinks::publicPost($id)
            || ChangeJournal::active() || AutoLinks::disabled($id) || isset($_REQUEST['bulk_edit'])) {
            return;
        }
        self::$queued[$id]=true;
        foreach (KeywordMaps::dynamic('save') as $map) {
            try {
                $this->start($map['id'],[$id],true);
            } catch (\Throwable) {
                // A failure starting ancillary work must not interfere with the author's save.
                do_action('seo_maxxing/map_not_queued',$map['id'],$id);
            }
        }
    }

    public function start(string $mapId,array $ids=[],bool $auto=false): string
    {
        global $wpdb;
        KeywordMaps::admin();
        $map=KeywordMaps::all()[$mapId]??null;
        if (!$map || $map['archived'] || ($auto && (!$map['enabled'] || $map['mode']!=='save'))) {
            throw new RuntimeException('Mapa indisponível.');
        }
        WorkStore::install();
        MapCatalog::install();
        WorkStore::transactional([$wpdb->posts,$wpdb->postmeta,$wpdb->term_relationships,$wpdb->options,...MapCatalog::tables()]);
        $ids=array_values(array_unique(array_filter(array_map('absint',$ids))));
        $where="post_type IN ('post','page') AND post_status='publish' AND post_password=''";
        if ($ids) {
            $where.=' AND ID IN ('.implode(',',$ids).')';
        }
        $targets=WorkStore::rows("SELECT ID FROM %i WHERE $where ORDER BY ID",$wpdb->posts);
        $id=wp_generate_uuid4();
        $body=['map'=>$map,'total'=>count($targets),'previewed'=>0,'changed'=>0,'ignored'=>0,'conflicts'=>0,'failures'=>0,
            'available'=>0,'links'=>0,'restored'=>0,'undo_conflicts'=>0,'auto'=>$auto,'rules'=>KeywordMaps::options($map),
            'max_seconds'=>0,'max_memory'=>0,'max_queries'=>0];
        WorkStore::query('START TRANSACTION');
        try {
            foreach ($targets as $row) {
                $pid=(int)$row['ID'];
                WorkStore::put('map-item',self::item($id,$pid),['post'=>$pid,'attempts'=>0],'pending',$id);
            }
            WorkStore::put('map-run',$id,$body,$targets?'planning':'preview',$mapId,time());
            WorkStore::query('COMMIT');
        } catch (\Throwable $e) {
            WorkStore::query('ROLLBACK');
            throw $e;
        }
        if ($targets) {
            self::schedule($id);
        }
        return $id;
    }

    public static function item(string $id,int $pid): string
    {
        return $id.'.'.sprintf('%020d',$pid);
    }

    public static function owned(string $id): array
    {
        KeywordMaps::admin();
        $row=WorkStore::get('map-run',$id);
        if (!$row || (int)$row['actor']!==get_current_user_id()) {
            throw new RuntimeException('Execução não encontrada para este operador.');
        }
        return $row;
    }

    private static function schedule(string $id): void
    {
        if (!wp_next_scheduled(self::EVENT,[$id])) {
            wp_schedule_single_event(time()+3,self::EVENT,[$id]);
        }
    }

    public static function canApply(array $run): bool
    {
        $map=KeywordMaps::all()[$run['parent_id']]??null;
        return $run['status']==='preview' && $map && $map['enabled'] && !$map['archived'] && $map['mode']!=='dynamic'
            && $map===$run['body']['map'] && KeywordMaps::options($map)===$run['body']['rules']
            && $run['body']['available']>0;
    }

    public static function command(string $id,string $action,?array $ids=null): void
    {
        WorkStore::lock('run:'.$id,static function () use ($id,$action,$ids):void {
            $run=self::owned($id);
            $data=$run['body'];
            $status=$run['status'];
            if ($action==='apply' && $status==='preview') {
                if (!self::canApply($run)) {
                    throw new RuntimeException('Ative o mapa em modo de gravação e gere uma prévia atual antes de aplicar.');
                }
                if ($ids!==null) {
                    $selected=[];
                    foreach (array_unique(array_map('absint',$ids)) as $pid) {
                        $item=WorkStore::get('map-item',self::item($id,$pid));
                        if (!$item || $item['status']!=='ready') {
                            throw new RuntimeException('A seleção contém uma origem fora da prévia.');
                        }
                        $selected[$pid]=true;
                    }
                    if (!$selected) {
                        throw new RuntimeException('Selecione ao menos uma origem.');
                    }
                    $data['selected']=$selected;
                }
                $status='writing';
            } elseif ($action==='undo' && in_array($status,['completed','cancelled','partial'],true) && $data['changed']>$data['restored']) {
                $status='undoing';
                $data['undo_conflicts']=0;
                WorkStore::query("UPDATE %i SET status='applied',revision=revision+1 WHERE kind='map-item' AND parent_id=%s AND status='undo-conflict'",
                    WorkStore::table(),$id);
            } elseif ($action==='cancel' && in_array($status,[...self::ACTIVE,'paused','preview'],true)) {
                $data['resume']=$status==='paused'?($data['resume']??'planning'):$status;
                $status='cancelled';
            } elseif ($action==='resume' && in_array($status,['paused','cancelled'],true) && isset($data['resume'])) {
                $status=$data['resume'];
            } elseif ($action!=='step' || !in_array($status,self::ACTIVE,true)) {
                throw new RuntimeException('Essa ação não está disponível no estado atual.');
            }
            WorkStore::save($run,$data,$status,time());
            if (in_array($status,self::ACTIVE,true)) {
                self::schedule($id);
            } else {
                wp_clear_scheduled_hook(self::EVENT,[$id]);
            }
        });
    }

    public function worker(string $id): void
    {
        $prior=get_current_user_id();
        try {
            $run=WorkStore::get('map-run',$id);
            if (!$run || !in_array($run['status'],self::ACTIVE,true)) {
                return;
            }
            wp_set_current_user((int)$run['actor']);
            if (!current_user_can('seo_maxxing_links')) {
                WorkStore::save($run,$run['body']+['resume'=>$run['status']],'paused');
                return;
            }
            $this->step($id);
        } catch (\Throwable) {
            self::schedule($id);
        } finally {
            wp_set_current_user($prior);
        }
    }

    public function step(string $id,int $limit=24): array
    {
        return WorkStore::lock('run:'.$id,function () use ($id,$limit):array {
            global $wpdb;
            $run=self::owned($id);
            $mode=$run['status'];
            if (!in_array($mode,self::ACTIVE,true)) {
                return $run;
            }
            self::$busy=true;
            $time=microtime(true);
            $queries=$wpdb->num_queries;
            $changed=[];
            try {
                $part=match($mode) {'planning'=>'pending','writing'=>'ready','undoing'=>'applied'};
                $order=$mode==='undoing'?'DESC':'ASC';
                $keys=WorkStore::rows("SELECT token FROM %i WHERE kind='map-item' AND parent_id=%s AND status=%s
                    ORDER BY token $order LIMIT %d",WorkStore::table(),$id,$part,max(1,min(100,$limit)));
                $bytes=0;
                foreach ($keys as $key) {
                    $item=WorkStore::get('map-item',$key['token']);
                    $pid=$item['body']['post'];
                    $bytes+=strlen(WorkStore::json($item['body']));
                    try {
                        $refresh=$this->process($run,$item);
                    } catch (\Throwable $error) {
                        $latest=WorkStore::get('map-item',$key['token']);
                        if (!$latest || $latest['revision']!==$item['revision']) {
                            throw $error;
                        }
                        $this->failure($run,$item);
                        $refresh=false;
                    }
                    if ($refresh===null) {
                        WorkStore::save($run,array_replace($run['body'],['resume'=>$mode,'reason'=>'map-changed']),'paused');
                        return self::owned($id);
                    }
                    if ($refresh) {
                        $changed[]=$pid;
                    }
                    $run=self::owned($id);
                    if ($bytes>5*MB_IN_BYTES || microtime(true)-$time>5) {
                        break;
                    }
                }
                $data=$run['body'];
                $data['max_seconds']=max($data['max_seconds'],round(microtime(true)-$time,4));
                $data['max_queries']=max($data['max_queries'],$wpdb->num_queries-$queries);
                $data['max_memory']=max($data['max_memory'],memory_get_peak_usage(true));
                $pending=WorkStore::rows("SELECT 1 FROM %i WHERE kind='map-item' AND parent_id=%s AND status=%s LIMIT 1",
                    WorkStore::table(),$id,$part);
                $next=$pending?$mode:match($mode) {
                    'planning'=>$data['auto']?'writing':'preview','writing'=>'completed',
                    'undoing'=>$data['undo_conflicts']?'partial':'undone',
                };
                WorkStore::save($run,$data,$next,time());
                if (in_array($next,self::ACTIVE,true)) {
                    self::schedule($id);
                } else {
                    wp_clear_scheduled_hook(self::EVENT,[$id]);
                    if ($next!=='preview') {
                        self::summary($id,$data,$next);
                    }
                }
                return self::owned($id);
            } finally {
                self::$busy=false;
                if ($changed) {
                    $this->refresh($changed);
                }
            }
        });
    }

    private static function summary(string $id,array $data,string $state): void
    {
        WorkStore::lock('map-history',static function () use ($id,$data,$state):void {
            $history=get_option(KeywordMaps::HISTORY,[]);
            $history[$id]=['map'=>$data['map']['id'],'version'=>$data['map']['version'],'at'=>time(),'status'=>$state]
                +array_intersect_key($data,array_flip(['changed','conflicts','ignored','failures','restored','links']));
            update_option(KeywordMaps::HISTORY,$history,false);
        },2);
    }

    private function process(array $run,array $item): ?bool
    {
        $record=$item['body'];
        $pid=$record['post'];
        $data=$run['body'];
        $mode=$run['status'];
        $undo=$mode==='undoing';
        $refresh=false;
        if ($mode==='planning') {
            $doc=new MapDocument($pid,$data['map']);
            $record+=$doc->plan($this->writer->snapshot($pid));
        }
        WorkStore::query('START TRANSACTION');
        try {
            // The request may have a stale catalog or stale WP object cache. Read the actual rule
            // and shared exclusions under the same lock and transaction as the document write.
            if (!$undo) {
                $id=$run['parent_id'];
                $live=MapCatalog::snapshot(true,false,$id)[0][$id]??null;
                $global=LocalState::read(['option',AutoLinks::OPTION],true)[0]??[];
                if ($live!==$data['map'] || KeywordMaps::options($live,$global)!==$data['rules']) {
                    WorkStore::query('ROLLBACK');
                    MapCatalog::clear();
                    return null;
                }
            }
            if ($mode==='planning') {
                ++$data['previewed'];
                $status=isset($record['reason'])?'skipped':'ready';
                ++$data[$status==='ready'?'available':'ignored'];
            } elseif (!$undo && isset($data['selected']) && !isset($data['selected'][$pid])) {
                $status='skipped';
                $record['reason']='unselected';
                ++$data['ignored'];
            } else {
                $before=$record[$undo?'after':'before'];
                $after=$record[$undo?'before':'after'];
                $current=$this->writer->snapshot($pid,true);
                if ($current!==$before || !current_user_can('seo_maxxing_links') || !current_user_can('edit_post',$pid)
                    || (!$undo && $record['rules']!==MapDocument::signature($pid,$data['map'],true))) {
                    $status=$undo?'undo-conflict':'conflict';
                    ++$data[$undo?'undo_conflicts':'conflicts'];
                } else {
                    if (!$this->writer->write($pid,$before,$after) || $this->writer->snapshot($pid,true)!==$after) {
                        throw new RuntimeException('Falha na gravação do documento.');
                    }
                    $status=$undo?'restored':'applied';
                    $refresh=true;
                    ++$data[$undo?'restored':'changed'];
                    if (!$undo) {
                        $data['links']+=$record['count'];
                    }
                    $record[$status]=time();
                }
            }
            $record['attempts']=0;
            WorkStore::save($item,$record,$status);
            WorkStore::save($run,$data,$mode,time());
            WorkStore::query('COMMIT');
        } catch (\Throwable $e) {
            WorkStore::query('ROLLBACK');
            throw $e;
        }
        return $refresh;
    }

    private function failure(array $run,array $item): void
    {
        $data=$run['body'];
        $entry=$item['body'];
        $status=$item['status'];
        if (++$entry['attempts']>=3) {
            $undo=$run['status']==='undoing';
            $status=$undo?'undo-conflict':'failed';
            ++$data[$undo?'undo_conflicts':'failures'];
            if ($run['status']==='planning') {
                ++$data['previewed'];
            }
        }
        WorkStore::query('START TRANSACTION');
        try {
            WorkStore::save($item,$entry,$status);
            WorkStore::save($run,$data,$run['status'],time());
            WorkStore::query('COMMIT');
        } catch (\Throwable $error) {
            WorkStore::query('ROLLBACK');
            throw $error;
        }
    }

    private function refresh(array $ids): void
    {
        $urls=[];
        foreach ($ids as $id) {
            clean_post_cache($id);
            wp_cache_delete($id,'post_meta');
            delete_post_meta($id,'_elementor_element_cache');
            delete_post_meta($id,'_elementor_css');
            do_action('csgs_seo_link_content_changed',$id);
            $urls[]=get_permalink($id);
        }
        do_action('csgs_seo/sitemap/after_batch');
        if (is_callable([\Csgs\Seo\CacheEvents::class,'renovar_urls'])) {
            \Csgs\Seo\CacheEvents::renovar_urls($urls);
        }
        do_action('seo_maxxing/map_flushed',$ids);
    }
}
