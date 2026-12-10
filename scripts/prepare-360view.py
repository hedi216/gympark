#!/usr/bin/env python3
"""Builds release/360view.zip from the virtual tour export, to extract in /home/gymparkt/public_html.

Only two changes are made to the tour: the logo opens the website in the same tab, and the menu button
with its panel is removed from the screen. The tour's media never enter git.
"""
import argparse
import hashlib
import zipfile
from pathlib import Path

ROOT = Path(__file__).resolve().parent.parent
LOGO_BEFORE = "this.openLink('https://gympark.tn/', '_blank')"
LOGO_AFTER = "this.openLink('https://www.gympark.tn/', '_self')"
# Child of the player holding both the hamburger button and its panel.
MENU = '  "this.Container_EF8F8BD8_E386_8E03_41E3_4CF7CC1F4D8E",\n'
HTACCESS = b"""# Virtual tour: static files only.
Options -Indexes
DirectoryIndex index.htm
<IfModule mod_headers.c>
    <Files "index.htm">
        Header set Cache-Control "no-cache"
    </Files>
</IfModule>
"""


def replace_once(text, before, after):
    if text.count(before) != 1:
        raise SystemExit(f"Unexpected tour export: expected exactly one {before!r}.")
    return text.replace(before, after)


def entry(name):
    info = zipfile.ZipInfo(name, date_time=(2026, 1, 1, 0, 0, 0))
    info.external_attr = 0o100644 << 16
    # Panoramas are already compressed.
    info.compress_type = zipfile.ZIP_STORED if name.endswith((".jpg", ".png", ".gif")) else zipfile.ZIP_DEFLATED
    return info


def main():
    parser = argparse.ArgumentParser(description=__doc__)
    parser.add_argument("export", nargs="?", default=Path.home() / "Downloads/360vr.zip")
    parser.add_argument("--output", default=ROOT / "release/360view.zip")
    args = parser.parse_args()
    output = Path(args.output)
    output.parent.mkdir(parents=True, exist_ok=True)

    with zipfile.ZipFile(args.export) as source, zipfile.ZipFile(output, "w") as target:
        files = [i for i in source.infolist() if not i.is_dir() and not i.filename.startswith("__MACOSX/")]
        if not files or any(not i.filename.startswith("360vr/") or ".." in i.filename.split("/") for i in files):
            raise SystemExit("Unexpected tour export: every file must be inside 360vr/.")
        changed = 0
        for item in files:
            name = item.filename[len("360vr/"):]
            if name.startswith(".") or "/." in name:
                continue
            data = source.read(item)
            if name == "script.js":
                text = replace_once(data.decode("utf-8"), LOGO_BEFORE, LOGO_AFTER)
                data = replace_once(text, MENU, "").encode("utf-8")
                changed += 1
            elif name == "index.htm":
                # New version marker so browsers do not reuse a cached script.js.
                version = hashlib.sha256(source.read("360vr/script.js") + LOGO_AFTER.encode()).hexdigest()[:10]
                data = data.replace(b"script.js?v=1795943794427", f"script.js?v={version}".encode())
                changed += 1
            target.writestr(entry("360view/" + name), data)
        if changed != 2:
            raise SystemExit("Unexpected tour export: script.js or index.htm is missing.")
        target.writestr(entry("360view/.htaccess"), HTACCESS)

    print(f"{output} ({output.stat().st_size} bytes, {len(files) + 1} files)")
    print("Upload it to /home/gymparkt/public_html with the cPanel File Manager, then Extract.")


if __name__ == "__main__":
    main()
