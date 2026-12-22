"""Interrupt individual simulated handoffs on disposable WordPress. All mail stays local."""
import json
import os
from pathlib import Path
from runpy import run_path
import sys

from audience import AUDIENCE, run
from opt_in_site import OptInSite, trial
from rehearsal import args
from roundtrip import check

queue = run_path(str(Path(__file__).with_name('newsletter-queue.py')))
messages, approval, fixture = queue['messages'], queue['approval'], queue['fixture']
state = messages['state']
REPORT = '$queue->status($campaign)'
SIMULATE = '$queue->simulate($campaign,$digest,$revision)'
CLOSE = '$queue->closeUncertain($campaign,$digest,$revision)'
SERVICE = messages['SERVICE'] + r"""
    [$campaign,$digest,$revision,$other]=$args;
    $queue=$service->queue();
    $table=$wpdb->prefix.'yt_news_newsletter_queue';
    $bad=str_repeat('0',64);
"""


def interrupt(number, committed=False):
    """Either refuse COMMIT or perform it on the same connection and lose the reply."""
    return r"""
        $commits=0;
        $lost=false;
        add_filter('query',static function ($sql) use ($wpdb,&$commits,&$lost) {
            if ($lost || trim($sql)!=='COMMIT' || ++$commits!==NUMBER) return $sql;
            $lost=true;
            if (DURABLE && $wpdb->query('COMMIT')===false) throw new RuntimeException('fixture commit');
            return '';
        });
    """.replace('NUMBER', str(number)).replace('DURABLE', 'true' if committed else 'false')


def counts(status, held, simulated, uncertain, closed):
    return (status['count']==held+simulated+uncertain+closed==2 and status['skipped']==0
            and status['held']==held and status['simulated']==simulated
            and status.get('uncertain',0)==uncertain and status.get('closed',0)==closed
            and status.get('attempted',0)==simulated+uncertain+closed)


def exercise(site):
    data=approval['setup'](site)
    data['tokens'].append(fixture['confirm'](site,data['fresh']))
    data['selection']=approval['save'](site,data['campaign'],data['lists'],expected=2)
    queue['approve'](site,data)
    assert queue['call'](site,data,'initialize') and queue['call'](site,data,'prepare')

    def request(expression, revision='', early='', before=''):
        values=args(data['campaign'],data['digest'],revision,data['placeholder'])
        php=AUDIENCE+values+SERVICE+before+'echo json_encode('+expression+',JSON_THROW_ON_ERROR);'
        reply=site.request('admin',early=messages['CORE']+early,after=php)
        assert reply.status==200 and not reply.location and not reply.stderr
        assert (site.work/'approval-trial.json').read_text()=='[]', 'Mail attempted during recovery'
        return reply.json

    def evidence():
        rows=request(r"""$wpdb->get_results($wpdb->prepare(
            'SELECT * FROM %i WHERE campaign_id=%s AND ordinal>1000 ORDER BY ordinal',$table,$campaign
        ),ARRAY_A)""")
        return {int(row['ordinal']):row for row in rows}

    initial=request(REPORT)
    first=initial['revision']
    baseline=state(site)
    options=messages['option_proof'](site,exclude_budget=True)
    budget=r'\YTNews\DeliveryBudget::status($wpdb)'
    start=request(budget)
    assert counts(initial,2,0,0,0) and evidence()=={}
    check(request(CLOSE,first) is False
          and request(f'[{SIMULATE},$lost]',first,before=interrupt(1))==[False,True]
          and request(REPORT)==initial and state(site)==baseline and request(budget)==start,
          'Refusing the intent commit leaves both readers untouched and no attempt to close')

    # One intent reached disk. The simulated result was written but its transaction failed.
    assert request(f'[{SIMULATE},$lost]',first,before=interrupt(2))==[False,True]
    unresolved=request(REPORT)
    second=unresolved['revision']
    logged=evidence()
    one=request(budget)
    check(counts(unresolved,1,0,1,0) and second!=first and set(logged)=={1001}
          and one['hour']==start['hour']+1,
          'A lost result leaves one durable intent unresolved and the next reader waiting')
    frozen=state(site)
    check(request(SIMULATE,first) is False and request(SIMULATE,second) is False
          and request(CLOSE,first) is False and state(site)==frozen,
          'Neither a replay nor a fresh batch can bypass an unresolved attempt')
    for cap in (*approval['CAPS'],'yt_news_operate_delivery'):
        assert request(CLOSE,second,trial['DENY'].replace('CAP',cap)) is False, cap
    check(request(CLOSE,second,trial['HOLD']) is False and state(site)==frozen,
          'Recovery needs all newsletter permissions, operator access and an open restore guard')
    check(request(r"""[
        $queue->closeUncertain($other,$digest,$revision),
        $queue->closeUncertain($campaign,$bad,$revision),
        $queue->closeUncertain($campaign,$digest,$bad),
        $queue->closeUncertain($campaign,$digest,'')
    ]""",second)==[False]*4 and state(site)==frozen,
          'Recovery is bound to the exact mailing, approval and queue revision')

    # Change just the fixture intent. No other request can repair it by rewriting the history.
    row=logged[1001]
    assert request('$wpdb->update($table,["seal"=>$bad],["ordinal"=>1001])')==1
    try:
        damaged=state(site)
        check(request(REPORT) is False and request(CLOSE,second) is False
              and request(SIMULATE,second) is False and state(site)==damaged,
              'A damaged intent blocks status, recovery and further progress')
    finally:
        assert request('$wpdb->update($table,["seal"=>$args[0]],["ordinal"=>1001])',
                       before=args(row['seal']))==1
    check(request(f'[{CLOSE},$lost]',second,before=interrupt(1))==[False,True]
          and request(REPORT)==unresolved and state(site)==frozen,
          'An interrupted closure preserves the original unresolved attempt')

    site.now+=1
    assert request(CLOSE,second) is True
    closed=request(REPORT)
    third=closed['revision']
    history=evidence()
    check(counts(closed,1,0,0,1) and third!=second and history[1001]==row and 2001 in history
          and request(budget)['hour']==one['hour'],
          'Closure appends a result without replacing the intent or counting it as simulated')
    frozen=state(site)
    check(request(CLOSE,second) is False and request(CLOSE,third) is False
          and request(SIMULATE,second) is False and state(site)==frozen,
          'Duplicate recovery and a batch opened before closure cannot touch the waiting reader')

    # The second reader's result really commits, but WordPress is told it failed.
    site.now+=1
    assert request(f'[{SIMULATE},$lost]',third,before=interrupt(2,committed=True))[1] is True
    final=request(REPORT)
    all_rows=evidence()
    check(counts(final,0,1,0,1) and final['revision']!=third and set(all_rows)=={1001,1002,2001,2002}
          and all(all_rows[k]==v for k,v in history.items()),
          'A lost acknowledgement after commit preserves both outcomes and never reopens the first reader')
    frozen=state(site)
    check(all(request(action,revision) is False for action in (SIMULATE,CLOSE)
              for revision in (third,final['revision'])) and state(site)==frozen,
          'Neither an old form nor the latest revision can repeat a recorded attempt')
    private=approval['private'](data)+list(approval['PROFILE'].values())+['yt_news_unsubscribe','<html']
    check(not any(item in json.dumps([all_rows,final]) for item in private)
          and baseline[0][1:]==frozen[0][1:] and options==messages['option_proof'](site,exclude_budget=True)
          and request(budget)['hour']==start['hour']+2,
          'The evidence contains no addresses, personal links or messages and schedules no mail')
    assert request('$wpdb->delete($table,["ordinal"=>2002])')==1
    damaged=state(site)
    check(request(REPORT) is False and request(SIMULATE,third) is False
          and request(CLOSE,final['revision']) is False and state(site)==damaged,
          'Deleting a recorded outcome cannot turn a completed attempt into a new opportunity')


def withdraw_in_gap(site):
    """The WordPress filter stands in for a grant change after the intent was committed."""
    data=approval['setup'](site)
    queue['approve'](site,data)
    assert queue['call'](site,data,'initialize') and queue['call'](site,data,'prepare')
    initial=queue['call'](site,data,'status')
    args1=args(data['campaign'],data['digest'],initial['revision'],data['placeholder'])
    before=state(site)
    usage=r'echo json_encode(\YTNews\DeliveryBudget::status($wpdb));'
    used=run(site,usage)['hour']
    change=args(data['first']['id']).replace('$args','$member')+r"""
        add_filter('query',static function ($sql) use ($wpdb,$member) {
            static $starts=0;
            if (trim($sql)==='START TRANSACTION' && ++$starts===2) {
                $where=['subscriber_id'=>$member[0]];
                $n=$wpdb->update($wpdb->prefix.'yt_news_memberships',['status'=>'removed'],$where);
                if ($n!==2) throw new RuntimeException('fixture withdrawal');
                touch(H_ROOT.'/tmp/after-intent');
            }
            return $sql;
        });
    """
    php=AUDIENCE+args1+SERVICE+change+'echo json_encode('+SIMULATE+',JSON_THROW_ON_ERROR);'
    reply=site.request('admin',early=messages['CORE'],after=php)
    assert reply.status==200 and reply.json is True and not reply.stderr and (site.work/'tmp'/'after-intent').exists()
    status=queue['call'](site,data,'status')
    rows=queue['entries'](site,data)
    check(status['held']==status['simulated']==status['uncertain']==status['closed']==0
          and status['attempted']==status['skipped']==1
          and [row['state'] for row in rows]==['paused','skipped','intent','cancelled']
          and [int(row['scope_mask']) for row in rows]==[0,0,3,0]
          and state(site)[0][1:]==before[0][1:] and run(site,usage)['hour']==used+1,
          'Withdrawal after durable intent cancels the private copy and keeps the evidence and charged attempt')
    assert queue['call'](site,data,'check')
    check(queue['entries'](site,data)[1:]==rows[1:],
          'A later consent review cannot erase the recorded cancellation')


if __name__=='__main__':
    if not __debug__ or len(sys.argv)!=2 or os.getenv('YT_NEWS_DISPOSABLE')!='yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/newsletter-attempts.py CANDIDATE.zip')
    with OptInSite(plugin=sys.argv[1]) as site:
        exercise(site)
    with OptInSite(plugin=sys.argv[1]) as site:
        withdraw_in_gap(site)
