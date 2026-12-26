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
    for root, slug, label, n, digest in zip(sys.argv[1:-1],["yt-news","yt-forms","yt-news"],
            ["news","forms","previous"], [146,45,146],
            ["37b3d8cd4ac2211c5eded14f0658b85e45f9be08a17088166f1cae5786bb57f4","325bca7735add5c6b7fdad65d389f7eedd136d0dcf1136970a68e722328d0916","1d1311568264c87689f03bbb34140ff570c70a7d0ba7e839c91df3f7ab26ef13"]):
        path=Path(root)
        paths=sorted(p for p in (path/slug).rglob('*') if p.is_file())
        if len(paths)!=n or any(p.is_symlink() for p in paths): raise SystemExit('Unexpected source tree '+label)
        files={p.relative_to(path).as_posix():p.read_bytes() for p in paths}
        if fingerprint(files)!=digest: raise SystemExit('File digest mismatch '+label)
        with ZipFile(out/(label+'.zip'),'x') as z:
            for name,data in files.items():
                info=ZipInfo(name,date_time=(2026,12,26,0,0,0))
                info.external_attr=0o100644<<16
                z.writestr(info,data,compress_type=ZIP_DEFLATED,compresslevel=9)
        with ZipFile(out/(label+'.zip')) as z:
            if z.testzip() is not None or z.namelist()!=list(files) or any(z.read(name)!=data for name,data in files.items()):
                raise SystemExit('Invalid installer '+label)
        print('PASS',label,n,'files match the reference installer.',hashlib.sha256((out/(label+'.zip')).read_bytes()).hexdigest())
