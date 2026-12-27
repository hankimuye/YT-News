"""Verify the contents of the three test builds before qualification."""
import hashlib
from pathlib import Path
import sys
from zipfile import ZipFile, ZipInfo, ZIP_DEFLATED

def fingerprint(files):
    lines = (hashlib.sha256(data).hexdigest() + "  " + name + "\n" for name, data in sorted(files.items()))
    return hashlib.sha256("".join(lines).encode()).hexdigest()

if __name__=="__main__":
    if len(sys.argv)!=5: raise SystemExit('Supply directories containing yt-news, yt-forms, previous yt-news, and test output')
    out = Path(sys.argv[-1])
    pinned = {
        "forms": "a254eeb040a1d1fc5b99fdf9d5a06e165437b39f5653e795aa2d6cb8ed1f0654",
        "previous": "c656c825661f08f329744380be0c1a9d23b2320065c19b6b00d85fe93508eb95",
    }
    for root, slug, label, n, digest in zip(sys.argv[1:-1],["yt-news","yt-forms","yt-news"],
            ["news","forms","previous"], [149,45,147],
            ["7dbb02dc3ebedce190ded482ef0d46c6af1030d3ee5a003ba6adfc3d49369c91","325bca7735add5c6b7fdad65d389f7eedd136d0dcf1136970a68e722328d0916","2e65bcc1a3c3e499344882376815e37193eb505cbfb06a22c2e7a115a118e888"]):
        path=Path(root)
        paths=sorted(p for p in (path/slug).rglob('*') if p.is_file())
        if len(paths)!=n or any(p.is_symlink() for p in paths): raise SystemExit('Unexpected source tree '+label)
        files={p.relative_to(path).as_posix():p.read_bytes() for p in paths}
        if fingerprint(files)!=digest: raise SystemExit('File digest mismatch '+label)
        with ZipFile(out/(label+'.zip'),'x') as z:
            for name,data in files.items():
                info=ZipInfo(name,date_time=(2026,12,26 if label=="forms" else 27,0,0,0))
                info.external_attr=0o100644<<16
                z.writestr(info,data,compress_type=ZIP_DEFLATED,compresslevel=9)
        with ZipFile(out/(label+'.zip')) as z:
            if z.testzip() is not None or z.namelist()!=list(files) or any(z.read(name)!=data for name,data in files.items()):
                raise SystemExit('Invalid installer '+label)
        archive_hash = hashlib.sha256((out/(label+'.zip')).read_bytes()).hexdigest()
        if label in pinned and archive_hash != pinned[label]:
            raise SystemExit('Reference installer differs '+label)
        print('PASS',label,n,'files match the reference installer.',archive_hash)
