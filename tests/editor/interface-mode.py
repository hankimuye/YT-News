"""Switch the current user's YT News interface on disposable WordPress, with optional Alpha 106 upgrade."""
import os
from pathlib import Path
from runpy import run_path
import sys
from urllib.parse import urlencode

from approval import cron_hooks
from audience import Document, VERSION, run, submit
from campaigns import count, raw, screen
from harness import BASE, Site
from rename import draft_state, newsletters
from roundtrip import check, param, replace_existing

admin = run_path(str(Path(__file__).with_name('admin-tabs.py')))
SETTINGS = admin['ADMIN'] + 'yt-news-settings'
INTERFACE = SETTINGS + '&section=interface'
FORM = 'yt-news-interface-mode'
ACTION = 'yt_news_save_interface'
META = 'yt_news_interface_mode'


def preference(site, uid=1):
    return run(site, r"""
        echo json_encode([\YTNews\InterfaceMode::advanced(),
            get_user_meta(get_current_user_id(), 'yt_news_interface_mode', false)]);
    """, uid)


def panel(site, expected, uid=1):
    page = site.request('admin', INTERFACE, early=admin['EARLY'], after=admin['SCREEN'], uid=uid)
    assert page.status == 200 and not page.location, (uid, page.status)
    doc = Document(page.body)
    form, = [f for f in doc.all('form') if f.get('id') == FORM]
    assert form['method'].lower() == 'post' and form['action'] == BASE + '/wp-admin/admin-post.php'
    choices = [i for i in doc.all('input') if i.get('name') == 'mode']
    assert {i['value'] for i in choices if i['type'] == 'radio'} == {'easy', 'advanced'}
    assert [i['value'] for i in choices if 'checked' in i] == [expected]
    fields = doc.forms[FORM]
    assert set(fields) == {'action', '_wpnonce', 'mode'}
    assert fields['action'] == ACTION and fields['_wpnonce']
    return fields, doc


def save(site, fields, mode, uid=1):
    reply = submit(site, fields | {'mode':mode}, uid)
    assert reply.status == 303 and reply.location == INTERFACE + '&mode_saved=1', (reply.status, reply.location)
    assert preference(site, uid) == [mode == 'advanced', [mode]]


def protected_state(site, draft, campaign):
    options = run(site, r"""
        echo json_encode($wpdb->get_results($wpdb->prepare(
            'SELECT option_name, option_value, autoload FROM %i WHERE option_name LIKE %s ORDER BY option_name',
            $wpdb->options, $wpdb->esc_like('yt_news_').'%'), ARRAY_N));
    """)
    assert options and run(site, r'echo json_encode(get_option(\YTNews\Foundation::STATE)["dispatch_inhibited"]);')
    return options, cron_hooks(site), draft_state(site, draft), raw(site, campaign), count(site)


def actors(site):
    return run(site, r"""
        $ids = [];
        foreach ([
            'author' => ['yt_news_edit_newsletters', 'edit_theme_options'],
            'preparer' => ['yt_news_prepare_campaigns'],
            'reporter' => ['yt_news_view_activity'],
        ] as $name=>$caps) {
            $id = wp_insert_user(['user_login'=>'fixture_'.$name,'user_pass'=>wp_generate_password(),'role'=>'subscriber']);
            if (is_wp_error($id)) throw new RuntimeException('fixture user');
            $user = new WP_User($id);
            foreach ($caps as $cap) $user->add_cap($cap);
            $ids[] = $id;
        }
        echo json_encode($ids);
    """)


def invalid(site, fields, preparer, reporter):
    post = fields | {'mode':'advanced'}
    link = '/wp-admin/admin-post.php?' + urlencode(post)
    assert site.request('post', link).status == 403
    assert submit(site, post, uid=0).status in (400,403)
    assert submit(site, post, uid=preparer).status == 403
    assert submit(site, post, uid=reporter).status in (400,403)
    check(preference(site) == preference(site, preparer) == preference(site, reporter) == [False, []],
          'A link, anonymous visitor, unauthorized reader or different authorized user cannot use the signed action')
    for override in ({'_wpnonce':'wrong'}, {'_wpnonce':['wrong']}, {'user_id':str(preparer)},
                     {'mode':'Advanced'}, {'mode':'unknown'}, {'mode':['advanced']}, {'mode':''}):
        reply = submit(site, post | override)
        assert reply.status == 403 and not reply.location, (override.keys(), reply.status)
    assert submit(site, {k:v for k,v in post.items() if k != 'mode'}).status == 403
    check(preference(site) == preference(site, preparer) == [False, []],
          'Missing or malformed choices, altered nonces and an injected account ID leave both users unchanged')


def failed_write(site, fields):
    deny = """add_filter('update_user_metadata', static fn($result, $uid, $key) =>
        $key === 'yt_news_interface_mode' ? false : $result, 100, 3);"""
    response = site.request('post', post=fields | {'mode':'advanced'}, early=deny)
    assert response.status == 303 and response.location == INTERFACE + '&mode_saved=0'
    failure = site.request('admin', response.location, after=r'\YTNews\VisitorContact::settings();')
    check('role="alert"' in failure.body and preference(site) == [False, []],
          'A blocked preference write shows the failure and keeps Easy mode')


def delegated(site, writer, preparer, reporter):
    settings = r'echo json_encode(array_keys(\YTNews\VisitorContact::sections()));'
    role = r"""
        echo json_encode(array_map('current_user_can', ['manage_options', 'yt_news_edit_newsletters',
            'yt_news_prepare_campaigns', 'yt_news_control_campaigns', 'yt_news_operate_delivery']));
    """
    assert run(site, settings, reporter) == []
    assert site.request('admin', INTERFACE, uid=reporter, after=r'\YTNews\VisitorContact::settings();').status == 403
    check(True, 'A reports-only account cannot open interface settings')
    for uid, name, caps in ((writer, 'writer', [False,True,False,False,False]),
                             (preparer, 'preparer', [False,False,True,False,False])):
        assert run(site, role, uid) == caps and preference(site, uid) == [False, []]
        fields, doc = panel(site, 'easy', uid)
        assert run(site, settings, uid) == ['yt-news-settings&section=interface']
        assert 'yt-news-delivery-settings' not in doc.forms and 'yt-news-contact-page' not in doc.forms
        show = r'\YTNews\VisitorContact::settings();'
        assert FORM in Document(site.request('admin', SETTINGS, uid=uid, after=show).body).forms
        for section in ('contact', 'retention'):
            assert site.request('admin', SETTINGS + '&section=' + section, uid=uid, after=show).status == 403
        save(site, fields, 'advanced', uid)
        panel(site, 'advanced', uid)
        assert run(site, role, uid) == caps
        assert run(site, settings, uid) == ['yt-news-settings&section=interface']
        assert preference(site) == [True, ['advanced']]
        check(True, 'A delegated ' + name + ' can change their view without access to site settings or extra permissions')
    listing = Document(newsletters(site, uid=writer).body)
    check('YOOtheme Pro' in listing.text and '5.0.59' in ''.join(listing.text)
          and not any('data-new-campaign' in a for a in listing.all('a')),
          'An Advanced writer sees the saved builder version without a campaign creation shortcut')
    check(screen(site, uid=writer).status == 403 and newsletters(site, uid=preparer).status == 403,
          'Advanced mode leaves the writer outside campaigns and the preparer outside draft editing')
    fields, _ = panel(site, 'advanced', preparer)
    run(site, r"""
        wp_get_current_user()->remove_cap('yt_news_prepare_campaigns');
        echo json_encode(true);
    """, preparer)
    denied = submit(site, fields | {'mode':'easy'}, preparer)
    check(denied.status in (400,403) and preference(site, preparer)[1] == ['advanced'],
          'Revocation between page load and save blocks an outstanding preference request')


def exercise(site, candidate, upgrade):
    draft, campaign = site.request('admin', after=admin['SEED']).json
    writer, preparer, reporter = actors(site)
    before = protected_state(site, draft, campaign)
    if upgrade:
        assert site.request(after=VERSION).body == '0.1.0-alpha.106'
        replace_existing(site, candidate)
        check(protected_state(site, draft, campaign) == before,
              'Replacing Alpha 106 keeps existing campaign data, options, scheduling and draft revisions')
    assert site.request(after=VERSION).body == '0.1.0-alpha.108'
    fields, _ = panel(site, 'easy')
    listing = Document(newsletters(site).body)
    assert 'YOOtheme Pro' not in listing.text and not any('data-new-campaign' in a for a in listing.all('a'))
    check(preference(site) == [False, []] and count(site) == 1,
          'Easy is selected on first use and viewing Settings creates no preference or extra mailing')
    invalid(site, fields, preparer, reporter)
    failed_write(site, fields)
    save(site, fields, 'advanced')
    fields, _ = panel(site, 'advanced')
    save(site, fields, 'advanced')
    check(preference(site) == [True, ['advanced']] and preference(site, preparer) == [False, []],
          'Advanced persists for this user across requests and saving the same choice is idempotent')
    delegated(site, writer, preparer, reporter)
    advanced = Document(screen(site).body)
    assert any(d.get('id') == 'yt-news-new-campaign' and 'open' in d for d in advanced.all('details'))
    assert any(a.get('href','').endswith('&campaign=' + campaign) for a in advanced.all('a'))
    assert any(a.get('href','').endswith('&draft=' + str(draft)) and 'data-new-campaign' in a
               for a in Document(newsletters(site).body).all('a'))
    check(protected_state(site, draft, campaign) == before,
          'Advanced opens campaign controls and exposes the same original mailing without changing shared data')
    review = Document(screen(site, '&draft=' + str(draft)).body).forms['yt-news-prepare-campaign']
    response = submit(site, review | {'route':'wordpress'})
    second = review['request_id']
    assert response.status == 303 and param(response.location, 'campaign') == second
    new = raw(site, second)
    check(new['artifact_digest'] == before[3]['artifact_digest'] and new['route_intent'] == 'wordpress'
          and count(site) == 2 and raw(site, campaign) == before[3],
          'Only explicit campaign creation adds a new copy of the selected newsletter')
    after = protected_state(site, draft, campaign)
    save(site, fields, 'easy')
    panel(site, 'easy')
    easy = Document(screen(site).body)
    assert all(d.get('id') != 'yt-news-new-campaign' for d in easy.all('details'))
    assert all(screen(site, '&campaign=' + cid).status == 200 for cid in (campaign, second))
    check(preference(site, writer) == [True, ['advanced']] and raw(site, second) == new
          and protected_state(site, draft, campaign) == after,
          'Returning to Easy keeps both mailing links, delivery limits, roles, draft and other users’ choices intact')
    run(site, f"echo json_encode(update_user_meta(get_current_user_id(), '{META}', 'unknown'));")
    panel(site, 'easy')
    check(preference(site) == [False, ['unknown']], 'An unrecognized stored value falls back to Easy without a write')


def first_campaign(site):
    from campaigns import state
    draft = run(site, r"""
        if ($f->initialize() !== true) throw new RuntimeException('fixture setup');
        $draft = \YTNews\NewsletterDrafts::create('First copy', \YTNews\NewsletterLayout::sample('5.0.59'), '5.0.59');
        echo json_encode($draft['id']);
    """)
    fields, _ = panel(site, 'easy')
    save(site, fields, 'advanced')
    assert state(site) == [False, None, True]
    for locale, heading, title in [('', 'Campaigns', 'How do I create a campaign from a newsletter?'),
                                   (admin['DUTCH'], 'Campagnes', 'Hoe maak ik van een nieuwsbrief een campagne?')]:
        help_page = site.request('admin', admin['ADMIN']+'yt-news-help', early=admin['EARLY']+locale, after=admin['SCREEN'])
        assert help_page.status == 200 and title in help_page.body
        link = help_page.body.split('id="ytn-guide-prepare-campaign"', 1)[1].split('</details>', 1)[0]
        assert 'page=yt-news-campaigns' in link and heading in link
    check(state(site) == [False, None, True], 'English and Dutch Advanced Help link to Campaigns without starting setup')
    doc = Document(screen(site, '&draft='+str(draft)).body)
    start = doc.forms['yt-news-initialize-campaigns']
    assert start['draft'] == str(draft) and 'yt-news-prepare-campaign' not in doc.forms
    assert submit(site, start | {'draft':str(int(draft)+1)}).status == 403
    assert submit(site, {k:v for k,v in start.items() if k != 'draft'}).status == 403
    check(state(site) == [False, None, True], 'First setup is bound to the selected draft and rejects changes')
    reply = submit(site, start)
    assert reply.status == 303 and param(reply.location, 'draft') == str(draft)
    review = Document(screen(site, '&draft='+str(draft)).body).forms['yt-news-prepare-campaign']
    check(review['draft'] == str(draft) and count(site) == 0 and state(site)[2] is True,
          'First setup reopens the intended review without creating a campaign or enabling dispatch')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) not in (2,3) or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/interface-mode.py CANDIDATE.zip [ALPHA106.zip]')
    with Site(plugin=sys.argv[-1]) as site:
        exercise(site, sys.argv[1], len(sys.argv) == 3)
    with Site(plugin=sys.argv[1]) as site:
        first_campaign(site)
