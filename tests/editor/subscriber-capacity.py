"""Fresh site. Count subscribers once, reserve the final slot and keep erasure available."""
from concurrent.futures import ThreadPoolExecutor
from copy import copy
from pathlib import Path
import shutil
import sys
from tempfile import TemporaryDirectory
import time

from audience import Document, SERVICE, VERSION, run
from harness import Site
from rehearsal import args
from roundtrip import check, param


SETUP = r"""
    if(getenv('YT_NEWS_DISPOSABLE')!=='yes'||DB_NAME!=='yt_news'||DB_HOST!=='127.0.0.1:35078'
        ||!preg_match('/^ytcore_[a-f0-9]{12}_$/D',$wpdb->prefix))throw new RuntimeException('fixture only');
    foreach([$f,$s,$p] as $service){
        if($service->initialize()!==true)throw new RuntimeException('storage');
    }
    $lists=[];
    foreach(['First issue','Second issue'] as $name){
        $key=wp_generate_uuid4();
        if($f->create_list($name,'Fixture',$key)!==true)throw new RuntimeException('list');
        $list=(int)$wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE request_key=%s',$wpdb->prefix.'yt_news_lists',$key));
        if($p->publish($list,0,'I agree to receive this newsletter.','Fixture','en')!==true)throw new RuntimeException('purpose');
        $lists[]=$list;
    }
    $table=$wpdb->prefix.'yt_news_subscribers';
    $now=gmdate('Y-m-d H:i:s');
    for($start=1;$start<=4998;$start+=250){
        $rows=[];
        for($i=$start;$i<min($start+250,4999);$i++){
            $id=sprintf('20000000-0000-4000-8000-%012x',$i);
            $mail="person-$i@example.invalid";
            $hash=hash('sha256',$mail);
            $rows[]=$wpdb->prepare("(%s,%s,%s,%s,'unverified',%s,%s)",$id,$mail,$hash,$hash,$now,$now);
        }
        if($wpdb->query("INSERT INTO $table (id,email,canonical_key,folded_key,status,created_at,updated_at) VALUES "
            .implode(',',$rows))!==count($rows))throw new RuntimeException('seed');
    }
    echo json_encode($lists);
"""

# CLI has no multipart upload. Apply the same namespaced shim as the M01 tests,
# only for our temporary input. The plugin parses and signs every preview itself.
UPLOAD = r"""
    namespace YTNews {
        function is_uploaded_file($file): bool {return $file===H_ROOT.'/tmp/capacity.csv'&&is_file($file);}
    }
"""

PRIVACY = r"""
    $privacy=new \YTNews\PrivacyRequests($wpdb,$s);
    $verify=static function($mail,$kind)use($wpdb,$privacy){
        $id=$wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE email=%s',$wpdb->prefix.'yt_news_subscribers',$mail));
        if(is_wp_error($privacy->action('create_'.$kind,$id)))throw new RuntimeException('request');
        $rid=$privacy->inspect($id)['rows'][0]['id'];
        if(is_wp_error($privacy->action('verify_'.$kind,$id,$rid,true)))throw new RuntimeException('verify');
        return [$id,$rid];
    };
"""


def counts(site):
    return run(site,r"""
        $prefix=$wpdb->prefix.'yt_news_';
        $stored=(int)$wpdb->get_var("SELECT COUNT(*) FROM {$prefix}subscribers WHERE status<>'erased'");
        if($s->subscriber_count()!==$stored)throw new RuntimeException('count mismatch');
        echo json_encode([
            $stored,
            (int)$wpdb->get_var("SELECT COUNT(*) FROM {$prefix}memberships"),
            (int)$wpdb->get_var("SELECT COUNT(*) FROM {$prefix}subscribers WHERE status='erased'")
        ]);
    """)


def preview(site, target, names):
    path = site.work/'tmp'/'capacity.csv'
    path.write_text('email\n'+''.join(n+'@example.invalid\n' for n in names))
    return site.request('admin',early=UPLOAD,after=SERVICE+args(target)+r"""
        $r=$p->preview(H_ROOT.'/tmp/capacity.csv',$args[0],1);
        echo json_encode(is_wp_error($r)?$r->get_error_code():$r);
    """).json


def commit(site, form):
    return run(site,args(form['payload'],form['sig'])+r"""
        $r=$p->commit(...$args);
        echo json_encode(is_wp_error($r)?$r->get_error_code():array_column($r,'state'));
    """)


def create(site, name, before=''):
    return run(site,args(name+'@example.invalid')+before+r"""
        $r=$s->create($args[0]);
        echo json_encode(is_wp_error($r)?$r->get_error_code():$r);
    """)


def directory(site):
    return site.request('admin',uri='/wp-admin/admin.php?page=yt-news-subscribers',
                        after=SERVICE+r'(new \YTNews\SubscriberAdmin($s))->page();').body


def import_page(site, list_id):
    locale = """
        add_filter('locale', static fn() => 'nl_NL');
        add_filter('determine_locale', static fn() => 'nl_NL');
    """
    return site.request('admin',uri='/wp-admin/admin.php?page=yt-news-consent&list_id='+str(list_id),
                        early=locale,after=SERVICE+r'(new \YTNews\PurposeImportAdmin($p))->page();').body


def rooted(site, folder):
    child = copy(site)
    child.work = Path(folder)/site.work.name
    child.env = dict(site.env,YT_NEWS_WP_WORK=str(child.work),TMPDIR=str(child.work/'tmp'))
    return child


def competing(site):
    # Independent requests share the same database, prefix and site keys. Pause
    # one after its admission check, immediately before the subscriber insert.
    with TemporaryDirectory(dir=site.work.parent) as folder, ThreadPoolExecutor(1) as pool:
        other = rooted(site,folder)
        shutil.copytree(site.work,other.work)
        ready = site.work/'tmp'/'admitted'
        release = site.work/'tmp'/'proceed'
        winner = pool.submit(create,site,'last',r"""
            add_filter('query',static function($sql){
                if(str_starts_with($sql,'INSERT INTO')&&str_contains($sql,'yt_news_subscribers')){
                    touch(H_ROOT.'/tmp/admitted');
                    $deadline=hrtime(true)+10000000000;
                    while(!is_file(H_ROOT.'/tmp/proceed')){
                        if(hrtime(true)>=$deadline)throw new RuntimeException('rival timeout');
                        usleep(10000);
                    }
                }
                return $sql;
            });
        """)
        try:
            deadline = time.monotonic()+20
            while not ready.exists() and not winner.done() and time.monotonic()<deadline:
                time.sleep(0.01)
            assert ready.exists(), 'first writer was not admitted'
            rival = create(other,'rival')
        finally:
            release.touch()
        check(winner.result() is True and rival=='marker_busy' and counts(site)==[5000,0,0],
              'Only one writer obtains the last slot across two WordPress processes')


def main():
    if not __debug__ or len(sys.argv)!=2:
        raise SystemExit('python3 tests/editor/subscriber-capacity.py CANDIDATE.zip')
    # Keep both the installation and its private suppression key disposable.
    config = Site(plugin=sys.argv[1],theme='59')
    with TemporaryDirectory(dir=config.work.parent) as scratch, rooted(config,scratch) as site:
        check(site.request('admin',after=VERSION).body=='0.1.0-alpha.112','Install the subscriber candidate')
        first,second = run(site,SETUP)
        check(counts(site)==[4998,0,0],'Start with 4,998 independent subscribers on a fresh site')
        check(run(site,'echo json_encode($s->subscriber_count());',uid=0) is None,
              'No subscriber totals for unauthenticated callers')
        check(create(site,'missing-count',r"""
            add_filter('query',static function($sql){
                return str_contains($sql,'yt_news_subscribers')&&str_contains($sql,'WHERE status<>')
                    ?'SELECT NULL':$sql;
            });
        """)=='subscriber_read' and counts(site)==[4998,0,0],
              'An unavailable count cannot be mistaken for an empty directory')
        check(create(site,'lost-lock',r"""
            add_filter('query',static function($sql)use($wpdb){
                if(str_starts_with($sql,'INSERT INTO')&&str_contains($sql,'yt_news_subscribers')){
                    $key='ytnews_marker_'.substr(hash('sha256',DB_NAME.':'.$wpdb->prefix.'yt_news_subscribers'),0,44);
                    if($wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)',$key))!=='1')
                        throw new RuntimeException('expected writer lock');
                }
                return $sql;
            });
        """)=='subscriber_write' and counts(site)==[4998,0,0],
              'Losing the writer lock immediately before insertion cannot add a record')
        pair = preview(site,first,['pair-one','pair-two'])
        check([r['state'] for r in pair['rows']]==['new','new'],'Two new CSV rows fit the remaining two slots')
        check(create(site,'manual') is True and counts(site)==[4999,0,0],'Manual creation uses one slot')
        check(commit(site,pair)=='subscriber_limit' and counts(site)==[4999,0,0],
              'An intervening creation blocks the entire signed import without any membership writes')
        check(preview(site,first,['pair-one','pair-two'])=='subscriber_limit',
              'A fresh preview also refuses a file that cannot fit')
        page = directory(site)
        check('4,999 of 5,000 subscriber slots used.' in page and 'name="yt_news_email"' in page,
              'The directory displays the final available slot and a creation form')
        imports = import_page(site,first)
        check('van de 5.000 plaatsen voor abonnees zijn bezet.' in imports and 'name="yt_news_csv"' in imports,
              'The Dutch import screen shows capacity and the file input when space remains')
        nonce = next(i['value'] for i in Document(page).all('input') if i.get('name')=='_wpnonce')
        competing(site)
        page = directory(site)
        check('5,000 of 5,000 subscriber slots used.' in page and 'name="yt_news_email"' not in page
              and 'name="yt_news_search"' in page,'At capacity the add form disappears and search remains available')
        imports = import_page(site,first)
        check('Deze site heeft de limiet van 5.000 abonnees bereikt.' in imports
              and 'name="yt_news_csv"' not in imports and 'name="notice"' in imports,
              'At capacity the Dutch file input disappears while notice editing remains available')
        stale = site.request('post',post=dict(action='yt_news_sub_create',_wpnonce=nonce,yt_news_email='stale@example.invalid'))
        check(param(stale.location,'yt_news_result')=='subscriber_limit' and counts(site)==[5000,0,0],
              'Submitting an older signed creation form fails without an extra record')
        check(create(site,'rival')=='subscriber_limit' and counts(site)==[5000,0,0],
              'A new attempt to create subscriber 5,001 fails')
        check(create(site,'last')=='subscriber_exists','An exact duplicate keeps its normal result at capacity')
        check(run(site,args(first,second)+r"""
            $id=$wpdb->get_var($wpdb->prepare("SELECT id FROM %i WHERE email='last@example.invalid'",$wpdb->prefix.'yt_news_subscribers'));
            echo json_encode($s->membership($id,$args[0],false)===true&&$s->membership($id,$args[1],false)===true);
        """) and counts(site)==[5000,2,0],'A single subscriber can join two lists at capacity')
        check(run(site,PRIVACY+r"""
            if($privacy->initialize()!==true||!\YTNews\AuditTrail::initialize($wpdb)||$s->initialize_markers()!==true)
                throw new RuntimeException('privacy setup');
            [$id,$rid]=$verify('manual@example.invalid','rectify');
            $r=$privacy->rectify($id,$rid,'corrected@example.invalid',true);
            $old=$privacy->inspect($id);
            echo json_encode(is_wp_error($r)&&$r->get_error_code()==='subscriber_limit'
                &&$old['status']==='unverified'&&$old['rows'][0]['status']==='verified');
        """) and counts(site)==[5000,2,0],'A correction cannot add a 5,001st record or consume its request')
        check(run(site,r"""
            $id=$wpdb->get_var($wpdb->prepare("SELECT id FROM %i WHERE email='last@example.invalid'",$wpdb->prefix.'yt_news_subscribers'));
            echo json_encode(!is_wp_error($s->privacy_export($id))&&$s->suppress($id)===true);
        """) and create(site,'blocked')=='subscriber_limit','Export and suppression still work, suppressed addresses count')
        check(run(site,PRIVACY+r"""
            [$id,$rid]=$verify('last@example.invalid','erase');
            echo json_encode($s->erase_synthetic($id,$rid,true)===true);
        """) and counts(site)==[4999,0,1],'Verified erasure removes both memberships and releases exactly one slot')
        check('name="yt_news_email"' in directory(site),'The add form reopens once a slot is available')
        check(create(site,'last')=='subscriber_suppressed','The erased address remains blocked')
        mixed = preview(site,second,['manual','last','imported','imported'])
        check([r['state'] for r in mixed['rows']]==['existing','suppressed','new','duplicate'],
              'Only a genuinely new address requires a slot')
        check(commit(site,mixed)==['existing','suppressed','imported','duplicate'] and counts(site)==[5000,1,1],
              'Import can fill the last slot beside a retained erasure marker')
        check(commit(site,mixed)==['existing','suppressed','existing','duplicate'] and counts(site)==[5000,1,1],
              'A signed import replay neither duplicates nor consumes another slot')


if __name__=='__main__':
    main()
