"""Change one committed input between two readers on a disposable WordPress site."""
import os
from pathlib import Path
from runpy import run_path
import sys

from audience import AUDIENCE, run
from opt_in_site import OptInSite
from rehearsal import args
from roundtrip import check

sample=run_path(str(Path(__file__).with_name('newsletter-attempts-upgrade.py')))
simulation=sample['simulation']

# A first reader has committed both intent and result. Change one input in
# autocommit just before the next reader starts, leaving the manifest intact.
# The fixture restores only its own change after the batch returns.
FAULT=r"""
    [$campaign,$digest,$revision,$number,$case,$selection]=$args;
    $prefix=$wpdb->prefix.'yt_news_';
    [$table,$where,$change]=match ($case) {
        'foundation'=>[$wpdb->options,['option_name'=>\YTNews\Foundation::STATE],['option_value'=>'changed']],
        'contact'=>[$wpdb->options,['option_name'=>\YTNews\VisitorContact::OPTION],['option_value'=>'0']],
        'result'=>[$prefix.'newsletter_queue',['campaign_id'=>$campaign,'ordinal'=>2000+$number],['seal'=>str_repeat('0',64)]],
        'route'=>[$prefix.'campaigns',['id'=>$campaign],['route_intent'=>'smtp']],
        'approval'=>[$prefix.'newsletter_approvals',['campaign_id'=>$campaign],null],
        'selection'=>[$prefix.'audience_snapshots',['id'=>$selection],['payload'=>'{}']],
    };
    $old=null;
    add_filter('query',static function ($sql) use ($wpdb,$table,$where,$change,&$old) {
        static $starts=0;
        if (trim($sql)!=='START TRANSACTION' || ++$starts!==3) return $sql;
        $filter=implode(' AND ',array_map(static fn($column)=>$column.'=%s',array_keys($where)));
        $old=$wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE $filter",$table,...array_values($where)),ARRAY_A);
        if (!$old) throw new RuntimeException('fixture input missing');
        $count=$change===null ? $wpdb->delete($table,$where) : $wpdb->update($table,$change,$where);
        if ($count!==1) throw new RuntimeException('fixture change failed');
        return $sql;
    });
    $ok=$service->queue()->simulate($campaign,$digest,$revision);
    if (!$old) throw new RuntimeException('did not reach next reader');
    $restored=$change===null ? $wpdb->insert($table,$old) : $wpdb->update($table,array_intersect_key($old,$change),$where);
    if ($restored!==1) throw new RuntimeException('fixture restore failed');
    echo json_encode($ok,JSON_THROW_ON_ERROR);
"""


def exercise(site):
    data,_=sample['selection'](site)
    simulation['prepare'](site,data)
    site.now=run(site,'echo json_encode(time());')+1
    hooks=simulation['fixture']['cron_hooks'](site)
    previous=sample['call'](site,data,'status')
    original=sample['rows'](site,data)
    assert previous['held']==22
    cases={
        'foundation':'A changed site state behind the WordPress option cache',
        'contact':'A removed contact page setting',
        'result':'An altered result for a completed reader',
        'route':'A change to the approved mailing route',
        'approval':'A missing approval receipt',
        'selection':'A modified selection payload with the original digest',
    }
    for number,(case,label) in enumerate(cases.items(),1):
        values=args(data['campaign'],data['digest'],previous['revision'],number,case,data['selection'])
        php=AUDIENCE+simulation['messages']['SERVICE']+values+FAULT
        reply=site.request('admin',early=simulation['CORE'],after=php)
        assert reply.status==200 and not reply.location and not reply.stderr and reply.json is False,case
        assert (site.work/'approval-trial.json').read_text()=='[]',case
        current=sample['call'](site,data,'status')
        rows=sample['rows'](site,data)
        check(current['attempted']==current['simulated']==number and current['held']==22-number
              and not current['uncertain'] and not current['closed'] and not current['skipped']
              and set(rows)==set(original)|{1000+number,2000+number}
              and rows[1000+number]['state']=='intent' and rows[2000+number]['state']=='recorded'
              and all(rows[i]==r for i,r in original.items() if i not in (0,number)),
              label+' blocks the next intent and preserves earlier attempts')
        assert sample['batch'](site,data,previous)[:2]==[False,current] and sample['rows'](site,data)==rows,case
        previous,original=current,rows

    # All six committed attempts count even though a guard stopped each call.
    usage=run(site,r'echo json_encode(\YTNews\DeliveryBudget::status($wpdb));')
    assert usage['minute']==usage['hour']==len(cases)
    site.now+=60
    ok,done,_=sample['batch'](site,data,previous)
    final=sample['rows'](site,data)
    check(ok and done['held']==0 and done['simulated']==done['attempted']==22
          and len(final)==67 and all(final[i]==r for i,r in original.items() if i>1000)
          and simulation['fixture']['cron_hooks'](site)==hooks,
          'Only untouched readers resume after fixture repair, without repeating a prior result or scheduling email')


if __name__=='__main__':
    if not __debug__ or len(sys.argv)!=2 or os.getenv('YT_NEWS_DISPOSABLE')!='yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/newsletter-optimization-guards.py CANDIDATE.zip')
    with OptInSite(plugin=sys.argv[1]) as site:
        exercise(site)
