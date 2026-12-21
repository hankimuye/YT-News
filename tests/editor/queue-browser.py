"""Return from an older campaign on desktop Chromium and touch WebKit. Synthetic and offline."""
import os
from pathlib import Path
from runpy import run_path
import sys
from urllib.parse import parse_qs, urlsplit

from playwright.sync_api import expect, sync_playwright

from audience import run, submit
from rehearsal import apply, args, forms, journal, prepare
from roundtrip import check
from worker import WorkerSite


admin = run_path(str(Path(__file__).with_name('rename-browser.py')))


def seed(site):
    campaign = prepare(site)['cases']['bulk'][0]
    site.now = run(site, 'echo json_encode(time()+90);')
    assert submit(site, forms(site, campaign)['init']).status == 303
    assert apply(site, campaign, 'stage', 0) == 'ok'
    # Create a full page newer than the queued campaign, regardless of ID ordering.
    assert run(site, args(campaign) + r"""
        $draft=$c->find($args[0]);
        for($i=0;$i<20;$i++){
            if($c->prepare(wp_generate_uuid4(),(int)$draft['draft_id'],(int)$draft['draft_revision'],
               $draft['artifact_digest'],$draft['route_intent'])!==true)throw new RuntimeException('fixture draft');
        }
        echo json_encode(true);
    """)
    return campaign


def exercise(browser, site, target, touch):
    width = 390 if touch else 1366
    label = 'Touch WebKit' if touch else 'Desktop Chromium'
    context = browser.new_context(viewport={'width':width,'height':844}, is_mobile=touch,
                                  has_touch=touch, service_workers='block')
    context.route('**/*', lambda route: admin['intercept'](site,route))
    page = context.new_page()
    page.set_default_timeout(15000)

    def follow(link):
        link.tap() if touch else link.click()

    page.goto(admin['ADMIN'] + 'campaigns')
    key = 'yt-news-campaign-' + target
    row = page.locator('#' + key)
    expect(row).to_have_count(0)
    follow(page.get_by_role('link', name='Older mailings', exact=True))
    expect(row).to_contain_text('22 remaining')
    listing = page.url
    assert 'older' in parse_qs(urlsplit(listing).query)
    shortcut = row.get_by_role('link', name='Rehearsal queue', exact=True)
    assert shortcut.evaluate("""el => {
        const r=el.getBoundingClientRect();
        return r.left >= 0 && r.right <= window.innerWidth && r.height >= 44;
    }""")
    follow(shortcut)
    expect(page.locator('#yt-news-queue-heading')).to_be_visible()
    expect(page.locator('#yt-news-queue-run')).to_contain_text('up to 20')
    expect(page.locator('#yt-news-queue-run input[name=limit]')).to_have_value('20')
    check(page.url.endswith('#yt-news-queue'), label + ' opens a queue on page two with the displayed limit')
    follow(page.get_by_role('link', name='Refresh status', exact=True))
    follow(page.get_by_role('link', name='Back to saved mailings', exact=True))
    expect(row).to_be_visible()
    check(page.url == listing + '#' + key, label + ' returns to the same row from queue status')
    follow(row.get_by_role('link', name='Open mailing', exact=True))
    name = label + ' issue'
    admin['rename'](page, 'campaign-' + target, name, touch)
    follow(page.get_by_role('link', name='Back to saved mailings', exact=True))
    expect(row.get_by_text(name, exact=True)).to_be_visible()
    check(page.url == listing + '#' + key, label + ' returns to the renamed campaign on page two')
    context.close()


def main():
    if len(sys.argv) != 2 or not __debug__ or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('Use a disposable installation and supply the candidate ZIP')
    with WorkerSite(plugin=sys.argv[1]) as site, sync_playwright() as pw:
        target = seed(site)
        before = journal(site)
        for engine, touch in [(pw.chromium, False), (pw.webkit, True)]:
            browser = engine.launch(executable_path=None if touch else os.getenv('YT_NEWS_CHROMIUM'))
            try:
                exercise(browser, site, target, touch)
            finally:
                browser.close()
        check(journal(site) == before, 'Opening and renaming campaigns never advances a queue')


if __name__ == '__main__':
    main()
