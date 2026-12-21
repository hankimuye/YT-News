"""Verify one WordPress mail capture per signed Settings test, even when its outcome is lost."""
import base64
import json
from pathlib import Path
from runpy import run_path
import sys

HERE = Path(__file__).resolve().parent
inspect_message = run_path(str(HERE / 'wordpress-mail.py'))['inspect_message']
settings = run_path(str(HERE / 'delivery-test.py'))
from audience import Document, run
from harness import Site
from roundtrip import check, param, replace_existing

FIXTURE = (HERE / 'delivery-wordpress-fixture.php').read_text().removeprefix('<?php')
TO = 'settings+reader@example.invalid'


def receipts(site):
    raw = run(site, "echo json_encode(get_option('yt_news_test_receipts_v1', ''));")
    assert '@' not in raw and 'Subject:' not in raw
    return json.loads(raw[65:]) if raw else []


def submit(site, form, case, expected):
    reply = site.request('post', post=form, early=f"define('CAPTURE_CASE','{case}');\n" + FIXTURE)
    assert reply.status == 303 and param(reply.location, 'delivery_result') == expected
    assert TO not in str(reply.headers)
    return reply.json


def exercise(site, case, status, expected):
    page = site.request('admin', settings['PAGE'], after=r'\YTNews\VisitorContact::settings();')
    form = Document(page.body).forms[settings['TEST']] | dict(mailbox=TO)
    before = receipts(site)
    if case == 'overlap':
        check(submit(site, form, 'reserve', 'test_failed') == dict(calls=0, captures=0, write_failed=True)
              and receipts(site) == before, 'A failed reservation reaches no mailer and spends no slot')
    report = submit(site, form, case, expected)
    after = receipts(site)
    check(report['calls'] == 1 and report['status'] == status and report['captures'] == int(status != 'blocked')
          and len(after) == len(before) + 1 and after[-1][0] == form['request'],
          case + ' uses one test slot and invokes the WordPress adapter once')
    if case == 'overlap':
        check(report['overlap'] == 'test_uncertain' and report['envelope'] == [TO]
              and report['sample']['id'] == form['request'] and report['sample']['to'] == TO,
              'Overlapping request sees uncertainty while only the original reaches the nominated mailbox')
        inspect_message(report['sample'], base64.b64decode(report['wire'], validate=True))
    if case == 'write':
        check(report['write_failed'], 'A failed outcome write leaves the successful capture uncertain')
        outcome = settings['PAGE'] + '&delivery_result=test_uncertain'
        notice = site.request('admin', outcome, after=r'\YTNews\VisitorContact::settings();')
        check('YT News will not repeat this request.' in notice.body and TO not in notice.body,
              'The Settings notice reports uncertainty without displaying the mailbox')
    # Remove the fault. The identical form must still return its previous result without invoking mail.
    idle = dict(calls=0, captures=0)
    check(submit(site, form, 'normal', expected) == idle and receipts(site) == after,
          case + ' replay preserves the result, does not call mail and consumes no extra slot')
    if case == 'overlap':
        other = form | dict(mailbox='second@example.invalid')
        check(submit(site, other, 'normal', 'test_stale') == idle and receipts(site) == after,
              'Changing the nominated mailbox cannot reuse a Settings request')


def upgrade(site, candidate):
    def button():
        response = site.request('admin', settings['PAGE'], after=r'\YTNews\VisitorContact::settings();')
        return Document(response.body).forms[settings['TEST']] | dict(mailbox=TO)

    old = button()
    assert param(site.request('post', post=old).location, 'delivery_result') == 'test_wordpress'
    prior = receipts(site)
    assert len(prior) == 1 and len(prior[0]) == 3
    replace_existing(site, candidate)
    idle = dict(calls=0, captures=0)
    check(submit(site, old, 'normal', 'test_stale') == idle and receipts(site) == prior,
          'An earlier local test cannot authorize a capture after upgrade')
    local = button()
    assert param(site.request('post', post=local).location, 'delivery_result') == 'test_wordpress'
    check(submit(site, local, 'normal', 'test_stale') == idle and receipts(site)[:-1] == prior,
          'The new local preparation and isolated capture cannot reuse each other’s request')
    check(submit(site, button(), 'normal', 'test_wordpress')['captures'] == 1 and len(receipts(site)) == 3,
          'Old and new receipts coexist with a fresh capture')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) not in (2, 3):
        raise SystemExit('python3 tests/editor/delivery-wordpress.py CANDIDATE.zip [PRIOR.zip]')
    with Site(plugin=sys.argv[1]) as site:
        exercise(site, 'overlap', 'captured', 'test_wordpress')
        exercise(site, 'lost', 'uncertain', 'test_uncertain')
        exercise(site, 'write', 'captured', 'test_uncertain')
        exercise(site, 'changed', 'blocked', 'test_failed')
    if len(sys.argv) == 3:
        with Site(plugin=sys.argv[2]) as site:
            upgrade(site, sys.argv[1])
