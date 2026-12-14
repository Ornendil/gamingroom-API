"""PHP_BIN=/path/to/php python3 tests/session-contention.py
Checks real PHP file-session locking in isolated temporary API fixtures.
"""
import base64, hashlib, hmac, json, os, pathlib, shutil, sqlite3, subprocess, tempfile, time
php=os.environ.get('PHP_BIN','php')
source=pathlib.Path(__file__).resolve().parents[1]
with tempfile.TemporaryDirectory() as directory:
    root=pathlib.Path(directory)/'api'; root.mkdir(); (root/'tmp').mkdir(); (pathlib.Path(directory)/'logs').mkdir()
    for p in source.iterdir():
        if p.suffix=='.php': shutil.copy2(p,root/p.name)
        elif p.name in ('public','jwt','csrf'): shutil.copytree(p,root/p.name)
    tenant=root/'tenants/probe'; tenant.mkdir(parents=True)
    (tenant/'tenant.json').write_text(json.dumps({'slug':'probe','devices':[{'id':'pc1'}]}))
    secret='isolated-test-key'; (tenant/'jwt_secret.txt').write_text(secret)
    db=sqlite3.connect(tenant/'gamingrom.db')
    db.execute('CREATE TABLE gaming_sessions (id INTEGER, date TEXT, last_updated INTEGER, lnr TEXT, navn TEXT, computer TEXT, time_slot INTEGER, fra TEXT, til TEXT)'); db.close()
    def encoded(value): return base64.urlsafe_b64encode(json.dumps(value).encode()).decode().rstrip('=')
    unsigned=encoded({'alg':'HS256'})+'.'+encoded({'sub':'fixture','exp':int(time.time())+600,'token_use':'access'})
    token=unsigned+'.'+base64.urlsafe_b64encode(hmac.new(secret.encode(),unsigned.encode(),hashlib.sha256).digest()).decode().rstrip('=')
    prelude='$_SERVER["HTTP_HOST"]="probe.localhost";$_SERVER["REQUEST_METHOD"]="GET";$_SERVER["REMOTE_ADDR"]="127.0.0.1";$_COOKIE["PHPSESSID"]="probe-session";$_SERVER["HTTP_AUTHORIZATION"]="Bearer ".$argv[2];'
    def run(code): return subprocess.check_output([php,'-r',prelude+code,str(root),token]).decode()
    blocker='session_save_path($argv[1]."/tmp");session_id("probe-session");session_start();$_SESSION["csrf_token"]="fixture-csrf";echo "ready\\n";fflush(STDOUT);usleep(1500000);'
    for endpoint in ('tenant','data','sessions'):
        process=subprocess.Popen([php,'-r',blocker,str(root)],stdout=subprocess.PIPE)
        try:
            process.stdout.readline(); started=time.monotonic()
            result=json.loads(run('require $argv[1]."/public/api/'+endpoint+'/index.php";'))
            elapsed=time.monotonic()-started
            assert elapsed<.75, (endpoint,elapsed)
            assert result['status']=='success' if endpoint=='tenant' else isinstance(result,list)
            print(f'PASS {endpoint}: reads bypass held session lock ({elapsed:.3f}s)')
        finally: process.wait(timeout=4)
    # Simulate slow work after CSRF generation and validation. Neither may retain its lock.
    for action in ('generate','validate'):
        code=prelude+'require $argv[1]."/config.php";require ROOT."/logging.php";$_SERVER["HTTP_X_CSRF_TOKEN"]="fixture-csrf";require ROOT."/csrf/'+action+'.php";echo "ready\\n";fflush(STDOUT);usleep(1500000);'
        process=subprocess.Popen([php,'-r',code,str(root),token],stdout=subprocess.PIPE)
        try:
            assert process.stdout.readline()==b'ready\n'
            started=time.monotonic()
            run('require $argv[1]."/config.php";if (!startCsrfSession()) exit(2);session_write_close();')
            elapsed=time.monotonic()-started
            assert elapsed<.75, (action,elapsed)
            print(f'PASS {action}: session lock released before slow request work ({elapsed:.3f}s)')
        finally: process.wait(timeout=4)
    result=run('require $argv[1]."/config.php";require ROOT."/logging.php";$_SERVER["HTTP_X_CSRF_TOKEN"]="wrong";require ROOT."/csrf/validate.php";')
    assert json.loads(result)['message']=='CSRF token validation failed'
    print('PASS invalid CSRF is still rejected')
