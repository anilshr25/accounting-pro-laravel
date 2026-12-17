"""Fingerprint both extracted release trees, including filenames, in stable order."""
import hashlib
import os
from pathlib import Path


def fail(error):
    raise error


for root in (Path("portal"), Path("frontend")):
    index = root / "index.html"
    if root.is_symlink() or index.is_symlink() or not index.is_file() or not index.stat().st_size:
        raise SystemExit(f"Missing release-local {root} build")
    tree = hashlib.sha256()
    for directory, dirs, files in os.walk(root, onerror=fail):
        dirs.sort()
        if any((Path(directory) / name).is_symlink() for name in dirs):
            raise SystemExit(f"Unexpected directory link in {root}")
        for name in sorted(files):
            path = Path(directory) / name
            if path.is_symlink() or not path.is_file():
                raise SystemExit(f"Unexpected file type in {root}")
            digest = hashlib.sha256()
            with path.open("rb") as stream:
                for chunk in iter(lambda: stream.read(1024 * 1024), b""):
                    digest.update(chunk)
            tree.update(os.fsencode(path) + b"\\0" + digest.digest())
    print(tree.hexdigest(), root)
