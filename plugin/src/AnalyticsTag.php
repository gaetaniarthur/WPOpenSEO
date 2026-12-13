<?php

declare(strict_types=1);

namespace Csgs\Seo;

final class AnalyticsTag
{
    public const OPTION = 'csgs_ga4_tag';

    public static function options(): array
    {
        return get_option(self::OPTION,[]) + ['enabled'=>false,'id'=>'','logged'=>true,'roles'=>[],'paths'=>[]];
    }

    public static function configure(array $input): void
    {
        $id = strtoupper(trim((string) ($input['measurement'] ?? '')));
        $enabled = isset($input['enabled']);
        if (($enabled || $id!=='') && !preg_match('/^G-[A-Z0-9]{4,20}$/D',$id)) {
            throw new \RuntimeException('Confira o ID de medição.');
        }
        $roles = array_values(array_intersect(array_keys(wp_roles()->roles),array_filter((array) ($input['roles'] ?? []),'is_string')));
        $paths = array_values(array_unique(array_filter(array_map('trim',preg_split('/\R/',(string) ($input['paths'] ?? ''))),'strlen')));
        foreach ($paths as $path) {
            if (!str_starts_with($path,'/') || preg_match('~[\x00-\x20?#<>]~',$path) || strlen($path)>512 || count($paths)>100) {
                throw new \RuntimeException('Confira os caminhos.');
            }
        }
        $logged = isset($input['logged']);
        update_option(self::OPTION,compact('enabled','id','logged','roles','paths'),false);
    }

    private static function excluded(array $options): bool
    {
        if (is_user_logged_in() && ($options['logged'] || array_intersect(wp_get_current_user()->roles,$options['roles']))) {
            return true;
        }
        $path = rawurldecode((string) wp_parse_url($_SERVER['REQUEST_URI'] ?? '/',PHP_URL_PATH));
        foreach ($options['paths'] as $prefix) {
            if (str_starts_with($path,$prefix)) {
                return true;
            }
        }
        return false;
    }

    public static function optOut(): void
    {
        $options = self::options();
        if ($options['enabled'] && preg_match('/^G-[A-Z0-9]{4,20}$/D',$options['id']) && self::excluded($options)
            && !is_singular('web-story') && !(function_exists('is_amp_endpoint') && is_amp_endpoint())
            && !(function_exists('amp_is_request') && amp_is_request())) {
            wp_print_inline_script_tag('window[' . wp_json_encode('ga-disable-' . $options['id']) . '] = true;');
        }
    }

    public static function render(): void
    {
        $options = self::options();
        if (!$options['enabled'] || !preg_match('/^G-[A-Z0-9]{4,20}$/D',$options['id'])
            || is_admin() || is_preview() || is_feed() || is_customize_preview() || is_404()
            || is_singular('web-story') || (function_exists('is_amp_endpoint') && is_amp_endpoint())
            || (function_exists('amp_is_request') && amp_is_request())
            || self::excluded($options)) {
            return;
        }
        $scripts = wp_scripts();
        foreach (array_merge($scripts->queue,$scripts->done) as $handle) {
            if (preg_match('~googletagmanager\.com/(gtag/js|gtm\.js)|google-analytics\.com/analytics\.js~i',
                (string) ($scripts->registered[$handle]->src ?? ''))) {
                return;
            }
        }
        if (!apply_filters('csgs_seo_ga4_allow',true,$options['id'])) {
            return;
        }
        $asset = 'assets/analytics-consent.js';
        $url = plugins_url($asset,dirname(__DIR__).'/seo-maxxing.php');
        wp_print_script_tag(['id'=>'csgs-ga4-consent','data-measurement'=>$options['id'],
            'src'=>add_query_arg('ver',filemtime(dirname(__DIR__).'/'.$asset),$url)]);
    }
}
