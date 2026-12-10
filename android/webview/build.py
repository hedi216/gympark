#!/usr/bin/env python3
"""Build a framework-free Android WebView APK with official Android SDK tools."""
import argparse, hashlib, json, os, shutil, subprocess, sys, zipfile
from pathlib import Path
from urllib.parse import urlsplit, urlunsplit
from xml.sax.saxutils import escape
BASE = Path(__file__).resolve().parent
ROOT = BASE.parents[1]
TOOLS = ROOT / '.gympark/android-tools'

def run(command, **kw):
    subprocess.run([str(x) for x in command], check=True, **kw)

def main():
    parser=argparse.ArgumentParser(description=__doc__)
    parser.add_argument('variant', choices=['debug','release'])
    parser.add_argument('--url', help='Override test or production URL; release requires HTTPS')
    args=parser.parse_args()
    config=json.loads((BASE/'config.json').read_text())
    debug=args.variant=='debug'
    raw=args.url or os.environ.get('GYMPARK_ANDROID_URL') or config['testUrl' if debug else 'productionUrl']
    url=urlsplit(raw)
    if not url.hostname or url.username or url.password or url.scheme not in (['http','https'] if debug else ['https']):
        raise SystemExit('Invalid URL: Release requires HTTPS; credentials in URLs are forbidden.')
    if url.path not in ['', '/', '/connexion']: raise SystemExit('Configure the application origin or /connexion URL.')
    start=urlunsplit((url.scheme,url.netloc,'/connexion','',''))
    runtime=os.environ.get('JAVA_HOME')
    if not runtime:
        candidates=list((TOOLS/'runtime').glob('*/Contents/Home'))
        if candidates: runtime=str(candidates[0])
    if not runtime: raise SystemExit('Set JAVA_HOME or run python3 android/webview/tools/setup.py first.')
    env=os.environ.copy();env['JAVA_HOME']=runtime;env['PATH']=str(Path(runtime)/'bin')+os.pathsep+env['PATH']
    sdk=Path(os.environ.get('ANDROID_HOME',str(TOOLS/'sdk')))
    platforms=list(sdk.rglob('android.jar'))
    builds=list(sdk.rglob('aapt2'))
    if not platforms or not builds: raise SystemExit('Android SDK platform/build tools missing; run tools/setup.py.')
    android_jar=sorted(platforms)[-1];buildtools=sorted(builds)[-1].parent
    work=BASE/'build'/args.variant
    if work.exists(): shutil.rmtree(work)
    work.mkdir(parents=True)
    res=work/'res';shutil.copytree(BASE/'app/src/main/res',res)
    generated=work/'generated/tn/gympark/app';generated.mkdir(parents=True)
    (generated/'BuildConfig.java').write_text('package tn.gympark.app;\npublic final class BuildConfig { public static final boolean DEBUG = '+str(debug).lower()+'; public static final String START_URL = '+json.dumps(start)+'; }\n')
    (res/'xml').mkdir()
    domain=''
    if debug and url.scheme=='http': domain='<domain-config cleartextTrafficPermitted="true"><domain includeSubdomains="false">'+escape(url.hostname)+'</domain></domain-config>'
    (res/'xml/network_security_config.xml').write_text('<network-security-config><base-config cleartextTrafficPermitted="false" />'+domain+'</network-security-config>')
    app_id=config['applicationId']+('.debug' if debug else '')
    manifest=work/'AndroidManifest.xml'
    manifest.write_text('''<manifest xmlns:android="http://schemas.android.com/apk/res/android" package="'''+app_id+'''" android:versionCode="'''+str(config['versionCode'])+'''" android:versionName="'''+escape(config['versionName'])+'''">
<uses-sdk android:minSdkVersion="24" android:targetSdkVersion="36" />
<uses-permission android:name="android.permission.INTERNET" />
<application android:label="Gym Park" android:icon="@mipmap/ic_launcher" android:roundIcon="@mipmap/ic_launcher" android:theme="@style/AppTheme" android:allowBackup="false" android:fullBackupContent="false" android:usesCleartextTraffic="'''+str(debug and url.scheme=='http').lower()+'''" android:networkSecurityConfig="@xml/network_security_config" android:debuggable="'''+str(debug).lower()+'''" android:hardwareAccelerated="true" android:supportsRtl="true" android:enableOnBackInvokedCallback="true">
<activity android:name="tn.gympark.app.MainActivity" android:exported="true" android:configChanges="orientation|screenSize|keyboardHidden" android:windowSoftInputMode="adjustResize">
<intent-filter><action android:name="android.intent.action.MAIN" /><category android:name="android.intent.category.LAUNCHER" /></intent-filter>
</activity></application></manifest>''')
    run([buildtools/'aapt2','compile','--dir',res,'-o',work/'resources.zip'],env=env)
    run([buildtools/'aapt2','link','-I',android_jar,'--manifest',manifest,'--java',work/'generated','--custom-package','tn.gympark.app','-o',work/'unsigned.apk',work/'resources.zip'],env=env)
    classes=work/'classes';classes.mkdir()
    sources=list((BASE/'app/src/main/java').rglob('*.java'))+list((work/'generated').rglob('*.java'))
    javac=Path(runtime)/'bin/javac'
    if javac.exists():run([javac,'-encoding','UTF-8','-source','8','-target','8','-classpath',android_jar,'-d',classes]+sources,env=env)
    else:run([Path(runtime)/'bin/java','-jar',TOOLS/'ecj.jar','-encoding','UTF-8','-source','8','-target','8','-classpath',android_jar,'-d',classes]+sources,env=env)
    jar=work/'classes.jar'
    with zipfile.ZipFile(jar,'w') as archive:
        for file in classes.rglob('*.class'):archive.write(file,file.relative_to(classes).as_posix())
    dex=work/'dex';dex.mkdir()
    run([buildtools/'d8','--min-api','24','--lib',android_jar,'--output',dex,jar],env=env)
    with zipfile.ZipFile(work/'unsigned.apk','a',zipfile.ZIP_DEFLATED) as archive:
        for file in dex.glob('*.dex'):archive.write(file,file.name)
    run([buildtools/'zipalign','-f','4',work/'unsigned.apk',work/'aligned.apk'],env=env)
    output=BASE/'build/outputs/apk'/args.variant;output.mkdir(parents=True,exist_ok=True)
    keystore=env.get('GYMPARK_KEYSTORE');alias=env.get('GYMPARK_KEY_ALIAS')
    if debug:
        keystore=str(ROOT/'.gympark/android-debug.keystore');alias='androiddebugkey'
        env['GYMPARK_STORE_PASSWORD']='android';env['GYMPARK_KEY_PASSWORD']='android'
        if not Path(keystore).exists():
            run([Path(runtime)/'bin/keytool','-genkeypair','-keystore',keystore,'-storepass:env','GYMPARK_STORE_PASSWORD','-keypass:env','GYMPARK_KEY_PASSWORD','-alias',alias,'-keyalg','RSA','-keysize','3072','-validity','10000','-dname','CN=Android Debug,O=Gym Park,C=TN'],env=env)
            Path(keystore).chmod(0o600)
    if keystore and alias:
        if not env.get('GYMPARK_STORE_PASSWORD') or not env.get('GYMPARK_KEY_PASSWORD'):raise SystemExit('Set signing passwords in environment.')
        target=output/('GymPark-'+args.variant+'.apk')
        run([buildtools/'apksigner','sign','--ks',keystore,'--ks-key-alias',alias,'--ks-pass','env:GYMPARK_STORE_PASSWORD','--key-pass','env:GYMPARK_KEY_PASSWORD','--out',target,work/'aligned.apk'],env=env)
        run([buildtools/'apksigner','verify','--verbose',target],env=env)
    else:
        target=output/'GymPark-release-unsigned.apk';shutil.copy2(work/'aligned.apk',target)
        print('Release prepared unsigned. Configure the GYMPARK_* signing variables before installation.')
    with zipfile.ZipFile(target) as archive:
        if any(name.startswith('assets/') or name.endswith(('.js','.html','.css')) for name in archive.namelist()):raise RuntimeError('Unexpected frontend assets in APK')
    report={'applicationId':app_id,'startUrl':start,'variant':args.variant,'sha256':hashlib.sha256(target.read_bytes()).hexdigest(),'bytes':target.stat().st_size}
    target.with_suffix('.json').write_text(json.dumps(report,indent=2)+'\n')
    print('APK: '+str(target));print('SHA-256: '+report['sha256'])
if __name__=='__main__':main()
