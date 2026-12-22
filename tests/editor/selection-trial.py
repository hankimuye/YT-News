"""A saved subscriber selection can be tested and reopened. Disposable WordPress, local recorder only."""
import os
from pathlib import Path
from runpy import run_path
import sys
from urllib.parse import urlencode
from uuid import uuid4

from audience import Document, SERVICE, URL
from opt_in_site import CORE, OptInSite, trial
from roundtrip import check, param

approval = run_path(str(Path(__file__).with_name('newsletter-approval.py')))
SCREEN = SERVICE + r'(new \YTNews\CampaignAdmin($c))->screen();'


def exercise(site):
    data = approval['setup'](site)
    source = {'campaign': data['campaign'], 'subscriber_selection': data['selection'], 'older': data['placeholder']}

    def saved(url):
        assert all(param(url, key) == value for key, value in source.items())
        page = site.request('admin', url.split('#')[0], early=CORE, after=SCREEN)
        assert page.status == 200 and not any(value in page.body for value in approval['private'](data))
        doc = Document(page.body)
        assert any(t.get('id') == 'yt-news-wordpress-trial-panel' and 'open' not in t for t in doc.all('details'))
        assert 'Test email (optional)' in doc.text and 'Review and send' in doc.text
        link, = (a['href'] for a in doc.all('a') if 'data-final-review' in a)
        assert param(link, 'newsletter_review') == '1' and all(param(link, k) == v for k, v in source.items())
        form = doc.forms[trial['FORM']]
        assert source.items() <= form.items() and form['campaign_digest'] and not form.get('mailbox')
        return form | {'mailbox': trial['IDENTITY']['mailbox']}, page.body

    def unchanged():
        (tables, _), scheduled, _ = approval['storage'](site)
        return tables, scheduled

    start, page = saved(URL + '&' + urlencode(source))
    check(page.index('data-final-review') < page.index('ytn-selection-counts'),
          'The optional test opens on demand and the primary review link precedes detailed counts')
    before = unchanged()
    confirm, calls, review = trial['post'](site, start)
    assert not calls and source.items() <= confirm.items()
    doc = Document(review.body)
    cancel, = (a['href'] for a in doc.all('a') if a.get('href', '').endswith('#yt-news-wordpress-trial-panel'))
    fresh, _ = saved(cancel)
    check(fresh['request'] != start['request'] and unchanged() == before,
          'Cancel returns to the same saved selection and page without sending or changing the audience')

    confirm, calls, review = trial['post'](site, fresh)
    assert not calls and source.items() <= confirm.items()
    download = Document(review.body).forms['yt-news-review-download']
    assert source.items() <= download.items()
    for fields in (fresh, download, confirm):
        for changed in (fields | {'subscriber_selection': str(uuid4())},
                        {k: v for k, v in fields.items() if k != 'subscriber_selection'}):
            result, calls, _ = trial['post'](site, changed)
            assert result == 'denied' and not calls
    check(unchanged() == before, 'Review, download and confirmation reject a replaced or omitted selection')

    result, calls, response = trial['post'](site, confirm)
    assert response.status == 303 and response.location.endswith('#yt-news-delivery-result')
    assert result == 'test_accepted' and len(calls) == 1
    call, = calls
    check(call['to'] == start['mailbox'] and call['subject'] == '[YT News test] ' + data['profile']['subject']
          and not any(value in str(call) for value in approval['private'](data)),
          'The local recorder receives exactly one marked test of the saved newsletter at the test address')
    _, body = saved(response.location)
    check('id="yt-news-delivery-result"' in body and unchanged() == before,
          'The result returns to the same selection with Review and send available and no subscriber delivery')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/selection-trial.py CANDIDATE.zip')
    with OptInSite(plugin=sys.argv[1]) as site:
        exercise(site)
