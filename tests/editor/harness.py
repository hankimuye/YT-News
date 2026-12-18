import os, re, secrets, shutil, sys, json, zipfile, subprocess, base64, urllib.parse
from pathlib import Path
from dataclasses import dataclass
HERE=Path(__file__).resolve().parent
BASE='https://fixture.example.invalid'
DENY='header,headers_list,header_remove,mail,curl_exec,curl_multi_exec,fsockopen,pfsockopen,stream_socket_client,socket_connect,proc_open,shell_exec,system,passthru,exec,popen,pcntl_exec'
@dataclass
class Reply:
    body: str
    status: int
    headers: dict
    actions: dict
    stderr: str
    @property
    def customizer(self):
        m=re.search(r'yootheme\.customizer\s*=\s*JSON.parse\(atob\("([^"]+)"\)\)', self.body)
        return json.loads(base64.b64decode(m.group(1))) if m else None
    @property
    def config(self):
        m=re.search(r'yootheme\.config\s*=\s*(?=\{)', self.body)
        return json.JSONDecoder().raw_decode(self.body[m.end():])[0] if m else None
    @property
    def json(self):
        return json.loads(self.body)
    @property
    def location(self):
        return self.headers.get('location',['Location: '])[0].split(':',1)[1].strip()
class Site:
    def __init__(self, plugin=None, theme='59'):
        assert os.getenv('YT_NEWS_DISPOSABLE')=='yes'
        self.work=Path(os.environ['YT_NEWS_WP_SCRATCH']).resolve()/('ytcore_'+secrets.token_hex(6))
        self.plugin=plugin
        self.theme=theme
        self.env=os.environ.copy()
        self.env['YT_NEWS_WP_WORK']=str(self.work)
        self.env['TMPDIR']=str(self.work/'tmp')
    def __enter__(self):
        try:
            self.work.mkdir(mode=0o700)
            for sub in ['tmp','wp-content/mu-plugins','wp-content/plugins','wp-content/themes']:
                (self.work/sub).mkdir(parents=True,exist_ok=True)
            core=Path(self.env['YT_NEWS_WP_CORE'])
            assert not (core/'wp-config.php').exists()
            shutil.copytree(core,self.work,dirs_exist_ok=True)
            extra=os.environ.get('YT_NEWS_WP_EXTRA')
            if extra: shutil.copytree(extra,self.work,dirs_exist_ok=True)
            shutil.copyfile(HERE/'guard.php',self.work/'wp-content/mu-plugins/guard.php')
            shutil.copyfile(HERE/'fixture-config.php',self.work/'wp-config.php')
            assert self.theme in ['58','59']
            shutil.copytree(Path(os.environ['YT_NEWS_THEME_ROOT'])/self.theme/'yootheme',self.work/'wp-content/themes/yootheme')
            (self.work/'seed').write_bytes(secrets.token_bytes(40))
            if self.plugin:
                p=Path(self.plugin)
                if p.is_file():
                    with zipfile.ZipFile(p) as z:
                        assert all(i.startswith('yt-news/') and '..' not in i.split('/') and '\\' not in i for i in z.namelist())
                        z.extractall(self.work/'wp-content/plugins')
                else:
                    assert (p/'yt-news.php').is_file()
                    shutil.copytree(p,self.work/'wp-content/plugins/yt-news')
            for phase in ('install','activate'):
                result=self.request(phase)
                if result.body.strip()!=phase+('d' if phase=='activate' else 'ed'):
                    raise RuntimeError(f'{phase} failed: {result.status}, {result.body[:200]}')
            return self
        except BaseException:
            self.__exit__()
            raise
    def __exit__(self,*args):
        if self.work.is_dir():shutil.rmtree(self.work)
    def request(self,phase='admin',uri=None,*,uid=1,post=None,raw=None,method=None,headers=None,cookies=None,early='',after='',strict=True):
        if uri is None:
            uri={'admin':'/wp-admin/admin.php','ajax':'/wp-admin/admin-ajax.php?action=yootheme&yootheme=customizer','post':'/wp-admin/admin-post.php'}.get(phase,'/')
        if uri.startswith(BASE):
            uri=uri[len(BASE):]
        assert uri.startswith('/') and not uri.startswith('//')
        if raw is not None and not isinstance(raw,str):raw=json.dumps(raw)
        for k,txt in [('early',early),('after',after)]:
            p=self.work/(k+'.php')
            p.unlink(missing_ok=True)
            if txt: p.write_text(txt if txt.startswith('<?php') else '<?php\n'+txt)
        data=dict(uid=uid,phase=phase,uri=uri,post=post,raw=raw,cookies=cookies,headers=headers,method=method or ('POST' if post is not None or raw is not None else 'GET'))
        cmd=[self.env['YT_NEWS_PHP'],'-d','disable_functions='+DENY,'-d','allow_url_fopen=0','-d','sendmail_path=/bin/false','-d','memory_limit=384M','-d','error_reporting=-1','-d','error_log=/dev/stderr','-d','log_errors=1','-d','display_errors=stderr',str(HERE/'launch.php')]
        log=self.work/'headers.json'; log.unlink(missing_ok=True)
        r=subprocess.run(cmd,cwd=self.work,env=self.env,timeout=60,input=json.dumps(data).encode(),capture_output=True)
        err=r.stderr.decode(errors='replace')
        if r.returncode or (strict and err) or not log.exists():
            raise RuntimeError(f'{phase} code {r.returncode}'+err[:1200])
        return Reply(body=r.stdout.decode(errors='replace'),stderr=err,**json.loads(log.read_text()))
    def preview(self,uri,session,customizer=None,**kwargs):
        data={'customizer_session':session,'customizer':base64.b64encode(json.dumps(customizer or {'config':[]}).encode()).decode()}
        return self.request('preview',uri,post=data,**kwargs)
