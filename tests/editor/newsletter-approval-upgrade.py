"""Approve a selection saved before the separate approval table existed."""
import json
from pathlib import Path
from runpy import run_path
import sys

from audience import Document, VERSION, run
from opt_in_site import OptInSite
from roundtrip import check, replace_existing

review = run_path(str(Path(__file__).with_name('newsletter-approval.py')))
privacy = review['selection']['privacy']


def upgrade(site, archive):
    assert site.request(after=VERSION).body=='0.1.0-alpha.95'
    review['PROFILE'].update(subject='Sun &amp; rain', sender='Rose &amp; Lily')
    data=review['setup'](site)
    before=review['storage'](site)
    replace_existing(site,archive)
    assert site.request(after=VERSION).body=='0.1.0-alpha.108'
    first=Document(review['page'](site,data).body)
    check(review['INIT'] in first.forms and review['APPROVE'] not in first.forms
          and review['storage'](site)==before,
          'An Alpha 95 selection opens for review without changing the saved mailing, permissions or scheduled work')
    text=''.join(first.text)
    check(data['profile']['subject'] in text and data['profile']['sender'] in text,
          'The review displays literal entity text in the saved subject and sender name')
    review['initialize'](site,data)
    result=review['post'](site,review['form'](site,data))
    check(review['posted_to_review'](result,data) and review['receipt'](review['page'](site,data).body,True),
          'The upgraded selection can be approved in place after one-time setup')
    rows=review['approvals'](site)
    review['fixture']['unsubscribe'](site,data['tokens'][0],'all')
    check(review['receipt'](review['page'](site,data).body,False) and rows==review['approvals'](site),
          'An Alpha 95 unsubscribe link still works and makes the approval out of date')
    assert run(site,privacy['PRIVACY']+r"""
        echo json_encode($privacy->initialize()===true && \YTNews\AuditTrail::initialize($wpdb)
            && $s->initialize_markers()===true);
    """)
    person=data['first']
    def action(op,**updates):
        return privacy['post'](site,privacy['form'](site,person['id'],op),**updates)
    assert action('create_erase')=='erase_created' and action('verify_erase',ack='yes')=='erase_verified'
    assert action('apply_erase',ack='yes')=='subscriber_erased'
    response=review['page'](site,data,final=False)
    check(response.status==200 and review['receipt'](response.body,False)
          and rows==review['approvals'](site) and all(person[field] not in json.dumps(rows)+response.body
          for field in ('id','email')) and person['id'] not in json.dumps(review['selection']['rows'](site)),
          'Verified erasure retires the selection and leaves the historical count without the erased identity')


if __name__=='__main__':
    with OptInSite(plugin=sys.argv[2]) as site:
        upgrade(site,sys.argv[1])
