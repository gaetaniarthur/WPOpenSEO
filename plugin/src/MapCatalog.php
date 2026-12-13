<?php

declare(strict_types=1);

namespace Csgs\Seo;

use RuntimeException;

/**
 * Per-blog storage. The journal sees one logical catalog so old revisions, portable files and
 * three-way rollback stay compatible. Only changed maps and their ordered terms are written.
 */
final class MapCatalog
{
    private const READY='csgs_seo_map_catalog_v1';
    private static array $cache=[];

    public static function tables(): array
    {
        global $wpdb;
        return [$wpdb->prefix.'csgs_seo_keyword_maps',$wpdb->prefix.'csgs_seo_map_variations'];
    }

    public static function ready(): bool
    {
        return get_option(self::READY)==='1';
    }

    public static function install(): void
    {
        if (self::ready()) {
            return;
        }
        if (ChangeJournal::active()) {
            throw new RuntimeException('Prepare o catálogo antes de abrir uma transação.');
        }
        WorkStore::install();
        WorkStore::lock('journal',static function ():void {
            global $wpdb;
            wp_cache_delete(self::READY,'options');
            wp_cache_delete('notoptions','options');
            if (self::ready()) {
                return;
            }
            [$maps,$terms]=self::tables();
            WorkStore::query("CREATE TABLE IF NOT EXISTS %i (
                map_id char(36) NOT NULL,
                ordinal int unsigned NOT NULL, version bigint unsigned NOT NULL, origin varchar(191) NOT NULL,
                name varchar(255) NOT NULL, target_id bigint unsigned NOT NULL, url text NOT NULL,
                mode varchar(10) NOT NULL, enabled tinyint NOT NULL, archived tinyint NOT NULL,
                priority int NOT NULL, term_count smallint unsigned NOT NULL, settings longtext NOT NULL,
                PRIMARY KEY(map_id), KEY by_mode(enabled,archived,mode,priority), KEY target(target_id)
            ) ENGINE=InnoDB ".$wpdb->get_charset_collate(),$maps);
            WorkStore::query("CREATE TABLE IF NOT EXISTS %i (
                map_id char(36) NOT NULL,
                ordinal smallint unsigned NOT NULL, term varchar(255) NOT NULL,
                digest char(64) NOT NULL,
                PRIMARY KEY(map_id,ordinal), UNIQUE KEY occurrence(map_id,digest), KEY term_hash(digest)
            ) ENGINE=InnoDB ".$wpdb->get_charset_collate(),$terms);
            WorkStore::transactional([$wpdb->options,$maps,$terms]);
            WorkStore::query('START TRANSACTION');
            $ref=['option',KeywordMaps::OPTION];
            try {
                // Early installations kept the current catalog in a non-autoloaded option.
                $prior=LocalState::read($ref,true);
                if (self::snapshot(true)) {
                    throw new RuntimeException('Catálogo já preenchido sem confirmação de versão. Confira o banco.');
                }
                if ($prior) {
                    self::write([], $prior[0]);
                    if (self::snapshot(true)!==$prior) {
                        throw new RuntimeException('A migração de mapas não pôde ser conferida.');
                    }
                    WorkStore::query('DELETE FROM %i WHERE option_name=%s',$wpdb->options,KeywordMaps::OPTION);
                }
                WorkStore::query("INSERT INTO %i (option_name,option_value,autoload) VALUES (%s,'1','no')",$wpdb->options,self::READY);
                WorkStore::query('COMMIT');
            } catch (\Throwable $error) {
                WorkStore::query('ROLLBACK');
                throw $error;
            } finally {
                LocalState::purge([$ref,['option',self::READY]]);
            }
        },3);
    }

    public static function clear(): void
    {
        unset(self::$cache[self::tables()[0]]);
    }

    public static function listing(bool $active=false): array
    {
        if (!self::ready()) {
            $maps=get_option(KeywordMaps::OPTION,[]);
            return $active ? array_filter($maps,static fn($m)=>$m['enabled'] && !$m['archived']) : $maps;
        }
        return self::$cache[self::tables()[0]][(int)$active]??=self::snapshot(false,$active)[0]??[];
    }

    /** The target index avoids loading the whole catalog and its variations for each edited post. */
    public static function hasDynamicTarget(int $postId): bool
    {
        if ($postId<1) {
            return false;
        }
        if (!self::ready()) {
            foreach (self::listing(true) as $map) {
                if ($map['mode']==='dynamic' && (int)$map['target_id']===$postId) {
                    return true;
                }
            }
            return false;
        }
        global $wpdb;
        return (bool)$wpdb->get_var($wpdb->prepare(
            "SELECT 1 FROM %i WHERE target_id=%d AND mode='dynamic' AND enabled=1 AND archived=0 LIMIT 1",
            self::tables()[0], $postId
        ));
    }

    public static function snapshot(bool $lock=false,bool $active=false,?string $only=null): array
    {
        [$maps,$terms]=self::tables();
        $filter=$active?' WHERE m.enabled=1 AND m.archived=0':'';
        $params=[$maps,$terms];
        if ($only!==null) {
            $filter.=($active?' AND ':' WHERE ').'m.map_id=%s';
            $params[]=$only;
        }
        // A single read keeps terms and map versions together during concurrent editorial changes.
        $rows=WorkStore::rows('SELECT m.map_id,m.version,m.origin,m.name,m.target_id,m.url,m.mode,m.enabled,m.archived,
            m.priority,m.term_count,IF(t.ordinal=0,m.settings,NULL) AS settings,t.ordinal,t.term
            FROM %i m LEFT JOIN %i t ON m.map_id=t.map_id'.$filter.' ORDER BY m.ordinal,m.map_id,t.ordinal'.($lock?' FOR UPDATE':''),...$params);
        $result=[];
        $expected=0;
        foreach ($rows as $row) {
            $id=$row['map_id'];
            if ($row['ordinal']!==null && (int)$row['ordinal']===0) {
                $options=json_decode($row['settings'],true,50,JSON_THROW_ON_ERROR);
                $result[$id]=['name'=>$row['name'],'keyword'=>$row['term'],'url'=>$row['url'],'mode'=>$row['mode'],
                    'target_id'=>(int)$row['target_id'],'id'=>$id,'description'=>$options['description'],
                    'version'=>(int)$row['version'],'origin'=>$row['origin'],'priority'=>(int)$row['priority'],
                    'limit'=>$options['limit'],'categories'=>$options['categories'],'enabled'=>(bool)$row['enabled'],
                    'archived'=>(bool)$row['archived']]+$options+['variations'=>[]];
                $expected+=(int)$row['term_count'];
            } elseif (isset($result[$id]) && (int)$row['ordinal']===count($result[$id]['variations'])+1) {
                $result[$id]['variations'][]=$row['term'];
            } else {
                throw new RuntimeException('Expressão do mapa ausente ou fora de ordem.');
            }
        }
        if ($expected!==count($rows)) {
            throw new RuntimeException('Quantidade de expressões divergente no catálogo.');
        }
        return $result?[$result]:[];
    }

    /** Caller owns the journal lock, a transaction and the locked snapshot. */
    public static function write(array $before,array $after): void
    {
        [$maps,$terms]=self::tables();
        WorkStore::transactional([$maps,$terms]);
        foreach (array_diff_key($before,$after) as $id=>$_) {
            WorkStore::query('DELETE FROM %i WHERE map_id=%s',$terms,$id);
            WorkStore::query('DELETE FROM %i WHERE map_id=%s',$maps,$id);
        }
        $positions=array_flip(array_keys($before));
        $ordinal=-1;
        foreach ($after as $id=>$map) {
            ++$ordinal;
            if (($before[$id]??null)===$map) {
                if ($positions[$id]!==$ordinal) {
                    WorkStore::query('UPDATE %i SET ordinal=%d WHERE map_id=%s',$maps,$ordinal,$id);
                }
                continue;
            }
            $words=[$map['keyword'],...$map['variations']];
            $options=array_diff_key($map,array_flip(['id','name','keyword','url','mode','target_id','version','origin',
                'priority','enabled','archived','variations']));
            WorkStore::query('REPLACE INTO %i (map_id,ordinal,version,origin,name,target_id,url,mode,enabled,archived,
                priority,term_count,settings) VALUES (%s,%d,%d,%s,%s,%d,%s,%s,%d,%d,%d,%d,%s)',
                $maps,$id,$ordinal,$map['version'],$map['origin'],$map['name'],$map['target_id'],$map['url'],$map['mode'],
                (int)$map['enabled'],(int)$map['archived'],$map['priority'],count($words),WorkStore::json($options));
            WorkStore::query('DELETE FROM %i WHERE map_id=%s',$terms,$id);
            $args=[$terms];
            foreach ($words as $index=>$word) {
                array_push($args,$id,$index,$word,hash('sha256',$map['case_sensitive']?$word:mb_strtolower($word)));
            }
            WorkStore::query('INSERT INTO %i (map_id,ordinal,term,digest) VALUES '.
                implode(',',array_fill(0,count($words),'(%s,%d,%s,%s)')),...$args);
        }
    }
}
