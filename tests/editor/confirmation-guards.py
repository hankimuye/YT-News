"""M03. Exercise the confirmation download inside a disposable campaign rehearsal."""
import json
import os
from pathlib import Path
from runpy import run_path
import sys

visitor = run_path(str(Path(__file__).with_name('confirmation-lifecycle.py')))
newsletter = run_path(str(Path(__file__).with_name('test-capture.py')))

from audience import run, submit
from campaigns import raw
from fairness import opportunity
from rehearsal import apply, forms, journal, prepare, status
from roundtrip import check
from worker import WorkerSite, settings, tick


def main():
    if len(sys.argv) != 2 or not __debug__ or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('Use an isolated database and supply the candidate ZIP')
    with WorkerSite(plugin=sys.argv[1], theme='59') as site:
        data = prepare(site)
        bulk = data['cases']['bulk'][0]
        draft = int(raw(site, bulk)['draft_id'])
        site.now = run(site, 'echo json_encode(time()+90);')
        check(submit(site, forms(site,bulk)['init']).status == 303
              and submit(site, settings(site,bulk)['enable']).status == 303
              and tick(site)['result'] == 'idle' and apply(site,bulk,'stage',0) == 'ok',
              'Prepare the opted-in worker with 22 pending recipients')
        site.now += 45
        case = (data['subjects']['zero'], data['lists']['zero'])
        form = visitor['issue'](site, case).forms[visitor['FORM']]
        before = visitor['state'](site)
        rows = journal(site)
        def denied(response, code, label):
            check(response.status == code and 'content-disposition' not in response.headers
                  and all(value not in response.body + str(response.headers)
                          for value in [form['token'], form['binding'], 'approval-zero@example.invalid', 'MIME-Version:']),
                  label)
        denied(site.request('post',uri='/wp-admin/admin-post.php?action='+form['action']),403,'GET cannot capture')
        for name in ('token','binding','request','issued','_wpnonce'):
            denied(submit(site,{**form,name:form[name]+'0'}),403,'Reject changed '+name)
        denied(submit(site,{**form,'to':'elsewhere@example.invalid'}),403,'No alternate mailbox field')
        denied(submit(site,{k:v for k,v in form.items() if k!='token'}),403,'Require the original token')
        for cap in ('yt_news_setup_site','yt_news_review_consent','yt_news_test_transport'):
            remove = "add_filter('map_meta_cap',static fn($caps,$cap)=>$cap==='" + cap + "'?['do_not_allow']:$caps,100,2);"
            denied(site.request('post',post=form,early=remove),403,'Recheck '+cap+' on download')
        denied(site.request('post',post=form,early=newsletter['BUSY']),503,'Withhold attachment during competing site lock')
        failed = site.request('post',post=form,early=r"""
            add_filter('query',static function($sql){
                if(str_starts_with($sql,'INSERT INTO ') && str_contains($sql,"'yt_news_test_receipts_v1'")){
                    return $sql.' AND 0=1';
                }
                return $sql;
            });
        """)
        denied(failed,503,'Withhold attachment after a failed receipt write')
        check(before == visitor['state'](site) and journal(site) == rows and status(site,bulk)['capacity'] == 20,
              'Refusals preserve consent, receipt, queue and budget state')
        first = submit(site,form)
        stored = newsletter['receipts'](site)
        check(first.status == 200 and 'content-disposition' in first.headers
              and status(site,bulk)['capacity'] == 19, 'Retry the original form after rollback')
        records = json.loads(stored['option_value'][65:])
        check(stored['autoload'] == 'no' and len(records) == 1 and len(records[0]) == 3
              and records[0][:2] == [form['request'],site.now] and len(records[0][2]) == 64
              and all(value not in stored['option_value'] for value in
                      ('approval-zero','@example.invalid',form['token'],form['binding'],case[0],form['_wpnonce'])),
              'Receipt holds an opaque request, time and digest without mailbox or credentials')
        check(all(submit(site,newsletter['opening'](site,draft)).status == 200 for _ in range(4))
              and status(site,bulk)['capacity'] == 15, 'Four newsletter downloads share the same test allowance')
        denied(submit(site,newsletter['opening'](site,draft)),429,'Reject a sixth local test in one minute')
        check(submit(site,form).body == first.body and status(site,bulk)['capacity'] == 15
              and before[:3] == visitor['state'](site)[:3] and rows == journal(site),
              'Identical confirmation replay at capacity costs nothing and leaves consent and queue untouched')
        opportunity(site,{bulk:15},seconds=15)
        check(status(site,bulk)['pending'] == 7 and submit(site,form).body == first.body,
              'A full campaign minute retains the private replay and seven pending positions')


if __name__ == '__main__':
    main()
