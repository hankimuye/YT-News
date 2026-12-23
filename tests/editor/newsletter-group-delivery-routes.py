"""Group delivery through offline WP Mail SMTP and dedicated SMTP recorders. No socket or external mail."""
import json
import os
from pathlib import Path
from runpy import run_path
import sys

from audience import Document, run
from rehearsal import args
from roundtrip import check

HERE = Path(__file__).resolve().parent
group = run_path(str(HERE/'newsletter-group-delivery.py'))
routes = run_path(str(HERE/'newsletter-single-routes.py'))
wpms, dedicated, approval = (routes[key] for key in ('wpms','dedicated','approval'))
PROFILE = approval['PROFILE']
CREDENTIALS = (*dedicated['PRIVATE'], 'offline-password', 'offline-user')
SECRETS = (*CREDENTIALS, 'action=yt_news_unsubscribe')
CONFIRMED = routes['CONFIRMED'].replace('yt_news_send_single', 'yt_news_send_group')


def prepare(site, data, sender, address, method):
    data['selection'] = approval['save'](site, data['campaign'], data['lists'], expected=2)
    site.now = run(site, 'echo json_encode(time());') + 3601
    start = Document(approval['page'](site, data).body).forms[group['START']]
    data['digest'] = start['digest']
    selected = [data[k]['email'] for k in sorted(('first','fresh'), key=lambda k:data[k]['id'], reverse=True)]
    reply = approval['post'](site, start | {'emails':'\n'.join(selected)})
    assert reply.status == 200 and not reply.location and not reply.stderr
    assert all(secret not in reply.body + str(reply.headers) for secret in SECRETS)
    doc = Document(reply.body)
    assert all(value in ''.join(doc.text) for value in (sender, address, method, PROFILE['reply'], *selected))
    confirmation = doc.forms[group['SEND']]
    assert group['private'](doc.forms, data) and confirmation['ack'] == 'yes'
    assert not wpms['captures'](site) and not (site.work/'attempts').exists()
    assert group['record'](site, data) is None
    return confirmation, selected


def send(site, data, fields):
    reply = site.request('post', post=fields, early=site.route)
    assert group['guided']['redirected'](reply, data) and not reply.stderr
    assert all(s not in reply.body + str(reply.headers) for s in SECRETS)
    result = group['record'](site, data)
    assert result['positions'] == [2,1] and result['results'] == ['accepted','accepted']
    assert site.request('post', post=fields, early=site.route).status == 409
    assert result == group['record'](site, data)


def setup(site):
    data = approval['setup'](site)
    data['tokens'].append(approval['fixture']['confirm'](site, data['fresh']))
    site.now = None
    return data


def plugin(site, archive):
    data = setup(site)
    wpms['load'](site, archive)
    site.route = wpms['FIXTURE'].removeprefix('<?php')
    identity = (wpms['NAME'], wpms['FROM'])
    fields, selected = prepare(site, data, *identity, 'WP Mail SMTP')
    changed = site.route.replace("'WPMS_MAIL_FROM', 'garden@example.org'", "'WPMS_MAIL_FROM', 'changed@example.org'")
    assert changed != site.route and site.request('post', post=fields, early=changed).status == 409
    check(not wpms['captures'](site) and group['record'](site, data) is None,
          'Changing the WP Mail SMTP sender after group review stops both copies before handoff')
    send(site, data, fields)
    calls = wpms['captures'](site)
    assert all(secret not in str(calls) for secret in CREDENTIALS)
    check(len(group['inspect'](calls, selected, *identity)) == 2,
          'WP Mail SMTP uses the forced identity and original reply address for two individual copies without replay')


def relay(site):
    data = setup(site)
    dedicated['settings'](site, dedicated['smtp']['PASSWORD'])
    data['campaign'] = run(site, args(data['draft'])+r"""
        $a=$c->review($args[0])['artifact'];
        $id=wp_generate_uuid4();
        if ($c->prepare($id,$a->draft,$a->revision,$a->digest,'smtp')!==true) exit(117);
        echo json_encode($id);
    """)
    # Start a clean envelope after each captured DATA. All SMTP dialogue stays in PHP memory.
    memory = routes['MEMORY'].replace('FINAL_REPLY', "'250 accepted'")
    marker = '        $data=false;'
    assert memory.count(marker) == 1
    (site.work/'relay.php').write_text(memory.replace(marker, "        $mail=['from'=>'','to'=>[],'wire'=>''];\n"+marker))
    stub = dedicated['EARLY'].replace("($_POST['step'] ?? '') !== 'confirm'", '!('+CONFIRMED+')')
    assert CONFIRMED in stub and stub.count('return false;') == 1
    site.route = "require H_ROOT.'/relay.php';" + stub.replace('return false;', r'return \YTNews\fixture_stream();')
    fields, selected = prepare(site, data, PROFILE['sender'], PROFILE['from'], 'Dedicated SMTP')
    assert run(site, r"""echo json_encode(add_option('fixture_saved',get_option('yt_news_delivery_v1'),'',false));""")
    dedicated['settings'](site, dedicated['NEW_PASSWORD'])
    assert site.request('post', post=fields, early=site.route).status == 409
    check(not (site.work/'attempts').exists() and group['record'](site, data) is None,
          'Changing the dedicated SMTP login after group review prevents even a simulated lookup')
    assert run(site, r"""echo json_encode(update_option('yt_news_delivery_v1',get_option('fixture_saved')));""")
    send(site, data, fields)
    assert (site.work/'attempts').read_text() == 'lookup connect '*2
    calls = [json.loads(row) for row in (site.work/'relay.jsonl').read_text().splitlines()]
    assert all(secret not in str(calls) for secret in CREDENTIALS)
    check(len(group['inspect'](calls, selected)) == 2,
          'Dedicated SMTP records two separate envelopes and private link pairs with no retries or fallback')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 3 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('python3 tests/editor/newsletter-group-delivery-routes.py CANDIDATE.zip WP_MAIL_SMTP.zip')
    with routes['routes']['RouteSite'](plugin=sys.argv[1]) as site:
        plugin(site, Path(sys.argv[2]))
    with routes['routes']['RouteSite'](plugin=sys.argv[1]) as site:
        relay(site)
