"""Storage, concurrent use and restore of the site limit on a disposable WordPress installation."""
from pathlib import Path
from runpy import run_path
import os
import sys
from tempfile import TemporaryDirectory

from audience import run
from rehearsal import args
from roundtrip import check
from worker import WorkerSite

HERE = Path(__file__).parent
rooted = run_path(str(HERE/'subscriber-capacity.py'))['rooted']
change = run_path(str(HERE/'restore-captures.py'))['change']
LIB = r"""
    $name='yt_news_delivery_budget_v1';
    $status=static fn()=>\YTNews\DeliveryBudget::status($wpdb);
    $read=static fn()=>$wpdb->get_row($wpdb->prepare(
        'SELECT option_value,autoload FROM %i WHERE option_name=%s',$wpdb->options,$name),ARRAY_N);
    $take=static function(int $n=1,bool $commit=true,string $fault='') use ($wpdb) {
        $keys=new \YTNews\SuppressionKeys($wpdb);
        if (!$keys->acquire()) throw new RuntimeException('lock');
        $session=(string)$wpdb->get_var('SELECT CONNECTION_ID()');
        if ($wpdb->query('START TRANSACTION')===false) throw new RuntimeException('begin');
        try {
            if ($fault==='release') $keys->release();
            if ($fault==='session') $session='0';
            for ($i=0;$i<$n;$i++) {
                $wait=\YTNews\DeliveryBudget::reserve($wpdb,$session);
                if ($wait!==0) return $wait;
            }
            if ($commit && $wpdb->query('COMMIT')===false) throw new RuntimeException('commit');
            return 0;
        } finally {
            $wpdb->query('ROLLBACK');
            $keys->release();
        }
    };
"""


def exercise(site):
    def probe(php):
        return run(site, LIB + php)

    assert run(site, 'echo json_encode($f->initialize()===true);')
    origin = site.now = run(site, 'echo json_encode(time());') + 5
    check(probe(r"""echo json_encode([$status(),$read(),$take(2,false),$read()]);""") ==
          [dict(minute=0, hour=0, wait=0), None, 0, None],
          'Reading a new window and rolling back a first reservation create no persistent state')
    check(probe(r"""
        $other=new wpdb(DB_USER,DB_PASSWORD,DB_NAME,DB_HOST);
        $other->set_prefix($wpdb->prefix);
        $keys=new \YTNews\SuppressionKeys($wpdb);
        $second=new \YTNews\SuppressionKeys($other);
        $session=(string)$other->get_var('SELECT CONNECTION_ID()');
        if (!$keys->acquire() || $second->acquire()) throw new RuntimeException('fixture locks');
        $other->query('START TRANSACTION');
        $denied=\YTNews\DeliveryBudget::reserve($other,$session);
        $other->query('ROLLBACK');
        $keys->release();
        $other->close();
        echo json_encode([$denied,$take(1,true,'release'),$take(1,true,'session'),$read()]);
    """) == [None, None, None, None],
          'A second database session, a lost lock and a stale session cannot reserve a slot')
    check(probe(r"""
        $first=$take(2);
        $saved=$read();
        $rollback=$take(3,false);
        wp_cache_set($name,'damaged','options');
        echo json_encode([$first,$rollback,$saved===$read(),$status(),$saved[1],
            json_decode(substr($saved[0],65),true)]);
    """) == [0, 0, True, dict(minute=2, hour=2, wait=0), 'no', [origin, origin]],
          'An update rolls back with the intent and the raw record holds only times outside the autoload cache')
    site.now = origin + 10
    assert probe('echo json_encode($take(2));') == 0
    check(probe(r"""
        define('YT_NEWS_ATTEMPTS_PER_MINUTE',2);
        define('YT_NEWS_ATTEMPTS_PER_HOUR',3);
        $before=$read();
        echo json_encode([$status(),$take(),$before===$read()]);
    """) == [dict(minute=4,hour=4,wait=3590),3590,True],
          'Lower host limits retain previous attempts and display the longer of the two waits')
    check(probe(r"""
        define('YT_NEWS_ATTEMPTS_PER_MINUTE',2);
        echo json_encode([$status(),$take()]);
    """) == [dict(minute=4,hour=4,wait=60),60],
          'When above a new cap the next opening waits for enough attempts to expire')
    check(probe(r"""
        define('YT_NEWS_ATTEMPTS_PER_MINUTE','20');
        define('YT_NEWS_ATTEMPTS_PER_HOUR',1001);
        $before=$read();
        echo json_encode([$status(),$take(),$before===$read()]);
    """) == [None,None,True], 'An invalid host setting cannot silently increase the allowance')

    check(probe(r"""
        $saved=$read();
        $stamp=\YTNews\time();
        $good=static function(array $times):string {
            $json=json_encode($times);
            return hash('sha256',$json).'.'.$json;
        };
        $bad=[
            ['broken','no'],[str_repeat('x',16385),'no'],[$saved[0],'yes'],
            [$good([$stamp+1]),'no'],[$good([$stamp,$stamp-1]),'no'],[$good([]),'no'],
            [$good([$stamp,'1']),'no'],[$good(array_fill(0,1001,$stamp)),'no'],
            [str_repeat('a',64).substr($saved[0],64),'no']
        ];
        $set=static function($row)use($wpdb,$name) {
            if ($wpdb->update($wpdb->options,['option_value'=>$row[0],'autoload'=>$row[1]],
                ['option_name'=>$name])===false) throw new RuntimeException('fixture option');
        };
        $passes=0;
        foreach ($bad as $row) {
            $set($row);
            if ($read()===$row && $status()===null && $take()===null && $read()===$row) ++$passes;
        }
        $set($saved);
        echo json_encode($passes);
    """) == 9, 'Malformed, future, out-of-order, oversized or unexpectedly autoloaded data blocks new attempts')
    saved = probe('echo json_encode($read());')
    assert change(site, True)
    assert probe(r"""echo json_encode($wpdb->delete($wpdb->options,['option_name'=>$name])===1);""")
    check(not change(site, False), 'Restore review refuses a backup that omitted the delivery allowance')
    site.now = origin + 3610
    assert probe(args(saved) + r"""
        echo json_encode($wpdb->insert($wpdb->options,['option_name'=>$name,
            'option_value'=>$args[0][0],'autoload'=>$args[0][1]])===1);
    """)
    check(change(site, False) and probe('echo json_encode([$status(),$read()]);') ==
          [dict(minute=0,hour=0,wait=0), saved],
          'The original backup remains verifiable after expiry and reading the window never rewrites it')
    check(probe(r"""
        echo json_encode([$take(),json_decode(substr($read()[0],65),true)]);
    """) == [0,[site.now]], 'The next successful reservation removes expired entries')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv)!=2 or os.getenv('YT_NEWS_DISPOSABLE')!='yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/delivery-budget.py CANDIDATE.zip')
    config = WorkerSite(plugin=sys.argv[1])
    with TemporaryDirectory(dir=config.work.parent) as folder, rooted(config, folder) as site:
        exercise(site)
