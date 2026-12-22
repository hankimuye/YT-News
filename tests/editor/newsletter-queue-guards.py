"""Integrity, access and interrupted writes on a disposable WordPress site. No external mail."""
import os
from pathlib import Path
from runpy import run_path
import sys

from audience import AUDIENCE
from opt_in_site import OptInSite, trial
from rehearsal import args
from roundtrip import check

messages = run_path(str(Path(__file__).with_name('newsletter-messages.py')))
approval, fixture, state = messages['approval'], messages['fixture'], messages['state']
QUEUE = messages['SERVICE'] + r"""
    [$campaign,$digest,$other]=$args;
    $bad=str_repeat('0',64);
    $storage=new \YTNews\NewsletterQueueStorage($wpdb);
    $table=$storage->table();
    $queue=$service->queue();
"""


def exercise(site):
    data = approval['setup'](site)
    data['tokens'].append(fixture['confirm'](site, data['fresh']))
    data['selection'] = approval['save'](site, data['campaign'], data['lists'], expected=2)
    approval['initialize'](site, data)
    digest = approval['form'](site, data)['digest']
    setup = AUDIENCE + args(data['campaign'], digest, data['placeholder']) + QUEUE

    def request(expression, early='', before=''):
        reply = site.request('admin', early=messages['CORE'] + early,
                             after=setup + before + 'echo json_encode(' + expression + ', JSON_THROW_ON_ERROR);')
        assert reply.status == 200 and not reply.location
        assert (site.work / 'approval-trial.json').read_text() == '[]'
        return reply.json

    init = '$queue->initialize($campaign,$digest)'
    prepare = '$queue->prepare($campaign,$digest)'
    verify = '$queue->check($campaign,$digest)'
    report = '$queue->status($campaign)'
    def denied(cap):
        return trial['DENY'].replace('CAP', cap)

    check(request(f'[{init},{prepare},$storage->absent()]') == [False,False,True],
          'A review fingerprint without a signed approval cannot create queue storage or work')
    assert messages['approve'](site, data) == digest
    before = state(site)
    check(not request(init, denied('yt_news_setup_site')) and not request(init, trial['HOLD'])
          and not request('$queue->initialize($campaign,$bad)') and not request(prepare)
          and request('$storage->absent()') and state(site) == before,
          'Only explicit setup with approval, setup rights and no restore hold can create the table')

    # Deliberately occupy the expected name in this isolated site. Remove only the test table.
    check(request('$safe', before=r"""
        if (!$storage->absent() || !$wpdb->query("CREATE TABLE `$table` (sentinel int NOT NULL) ENGINE=InnoDB"))
            throw new RuntimeException('fixture schema');
        try {
            $safe=$wpdb->query("INSERT INTO `$table` VALUES (37)")===1
                && !$queue->initialize($campaign,$digest) && !$storage->ready() && !$storage->absent()
                && $wpdb->get_var("SELECT sentinel FROM `$table`")==='37'
                && get_option(\YTNews\NewsletterQueueStorage::STATE,false)===false;
        } finally { $wpdb->query("DROP TABLE `$table`"); }
    """) and state(site) == before, 'Setup leaves a malformed pre-existing table and its contents untouched')
    check(request(init) and request(f'[{init},$storage->ready(),{report},(int)$wpdb->get_var("SELECT COUNT(*) FROM `$table`")]')
          == [True,True,None,0], 'Setup verifies the schema, rolls back the probe and can be repeated without adding work')
    before = state(site)
    check(request('$refused', before=r"""
        if (!$wpdb->query("ALTER TABLE `$table` ADD INDEX unexpected (state)"))
            throw new RuntimeException('fixture index');
        try {
            $refused=!$storage->ready() && !$queue->initialize($campaign,$digest)
                && !$queue->prepare($campaign,$digest) && $queue->status($campaign)===false;
        } finally { $wpdb->query("ALTER TABLE `$table` DROP INDEX unexpected"); }
    """) and request('$storage->ready()') and state(site) == before,
          'An unexpected index blocks access even with a ready schema marker')
    for cap in approval['CAPS']:
        assert not request(prepare, denied(cap)), cap
    check(state(site) == before, 'All four newsletter permissions are required for direct queue preparation')
    check(request('[$queue->prepare($campaign,$bad),$queue->prepare($other,$digest)]') == [False,False]
          and not request(prepare, trial['HOOKS'][0]) and not request(prepare, trial['HOLD']) and state(site) == before,
          'An unrelated mailing, wrong digest, altered mail route or restore hold blocks publication')

    def interrupt(operation, verb):
        # Let the real write reach InnoDB. Then make wpdb reject COMMIT and observe explicit rollback.
        fault = r"""
            $seen=$failed=$rolled=false;
            add_filter('query',static function ($sql) use ($table,&$seen,&$failed,&$rolled) {
                if (str_starts_with(ltrim($sql),'VERB `'.$table.'`')) $seen=true;
                if ($seen && trim($sql)==='COMMIT') { $failed=true; return ''; }
                if ($failed && trim($sql)==='ROLLBACK') $rolled=true;
                return $sql;
            });
        """.replace('VERB', verb)
        return request(f'[{operation},$seen,$failed,$rolled]', before=fault) == [False,True,True,True]

    check(interrupt(prepare, 'INSERT INTO') and state(site) == before and request(report) is None,
          'A failed commit after queue insertion rolls back all recipients and the manifest')
    assert request(prepare) and request(report)['held'] == 2
    before = state(site)
    for cap in approval['CAPS']:
        denied_status, result = request(f'[{report},{verify}]', denied(cap))
        assert not denied_status and result is False, cap
    check(state(site) == before, 'Revoking any newsletter permission blocks queue totals and further checks')
    check(not request('$queue->check($campaign,$bad)') and not request(verify, trial['HOOKS'][0])
          and not request(verify, trial['HOLD']) and state(site) == before,
          'A stale mail route, incorrect approval or restore hold cannot update an existing queue')

    # Mutate one invariant at a time and inspect the read-only projection inside the transaction.
    for title, *statements in [
        ('Missing manifest', 'DELETE FROM `$table` WHERE ordinal=0'),
        ('Incomplete recipient set', 'DELETE FROM `$table` WHERE ordinal=1'),
        ('Changed manifest seal', "UPDATE `$table` SET seal=REPEAT('0',64) WHERE ordinal=0"),
        ('Changed recipient seal', "UPDATE `$table` SET seal=REPEAT('0',64) WHERE ordinal=1"),
        ('Altered permission mask', 'UPDATE `$table` SET scope_mask=scope_mask ^ 1 WHERE ordinal=1'),
        ('Changed queue timestamp', 'UPDATE `$table` SET checked_at=checked_at+INTERVAL 1 SECOND WHERE ordinal=1'),
        ('Substituted recipient order', 'UPDATE `$table` SET ordinal=ordinal+2 WHERE ordinal>0',
         'UPDATE `$table` SET ordinal=5-ordinal WHERE ordinal>0'),
    ]:
        mutations = ','.join(f'"{sql}"' for sql in statements)
        probe = r"""
            if ($wpdb->query('START TRANSACTION')===false) throw new RuntimeException('fixture transaction');
            try {
                foreach ([MUTATIONS] as $sql) {
                    if (!$wpdb->query($sql)) throw new RuntimeException('fixture mutation');
                }
                $refused=$queue->status($campaign)===false;
            } finally { $wpdb->query('ROLLBACK'); }
        """.replace('MUTATIONS', mutations)
        check(request('$refused', before=probe), title + ' invalidates the queue projection')
    assert state(site) == before and request(report)['held'] == 2

    fixture['unsubscribe'](site, data['tokens'][0], 'all')
    site.now += 3
    before = state(site)
    check(interrupt(verify, 'UPDATE') and state(site) == before,
          'A failed commit after a withdrawal leaves all entries at their previous checkpoint')
    assert request(verify) and request(report)['skipped'] == 1
    assert request('$wpdb->query("DELETE FROM `$table` WHERE ordinal=1")') == 1
    damaged = state(site)
    check(request(f'[{report},{verify},{prepare}]') == [False,False,False] and state(site) == damaged,
          'A missing entry cannot be repaired by reopening, checking or repeating preparation')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) != 2 or os.getenv('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('YT_NEWS_DISPOSABLE=yes python3 tests/editor/newsletter-queue-guards.py CANDIDATE.zip')
    with OptInSite(plugin=sys.argv[1]) as site:
        exercise(site)
