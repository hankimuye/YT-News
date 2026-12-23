"""Bounded report reads over synthetic delivery records in disposable WordPress. No transport calls."""
import os
from pathlib import Path
from runpy import run_path
import sys
from uuid import uuid4

from audience import AUDIENCE, run
from opt_in_site import OptInSite
from rehearsal import args
from roundtrip import check

single = run_path(str(Path(__file__).with_name('newsletter-single.py')))
OUTCOMES = ['accepted', 'pending', 'stopped', 'blocked', 'uncertain', 'rejected']
HISTORY = r'$history=\YTNews\NewsletterDeliveryHistory::class;'


def seed(site):
    # Only the source mailing goes through the full approval workflow. Build the history
    # snapshots with the plugin's own writers for the two signed fixture payloads.
    original = single['setup'](site, 1)['campaign']
    ids, revision, title, start = run(site, args(original, OUTCOMES, single['PREFIX']) + r"""
        [$original,$outcomes,$prefix]=$args;
        $campaigns=$wpdb->prefix.'yt_news_campaigns';
        $approvals=$wpdb->prefix.'yt_news_newsletter_approvals';
        $campaign=$wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id=%s",$campaigns,$original),ARRAY_A);
        $approval=(new \YTNews\NewsletterApprovals($wpdb,$c,$a))->history($original);
        if (!$campaign || !$approval) throw new RuntimeException('source missing');
        $fingerprint=new ReflectionMethod(\YTNews\NewsletterApprovals::class,'fingerprint');
        $seal=new ReflectionMethod(\YTNews\NewsletterSingleRecord::class,'seal');
        $start=\YTNews\time()-120;
        $ids=[];
        for ($i=0;$i<20;$i++) {
            $cid=$ids[]=$campaign['id']=$approval['campaign']=wp_generate_uuid4();
            $approval['subscriber_selection']=wp_generate_uuid4();
            $approval['request_id']=wp_generate_uuid4();
            $campaign['route_intent']=$i%2 ? 'smtp' : 'wordpress';
            $payload=\YTNews\CampaignAudiencePlan::encode($approval+['seal'=>$fingerprint->invoke(null,$approval)]);
            $row=['campaign_id'=>$cid,'snapshot_id'=>$approval['subscriber_selection'],'request_id'=>$approval['request_id'],
                'actor_id'=>$approval['actor'],'approved_at'=>$approval['date'],'digest'=>hash('sha256',$payload),'payload'=>$payload];
            $status=$outcomes[$i%count($outcomes)];
            // Repeated timestamps make ordering by start time alone insufficient.
            $at=$start+intdiv($i,3);
            $intent=['request'=>wp_generate_uuid4(),'position'=>1,'actor'=>1,'started'=>$at,
                'status'=>$status,'finished'=>$status==='pending' ? 0 : $at+1];
            $option=['option_name'=>$prefix.$cid,'autoload'=>'no','option_value'=>$seal->invoke(null,$wpdb,$approval,$intent)];
            if ($wpdb->insert($campaigns,$campaign)!==1 || $wpdb->insert($approvals,$row)!==1
                || $wpdb->insert($wpdb->options,$option)!==1) throw new RuntimeException('history fixture failed');
        }
        if (\YTNews\RecordNames::rename('campaign',$cid,'initial','Private issue 20')!=='saved')
            throw new RuntimeException('fixture name');
        echo json_encode([$ids,$approval['revision'],$campaign['subject'],$start]);
    """)
    expected = {}
    for i, cid in enumerate(ids):
        status = OUTCOMES[i % len(OUTCOMES)]
        expected[cid] = dict(status=status, route='smtp' if i % 2 else 'wordpress', revision=revision,
                             name='Private issue 20' if i == 19 else title,
                             started=start+i//3, finished=0 if status == 'pending' else start+i//3+1)
    return original, ids, expected


def exercise(site):
    original, ids, expected = seed(site)
    before = single['state'](site)
    recent, selected, small, large, reads = run(site, HISTORY + args(ids) + r"""
        $ids=$args[0];
        $writes=0;
        add_filter('query',static function($sql) use (&$writes) {
            if (preg_match('/^\s*(INSERT|UPDATE|REPLACE|DELETE|ALTER|DROP|CREATE)\b/i',$sql)) $writes++;
            return $sql;
        });
        $last=$history::recent($wpdb);
        $mark=get_num_queries();
        $one=$history::forCampaigns($wpdb,[$ids[0]]);
        $small=get_num_queries()-$mark;
        $mark=get_num_queries();
        $all=$history::forCampaigns($wpdb,$ids);
        $large=get_num_queries()-$mark;
        echo json_encode([$last,$all,$small,$large,$writes===0 && isset($one[$ids[0]])]);
    """)
    assert isinstance(recent, dict) and isinstance(selected, dict)
    check(list(recent) == ids[::-1][:10] and all(row == expected[cid] for cid, row in recent.items()),
          'The latest ten attempts retain insertion order across tied times and include the current private name')
    check(selected == expected,
          'The 20-row selection covers all six statuses, both routes and only permitted summary fields')
    check(reads and large <= small+1 and single['state'](site) == before,
          f'Report reads make no writes and use bounded query counts ({small} for one row and {large} for twenty)')
    out = run(site, HISTORY + args(ids, original, str(uuid4())) + r"""
        [$ids,$original,$missing]=$args;
        echo json_encode([$history::forCampaigns($wpdb,[$original,$ids[3],$missing]),
            $history::forCampaigns($wpdb,[...$ids,$missing]),
            $history::forCampaigns($wpdb,['bad']),
            $history::forCampaigns($wpdb,[[$ids[0]]]),
            $history::forCampaigns($wpdb,[$ids[0],$ids[0]])]);
    """)
    check(out == [{ids[3]:expected[ids[3]]}, False, False, False, False],
          'An unattempted approval is omitted and oversize, malformed or duplicated lookup keys are rejected')
    lookup = HISTORY + args(ids[0]) + r"""
        echo json_encode([$history::recent($wpdb),$history::forCampaigns($wpdb,$args)]);
    """
    check(site.request('admin', early="define('YT_NEWS_RESTORE_HOLD',true);",
                       after=AUDIENCE+lookup).json == [False, False],
          'A restore hold blocks both history services before any results can be exposed')
    check(run(site, "wp_set_current_user(0);" + lookup) == [False, False],
          'Losing the logged-in administrator blocks both services even when a real record exists')

    # Replace the selected table name only on the report query to simulate a storage outage.
    errors = run(site, HISTORY + args(ids[0]) + r"""
        add_filter('query',static function($sql) use ($wpdb) {
            if (str_contains(str_replace(chr(92),'',$sql),'yt_news_single_v1_')) {
                return 'SELECT option_name FROM `missing_fixture_delivery_table`';
            }
            return $sql;
        });
        echo json_encode([$history::recent($wpdb),$history::forCampaigns($wpdb,$args)]);
    """)
    check(errors == [False, False], 'A failed history query cannot appear as an empty delivery history')
    damaged, recent = run(site, HISTORY + args(ids[-8:], single['PREFIX']) + r"""
        [$ids,$prefix]=$args;
        $approval=$wpdb->prefix.'yt_news_newsletter_approvals';
        $campaign=$wpdb->prefix.'yt_news_campaigns';
        $option=static fn($i)=>['option_name'=>$prefix.$ids[$i]];
        $other=$wpdb->get_var($wpdb->prepare('SELECT option_value FROM %i WHERE option_name=%s',
            $wpdb->options,$prefix.$ids[0]));
        if ($wpdb->update($wpdb->options,['option_value'=>$other],$option(1))!==1
            || $wpdb->update($wpdb->options,['autoload'=>'yes'],$option(2))!==1
            || $wpdb->update($wpdb->options,['option_value'=>str_repeat('x',769)],$option(3))!==1
            || $wpdb->delete($approval,['campaign_id'=>$ids[4]])!==1
            || $wpdb->update($approval,['digest'=>str_repeat('0',64)],['campaign_id'=>$ids[5]])!==1
            || $wpdb->delete($campaign,['id'=>$ids[6]])!==1
            || $wpdb->update($campaign,['draft_revision'=>77],['id'=>$ids[7]])!==1) {
            throw new RuntimeException('integrity fixture failed');
        }
        echo json_encode([$history::forCampaigns($wpdb,$ids),$history::recent($wpdb)]);
    """)
    invalid = {'status':'invalid'}
    check(damaged[ids[-8]] == expected[ids[-8]] and all(damaged[cid] == invalid for cid in ids[-7:-4]),
          'Reassigned, autoloaded and oversized attempt records reveal only an unverified status')
    check(all(damaged[cid] == invalid for cid in ids[-4:]),
          'Missing approval or campaign rows, damaged approval and mismatched revisions are unverified')
    check(list(recent) == ids[::-1][:10] and all(recent[cid] == damaged[cid] for cid in ids[-8:]),
          'Both history views flag the same damaged rows in place and keep their verified neighbors')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/newsletter-delivery-history.py CANDIDATE.zip')
    with OptInSite(plugin=sys.argv[1]) as site:
        exercise(site)
