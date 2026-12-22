"""Local integration check. Run after composer install. Requires Python and PHP CLI."""
import http.cookiejar
import os
import re
import secrets
import socket
import sqlite3
import subprocess
import tempfile
import time
from pathlib import Path
from urllib import error, parse, request

os.chdir(Path(__file__).resolve().parents[1])
php = os.environ.get("PHP_BINARY", "php")

with tempfile.TemporaryDirectory() as temp:
    db = Path(temp) / "test.sqlite"
    db.touch()
    env = dict(os.environ, APP_ENV="local", APP_DEBUG="false", APP_KEY="base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=",
               DB_CONNECTION="sqlite", DB_DATABASE=str(db), SESSION_DRIVER="file", CACHE_STORE="file",
               LARAVEL_STORAGE_PATH=temp, LOG_CHANNEL="errorlog")
    for folder in ["framework/sessions", "framework/views", "framework/cache/data", "logs"]:
        (Path(temp) / folder).mkdir(parents=True)
    subprocess.run([php, "artisan", "migrate", "--force"], env=env, check=True)
    password = secrets.token_urlsafe(18)
    hashed = subprocess.check_output([php, "-r", "echo password_hash(trim(fgets(STDIN)), PASSWORD_BCRYPT);"],
                                     input=password.encode()).decode()
    conn = sqlite3.connect(str(db))
    conn.executescript("""

        INSERT INTO companies VALUES (1,'Example','USD');
        INSERT INTO branches VALUES (1,1,'Main'),(2,1,'Other');
        INSERT INTO cash_accounts VALUES (1,1,1,'Bank','bank','USD'),(2,1,1,'Safe','safe','USD');
    """)
    env.update(ACCOUNTING_BACKUPS=temp+"/copies",ACCOUNTING_OFFSITE_FILE=temp+"/none")
    for user_id, role in [(1,"viewer"), (2,"cashier")]:
        conn.execute("INSERT INTO users(id,name,email,password) VALUES (?,?,?,?)",
                     (user_id, role, role+"@example.test", hashed))
        conn.execute("UPDATE users SET is_admin=? WHERE id=?", (int(user_id==2),user_id))
    conn.commit()
    with socket.socket() as sock:
        sock.bind(("127.0.0.1", 0))
        port = sock.getsockname()[1]
    origin = f"http://127.0.0.1:{port}"
    server = subprocess.Popen([php,"-d","log_errors=1","-d","error_log=/dev/stderr","-S",f"127.0.0.1:{port}","-t","public","public/index.php"],env=env,
                              stdout=subprocess.DEVNULL,stderr=open(Path(temp)/"http.log","w"))
    def call(path, data=None, status=200):
        body = None if data is None else parse.urlencode(data).encode()
        try:
            response = client.open(origin+path, data=body)
        except error.HTTPError as exc:
            response = exc
        with response:
            assert response.status == status, (path, response.status, status, (Path(temp)/"http.log").read_text()[-3500:])
            return response.read().decode()
    def field(page, name):
        return re.search(r'name="'+name+r'"[^>]*value="([^"]+)"',page)[1]
    try:
        for _ in range(100):
            try:
                with socket.create_connection(("127.0.0.1",port),timeout=.2): break
            except OSError: time.sleep(.05)
        def login(role):
            global client
            client = request.build_opener(request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
            return call("/login", {"email":role+"@example.test","password":password,"_token":field(call("/login"),"_token")})
        url="/settings/security"
        def action(name,**data):
            csrf=field(call(url).split('class="safety">')[1],"_token")
            return call(url,dict(action=name,_token=csrf,**data))
        login("viewer")
        call(url,status=403)
        other=client
        login("cashier")
        admin=client
        assert "viewer@example.test" in call(url)
        assert "النسخ" in call(url+"?lang=ar")
        call(url+"?lang=en")
        call(url,dict(action="snapshot",_token="bad"),403)
        assert "Action completed" in action("snapshot")
        assert "Action completed" in action("test")
        assert "Action completed" in action("revoke",email="viewer@example.test")
        client=other
        assert "Staff sign in" in call("/")
        client=admin
        assert 'name="otp"' not in call(url)
        assert "last two hours" in call(url)
        for age in (1801, 7180, 7200):
            conn.execute("UPDATE staff_sessions SET last_seen=?", (int(time.time())-age,))
            conn.commit()
            page=call(url)
            if age < 7200:
                assert "last two hours" in page
            else:
                assert "Staff sign in" in page and 'name="otp"' not in page
        login("cashier")
        assert "last two hours" in call(url)
        subprocess.run(["bash","scripts/scheduled-backup.sh"],env=env,check=True)
        for name in ["daily","weekly","monthly","halfhour","manual"]:
            assert list(Path(temp+"/copies").glob(name+"-*.sqlite"))
        copies=Path(temp+"/copies")
        snapshot=next(copies.glob("daily-*.sqlite"))
        subprocess.run([php,"scripts/prepare-recovery.php",snapshot.name,"--prepare-copy"],env=env,check=True)
        with sqlite3.connect(next(copies.glob("recovery-*"))) as recovered:
            assert recovered.execute("SELECT count(*) FROM staff_sessions").fetchone()==(0,)
            assert recovered.execute("SELECT count(*) FROM users").fetchone()==(2,)
        broken=copies/"damaged.sqlite"
        broken.write_bytes(b"corrupt")
        os.utime(broken,(time.time()+10,)*2)
        assert subprocess.run([php,"scripts/prepare-recovery.php",broken.name,"--prepare-copy"],env=env,capture_output=True).returncode!=0
        assert conn.execute("PRAGMA integrity_check").fetchone()==("ok",)
        assert conn.execute("SELECT count(*) FROM users").fetchone()==(2,)
        print("PASS admin controls, Arabic, CSRF, snapshot, recovery, revocation, password login, two-hour idle expiry, schedule")
    finally:
        server.terminate()
        server.wait()
