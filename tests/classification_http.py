"""Exercise the classification with an administrator, a staff member, and a sample database."""
import http.cookiejar
import json
import os
import re
import secrets
import socket
import sqlite3
import subprocess
import tempfile
import time
from datetime import datetime
from pathlib import Path
from urllib import error, parse, request
from zoneinfo import ZoneInfo

os.chdir(Path(__file__).resolve().parents[1])
php=os.environ.get("PHP_BINARY","php")
with tempfile.TemporaryDirectory() as tmp:
    db=Path(tmp)/"test.sqlite"; db.touch()
    for d in ["framework/sessions","framework/views","framework/cache/data","logs"]:
        (Path(tmp)/d).mkdir(parents=True)
    env=dict(os.environ,APP_ENV="local",APP_DEBUG="false",APP_KEY="base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=",
             DB_CONNECTION="sqlite",DB_DATABASE=str(db),SESSION_DRIVER="file",CACHE_STORE="file",LARAVEL_STORAGE_PATH=tmp)
    subprocess.run([php,"artisan","migrate","--force"],env=env,check=True)
    password=secrets.token_urlsafe(20)
    hashed=subprocess.check_output([php,"-r","echo password_hash(trim(fgets(STDIN)),PASSWORD_BCRYPT);"],input=password.encode()).decode()
    conn=sqlite3.connect(db)
    conn.executescript("""
      INSERT INTO companies VALUES(1,'Example','USD');
      INSERT INTO branches VALUES(1,1,'Main'),(2,1,'Other');
      INSERT INTO cash_accounts VALUES(1,1,1,'Bank','bank','USD');
      INSERT INTO parties VALUES(1,1,'creditor','Test Creditor','USD',''),(2,1,'employee','Test Employee','USD','');
    """)
    for i,role in [(1,"admin"),(2,"cashier")]:
        conn.execute("INSERT INTO users(id,name,email,password,is_admin) VALUES(?,?,?,?,?)",(i,role,role+"@example.test",hashed,role=="admin"))
        conn.execute("INSERT INTO branch_staff VALUES(?,1,1,?)",(i,"cashier"))
    conn.commit()
    with socket.socket() as sock:
        sock.bind(("127.0.0.1",0)); port=sock.getsockname()[1]
    origin=f"http://127.0.0.1:{port}"
    logfile=Path(tmp)/"http.log"
    with logfile.open("w") as log:
        server=subprocess.Popen([php,"-S",f"127.0.0.1:{port}","-t","public","public/index.php"],env=env,stdout=log,stderr=log)
        def call(path,data=None,status=200,binary=False):
            try: response=client.open(origin+path,data=None if data is None else parse.urlencode(data).encode())
            except error.HTTPError as exc: response=exc
            with response:
                assert response.status==status,(path,response.status,status,logfile.read_text()[-3000:])
                raw=response.read(); return raw if binary else raw.decode()
        def field(page,name):
            return re.search(r'name="'+name+r'"[^>]*value="([^"]+)"',page)[1]
        def login(role):
            c=request.build_opener(request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
            global client
            client=c
            page=call("/login")
            call("/login",{"email":role+"@example.test","password":password,"_token":field(page,"_token")})
            return c
        def post(task,kind,**fields):
            page=call("/"+task)
            payload=dict(_token=field(page,"_token"),request_key=field(page,"request_key"),kind=kind,mode="save",day="2026-01-05",reference=task,**fields)
            result=call("/"+task,payload)
            assert "Saved to the ledger." in result,(task,result[:500])
        try:
            for _ in range(100):
                try:
                    with socket.create_connection(("127.0.0.1",port),timeout=.2): break
                except OSError: time.sleep(.05)
            admin=login("admin")
            post("opening","opening",cash=1,amount="2000")
            post("loan","loan",cash=1,creditor=1,amount="1000")
            post("payroll","payroll",employee=2,amount="200",currency="USD")
            post("salary-payment","salary_payment",employee=2,cash=1,amount="100")
            page=call("/settings?setup=fixed%20asset")
            assert "Add fixed asset account" in page
            assert "Saved." in call("/settings?setup=fixed%20asset",dict(_token=field(page,"_token"),action="fixed asset",branch=1,name="Demo Laptop"))
            asset_page=call("/accounts?category=Non-current%20assets")
            assert "Demo Laptop" in asset_page
            quick=call("/settings",dict(_token=field(asset_page,"_token"),action="quick-add",branch=1,quick_page="accounts",quick_scope="non-current-assets",kind="asset",name="Quick Office Furniture"))
            assert "Saved." in quick and "Quick Office Furniture" in quick and "Non-current assets" in quick
            assert "Demo Laptop" in call("/asset-purchase?asset=1")
            post("asset-purchase","asset_purchase",asset=1,cash=1,amount="500")
            post("asset-depreciation","asset_depreciation",asset=1,amount="50",currency="USD")
            today=datetime.now(ZoneInfo("Africa/Khartoum")).strftime("%Y-%m-%d")
            page=call("/settings?setup=account%20maturity&branch=1&account=creditor%3A1&day="+today)
            assert 'value="creditor:1"' in page and 'name="amount"' in page
            saved=call("/settings?setup=account%20maturity",dict(_token=field(page,"_token"),action="account maturity",branch=1,account="creditor:1",day=today,amount="700",reason="Contract reviewed"))
            assert "Saved." in saved, saved[:1000]
            chart=call("/accounts?category=Non-current%20liabilities")
            assert "Test Creditor" in chart and "700.00" in chart and "Test Employee" not in chart
            chart=call("/accounts?category=Current%20liabilities")
            assert "Test Creditor" in chart and "Test Employee" in chart and "Payroll payable" in chart
            statement=call("/statement?list=non-current-liabilities&account=creditor:1")
            assert "Non-current liabilities" in statement and "700.00" in statement and "300.00" in statement
            assert "Test Employee" not in statement
            pdf=call("/statement?list=non-current-liabilities&account=creditor:1&download=pdf",binary=True)
            assert pdf.startswith(b"%PDF")
            report=call("/reports?focus=sheet&from=2026-01-01&to="+today)
            for label in ["Current assets","Non-current assets","Current liabilities","Non-current liabilities","Payroll payable","Fixed assets","Accumulated depreciation","Long-term obligations"]:
                assert label in report,label
            assert "Unbalanced difference" not in report
            ar=call("/accounts?category=Current%20liabilities&lang=ar")
            assert "الخصوم المتداولة" in ar and "مرتبات وأجور مستحقة" in ar
            ar=call("/reports?focus=sheet&to="+today)
            assert "إجمالي الأصول غير المتداولة" in ar and "مرتبات وأجور مستحقة" in ar
            # Workspace search is branch-scoped, read-only and uses the saved document links.
            page=call("/dashboard?lang=en")
            assert 'id="workspace-command"' in page and 'data-workspace-command' in page
            token=field(page,"_token")
            results=json.loads(call("/workspace/search",dict(_token=token,q="Test Creditor")))["items"]
            assert any(r["url"]=="/statement?account=creditor%3A1" or "account=creditor:1" in r["url"] for r in results),results
            docs=json.loads(call("/workspace/search",dict(_token=token,q="loan")))["items"]
            assert any(r["group"]=="documents" and r["url"].startswith("/d/") for r in docs),docs
            call("/workspace/search",dict(_token="invalid",q="loan"),419)
            assert 'data-copy-reference="D-1"' in call("/d/1")
            daily=call("/daily-review?day=2026-01-05")
            assert "Daily review" in daily and "2,400.00" in daily and "3,000.00" in daily and "600.00" in daily
            assert "Unbalanced journal documents" in daily and "read-only book-balance check" in daily
            call("/daily-review?day=bad-date",status=422)
            conn.execute("INSERT INTO parties(branch_id,kind,name,currency) VALUES(2,'customer','Other confidential account','USD')")
            conn.commit()
            assert json.loads(call("/workspace/search",dict(_token=token,q="Other confidential")))["items"]==[]
            assert json.loads(call("/workspace/search?branch=2",dict(_token=token,q="Other confidential")))["items"]
            staff=login("cashier")
            page=call("/accounts?category=Non-current%20liabilities&lang=en")
            assert "Test Creditor" in page
            token=field(page,"_token")
            call("/workspace/search?branch=2",dict(_token=token,q="Other confidential"),404)
            call("/daily-review?branch=2",status=404)
            assert "Daily review" in call("/daily-review?day=2026-01-05")
            call("/asset-purchase",status=403)
            call("/settings?setup=account%20maturity",status=403)
            conn.commit()
            assert conn.execute("SELECT SUM(base_minor) FROM ledger").fetchone()==(0,)
            print("PASS current and non-current chart/statement/report, split creditor, fixed asset purchase/depreciation, Arabic and roles; all posted lines balance.")
        finally:
            server.terminate(); server.wait()
