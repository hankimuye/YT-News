"""Private WordPress fixture with reserved mailboxes and local-only SMTP and PHP mail recorders."""
import json
from pathlib import Path
import re
from runpy import run_path

from audience import Document, SERVICE, run
from harness import BASE
from rehearsal import args
from roundtrip import param
from worker import WorkerSite as OptInSite

HERE = Path(__file__).resolve().parent
trial = run_path(str(HERE / 'wordpress-trial.py'))
smtp = run_path(str(HERE / 'wp-mail-smtp-trial.py'))
CORE = trial['FIXTURE']
PLUGIN = smtp['FIXTURE'].removeprefix('<?php')
PROFILE = {'sender': 'Fern Club', 'from': 'office@example.org'}
VISITOR = BASE + '/wp-admin/admin-post.php?action=yt_news_confirm_subscription'
UNSUBSCRIBE = BASE + '/wp-admin/admin-post.php?action=yt_news_unsubscribe'
APPROVE = 'yt-news-opt-in-approve'


def setup(site, locale='en_US'):
    if site.now is None:
        site.now = run(site, 'echo json_encode(time());')
    run(site, r"""
        foreach ([[$f,'initialize'],[$s,'initialize'],[$p,'initialize'],
                  [$local,'initialize'],[$local,'initialize_budget']] as [$obj,$method]) {
            if ($obj->$method() !== true) throw new RuntimeException('consent fixture setup');
        }
        $page=wp_insert_post(['post_type'=>'page','post_status'=>'publish','post_title'=>'Contact',
                              'post_content'=>'Ask for help here.']);
        update_option(\YTNews\VisitorContact::OPTION,$page,false);
        if (\YTNews\VisitorContact::status()!=='ready') throw new RuntimeException('contact setup');
        echo json_encode(true);
    """)
    return seed(site, 'reader@example.org', locale)


def seed(site, email, locale='en_US', ident=None):
    if locale.startswith('nl'):
        title, notice, controller = 'Tuinpost', 'Ik ontvang graag maandelijks nieuws over de tuin.', 'De tuinclub'
    else:
        title, notice, controller = 'Garden news', 'I would like monthly gardening news.', 'The Garden Club'
    row = run(site, args(email, title, notice, controller, locale[:2], ident) + r"""
        [$email,$title,$notice,$controller,$locale,$id]=$args;
        $key=wp_generate_uuid4();
        if ($f->create_list($title,'Fixture',$key)!==true) throw new RuntimeException('list setup');
        $list=(int)$wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE request_key=%s',
            $wpdb->prefix.'yt_news_lists',$key));
        if ($p->publish($list,0,$notice,$controller,$locale)!==true
            || (!$id && $s->create($email,$id)!==true)
            || $s->membership($id,$list,false)!==true) throw new RuntimeException('pending subscriber setup');
        echo json_encode(compact('email','title','notice','controller','locale','id','list'));
    """)
    return row | {'version': 1}


def screen(site, data, fixture=CORE):
    url = '/wp-admin/admin.php?page=yt-news-subscribers&subscriber=' + data['id']
    page = site.request('admin', url, early=fixture,
                        after=SERVICE + r'(new \YTNews\SubscriberAdmin($s))->page();')
    assert page.status == 200
    return Document(page.body)


def request_form(site, data, fixture=CORE):
    key = 'yt-news-opt-in-' + str(data['list'])
    page = screen(site, data, fixture)
    assert key in page.forms, 'Missing subscriber confirmation form'
    fields = page.forms[key]
    assert fields['action'] == 'yt_news_opt_in' and fields['step'] == 'review'
    return fields | PROFILE


def post(site, fields, fixture=CORE, uid=1):
    before = len(smtp['captures'](site))
    response = site.request('post', post=fields, early=fixture, uid=uid)
    assert all(v not in str(response.headers) for v in ('@example.org','%40example.org','offline-password'))
    if 'WPMS_ON' in fixture:
        calls = smtp['captures'](site)[before:]
    else:
        calls = json.loads((site.work / 'trial.json').read_text())
    return response, calls


def review(site, data, fixture=CORE, fields=None):
    if fields is None:
        fields = request_form(site, data, fixture)
    reply, calls = post(site, fields, fixture)
    assert reply.status == 200 and not calls, 'Review failed or submitted mail'
    assert data['email'] in reply.body and data['title'] in reply.body
    assert VISITOR + '#' not in reply.body and 'offline-password' not in reply.body
    form = Document(reply.body).forms[APPROVE]
    assert form['step'] == 'send' and form['request'] == fields['request']
    assert form['_wpnonce'] != fields['_wpnonce']
    return form | {'approve': 'yes'}


def message(call):
    if 'wire' in call:
        wire = call['wire']
    else:
        wire = 'To: ' + call['to'] + '\r\nSubject: ' + call['subject'] + '\r\n' + call['headers'] + call['body']
    return trial['BytesParser'](policy=trial['policy'].default.clone(raise_on_defect=True)).parsebytes(wire.encode())


def link(call):
    parts = list(message(call).iter_parts())
    assert [part.get_content_type() for part in parts] == ['text/plain','text/html']
    text, html = [part.get_content() for part in parts]
    urls = re.findall(re.escape(VISITOR) + r'#[A-Za-z0-9_-]{80,384}', text)
    assert len(urls) == 1 and urls[0] in [a.get('href') for a in Document(html).all('a')]
    return urls[0]


def unsubscribe_link(call):
    """Require one identical withdrawal link in both alternatives, without leaking a private URL on failure."""
    parts = list(message(call).iter_parts())
    assert [part.get_content_type() for part in parts] == ['text/plain','text/html']
    text, html = [part.get_content() for part in parts]
    urls = [line.strip() for line in text.splitlines() if UNSUBSCRIBE in line]
    hrefs = [a['href'] for a in Document(html).all('a') if UNSUBSCRIBE in a.get('href','')]
    assert len(urls) == 1 and urls == hrefs
    assert re.fullmatch(re.escape(UNSUBSCRIBE) + r'#[A-Za-z0-9_-]{80,256}',urls[0])
    return urls[0]


def send(site, approved, fixture=CORE):
    reply, calls = post(site, approved, fixture)
    assert reply.status == 303 and param(reply.location, 'optin') == 'accepted', 'Expected one approved handoff'
    call, = calls
    return call


def request_link(site, data):
    return link(send(site, review(site, data)))


def request_unsubscribe_link(site, data):
    return unsubscribe_link(send(site, review(site, data)))
