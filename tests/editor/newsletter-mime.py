#!/usr/bin/env python3
"""Decode the real download, WP capture and SMTP preSend bytes outside PHP. No service or inbox."""
import sys
from pathlib import Path

# The sibling email.py is a separate CLI test. Keep it out of the standard library import path.
sys.path[:] = [entry for entry in sys.path if Path(entry).resolve() != Path(__file__).resolve().parent]

from base64 import b64decode
from email import policy
from email.parser import BytesParser
from html.parser import HTMLParser
import json
import os
import subprocess

class Markup(HTMLParser):
    def __init__(self, source):
        super().__init__()
        self.links = []
        self.images = []
        self.unsafe = False
        self.feed(source)
        self.close()

    def handle_starttag(self, tag, attrs):
        fields = dict(attrs)
        if tag in ('script','iframe','form','video','object') or any(key.startswith('on') for key in fields):
            self.unsafe = True
        if tag == 'a':
            self.links.append(fields['href'])
        if tag == 'img':
            self.images.append((fields['src'], fields.get('alt')))

def require(value, message):
    if not value:
        raise RuntimeError(message)

def decode(row, name, raw):
    data = b64decode(raw, validate=True)
    require(max(map(len, data.splitlines())) <= 998, 'long wire line')
    msg = BytesParser(policy=policy.default).parsebytes(data)
    require(all(not p.defects for p in msg.walk()), 'invalid MIME structure')
    require(msg.get_content_type() == 'multipart/alternative', 'unexpected wrapper')
    require(all(len(msg.get_all(h, []))==1 for h in ['From','To','Subject','Reply-To','Message-ID','Date','X-YT-News-Test']), 'duplicate or missing header')
    require(not any(msg.get(h) for h in ['Bcc','Cc','List-Unsubscribe','List-Unsubscribe-Post']), 'unexpected recipient or live header')
    require(str(msg['X-YT-News-Test']) == 'capture-only', 'test marker missing')
    profile = row['profile']
    for field, key in [('To','to'),('From','from'),('Reply-To','reply')]:
        addresses = msg[field].addresses
        require(len(addresses)==1 and addresses[0].addr_spec == (row['to'] if key=='to' else profile[key]), 'address changed')
    require(msg['From'].addresses[0].display_name == profile['sender'], 'sender changed')
    require(str(msg['Subject']) == profile['subject'] and str(msg['Message-ID']) == '<'+row['id']+'@example.invalid>', 'header changed')
    parts = list(msg.iter_parts())
    require([p.get_content_type() for p in parts] == ['text/plain','text/html'], 'part order')
    for part, key in zip(parts, ('text','html')):
        require(part.get_content_charset()=='utf-8' and part['Content-Transfer-Encoding']=='base64', 'encoding')
        require(not part.is_attachment() and part.get_payload(decode=True)==row[key].encode('utf-8'), 'body differs')
    print('PASS',profile['lang'],name,'decoded headers and exact plain and HTML bytes')

def verify_copy(row, copy, seen):
    links = copy['links']
    require(set(links)=={'list','all'} and len(set(links.values()))==2,'missing withdrawal choice')
    source, text = copy['html'], copy['text']
    original = Markup(row['html'])
    html = Markup(source)
    require(not html.unsafe and html.images == original.images and len(html.images)==1 and html.images[0][1]=='Dawn on the lake','image or markup changed')
    require('#yt-news-unsubscribe-' not in source+text and 'reader0@' not in source+text and 'reader1@' not in source+text,'private field or placeholder leaked')
    require(source.startswith(row['html'].partition('href="#yt-news-unsubscribe-list"')[0]), 'approved HTML changed')
    require(text.startswith(row['text'].partition('--------------------------------')[0]), 'approved text changed')
    for url in links.values():
        require(url.startswith('https://site.example.org/wp-admin/admin-post.php?action=yt_news_unsubscribe#')
                and html.links.count(url)==1 and text.splitlines().count(url)==1 and url not in seen,'withdrawal destination missing or repeated')
        seen.add(url)
    require([u for u in html.links if u not in links.values()] == [u for u in original.links if not u.startswith('#yt-news-unsubscribe-')], 'article links changed')
    for label in ['A winter morning','Harbour','A view from the quay','Snow in Hà Nội?','Next week','Light winds','Meet at the gate.','After sunset.']:
        require(label in text and label in source,'missing element')

def main(core):
    command = [os.getenv('YT_NEWS_PHP','php'),'-d','disable_functions=mail,fsockopen,pfsockopen,stream_socket_client',
               '-d','allow_url_fopen=0','-d','sendmail_path=/bin/false','-d','zend.exception_ignore_args=1',
               str(Path(__file__).with_suffix('.php')),str(Path(core).resolve())]
    result = json.loads(subprocess.check_output(command))
    print('WordPress',result['wp'],'PHPMailer',result['mailer'],'PHP',result['php'])
    require([r['profile']['lang'] for r in result['messages']]==['en','nl'],'language fixture')
    seen = set()
    for row in result['messages']:
        require(set(row['parts'])=={'wordpress','download','smtp465','smtp587'},'capture set')
        for name, raw in row['parts'].items():
            decode(row, name, raw)
        require(len(row['copies'])==2,'reader count')
        for copy in row['copies']:
            verify_copy(row, copy, seen)
    require(len(seen)==8,'expected eight distinct links')
    print('PASS Four personalised copies preserved eight elements and eight distinct withdrawal links')

if __name__ == '__main__':
    if len(sys.argv)!=2:
        raise SystemExit('Supply an unconfigured WordPress source directory.')
    main(sys.argv[1])
