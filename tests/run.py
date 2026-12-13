"""Local WordPress tests for SEO Maxxing Open Source. No existing site, credentials or ports are used."""
import argparse
import hashlib
import json
from pathlib import Path
import secrets
from e2e_sitemap54 import LAB, compose_data, run, files

ROOT=LAB.parent
SCRIPTS=['widget73','editor54','maps54','instant54','services54','collection54','journal54','relations54','csv54','limits54',
    'social57','term57','trail57','inspect57','history57','links57','blocks57','exchange57','access57','units57','reports57','video57','news57','modules57','adsense57']
GUARD=b"""<?php
if (wp_get_environment_type()!=='local' || getenv('SX54_DISPOSABLE')!=='1' || !WP_HTTP_BLOCK_EXTERNAL || DB_NAME!=='sx54') exit(2);
add_filter('pre_wp_mail',static function($v) { if ($v===null) throw new RuntimeException('Mail disabled'); return $v; },PHP_INT_MAX);
add_filter('pre_http_request',static fn($v)=>$v===false ? new WP_Error('offline','Offline test') : $v,PHP_INT_MAX);
add_filter('automatic_updater_disabled','__return_true');
"""

def verify():
    for name,base in [('build-manifest.json',ROOT/'plugin'),('tests-manifest.json',ROOT)]:
        inventory=json.loads((ROOT/name).read_text('utf8'))
        for path,expected in inventory.items():
            f=base/path
            assert f.resolve().is_relative_to(base.resolve()) and not f.is_symlink()
            assert hashlib.sha256(f.read_bytes()).hexdigest()==expected,path
        if base.name=='plugin':
            assert {p.relative_to(base).as_posix() for p in base.rglob('*') if p.is_file()}==set(inventory)
    print('PASS manifest',flush=True)

def main():
    if not __debug__:
        raise RuntimeError('Run without -O')
    parser=argparse.ArgumentParser()
    parser.add_argument('--large',action='store_true')
    opt=parser.parse_args()
    verify()
    project='sxopen-'+secrets.token_hex(7)
    cmd=('compose','--progress','quiet','-p',project,'-f','-')
    payload=compose_data()
    try:
        run(*cmd,'up','-d','--wait','--pull','never',data=payload)
        cli=run(*cmd,'ps','-q','cli',data=payload).decode().strip()
        assert len(cli)==64
        run('exec','-i',cli,'tar','-xf','-','-C','wp-content/plugins',data=files(ROOT/'plugin',None))
        run('exec','-i',cli,'sh','-c','mkdir -p wp-content/mu-plugins && cat > wp-content/mu-plugins/guard.php',data=GUARD)
        for name in SCRIPTS+(['portable_volume54'] if opt.large else []):
            prefix='t'+secrets.token_hex(6)+'_'
            def wp(*args,data=None):
                return run('exec','-i','-e','WORDPRESS_TABLE_PREFIX='+prefix,cli,'wp',*args,
                    '--url=http://127.0.0.1:8811',data=data,timeout=1000)
            wp('core','install','--title=Demo','--admin_user=lab','--admin_email=lab@example.invalid','--skip-email')
            wp('rewrite','structure','/%postname%/')
            wp('plugin','activate','seo-maxxing')
            result=wp('eval-file','-',data=(LAB/(name+'.php')).read_bytes()).decode('utf8')
            assert 'PASS' in result,name
            print(name,result.strip(),flush=True)
    finally:
        run(*cmd,'down','--volumes','--timeout','5',data=payload)

if __name__=='__main__':
    main()
