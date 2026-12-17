"""Isolated HTTP checks: no production data, credentials or services used.
PHP_BIN=/path/to/php python3 tests/auth-sessions.py
Secure cookies are sent explicitly by the harness because PHP serves HTTP only.
"""
import json, os, pathlib, secrets, shutil, socket, sqlite3, subprocess, tempfile, time, hashlib
import urllib.request, urllib.error, urllib.parse
from concurrent.futures import ThreadPoolExecutor
from http.cookies import SimpleCookie
source=pathlib.Path(__file__).resolve().parents[1]
php=os.environ.get('PHP_BIN','php')
mysql_config=os.environ.get('GAMINGROOM_TEST_DB_CONFIG')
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
    if mysql_config:
        # This opt-in path is destructive only to dedicated test tenants in a *_test DB.
        safe=subprocess.check_output([php,'-r','$c=require $argv[1]; echo str_ends_with($c["mysql"]["database"],"_test") ? "yes" : "no";',mysql_config])
        assert safe==b'yes', 'Use a dedicated *_test database'
        shutil.copy2(mysql_config,root/'database.local.php')
        shutil.copytree(source/'schema',root/'schema'); shutil.copytree(source/'tools',root/'tools')
        subprocess.run([php,str(root/'tools/setup-mariadb.php')],check=True,stdout=subprocess.DEVNULL)
        cleanup='require $argv[1]."/storageConfig.php"; $p=mariaDbConnection(); foreach (["gr_sessions","gr_migrations"] as $t) $p->exec("DELETE FROM ".$t." WHERE tenant_slug IN (\'fixture\',\'fixture-two\',\'fixture-bad\')"); $p->exec("DELETE FROM gr_rate_limits");'
        subprocess.run([php,'-r',cleanup,str(root)],check=True)
        other=root/'tenants/fixture-two'; shutil.copytree(tenant,other)
        (other/'jwt_secret.txt').write_text(secrets.token_hex(32))
        for slug in ('fixture','fixture-two'):
            connection=sqlite3.connect(root/'tenants'/slug/'gamingrom.db')
            connection.execute('INSERT INTO gaming_sessions (id,date,last_updated,computer,time_slot,fra,til,navn,lnr) VALUES (1,?,1,\'pc1\',1,\'14:00\',\'14:30\',?,\'\')',(time.strftime('%Y-%m-%d'),slug+' Æøå'))
            connection.execute("INSERT INTO gaming_sessions (id,date,computer,time_slot,navn) VALUES (2,'2000-01-01','pc1',1,'Old fixture')")
            connection.commit(); connection.close()
        # Enable the application's maintenance gate only during import.
        local=root/'database.local.php'; original=local.read_text()
        local.write_text(original.replace("'maintenance'=>false","'maintenance'=>true"))
        for slug in ('fixture','fixture-two'):
            source_file=root/'tenants'/slug/'gamingrom.db'; before=hashlib.sha256(source_file.read_bytes()).hexdigest()
            for mode in ('--dry-run','--apply','--apply','--verify'):
                subprocess.run([php,str(root/'tools/migrate-sqlite.php'),slug,mode],check=True,stdout=subprocess.DEVNULL)
            assert hashlib.sha256(source_file.read_bytes()).hexdigest()==before
        bad=root/'tenants/fixture-bad'; shutil.copytree(tenant,bad)
        connection=sqlite3.connect(bad/'gamingrom.db'); connection.execute('UPDATE gaming_sessions SET computer=? WHERE id=2',('x'*300,)); connection.commit(); connection.close()
        failed=subprocess.run([php,str(root/'tools/migrate-sqlite.php'),'fixture-bad','--apply'],stdout=subprocess.PIPE,stderr=subprocess.PIPE)
        assert failed.returncode!=0
        rolled_back=subprocess.check_output([php,'-r','require $argv[1]."/storageConfig.php"; $p=mariaDbConnection(); echo $p->query("SELECT COUNT(*) FROM gr_sessions WHERE tenant_slug=\'fixture-bad\'")->fetchColumn(); echo $p->query("SELECT COUNT(*) FROM gr_migrations WHERE tenant_slug=\'fixture-bad\'")->fetchColumn();',str(root)])
        assert rolled_back==b'00'
        local.write_text(original)
        refused=subprocess.run([php,str(root/'tools/migrate-sqlite.php'),'fixture','--apply'],stdout=subprocess.PIPE,stderr=subprocess.PIPE)
        assert refused.returncode!=0
        print('PASS migration: failed import rolls back reservations and marker; maintenance is required')
        print('PASS migration: overlapping IDs, all rows verified, repeatable, SQLite unchanged')
    router=root/'router.php'; router.write_text('<?php $_SERVER["HTTP_HOST"]=$_SERVER["HTTP_X_TEST_TENANT"] ?? "fixture.localhost"; return false;')
    with socket.socket() as sock: sock.bind(('127.0.0.1',0)); port=sock.getsockname()[1]
    with open(pathlib.Path(directory)/'server.log','w') as log:
        process=subprocess.Popen([php,'-S',f'127.0.0.1:{port}','-t',str(root/'public'),str(router)],stdout=log,stderr=log)
        try:
            for _ in range(100):
                try:
                    with socket.create_connection(('127.0.0.1',port),timeout=.1): break
                except OSError: time.sleep(.02)
            class Browser:
                def __init__(self,slug='fixture'): self.cookies={}; self.tokens={}; self.slug=slug
                def call(self,endpoint,data=None,token=None,params=None):
                    headers={'X-Test-Tenant':self.slug+'.localhost','Cookie':'; '.join(f'{k}={v}' for k,v in self.cookies.items())}
                    if self.tokens:
                        headers.update({'Authorization':'Bearer '+(token or self.tokens['accessToken']), 'X-CSRF-Token':self.tokens['csrfToken']})
                    body=urllib.parse.urlencode(data).encode() if data is not None else None
                    request=urllib.request.Request(f'http://127.0.0.1:{port}/api/{endpoint}/'+('?' + urllib.parse.urlencode(params) if params else ''),data=body,headers=headers)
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
                    return data['session']['id']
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
            if mysql_config:
                outsider=Browser('fixture-two'); outsider.login('desk1')
                a=second.call('data',params={'id':1})[1]; b=outsider.call('data',params={'id':1})[1]
                assert a[0]['navn']=='fixture Æøå' and b[0]['navn']=='fixture-two Æøå'
                unique=second.save()
                assert outsider.call('data',params={'id':unique})[1]==[]
                for endpoint,body in [('delete',{'id':unique}),('update/name',{'id':unique,'navn':'Wrong'}),('update/lnr',{'id':unique,'lnr':'Wrong'}),('update/time',{'id':unique,'slot':2,'computer':'pc1','fra':'14:15','til':'14:45'})]:
                    assert outsider.call(endpoint,body)[0]==404
                assert outsider.call('data',token=second.tokens['accessToken'])[0]==401
                assert second.call('update/name',{'id':unique,'navn':'Updated'})[0]==200
                assert second.call('update/lnr',{'id':unique,'lnr':'Card'})[0]==200
                assert second.call('update/time',{'id':unique,'slot':2,'computer':'pc1','fra':'14:15','til':'14:45'})[0]==200
                assert second.call('delete',{'id':unique})[0]==200
                assert second.call('delete',{'id':unique})[0]==404
                second.call('data'); assert 'rate_database' in second.last_headers['Server-Timing']
                assert not list((root/'tmp').glob('rate_limit_*'))
                retained=subprocess.check_output([php,'-r','require $argv[1]."/storageConfig.php"; $s=mariaDbConnection()->query("SELECT tenant_slug, COUNT(*) AS n FROM gr_sessions WHERE date=\'2000-01-01\' GROUP BY tenant_slug"); echo json_encode($s->fetchAll(PDO::FETCH_ASSOC));',str(root)])
                assert json.loads(retained)==[{'tenant_slug':'fixture-two','n':1}]
                print('PASS retention cleanup is isolated to the writing tenant')
                print('PASS MariaDB HTTP CRUD, tenant isolation, duplicate IDs and database rate limiting')
            else:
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
            # Network policy must run before auth, CSRF, rate limits or DB work.
            network_config=json.loads((tenant/'tenant.json').read_text())
            network_config['allowedClientNetworks']=['127.0.0.1']
            (tenant/'tenant.json').write_text(json.dumps(network_config))
            assert second.call('data')[0]==200
            assert 'allowedClientNetworks' not in second.call('tenant')[1]['tenant']
            independent=root/'tenants/unrestricted'
            shutil.copytree(tenant,independent)
            independent_config=dict(network_config); independent_config.pop('allowedClientNetworks')
            (independent/'tenant.json').write_text(json.dumps(independent_config))
            network_config['allowedClientNetworks']=['192.0.2.10']
            network_config['trustXForwardedFor']=True
            (tenant/'tenant.json').write_text(json.dumps(network_config))
            for endpoint,body in [('login',{}),('refresh',{}),('logout',{}),('tenant',None),('data',None),('sessions',None),('save',{}),('delete',{}),('update/name',{}),('update/lnr',{}),('update/time',{})]:
                status,result=second.call(endpoint,body)
                assert status==403 and result['code']=='NETWORK_NOT_ALLOWED',endpoint
                assert second.last_headers.get('Cache-Control')=='no-store'
                assert not second.last_headers.get_all('Set-Cookie',[])
            for method in ('POST','OPTIONS'):
                request=urllib.request.Request(f'http://127.0.0.1:{port}/api/login/',method=method,headers={'X-Forwarded-For':'192.0.2.10','X-Real-IP':'192.0.2.10','Forwarded':'for=192.0.2.10'})
                try: urllib.request.urlopen(request); raise AssertionError('Forged headers bypassed policy')
                except urllib.error.HTTPError as error: assert error.code==403
            assert Browser('unrestricted').call('tenant')[0]==200
            network_config['allowedClientNetworks']=[]
            (tenant/'tenant.json').write_text(json.dumps(network_config))
            assert second.call('tenant')[0]==403
            network_config['allowedClientNetworks']=['127.0.0.1','bad-network']
            (tenant/'tenant.json').write_text(json.dumps(network_config))
            assert second.call('tenant')[0]==503
            network_config.pop('allowedClientNetworks')
            (tenant/'tenant.json').write_text(json.dumps(network_config))
            assert second.call('tenant')[0]==200
            print('PASS HTTP network policy: every endpoint, forged headers, OPTIONS, independent tenants and fail-closed configuration')
        finally: process.terminate(); process.wait(timeout=5)
