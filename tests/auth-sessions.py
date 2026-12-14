"""Isolated HTTP checks: no production data, credentials or services used.
PHP_BIN=/path/to/php python3 tests/auth-sessions.py
Secure cookies are sent explicitly by the harness because PHP serves HTTP only.
"""
import json, os, pathlib, secrets, shutil, socket, sqlite3, subprocess, tempfile, time
import urllib.request, urllib.error, urllib.parse
from concurrent.futures import ThreadPoolExecutor
from http.cookies import SimpleCookie
source=pathlib.Path(__file__).resolve().parents[1]
php=os.environ.get('PHP_BIN','php')
with tempfile.TemporaryDirectory() as directory:
    root=pathlib.Path(directory)/'api'
    root.mkdir(); (pathlib.Path(directory)/'logs').mkdir()
    for entry in source.iterdir():
        if entry.name in ('public','jwt','csrf'): shutil.copytree(entry,root/entry.name)
        elif entry.suffix=='.php': shutil.copy2(entry,root/entry.name)
    tenant=root/'tenants'/'fixture'; tenant.mkdir(parents=True); (root/'tmp').mkdir()
    (tenant/'tenant.json').write_text(json.dumps({'slug':'fixture','devices':[{'id':'pc1'}],'allowedOrigins':[]}))
    (tenant/'jwt_secret.txt').write_text(secrets.token_hex(32))
    hashed=subprocess.check_output([php,'-r','echo password_hash("fixture-password", PASSWORD_DEFAULT);']).decode()
    (tenant/'users.json').write_text(json.dumps({u:{'password':hashed} for u in ('desk1','desk2')}))
    db=sqlite3.connect(tenant/'gamingrom.db')
    db.execute('CREATE TABLE gaming_sessions (id INTEGER PRIMARY KEY AUTOINCREMENT, date TEXT, last_updated INTEGER, lnr TEXT, navn TEXT, computer TEXT, time_slot INTEGER, fra TEXT, til TEXT)'); db.close()
    router=root/'router.php'; router.write_text('<?php $_SERVER["HTTP_HOST"]="fixture.localhost"; return false;')
    with socket.socket() as sock: sock.bind(('127.0.0.1',0)); port=sock.getsockname()[1]
    with open(pathlib.Path(directory)/'server.log','w') as log:
        process=subprocess.Popen([php,'-S',f'127.0.0.1:{port}','-t',str(root/'public'),str(router)],stdout=log,stderr=log)
        try:
            for _ in range(100):
                try:
                    with socket.create_connection(('127.0.0.1',port),timeout=.1): break
                except OSError: time.sleep(.02)
            class Browser:
                def __init__(self): self.cookies={}; self.tokens={}
                def call(self,endpoint,data=None,token=None):
                    headers={'Cookie':'; '.join(f'{k}={v}' for k,v in self.cookies.items())}
                    if self.tokens:
                        headers.update({'Authorization':'Bearer '+(token or self.tokens['accessToken']), 'X-CSRF-Token':self.tokens['csrfToken']})
                    body=urllib.parse.urlencode(data).encode() if data is not None else None
                    request=urllib.request.Request(f'http://127.0.0.1:{port}/api/{endpoint}/',data=body,headers=headers)
                    try: response=urllib.request.urlopen(request)
                    except urllib.error.HTTPError as error: response=error
                    for value in response.headers.get_all('Set-Cookie',[]):
                        cookie=SimpleCookie(); cookie.load(value)
                        for key,morsel in cookie.items(): self.cookies[key]=morsel.value
                    self.last_headers=response.headers
                    return response.status,json.load(response)
                def login(self,user):
                    status,self.tokens=self.call('login',{'username':user,'password':'fixture-password'}); assert status==200
                def refresh(self):
                    status,self.tokens=self.call('refresh',{}); assert status==200 and self.tokens['csrfToken']
                def save(self):
                    status,data=self.call('save',{'computer':'pc1','time_slot':1,'fra':'14:00','til':'14:30','navn':'Fixture','lnr':''})
                    assert status==200 and data['status']=='success', (status,data)
            first,second=Browser(),Browser(); first.login('desk1'); second.login('desk2')
            first.save(); second.save(); first.refresh(); second.refresh()
            assert first.call('data')[0]==second.call('data')[0]==200
            print('PASS different users remain independently logged in')
            third=Browser(); third.login('desk1'); third.save(); first.save()
            print('PASS same user supports separate browser sessions')
            session_file=root/'tmp'/('sess_'+second.cookies['PHPSESSID'])
            session_file.unlink()
            assert second.call('save',{'computer':'pc1'})[0]==403
            second.refresh(); second.save()
            print('PASS PHP session loss recovers CSRF via refresh before saving')
            first.call('logout',{}); second.save(); third.save()
            print('PASS logout does not invalidate other browsers')
            missing=Browser(); assert missing.call('refresh',{})[0]==401
            print('PASS missing refresh cookie is rejected')
            second.call('data')
            assert second.last_headers.get('Server-Timing') is None
            config=json.loads((tenant/'tenant.json').read_text()); config['diagnosticTiming']=True
            (tenant/'tenant.json').write_text(json.dumps(config))
            lock=sqlite3.connect(tenant/'gamingrom.db'); lock.execute('BEGIN EXCLUSIVE')
            with ThreadPoolExecutor() as pool:
                pending=pool.submit(second.call,'data')
                time.sleep(.3); lock.rollback()
                assert pending.result()[0]==200
            lock.close()
            metrics={part.split(';')[0].strip():float(part.split('dur=')[1]) for part in second.last_headers['Server-Timing'].split(',')}
            assert metrics['db_prepare']>=150, metrics
            assert metrics['php']>=metrics['db_prepare'], metrics
            assert {'bootstrap','rate_limit','rate_cleanup','db_open','db_execute','db_fetch','auth'} <= metrics.keys()
            assert all(set(key) <= set('abcdefghijklmnopqrstuvwxyz_') for key in metrics)
            print('PASS opt-in Server-Timing locates an injected database lock; disabled by default')
        finally: process.terminate(); process.wait(timeout=5)
