<?php

declare(strict_types=1);

namespace Csgs\Seo;

/** A private snapshot of this installation only. No upload, remote package or arbitrary path. */
final class LocalVersions
{
    private const OPTION='sx_previous_plugin_package';
    private static bool $restoring=false;

    public static function register(): void
    {
        add_filter('upgrader_pre_install',static function($result,$extra) {
            if (!self::$restoring && ($extra['plugin']??'')===plugin_basename(SEO_MAXXING_ENTRY) && self::allowed() && !is_wp_error($result)) {
                try { self::capture(); }
                catch (\Throwable) { do_action('seo_maxxing/diagnostic','version_snapshot',0); }
            }
            return $result;
        },10,2);
    }

    public static function allowed(): bool
    {
        return !is_multisite() && current_user_can('manage_options') && current_user_can('update_plugins') &&
            current_user_can('install_plugins') && wp_is_file_mod_allowed('update_plugins') && class_exists(\ZipArchive::class);
    }

    private static function file(string $token): string
    {
        $temp=realpath(sys_get_temp_dir());
        $wp=realpath(ABSPATH);
        if (!preg_match('/^[a-f0-9]{40}$/D',$token) || !$temp || !$wp || str_starts_with(wp_normalize_path($temp).'/',wp_normalize_path($wp).'/'))
            throw new \RuntimeException('Não há armazenamento temporário protegido.');
        return $temp.'/sx-'.$token.'.zip';
    }

    public static function current(): array
    {
        if (!self::allowed()) return [];
        $info=get_option(self::OPTION,[]);
        if (!is_array($info) || empty($info['token']) || empty($info['signature']) || ($info['plugin']??'')!==plugin_basename(SEO_MAXXING_ENTRY)) return [];
        try {
            $path=self::file($info['token']);
            if (!is_file($path) || is_link($path) || !is_readable($path)) return [];
            $expected=wp_hash($info['plugin'].'|'.$info['token'].'|'.hash_file('sha256',$path));
            return hash_equals($expected,$info['signature'])?$info:[];
        } catch (\Throwable) {return [];}
    }

    public static function capture(): array
    {
        if (!self::allowed()) throw new \RuntimeException('A troca de versão está indisponível.');
        $dir=dirname(SEO_MAXXING_ENTRY);
        $slug=basename($dir);
        if (is_link($dir) || !preg_match('/^[a-zA-Z0-9_-]+$/D',$slug) || realpath(dirname($dir))!==realpath(WP_PLUGIN_DIR))
            throw new \RuntimeException('Diretório de instalação incompatível.');
        $token=bin2hex(random_bytes(20));$path=self::file($token);
        $zip=new \ZipArchive();
        if ($zip->open($path,\ZipArchive::CREATE|\ZipArchive::EXCL)!==true) throw new \RuntimeException('Armazenamento temporário indisponível.');
        $size=0;$entries=0;$old=self::current();
        try {
            foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir,\FilesystemIterator::SKIP_DOTS)) as $item) {
                $name=wp_normalize_path(substr($item->getPathname(),strlen($dir)+1));
                if ($item->isLink() || !$item->isFile() || !preg_match('~^[\w.-]+(?:/[\w.-]+)*$~D',$name) || ($size+=$item->getSize())>64*MB_IN_BYTES || ++$entries>3000
                    || !$zip->addFile($item->getPathname(),$slug.'/'.$name)) throw new \RuntimeException('Pacote local incompatível ou acima do limite.');
            }
            if (!$zip->close() || !is_file($path)) throw new \RuntimeException('Falha ao criar o pacote de versão.');
            chmod($path,0600);
            $data=get_file_data(SEO_MAXXING_ENTRY,['version'=>'Version']);
            $info=['token'=>$token,'time'=>time(),'plugin'=>plugin_basename(SEO_MAXXING_ENTRY),'version'=>$data['version']];
            $info['signature']=wp_hash($info['plugin'].'|'.$token.'|'.hash_file('sha256',$path));
            if (!update_option(self::OPTION,$info,false)) throw new \RuntimeException('Falha ao salvar o identificador da cópia.');
        } catch (\Throwable $error) {
            if (is_file($path)) wp_delete_file($path);
            throw $error;
        }
        if ($old) wp_delete_file(self::file($old['token']));
        return $info;
    }

    public static function restore(string $version): void
    {
        $info=self::current();
        if (!$info || !hash_equals($info['version'],$version)) throw new \RuntimeException('A cópia anterior expirou ou não passou na verificação.');
        require_once ABSPATH.'wp-admin/includes/file.php';
        require_once ABSPATH.'wp-admin/includes/plugin.php';
        require_once ABSPATH.'wp-admin/includes/class-wp-upgrader.php';
        if (get_filesystem_method([],WP_PLUGIN_DIR)!=='direct') throw new \RuntimeException('Esta ação exige o método direto de arquivos.');
        self::$restoring=true;
        try {
            $upgrader=new \Plugin_Upgrader(new \Automatic_Upgrader_Skin());
            $ok=$upgrader->install(self::file($info['token']),['overwrite_package'=>true,'clear_update_cache'=>false]);
            if (!$ok || is_wp_error($ok) || !is_file(SEO_MAXXING_ENTRY) ||
                get_file_data(SEO_MAXXING_ENTRY,['version'=>'Version'])['version']!==$version)
                throw new \RuntimeException('O WordPress não confirmou a versão esperada. Confira a instalação.');
            wp_clean_plugins_cache(false);
        } finally { self::$restoring=false; }
    }
}
