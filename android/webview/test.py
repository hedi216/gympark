#!/usr/bin/env python3
import importlib.util, os, subprocess, sys
from pathlib import Path
base=Path(__file__).resolve().parent
root=base.parents[1];tools=root/'.gympark/android-tools'
runtime=os.environ.get('JAVA_HOME')
if not runtime:runtime=str(next((tools/'runtime').glob('*/Contents/Home')))
java=Path(runtime)/'bin/java'
out=base/'build/tests';out.mkdir(parents=True,exist_ok=True)
sources=[base/'app/src/main/java/tn/gympark/app/NavigationPolicy.java',base/'tests/NavigationPolicyTest.java']
javac=Path(runtime)/'bin/javac'
command=[javac,'-d',out] if javac.exists() else [java,'-jar',tools/'ecj.jar','-d',out]
subprocess.run([str(x) for x in command+sources],check=True)
subprocess.run([str(java),'-cp',str(out),'NavigationPolicyTest'],check=True)
result=subprocess.run([sys.executable,str(base/'build.py'),'release','--url','http://192.168.1.198:5180/connexion'],capture_output=True,text=True)
assert result.returncode!=0 and 'HTTPS' in result.stderr, 'Release must refuse HTTP before building'
print('Release HTTP configuration rejection passed.')
