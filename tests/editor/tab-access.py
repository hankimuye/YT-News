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
        'privacy' => ['yt_news_manage_audience', 'yt_news_manage_privacy'],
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
    dashboard, drafts, subscribers, lists, reports, settings, tools, help_tab = shell['TABS']
    campaigns, consent, local = 'yt-news-campaigns', 'yt-news-consent-test', 'yt-news-local-consent'

    def request(role, page):
        return site.request('admin', shell['ADMIN'] + page, uid=ids[role],
                            early=shell['EARLY'], after=shell['SCREEN'])

    def visible(role, page, primary, secondary=()):
        reply = request(role, page)
        links = Links(reply.body)
        check(reply.status == 200 and links.primary == primary + [help_tab] and links.current == [page]
              and links.secondary == list(secondary), role + ' sees only permitted tabs on ' + page)
        return reply.body

    def denied(role, page):
        reply = request(role, page)
        check(reply.status == 403 and not Links(reply.body).primary,
              role + ' cannot open ' + page + ' by entering its URL')

    # A user with status access gets the dashboard and general help only.
    visible('status', dashboard, [dashboard])
    denied('status', settings)
    denied('reader', dashboard)
    denied('reader', help_tab)
    help_html = visible('status', help_tab, [dashboard])
    check('ytn-article' in help_html and 'page=yt-news-settings' not in help_html
          and 'page=yt-news-subscribers' not in help_html and 'page=yt-news-tools' not in help_html,
          'Status-only help contains no links to restricted areas')
    visible('prepare', campaigns, [dashboard, campaigns])
    prep_help = visible('prepare', help_tab, [dashboard, campaigns])
    check('ytn-guide-prepare-campaign' in prep_help and 'ytn-guide-approve-campaign' not in prep_help
          and 'ytn-guide-send-campaign' not in prep_help
          and 'ytn-guide-automatic' not in prep_help and 'ytn-guide-run-rehearsal' not in prep_help,
          'Preparation-only help omits approvals, operation and scheduling')
    denied('prepare', drafts)
    visible('edit', drafts, [dashboard, drafts])
    denied('edit', campaigns)
    visible('reports', reports, [dashboard, reports])
    denied('reports', 'yt-news-diagnostics')
    visible('audience', subscribers, [dashboard, subscribers, lists], [subscribers, 'yt-news-consent'])
    denied('audience', 'yt-news-privacy')
    denied('audience', consent)
    audience_help = visible('audience', help_tab, [dashboard, subscribers, lists])
    privacy_help = visible('privacy', help_tab, [dashboard, subscribers, lists])
    check('ytn-guide-export-or-correct' in privacy_help and 'ytn-guide-erase-subscriber' in privacy_help
          and 'ytn-guide-journal' not in privacy_help and 'ytn-guide-export-or-correct' not in audience_help
          and 'ytn-guide-erase-subscriber' not in audience_help,
          'Privacy staff can find request guides without needing site setup permissions')
    visible('review', consent, [dashboard, subscribers, lists, consent], [consent, local])
    denied('review', tools)
    contact = visible('setup', settings, [dashboard, campaigns, settings, tools])
    check('id="yt-news-contact-page"' in contact and 'id="yt-news-delivery-settings"' not in contact
          and 'name="pending_days"' not in contact, 'Setup alone opens contact settings without mail or retention')
    setup_help = visible('setup', help_tab, [dashboard, campaigns, settings, tools])
    check('ytn-guide-contact' in setup_help and 'section=contact' in setup_help
          and 'ytn-guide-existing-mail' not in setup_help and 'ytn-guide-send-sample' not in setup_help
          and 'ytn-guide-retention' not in setup_help, 'Setup-only help links directly to the permitted contact panel')
    denied('setup', 'yt-news-diagnostics')
    denied('setup', subscribers)


if __name__ == '__main__':
    if len(sys.argv) != 2 or not __debug__:
        raise SystemExit('python3 tests/editor/tab-access.py CANDIDATE.zip')
    with Site(plugin=sys.argv[1]) as site:
        exercise(site)
