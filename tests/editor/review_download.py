"""Exercise the private .eml control, keeping the separate mail approval untouched."""
from playwright.sync_api import expect

from audience import Document
from roundtrip import check


def serve_review_file(route, reply, fields):
    assert reply.status == 200 and 'approve' not in fields and 'review_format' not in fields
    headers = {key: reply.headers[key][-1].split(':', 1)[1].strip()
               for key in ('content-type', 'content-disposition', 'cache-control')}
    assert headers['content-type'].startswith('message/rfc822')
    assert 'attachment' in headers['content-disposition'] and 'no-store' in headers['cache-control']
    assert all(fields[key] not in str(reply.headers) for key in ('sender', 'from', 'mailbox', '_wpnonce'))
    return route.fulfill(headers=headers, body=reply.body.encode('ascii'))


def review_download(page, site, mobile, trial, subject, image_alt=None):
    label = ('Dutch mobile' if mobile else 'English desktop') + (' draft' if image_alt else ' mailing')
    values = trial['IDENTITY']
    form = page.locator('#yt-news-review-download')
    approval = page.locator('#yt-news-wordpress-confirm [name=approve]')
    button = form.get_by_role('button', exact=True,
                              name='Testmail downloaden (.eml)' if mobile else 'Download test email (.eml)')
    expect(button).to_be_visible()
    expect(form.locator('[name=approve]')).to_have_count(0)
    expect(form.locator('[name=step]')).to_have_value('download')
    expect(approval).not_to_be_checked()
    send_nonce = page.locator('#yt-news-wordpress-confirm [name=_wpnonce]').input_value()
    assert form.locator('[name=_wpnonce]').input_value() != send_nonce
    before = trial['state'](site)
    url = page.url
    reviewed = Document(page.locator('#yt-news-review-html').get_attribute('srcdoc'))
    plain = page.locator('#yt-news-review-text').text_content()

    requests = []

    def observe(request):
        requests.append((request.method, request.url))

    page.on('request', observe)

    def download():
        with page.expect_download() as event:
            button.tap() if mobile else button.press('Enter')
        item = event.value
        assert item.suggested_filename == 'yt-news-test-preview.eml'
        expect(approval).not_to_be_checked()
        assert approval.evaluate('el => el.required && el.validity.valueMissing') and page.url == url
        assert (site.work / 'trial.json').read_text() == '[]'
        return item.path().read_bytes()

    data = download()
    msg = trial['BytesParser'](policy=trial['policy'].default.clone(raise_on_defect=True)).parsebytes(data)
    check(msg.get_all('To') == [values['mailbox']] and 'Cc' not in msg and 'Bcc' not in msg
          and msg.get_all('Subject') == ['[YT News test] ' + subject]
          and msg.get_all('Reply-To') == [values['from']] and len(msg.get_all('From', [])) == 1
          and len(msg['From'].addresses) == 1 and msg['From'].addresses[0].display_name == values['sender']
          and msg['From'].addresses[0].addr_spec == values['from'] and msg['X-YT-News-Test'] == 'capture-only',
          label + ' downloads the reviewed subject, sender, reply address and single recipient')
    parts = list(msg.iter_parts())
    assert msg.get_content_type() == 'multipart/alternative'
    assert [p.get_content_type() for p in parts] == ['text/plain', 'text/html']
    text, html = [part.get_content() for part in parts]
    original = Document(html)
    # The screen alone substitutes a localized description for each picture.
    expected = reviewed.text
    if image_alt:
        image, = original.all('img')
        assert image['alt'] == image_alt and image['src'].endswith('/garden.png')
        expected = [s for s in expected if not s.endswith(' — ' + image_alt)]
        assert len(expected) == len(reviewed.text) - 1
    check(text.replace('\r\n', '\n') == plain and original.text == expected
          and len(original.all('a')) == len(reviewed.all('a')) and all(a.get('href') for a in original.all('a'))
          and all(values['mailbox'] not in body for body in (text, html)),
          label + ' retains the reviewed text, HTML content, links and original media references')
    after = trial['state'](site)
    repeated = download()
    page.remove_listener('request', observe)
    check(after[0] == before[0] and len(after[1]) == len(before[1]) + 1 and len(after[1][-1]) == 3
          and requests == [('POST', url), ('POST', url)] and repeated == data and trial['state'](site) == after,
          label + ' downloads identical bytes twice for one slot and leaves approval unchecked')
