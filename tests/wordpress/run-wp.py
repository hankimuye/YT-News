"""Run YT News only on a fresh isolated database and private disposable WP content root."""
import os
import secrets
import shutil
import subprocess
import sys
import zipfile
from pathlib import Path


def require(condition, message):
    if not condition:
        raise SystemExit(message)


here = Path(__file__).resolve().parent
require(len(sys.argv) in (2,3), 'Supply the verified 1.0.0-rc.1 ZIP and optionally the Alpha 131 baseline ZIP')
previous = Path(sys.argv[2]).resolve() if len(sys.argv)==3 else None
src = Path(sys.argv[1]).resolve()
require(os.environ.get('YT_NEWS_DISPOSABLE') == 'yes', 'Disposable fixture required')
root = Path(os.environ['YT_NEWS_TEST_RUNTIME']).resolve()
require((root / 'test-password').is_file(), 'No disposable DB credentials')
core = Path(os.environ['YT_NEWS_WP_CORE']).resolve()
require((core / 'wp-settings.php').is_file() and not (core / 'wp-config.php').exists(),
        'Use clean WordPress core only, never an installed site')
sandbox = Path(os.environ['YT_NEWS_WP_SCRATCH']).resolve()
work = sandbox / ('ytcore_' + secrets.token_hex(6))
work.mkdir(mode=0o700)
os.environ['YT_NEWS_WP_WORK'] = str(work)
plugins = work / 'wp-content/plugins'


def install(src=src):
    if src.is_dir():
        require(src.name == 'yt-news' and (src / 'yt-news.php').is_file(), 'Invalid source')
        shutil.copytree(src, plugins / 'yt-news')
    else:
        with zipfile.ZipFile(src) as z:
            require('yt-news/yt-news.php' in z.namelist() and not z.testzip(), 'Invalid ZIP')
            require(all(p.startswith('yt-news/') and '..' not in p.split('/') and '\\' not in p
                        for p in z.namelist()), 'Unexpected ZIP entry')
            z.extractall(plugins)


def run(phase):
    result = subprocess.run([os.environ['YT_NEWS_PHP'], '-d', 'disable_functions=mail',
                             '-d', 'sendmail_path=/bin/false', '-d', 'log_errors=1',
                             '-d', 'error_log=/dev/stderr', '-d', 'display_errors=stderr',
                             str(here / 'fixture.php'), phase], cwd=work, capture_output=True,
                            timeout=45)
    lines = result.stdout.decode('utf-8').splitlines()
    require(result.returncode == 0 and not result.stderr and lines
            and all(line.startswith('PASS ') for line in lines),
            'FAIL ' + phase + ' (inspect the disposable fixture privately)')
    print(*lines, sep='\n', flush=True)
    return len(lines)


try:
    (work / 'seed').write_bytes(secrets.token_bytes(40))
    plugins.mkdir(parents=True)
    (work / 'wp-content/themes').mkdir()
    (work / 'wp-content/mu-plugins').mkdir()
    shutil.copyfile(here / 'guard.php', work / 'wp-content/mu-plugins/guard.php')
    install(previous or src)
    checks = sum(run(phase) for phase in ('install', 'activate', 'setup'))
    if previous:
        checks += run('before_upgrade')
        # Swap only the disposable plugin copy between two genuine WordPress requests.
        (plugins / 'yt-news').rename(work / 'prior-version')
        install()
        checks += run('after_upgrade')
    checks += sum(run(phase) for phase in (
        'nl', 'screens', 'visit_get', 'visit_preview', 'check_pending',
        'visit_confirm', 'visit_replay', 'visit_unsub_get', 'check_grant', 'visit_unsub_post',
        'visit_unsub_repeat', 'check_withdraw', 'cron', 'remove'))
    install()
    checks += run('reactivate') + run('finish')
    require(checks == (60 if previous else 56), 'Incomplete WordPress suite')
    print(f'WORDPRESS: {checks} passed, 0 failed')
finally:
    shutil.rmtree(work)
