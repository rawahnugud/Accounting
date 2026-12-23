"""Production-shaped and isolated-sandbox HTTP regression, using only synthetic data."""
import http.cookiejar
import os
import re
import shutil
import socket
import sqlite3
import subprocess
import tempfile
import time
import uuid
from pathlib import Path
from urllib import error, parse, request

root=Path(__file__).resolve().parents[1]
password="Synthetic-confirm-123!"
owner="owner@example.test"
other="other@example.test"
staff="cashier@example.test"

def run_case(project, temp, sandbox=False):
    storage=project/"storage" if sandbox else temp/"storage"
    dbpath=project/"database/sandbox.sqlite" if sandbox else temp/"live.sqlite"
    dbpath.touch()
    backups=temp/("sandbox-backups" if sandbox else "live-backups")
    for d in ("framework/sessions","framework/views","framework/cache/data","logs"):
        (storage/d).mkdir(parents=True,exist_ok=True)
    env=dict(os.environ,APP_KEY="a"*32,APP_ENV="local",APP_DEBUG="false",DB_CONNECTION="sqlite",DB_DATABASE=str(dbpath),
             LARAVEL_STORAGE_PATH=str(storage),ACCOUNTING_RESET_OWNER_EMAIL=owner,ACCOUNTING_BACKUPS=str(backups),ACCOUNTING_SANDBOX="1" if sandbox else "0")
    if sandbox:
        wrong=dict(env,DB_DATABASE=str(temp/"live.sqlite"))
        failure=subprocess.run(["php","-r","require 'bootstrap/runtime.php'; App\\Database::open();"],cwd=project,env=wrong,capture_output=True)
        assert failure.returncode!=0
    subprocess.run(["php","artisan","migrate"],cwd=project,env=env,check=True)
    hashed=subprocess.check_output(["php","-r","echo password_hash(trim(fgets(STDIN)),PASSWORD_BCRYPT);"],input=password.encode()).decode()
    with sqlite3.connect(dbpath) as db:
        db.executemany("INSERT INTO users(id,name,email,password,is_admin) VALUES(?,?,?,?,?)",[(1,"Owner",owner,hashed,1),(2,"Admin",other,hashed,1),(3,"Cashier",staff,hashed,0)])
        db.executescript("""INSERT INTO companies VALUES(1,'Synthetic','USD'); INSERT INTO branches VALUES(1,1,'Main');
          INSERT INTO branch_staff VALUES(3,1,1,'cashier'); INSERT INTO cash_accounts VALUES(1,1,1,'Bank','bank','USD');
          INSERT INTO parties VALUES(1,1,'customer','Customer','USD',''); INSERT INTO numbering VALUES(1,'TEST',1);""")
    def post_open():
        code="""require 'bootstrap/runtime.php'; $b=new App\\Accounting\\Books(App\\Database::open(),1,1);
          $b->transact(['kind'=>'opening','cash'=>'1','amount'=>'20','day'=>'2026-12-23','reference'=>'Trial','request_key'=>(string)Symfony\\Component\\Uid\\Uuid::v4()]);"""
        subprocess.run(["php","-r",code],cwd=project,env=env,check=True)
    post_open()
    with socket.socket() as sock:
        sock.bind(("127.0.0.1",0)); port=sock.getsockname()[1]
    origin=f"http://127.0.0.1:{port}"
    logfile=temp/("sandbox.log" if sandbox else "live.log")
    with logfile.open("w") as log:
        server=subprocess.Popen(["php","-d","log_errors=1","-d","error_log=/dev/stderr","-S",f"127.0.0.1:{port}","-t","public","public/index.php"],cwd=project,env=env,stdout=subprocess.DEVNULL,stderr=log)
    def call(client,path,data=None,status=200):
        try: response=client.open(origin+path,data=None if data is None else parse.urlencode(data).encode())
        except error.HTTPError as exc: response=exc
        with response:
            body=response.read().decode()
            assert response.status==status,(path,response.status,status,logfile.read_text()[-3500:],body[:300])
            return body
    def field(page,name):
        return re.search(r'name="'+name+r'"[^>]*value="([^"]+)"',page)[1]
    def form(page,path):
        return re.search(r'<form[^>]*action="'+re.escape(path)+r'"[^>]*>(.*?)</form>',page,re.S)[1]
    def login(email):
        client=request.build_opener(request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        page=call(client,"/login")
        assert "Staff sign in" not in call(client,"/login",{"email":email,"password":password,"_token":field(page,"_token")})
        return client
    def count():
        with sqlite3.connect(dbpath) as db: return db.execute("SELECT COUNT(*) FROM documents").fetchone()[0]
    try:
        for _ in range(100):
            try:
                with socket.create_connection(("127.0.0.1",port),timeout=.2): break
            except OSError: time.sleep(.05)
        a=login(owner); b=login(other); c=login(staff)
        assert "Reset financial data" in call(a,"/settings")
        assert "Reset financial data" not in call(b,"/settings")
        for client in (b,c):
            call(client,"/settings/owner-maintenance",status=404)
            call(client,"/settings/owner-maintenance",{"confirmation":"RESET-TRIAL-ENTRIES"},status=404)
        assert "Only the owner can change this account." in call(b,"/settings",{"_token":field(call(b,"/settings"),"_token"),"action":"staff password","user":"1","password":"Not-allowed-123!"})
        # Preview must become invalid if new financial data is written before confirmation.
        page=call(a,"/settings/owner-maintenance")
        data={"_token":field(form(page,"/settings/owner-maintenance"),"_token"),"preview":field(page,"preview"),"confirmation":"RESET-TRIAL-ENTRIES","staff_stopped":"yes","password":"wrong-password"}
        assert "Password confirmation failed" in call(a,"/settings/owner-maintenance",data) and count()==1
        page=call(a,"/settings/owner-maintenance")
        data.update(_token=field(form(page,"/settings/owner-maintenance"),"_token"),preview=field(page,"preview"),password=password)
        post_open()
        assert "Financial data changed" in call(a,"/settings/owner-maintenance",data) and count()==2
        page=call(a,"/settings/owner-maintenance")
        data.update(_token=field(form(page,"/settings/owner-maintenance"),"_token"),preview=field(page,"preview"))
        assert "Financial reset verified" in call(a,"/settings/owner-maintenance",data) and count()==0
        assert len(list(backups.glob("*.sqlite")))==1
        assert count()==0
        post_open()
        page=call(a,"/settings/staff-view")
        data={"_token":field(form(page,"/settings/staff-view"),"_token"),"staff":"3","password":password}
        landing=call(a,"/settings/staff-view",data)
        assert "Viewing as" in landing and staff in landing
        assert ("SANDBOX" in landing)==sandbox
        page=call(a,"/sale")
        sale_form=re.search(r'<form class="card task-form with-summary entry-form"[^>]*>(.*?)</form>',page,re.S)[1]
        if not sandbox:
            call(a,"/new",{"_token":field(sale_form,"_token"),"kind":"sale"},status=403)
            assert count()==1
        else:
            data={"_token":field(sale_form,"_token"),"kind":"sale","request_key":field(page,"request_key"),"mode":"save",
                  "day":"2026-12-23","customer":"1","currency":"USD","amount":"12","passenger":"Test Passenger","reference":"Sandbox test"}
            posted=call(a,"/new",data)
            assert count()==2,(posted[-3000:],logfile.read_text()[-2000:])
        call(a,"/settings/owner-maintenance",status=404)
        call(a,"/settings/staff-view",status=404)
        page=call(a,"/dashboard")
        token=field(form(page,"/settings/staff-view/exit"),"_token")
        assert "Staff sign in" in call(a,"/settings/staff-view/exit",{"_token":token})
        with sqlite3.connect(dbpath) as db:
            assert db.execute("SELECT user_id FROM audit_events WHERE action='Staff view started'").fetchone()==(1,)
            assert db.execute("SELECT user_id FROM audit_events WHERE action='Staff view ended'").fetchone()==(1,)
            if sandbox:
                assert db.execute("SELECT user_id FROM documents WHERE kind='sale'").fetchone()==(3,)
                assert db.execute("SELECT user_id FROM audit_events WHERE action='Sandbox staff operation'").fetchone()==(1,)
    finally:
        server.terminate(); server.wait(timeout=10)

def copy_project(dest):
    dest.mkdir(parents=True)
    for folder in ("app","bootstrap","database","public","resources","templates","vendor","scripts"):
        shutil.copytree(root/folder,dest/folder,ignore=shutil.ignore_patterns("*.sqlite*",".env","sessions"))
    for name in ("artisan","composer.json","composer.lock"): shutil.copy2(root/name,dest/name)

with tempfile.TemporaryDirectory() as tmp:
    base=Path(tmp)
    run_case(root,base)
    # Real separate app root, DB, autoloader and session storage; never copy any private files.
    sandbox=base/"accounting-sandbox"; copy_project(sandbox)
    run_case(sandbox,base,True)
    with sqlite3.connect(base/"live.sqlite") as db:
        assert db.execute("SELECT COUNT(*) FROM documents").fetchone()==(1,)
    # Verify actual cPanel installer on a new checkout and refuse destructive reinstallation.
    installed=base/"installer"/"accounting-sandbox"; copy_project(installed)
    setup=subprocess.run(["bash","scripts/prepare-sandbox.sh","accounts-test.example.test"],cwd=installed,capture_output=True,text=True)
    assert setup.returncode==0,setup.stderr[-3000:]
    assert "Sandbox administrator: sandbox-admin@example.test" in setup.stdout and "Sandbox staff: sandbox-staff@example.test" in setup.stdout
    assert "ACCOUNTING_SANDBOX=1" in (installed/".env").read_text()
    with sqlite3.connect(installed/"database/sandbox.sqlite") as db:
        assert db.execute("SELECT email,is_admin FROM users ORDER BY id").fetchall()==[("sandbox-admin@example.test",1),("sandbox-staff@example.test",0)]
        assert db.execute("SELECT COUNT(*) FROM documents").fetchone()==(0,)
    assert subprocess.run(["bash","scripts/prepare-sandbox.sh","accounts-test.example.test"],cwd=installed,capture_output=True).returncode!=0
    print("PASS hidden owner reset, password and stale preview protections, other-admin denial, read-only production staff view, sandbox staff posting and isolated live data, sandbox installer")
