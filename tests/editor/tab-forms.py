"""Only isolated WordPress form submissions. Never enable mail, expiry jobs or an external server."""
import re
import sys
from pathlib import Path
from runpy import run_path
from urllib.parse import parse_qs, urlsplit

from harness import Site
from roundtrip import check

shell = run_path(str(Path(__file__).with_name('admin-tabs.py')))
ADMIN = shell['ADMIN']


def exercise(site):
    def page(slug):
        reply = site.request('admin', ADMIN + slug, early=shell['EARLY'], after=shell['SCREEN'])
        assert reply.status == 200
        return reply.body

    def submit(html, action, **values):
        forms = re.findall(r'<form\b[^>]*>(.*?)</form>', html, re.S)
        form, = [f for f in forms if 'name="action" value="' + action + '"' in f]
        nonce, = re.findall('name="_wpnonce" value="([^"]+)"', form)
        reply = site.request('post', post=dict(action=action, _wpnonce=nonce, **values))
        assert reply.status in (302, 303)
        return parse_qs(urlsplit(reply.location).query)

    home = page('yt-news')
    check('yt-news-tools#yt-news-installation' in home and 'name="action" value="yt_news_initialize"' not in home,
          'An uninitialized dashboard points to installation without a second setup form')
    tools = page('yt-news-tools')
    check('id="yt-news-installation" open' in tools and
          submit(tools, 'yt_news_initialize') == {'page': ['yt-news-tools'], 'yt_news_result': ['initialized']},
          'Explicit installation returns to Maintenance')
    check('id="yt-news-installation" open' not in page('yt-news-tools') and
          'yt-news-newsletters&#038;new=1' in page('yt-news'),
          'After installation the dashboard opens the new newsletter form')
    contact = page('yt-news-settings&section=contact')
    check(submit(contact, 'yt_news_save_contact', contact_page='0') ==
          {'page': ['yt-news-settings'], 'section': ['contact'], 'contact_result': ['saved']},
          'Saving a contact page returns to Contact')
    retention = page('yt-news-settings&section=retention')
    for action, result in [('yt_news_retention_policy', 'policy_result'), ('yt_news_expiry_setting', 'expiry_result')]:
        # Incomplete POST exercises the error path without scheduling jobs or deleting anything.
        target = submit(retention, action)
        check(target.get('page') == ['yt-news-settings'] and target.get('section') == ['retention']
              and result in target and target[result][0] not in ('enabled', 'saved'),
              'A rejected ' + action + ' update returns to Retention')
    check('yt-news-delivery-settings' in page('yt-news-settings&section[]=contact'),
          'A malformed settings section falls back to the first authorized panel')


if __name__ == '__main__':
    if len(sys.argv) != 2 or not __debug__:
        raise SystemExit('python3 tests/editor/tab-forms.py CANDIDATE.zip')
    with Site(plugin=sys.argv[1]) as site:
        exercise(site)
