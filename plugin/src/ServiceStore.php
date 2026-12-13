<?php

declare(strict_types=1);

namespace Csgs\Seo;

/** Explicitly enabled integrations. Expensive work only runs in cron or on an operator request. */
final class ServiceStore
{
    public const EVENT='csgs_seo_services_tick';
    private const READY='csgs_seo_service_tables_v1';

    public static function register(): void
    {
        add_filter('cron_schedules',static function (array $schedules):array {
            $schedules['sx_services']=['interval'=>300,'display'=>'SEO Maxxing · 5 minutos'];
            return $schedules;
        });
        add_action(self::EVENT,[self::class,'tick']);
        foreach ([PageSpeed::OPTION,SeoReports::OPTION,Trends::OPTION] as $name) {
            add_action('update_option_'.$name,[self::class,'schedule'],10,0);
            add_action('add_option_'.$name,[self::class,'schedule'],10,0);
        }
        add_action('admin_init',[self::class,'schedule']);
        add_action('wp_after_insert_post',[PageSpeed::class,'saved'],80,1);
        add_action('elementor/editor/after_save',[PageSpeed::class,'saved'],80,1);
        add_action('wp_ajax_sx_trends',[Trends::class,'ajax']);
        add_action('elementor/editor/after_enqueue_scripts',[Trends::class,'enqueue'],25);
        add_action('admin_enqueue_scripts',static function ($screen):void {
            if (in_array($screen,['post.php','post-new.php'],true)) {
                Trends::enqueue();
            }
        });
        add_action('add_meta_boxes',static function ($type,$post):void {
            if ($post instanceof \WP_Post && in_array($type,Settings::types(),true) && current_user_can('edit_post',$post->ID)) {
                add_meta_box('sx-trends','Google Trends',[Trends::class,'panel'],$type,'normal','default');
            }
        },11,2);
    }

    public static function schedule(): void
    {
        $enabled=Modules::enabled('reports') && (PageSpeed::config()['enabled'] || SeoReports::config()['enabled'] || Trends::scheduled());
        if ($enabled && !wp_next_scheduled(self::EVENT)) {
            wp_schedule_event(time()+60,'sx_services',self::EVENT);
        } elseif (!$enabled && wp_next_scheduled(self::EVENT)) {
            wp_clear_scheduled_hook(self::EVENT);
        }
    }

    public static function tick(): void
    {
        if (!Modules::enabled('reports')) return;
        foreach ([PageSpeed::class,SeoReports::class,Trends::class] as $service) {
            try {
                if ($service::config()['enabled']) {
                    $service::tick();
                }
            } catch (\Throwable) {
                do_action('seo_maxxing/service_delayed',$service);
            }
        }
    }

    public static function ready(): bool
    {
        return (bool)get_option(self::READY);
    }

    public static function table(string $name): string
    {
        global $wpdb;
        return $wpdb->prefix.($name==='speed'?'csgs_seo_speed':'csgs_seo_report_history');
    }

    public static function install(): void
    {
        global $wpdb;
        WorkStore::install();
        if (self::ready()) {
            return;
        }
        $charset=$wpdb->get_charset_collate();
        WorkStore::query("CREATE TABLE IF NOT EXISTS %i (
            sample_id char(64) CHARACTER SET ascii PRIMARY KEY,
            url_hash char(64) CHARACTER SET ascii NOT NULL, post_id bigint unsigned NOT NULL,
            requested text NOT NULL, final_url text NOT NULL, device varchar(8) NOT NULL,
            measured_at datetime NULL, score smallint unsigned NOT NULL, engine varchar(60) NOT NULL,
            source varchar(32) NOT NULL, metrics text NOT NULL, date_shared tinyint NOT NULL DEFAULT 0,
            KEY recent(url_hash,device,measured_at), KEY period(measured_at)
        ) ENGINE=InnoDB $charset",self::table('speed'));
        WorkStore::query("CREATE TABLE IF NOT EXISTS %i (
            delivery_id char(64) CHARACTER SET ascii PRIMARY KEY, period_start date NOT NULL, period_end date NOT NULL,
            schedule varchar(16) NOT NULL, created datetime NOT NULL, modified datetime NOT NULL,
            status varchar(16) NOT NULL, attempts int NOT NULL DEFAULT 0, document_hash char(64) NOT NULL,
            KEY period(period_end,status)
        ) ENGINE=InnoDB $charset",self::table('reports'));
        update_option(self::READY,'1',false);
    }
}
