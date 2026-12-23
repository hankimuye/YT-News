"""Exercise manual and saved group delivery without JavaScript on disposable WordPress with a private recorder."""
import os
from pathlib import Path
from runpy import run_path
import sys

from audience import Document, URL
from opt_in_site import OptInSite
from roundtrip import check

delivery = run_path(str(Path(__file__).with_name('newsletter-group-delivery.py')))
group, reports, guided = (delivery[k] for k in ('group', 'reports', 'guided'))
address, reject, record, usage = (delivery[k] for k in ('address', 'reject', 'record', 'usage'))
RESUME = 'yt-news-review-group-remainder'
SAVED = 'yt-news-prepare-selection-delivery'
ORDER = [22, 4, 17, 1, 7, 11, 6, 20, 2, 14, 8, 21, 12, 9, 3, 10, 5, 16, 19, 13]


def review(site, data, fields, selected, sent):
    """The private page must identify the active batch before anyone can submit it."""
    doc = delivery['advance'](site, data, fields, selected, document=True)
    assert [part for part in doc.text if part in selected] == selected
    assert [li['data-batch'] for li in doc.all('li')] == [
        'accepted' if i < sent else 'now' if i < sent + 5 else 'later' for i in range(len(selected))]
    assert f'Send newsletter to {min(5, len(selected) - sent)} subscribers' in ''.join(doc.text)
    assert set(doc.forms) == {delivery['SEND']}
    box, = [a for a in doc.all('input') if a.get('name') == 'ack']
    assert box['type'] == 'checkbox' and 'required' in box and 'checked' not in box and box['value'] == 'yes'
    form = doc.forms[delivery['SEND']]
    assert form['campaign'] == data['campaign'] and form['digest'] == data['digest']
    assert form['action'] == 'yt_news_send_group' and form['request'] and form['binding'] and form['_wpnonce']
    assert 'emails' not in form and 'email' not in form
    return form


def results(site, data, uri, statuses):
    """Results stay ordered and address-free both on the mailing and in its report."""
    doc = guided['screen'](site, data, uri)
    assert not {SAVED, delivery['START'], delivery['SEND'], guided['START'], guided['SEND']}.intersection(doc.forms)
    html = reports['section'](reports['page'](site), 'ready')
    assert delivery['private'](html, data)
    for page in (doc, Document(html)):
        summary = f"{statuses.count('accepted')} of {len(statuses)} accepted by the mail service"
        assert summary in ''.join(page.text)
        assert [a['data-recipient-status'] for _, a in page.tags if 'data-recipient-status' in a] == statuses
    assert (RESUME in doc.forms) == ('waiting' in statuses)
    return doc.forms.get(RESUME)


def exercise(site, saved):
    data = delivery['approved_list'](site)
    order = list(range(1, 23)) if saved else ORDER
    selected = [address(i) for i in order]
    total = len(selected)
    emails = '\r\n'.join(selected)
    before = delivery['state'](site)
    if saved:
        screen = guided['screen'](site, data, URL + '&campaign=' + data['campaign'])
        chosen = screen.forms[SAVED]
        assert chosen['selection_count'] == '22' and chosen['subscriber_selection'] == data['selection']
        assert not {'email','emails','ack'}.intersection(chosen) and delivery['private'](chosen, data)
        reject(site, data, chosen | {'selection_count':'20'})
        reject(site, data, chosen | {'emails':emails})
    else:
        start = delivery['form'](site, data, approved=True)
        for wrong in ([address(i) for i in range(1, 1002)], selected[:-1] + [selected[0].upper()], selected[:-1] + ['bad']):
            reject(site, data, start | {'emails':'\n'.join(wrong)}, 422)
        reject(site, data, start | {'emails':'\n'.join(selected[:-1] + [address(23)])}, 409)
        chosen = start | {'emails':emails}
    check(delivery['state'](site) == before and not record(site, data) and usage(site)['hour'] == 0,
          'A changed count or supplied addresses cannot override the saved group of 22' if saved else
          'An oversized group, duplicate, malformed or unconfirmed final address cannot start delivery checks')

    fields = delivery['advance'](site, data, chosen)
    assert usage(site)['minute'] == 20 and not record(site, data)
    if saved:
        assert fields['selection_count'] == '22' and len(fields['choice'].split('.')) == 22
    site.now += 60
    form = review(site, data, fields, selected, 0)
    check(usage(site)['hour'] == 22 and not record(site, data),
          f'Two simulation rounds lead to a private review for {total} people with only the first five selected to send')

    calls = []
    for sent in range(0, total, 5):
        if sent:
            site.now += 60
            form = review(site, data, fields, selected, sent)
        prior = record(site, data)
        reject(site, data, {k:v for k,v in form.items() if k != 'ack'})
        reject(site, data, form | {'emails':emails})
        assert record(site, data) == prior and usage(site)['hour'] == 22 + sent
        reply, batch = delivery['post'](site, form, case='existing')
        assert guided['redirected'](reply, data) and not reply.stderr
        end = min(sent + 5, total)
        assert [c['to'] for c in batch] == selected[sent:end], len(batch)
        calls.extend(batch)
        row = record(site, data)
        statuses = ['accepted'] * end + ['waiting'] * (total - end)
        assert row['positions'] == order and row['results'] == statuses
        assert row['request'] == (prior['request'] if prior else form['request'])
        reject(site, data, form, 409)
        if sent:
            reject(site, data, fields, 409)
        fields = results(site, data, reply.location, statuses)
        check(record(site, data) == row and usage(site)['hour'] == 22 + end and not delivery['worker']['events'](site),
              f'Batch {sent // 5 + 1} advances only readers {sent+1} through {end}, refuses replay and schedules no work')

    links = delivery['inspect'](calls, selected)
    check(list(links) == selected and len(links) == total,
          f'Exactly {total} personal messages have unique IDs and disjoint links across batches')
    delivery['history'](site, data, reply.location, form, selected)
    reject(site, data, chosen, 409)
    check(record(site, data) == row and usage(site)['hour'] == 22 + total,
          'The completed mailing stays closed even after a new group request')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/newsletter-group-batches.py CANDIDATE.zip')
    for saved in (False, True):
        with OptInSite(plugin=sys.argv[1]) as site:
            exercise(site, saved)
