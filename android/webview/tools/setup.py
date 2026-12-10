#!/usr/bin/env python3
"""Download the pinned, verified standalone Android build tools (macOS arm64).
No Gradle, Android Studio, JavaScript runtime or frontend build is required.
"""
import concurrent.futures, hashlib, json, os, shutil, sys, tarfile, time, urllib.request, zipfile
from pathlib import Path
ROOT = Path(__file__).resolve().parents[3]
TOOLS = ROOT / '.gympark/android-tools'
MANIFEST = json.loads(Path(__file__).with_name('toolchain.json').read_text())
CHUNK = 1024 * 1024

def fetch_piece(item, index):
    target = TOOLS / 'downloads' / (item['name'] + '.parts') / str(index)
    start = index * CHUNK
    end = min(start + CHUNK, item['size']) - 1
    if target.exists() and target.stat().st_size == end - start + 1: return
    target.parent.mkdir(parents=True, exist_ok=True)
    for attempt in range(6):
        try:
            request = urllib.request.Request(item['url'], headers={'Range': 'bytes=%d-%d' % (start, end), 'User-Agent': 'GymPark-Android-Build'})
            with urllib.request.urlopen(request, timeout=120) as response:
                if item['size'] > CHUNK and response.status != 206: raise RuntimeError('Server did not honor Range')
                data = response.read()
            if len(data) != end - start + 1: raise RuntimeError('Incomplete download')
            target.write_bytes(data)
            return
        except Exception:
            if attempt == 5: raise
            time.sleep(2 + attempt)

def download(item):
    target = TOOLS / 'downloads' / item['name']
    target.parent.mkdir(parents=True, exist_ok=True)
    algorithm = item.get('algorithm', 'sha256')
    def valid(): return target.exists() and hashlib.new(algorithm, target.read_bytes()).hexdigest() == item['checksum']
    if valid(): return target
    count = (item['size'] + CHUNK - 1) // CHUNK
    with concurrent.futures.ThreadPoolExecutor(max_workers=32) as pool:
        completed = 0
        for _ in pool.map(lambda i: fetch_piece(item, i), range(count)):
            completed += 1
            if completed % 8 == 0 or completed == count: print('%s: %d/%d chunks' % (item['name'], completed, count), flush=True)
    with target.open('wb') as output:
        for index in range(count): output.write((target.parent / (item['name'] + '.parts') / str(index)).read_bytes())
    if not valid(): raise RuntimeError('Checksum mismatch for ' + item['name'])
    return target

if __name__ == '__main__':
    if sys.platform != 'darwin' or os.uname().machine != 'arm64': raise SystemExit('This bootstrap is for macOS arm64; use ANDROID_HOME and JAVA_HOME elsewhere.')
    TOOLS.mkdir(parents=True, exist_ok=True)
    for item in MANIFEST:
        archive = download(item)
        destination = TOOLS / item['destination']
        if item['name'].endswith('.tar.gz'):
            destination.mkdir(exist_ok=True)
            with tarfile.open(archive) as source:
                # Official archive verified by SHA-256 before extraction.
                for member in source.getmembers():
                    if member.name.startswith('/') or '..' in Path(member.name).parts: raise RuntimeError('Unsafe path')
                source.extractall(destination)
        elif item['name'].endswith('.zip'):
            destination.mkdir(parents=True, exist_ok=True)
            with zipfile.ZipFile(archive) as source:
                source.extractall(destination)
                for entry in source.infolist():
                    mode = entry.external_attr >> 16
                    if mode & 0o111: (destination / entry.filename).chmod(mode & 0o777)
        else:
            destination.parent.mkdir(parents=True, exist_ok=True); shutil.copy2(archive, destination)
    print('Android toolchain ready in ' + str(TOOLS), flush=True)
