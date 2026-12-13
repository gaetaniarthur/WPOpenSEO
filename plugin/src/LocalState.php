<?php

declare(strict_types=1);

namespace Csgs\Seo;

use RuntimeException;

/**
 * Registry of portable data. No table names or SQL fields come from a package.
 * A snapshot is [] for a missing value and [value] for an existing one.
 */
final class LocalState
{
    public const OPTIONS = [
        'site'=>[Modules::OPTION,Commerce::OPTION,Settings::OPTION,Settings::TITLES,PublicationPolicy::OPTION,Sitemap::OPTION,HtmlSitemap::OPTION,
            BlockSettings::OPTION,Schema::OPTION,LocalLocations::OPTION,VideoCatalog::OPTION],
        'links'=>[AutoLinks::OPTION,'csgs_seo_link_editor','csgs_seo_keyword_maps'],
        'redirects'=>[Redirects::OPTION,'csgs_seo_redirect_groups',Redirects::AUTO_SLUG,Redirects::FALLBACK],
        'monitor404'=>[Monitor404::OPTION,'csgs_seo_rank_math_404_import'],
        'history'=>[IndexNow::LOG,IndexNow::ARCHIVE,AnalyzerHistory::OPTION,ExternalLinkBatch::HISTORY,'csgs_seo_map_history','csgs_seo_transfer_history'],
        'metrics'=>['csgs_rank_focus','csgs_ga4_tag','csgs_ga4_config','csgs_gsc_property','csgs_gsc_auto','csgs_gsc_auto_inspect'],
        'services'=>['csgs_seo_reports','csgs_seo_pagespeed','csgs_seo_trends','csgs_seo_trends_saved',IndexNow::OPTION],
    ];
    public const METAS = [
        'post'=>[Settings::META,InlineSeo::LOCK,'_csgs_seo_imported_link_counts',PageSchema::META,Schema::META,LegacySchema::META,AutoLinks::DISABLED,ImageSources::POLICY,
            VideoCatalog::META,VideoCatalog::INFO,'_csgs_seo_calculated_score','_csgs_seo_link_preferences'],
        'term'=>[Settings::META,TermGraph::KEY],
        'user'=>[Settings::META],
    ];
    public const ROWS = [
        'errors'=>['csgs_seo_404',['path_hash'],'monitor404'],
        'hits'=>['csgs_seo_redirect_hits',['rule_id'],'redirects'],
        'archive'=>['csgs_seo_check_archive',['legacy_id'],'history'],
        'checks'=>['csgs_seo_external_link_checks',['url_hash'],'history'],
        'gsc'=>['csgs_gsc_metrics',['scope','fingerprint'],'metrics'],
        'inspection'=>['csgs_gsc_inspections',['scope','fingerprint'],'metrics'],
        'ga4'=>['csgs_ga4_reports',['dataset','dimension','fingerprint'],'metrics'],
        'terms'=>['csgs_rank_terms',['digest'],'metrics'],
        'speed'=>['csgs_seo_speed',['sample_id'],'services'],
        'reports'=>['csgs_seo_report_history',['delivery_id'],'services'],
    ];

    public static function checkRef(array $r): void
    {
        if (!array_is_list($r) || !is_string($r[0] ?? null)) {
            throw new RuntimeException('Referência de dados inválida.');
        }
        if ($r[0]==='option' && count($r)===2 && is_string($r[1])
            && (in_array($r[1],array_merge(...array_values(self::OPTIONS)),true) ||
                preg_match('/^csgs_(?:ga4_state|gsc_status)_[a-zA-Z0-9_-]{1,96}$/D',$r[1]))) {
            return;
        }
        if (isset(self::METAS[$r[0]]) && count($r)===3 && is_int($r[1]) && $r[1]>0
            && in_array($r[2],self::METAS[$r[0]],true)) {
            return;
        }
        if ($r[0]==='row' && count($r)===3 && is_string($r[1]) && isset(self::ROWS[$r[1]]) && is_array($r[2])
            && array_keys($r[2])===self::ROWS[$r[1]][1] && !array_filter($r[2],static fn($v)=>!is_string($v) || $v==='' || strlen($v)>191)) {
            return;
        }
        if ($r[0]==='model' && count($r)===2 && is_int($r[1]) && $r[1]>0) {
            return;
        }
        throw new RuntimeException('Objeto fora do catálogo de restauração.');
    }

    public static function ref(string $name, array $row): array
    {
        $keys = [];
        foreach (self::ROWS[$name][1] as $key) {
            $keys[$key]=(string)$row[$key];
        }
        return ['row',$name,$keys];
    }

    public static function table(array $r): string
    {
        self::checkRef($r);
        global $wpdb;
        return match ($r[0]) {
            'option'=>$wpdb->options, 'model'=>$wpdb->posts,
            'row'=>$wpdb->prefix.self::ROWS[$r[1]][0],
            default=>_get_meta_table($r[0]),
        };
    }

    private static function decode(string $value): mixed
    {
        if (!is_serialized($value)) {
            return $value;
        }
        $decoded = @unserialize($value,['allowed_classes'=>false,'max_depth'=>75]);
        if (($decoded===false && $value!=='b:0;') || is_object($decoded)) {
            throw new RuntimeException('Formato incompatível na origem local.');
        }
        if (is_array($decoded)) {
            array_walk_recursive($decoded,static function ($v):void {
                if (is_object($v)) {
                    throw new RuntimeException('Objetos executáveis não são aceitos.');
                }
            });
        }
        return $decoded;
    }

    private static function where(array $r): array
    {
        return match($r[0]) {
            'option'=>['option_name'=>$r[1]], 'model'=>['ID'=>$r[1],'post_type'=>Schema::MODEL],
            'row'=>$r[2],
            default=>[$r[0].'_id'=>$r[1],'meta_key'=>$r[2]],
        };
    }

    public static function read(array $r, bool $lock=false): array
    {
        $table=self::table($r);
        if ($r===['option',KeywordMaps::OPTION] && MapCatalog::ready()) {
            return MapCatalog::snapshot($lock);
        }
        $where=self::where($r);
        $filter=implode(' AND ',array_map(static fn($key)=>"$key=%s",array_keys($where)));
        $cols=match ($r[0]) {
            'option'=>'option_value','model'=>'post_title, post_status, post_name, menu_order',
            'row'=>'*', default=>'meta_value',
        };
        $rows=WorkStore::rows("SELECT $cols FROM %i WHERE $filter LIMIT 2".($lock?' FOR UPDATE':''),$table,...array_values($where));
        if (count($rows)>1) {
            throw new RuntimeException('Metadado duplicado. Revise a origem antes de continuar.');
        }
        if (!$rows) {
            return [];
        }
        return match($r[0]) {
            'option'=>[self::decode($rows[0]['option_value'])],
            'model','row'=>[$rows[0]],
            default=>[self::decode($rows[0]['meta_value'])],
        };
    }

    /** Only for an already locked row, with a trusted, validated value. */
    public static function write(array $r, array $before, array $after): void
    {
        global $wpdb;
        $table=self::table($r);
        if ($r===['option',KeywordMaps::OPTION]) {
            if (!MapCatalog::ready()) {
                throw new RuntimeException('Catálogo de mapas não preparado.');
            }
            MapCatalog::write($before[0]??[],$after[0]??[]);
            if (self::read($r,true)!==$after) {
                throw new RuntimeException('Falha ao conferir o catálogo de mapas.');
            }
            return;
        }
        $where=self::where($r);
        if (!$after) {
            $ok=$wpdb->delete($table,$where);
        } else {
            $data=match($r[0]) {
                'option'=>['option_value'=>maybe_serialize($after[0])],
                'model','row'=>$after[0],
                default=>['meta_value'=>maybe_serialize($after[0])],
            };
            if ($r[0]==='row' && self::ref($r[1],$data)!==$r) {
                throw new RuntimeException('Chave de registro divergente.');
            }
            if (!$before && $r[0]==='model') {
                $time=current_time('mysql');
                $gmt=current_time('mysql',true);
                $data+=['post_date'=>$time,'post_date_gmt'=>$gmt,'post_modified'=>$time,'post_modified_gmt'=>$gmt,
                    'post_author'=>get_current_user_id(),'post_content'=>'','post_excerpt'=>'','post_content_filtered'=>'',
                    'to_ping'=>'','pinged'=>'','comment_status'=>'closed','ping_status'=>'closed'];
            }
            if (!$before && $r[0]==='option') {
                $data['autoload']='no';
            }
            $ok=$before ? $wpdb->update($table,$data,$where) : $wpdb->insert($table,$where+$data);
        }
        if ($ok===false || self::read($r,true)!==$after) {
            throw new RuntimeException('Falha ao conferir a gravação. O lote foi interrompido.');
        }
    }

    public static function purge(array $refs): void
    {
        $options=false;
        $posts=false;
        foreach ($refs as $r) {
            if ($r[0]==='option') {
                $options=true;
                if ($r[1]===KeywordMaps::OPTION) {
                    MapCatalog::clear();
                }
                wp_cache_delete($r[1],'options');
            } elseif (isset(self::METAS[$r[0]])) {
                wp_cache_delete($r[1],$r[0].'_meta');
            } elseif ($r[0]==='model') {
                $posts=true;
                wp_cache_delete($r[1],'posts');
                wp_cache_delete($r[1],'post_meta');
            }
        }
        if ($options) {
            wp_cache_delete('alloptions','options');
            wp_cache_delete('notoptions','options');
        }
        if ($posts) {
            wp_cache_set_posts_last_changed();
        }
    }

    public static function refresh(array $refs): void
    {
        $schema=$links=$redirects=$services=false;
        foreach ($refs as $r) {
            if ($r[0]==='post') {
                do_action('csgs_seo_link_content_changed',$r[1]);
                $schema=true;
            } elseif ($r[0]==='model' || $r[0]==='term' || $r[0]==='user') {
                $schema=true;
            } elseif ($r[0]==='option') {
                if ($r[1]===Modules::OPTION) { Modules::reset(); Modules::reconcile(); }
                $schema=$schema || in_array($r[1],self::OPTIONS['site'],true);
                $links=$links || in_array($r[1],self::OPTIONS['links'],true);
                $redirects=$redirects || in_array($r[1],self::OPTIONS['redirects'],true);
                $services=$services || in_array($r[1],[SeoReports::OPTION,PageSpeed::OPTION],true);
            }
        }
        if ($schema || $links) {
            do_action('csgs_seo/sitemap/after_batch');
            do_action('csgs_seo_schema_models_changed');
        }
        if ($services) {
            ServiceStore::schedule();
        }
        if ($redirects) {
            do_action('csgs_seo_redirects_changed');
        }
    }
}
