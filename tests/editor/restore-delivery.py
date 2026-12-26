"""Exercise the real restore marker, hold proof and dispatch with the offline group fixture.

Run from the repository with YT_NEWS_PHP set to a mail-disabled PHP 8.3+ CLI.
The fixture models WordPress, options, SQL, eligibility, locks and transport. The
marker and snapshot copies use a fresh private directory. No WordPress install.
"""
import json
from pathlib import Path
import shutil
from tempfile import TemporaryDirectory

from dispatch_run import Forms, SCHEDULE, GROUP, event, record
from group_run import NOW, readers, request

HERE = Path(__file__).resolve().parent
SIZE = 23


def fixture(root):
    """Adapt only the group fixture doubles in a disposable copy. Never edit plugin code."""
    src = (HERE / 'group-run-fixture.php').read_text()

    def replace(old, new):
        nonlocal src
        assert src.count(old) == 1, old
        src = src.replace(old, new)

    # Replace the boolean restore double with production code, using an installation
    # without a rehearsal ledger, local notices, or unrelated automatic workers.
    replace(src[src.index('final class RestoreGuard {'):src.index('final class SuppressionKeys {')], """
if (function_exists('mail') || PHP_VERSION_ID<80300) { exit(2); }
define('DB_HOST','fixture');
define('YT_NEWS_RESTORE_HOLD',$input['forced']??false);
const RESTORE='yt_news_restore_v1';
require PLUGIN.'includes/class-restore-guard.php';
require PLUGIN.'includes/class-rehearsal-budget.php';
function wp_get_environment_type(): string { return 'local'; }
function wp_cache_delete(...$args): bool { return true; }
final class LocalConsent { public static function privacy_table($db) { return null; } }
final class RehearsalStorage { public function absent(): bool { return true; } }
final class RehearsalRecovery { public static function unmarked(): bool { return true; } }
""")
    replace('final class SuppressionKeys {', """final class SuppressionKeys {
    const STATE='fixture_keys';
    public function privateDirectory(): string { return __DIR__.'/private'; }
    public static function secureDirectory($dir): bool {
        return realpath($dir)===$dir && is_dir($dir) && (fileperms($dir)&0777)===0700;
    }""")
    replace('final class Foundation {', "final class Foundation { public function readiness() {return ['ready'=>true];}")
    replace('ACTIVITY=9;', 'ACTIVITY=9,PRIVACY=10;')
    for name in ('NewsletterWorker','RehearsalWorker'):
        replace('final class '+name+' {',
                'final class '+name+' { public static function disarmForRestore(): bool {return true;}')
    replace('if (wp_doing_cron() && (!$worker || !$worker->permits($id)))',
            "if (!RestoreGuard::open($GLOBALS['wpdb']) || (wp_doing_cron() && (!$worker || !$worker->permits($id))))")
    # The real guard appends the session lock expression to a prepared current read.
    replace('...$args): array { return [$sql,...$args]; }', """...$args): array|string {
        if (($args[1]??null)===RESTORE && str_starts_with($sql,'SELECT')) { return $sql; }
        return [$sql,...$args];
    }""")
    replace('get_var(array $query): int {', """get_var(array|string $query): int {
        if ($query==='SELECT CONNECTION_ID()') { return 1; }
        if (str_contains($query[0],'TABLE_NAME IN')) { return 0; }""")
    replace('get_results(array $query,string $format): array\n    {', """get_results(array|string $query,string $format): array
    {
        if (is_string($query)) {
            $joined=str_contains($query,'LEFT JOIN');
            if ($joined && !str_contains($query,'WHERE 1 LOCK IN SHARE MODE')) { return []; }
            $row=$this->get_row([$query,$this->options,RESTORE],$format);
            return $row ? [$row] : ($joined ? [['option_name'=>null,'autoload'=>null,'record'=>null]] : []);
        }""")
    src = src.replace("'site'", "'1'")  # Match CONNECTION_ID in the SQL and lock doubles.
    replace('$wpdb=new MemoryDatabase();', """$wpdb=new MemoryDatabase();
if (isset($state['restore'])) { $wpdb->rows[RESTORE]=$state['restore']; }""")
    replace("$state=compact('record','results','times');", """$state=compact('record','results','times');
    $state['restore']=$wpdb->rows[RESTORE]??null;""")
    replace("if ($dispatch==='tick') {", """if ($dispatch==='guard') {
    $before=RestoreGuard::status($wpdb);
    // A previously rendered release form can still carry the valid revision during a forced hold.
    $revision=$before['revision'] ?: hash('sha256',$state['restore']);
    $ok=isset($input['hold']) && RestoreGuard::change($input['hold'],$revision);
    wp_send_json(['changed'=>$ok,'guard'=>RestoreGuard::status($wpdb)['state'],
        'matched'=>RestoreGuard::matchedHold($wpdb)]);
}
if ($dispatch==='tick') {""")

    target = root / 'tests/editor/group-run-fixture.php'
    target.parent.mkdir(parents=True)
    target.write_text(src)
    shutil.copytree(HERE.parents[1] / 'yt-news', root / 'yt-news')
    return target


def exercise(root):
    path = fixture(root)
    marker = path.parent / 'private/rehearsal-v1.marker'
    handed_off = []

    def run(mode, state=None, now=NOW, **kwargs):
        r = request(fixture=path, dispatch=mode, state=state, time=now, size=SIZE, **kwargs)
        assert not r['calls'] or mode=='tick'
        handed_off.extend(r['calls'])
        assert len(handed_off)==len(set(handed_off)), 'Duplicate handoff'
        return r

    def guard(state, expect, hold=None, changed=False, forced=False, matched=False):
        r=run('guard',state,clock,hold=hold,forced=forced)
        assert json.loads(r['body'])==dict(changed=changed,guard=expect,matched=matched), r['body']
        assert r['state']['record']==state['record'] and r['state']['times']==state['times']
        if not changed:
            assert r['state']==state
        else:
            assert not r['state']['events']
            assert marker.is_file() and marker.stat().st_mode & 0o777 == 0o600
        return r['state']

    response=run('review')
    forms=Forms(response['body']).forms
    schedule=forms[SCHEDULE] | {'when':'now'}
    queued=run('post',fields=schedule)['state']
    firing=event(queued)
    due=firing['timestamp']
    first=run('tick',queued,due)['state']
    assert handed_off==readers(0,20) and first['results']==['accepted']*20+['waiting']*3
    clock=NOW+61
    saved=guard(first,'held',True,True)
    snapshot=root / 'backup.json'
    snapshot.write_text(json.dumps(saved))
    original=marker.read_bytes()
    assert '@' not in original.decode() and len(saved['times'])==20
    assert record(saved)['state']=='queued'
    print('PASS Hold disarms the scheduler and preserves twenty accepted handoffs')

    def replay(state, forced=False):
        before=handed_off.copy()
        r=run('tick',state,clock,args=firing['args'],forced=forced)
        assert not r['calls'] and r['state']['times']==state['times']
        for fields in (schedule,forms[GROUP]):
            reply=run('post',state,clock,fields=fields,forced=forced)
            assert reply['status'] in (403,409,422) and reply['state']==state
        assert before==handed_off
        return r['state']

    assert replay(saved)==saved
    clock=NOW+90
    released=guard(saved,'open',False,True)
    assert marker.read_bytes()!=original
    paused=replay(released)
    assert not paused['events'] and record(paused)['state']=='paused'
    print('PASS Releasing a matching hold does not restart an earlier scheduled delivery')

    # Continue using the operator's actual controls, then lose the recorder
    # response after the next handoff. The older backup cannot know that outcome.
    def control(state, operation):
        panel=Forms(run('panel',state,clock)['body']).forms
        form=panel['yt-news-dispatch-'+operation]
        response=run('post',state,clock,fields=form)
        assert response['status']==303
        return response['state']

    clock=NOW+150
    resumed=control(paused,'resume')
    second=event(resumed)
    final=run('tick',resumed,second['timestamp'],case='lost')['state']
    assert handed_off==readers(0,21) and final['results']==['accepted']*20+['uncertain','waiting','waiting']
    assert record(final)['state']=='held' and not final['events']
    assert not run('tick',final,NOW+480,args=second['args'])['calls']
    print('PASS Explicit resumption attempts only the next reader and a lost response stops the mailing')

    clock=NOW+490
    latest=guard(final,'held',True,True)
    current=marker.read_bytes()
    assert current!=original and len(latest['times'])==21
    saved=json.loads(snapshot.read_text())
    guard(saved,'blocked',False)
    assert replay(saved)==saved
    print('PASS Stale database with the newer marker stays blocked')

    marker.write_bytes(original)
    guard(saved,'blocked',False,forced=True,matched=True)
    assert replay(saved,forced=True)==saved
    assert replay(saved)==saved
    # The independent recorder proves the old pair is incomplete. Never attest to
    # completeness or release an old matching pair after a post-backup handoff.
    assert handed_off[20:] == readers(20,21) and saved['results'][20]=='waiting'
    print('PASS A matching but stale backup stays held under the external override and pending review')

    marker.write_bytes(current)
    for damaged in [latest | {'record':saved['record'],'results':saved['results']}, latest | {'times':saved['times']}]:
        guard(damaged,'held',False)
        assert replay(damaged)==damaged
    print('PASS The restore proof rejects a rolled-back delivery record or attempt budget')

    guard(latest,'blocked',False,forced=True,matched=True)
    restored=guard(latest,'open',False,True)
    assert replay(restored)==restored
    assert not run('tick',restored,NOW+520,args=second['args'])['calls']
    assert record(restored)['state']=='held' and handed_off==readers(0,21)
    print('PASS Restoring current evidence preserves uncertainty and never duplicates a handoff')


if __name__=='__main__':
    if not __debug__:
        raise SystemExit('Run with assertions enabled')
    with TemporaryDirectory() as directory:
        exercise(Path(directory).resolve())
