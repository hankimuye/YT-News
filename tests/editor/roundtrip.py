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

def screen(site, new=False):
    uri = '/wp-admin/admin.php?page=yt-news-newsletters' + ('&new=1' if new else '')
    return site.request('admin',uri,after=r'\YTNews\NewsletterAdmin::screen();')

def visible_revisions(site):
    rows = re.findall(r'<tr\b[^>]*\bid="yt-news-newsletter-(\d+)"[^>]*>(.*?)</tr>', screen(site).body, re.S)
    revisions = {}
    for key, row in rows:
        cell = re.search(r'<td\b[^>]*>(.*?)</td>', row, re.S)
        assert cell and key not in revisions
        value = re.sub(r'<[^>]*>', '', cell.group(1)).strip()
        match = re.fullmatch(r'Revision\s+(\d+)', value)
        assert match, 'Expected a labelled revision cell'
        revisions[key] = int(match.group(1))
    return revisions

def start(site, draft=0, layout="simple"):
    forms = re.findall(r'<form\b[^>]*>(.*?)</form>', screen(site, new=not draft).body, re.S)
    form, = [f for f in forms if 'value="yt_news_start_draft"' in f and f'name="draft" value="{draft}"' in f]
    nonce, = re.findall('name="_wpnonce" value="([^"]+)"', form)
    return site.request('post',post={'action':'yt_news_start_draft','draft':str(draft),
        '_wpnonce':nonce,'title':'Private issue','layout':layout})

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

def wp_image(site):
    return site.request('admin',after=r'''
        $file = '2026/12/garden.png';
        $dir = wp_upload_dir('2026/12');
        $local = $dir['basedir'].'/'.$file;
        if(!wp_mkdir_p(dirname($local))) {throw new RuntimeException('fixture path');}
        file_put_contents($local,base64_decode('iVBORw0KGgoAAAANSUhEUgAAABAAAAAQCAIAAACQkWg2AAAAGklEQVR42mPUqNjHQApgYiARjGoY1TB0NAAAYNoBfpfVQJ8AAAAASUVORK5CYII='));
        $id=wp_insert_attachment(['post_mime_type'=>'image/png','post_title'=>'Garden fixture','post_status'=>'inherit'],$local,0,true);
        if(is_wp_error($id)) {throw new RuntimeException('fixture attachment');}
        wp_update_attachment_metadata($id,['file'=>$file,'width'=>16,'height'=>16,'sizes'=>[]]);
        echo json_encode([$id,wp_get_attachment_url($id)]);
    ''').json

def expanded(s):
    check('name="layout" value="sample" checked' in screen(s, new=True).body,'R04 two-column starter offered')
    check(start(s,layout='unknown').status==403,'R04 unrecognized starter rejected')
    go=start(s,layout='sample')
    check(go.status==303,'R04 create two-column starter')
    shell=s.request('ajax',go.location)
    url=param(go.location,'site')
    initial=canvas(s,url,shell)
    check(initial.status==200 and 'Water early' in initial.body and 'Help the bees' in initial.body
        and 'Read the garden guide' in initial.body and '<hr' in initial.body,'R04 two articles, divider and call to action in native canvas')
    page=initial.customizer['page']
    rows=page['content']['children'][0]['children']
    check(len(rows)==3 and len(rows[1]['children'])==2 and rows[1]['props']['layout']=='1-2,1-2','R04 equal halves in sample')
    button=rows[2]['children'][0]['children'][0]
    check(button['children'][0]['props']['link']=='https://example.org/' and 'href="https://example.org/' not in initial.body,
        'S06 sample link preserved in source and inert in canvas')
    for split in ['1-3,2-3','2-3,1-3']:
        rows[1]['props']['layout']=split
        for column, width in zip(rows[1]['children'],split.split(',')):
            column['props']['width_medium']=width
        side=canvas(s,url,shell,{'page':page})
        check(side.status==200 and side.customizer['page']['content']==page['content']
            and 'last saved draft' not in side.body,'R04 native asymmetric columns '+split)
    button['children'][0]['props']['content']='Plan a garden'
    button['children'].append({'type':'button_item','props':{'content':'See flowers','link':'https://example.org/flowers','button_style':'secondary'}})
    paragraph=rows[1]['children'][0]['children'][1]
    paragraph['props']['content']='<p>Early <a href="https://example.org/water">watering</a></p><ol><li>Roses</li><li>Peas</li></ol>'
    header=rows[1]['children'][1]['children'][0]
    header['props'].update(title_element='h3',text_align='center',link='https://example.org/bees')
    aid,src=wp_image(s)
    check(aid>0 and src.endswith('/wp-content/uploads/2026/12/garden.png'),'R13 real uploaded attachment created')
    image={'type':'image','props':{'image':'wp-content/uploads/2026/12/garden.png','image_alt':'A blue watering can',
            'link':'https://example.org/garden','image_width':'60','text_align':'center'}}
    rows[1]['children'][0]['children'].append(image)
    edit=canvas(s,url,shell,{'page':page})
    check(edit.status==200 and 'A blue watering can' in edit.body and 'Plan a garden' in edit.body and 'See flowers' in edit.body
        and 'last saved draft' not in edit.body,'R04 two buttons and image preview')
    check('src="'+src+'"' in edit.body and 'srcset=' not in edit.body and 'no-referrer' in edit.body
        and 'https://example.org/' not in edit.body and edit.body.count('aria-disabled="true"')>=5,'R13 original image only, links inactive in canvas')
    changed=edit.customizer['page']
    check(save(s,shell,changed).status==200,'R04 five elements save using native data')
    again=start(s,page['id'])
    shell=s.request('ajax',again.location)
    url=param(again.location,'site')
    view=canvas(s,url,shell)
    fresh=view.customizer['page']
    check(fresh['content']==changed['content'] and 'Plan a garden' in view.body and 'See flowers' in view.body
          and 'A blue watering can' in view.body and 'Roses' in view.body and 'Peas' in view.body,
          'R01 expanded draft reopens unchanged')
    for key,bad in [('link','javascript:privateCanary()'),('image','https://privateCanary.example/wp-content/uploads/2026/12/garden.png'),
                    ('image','wp-content/uploads/2026/12/privateCanary.png'),('image_alt','<img onerror=privateCanary()>')]:
        copy=deepcopy(fresh)
        copy['content']['children'][0]['children'][1]['children'][0]['children'][-1]['props'][key]=bad
        rejected=save(s,shell,copy)
        check(rejected.status==422 and 'privateCanary' not in rejected.body and 'Image' in rejected.json,
              'R07 invalid image value rejected without reflecting input')
        response=canvas(s,url,shell,{'page':copy})
        check('privateCanary' not in response.body and 'last saved draft' in response.body
              and response.customizer['page']['content']==fresh['content'],'R13 safe last saved preview on unsupported image')
    more=deepcopy(fresh)
    leaves(more).append({'type':'newsletter','props':{'content':'privateCanary'}})
    denied=save(s,shell,more)
    check(denied.status==422 and 'Row 1' in denied.json and 'privateCanary' not in denied.body,
          'R07 unsupported element rejected with exact row')
    check(canvas(s,url,shell).customizer['page']==fresh, 'R01 no revision or content change on invalid saves')
    s.request('admin',after=r"""unlink(WP_CONTENT_DIR.'/uploads/2026/12/garden.png');""")
    check(canvas(s,url,shell).status==422 and start(s,page['id']).status==422 and save(s,shell,fresh).status==422,
          'R13 missing original stops reopening, serving or saving a stale image')


def replace_existing(site, archive):
    import zipfile
    with zipfile.ZipFile(archive) as source:
        assert 'yt-news/yt-news.php' in source.namelist() and not source.testzip()
        assert all(p.startswith('yt-news/') and '..' not in p.split('/') and chr(92) not in p for p in source.namelist())
        folder=site.work/'wp-content/plugins'
        (folder/'yt-news').rename(site.work/'prior-plugin')
        source.extractall(folder)

def previous_draft(site, archive):
    version=r'''echo get_file_data(WP_PLUGIN_DIR.'/yt-news/yt-news.php',['v'=>'Version'])['v'];'''
    check(site.request('admin',after=version).body=='0.1.0-alpha.43','P10 original archive active')
    opened=start(site)
    before=site.request('ajax',opened.location)
    data=canvas(site,param(opened.location,'site'),before).customizer['page']
    leaves(data)[0]['props']['content']=''
    leaves(data)[1]['props']['content']='<p>Saved in the first editor.</p>'
    check(save(site,before,data).status==200,'R01 earlier draft saved in alpha.43')
    replace_existing(site,archive)
    check(site.request('admin',after=version).body=='0.1.0-alpha.101','P10 replacement archive active')
    again=start(site,data['id'])
    after=site.request('ajax',again.location)
    content=canvas(site,param(again.location,'site'),after).customizer['page']
    check(content['content']==data['content'] and visible_revisions(site)=={str(data['id']):2},'R01 prior draft, text and revision retained')
    check(save(site,after,content).status==422,'R07 earlier empty headline opens for correction but cannot be saved empty')
    leaves(content)[0]['props']['content']='Changed after upgrade'
    check(save(site,after,content).status==200 and visible_revisions(site)=={str(data['id']):3},'R01 prior draft remains editable')

if __name__ == '__main__':
    if not __debug__: raise RuntimeError('Assertions must be enabled')
    with Site(plugin=sys.argv[3] if len(sys.argv)>3 else sys.argv[1],theme=sys.argv[2]) as s:
        version = '5.0.'+sys.argv[2]
        print('M02 WordPress 7.0 / YOOtheme Pro', version)
        check('Create and open draft' not in screen(s, new=True).body, 'P02 no draft form until installation ready')
        init = s.request('admin',after=r"""
            global $wpdb;
            $f=new \YTNews\Foundation($wpdb);
            $f->initialize();
            echo json_encode([$f->readiness()['ready'],\YTNews\NewsletterEditor::version(),\YTNews\NewsletterEditor::allowed()]);
        """)
        check(init.json == [True,version,True], 'R01 theme and foundation recognized')
        if len(sys.argv)>3: previous_draft(s,sys.argv[1])
        roles=s.request('admin',after=r'''
            $users=[];
            foreach(['editor','author','contributor','subscriber'] as $role) {
                $user=wp_insert_user(['user_login'=>'test_'.$role,'user_pass'=>bin2hex(random_bytes(26)),'role'=>$role]);
                $users[$role]=[$user,user_can($user,\YTNews\Access::NEWSLETTERS)];
            }
            echo json_encode($users);
        ''').json
        check(all(isinstance(actor,int) and actor>1 and not granted for actor,granted in roles.values()), 'R02 four ordinary WordPress roles denied')
        limited=s.request('admin','/wp-admin/admin.php?page=yt-news-newsletters&new=1',uid=roles['subscriber'][0],after=r'''
            $user=wp_get_current_user();
            $user->add_cap('edit_theme_options');
            $user->add_cap(\YTNews\Access::NEWSLETTERS);
            \YTNews\NewsletterAdmin::screen();
            $user->remove_cap(\YTNews\Access::NEWSLETTERS);
            $user->remove_cap('edit_theme_options');
        ''')
        check('needs Media Library access' in limited.body and 'needs Media Library access' not in screen(s, new=True).body,
            'R04 editor without upload permission sees accurate image guidance')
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
        check('yt-news-builder' in shell.customizer['sections']['builder']['cls']
              and shell.body.count('id="yt-news-editor-navigation"')==1,
              'R02 signed editor marks the newsletter root and loads the navigation rule once')
        check(not boot('styler',shell)['update'] and not shell.customizer['config']['style'], 'R02 no site style generation')
        elements = boot('builder',shell)['elements']
        check(sorted(elements)==sorted(['layout','section','row','column','headline','text','image','button','button_item','divider']), 'R01 scoped native elements')
        check(all('source' not in field for item in elements.values() for field in (item['fields'] or {}).values())
            and all('panels' not in item for item in elements.values()),'R04 no dynamic sources or advanced layout panels')
        check(set(elements['row']['fields']['layout']['options'])=={'','1-2,1-2','1-3,2-3','2-3,1-3'}
            and 'justify' not in elements['headline']['fields']['text_align']['options'].values(),
            'R04 native grid choices match approved column ratios')
        check(elements['button']['fields']['content']['item']=='button_item' and 'media' not in elements['button']['fields']['content']
            and not elements['button_item']['element'] and elements['button']['element']
            and 'icon' not in elements['divider']['fields']['divider_style']['options'].values(),
            'R04 buttons use text-labelled child items and simple dividers')
        media=elements['image']['fields']['image']
        check(media['attrs']['readonly'] and not media['mediapicker']['photos'] and media['mediapicker']['type']==['image/jpeg','image/png','image/gif']
            and media['altRef']=='%name%_alt','R13 picker for local raster images with alternative text')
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
        revisions=visible_revisions(s)
        check(revisions.get(str(ident))==3 and list(revisions.values()).count(3)==(2 if len(sys.argv)>3 else 1),
              'R01 revision advanced only on two saves')
        expanded(s)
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
        ordinary_types=boot('builder',normal)['elements']
        check(ordinary_types==boot('builder',base)['elements'] and len(ordinary_types)>10
            and '1-3,1-3,1-3' in ordinary_types['row']['fields']['layout']['options']
            and 'icon' in ordinary_types['button_item']['fields'],'R04 standard editor catalog and controls unchanged')
        normalview=s.preview('/?page_id=2',normal.customizer['session'])
        check(normal.config['route']==base.config['route'] and 'layout' in normal.customizer['sections'] and len(boot('builder',normal)['elements'])>6, 'R02 normal editor keeps its own controls and routes')
        check(all('yt-news-editor-navigation' not in r.body and 'yt-news-builder' not in json.dumps(r.customizer)
                  for r in (base,normal)), 'R02 site builder navigation unchanged before and after editing')
        check(ordinary.customizer['page']==normalview.customizer['page'] and 'Changed headline' not in normalview.body, 'R02 original web page still opens unchanged')
        check('Private issue' not in normal.body and 'Changed headline' not in normal.body, 'R02 no draft data in website editing session')
        check(s.request('admin',after=r"""echo get_option(\YTNews\Foundation::STATE)['dispatch_inhibited']?'locked':'open';""").body=='locked','P17 dispatch stays inhibited')
        print('M02 server checks:',count,'passed, 0 failed')
