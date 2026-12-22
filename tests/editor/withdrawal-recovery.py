"""Assisted withdrawal and interrupted writes. Only run with the isolated WordPress harness."""
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path
import shutil
from tempfile import TemporaryDirectory
import time
import re
from runpy import run_path
import sys

from audience import Document, run
from opt_in_site import VISITOR, OptInSite, request_unsubscribe_link, screen, setup, trial
from rehearsal import args
from roundtrip import check

suite = run_path(str(Path(__file__).with_name('withdrawal.py')))
snapshot,review_link,succeeded,page,withdrawals,privacy = (
    suite[key] for key in ('snapshot','review_link','succeeded','page','withdrawals','privacy'))


def race(site, first):
    """Stop one writer after locking the subscriber, then start the second on that same row."""
    data = setup(site)
    proof,token = suite['get_links'](site,data)
    code = suite['opt']['preview'](site,data,proof)
    fields = review_link(site,token) | {'scope':'list'}
    root = run_path(str(Path(__file__).with_name('subscriber-capacity.py')))['rooted']
    with TemporaryDirectory(dir=site.work.parent) as folder, ThreadPoolExecutor(2) as pool:
        other = root(site,folder)
        shutil.copytree(site.work,other.work)
        # Both routes read the subscriber before the list or the previous dispatch.
        pause = r"""
            add_filter('query',static function($sql){
                if(str_contains($sql,'FOR UPDATE') && (str_starts_with($sql,'SELECT id FROM')
                    && str_contains($sql,"kind='dispatch'") || str_starts_with($sql,'SELECT l.title,p.controller'))){
                    touch(H_ROOT.'/tmp/locked');
                    $deadline=hrtime(true)+15000000000;
                    while(!is_file(H_ROOT.'/tmp/release')){
                        if(hrtime(true)>=$deadline) throw new RuntimeException('unlock timeout');
                        usleep(10000);
                    }
                }
                return $sql;
            });
        """
        rival = r"""
            add_filter('query',static function($sql){
                if(str_contains($sql,'FOR UPDATE') && str_contains($sql,'yt_news_subscribers')){
                    touch(H_ROOT.'/tmp/competing');
                }
                return $sql;
            });
        """
        def operation(host,kind,fixture):
            if kind=='withdraw':
                return succeeded(page(host,fields,early=fixture))
            response=host.request('post',VISITOR,uid=0,early=fixture,
                                  post=dict(step='confirm',confirm='yes',token=proof,review=code))
            return 'role="status"' in response.body
        def wait(host,file,future):
            marker=host.work/'tmp'/file
            deadline=time.monotonic()+12
            while not marker.exists() and not future.done() and time.monotonic()<deadline:
                time.sleep(.01)
            assert marker.exists(),file
        second='confirm' if first=='withdraw' else 'withdraw'
        a=pool.submit(operation,site,first,pause)
        try:
            wait(site,'locked',a)
            b=pool.submit(operation,other,second,rival)
            wait(other,'competing',b)
        finally:
            (site.work/'tmp'/'release').touch()
        assert a.result() and b.result()==(second=='withdraw')
    state=snapshot(site,data)
    order=['intent','dispatch']+(['grant'] if first=='confirm' else [])+['withdraw']
    check([row['kind'] for row in state['events']]==order and state['members'][str(data['list'])]=='removed'
          and not state['events'][0]['digest'] and state['inhibited'],
          'Concurrent confirmation and unsubscribe leave the list withdrawn when the first writer is '+first)


def exercise(site):
    data = setup(site)
    who = data['id']
    token = request_unsubscribe_link(site,data).split('#')[1]
    public = review_link(site,token)
    before = snapshot(site,data)
    name = 'yt-news-unsubscribe-'+str(data['list'])
    start = screen(site,data).forms[name]
    assert set(start)=={'subscriber','action','_wpnonce','list'}
    deny = trial['DENY'].replace('CAP','yt_news_review_consent')
    for fields,early in [(start | {'scope':'all'},''),(start | {'_wpnonce':'changed'},''),
                         (start | {'list':'99'},''),(start,deny)]:
        response = site.request('post',post=fields,early=early)
        assert response.status==403 and 'withdrawal' not in Document(response.body).forms
    check(before==snapshot(site,data),'An invalid nonce, changed list, injected choice or missing permission cannot start assistance')
    reply = site.request('post',post=start)
    assert reply.status==200 and 'no-store' in str(reply.headers.get('cache-control'))
    staff = Document(reply.body).forms['withdrawal']
    check(staff['token']!=token and data['email'] not in reply.body and before==snapshot(site,data),
          'The review uses a separate operator credential without exposing the email or changing a subscription')
    for uid,early in [(0,''),(1,deny)]:
        assert not succeeded(page(site,staff | {'scope':'list'},uid=uid,early=early))
    check(before==snapshot(site,data),'Logout or a permission change prevents completion of assisted withdrawal')
    for fragment,label in [("SET state='revoked'","confirmation revocation"),
                           ("SET status='suppressed'","global suppression"),
                           ("SET status='removed'","list removal"),
                           ("'withdraw_all','recorded'","withdrawal recording")]:
        fault = """add_filter('query',static fn($sql)=>
            (str_starts_with($sql,'UPDATE ') || str_starts_with($sql,'INSERT INTO '))
            && str_contains($sql,""" + '"' + fragment + '"' + """)?'SELECT 1 WHERE 0=1':$sql);"""
        result = page(site,public | {'scope':'all'},early=fault)
        check(not succeeded(result) and before==snapshot(site,data),'Rollback after interrupted '+label)
    assert run(site,args(data['list'])+r"""echo json_encode($f->archive_list($args[0])===true);""")
    check(name in screen(site,data).forms and succeeded(page(site,staff | {'scope':'list'},uid=1)),
          'An administrator can still follow a request for an archived list')
    state = snapshot(site,data)
    check(withdrawals(state)==[('withdraw',data['list'])] and state['events'][-1]['actor_id']=='1'
          and state['events'][0]['state']=='revoked' and not state['events'][0]['digest']
          and state['members'][str(data['list'])]=='removed' and 'Unsubscribed' in ''.join(screen(site,data).text),
          'The list withdrawal records who assisted and revokes the outstanding confirmation')
    assert succeeded(page(site,public | {'scope':'all'}))
    final = snapshot(site,data)
    check(final['events'][-1]['actor_id']=='0' and final['status']=='suppressed' and name not in screen(site,data).forms
          and withdrawals(final)==[('withdraw',data['list']),('withdraw_all',0)],
          'The original private link still stops all newsletters and records a separate subscriber decision')
    assert run(site,privacy['PRIVACY']+r"""echo json_encode($privacy->initialize()===true && \YTNews\AuditTrail::initialize($wpdb));""")
    form = lambda op: privacy['form'](site,who,op)
    action = lambda op,**updates: privacy['post'](site,form(op),**updates)
    assert action('create')=='request_created' and action('verify',ack='yes')=='request_verified'
    file = site.request('post',post=form('consume'))
    check(file.status==200 and [e['kind'] for e in file.json['consent_evidence']]==['intent','dispatch','withdraw','withdraw_all']
          and token not in file.body and staff['token'] not in file.body and not re.search('[a-f0-9]{64}',file.body)
          and file.json['delivery_eligible'] is False,
          'A verified export includes both withdrawals without credentials or delivery permission')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv)!=2:
        raise SystemExit('python3 tests/editor/withdrawal-recovery.py CANDIDATE.zip')
    with OptInSite(plugin=sys.argv[1]) as site:
        exercise(site)
    for first in ('confirm','withdraw'):
        with OptInSite(plugin=sys.argv[1]) as site:
            race(site,first)
