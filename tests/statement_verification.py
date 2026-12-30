"""Local integration check. Run after composer install. Requires Python and PHP CLI."""
import hashlib
import json
import uuid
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
    for user_id, role in [(1,"viewer"), (2,"cashier")]:
        conn.execute("INSERT INTO users(id,name,email,password) VALUES (?,?,?,?)",
                     (user_id, role, role+"@example.test", hashed))
        conn.execute("INSERT INTO branch_staff VALUES (?,1,1,?)", (user_id,role))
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
    def field(page):
        return re.search(r'name="_token"[^>]*value="([^"]+)"',page)[1]
    def movement(amount):
        row=conn.execute("""INSERT INTO documents(branch_id,user_id,kind,day,due,reference,details,request_key,fingerprint)
          VALUES(1,2,'opening_party','2026-11-05','2026-11-05','test','{}',?,'test')""",(str(uuid.uuid4()),))
        for key,value in [('customer:1',amount),('equity',-amount)]:
            conn.execute("INSERT INTO entries(document_id,account,currency,native_minor,base_minor,rate) VALUES(?,?,'USD',?,?,'1')",(row.lastrowid,key,value,value))
        conn.commit()
    def session():
        return request.build_opener(request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
    try:
        for _ in range(100):
            try:
                with socket.create_connection(("127.0.0.1",port),timeout=.2): break
            except OSError: time.sleep(.05)
        conn.execute("INSERT INTO parties VALUES(1,1,'customer','Private Customer','USD','')")
        conn.execute("UPDATE users SET is_admin=1 WHERE id=2")
        movement(123456)
        client=session()
        call("/login",{"email":"cashier@example.test","password":password,"_token":field(call("/login"))})
        staff=client
        def pdf(extra=''):
            url=origin+'/statement?account=customer:1&from=2026-11-01&to=2026-11-30&download=pdf'+extra
            data=staff.open(url).read()
            assert data.startswith(b'%PDF-')
            return data
        def links():
            return conn.execute("SELECT token FROM customer_statement_links ORDER BY rowid").fetchall()
        pdf('&internal=1')
        pdf('&analysis=1')
        assert not links()
        pdf()
        pdf('&lang=ar')
        assert len(links())==1
        url='/verify/'+links()[0][0]
        client=session()
        assert "Link unavailable" in call('/verify/'+'0'*32,status=404)
        assert 'تحقق من رصيدك' in call(url+'?lang=ar')
        form=call(url+'?lang=en')
        assert 'Private Customer' not in form and '1,234.56' not in form
        call(url,{'amount':'1234.56'},403)
        def check(amount,side='due',status=200):
            return call(url,{'_token':field(call(url)),'amount':amount,'side':side},status)
        assert 'Check the amount' in check('12,34',status=422)
        assert 'does not match' in check('1234.56','credit')
        assert 'does not match' in check('1200')
        ok=check('1,234.56')
        assert 'Balance verified' in ok and 'Private Customer' not in ok and '1,234.56' not in ok
        assert 'Balance verified' in check('١٢٣٤٫٥٦')
        assert 'does not match' in check('0')
        pdf()
        client=session()
        assert 'Attempt limit' in check('1234.56',status=429)
        conn.execute("UPDATE customer_statement_links SET retry_at=0")
        movement(-150000)
        assert 'Statement updated' in check('1234.56')
        pdf()
        assert len(links())==2
        url='/verify/'+links()[-1][0]
        assert 'Balance verified' in check('265.44','credit')
        print('Statement verification passed')
    except Exception:
        print((Path(temp)/'http.log').read_text()[-1600:])
        raise
    finally:
        server.terminate()
        server.wait()
