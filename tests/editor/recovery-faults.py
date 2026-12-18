"""Failure injection for the journal and site hold on one disposable WordPress installation."""
import os
import sys

from audience import Document, run, submit
from campaigns import raw, screen as campaign_list
from rename import newsletters
from rehearsal import apply, args, forms, journal, prepare, status
from roundtrip import check
from worker import WorkerSite, settings, tick


KEY = 'yt_news_rehearsal_hold_v1'


def marker(site):
    return run(site, args(KEY) + r"""
        $row=$wpdb->get_row($wpdb->prepare(
            'SELECT option_id,option_name,option_value,autoload FROM %i WHERE option_name=%s',
            $wpdb->options,$args[0]),ARRAY_A);
        if($wpdb->last_error!=='')throw new RuntimeException('fixture option read');
        echo json_encode($row);
    """)


def refuse_write(site, form, verb):
    # Affect only the insert or conditional delete in this admin-post request.
    # The response header confirms that the intended write actually ran.
    response = site.request('post',post=form,early=args(KEY,verb)+r"""
        add_filter('query',static function($sql)use($args){
            global $wpdb;
            [$key,$verb]=$args;
            if(str_starts_with(ltrim($sql),$verb.' `'.$wpdb->options.'` ')
                &&str_contains($sql,"'".$key."'")&&str_contains($sql,' WHERE ')){
                header('X-Recovery-Fault: rejected');
                return $sql.' AND 1=0';
            }
            return $sql;
        });
    """)
    return response.status == 409 and 'x-recovery-fault' in response.headers


def alter_marker(site, saved, missing, restore):
    # Bypass the options cache only on the synthetic site. Restore the same row,
    # including its numeric ID, after each fault to preserve the original pair.
    changed = run(site,args(saved,missing,restore)+r"""
        [$saved,$missing,$restore]=$args;
        $where=['option_name'=>$saved['option_name'],'option_id'=>$saved['option_id']];
        if($missing){
            $n=$restore?$wpdb->insert($wpdb->options,$saved):$wpdb->delete($wpdb->options,$where);
        }else{
            $bad=$saved['option_value'];
            $bad[-1]=$bad[-1]==='0'?'1':'0';
            $n=$wpdb->update($wpdb->options,['option_value'=>$restore?$saved['option_value']:$bad],$where);
        }
        echo json_encode($n===1&&$wpdb->last_error==='');
    """)
    assert changed and (marker(site) == saved) == restore


def orphaned(site, cid):
    # Model a partial restore before this disposable installation has a queue.
    draft = int(raw(site,cid)['draft_id'])
    preview = Document(newsletters(site,draft).body).forms['yt-news-test-capture']
    assert run(site,args(KEY)+r"""
        echo json_encode(add_option($args[0],'orphaned-test-hold','',false));
    """)
    reply = submit(site,preview)
    check(reply.status == 503 and 'content-disposition' not in reply.headers and 'MIME-Version:' not in reply.body
          and run(site,"echo json_encode(get_option('yt_news_test_receipts_v1',false)===false);"),
          'An orphaned hold blocks new test files even when both queue metadata and the table are absent')
    assert run(site,args(KEY)+"echo json_encode(delete_option($args[0]));") and marker(site) is None


def lose_permission(site, form):
    response = site.request('post',post=form,early=args(KEY)+r"""
        add_filter('query',static function($sql)use($args){
            if(str_starts_with($sql,'INSERT INTO ') && str_contains($sql,"'".$args[0]."'")){
                add_filter('map_meta_cap',static fn($caps,$cap)=>$cap==='yt_news_operate_delivery'
                    ?['do_not_allow']:$caps,100,2);
                header('X-Recovery-Revoked: yes');
            }
            return $sql;
        });
    """)
    return response.status == 409 and 'x-recovery-revoked' in response.headers


def exercise(site, cid, other, action):
    form = forms(site,cid)[action]
    competing = forms(site,other)['run']
    before = journal(site)
    original = status(site,cid)
    check(refuse_write(site,form,'INSERT INTO') and marker(site) is None and journal(site) == before
          and status(site,cid) == original and original['capacity'] == 20,
          action+' failed hold insert rolls back the event, counters and site reservation')
    check(lose_permission(site,form) and marker(site) is None and journal(site) == before
          and status(site,cid) == original, action+' lost operator permission before commit rolls both writes back')
    assert submit(site,form).status == 303
    held = journal(site)
    saved = marker(site)
    identity = next(row for row in held if row['request_id'] == form['request_id'])
    units = int(action == 'interrupt')
    check(len(held) == len(before)+1 and int(identity['units']) == units and saved['autoload'] == 'no'
          and saved['option_value'] == '|'.join([cid,identity['request_id'],identity['digest']])
          and status(site,cid)['state'] == 'held', action+' same signed retry commits one matched pair')
    page = Document(campaign_list(site).body)
    check(sum(a.get('href','').endswith('campaign='+cid+'#yt-news-queue') for a in page.all('a')) >= 2
          and 'Review interruption' in page.text, action+' campaign index links directly to the site hold')
    site.now += 120
    release = forms(site,cid)['recover']
    for missing in (False,True):
        alter_marker(site,saved,missing,False)
        try:
            check(submit(site,competing).status == 409 and submit(site,release).status == 409
                  and tick(site)['result'] == 'blocked' and journal(site) == held,
                  action+(' missing' if missing else ' mismatched')+' marker blocks another campaign, release and cron')
        finally:
            alter_marker(site,saved,missing,True)
    check(refuse_write(site,release,'DELETE FROM') and marker(site) == saved and journal(site) == held
          and status(site,cid)['state'] == 'held' and submit(site,competing).status == 409,
          action+' failed marker deletion rolls back the disposition and retains the site hold')
    assert submit(site,release).status == 303
    closed = journal(site)
    state = status(site,cid)
    check(marker(site) is None and len(closed) == len(held)+1 and state['state'] == 'paused'
          and state['uncertain'] == state['attempts'] == units and state['pending'] == 22-units
          and submit(site,release).status == 303 and journal(site) == closed,
          action+' signed recovery retry retires the marker and classifies one position exactly once')
    check(status(site,other)['capacity'] == 20 and status(site,other)['pending'] == 1,
          action+' only a committed recovery restores competing capacity')


def main():
    if not __debug__ or len(sys.argv) != 2 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('Use a disposable database and supply CANDIDATE.zip')
    with WorkerSite(plugin=sys.argv[1],theme='59') as site:
        data = prepare(site)
        cid, other = (data['cases'][name][0] for name in ('bulk','first'))
        site.now = run(site,'echo json_encode(time()+90);')
        orphaned(site,cid)
        check(submit(site,forms(site,cid)['init']).status == 303
              and submit(site,settings(site,cid)['enable']).status == 303 and tick(site)['result'] == 'idle'
              and apply(site,cid,'stage',0) == apply(site,other,'stage',0) == 'ok' and marker(site) is None,
              'Two ordinary queues share one enabled scheduler and no pending marker')
        exercise(site,cid,other,'claim')
        assert submit(site,forms(site,cid)['resume']).status == 303
        exercise(site,cid,other,'interrupt')
        check(tick(site)['result'] == 'processed' and status(site,other)['simulated'] == 1
              and status(site,cid)['state'] == 'paused' and sum(int(row['units']) for row in journal(site)) == 2,
              'Unrelated work can run after recovery and exactly one interrupted attempt stays charged')


if __name__ == '__main__':
    main()
