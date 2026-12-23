"""Upgrade alpha.52 in isolated WordPress + YOOtheme 5.0.59. Rename through real admin forms."""
import sys
from urllib.parse import urlencode

from approval import cron_hooks, saved as decisions
from audience import Document, VERSION, rows as snapshots, run, screen, submit
from campaigns import raw, screen as campaigns
from harness import BASE, Site
from rehearsal import apply, args, forms, journal, prepare, status
from roundtrip import check, replace_existing, webstate


ORIGINAL = 'My first newsletter'
TITLE = """L'été • "Zee" & Urk 💌"""
CAMPAIGN = """O'Brien & Fils — 日本語"""
NEWSLETTERS = '/wp-admin/admin.php?page=yt-news-newsletters'


def newsletters(site, draft=None, uid=1):
    uri = NEWSLETTERS + ('&preview='+str(draft) if draft else '')
    return site.request('admin', uri=uri, uid=uid, after=r'\YTNews\NewsletterAdmin::screen();')


def rename_form(page, kind, target, name, view='list'):
    doc = Document(page.body)
    key = f'yt-news-rename-{kind}-{target}'
    forms_on_page = [f for f in doc.all('form') if f.get('id') == key]
    form = doc.forms.get(key, {})
    check(page.status == 200 and len(forms_on_page) == 1
          and forms_on_page[0]['method'].lower() == 'post'
          and forms_on_page[0]['action'] == BASE+'/wp-admin/admin-post.php'
          and form.get('action') == 'yt_news_rename' and form.get('kind') == kind
          and form.get('target') == str(target) and form.get('view') == view
          and form.get('version') and form.get('rename_nonce') and form.get('name') == name,
          f'Signed {kind} {view} form is prefilled with the current name')
    return form


def draft_state(site, draft):
    # Compare the actual bytes of every revision, including its original title and profile.
    return run(site, args(draft)+r"""
        $id=$args[0];$d=\YTNews\NewsletterDrafts::find($id);
        $history=$wpdb->get_var($wpdb->prepare('SELECT meta_value FROM %i WHERE post_id=%d AND meta_key=%s',
            $wpdb->postmeta,$id,'_yt_news_draft_history_v1'));
        if(!$d||!is_string($history)||$history==='')throw new RuntimeException('missing draft');
        echo json_encode([$d['title'],$d['profile']['subject'],get_post($id)->post_title,
            array_map(static fn($line)=>hash('sha256',$line),explode("\n",$history))]);
    """)


def proof(page):
    doc = Document(page.body)
    return (doc.forms['yt-news-settings']['profile[subject]'],doc.forms['yt-news-download']['digest'],
            doc.all('iframe')[0]['srcdoc'], ''.join(doc.plain))


def rejected(site, form, uid, other):
    kind = form['kind']
    post = dict(form, name='Should never appear')
    check(site.request('post', uri='/wp-admin/admin-post.php?'+urlencode(post), uid=uid).status == 403
          and submit(site, post, uid=0).status in (400,403) and submit(site, post, uid=1).status == 403,
          kind+' requires POST and the original authenticated actor')
    cap = 'yt_news_edit_newsletters' if kind == 'newsletter' else 'yt_news_prepare_campaigns'
    deny = "add_filter('map_meta_cap',static fn($caps,$cap)=>$cap==='"+cap+"'?['do_not_allow']:$caps,100,2);"
    check(site.request('post', uid=uid, post=post, early=deny).status == 403,
          kind+' permission is checked again on submit')
    for field, value in [('rename_nonce','invalid'), ('rename_nonce',['invalid']), ('target',str(other)),
                         ('target','0'), ('version','1234567'),
                         ('kind','campaign' if kind == 'newsletter' else 'newsletter'), ('view','detail')]:
        check(submit(site, dict(post, **{field:value}), uid).status == 403,
              kind+' rejects altered '+field+' ('+type(value).__name__+', '+str(value)[:12]+')')
    for reason, value in [('empty',''), ('whitespace','   '), ('control','two\nlines'), ('markup','<b>unsafe</b>'),
                          ('multibyte overflow','é'*161), ('array',['invalid'])]:
        check(submit(site, dict(post, name=value), uid).status == 422, kind+' rejects '+reason)
    check(submit(site, form, uid).status == 303, kind+' unchanged name is a successful no-op')


def edit_draft(site, draft, editor):
    return run(site, args(draft)+r"""
        $id=$args[0];$d=\YTNews\NewsletterDrafts::find($id);
        $next=\YTNews\NewsletterDrafts::save($id,$d['revision'],$d['layout'],$d['theme']);
        if(is_wp_error($next))throw new RuntimeException('layout save');
        $profile=$next['profile'];$profile['subject']='Separate subject';
        $last=\YTNews\NewsletterDrafts::saveProfile($id,$next['revision'],$profile);
        if(is_wp_error($last))throw new RuntimeException('settings save');
        echo json_encode([$next['title'],$last['title'],$last['revision']]);
    """, uid=editor)


def storage_checks(site, twin, draft, source, cid):
    # A form reload or no-op should never initialize a name row.
    keys = run(site, r"""
        $prefix='yt_news_record_name_v1_';
        $rows=$wpdb->get_results($wpdb->prepare('SELECT option_name,autoload FROM %i WHERE option_name LIKE %s',
            $wpdb->options,$wpdb->esc_like($prefix).'%'),ARRAY_A);
        $result=[];
        foreach ($rows as $row) $result[substr($row['option_name'],strlen($prefix))]=$row['autoload'];
        echo json_encode($result);
    """)
    check(keys == {f'newsletter_{draft}':'no', f'newsletter_{source}':'no', 'campaign_'+cid:'no'},
          'Only renamed records have options, all excluded from autoload')
    initial = rename_form(newsletters(site),'newsletter',twin,ORIGINAL)
    name = r"""A &amp; B — 50% \ newsletter"""
    check(submit(site, dict(initial,name=name)).status == 303 and draft_state(site,twin)[0] == name,
          'Literal entities, percent and backslash round-trip unchanged')
    updated = rename_form(newsletters(site),'newsletter',twin,name)
    check(run(site,args(twin)+r"""
        $key='yt_news_record_name_v1_newsletter_'.$args[0];
        echo json_encode($wpdb->update($wpdb->options,['option_value'=>'broken'],['option_name'=>$key]));
    """) == 1 and submit(site,dict(updated,name='Overwrite')).status == 409,
          'A damaged name cannot be overwritten by submitting an earlier form')
    screen = newsletters(site)
    check('The saved name could not be verified.' in screen.body
          and 'yt-news-rename-newsletter-'+str(twin) not in Document(screen.body).forms
          and draft_state(site,twin)[0] == ORIGINAL and draft_state(site,draft)[0] == TITLE,
          'A damaged name hides only its rename form and preserves the original and sibling drafts')


def main():
    assert len(sys.argv) == 3 and __debug__
    with Site(plugin=sys.argv[2],theme='59') as site:
        check(site.request('admin',after=VERSION).body == '0.1.0-alpha.52', 'Prior queue build active')
        data = prepare(site)
        cid, other = (data['cases'][key][0] for key in ('first','second'))
        preparer = data['users']['prepare']
        check(submit(site, forms(site,cid)['init']).status == 303 and apply(site,cid,'stage',0) == 'ok',
              'Approved campaign has a staged queue before upgrade')
        (draft,twin), editor = run(site, args(ORIGINAL)+r"""
            $ids=[];
            foreach([1,2] as $_){
                $d=\YTNews\NewsletterDrafts::create($args[0],\YTNews\NewsletterLayout::sample('5.0.59'),'5.0.59');
                if(is_wp_error($d))throw new RuntimeException('fixture draft');
                $ids[]=$d['id'];
            }
            $uid=wp_insert_user(['user_login'=>'fixture_editor','user_pass'=>wp_generate_password(),'role'=>'subscriber']);
            if(is_wp_error($uid))throw new RuntimeException('fixture editor');
            $user=new WP_User($uid);$user->add_cap('edit_theme_options');$user->add_cap('yt_news_edit_newsletters');
            echo json_encode([$ids,$uid]);
        """)
        frozen, sibling = raw(site,cid), raw(site,other)
        source = int(frozen['draft_id'])
        original, untouched, approved = (draft_state(site,i) for i in (draft,twin,source))
        preview = proof(newsletters(site,draft))
        before, hooks = webstate(site), cron_hooks(site)
        audiences, approvals, ledger, queue = snapshots(site), decisions(site), journal(site), status(site,cid)
        check(original[:3] == [ORIGINAL,ORIGINAL,'YT News'] and untouched[:3] == original[:3]
              and frozen['subject'] == sibling['subject'] == 'Rehearsal issue' and ledger and approvals and audiences,
              'Duplicate newsletter names and campaign subjects reproduce the ambiguous lists')
        replace_existing(site,sys.argv[1])
        check(site.request('admin',after=VERSION).body == '0.1.0-alpha.114', 'Candidate replacement active')
        check(newsletters(site,uid=preparer).status == 403 and campaigns(site,uid=editor).status == 403
              and campaigns(site,uid=data['users']['control']).status == 403,
              'Newsletter, preparation and control grants remain separate')

        page = newsletters(site,uid=editor)
        form = rename_form(page,'newsletter',draft,ORIGINAL)
        rename_form(page,'newsletter',twin,ORIGINAL)
        rejected(site,form,editor,twin)
        post = dict(form,name=TITLE)
        result = submit(site,post,editor)
        check(result.status == 303 and result.location.startswith(BASE+NEWSLETTERS)
              and result.location.endswith('#yt-news-newsletter-'+str(draft))
              and submit(site,post,editor).status == 409, 'Rename returns to newsletters and rejects stale replay')
        page = newsletters(site)
        rename_form(page,'newsletter',draft,TITLE)
        rename_form(page,'newsletter',twin,ORIGINAL)
        check(TITLE in ''.join(Document(page.body).text) and draft_state(site,twin) == untouched
              and draft_state(site,draft) == [TITLE]+original[1:], 'Only the selected internal title changed')
        page = newsletters(site,draft)
        check(TITLE in ''.join(Document(page.body).text) and proof(page) == preview,
              'Preview shows the name and retains the subject, digest, HTML and plain text')
        check(all(TITLE in ''.join(Document(campaigns(site,q,preparer).body).text)
                  for q in ('','&draft='+str(draft))), 'Campaign chooser and review show the new newsletter name')
        check(edit_draft(site,draft,editor) == [TITLE,TITLE,3], 'Layout and settings saves retain the name')
        saved = draft_state(site,draft)
        check(saved[:3] == [TITLE,'Separate subject','YT News'] and saved[3][:1] == original[3]
              and len(saved[3]) == 3, 'An explicit subject edit leaves the name and original log intact')

        source_form = rename_form(newsletters(site),'newsletter',source,approved[0])
        check(submit(site,dict(source_form,name='É'*160)).status == 303
              and draft_state(site,source) == ['É'*160]+approved[1:],
              'A 160-character source rename leaves approved newsletter history unchanged')
        page = campaigns(site,uid=preparer)
        form = rename_form(page,'campaign',cid,frozen['subject'])
        rename_form(page,'campaign',other,sibling['subject'])
        old = rename_form(screen(site,cid,uid=preparer),'campaign',cid,frozen['subject'],'detail')
        rejected(site,form,preparer,other)
        result = submit(site,dict(form,name=CAMPAIGN),preparer)
        check(result.status == 303 and 'page=yt-news-campaigns' in result.location
              and result.location.endswith('#yt-news-campaign-'+cid)
              and 'campaign=' not in result.location and submit(site,dict(old,name='Stale'),preparer).status == 409,
              'Campaign list rename returns to list and blocks an outdated detail form')
        page = screen(site,cid,uid=preparer)
        detail = rename_form(page,'campaign',cid,CAMPAIGN,'detail')
        check(CAMPAIGN in ''.join(Document(page.body).text) and frozen['subject'] in page.body,
              'Campaign detail distinguishes the internal name from the frozen subject')
        final = 'Décembre — équipe'
        result = submit(site,dict(detail,name=final),preparer)
        check(result.status == 303 and 'campaign='+cid in result.location
              and submit(site,dict(detail,name=final),preparer).status == 409,
              'Detail rename returns to the campaign and rejects replay')
        page = campaigns(site)
        rename_form(page,'campaign',cid,final)
        rename_form(page,'campaign',other,sibling['subject'])
        rename_form(screen(site,cid),'campaign',cid,final,'detail')
        check(final in ''.join(Document(page.body).text) and raw(site,cid) == frozen and raw(site,other) == sibling
              and draft_state(site,source) == ['É'*160]+approved[1:],
              'Campaign names are independent of the source, frozen subjects, artifacts and hashes')
        # This one-recipient fixture was staged for immediate processing and
        # never run. Check each newer status field explicitly, including an empty hold.
        expected = dict(queue, since=queue['due'], due_count=1, claimed=0, in_progress=0,
                        recovery_at=None, recoverable=False, recovery_kind=None, position=None)
        check(snapshots(site) == audiences and decisions(site) == approvals and journal(site) == ledger
              and status(site,cid) == expected, 'Frozen audiences, approvals and staged queue remain unchanged')
        check(webstate(site) == before and cron_hooks(site) == hooks
              and run(site,r"""echo json_encode(get_option(\YTNews\Foundation::STATE)['dispatch_inhibited']);"""),
              'Site and scheduler unchanged, delivery inhibited')
        storage_checks(site,twin,draft,source,cid)


if __name__ == '__main__':
    main()
