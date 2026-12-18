"""Commit a local withdrawal between a queue's site checks and its first membership lock."""
import json
import os
import sys

from audience import VERSION, run, submit
from rehearsal import apply, args, forms, journal, prepare, status
from roundtrip import check
from worker import WorkerSite


def withdraw_before_lock(site, form, subject, scope):
    # The query filter runs immediately before MySQL executes the locking read.
    # All work on behalf of the withdrawing administrator, including option
    # reads by WordPress, must use the separate session to avoid creating a
    # read view on the queue connection from inside our own test.
    return site.request('post', post=form, early=args(subject,scope) + r"""
        add_action('admin_init',static function()use($args){
            global $wpdb;
            [$id,$list]=$args;
            $peer=new wpdb(DB_USER,DB_PASSWORD,DB_NAME,DB_HOST);
            $peer->set_prefix($wpdb->prefix);
            $peer->suppress_errors(true);
            if($peer->get_var('SELECT CONNECTION_ID()')===$wpdb->get_var('SELECT CONNECTION_ID()')
               ||$peer->query('SET SESSION innodb_lock_wait_timeout=1')===false){
                throw new RuntimeException('separate fixture session required');
            }
            $hit=false;
            add_filter('query',static function($sql)use($peer,$id,$list,&$hit){
                global $wpdb;
                if($hit||!str_contains($sql,$wpdb->prefix.'yt_news_memberships')
                       ||!str_contains($sql,'FOR UPDATE'))return $sql;
                $hit=true;
                $primary=$wpdb;
                $wpdb=$peer;
                try{
                    $sub=new \YTNews\Subscribers($peer,new \YTNews\Foundation($peer));
                    $local=new \YTNews\LocalConsent($peer,$sub,new \YTNews\PurposeImport($peer,$sub));
                    $result=$list ? $local->action('withdraw',$id,$list,1)
                                  : $local->action('withdraw_all',$id,0,0);
                    if(is_wp_error($result)||$result['state']!=='withdrawn'){
                        throw new RuntimeException('fixture withdrawal failed');
                    }
                    header('X-Withdrawal-Committed: yes');
                }finally{
                    $wpdb=$primary;
                    $peer->close();
                }
                return $sql;
            },5);
        });
    """)


def exercise(site, data, name, operation, all_lists, baseline):
    cid = data['cases'][name][0]
    member = data['subjects'][name]
    scope = 0 if all_lists else data['lists'][name]
    check(apply(site,cid,'stage',0)=='ok' and status(site,cid)['pending']==1,
          operation+' starts with one approved eligible recipient')
    form = forms(site,cid)[operation]
    response = withdraw_before_lock(site,form,member,scope)
    check(response.status==303 and 'x-withdrawal-committed' in response.headers
          and run(site,args(member,scope)+r"""
            [$id,$list]=$args;
            echo json_encode((int)$wpdb->get_var($wpdb->prepare(
                'SELECT COUNT(*) FROM %i WHERE subscriber_id=%s AND list_id=%d AND kind=%s',
                $wpdb->prefix.'yt_news_local_consent',$id,$list,$list?'withdraw':'withdraw_all'))===1);
          """),operation+' observes a separately committed withdrawal immediately before locking')
    state = status(site,cid)
    events = [r for r in journal(site) if r['campaign_id']==cid]
    check([r['action'] for r in events]==['stage',operation] and events[1]['request_id']==form['request_id'],
          operation+' records exactly one decision for the signed request')
    flag = json.loads(events[1]['payload'])['mask']
    if baseline:
        check(flag=='1' and events[1]['units']=='1' and state['simulated']==1 and state['excluded']==0,
              'Reproduce alpha.58 counting the withdrawn position as simulated')
        return
    check(flag=='0' and events[1]['units']=='0' and state['state']=='complete' and state['excluded']==1
          and state['attempts']==state['simulated']==state['uncertain']==0 and state['recovery_kind'] is None,
          operation+' excludes the withdrawn position without an attempt, charge or recovery hold')


def main():
    if len(sys.argv) not in (2,3) or not __debug__ or os.getenv('YT_NEWS_DISPOSABLE')!='yes':
        raise SystemExit('Supply CANDIDATE.zip [ALPHA58.zip] on a disposable database')
    if len(sys.argv)==3:
        with WorkerSite(plugin=sys.argv[2],theme='59') as site:
            assert site.request('admin',after=VERSION).body=='0.1.0-alpha.58'
            data=prepare(site)
            assert submit(site,forms(site,data['cases']['first'][0])['init']).status==303
            exercise(site,data,'first','run',False,True)
    with WorkerSite(plugin=sys.argv[1],theme='59') as site:
        data=prepare(site)
        assert submit(site,forms(site,data['cases']['first'][0])['init']).status==303
        exercise(site,data,'first','run',False,False)
        exercise(site,data,'expand','claim',True,False)
        exercise(site,data,'withdraw','interrupt',False,False)


if __name__=='__main__':
    main()
