"""Only disposable test data crosses this loopback connection. The theme is a stub."""
import base64
from contextlib import contextmanager
from copy import deepcopy
from http.client import HTTPConnection
import json
from pathlib import Path
import re
import secrets
import socket
import subprocess
import time
from urllib.parse import urlencode


def _encode(value):
    return json.dumps(value, ensure_ascii=False, separators=(',', ':')).encode()


@contextmanager
def _server(php, work, env):
    root = work / 'empty-root'
    root.mkdir(mode=0o700)
    router = Path(__file__).with_name('editor-loopback.php').resolve()
    guard = secrets.token_hex(32)
    local = dict(env, RC_EDITOR_GUARD=guard)
    local.pop('PHP_CLI_SERVER_WORKERS', None)
    with socket.socket() as sock:
        sock.bind(('127.0.0.1', 0))
        port = sock.getsockname()[1]
    command = [str(php), '-d', 'disable_functions=mail', '-d', 'sendmail_path=/bin/false',
               '-d', 'allow_url_fopen=0', '-d', 'memory_limit=512M', '-d', 'display_errors=1',
               '-d', 'log_errors=0', '-S', f'127.0.0.1:{port}', '-t', str(root), str(router)]
    # Never print HTTP access logs, error bodies, cookies, draft data or signed query strings.
    with subprocess.Popen(command, cwd=work, env=local, stdout=subprocess.DEVNULL,
                          stderr=subprocess.DEVNULL, stdin=subprocess.DEVNULL) as server:
        def request(method, target, headers=None, body=None):
            if server.poll() is not None:
                raise SystemExit('FAIL editor loopback process exited')
            connection = HTTPConnection('127.0.0.1', port, timeout=20)
            try:
                connection.request(method, target, headers={'X-RC-Guard': guard, **(headers or {})}, body=body)
                response = connection.getresponse()
                return response.status, response.read(), response.getheader('Content-Type', '')
            finally:
                connection.close()
        try:
            for _ in range(100):
                try:
                    if request('GET', '/ready')[0] != 204:
                        raise SystemExit('FAIL editor loopback guard')
                    break
                except ConnectionRefusedError:
                    time.sleep(0.05)
            else:
                raise SystemExit('FAIL editor loopback startup')
            yield request
        finally:
            server.terminate()
            try:
                server.wait(timeout=5)
            except subprocess.TimeoutExpired:
                server.kill()


def editor_roundtrip(php, work, env, run):
    """Exercise the unmodified PHP input stream, cookie validation and authenticated AJAX hook."""
    if env.get('RC_WIZARD') != 'yes' or env.get('RC_THEME_MODE') != 'stub' or env.get('YT_NEWS_DISPOSABLE') != 'yes':
        raise SystemExit('FAIL editor fixture isolation')
    total = run('wizard_editor_prepare')
    state = work / 'editor-state.json'
    session = work / 'editor-session.json'
    expected = work / 'editor-expected.json'

    def check(ok, label):
        nonlocal total
        if not ok:
            raise SystemExit('FAIL ' + label)
        total += 1
        print('PASS ' + label, flush=True)

    try:
        initial = json.loads(session.read_bytes())
        seed = 'yt-news-template-' + json.loads(state.read_bytes())['seed']
        with _server(php, work, env) as request:
            def ajax(endpoint, data=None, *, method=None, who=initial, query=None, code=200, token=None):
                params = {'action': 'yt_news_builder', 'yt_news_editor': who['ticket'],
                          'yt_news_guard': who['guard'], 'yootheme': endpoint, **(query or {})}
                headers = {'Cookie': who['cookie'], 'X-XSRF-TOKEN': token or who['nonce'],
                           'Content-Type': 'application/json'}
                body = data if isinstance(data, bytes) or data is None else _encode(data)
                verb = method or ('GET' if body is None else 'POST')
                status, raw, mime = request(verb, '/wp-admin/admin-ajax.php?' + urlencode(params), headers, body)
                if status != code:
                    raise SystemExit(f'FAIL editor {verb} {endpoint} expected {code} got {status}')
                if code >= 400 and not (endpoint == 'page' and code == 422):
                    return
                if not mime.startswith('application/json'):
                    raise SystemExit('FAIL editor JSON response type')
                if code == 422 and len(raw) > 4096:
                    raise SystemExit('FAIL oversized editor validation response')
                return json.loads(raw)

            def photo(tree):
                children = tree['children'][-1]['children'][0]['children'][0]['children']
                return next(item['props'] for item in children if item['type'] == 'image')

            def page_post(page):
                return {'page': base64.b64encode(_encode(page)).decode('ascii'), 'overwrite': False}

            library, articles, create = 'builder/library', 'yt-news/articles', 'yt-news/template'
            before = ajax(library)
            items = ajax(articles, query={'q': 'Archive choice'})['items']
            check(list(before) == [seed] and len(items) == 1 and items[0]['title'] == 'Archive choice',
                  'Authenticated editor opens only its newsletter library and finds the archive story')
            chosen = ajax(articles, query={'id': items[0]['id'], 'image': 1, 'date': 1, 'excerpt': 1, 'button': 1})
            layout = deepcopy(before[seed])
            del layout['name']
            # Use real builder node names inside a normal column, separate from the linked articles.
            intro = layout['children'][0]['children'][0]['children'][0]['children']
            intro.extend([
                {'type': 'panel', 'props': {'title': 'Field notes', 'content': '<p>Follow the trail.</p>'}},
                {'type': 'list', 'props': {'list_element': 'ul'}, 'children': [
                    {'type': 'list_item', 'props': {'content': 'Bring water'}},
                    {'type': 'list_item', 'props': {'content': 'Pack lunch'}},
                ]},
            ])
            layout['children'].append(chosen['section'])
            check(not chosen['missingImage'] and len(layout['children']) == 3,
                  'Insert the native article section after the template selection')
            payload = {'name': 'Morning archive', 'layout': deepcopy(layout)}
            photo(payload['layout'])['image_alt'] = ''
            ajax(create, b'{', code=400)
            ajax(create, dict(payload, id=seed), code=400)
            ajax(create, dict(payload, layout={'type': 'layout'}), code=422)
            ajax(create, payload, code=403, token='invalid')
            ajax(create, payload, code=403, who=dict(initial, cookie=''))
            ajax(library, {'id': seed, 'element': layout}, code=403)
            ajax(library, method='DELETE', query={'id': seed}, code=403)
            check(ajax(library) == before, 'Malformed, unsigned and native library writes leave the library unchanged')
            created = ajax(create, payload, code=201)
            key = created['key']
            check(re.fullmatch('yt-news-template-[a-f0-9]{32}', key) and key != seed
                  and created['element'] == dict(layout, name=payload['name']),
                  'Template POST returns the new layout with the verified attachment description restored')
            snapshot = {**before, key: created['element']}
            ajax(create, dict(payload, layout=layout | {'children': layout['children'][:1]}), code=409)
            check(ajax(library) == snapshot, 'Duplicate template names do not overwrite the saved design')

            draft = deepcopy(layout)
            nodes = draft['children'][-1]['children'][0]['children'][0]['children']
            headline = next(item for item in nodes if item['type'] == 'headline')
            headline['props']['content'] = 'Edited harbour edition'
            expected.write_bytes(_encode({'id': key.removeprefix('yt-news-template-'), 'template': layout, 'draft': draft}))
            total += run('wizard_editor_review')
            second = json.loads(session.read_bytes())
            check(second['cookie'] != initial['cookie'] and second['ticket'] != initial['ticket']
                  and ajax(library, who=second) == snapshot,
                  'Another WordPress session opens the new static template in My Layouts')
            page = {'id': initial['id'], 'collision': initial['collision'], 'content': layout}
            # Both failures must preserve the first collision value for the corrected POST.
            for prop, value, hint in [
                ('image', '/wp-content/uploads/unpublished-fixture.png', r'media library'),
                ('image_width', 'broken-width', r'pixel|width'),
            ]:
                invalid = deepcopy(page)
                photo(invalid['content'])[prop] = value
                error = ajax('page', page_post(invalid), code=422)
                message = error.get('message') if isinstance(error, dict) else None
                check(isinstance(message, str) and 0 < len(message.strip()) <= 600
                      and set(error) == {'code', 'message'} and error['code'] == 'yt_news_draft_invalid'
                      and re.search(r'image\s+\d+', message, re.I) and re.search(hint, message, re.I)
                      and not re.search(r'[<>\x00-\x1f\x7f]|https?://|wp-content|unpublished-fixture|broken-width', message, re.I)
                      and not any(secret in message for secret in (initial['ticket'], initial['nonce'], initial['guard'])),
                      'Editor returns a private, actionable 422 response for invalid ' + prop)
            data = page_post(page)
            saved = ajax('page', data)
            check(saved['id'] == initial['id'] and saved['collision']['contentHash'] != initial['collision']['contentHash'],
                  'A real editor page POST returns the same draft and a new collision value')
            # A quick second edit must not need a preview request to learn the new token.
            page.update(collision=saved['collision'], content=deepcopy(draft))
            del photo(page['content'])['image_alt']
            data = page_post(page)
            again = ajax('page', data)
            check(again['id'] == saved['id'] and again['collision']['contentHash'] != saved['collision']['contentHash'],
                  'The second save accepts an omitted image description with no preview reload')
            ajax('page', data, code=409)
            ajax('page', data, who=second, code=409)
            ajax(create, dict(payload, name='Stale copy'), who=second, code=409)
            check(ajax(library) == snapshot, 'Replays and stale editors cannot change the draft or either template')
        total += run('wizard_editor_reopen')
        return total
    except Exception:
        raise SystemExit('FAIL editor loopback request or response shape') from None
    finally:
        for path in (state, session, expected):
            path.unlink(missing_ok=True)
