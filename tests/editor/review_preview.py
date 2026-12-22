"""Shared offline browser checks for the one-time email approval page."""
import os
from pathlib import Path

from playwright.sync_api import expect

from roundtrip import check


def review_preview(page, case, mobile, values, copy, image_alt=None):
    device = 'mobile' if mobile else 'desktop'
    label = f'{case} {device}'
    html = page.locator('#yt-news-review-html')
    text = page.locator('#yt-news-review-text')
    radio = page.locator('#yt-news-review-format-html')
    plain = page.locator('#yt-news-review-format-text')
    approval = page.locator('#yt-news-wordpress-confirm [name=approve]')
    required = [copy, values['sender'], values['from']]
    if image_alt:
        required.append(image_alt)

    def fits(element):
        return element.evaluate("""el => {
            const rect = el.getBoundingClientRect();
            return rect.width > 0 && rect.left >= -1 && rect.right <= innerWidth + 1
                && el.scrollWidth <= el.clientWidth + 1
                && document.documentElement.scrollWidth <= innerWidth + 1;
        }""")

    def capture(mode):
        if os.getenv('YTN_SHOTS'):
            directory = Path(os.environ['YTN_SHOTS'])
            directory.mkdir(exist_ok=True, parents=True)
            page.screenshot(path=directory / f'{case}-{device}{mode}.png', full_page=True)

    expect(page.locator('label[for=yt-news-review-format-html]')).to_have_text('HTML')
    expect(page.locator('label[for=yt-news-review-format-text]')).to_have_text(
        'Platte tekst' if mobile and case != 'wp-mail-smtp' else 'Plain text')
    expect(radio).to_be_checked()
    expect(plain).not_to_be_checked()
    expect(html).to_be_visible()
    expect(text).to_be_hidden()
    expect(html).to_have_attribute('sandbox', '')
    expect(html).to_have_attribute('referrerpolicy', 'no-referrer')
    frame = page.frame_locator('#yt-news-review-html')
    body = frame.locator('body')
    expect(body).to_contain_text(copy)
    content = body.inner_text()
    check(fits(html) and fits(body) and all(s in content for s in required)
          and values['mailbox'] not in content and html.get_attribute('title')
          and html.evaluate('el => el.srcdoc.length > 0 && el.contentDocument === null'),
          label + ' opens the isolated HTML copy with the reviewed sender and no horizontal scrolling')
    check(frame.locator('a[aria-disabled=true]').count() >= 2
          and not frame.locator('[href], [src], [srcset], form, script, img, iframe').count()
          and body.evaluate("() => !performance.getEntriesByType('resource').length"),
          label + ' keeps links inactive and loads no images or other resources')
    capture('')

    # Use native radio navigation on desktop and the visible labels on a touch screen.
    for control in [radio, plain]:
        assert control.evaluate('el => el.type === "radio" && !el.form && el.labels.length === 1')
        assert fits(page.locator('label[for="' + control.get_attribute('id') + '"]'))
    if mobile:
        page.locator('label[for=yt-news-review-format-text]').tap()
    else:
        radio.focus()
        radio.press('ArrowRight')
    expect(plain).to_be_checked()
    expect(text).to_be_visible()
    expect(html).to_be_hidden()
    content = text.inner_text()
    check(fits(text) and all(s in content for s in required) and values['mailbox'] not in content
          and not text.locator('a, img, form').count(),
          label + ' shows the matching plain text without active links or horizontal scrolling')
    capture('-text')
    if mobile:
        page.locator('label[for=yt-news-review-format-html]').tap()
    else:
        plain.press('ArrowLeft')
    expect(radio).to_be_checked()
    expect(html).to_be_visible()
    expect(text).to_be_hidden()
    expect(approval).not_to_be_checked()
    check(approval.evaluate('el => el.required && el.validity.valueMissing'),
          label + ' switches back without granting approval')
