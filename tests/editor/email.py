"""M02 email preview and downloads on a disposable WordPress site. See README.md."""
import re
import sys
from hashlib import sha256
from html.parser import HTMLParser
from urllib.parse import urlparse

from harness import BASE, Site
import roundtrip as editor
from roundtrip import canvas, check, leaves, param, replace_existing, save, screen, start, webstate, wp_image


VERSION = r"""echo get_file_data(WP_PLUGIN_DIR.'/yt-news/yt-news.php',['v'=>'Version'])['v'];"""
SCREEN = r"""\YTNews\NewsletterAdmin::screen();"""
# Remove only newsletter authority, leaving the same session and its nonces intact.
DENY = r"""
    add_filter('map_meta_cap', static function ($caps, $cap) {
        return $cap === 'yt_news_edit_newsletters' ? ['do_not_allow'] : $caps;
    }, 100, 2);
"""
COPY = 'Seeds & seedlings — café'
PROFILE = dict(subject='Private issue', sender='YT News', lang='en', dir='ltr',
               reply='reply@example.invalid', contact='contact@example.invalid',
               width='600', padding='24', gap='16', accent='#135E96', font='Arial')
PROFILE['from'] = 'news@example.invalid'


class Document(HTMLParser):
    """Decode HTML once at each boundary, including the nested srcdoc document."""
    def __init__(self, source):
        super().__init__()
        self.tags = []
        self.forms = {}
        self.form = self.select = None
        self.text = []
        self.plain = []
        self.in_plain = False
        self.feed(source)
        self.close()

    def handle_starttag(self, tag, attrs):
        attrs = dict(attrs)
        self.tags.append((tag, attrs))
        if tag == 'pre' and attrs.get('id') == 'yt-news-plain':
            self.in_plain = True
        if tag == 'form' and 'id' in attrs:
            self.form = self.forms[attrs['id']] = {}
        if self.form is not None:
            if tag == 'input' and 'name' in attrs and 'disabled' not in attrs:
                self.form[attrs['name']] = attrs.get('value', '')
            if tag == 'select':
                self.select = attrs.get('name')
            if tag == 'option' and self.select and ('selected' in attrs or self.select not in self.form):
                self.form[self.select] = attrs.get('value', '')

    def handle_endtag(self, tag):
        if tag == 'form':
            self.form = None
        if tag == 'select':
            self.select = None
        if tag == 'pre':
            self.in_plain = False

    def handle_data(self, data):
        self.text.append(data)
        if self.in_plain:
            self.plain.append(data)

    def all(self, tag):
        return [attrs for name, attrs in self.tags if name == tag]


def inspect_preview(site, url, revision, profile):
    response = site.request('admin', uri=url, after=SCREEN)
    doc = Document(response.body)
    frames = doc.all('iframe')
    check(response.status == 200 and len(frames) == 1 and frames[0].get('sandbox') == ''
          and frames[0].get('referrerpolicy') == 'no-referrer' and 'srcdoc' in frames[0]
          and 'src' not in frames[0], 'Private sandboxed email preview')
    controls = {i.get('id') for i in doc.all('input') if i.get('type') == 'radio' and i.get('name') == 'yt-view'}
    check(controls == {'yt-view-desktop', 'yt-view-mobile', 'yt-view-text'}
          and controls <= {label.get('for') for label in doc.all('label')}, 'Desktop, mobile and text choices have labels')
    nested = Document(frames[0]['srcdoc'])
    check(any(m.get('http-equiv', '').lower() == 'content-security-policy'
              and "default-src 'none'" in m.get('content', '') for m in nested.all('meta')),
          'Email preview has a restrictive content security policy')
    check(all(tag not in {'script', 'form', 'iframe', 'object', 'embed', 'base', 'link'}
              and not any(k.startswith('on') or k in {'href', 'action', 'formaction'} for k in attrs)
              and attrs.get('http-equiv', '').lower() != 'refresh' for tag, attrs in nested.tags),
          'No active links, scripts, forms or redirects in the sandbox')
    check(COPY in ''.join(nested.text) and COPY in ''.join(doc.plain) and not doc.all('script'),
          'Both previews contain the saved Unicode text without requiring scripts')
    for form_id, action in [('yt-news-download', 'yt_news_download_email'),
                            ('yt-news-settings', 'yt_news_email_settings')]:
        forms = [f for f in doc.all('form') if f.get('id') == form_id]
        fields = doc.forms.get(form_id, {})
        check(len(forms) == 1 and forms[0].get('method', '').lower() == 'post'
              and forms[0].get('action') == BASE + '/wp-admin/admin-post.php'
              and fields.get('action') == action and fields.get('_wpnonce')
              and fields.get('draft') == param(url, 'preview') and fields.get('revision') == str(revision),
              form_id + ' submits the correct draft and revision by POST')
    download = doc.forms['yt-news-download']
    form = doc.forms['yt-news-settings']
    check(re.fullmatch('[a-f0-9]{64}', download.get('digest', ''))
          and {b.get('value') for b in doc.all('button') if b.get('name') == 'format'
               and 'disabled' not in b} == {'html', 'text'}, 'Two download controls bound to one digest')
    check(all(form.get('profile[' + k + ']') == v for k, v in profile.items()),
          'Profile fields match the saved draft')
    settings = {k: form[k] for k in ('action', '_wpnonce', 'draft', 'revision')}
    return download, dict(settings, profile=profile), (nested, ''.join(doc.plain))


def exported(site, download, preview, profile):
    nested, plain = preview
    files = {}
    for kind, extension in [('html', '.html'), ('text', '.txt')]:
        response = site.request('post', post=dict(download, format=kind))
        disposition = str(response.headers.get('content-disposition', []))
        filename = 'yt-news-{}-r{}{}'.format(download['draft'], download['revision'], extension)
        mime = 'text/html' if kind == 'html' else 'text/plain'
        check(response.status == 200 and 'attachment' in disposition and filename in disposition
              and mime + '; charset=UTF-8' in str(response.headers.get('content-type'))
              and 'nosniff' in str(response.headers.get('x-content-type-options'))
              and 'no-store' in str(response.headers.get('cache-control')), kind + ' private attachment')
        body = files[kind] = response.body
        check(all(body.count('#yt-news-unsubscribe-' + scope) == 1 for scope in ('list', 'all'))
              and all(profile[k] in body for k in ('sender', 'from', 'contact')),
              kind + ' includes sender details and inert unsubscribe markers')
        check(not any(item in body for item in (download['_wpnonce'], download['digest'],
                  '/wp-admin/', 'customizer_session', 'wp-content/themes/', 'admin@example.invalid')),
              kind + ' contains no administrator address, credentials or theme references')
    html = Document(files['html'])
    text = files['text']
    canonical = site.request('admin', after=r"""
        $draft = \YTNews\NewsletterDrafts::find(%d);
        $images = \YTNews\NewsletterMedia::inspect($draft['layout'])['images'];
        $artifact = \YTNews\NewsletterRenderer::render($draft, $images)['artifact'];
        echo json_encode([$artifact->digest, hash('sha256', $artifact->html), hash('sha256', $artifact->text)]);
    """ % int(download['draft'])).json
    check(canonical == [download['digest'], sha256(files['html'].encode()).hexdigest(),
                        sha256(text.encode()).hexdigest()], 'Both files match the canonical draft render byte for byte')
    # Preserve all formatting and content. Ignore only the added policy tags and link changes.
    expected = [(tag, attrs.copy()) for tag, attrs in html.tags]
    for tag, attrs in expected:
        if tag == 'a':
            attrs.pop('href', None)
            attrs['aria-disabled'] = 'true'
    actual = [(tag, attrs) for tag, attrs in nested.tags
              if not (tag == 'meta' and ('http-equiv' in attrs or attrs.get('name') == 'referrer'))]
    check(expected == actual and html.text == nested.text, 'HTML preview preserves all layout, styles and copy')
    check(text.replace('\r\n', '\n') == plain.replace('\r\n', '\n') and 'Seeds &amp; seedlings' in files['html']
          and COPY in ''.join(html.text), 'Text matches its preview and HTML escapes the original copy once')
    check(any(a.get('href') == 'https://example.org/' for a in html.all('a'))
          and 'https://example.org/' in text and not html.all('script') and not html.all('form'),
          'The exported HTML and text retain the button destination')
    for kind, contents in [('HTML', ''.join(html.text)), ('Text', text)]:
        offsets = [contents.find(word) for word in (COPY, 'Water early', 'Help the bees', 'Read the garden guide')]
        check(min(offsets) >= 0 and offsets == sorted(offsets), kind + ' columns retain reading order')
    return files


def denied(response, label, status=403):
    check(response.status == status and 'content-disposition' not in response.headers
          and 'Seeds' not in response.body and 'yt-news-download' not in response.body, label)


def exercise(site, candidate, upgrading):
    ready = site.request('admin', after=r"""
        global $wpdb;
        $foundation = new \YTNews\Foundation($wpdb);
        $foundation->initialize();
        echo json_encode([$foundation->readiness()['ready'], \YTNews\NewsletterEditor::allowed()]);
    """)
    check(ready.json == [True, True], 'WordPress and private editor ready')
    if upgrading:
        check(site.request('admin', after=VERSION).body == '0.1.0-alpha.44', 'Prior archive active')
    site.request('admin', after=r"""
        set_transient('yootheme_session_'.wp_create_nonce('yootheme_session'), ['config'=>[], 'fixture'=>'unchanged'], 600);
    """)
    before = webstate(site)
    opened = start(site, layout='sample')
    check(opened.status == 303, 'Open two-column starter')
    shell = site.request('ajax', opened.location)
    page = canvas(site, param(opened.location, 'site'), shell).customizer['page']
    leaves(page)[1]['props']['content'] = '<p>Seeds &amp; seedlings — café</p>'
    check(save(site, shell, page).status == 200, 'Save sample using the installed builder')
    if upgrading:
        replace_existing(site, candidate)
    check(site.request('admin', after=VERSION).body == '0.1.0-alpha.109', 'Candidate active')
    url = BASE + '/wp-admin/admin.php?page=yt-news-newsletters&preview=' + str(page['id'])
    listing = Document(screen(site).body)
    check(any(a.get('href') == url for a in listing.all('a')) and 'Preview email' in listing.text,
          'Draft table links directly to the saved preview')
    denied(site.request('admin', uri=url, after=SCREEN, early=DENY), 'Preview requires newsletter permission')
    download, settings, preview = inspect_preview(site, url, 2, PROFILE)
    files = exported(site, download, preview, PROFILE)
    for request in [dict(download, format='html'), settings]:
        denied(site.request('post', post=dict(request, _wpnonce='wrong')), request['action'] + ' requires valid nonce')
        denied(site.request('post', post=request, early=DENY), request['action'] + ' requires newsletter permission')
        denied(site.request('post', post=request, method='GET'), request['action'] + ' refuses GET')
    denied(site.request('post', post=dict(download, digest='0' * 64, format='text')), 'Modified digest refused')
    denied(site.request('post', post=dict(download, format='invalid')), 'Unknown file format refused')
    for key, bad in [('width', '560px'), ('subject', 'New\nheader'), ('from', 'newsletter@example.org')]:
        invalid = dict(settings, profile={**PROFILE, key: bad})
        denied(site.request('post', post=invalid), 'Invalid profile field refused: ' + key, 422)

    profile = dict(PROFILE, subject='New garden issue', sender='Garden Club', width='560', font='Georgia')
    saved = site.request('post', post=dict(settings, profile=profile))
    check(saved.status == 303 and urlparse(saved.location).path == '/wp-admin/admin.php'
          and param(saved.location, 'page') == 'yt-news-newsletters'
          and param(saved.location, 'preview') == str(page['id']), 'Profile save redirects to the same draft preview')
    denied(site.request('post', post=settings), 'Stale settings cannot overwrite a new revision', 409)
    denied(site.request('post', post=dict(download, format='text')), 'Old download refused after profile edit', 409)
    new, _, preview = inspect_preview(site, url, 3, profile)
    changed = exported(site, new, preview, profile)
    check(new['digest'] != download['digest'] and all(changed[k] != files[k] for k in changed)
          and 'Georgia' in changed['html'] and '560' in changed['html'], 'New revision changes both artifacts and HTML style')

    reopened = start(site, page['id'])
    shell = site.request('ajax', reopened.location)
    fresh = canvas(site, param(reopened.location, 'site'), shell).customizer['page']
    check(fresh['content'] == page['content'], 'Profile save preserved the editable layout')
    _, src = wp_image(site)
    leaves(fresh).append({'type': 'image', 'props': {'image': 'wp-content/uploads/2026/12/garden.png',
                         'image_alt': 'Garden in spring'}})
    check(save(site, shell, fresh).status == 200, 'Builder saved an attachment after the profile edit')
    denied(site.request('post', post=dict(new, format='html')), 'Old download refused after content edit', 409)
    latest, _, preview = inspect_preview(site, url, 4, profile)
    files = exported(site, latest, preview, profile)
    check(any(i.get('src') == src and i.get('alt') == 'Garden in spring' for i in Document(files['html']).all('img'))
          and 'Garden in spring' in files['text'], 'Local image resolves to HTTPS and has a plain text alternative')
    # Add a valid PNG text chunk without changing the address, dimensions or draft revision.
    site.request('admin', after=r"""
        $file = WP_CONTENT_DIR.'/uploads/2026/12/garden.png';
        $png = file_get_contents($file);
        $chunk = "tEXtTitle\0Garden";
        $extra = pack('N', strlen($chunk) - 4).$chunk.pack('N', crc32($chunk));
        file_put_contents($file, substr($png, 0, -12).$extra.substr($png, -12));
    """)
    denied(site.request('post', post=dict(latest, format='html')), 'Changed image bytes invalidate the digest', 409)
    site.request('admin', after=r"""unlink(WP_CONTENT_DIR.'/uploads/2026/12/garden.png');""")
    denied(site.request('post', post=dict(latest, format='html')), 'Missing original prevents stale image export', 422)
    check(before == webstate(site), 'Theme settings, widgets, existing page and native editor session unchanged')
    check(site.request('admin', after=r"""echo get_option(\YTNews\Foundation::STATE)['dispatch_inhibited']?'locked':'open';""").body == 'locked',
          'Dispatch stays inhibited')


if __name__ == '__main__':
    if not __debug__ or len(sys.argv) not in (3, 4):
        raise SystemExit('Run with assertions enabled: python3 tests/editor/email.py CANDIDATE.zip 59 [PRIOR.zip]')
    try:
        with Site(plugin=sys.argv[3] if len(sys.argv) == 4 else sys.argv[1], theme=sys.argv[2]) as site:
            exercise(site, sys.argv[1], len(sys.argv) == 4)
    except Exception as error:
        # Harness exceptions may contain PHP logs, tokens or response bodies.
        trace = error.__traceback__
        while trace.tb_next and trace.tb_next.tb_frame.f_code.co_filename == __file__:
            trace = trace.tb_next
        raise SystemExit(f'FAIL at email.py:{trace.tb_lineno} ({type(error).__name__}) after {editor.count} checks') from None
    print('M02 email checks:', editor.count, 'passed, 0 failed')
