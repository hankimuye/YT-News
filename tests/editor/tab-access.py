"""Verify delegated navigation and WordPress's direct page checks on a disposable site."""
from html.parser import HTMLParser
from pathlib import Path
from runpy import run_path
import sys
from urllib.parse import parse_qs, urlsplit

from harness import Site
from roundtrip import check


shell = run_path(str(Path(__file__).with_name('admin-tabs.py')))
USERS = r"""
    $accounts = [
        'status' => ['yt_news_read_status'],
        'prepare' => ['yt_news_prepare_campaigns'],
        'edit' => ['yt_news_edit_newsletters', 'edit_theme_options'],
        'reports' => ['yt_news_view_activity'],
        'audience' => ['yt_news_manage_audience'],
        'review' => ['yt_news_manage_audience', 'yt_news_review_consent'],
        'setup' => ['manage_options'],
        'reader' => [],
    ];
    $ids = [];
    foreach ($accounts as $name => $caps) {
        $id = wp_insert_user(['user_login' => 'fixture_' . $name,
            'user_pass' => wp_generate_password(), 'role' => 'subscriber',
            'user_email' => $name . '@example.invalid']);
        if (is_wp_error($id)) throw new RuntimeException('Cannot create disposable delegate');
        $user = new WP_User($id);
        foreach ($caps as $cap) $user->add_cap($cap);
        $ids[$name] = $id;
    }
    echo json_encode($ids);
"""


class Links(HTMLParser):
    """Only collect plugin tabs, not links embedded in the rest of wp-admin."""

    def __init__(self, html):
        super().__init__()
        self.group = None
        self.primary, self.secondary, self.current = [], [], []
        self.feed(html)

    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)
        if tag == 'nav':
            classes = attrs.get('class', '').split()
            if 'ytn-tabs' in classes:
                self.group = self.primary
            elif 'ytn-subtabs' in classes:
                self.group = self.secondary
        if tag == 'a' and self.group is not None:
            target = urlsplit(attrs['href'])
            assert target.path == '/wp-admin/admin.php'
            slug, = parse_qs(target.query)['page']
            self.group.append(slug)
            if self.group is self.primary and attrs.get('aria-current') == 'page':
                self.current.append(slug)

    def handle_endtag(self, tag):
        if tag == 'nav':
            self.group = None


def exercise(site):
    ids = site.request(after=USERS).json
    dashboard, drafts, subscribers, lists, reports, settings, tools = shell['TABS']
    campaigns, consent, local = 'yt-news-campaigns', 'yt-news-consent-test', 'yt-news-local-consent'

    def request(role, page):
        return site.request('admin', shell['ADMIN'] + page, uid=ids[role],
                            early=shell['EARLY'], after=shell['SCREEN'])

    def visible(role, page, primary, secondary=()):
        reply = request(role, page)
        links = Links(reply.body)
        check(reply.status == 200 and links.primary == primary and links.current == [page]
              and links.secondary == list(secondary), role + ' sees only permitted tabs on ' + page)
        return reply.body

    def denied(role, page):
        reply = request(role, page)
        check(reply.status == 403 and not Links(reply.body).primary,
              role + ' cannot open ' + page + ' by entering its URL')

    # Core removes the redundant submenu when Dashboard is the only destination.
    visible('status', dashboard, [dashboard])
    denied('status', settings)
    denied('reader', dashboard)
    visible('prepare', campaigns, [dashboard, campaigns])
    denied('prepare', drafts)
    visible('edit', drafts, [dashboard, drafts])
    denied('edit', campaigns)
    visible('reports', reports, [dashboard, reports])
    denied('reports', 'yt-news-diagnostics')
    visible('audience', subscribers, [dashboard, subscribers, lists], [subscribers, 'yt-news-consent'])
    denied('audience', 'yt-news-privacy')
    denied('audience', consent)
    visible('review', consent, [dashboard, subscribers, lists, consent], [consent, local])
    denied('review', tools)
    contact = visible('setup', settings, [dashboard, campaigns, settings, tools])
    check('id="yt-news-contact-page"' in contact and 'id="yt-news-delivery-settings"' not in contact
          and 'name="pending_days"' not in contact, 'Setup alone opens contact settings without mail or retention')
    denied('setup', 'yt-news-diagnostics')
    denied('setup', subscribers)


if __name__ == '__main__':
    if len(sys.argv) != 2 or not __debug__:
        raise SystemExit('python3 tests/editor/tab-access.py CANDIDATE.zip')
    with Site(plugin=sys.argv[1]) as site:
        exercise(site)
