#!/usr/bin/env python3
"""Read-only verification for the YT News RC7 archive. Uses only the Python standard library.

Run with the path to YT_News_1.0.0-rc.7.zip and optionally the extracted yt-news directory.
The release pins identify the exact candidate archive.
These static checks supplement runtime testing and manual review.
"""
from argparse import ArgumentParser
from collections import Counter
from gettext import GNUTranslations
from hashlib import sha256
from io import BytesIO
import json
from pathlib import Path
import re
from stat import S_ISREG
from zipfile import ZipFile

ARCHIVE = '7184c962e4dc85bf693324caf2959fa1d25dd341351d5ec81ec15781acfae831'
MANIFEST = '1a3a27ef1644a66f104b12f371d627d95487e271df24ad47e8f2701a1cda7def'
# Full GPLv3 text, compared with /usr/share/common-licenses/GPL-3 after trimming trailing whitespace.
LICENSE = '8b1ba204bb69a0ade2bfcf65ef294a920f6bb361b317dba43c7ef29d96332b9b'
VERSION = '1.0.0-rc.7'
INVENTORY = {'.php': 138, '.js': 7, '.css': 4, '.po': 6, '.mo': 6, '': 1, '.txt': 1}
LOCALES = ('nl_NL','de_DE','fr_FR','es_ES','pt_PT','pt_BR')


def check(value, label):
    if not value:
        raise SystemExit('FAIL ' + label)
    print('PASS ' + label)


def digest(data):
    return sha256(data).hexdigest()


def catalog(po, binary, locale):
    """Check all PO entries and both plural forms against the compiled GNU catalog."""
    mo = GNUTranslations(BytesIO(binary))
    meta = mo.info()
    check(meta.get('language') == locale and meta.get('project-id-version') == 'YT News ' + VERSION
          and mo.charset().lower() == 'utf-8', locale + ' version, language and encoding')
    check([mo.plural(n) for n in (0, 1, 2, 20)] == [0 if locale in ('fr_FR','pt_BR') else 1, 0, 1, 1],
          locale + ' plural rule')
    catalog_keys = {}
    translations = {}
    for block in re.split(r'\n\s*\n', po.decode('utf-8').strip()):
        record = {}
        for line in block.splitlines():
            if line.startswith('#'):
                continue
            if line.startswith('"'):
                record[field] += json.loads(line)
            else:
                field, value = line.split(' ', 1)
                if field in record:
                    raise SystemExit('FAIL duplicate field in ' + locale)
                record[field] = json.loads(value)
        if not record:
            continue
        key = record['msgid']
        if key in catalog_keys or (not key and '' in translations):
            raise SystemExit('FAIL duplicate source in ' + locale + ' ' + repr(key))
        if not key:
            translations[key] = record['msgstr']
            continue
        plural = record.get('msgid_plural')
        catalog_keys[key] = plural
        for index, source in enumerate((key, plural) if plural else (key,)):
            value = record[f'msgstr[{index}]' if plural else 'msgstr']
            if not value.strip() or Counter(re.findall(r'%(?:[1-9]\d*\$)?[sdf]', source)) != Counter(re.findall(r'%(?:[1-9]\d*\$)?[sdf]', value)):
                raise SystemExit('FAIL missing translation or format argument in ' + locale + ' ' + repr(source))
            literals = r'https?://[A-Za-z0-9._/-]+|[\w.+-]+@[\w.-]+\.invalid|\.invalid\b|\b(?:pre_wp_mail|wp_mail\(\)|sodium|WP-Cron)'
            if Counter(re.findall(literals, source)) != Counter(re.findall(literals, value)):
                raise SystemExit('FAIL changed technical literals in ' + locale + ' ' + repr(source))
            if re.search(r'column (?:named|headed) email\b', source) and not re.search(r'\bemail\b', value):
                raise SystemExit('FAIL changed CSV column name in ' + locale)
            translations[(key, index) if plural else key] = value
    check(translations == mo._catalog and catalog_keys, f'{locale} PO and MO agree on {len(catalog_keys)} messages')
    return catalog_keys


def verify(archive, source):
    raw = archive.read_bytes()
    check(digest(raw) == ARCHIVE, 'RC7 archive SHA-256')
    with ZipFile(BytesIO(raw)) as z:
        paths = z.namelist()
        check(len(set(p.casefold() for p in paths)) == len(paths) == sum(INVENTORY.values()) and
              all(re.fullmatch(r'yt-news/(?:LICENSE|readme\.txt|(?:yt-news|subscription-module)\.php|'
                               r'elements/subscription/(?:element|template)\.php|languages/yt-news-[a-z]{2}_[A-Z]{2}\.(?:po|mo)|'
                               r'assets/[a-z0-9-]+\.(?:js|css)|includes/class-[a-z0-9-]+\.php)', i.filename)
                  and S_ISREG(i.external_attr >> 16) and i.external_attr >> 16 & 0o7777 == 0o644
                  and not i.flag_bits & 1 for i in z.infolist()), f'{len(paths)} unique regular files under one plugin directory')
        check(z.testzip() is None, 'All ZIP entries passed CRC verification')
        files = {p.removeprefix('yt-news/'): z.read(p) for p in paths}
    manifest = ''.join(f'{digest(files[p])}  yt-news/{p}\n' for p in sorted(files))
    check(digest(manifest.encode()) == MANIFEST, 'Sorted path and content manifest')
    if source is not None:
        entries = list(source.rglob('*'))
        check(not source.is_symlink() and not any(p.is_symlink() for p in entries)
              and {p.relative_to(source).as_posix(): p.read_bytes() for p in entries if p.is_file()} == files,
              'All packaged files match the extracted plugin tree without additions or omissions')
    check(Counter(Path(p).suffix for p in files) == INVENTORY,
          'Plugin file inventory excludes tests, vendor packages and licensed theme assets')
    entry = files['yt-news.php'].decode()
    readme = files['readme.txt'].decode()
    check(digest(files['LICENSE'].rstrip()) == LICENSE and
          all('License: GPL-3.0-only' in t and 'Version: ' + VERSION in t for t in (entry, readme)),
          'GPLv3 text, license declaration and release version')
    check('Requires at least: 7.0' in entry and 'Requires WordPress: 7.0' in readme
          and all('Requires PHP: 8.3' in t for t in (entry, readme))
          and '5.0.59' in readme and b"version_compare($version, '5.0.59', '<')" in files['includes/class-newsletter-editor.php']
          and 'YT Forms 1.1.0-rc.2' in readme, 'WordPress, PHP, YOOtheme and optional Forms version declarations')
    expected = {f'languages/yt-news-{locale}.{ext}' for locale in LOCALES for ext in ('po','mo')}
    check({key for key in files if key.startswith('languages/')} == expected, 'Six complete catalog pairs')
    catalogs = [catalog(files[f'languages/yt-news-{locale}.po'], files[f'languages/yt-news-{locale}.mo'], locale)
                for locale in LOCALES]
    check(all(keys == catalogs[0] for keys in catalogs), 'All six locales cover the same singular and plural messages')
    check(GNUTranslations(BytesIO(files['languages/yt-news-nl_NL.mo'])).gettext('Draft not saved.')
          == 'Concept niet opgeslagen.', 'Dutch catalog lookup')
    php = {p: b.decode() for p, b in files.items() if p.endswith('.php')}
    check(all("defined('ABSPATH')" in s for s in php.values()), 'WordPress entry guard present in each PHP file')
    code = '\n'.join(php.values())
    refs = set(re.findall(r'\bclass-[a-z0-9-]+\.php\b', code))
    refs.discard('class-wp-phpmailer.php')  # Supplied by WordPress core.
    check(refs == {Path(p).name for p in php if p.startswith('includes/')} and
          all(Path(p).name in code for p in files if p.startswith('assets/')),
          'Every local class filename and asset has a matching source reference')
    preview = php['includes/class-newsletter-preview.php']
    frame = re.search(r'<iframe sandbox="" referrerpolicy="no-referrer"(.*?)srcdoc=', preview, re.S)
    check(frame and 'width=' not in frame[1] and 'style=' not in frame[1]
          and re.search(r'\.yt-stage iframe\{[^{}]*;width:100%;', preview)
          and not re.search(r'\.yt-stage iframe\{[^{}]*min-width:', preview)
          and '#yt-view-mobile:checked~.yt-stage iframe{max-width:375px}' in preview
          and 'max-width:100%;height:auto' in php['includes/class-newsletter-editor.php'],
          'Default email preview follows its container, Mobile caps at 375px and canvas images shrink proportionally')
    check('/-alpha\\.[0-9]+\\z/' in php['includes/class-foundation.php']
          and 'return Foundation::alpha();' in php['includes/class-alpha-cleanup.php']
          and re.search(r'if \(AlphaCleanup::enabled\(\)\) \{[^{}]*AlphaCleanupAdmin::register\(\);'
                        r'[^{}]*AlphaResetAdmin::register\(\);[^{}]*\}', entry)
          and not re.search(r'-alpha\.[0-9]+\Z', VERSION),
          'Cleanup and reset registrations remain behind the alpha-only build check')
    check("::fromCallable('wp_mail')" in php['includes/class-wordpress-mail.php']
          and [p for p, s in php.items() if 'stream_socket_client(' in s] == ['includes/class-smtp-session.php']
          and not re.search(r'\b(?:wp_remote_(?:post|get|request)|curl_init|fsockopen|pfsockopen)\s*\(', code),
          'Expected WordPress mail and SMTP socket references, no extra direct HTTP or socket markers')
    source_text = '\n'.join(b.decode() for p, b in files.items() if p.endswith(('.php', '.css', '.js')))
    check(not re.search(r'google-analytics|googletagmanager|tracking pixel|tracking beacon|sendBeacon\s*\('
                        r'|\bmailchimp\b|List-Unsubscribe-Post|-----BEGIN [^\r\n]*PRIVATE KEY-----'
                        r'|(?:ghp_|github_pat_)[A-Za-z0-9_]{20,}', source_text, re.I),
          'No known tracking, excluded provider, one-click header or selected secret markers')
    check(all(all(marker in php['includes/class-' + n + '-page.php']
                  for marker in ('Cache-Control: no-store', 'Referrer-Policy: no-referrer', 'X-Robots-Tag: noindex'))
              for n in ('opt-in', 'withdrawal', 'confirmation', 'unsubscribe')),
          'Visitor page handlers contain no-store, no-referrer and noindex directives')
    print('REVIEW Site mail plugins and logging, hosting and image access logs, backups, retention and real mail clients.')
    print('REVIEW Static checks do not certify production delivery, third-party behavior, licensing or legal compliance.')


if __name__ == '__main__':
    parser = ArgumentParser(description=__doc__)
    parser.add_argument('archive', type=Path)
    parser.add_argument('source', type=Path, nargs='?', help='Optional yt-news plugin directory')
    args = parser.parse_args()
    verify(args.archive, args.source)
