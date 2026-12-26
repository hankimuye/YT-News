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
            ["news","forms","previous"], [127,44,125],
            ["aa7085a5d9c8dfbf88affebe3ba6b0ffc09bd634cf7b858148b550a44bcf924f","2105021d77896fb44e1256ec9452082a327cf6cfab63761a89c32c78bba971fe","cfcdbdf2307f439507059a24c5c800818ed7e7540bd9259f46c3a376dbf79769"]):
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
