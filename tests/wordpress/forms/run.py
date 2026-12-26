"""Loopback-only paired qualification. Only use with an isolated disposable core and DB."""
from concurrent.futures import ThreadPoolExecutor
from email import policy
from email.parser import BytesParser
import hashlib
import os
import re
import secrets
import shutil
import subprocess
import sys
import tempfile
from pathlib import Path
from zipfile import ZipFile
from editor_http import editor_roundtrip

CORE_PIN = 'b16cd68ea199838d8f9daf0ff7e3f35042ba0ad0'
HERE = Path(__file__).resolve().parent
env = os.environ.copy()
def need(value, msg):
    if not value:
        raise SystemExit(msg)

need(env.get('YT_NEWS_DISPOSABLE') == 'yes', 'Disposable run only')
need(len(sys.argv) in (3, 4), 'Usage: run.py news131.zip forms-rc2.zip [news130.zip]')
core = Path(env['YT_NEWS_WP_CORE']).resolve(strict=True)
scratch = Path(env['YT_NEWS_WP_SCRATCH']).resolve(strict=True)
runtime = Path(env['YT_NEWS_TEST_RUNTIME']).resolve(strict=True)
php = Path(env['YT_NEWS_PHP']).resolve(strict=True)
theme = env.get('YT_NEWS_THEME')
news, forms, *prior = [Path(p).resolve(strict=True) for p in sys.argv[1:]]
need((core/'wp-settings.php').is_file() and not (core/'wp-config.php').exists() and
     not (core.parent/'wp-config.php').exists(), 'Use an unconfigured copy of WordPress')
if (core/'.git').exists():
    pin = subprocess.check_output(['git','-C',str(core),'rev-parse','HEAD'],text=True).strip()
    need(pin == CORE_PIN, 'Expected WordPress/WordPress 7.0 at '+CORE_PIN)
need((runtime/'test-password').is_file() and (runtime/'test-password').stat().st_size>0,
     'Missing temporary DB password file')
env.update(YT_NEWS_WP_CORE=str(core), YT_NEWS_TEST_RUNTIME=str(runtime),
           RC_THEME_MODE='installed' if theme else 'stub',
           RC_UPGRADE='yes' if prior else 'no')
work = scratch / ('rcwp_' + secrets.token_hex(6))
work.mkdir(mode=0o700)
env['YT_NEWS_WP_WORK'] = str(work)
plugins = work/'wp-content/plugins'
themes = work/'wp-content/themes'
mu = work/'wp-content/mu-plugins'
def install(path, slug):
    with ZipFile(path) as z:
        names = z.namelist()
        need(f'{slug}/{slug}.php' in names and len(set(names)) == len(names)
             and all(n.startswith(slug+'/') and '..' not in n.split('/') and '\\' not in n for n in names)
             and z.testzip() is None, 'Unexpected plugin archive')
        z.extractall(plugins)

wizard_warnings = set()

def run(phase):
    result = subprocess.run([str(php), '-d', 'disable_functions=mail', '-d', 'sendmail_path=/bin/false',
        '-d', 'allow_url_fopen=0', '-d', 'memory_limit=512M', '-d', 'display_errors=stderr',
        '-d', 'log_errors=0', str(HERE/'fixture.php'), phase],
        cwd=work, env=env, capture_output=True, timeout=90)
    lines = result.stdout.decode(errors='replace').splitlines()
    # Identify only source files and line numbers, never diagnostics containing form or URL data.
    wizard_phase = phase.startswith('wizard_')
    unexpected = [line for line in lines if not line.startswith('PASS ')]
    diagnostics = result.stderr + b'\n'.join(line.encode() for line in unexpected)
    if wizard_phase and (diagnostics or result.returncode or unexpected):
        print('Fixture status', phase, result.returncode, len(unexpected), len(result.stderr), flush=True)
        wizard_warnings.add(phase)
        for name, line in re.findall(rb'/([a-zA-Z0-9_-]{1,60})\.php(?: on line |:)(\d+)', diagnostics)[:6]:
            print('Fixture location', name.decode(), line.decode(), flush=True)
        for issue in [b'Warning', b'Notice', b'Deprecated', b'Undefined array key', b'Undefined variable',
                      b'headers already sent', b'Fatal error', b'Uncaught TypeError', b'wp_update_plugins', b'wp_enqueue_script', b'wp_update_themes', b'wp_version_check', b'wp_redirect', b'doing_it_wrong']:
            if issue in diagnostics:
                print('Fixture diagnostic', phase, issue.decode(), flush=True)
    if result.returncode or not lines or lines[-1] != 'PASS complete '+phase or ((result.stderr or unexpected) and not wizard_phase):
        if env.get('RC_PRIVATE_DEBUG')=='yes':
            debug = Path(tempfile.mkdtemp(dir=scratch,prefix='rc-debug-')) / (phase+'.log')
            debug.write_bytes(result.stdout+b'\n'+result.stderr)
            print('Private diagnostic file',debug,file=sys.stderr)
        print(*[line for line in lines if line.startswith('PASS ') or
                line.startswith('FAIL ')],sep='\n')
        if phase.startswith(('journey_','wizard_','restore_','reset','auto_','mix_','prior_')) or phase in ('checked','replay','review','upgraded','finish','cleanup_disabled'):
            for name, line in re.findall(rb'/(confirmation|restore-hold|class-restore-guard|subscription-theme|class-subscription-[a-z]+|guard|fixture|mixed|automatic|class-forms-signup|class-opt-in|class-opt-in-mail|wizard|class-wizard|class-setup-wizard|class-wizard-draft|reset|release-controls|class-alpha-reset|class-alpha-reset-admin)\.php(?: on line |:)(\d+)',result.stderr)[:3]:
                print('Fixture location',name.decode(),line.decode())
        raise SystemExit('FAIL '+phase)
    passed = [line for line in lines[:-1] if line.startswith('PASS ')]
    print(*passed, sep='\n',flush=True)
    return len(passed)

def read_message(recipient, sender):
    """Inspect the actual serialized MIME locally. Only fixed labels may leave this fixture."""
    path = work/'confirmation.eml'
    try:
        msg = BytesParser(policy=policy.default).parsebytes(path.read_bytes())
        need(not msg.defects and msg.get_content_type()=='multipart/alternative'
             and msg['Subject']=='Bevestig je aanmelding voor de nieuwsbrief'
             and not any(k in msg for k in ('Cc','Bcc','Resent-To','Resent-Cc','Resent-Bcc')),
             'FAIL confirmation headers')
        for field, address in [('To',recipient),('From',sender),('Reply-To',sender)]:
            need(len(msg.get_all(field,[]))==1 and
                 [a.addr_spec for a in msg[field].addresses]==[address],
                 'FAIL confirmation addressing')
        parts=list(msg.iter_parts())
        need([p.get_content_type() for p in parts]==['text/plain','text/html'] and
             all(not p.defects and not p.is_attachment() for p in parts),'FAIL confirmation alternatives')
        plain, html = [p.get_content() for p in parts]
        links = re.findall(r'https?://\S+',plain)
        need(len(links)==2 and links==re.findall(r'href="([^"]+)"',html)
             and all('Één nieuwsbrief' in body and '48 uur' in body and recipient not in body
                     for body in (plain,html)), 'FAIL confirmation content')
        for url, name, action in zip(links,['confirm','withdraw'],['yt_news_confirm_subscription','yt_news_unsubscribe']):
            base, sep, code=url.partition('#')
            need(base=='https://rc1.example.org/wp-admin/admin-post.php?action='+action and sep
                 and re.fullmatch('[a-zA-Z0-9_-]{80,384}',code),'FAIL confirmation link')
            (work/(name+'.code')).write_text(code)
        need((work/'confirm.code').read_bytes()!=(work/'withdraw.code').read_bytes(),'FAIL distinct codes')
    except Exception:
        raise SystemExit('FAIL private MIME parsing') from None
    finally:
        path.unlink(missing_ok=True)
    print('PASS One private multipart message with matching Dutch HTML and plain-text links')
    return 1

try:
    for directory in [plugins, mu, themes]:
        directory.mkdir(parents=True)
    (work/'seed').write_bytes(secrets.token_bytes(48))
    shutil.copyfile(HERE/'guard.php',mu/'guard.php')
    if theme:
        src = Path(theme).resolve(strict=True)
        need((src/'functions.php').is_file() and (src/'style.css').is_file(), 'Expected a theme directory')
        shutil.copytree(src, themes/'yootheme')
    else:
        mock = themes/'rc-stub'
        mock.mkdir()
        (mock/'style.css').write_text('/*\nTheme Name: YOOtheme\nVersion: 5.0.59\nDescription: CLI test stub only\n*/\n')
        (mock/'css').mkdir()
        (mock/'css'/'theme.css').write_text('/* test only */')
        (mock/'index.php').write_text('<?php exit;')
    install(prior[0] if prior else news, 'yt-news')
    install(forms, 'yt-forms')
    total = sum(run(p) for p in ['install','activate','setup','bind','render'])
    if prior:
        # Seed both through the real Alpha 130 public endpoint before swapping files.
        total += sum(run(p) for p in ['prior_reader','prior_recovery'])
        (plugins/'yt-news').rename(work/'previous-news')
        install(news, 'yt-news')
        total += run('upgraded')
        total += run('render')
    total += run('unchecked')
    with ThreadPoolExecutor(max_workers=2) as pool:
        total += sum(pool.map(run, ('checked','collision')))
    total += read_message('recovery@example.org' if prior else 'reader@example.org','wordpress@rc1.example.org')
    total += sum(run(p) for p in ['replay','suppressed','review',
                                 'revoked','deactivate','reactivate','finish'])
    baseline=env.get('YT_FORMS_100_ZIP')
    if baseline:
        old=Path(baseline).resolve(strict=True)
        need(hashlib.sha256(old.read_bytes()).hexdigest() ==
             'ac796a77b6c90a4dffaadedef59a21d82d209053ce84542fd7a90ad88e7539f7',
             'Expected the unchanged 1.0.0 release')
        total += sum(run(p) for p in ['mix_bind','mix_render','mix_unchecked','mix_failed',
                                      'mix_suspend','mix_cached','mix_restart','mix_resume','mix_solo'])
        (plugins/'yt-forms').rename(work/'saved-rc2')
        install(old,'yt-forms')
        total += run('mix_old')
        (plugins/'yt-forms').rename(work/'old-forms')
        (work/'saved-rc2').rename(plugins/'yt-forms')
        total += run('mix_restored')
    total += run('list_setup')
    total += run('forms_activation')
    total += run('forms_activation_render')
    total += sum(run(p) for p in ['auto_blocked','auto_blocked_repeat','auto_uncertain','auto_uncertain_repeat'])
    if env.get('RC_LIST_BROWSER') == 'yes':
        subprocess.run(['node',str(HERE/'list-creation.cjs')], cwd=work, env=env, check=True, timeout=50)
    total += run('cleanup')
    total += run('cleanup_disabled')
    total += run('journey_prepare')
    if prior:
        # Use the untouched legacy request for the manual fallback, then follow its own links.
        total += sum(run('journey_'+p) for p in ['review','deny','send','repeat'])
        total += read_message('reader@example.org','sender@example.org')
    for action, check in [('confirm','eligible'),('withdraw','excluded')]:
        total += sum(run('journey_'+action+'_'+p) for p in ['entry','preview','implicit','accept','replay'])
        if action=='withdraw':
            total += run('journey_confirm_after')
        total += run('journey_'+check)
    if env.get('RC_LIST_BROWSER')=='yes':
        subprocess.run(['node',str(HERE/'visitor.cjs')],cwd=work,env=env,check=True,timeout=50)
    total += run('reset')
    if env.get('RC_LIST_BROWSER')=='yes':
        subprocess.run(['node',str(HERE/'reset.cjs')],cwd=work,env=env,check=True,timeout=45)
    # The fresh-install journey gets its own WordPress tables, even when the main run tests an upgrade.
    env['RC_WIZARD']='yes'
    total += sum(run(p) for p in ['install','activate','wizard_welcome','reactivate','wizard_audience','wizard_draft',
                                 'wizard_templates','wizard_library'])
    if not theme:
        total += editor_roundtrip(php, work, env, run)
    if env.get('RC_LIST_BROWSER')=='yes':
        subprocess.run(['node',str(HERE/'editor-state.cjs'),str(plugins/'yt-news/assets/editor-template.js')],
                       cwd=work,env=env,check=True,timeout=10)
        subprocess.run(['node',str(HERE/'wizard.cjs')],cwd=work,env=env,check=True,timeout=45)
        subprocess.run(['node',str(HERE/'templates.cjs')],cwd=work,env=env,check=True,timeout=45)
    env['RC_WIZARD']='later'
    total += sum(run(p) for p in ['install','activate','wizard_later'])
    del env['RC_WIZARD']
    need(not wizard_warnings, 'FAIL wizard diagnostics '+', '.join(sorted(wizard_warnings)))
    # A dedicated document root keeps the private key and marker inside this disposable workspace.
    if not prior:
        target=work/'restore-core'
        shutil.copytree(core,target,ignore=shutil.ignore_patterns('.git'))
        env.update(RC_RESTORE='yes',YT_NEWS_WP_CORE=str(target))
        total+=sum(run(p) for p in ('install','activate','restore_snapshot','restore_later','restore_old',
                                    'restore_mismatch','restore_pair','restore_review','restore_final'))
        del env['RC_RESTORE']
        env['YT_NEWS_WP_CORE']=str(core)
    # Alter only the disposable copy after the original package tests.
    header=plugins/'yt-news/yt-news.php'
    source=header.read_text()
    need('Version: 0.1.0-alpha.131' in source,'Missing alpha build header')
    try:
        for build in ('1.0.0-rc.1','1.0.0'):
            header.write_text(source.replace('Version: 0.1.0-alpha.131',f'Version: {build}',1))
            env['RC_EXPECTED_BUILD']=build
            total += run('reset_release')
    finally:
        header.write_text(source)
        env.pop('RC_EXPECTED_BUILD',None)
    print(f'PAIRED: {total} checks passed, 0 failed. Theme={env["RC_THEME_MODE"]}. Upgrade={env["RC_UPGRADE"]}.')
finally:
    shutil.rmtree(work)
