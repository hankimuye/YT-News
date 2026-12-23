"""Preserve old .58 data and qualify the upgrade through the actual .59 editor only."""
import sys
import re
from copy import deepcopy
from harness import Site, BASE
import roundtrip as editor
from roundtrip import canvas, save, param, screen, webstate, replace_existing, wp_image, check
from email import Document, DENY, VERSION

D = r"\YTNews\NewsletterDrafts"
def current(s, id):
    return s.request('admin', after=rf'echo json_encode({D}::find({id}));').json

def history(s,id):
    # Synthetic fixture only: report byte count and hash per existing line, not data.
    return s.request('admin', after=rf"""
        global $wpdb;
        $h=$wpdb->get_var("SELECT meta_value FROM $wpdb->postmeta WHERE post_id={id} AND meta_key='_yt_news_draft_history_v1'");
        echo json_encode(array_map(static fn($v)=>hash('sha256',$v),explode("\n",$h)));
    """).json

def form(s,id):
    doc=Document(screen(s).body)
    return doc.forms.get(f'yt-news-upgrade-{id}')

def start(s,id):
    # Obtain the actual per-draft edit nonce rather than assuming list order.
    nonce=s.request('admin',after=f"echo wp_create_nonce('yt_news_start_draft_{id}');").body
    return s.request('post',post={'action':'yt_news_start_draft','draft':str(id),'_wpnonce':nonce})

def export(s,id):
    url=BASE+'/wp-admin/admin.php?page=yt-news-newsletters&preview='+str(id)
    doc=Document(s.request('admin',uri=url,after=r'\YTNews\NewsletterAdmin::screen();').body)
    f=doc.forms['yt-news-download']
    return f, {k:s.request('post',post=dict(f,format=k)).body for k in ('html','text')}

if len(sys.argv)!=3 or not __debug__:
    raise SystemExit('Usage: theme-upgrade.py ALPHA46.zip ALPHA45.zip')
with Site(plugin=sys.argv[2],theme='59') as s:
    init=s.request('admin',after=r'global $wpdb;(new \YTNews\Foundation($wpdb))->initialize();echo \YTNews\NewsletterEditor::version();')
    check(init.body=='5.0.59' and s.request('admin',after=VERSION).body=='0.1.0-alpha.45',
          'Previously released plugin, actual YOOtheme 5.0.59')
    wp_image(s)
    # Create synthetic historical records through the prior release's unchanged storage API.
    # No .58 package is installed or run.
    ids=s.request('admin',after=r"""
        use YTNews\NewsletterDrafts as D;
        use YTNews\NewsletterLayout as L;
        $old=L::sample('5.0.58');
        $old->children[0]->children[0]->children[0]->children[]=(object)['type'=>'image','props'=>(object)[
            'image'=>'wp-content/uploads/2026/12/garden.png','image_alt'=>'Flowers in spring']];
        $a=D::create('Old newsletter',$old,'5.0.58');
        $p=array_replace($a['profile'],['subject'=>'Garden & grove','lang'=>'nl','width'=>540]);
        $a=D::saveProfile($a['id'],1,$p);
        $blank=L::starter('5.0.58');
        $blank->children[0]->children[0]->children[0]->children[0]->props->content='';
        $b=D::create('Old empty headline',$blank,'5.0.58');
        $bad=L::sample('5.0.58');
        $bad->children[0]->children[0]->children[0]->children[]=(object)['type'=>'image','props'=>(object)[
            'image'=>'wp-content/uploads/2026/12/missing.png','image_alt'=>'Missing original']];
        $c=D::create('Missing image',$bad,'5.0.58');
        $bad=L::sample('5.0.58');
        $bad->children[0]->children[0]->children[0]->children[]=(object)['type'=>'unknown'];
        $d=D::create('Unsupported item',$bad,'5.0.58');
        $e=D::create('Future draft',L::sample('5.0.60'),'5.0.60');
        $f=D::create('Current draft',L::sample('5.0.59'),'5.0.59');
        echo json_encode([$a['id'],$b['id'],$c['id'],$d['id'],$e['id'],$f['id']]);
    """).json
    a,b,c,d,e,f=ids
    before=webstate(s)
    old=current(s,a)
    oldhash=history(s,a)
    check(start(s,a).status==403,'Alpha.45 protects legacy draft from version mismatch')
    replace_existing(s,sys.argv[1])
    check(s.request('admin',after=VERSION).body=='0.1.0-alpha.112','Alpha.96 installed over alpha.45')
    # The new name version is a view-only field. Compare every existing property
    # and the individual byte hashes of the original history lines.
    check(current(s,a)==dict(old,name_version='initial') and history(s,a)==oldhash,
          'Upgrade preserves historical data byte for byte and exposes the initial name version')
    check(form(s,a) is not None and form(s,b) is not None and form(s,e) is None and form(s,f) is None,
          'Only explicit qualified source-to-target upgrade is offered')
    check(start(s,a).status==403,'Old source cannot bypass explicit upgrade by opening editor directly')
    earlier, files=export(s,a)
    check('Flowers in spring' in files['html'] and 'Afmelden' in files['text'],
          'Old draft remains exportable before migration')
    post=form(s,a)
    check(post['action']=='yt_news_upgrade_theme' and post['draft']==str(a) and post['revision']=='2' and post['_wpnonce'],
          'Upgrade form binds draft id and source revision')
    for kwargs in [dict(post=dict(post,_wpnonce='wrong')),dict(post=post,method='GET'),dict(post=post,early=DENY),
                   dict(post=dict(post,draft=str(b))),dict(post=dict(post,revision='1'))]:
        check(s.request('post',**kwargs).status==403,'Reject unauthorized, tampered or non-POST upgrade')
    for id in (c,d):
        h=history(s,id)
        check(s.request('post',post=form(s,id)).status==422 and history(s,id)==h,
              'Invalid source or missing image blocks upgrade without append')
    for id in (e,f):
        nonce=s.request('admin',after=f"echo wp_create_nonce('yt_news_upgrade_theme_{id}_1');").body
        check(s.request('post',post={'action':'yt_news_upgrade_theme','draft':str(id),'revision':'1','_wpnonce':nonce}).status==409,
              'Unsupported transition blocked on server even with nonce')
    # Simulate the reported version, while running only the .59 package.
    # A legacy runtime is not qualified for new editor sessions.
    res=s.request('admin',after=r"""\YOOtheme\app(\YOOtheme\Config::class)->set('theme.version','5.0.58');
        echo json_encode(\YTNews\NewsletterEditor::version());""")
    check(res.json=='','No active .58 editor qualification')
    changed=s.request('post',post=post)
    check(changed.status==303 and param(changed.location,'theme-upgraded')=='1','Authorized upgrade redirects to draft list')
    now=current(s,a)
    expected=deepcopy(old['layout']);expected['version']='5.0.59'
    check(now['revision']==3 and now['theme']=='5.0.59' and now['layout']==expected
          and now['profile']==old['profile'] and now['editor']=='','Exactly the version marker changed; profile and layout content preserved')
    check(history(s,a)[:2]==oldhash and len(history(s,a))==3,'Earlier revision bytes unchanged; one append')
    check(s.request('post',post=post).status==409 and history(s,a)[:2]==oldhash,'Replay cannot append a second upgrade')
    check(form(s,a) is None,'Upgrade action disappears after conversion')
    new, files2=export(s,a)
    check(new['digest']!=earlier['digest'] and files==files2,'Identical canonical message bytes; new revision identity')
    check(s.request('post',post=dict(earlier,format='html')).status==409,'Old preview export cannot cross revision')
    launched=start(s,a)
    check(launched.status==303,'Real .59 editor can open migrated draft')
    shell=s.request('ajax',launched.location)
    view=canvas(s,param(launched.location,'site'),shell)
    check(view.status==200 and 'Flowers in spring' in view.body and 'Help the bees' in view.body,
          'Installed builder renders migrated content')
    page=view.customizer['page']
    editor.leaves(page)[0]['props']['content']='Edited on .59'
    check(save(s,shell,page).status==200 and current(s,a)['revision']==4,
          'Native save after migration creates the next revision')
    check(history(s,a)[:2]==oldhash and current(s,a)['profile']==old['profile'],'Native save retains history and profile')
    check(s.request('post',post=form(s,b)).status==303,'Legacy blank headline can be migrated for correction')
    openb=start(s,b); shellb=s.request('ajax',openb.location)
    blank=canvas(s,param(openb.location,'site'),shellb).customizer['page']
    check(save(s,shellb,blank).status==422,'Blank heading still cannot be saved unchanged')
    editor.leaves(blank)[0]['props']['content']='Corrected headline'
    check(save(s,shellb,blank).status==200,'Legacy empty heading corrected on actual .59')
    check(webstate(s)==before,'Website theme, regular page and native editor session state unchanged')
    check(s.request('admin',after=r"echo get_option(\YTNews\Foundation::STATE)['dispatch_inhibited']?'locked':'open';").body=='locked',
          'Sending remains locked')
print('THEME UPGRADE:',editor.count,'passed, 0 failed')
