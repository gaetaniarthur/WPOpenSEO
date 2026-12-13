<?php
if (getenv('SX54_DISPOSABLE')!=='1'||wp_get_environment_type()!=='local'||DB_NAME!=='sx54'||!WP_HTTP_BLOCK_EXTERNAL) throw new RuntimeException('Laboratório isolado obrigatório');
wp_set_current_user(1);
$total57=0;
$check=function($ok,string $what)use(&$total57){ if(!$ok)throw new RuntimeException('Falhou em '.$what);$total57++; };
use Csgs\Seo\{Modules,Schema,Settings,Sitemap,LinkReplacement,ChangeJournal,ServiceStore,VideoCatalog,PageSpeed};
$defaults=array_keys(Modules::LABELS);
$check(Modules::config()['active']===$defaults && Modules::enabled('schema'),'instalação sem preferências');
foreach (['rank','video','news','commerce'] as $requires) {
    $denied=false;
    try{Modules::configure(['active'=>[$requires]],false);}catch(RuntimeException $e){$denied=true;}
    $check($denied && !get_option(Modules::OPTION),'dependência de '.$requires);
}
wp_set_current_user(0);
try {Modules::configure([],false); $denied=false;}catch(RuntimeException $e){$denied=true;}
$check($denied && !get_option(Modules::OPTION),'anônimo');
wp_set_current_user(1);
$base=get_option(Settings::OPTION,[]);
update_option(VideoCatalog::OPTION,['enabled'=>true,'other'=>'preserve']);
$job=['synthetic',17,true,'batch'];
wp_schedule_single_event(time()+65,LinkReplacement::EVENT,$job);
wp_schedule_event(time()+90,'hourly',ServiceStore::EVENT);
$report=Modules::configure(['profile'=>'simple','active'=>['schema','sitemap','bogus'],'type'=>'LocalBusiness','name'=>'<b>Loja 57</b>','logo'=>home_url('/logo.jpg')],true);
$cfg=Modules::config();
$check($cfg['profile']==='simple' && $cfg['active']===['schema','sitemap'] && $cfg['completed'],'perfil');
$check(get_option(Schema::OPTION)['name']==='Loja 57' && get_option(Schema::OPTION)['type']==='LocalBusiness'
    && !empty(get_option(Sitemap::OPTION)['enabled']) && get_option(Settings::OPTION)['social_site_name']==='Loja 57','identidade');
$check(current_user_can('seo_maxxing_schema') && !current_user_can('seo_maxxing_links') && !current_user_can('seo_maxxing_rank'),'acesso real');
$check(!wp_next_scheduled(LinkReplacement::EVENT,$job) && !wp_next_scheduled(ServiceStore::EVENT),'filas pausadas');
$check(!PageSpeed::queue(0,'mobile',true) && !VideoCatalog::options()['enabled'] && get_option(VideoCatalog::OPTION)['enabled'],'configuração de serviço retida');
$check(apply_filters('allowed_block_types_all',['core/paragraph','csgs-seo/faq'],null)===['core/paragraph'],'novos blocos ocultos');
$reverted=ChangeJournal::rollback($report['journal'],true,'settings');
$check($reverted['changes']===4 && get_option(Settings::OPTION,[])===$base && Modules::config()['active']===$defaults,'reversão no histórico');
$check((bool)wp_next_scheduled(LinkReplacement::EVENT,$job) && !get_option('sx_paused_tasks') && VideoCatalog::options()['enabled'],'fila retomada');
$count=0;
foreach ($defaults as $key) {
    $active=array_diff($defaults,[$key],match($key){'schema'=>['video','commerce'],'sitemap'=>['news'],'search'=>['rank'],default=>[]});
    Modules::configure(['active'=>$active],false);
    $check(!Modules::enabled($key),'desligar '.$key);
    Modules::configure(['active'=>$defaults],false);
    $check(Modules::enabled($key),'religar '.$key);
}
foreach (_get_cron_array() as $events) $count+=count($events[LinkReplacement::EVENT]??[]);
$check($count===1,'evento único');
wp_clear_scheduled_hook(LinkReplacement::EVENT,$job);
echo 'PASS modules '.$total57.PHP_EOL;
