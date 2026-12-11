"""Run with python3 tests/database-locking.py (PHP CLI with SQLite3 required)."""
import os, pathlib, sqlite3, subprocess, tempfile, time
helper = pathlib.Path(__file__).resolve().parents[1] / 'database.php'
php = os.environ.get('PHP_BIN', 'php')
with tempfile.TemporaryDirectory() as tmp:
    path = str(pathlib.Path(tmp) / 'test.db')
    db = sqlite3.connect(path)
    db.execute('CREATE TABLE sessions (name TEXT)'); db.commit()
    def child(configured, write=False):
        code = ('require $argv[1]; $db = openTenantDatabase($argv[2]);' if configured else '$db = new SQLite3($argv[2]);')
        code += ('$stmt=$db->prepare("INSERT INTO sessions VALUES (\'test\')");' if write else '$stmt=$db->prepare("SELECT * FROM sessions");')
        code += 'if (!$stmt || !$stmt->execute()) exit(2);'
        return subprocess.Popen([php, '-r', code, str(helper), path], stdout=subprocess.PIPE, stderr=subprocess.PIPE)
    db.execute('BEGIN EXCLUSIVE')
    p=child(False)
    assert p.wait(timeout=2)==2, 'Baseline must reproduce locked prepare'
    db.rollback()
    for mode in ('delete','wal'):
        db.execute(f'PRAGMA journal_mode={mode}')
        for write in (False, True):
            db.execute('BEGIN EXCLUSIVE')
            p=child(True,write)
            time.sleep(.3)
            if mode=='delete' or write:
                assert p.poll() is None, 'Connection should wait for the lock'
            db.rollback()
            out,err=p.communicate(timeout=6)
            assert p.returncode==0, err.decode()
            print(f'PASS {mode}: {"write" if write else "read"} succeeds after concurrent lock')
    db.execute('PRAGMA journal_mode=delete'); db.execute('BEGIN EXCLUSIVE')
    started=time.monotonic(); p=child(True)
    assert p.wait(timeout=7)==2
    assert 4.5 < time.monotonic()-started < 7, 'Lock wait must be bounded'
    db.rollback(); db.close()
    print('PASS persistent lock fails after bounded timeout')
