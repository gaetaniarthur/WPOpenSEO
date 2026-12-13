"""Disposable sitemap regression. No ports, external network, existing WP database or persistent volumes."""
import argparse
import io
import json
from pathlib import Path
import secrets
import subprocess
import tarfile
import xml.etree.ElementTree as ET

LAB = Path(__file__).resolve().parent
ORIGIN = 'http://127.0.0.1:8811/'
NS = '{http://www.sitemaps.org/schemas/sitemap/0.9}'


def compose_data():
    secret = secrets.token_hex(20)
    wp = dict(WORDPRESS_DB_HOST='127.0.0.1', WORDPRESS_DB_NAME='sx54', WORDPRESS_DB_USER='sx54',
              WORDPRESS_DB_PASSWORD=secret, SX54_DISPOSABLE='1', WORDPRESS_CONFIG_EXTRA="""
define('WP_REDIS_HOST', '127.0.0.1');
define('WP_REDIS_CLIENT', 'predis');
define('WP_HTTP_BLOCK_EXTERNAL', true);
define('WP_ENVIRONMENT_TYPE', 'local');
define('DISABLE_WP_CRON', true);
define('WP_AUTO_UPDATE_CORE', false);
""")
    return json.dumps({'services': {
        'db': dict(image='mariadb:11.4@sha256:a8992b5e5404d11e03c54a31d0c1bdea3fd116d283aa6d1a627551f29045309b',
                   network_mode='none', tmpfs=['/var/lib/mysql'],
                   environment=dict(MARIADB_DATABASE='sx54', MARIADB_USER='sx54', MARIADB_PASSWORD=secret,
                                    MARIADB_ROOT_PASSWORD=secrets.token_hex(20)),
                   healthcheck=dict(test=['CMD', 'healthcheck.sh','--connect','--innodb_initialized'], interval='3s', retries=40)),
        'redis': dict(image='redis:7.4.11-alpine@sha256:d9436322172a5b482c187bf1f363d3c4fea086fcca6b9c8a94de8f0f39ed3193',
                      network_mode='service:db', tmpfs=['/data']),
        'site': dict(image='wordpress:php8.3-fpm@sha256:0b004eb867c8d84807b9a1cf29d031f7ea8ebe201a5ecb3af4560e92b6ee700f',
                     network_mode='none', environment=wp, volumes=['wp:/var/www/html']),
        'cli': dict(image='wordpress:cli-php8.3@sha256:a952446de3c7cd9401d75a89c4e73f7123f500d9a3a981a9b72a936b8c390737',
                    network_mode='service:db', user='33:33', environment=wp, volumes=['wp:/var/www/html'],
                    entrypoint=['sh', '-c', 'sleep 1800']),
    }, 'volumes': {'wp': {}}}).encode()


def run(*args, data=None, timeout=260):
    return subprocess.run(['docker', *args], check=True, input=data, stdout=subprocess.PIPE, timeout=timeout).stdout


def files(plugin, redis_dir):
    buf = io.BytesIO()
    with tarfile.open(fileobj=buf, mode='w') as archive:
        for folder, base in ((plugin,'seo-maxxing'), (redis_dir,'redis-cache')):
            if folder:
                archive.add(folder, arcname=base, recursive=False)
                for f in sorted(folder.rglob('*')):
                    if (f.is_file() or f.is_dir()) and not f.is_symlink():
                        archive.add(f, arcname=base + '/' + f.relative_to(folder).as_posix(), recursive=False)
    return buf.getvalue()


SETUP = r"""
set -eu
export HTTP_HOST=127.0.0.1:8811
test "$SX54_DISPOSABLE" = 1
test "$WORDPRESS_DB_NAME" = sx54
if wp core is-installed; then exit 1; fi
wp core install --url=http://127.0.0.1:8811 --title=SX54 --admin_user=lab --admin_email=lab@example.invalid --skip-email >/dev/null
wp plugin activate seo-maxxing redis-cache
wp redis enable
wp rewrite structure '/%postname%/'
wp redis status | grep -E 'Status:|Client:|Redis Version:|Plugin Version:'
"""

READ = r"""
set -eu
export HTTP_HOST=127.0.0.1:8811
for mode in redis db; do
    if [ "$mode" = db ]; then wp redis disable; fi
    for step in setup publish rest elementor blog hide restore draft EXTENDED inspect; do
        case "$step" in publish|rest|blog) sleep 2;; esac
        wp eval-file /tmp/sitemap54.php "$step" "$mode"
        echo "REVISION $(wp option get csgs_seo_sitemap_revision)"
        for pass in 1 2; do
            for path in sitemap_index post-sitemap page-sitemap category-sitemap post-sitemap2; do
                printf 'DOC %s %s ' "$pass" "$path"
                curl -sS --max-time 15 -o /tmp/xml54 -w '%{http_code} ' "http://127.0.0.1:8811/$path.xml"
                base64 /tmp/xml54 | tr -d '\n'
                echo
            done
        done
        curl -fsSI --max-time 15 http://127.0.0.1:8811/sitemap_index.xml >/dev/null
    done
done
"""


def collect(output):
    import base64
    steps = []
    for line in output.decode().splitlines():
        if line.startswith('STATE '):
            steps.append((json.loads(line[6:]), {}, {}))
        elif line.startswith('REVISION '):
            steps[-1][0]['revision'] = line[9:]
        elif line.startswith('DOC '):
            _, num, path, code, data = line.split(' ', 4)
            docs = steps[-1][int(num)]
            assert path not in docs
            if code == '404':
                assert path == 'post-sitemap2'
                docs[path] = {}
                continue
            assert code == '200', (path, code)
            xml = ET.fromstring(base64.b64decode(data))
            assert xml.tag == NS + ('sitemapindex' if path=='sitemap_index' else 'urlset')
            pairs = [(node.findtext(NS+'loc'), node.findtext(NS+'lastmod')) for node in xml]
            assert len(dict(pairs)) == len(pairs) > 0
            docs[path] = dict(pairs)
        elif line:
            print(line)
    return steps


def check(steps, baseline, blog_cases=False):
    n = 9 if baseline else (19 if blog_cases else 15)
    assert len(steps) == n*2
    for mode in ('redis','db'):
        last = None
        selected = [(state,a,b) for state,a,b in steps if state['cache']==mode]
        assert len(selected) == n
        for state, docs, warm in selected:
            step = state['step']
            assert state['revision']
            assert len(docs) == 5 and warm == docs, (mode, step)
            dates = state['dates']
            if last is not None:
                assert (last['revision'] != state['revision']) == (step != 'inspect'), (mode, step, 'revision')
                if step in ('rest','blog'):
                    field = 'one' if step == 'rest' else 'blog'
                    assert dates[field] > last['dates'][field], (field, dates)
            last = state
            two = step in ('publish','rest','elementor','blog','restore')
            slug = 'confirmado' if not baseline and step in ('commit','rollback','rollback_meta','inspect') else (
                'suspenso' if step=='suspended' else 'primeiro')
            assert slug == state['slug'], (mode,step,state['slug'])
            if step in ('move','rename'):
                assert state['category'].endswith('/' + ('novo-' if step=='move' else 'alterado-') + mode + '/')
            expected = {'post-sitemap':{ORIGIN+'blog/':(dates['blog'] if baseline else None), ORIGIN+slug+'/':dates['one']},
                        'page-sitemap':{ORIGIN:dates['front'], ORIGIN+'pagina/':dates['page']},
                        'category-sitemap':{state['category']:None if baseline else max(
                            dates['one'],dates['two'] if two else dates['one'])},
                        'post-sitemap2':{ORIGIN+'segundo/':dates['two']} if two else {}}
            if step in ('blog_slug','blog_hidden','blog_only'):
                posts = expected['post-sitemap']
                del posts[ORIGIN+'blog/']
                if step != 'blog_hidden':
                    posts[ORIGIN+'novidades/'] = None
                if step == 'blog_only':
                    del posts[ORIGIN+slug+'/']
            idx = {ORIGIN+k+'.xml':None if baseline else max(filter(None,v.values()),default=None) for k,v in expected.items() if v}
            for key, values in expected.items():
                assert docs[key]==values,(mode, step,key,docs[key],values)
            assert docs['sitemap_index'] == idx, (mode, step, docs['sitemap_index'],idx)
        print('PASS WP',last['wp'],mode,n,'stages,',n*10,'XML requests,',n,'HEAD,',
              'confirmed missing dates in index and category' if baseline else 'dates, pagination, blog, REST, metadata and revisions')


def main():
    if not __debug__:
        raise RuntimeError('Run without -O')
    ap = argparse.ArgumentParser(description=__doc__)
    ap.add_argument('--plugin', type=Path, default=LAB.parent/'plugin')
    ap.add_argument('--redis-dir',type=Path,required=True)
    ap.add_argument('--baseline',action='store_true',help='Only for reproducing the missing lastmod in version 0.17.9')
    ap.add_argument('--blog-cases', action='store_true', help='Also check listing slug, noindex and undated XML parts')
    args=ap.parse_args()
    if args.blog_cases and args.baseline:
        ap.error('Blog cases require the current plugin')
    slug='seo-maxxing'
    assert (args.plugin/(slug+'.php')).is_file()
    if args.redis_dir:
        assert (args.redis_dir/'redis-cache.php').is_file()
    data=compose_data()
    name='sx54-'+secrets.token_hex(6)
    group=('compose','--progress','quiet','-p',name,'-f','-')
    print('Disposable project',name,flush=True)
    try:
        run(*group,'up','--wait','-d','--pull','never',data=data)
        cli=run(*group,'ps','-q','cli',data=data).decode().strip()
        assert len(cli)==64 and cli.isalnum()
        def copy(blob):
            run('exec','-i',cli,'tar','-xf','-','-C','wp-content/plugins',data=blob)
        copy(files(args.plugin,args.redis_dir))
        run('cp',str(LAB/'sitemap54.php'),cli+':/tmp/sitemap54.php')
        print(run('exec','-i',cli,'sh','-s',data=SETUP.replace('activate seo-maxxing ','activate '+slug+' ').encode()).decode(),flush=True)
        run('exec','-d',cli,'php','-d','opcache.enable_cli=0','-S','127.0.0.1:8811','index.php')
        read=READ.replace('EXTENDED','' if args.baseline else 'move rename suspended commit rollback rollback_meta')
        if args.blog_cases:
            read=read.replace('setup publish','setup blog_slug blog_hidden blog_only blog_reset publish')
        check(collect(run('exec','-i',cli,'sh','-s',data=read.encode(),timeout=600)),args.baseline,args.blog_cases)
    finally:
        run(*group,'down','--volumes','--timeout','4',data=data)


if __name__ == '__main__':
    main()
