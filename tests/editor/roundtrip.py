"""Private editor qualification using the owner's local copies. Never log response bodies or tokens."""
from harness import Site
from copy import deepcopy
from urllib.parse import urlparse, parse_qs
import sys, json, re, base64

count = 0

def check(ok, name):
    global count
    if not ok: raise AssertionError(name)
    count += 1
    print('PASS', name, flush=True)

def param(url, key):
    return parse_qs(urlparse(url).query)[key][0]

def encoded(obj):
    return base64.b64encode(json.dumps(obj).encode()).decode()

def boot(name, reply):
    m = re.search(r'yootheme\.'+name+r'\s*=\s*(?=\{)', reply.body)
    return json.JSONDecoder().raw_decode(reply.body[m.end():])[0]

def screen(site):
    return site.request('admin',after=r'\YTNews\NewsletterAdmin::screen();')

def start(site, draft=0):
    tokens = re.findall('name="_wpnonce" value="([^"]+)"', screen(site).body)
    return site.request('post',post={'action':'yt_news_start_draft','draft':str(draft),
        '_wpnonce':tokens[1 if draft else 0],'title':'Private issue'})

def canvas(site, url, shell, data=None, **kw):
    return site.request('ajax', url, post={'customizer_session':shell.customizer['session'],
        'customizer':encoded(data or {'config':[]})}, **kw)

def api(site, shell, endpoint, data=None, token=None, **kw):
    uri = shell.config['route']+'&yootheme='+endpoint
    return site.request('ajax', uri, raw=data, headers={'X-XSRF-Token':shell.config['csrf'] if token is None else token}, **kw)

def save(site, shell, page, overwrite=False, **kw):
    return api(site, shell, 'page', {'page':encoded(page), 'overwrite':overwrite}, **kw)

def leaves(page):
    return page['content']['children'][0]['children'][0]['children'][0]['children']

def webstate(site):
    return site.request('admin', after=r"""
        echo hash('sha256',serialize([get_theme_mods(),get_option('sidebars_widgets'),
        get_post(2)->post_content,get_transient('yootheme_session_'.wp_create_nonce('yootheme_session'))]));
    """).body

if __name__ == '__main__':
    if not __debug__: raise RuntimeError('Assertions must be enabled')
    with Site(plugin=sys.argv[1],theme=sys.argv[2]) as s:
        version = '5.0.'+sys.argv[2]
        print('M02 WordPress 7.0 / YOOtheme Pro', version)
        check('Create and open draft' not in screen(s).body, 'P02 no draft form until installation ready')
        init = s.request('admin',after=r"""
            global $wpdb;
            $f=new \YTNews\Foundation($wpdb);
            $f->initialize();
            echo json_encode([$f->readiness()['ready'],\YTNews\NewsletterEditor::version(),\YTNews\NewsletterEditor::allowed()]);
        """)
        check(init.json == [True,version,True], 'R01 theme and foundation recognized')
        roles=s.request('admin',after=r'''
            $users=[];
            foreach(['editor','author','contributor','subscriber'] as $role) {
                $user=wp_insert_user(['user_login'=>'test_'.$role,'user_pass'=>bin2hex(random_bytes(26)),'role'=>$role]);
                $users[$role]=[$user,user_can($user,\YTNews\Access::NEWSLETTERS)];
            }
            echo json_encode($users);
        ''').json
        check(all(isinstance(actor,int) and actor>1 and not granted for actor,granted in roles.values()), 'R02 four ordinary WordPress roles denied')
        base = s.request('ajax')
        ordinary = s.preview('/?page_id=2',base.customizer['session'])
        check(ordinary.customizer['page']['id']==2 and param(base.config['route'],'action')=='yootheme', 'R02 native page baseline')
        s.request('admin',after=r"""set_transient('yootheme_session_'.wp_create_nonce('yootheme_session'),['config'=>[],'fixture'=>'unchanged'],300);""")
        before = webstate(s)
        bad = s.request('post',post={'action':'yt_news_start_draft','draft':'0','title':'Not permitted'})
        check(bad.status == 403,'R02 create requires nonce')
        go = start(s)
        check(go.status == 303 and param(go.location,'section')=='builder','R01 create and launch')
        shell = s.request('ajax',go.location)
        url = param(go.location,'site')
        check(shell.status==200 and 'admin/js/customizer.js' in shell.body and shell.customizer['version']==version, 'R01 installed native customizer')
        check(param(shell.config['route'],'action')=='yt_news_builder' and list(shell.customizer['sections'])==['builder'], 'R02 private route and toolbar')
        check(not boot('styler',shell)['update'] and not shell.customizer['config']['style'], 'R02 no site style generation')
        elements = boot('builder',shell)['elements']
        check(sorted(elements)==sorted(['layout','section','row','column','headline','text']), 'R01 scoped native elements')
        check(all(list(elements[k]['fields'])==['content'] for k in ['headline','text']), 'R01 only content controls')
        check(api(s,shell,'theme/styles').json == [] and api(s,shell,'builder/schema').json == {}, 'R02 startup reads isolated')
        check(api(s,shell,'customizer',{'config':{'fake':'issue'}}).status==403, 'R02 global configuration write refused')
        check(api(s,shell,'theme/style',{}).status==403, 'R02 website style write refused')
        check(s.request('ajax',go.location,uid=0).status==403,'R02 anonymous editor denied')
        check(s.request('ajax',go.location,uid=roles['editor'][0]).status==403,'R02 WordPress editor denied even with copied link')
        check(s.request('ajax',url).status==403,'R02 direct preview GET denied')
        check(canvas(s,url,shell,uid=0).status==403,'R02 anonymous preview denied')
        check(canvas(s,url,shell,{'config':[{'value':'change'}]}).status==403,'R02 website configuration refused in preview')
        check(canvas(s,url,shell,{'page':{'id':2}}).status==403,'R02 wrong preview subject refused')
        initial = canvas(s,url,shell)
        check(initial.status==200 and 'page#0' in initial.body and 'Your first headline' in initial.body,'R01 starter visual preview and native IDs')
        check('no-store' in str(initial.headers.get('cache-control')) and 'no-referrer' in str(initial.headers.get('referrer-policy')),'R02 preview caching and referer controls')
        page = initial.customizer['page']
        ident = page['id']
        check(ident != 2 and page['title']=='Private issue' and not page['preview'],'R01 initial draft identity')
        other = s.request('ajax',go.location)
        check(shell.config['route']!=other.config['route'],'R01 duplicated tabs get distinct save identities')
        check(save(s,shell,page,token='wrong').status==403 and save(s,shell,page,uid=0).status==403,'R02 missing authority or bad save nonce refused')
        check(save(s,shell,dict(page,id=2)).status==403,'R02 cannot save over a website page')
        check(save(s,shell,page,overwrite=True).status==403,'R01 force overwrite refused')
        changed=deepcopy(page)
        headline,text=leaves(changed)
        headline['props']['content']='Changed headline'
        text['props']['content']='<p>Saved body — café</p>'
        edit={'page':{'id':ident,'content':changed['content']}}
        result=canvas(s,url,shell,edit)
        check(result.customizer['page']['preview'] and 'Changed headline' in result.body,'R01 transient edit visible')
        cancel=canvas(s,url,shell,{'page':{}})
        check(cancel.customizer['page']==page and 'Changed headline' not in cancel.body,'R01 cancel discards transient edits')
        unsupported=deepcopy(changed)
        leaves(unsupported)[1]['props']['content']='<script>neverRun()</script>'
        warning=canvas(s,url,shell,{'page':unsupported})
        check('neverRun' not in warning.body and 'last saved draft' in warning.body and warning.customizer['page']['preview'], 'R02 unsupported markup cannot enter preview')
        check(save(s,shell,unsupported).status==422,'R01 invalid edit refused without losing original')
        persisted=save(s,shell,result.customizer['page'])
        check(persisted.status==200 and persisted.json['id']==ident and persisted.json['collision']!=page['collision'], 'R01 first save')
        check(save(s,shell,changed).status==409,'R01 replay refused')
        fresh=canvas(s,url,shell,edit).customizer['page']
        check(save(s,other,fresh).status==409,'R01 duplicate tab cannot overwrite via refreshed collision')
        leaves(fresh)[1]['props']['content']='<p>Second edit — café</p>'
        check(save(s,shell,fresh).status==200,'R01 second save in same editor')
        again=start(s,ident)
        reopened=s.request('ajax',again.location)
        view=canvas(s,param(again.location,'site'),reopened)
        check(view.customizer['page']['content']==fresh['content'] and 'Second edit' in view.body, 'R01 reopen exact edited layout')
        check('>3</td>' in screen(s).body, 'R01 revision advanced only on two saves')
        check(before==webstate(s), 'R02 theme, widgets, existing page and ordinary unsaved editor settings unchanged')
        group=s.request('admin',after=r"""
            $pt='yt_news_draft';$id=\YTNews\NewsletterDrafts::recent()[0]['id'];
            $rest=rest_get_server()->get_routes();
            echo json_encode([get_post_type_object($pt)->publicly_queryable,
                isset($rest['/wp/v2/'.$pt]),is_post_type_viewable($pt),
                in_array($pt,get_post_types(['public'=>true]),true),
                current_user_can('edit_post',$id),current_user_can('delete_post',$id),
                get_post($id)->post_content,get_post_meta($id,'_yt_news_draft_history_v1',true)]);
        """)
        check(group.json==[False,False,False,False,False,False,'',''],'R02 no public query, REST, core edit, deletion, body or metadata')
        # The search template itself reflects the search term. Check the actual results
        # and a distinct canary from the paragraph, not the reflected query.
        anon=s.request('preview','/?s=Changed+headline',uid=0,
            early=r'''add_action('wp',function(){global $wp_query; if (in_array('yt_news_draft',wp_list_pluck($wp_query->posts,'post_type'),true)) throw new RuntimeException('Draft returned in search');});''')
        check(anon.status==200 and 'Private issue' not in anon.body and 'Second edit' not in anon.body,'R02 no draft record or body in ordinary search')
        direct=s.request('preview','/?post_type=yt_news_draft&p='+str(ident),uid=0)
        check('Changed headline' not in direct.body and 'Private issue' not in direct.body and 'Second edit' not in direct.body,'R02 anonymous record URL never serves content')
        checks=s.request('admin',after=r'''
            $type='yt_news_draft';
            $maps=new WP_Sitemaps_Posts();
            $q=new WP_Query(['post_type'=>'any','s'=>'Private issue','feed'=>'rss2']);
            echo json_encode([isset($maps->get_object_subtypes()[$type]),in_array($type,wp_list_pluck($q->posts,'post_type'),true)]);
        ''',uid=0)
        check(checks.json==[False,False],'R02 absent from sitemap post types and feed results')
        normal=s.request('ajax')
        normalview=s.preview('/?page_id=2',normal.customizer['session'])
        check(normal.config['route']==base.config['route'] and 'layout' in normal.customizer['sections'] and len(boot('builder',normal)['elements'])>6, 'R02 normal editor keeps its own controls and routes')
        check(ordinary.customizer['page']==normalview.customizer['page'] and 'Changed headline' not in normalview.body, 'R02 original web page still opens unchanged')
        check('Private issue' not in normal.body and 'Changed headline' not in normal.body, 'R02 no draft data in website editing session')
        check(s.request('admin',after=r"""echo get_option(\YTNews\Foundation::STATE)['dispatch_inhibited']?'locked':'open';""").body=='locked','P17 dispatch stays inhibited')
        print('M02 server checks:',count,'passed, 0 failed')
