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
    def register(page):
        assert page.count('<section class="executive-register"') == 1
        panel=page.split('<section class="executive-register"',1)[1].split("</section>",1)[0]
        assert panel.count('<table class="stack">')==1 and 'data-key="salesOpen"' not in page
        return panel
    def field(page, name):
        return re.search(r'name="'+name+r'"[^>]*value="([^"]+)"',page)[1]
    try:
        for _ in range(100):
            try:
                with socket.create_connection(("127.0.0.1",port),timeout=.2): break
            except OSError: time.sleep(.05)
        for role in ["viewer","cashier"]:
            client = request.build_opener(request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
            login = call("/branches/1")
            assert "Staff sign in" in login and "/favicon.ico" in login
            assert 'class="guest login-page"' in login and 'class="login-form"' in login and 'class="login-recovery"' in login
            assert 'autocomplete="username"' in login and 'autocomplete="current-password"' in login
            assert "Welcome back" in login and "/assets/login.css" in login and '/forgot-password' in login
            arabic = call("/login?lang=ar")
            assert 'dir="rtl"' in arabic and "مرحبًا بعودتك" in arabic and 'dir="ltr"' in arabic
            login = call("/login?lang=en")
            creds = {"email":role+"@example.test","password":"wrong","_token":field(login,"_token")}
            assert "Unable to sign in" in call("/login",creds)
            creds["password"] = password
            assert "Staff sign in" not in call("/login",creds)
            home = call("/")
            assert "/assets/login.css" not in home
            assert 'data-theme="light"' in home and 'class="theme-toggle" aria-pressed="true"' in home
            assert 'media="screen" href="/assets/glass.css?v=2"' in home
            # Retired feature cannot be opened or posted to by any member of staff.
            for path in ("/profit-sharing", "/profit-sharing/access", "/profit-share-credit", "/new?task=profit_share_credit"):
                call(path, status=404)
                if path != "/new?task=profit_share_credit" or role != "viewer":
                    call(path, {"_token":field(home,"_token"),"kind":"profit_share_credit"}, status=404)
            assert "/profit-sharing" not in home and "/profit-share-credit" not in home
            assert "Recent transactions" in home and "recent=sales" in register(home) and 'data-key="boardOpen"' in home
            assert 'id="daily-work-title">Daily operations' in home and '/banks?action=statement' in home

            assert home.count('aria-label="Main navigation"') == 1
            desktop=home.split('aria-label="Desktop navigation">',1)[1].split('</nav>',1)[0]
            assert re.findall(r'data-section="([^"]+)"', desktop) == ["services","chart","accounts","cash-safe","banks","staff","reports"]
            assert '/accounts?category=Equity' in desktop and '/banks?action=statement' in desktop
            assert re.search(r'class="tabos-dashboard" href="/dashboard"\s+aria-current="page"', desktop)
            assert desktop.index('class="tabos-dashboard"') < desktop.index('data-section="reports"')
            assert '/ledger?history=sales' in desktop and '/ledger?history=refunds' in desktop
            assert '/ledger?history=bank-in' in desktop and '/ledger?history=safe-out' in desktop
            assert 'value="payroll"' not in call("/ledger?history=payroll")

            assert '/statement?list=customer' in desktop and '/statement?list=supplier' in desktop
            assert ('/banks?action=deposit' in desktop) == (role != "viewer")
            assert ('/cash-safe?action=withdrawal' in desktop) == (role != "viewer")
            assert ('href="/sale"' in desktop) == (role != "viewer")
            assert 'data-section="users"' not in desktop and 'href="/payroll"' not in desktop

            main_nav=home.split('aria-label="Main navigation">',1)[1].split('</nav>',1)[0]
            direct, more = main_nav.split('<details class="nav-more"',1)
            assert all(f'href="/{slug}"' in direct for slug in ("dashboard","accounts","banks","cash-safe"))
            assert all(f'href="/{slug}"' in direct and f'href="/{slug}"' in more for slug in ('services','staff-salaries','reports'))
            assert 'href="/statement"' in more
            assert ('href="/new"' in more) == (role != "viewer")
            assert 'href="/settings"' not in more

            call("/branches/2",status=404)
            call("/banks?branch=2",status=404)
            call("/services?branch=2",status=404)
            call("/settings?directory=1",status=403)
            call("/settings/backup",{},404)
            services = call("/services")
            taskhub = services.split('<main id="workspace"',1)[1]
            assert ('href="/sale"' in taskhub and 'href="/refund"' in taskhub) == (role != "viewer")
            assert 'href="/statement?list=customer"' in taskhub and 'href="/ledger"' in taskhub
            assert "Chart of accounts" in call("/accounts") and "Daily journal" in call("/accounts")
            assert "Account balances" in call("/reports")

            banks = call("/banks")
            assert 'account=cash:1' in banks and 'account=cash:2' not in banks
            if role == "viewer":
                assert 'href="/transfer?destination=1"' not in call("/banks?action=deposit")
                assert "/banks?action=deposit" not in banks and 'href="/cash-safe?action=deposit#add-cash"' not in home
                assert "Payroll and staff settings are available to administrators." in call("/staff-salaries")
            else:
                bank_in=call("/banks?action=deposit")
                assert "<details open>" in bank_in and '/transfer?destination=1' in bank_in and '/transfer?cash=1' not in bank_in
                bank_out=call("/banks?action=withdrawal")
                assert "<details open>" in bank_out and '/transfer?cash=1' in bank_out and '/transfer?destination=1' not in bank_out
                assert '/statement?account=cash:1' in call("/banks?action=statement")
                assert "Bank deposit" in banks and "Bank withdrawal" in banks and "Record an owner contribution" not in banks
                for url, name, value in [("/transfer?destination=1","destination",1),("/transfer?cash=1","cash",1),("/transfer?destination=2","destination",2),("/receipt?cash=2","cash",2),("/supplier-payment?cash=1","cash",1),("/fee?cash=2","cash",2)]:
                    html = call(url)
                    picker = re.search(r'<select name="'+name+r'"[^>]*>(.*?)</select>',html,re.S)[1]
                    assert re.search(r'<option value="'+str(value)+r'"[^>]*selected',picker), url
                assert 'href="/cash-safe?action=deposit#add-cash"' in home
                intake=call("/cash-safe?action=deposit")
                assert "Where did the cash come from?" in intake and 'class="cash-source"' in intake
                assert '/transfer?destination=2' in intake and '/receipt?cash=2' in intake and '/deposit?cash=2' not in intake
                assert 'data-entry-destination="destination"' in call("/transfer?destination=2&desk=safe&desk_field=destination")
            assert "Account statement" in call("/statement?account=cash:1")
            assert "Account statement" in call("/statement?account=cash:2")
            for download in ("","pdf","excel"):
                call("/statement?account=cash:1&profit=detail&download="+download,status=403)
            bank_statement = call("/statement?account=cash:1&list=bank")
            bank_picker = bank_statement.split('id="statement-account"',1)[1].split('</select>',1)[0]
            assert 'value="cash:1"' in bank_picker and 'value="cash:2"' not in bank_picker and 'value="sales"' not in bank_picker
            assert 'name="list" value="bank"' in bank_statement and 'list=bank' in bank_statement.split("Download PDF",1)[0]
            safe_picker = call("/statement?list=safe").split('id="statement-account"',1)[1].split('</select>',1)[0]
            assert 'value="cash:2"' in safe_picker and 'value="cash:1"' not in safe_picker
            call("/statement?account=cash:2&list=bank",status=404)
            revenue_picker = call("/statement?list=revenue").split('id="statement-account"',1)[1].split('</select>',1)[0]
            assert 'value="sales"' in revenue_picker and 'value="expense"' not in revenue_picker
            focused_report = call("/reports?focus=sheet&show[]=profit")
            assert '<h2 id="report-sheet">' in focused_report and '<h2 id="report-profit">' not in focused_report
            assert 'name="focus" value="sheet"' in focused_report and 'report-kpis' not in focused_report
            if role != "viewer":
                scoped_form=call("/transfer?destination=1&desk=bank&desk_field=destination")
                source=scoped_form.split('name="cash"',1)[1].split('</select>',1)[0]
                destination=scoped_form.split('name="destination"',1)[1].split('</select>',1)[0]
                assert 'value="2"' in source and 'value="2"' not in destination and 'value="1"' in destination


            page = call("/branches/1")
            form = {"source":"1","destination":"2","amount":"40.05","_token":field(page,"_token")}
            if role == "viewer":
                assert "Record a transfer" not in page and "view-only access" in page
                call("/settings",status=403)
                call("/branches/2/office/report",status=404)
                call("/new",form,403)
                call("/branches/1/transfers",form,403)
            else:
                form["request_key"] = field(page,"request_key")
                assert "Bank (bank)" in page
                # Fund the bank with exactly the three transfers below (as transfer #1), so a fourth would overdraw it.
                conn.execute("INSERT INTO cash_accounts VALUES (3,1,1,'Seed','bank','USD')")
                conn.execute("INSERT INTO treasury_transfers(id,company_id,branch_id,currency,source_id,destination_id,amount_minor,request_key,actor) VALUES (1,1,1,'USD',3,1,105305,'seed','seed')")
                conn.commit()
                expired = call("/branches/1/transfers",{**form,"_token":"invalid"})
                assert "This form expired." in expired and 'value="40.05"' in expired
                assert "Choose two different accounts." in call("/branches/1/transfers",{**form,"destination":"1"})
                assert "Use at most 2 decimal places." in call("/branches/1/transfers",{**form,"amount":"1.234"})
                assert "Too many fractional" not in call("/branches/1/transfers?lang=ar",{**form,"amount":"1.234"})
                call("/branches/1?lang=en")
                for _ in range(2):
                    assert "Transfer #2 recorded." in call("/branches/1/transfers",form)
                assert "Transfer #3 recorded." in call("/branches/1/transfers",{**form,"amount":"1,000.50","request_key":field(page,"request_key")[:-4]+"beef"})
                assert "Transfer #4 recorded." in call("/branches/1/transfers",{**form,"amount":"١٢٫٥","request_key":field(page,"request_key")[:-4]+"cafe"})
                assert "below zero" in call("/branches/1/transfers",{**form,"amount":"0.01","request_key":field(page,"request_key")[:-4]+"dead"})
                assert "Transfer #2 recorded." in call("/branches/1/transfers",form)
                assert conn.execute("SELECT actor,amount_minor FROM treasury_transfers WHERE actor<>'seed'").fetchall() == [("staff:2",4005),("staff:2",100050),("staff:2",1250)]
                call("/ping",status=204)
                conn.execute("DELETE FROM branch_staff WHERE user_id=2")
                conn.commit()
                call("/branches/1/transfers",form,404)
            assert "Staff sign in" in call("/logout",{"_token":field(page,"_token")})
            assert "Staff sign in" in call("/branches/1")
        conn.execute("UPDATE users SET is_admin=1 WHERE id=2")
        conn.commit()
        client = request.build_opener(request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        page = call("/login")
        call("/login", {"email":"cashier@example.test","password":password,"_token":field(page,"_token")})
        control = call("/settings")
        token = field(control,"_token")
        assert "Admin control panel" in control
        assert 'Download backup' in control
        backup_token=field(control,'backup_token')
        assert 'This form expired.' in call('/settings/backup',dict(backup_token='bad',password=password))
        assert 'Password confirmation failed' in call('/settings/backup',dict(backup_token=backup_token,password='wrong'))
        with client.open(origin+'/settings/backup',parse.urlencode(dict(backup_token=backup_token,password=password)).encode()) as result:
            assert 'no-store' in result.headers['Cache-Control']
            assert result.headers.get_filename().endswith('-UTC.sqlite')
            restored=Path(temp)/'restored.sqlite'
            restored.write_bytes(result.read())
            assert restored.stat().st_size==int(result.headers['Content-Length'])
        with sqlite3.connect(restored) as copy:
            assert copy.execute('PRAGMA integrity_check').fetchone()==('ok',)
            for table in ('users','branches','cash_accounts','entries','documents','parties','treasury_transfers'):
                sql='SELECT * FROM '+table+' ORDER BY rowid'
                assert copy.execute(sql).fetchall()==conn.execute(sql).fetchall()
        assert not list(Path(temp).glob('.accounting-backup-*'))
        assert conn.execute("SELECT user_id FROM audit_events WHERE action='Database backup'").fetchone()==(2,)
        print('PASS restricted backup download, database integrity, restored records and cleanup')
        # The feature must be absent even for administrators and historical delegates.
        conn.execute("INSERT INTO profit_share_access VALUES (1,2,1)")
        conn.commit()
        for route in ("/profit-sharing", "/profit-sharing/access", "/profit-share-credit", "/new?task=profit_share_credit", "/new"):
            if route != "/new":
                call(route, status=404)
            call(route, {"_token":token,"kind":"profit_share_credit","mode":"save"}, status=404)
        for lang in ("en","ar"):
            for route in ("/dashboard","/settings","/services","/reports","/new"):
                retired_page=call(route+"?lang="+lang)
                assert "/profit-sharing" not in retired_page and "/profit-share-credit" not in retired_page
        call("/dashboard?lang=en")
        print("PASS profit sharing and its old direct routes are removed for every role")
        desk=control.split('aria-label="Desktop navigation">',1)[1].split('</nav>',1)[0]
        assert re.findall(r'data-section="([^"]+)"', desk)[-3:] == ["reports","users","control"]
        assert 'href="/payroll"' in desk and 'setup=user' in desk

        assert 'href="/settings"' in control and 'href="/settings/activity"' in control
        assert 'href="/settings?category=Company%20and%20accounting%20settings"' in control
        assert 'nav-entry" data-mobile-current' in call("/reports")

        assert "Record an owner contribution" in call("/banks")
        assert "Record an owner withdrawal" in call("/banks")
        assert "Pay a salary" in call("/staff-salaries") and "Employee salary terms" in call("/staff-salaries")
        for group, account in [("Assets","cash:1"),("Expenses","service_cost"),("Revenue","sales"),("Equity","equity")]:
            chart = call("/accounts?category="+group)
            assert f'<h2>{group}</h2>' in chart and f'account={account}' in chart
        assert "<h2>Liabilities</h2>" in call("/accounts?category=Liabilities")
        assert re.search(r'href="/accounts"\s+aria-current="page"',chart)
        arabic_banks = call("/banks?lang=ar")
        assert 'lang="ar" dir="rtl"' in arabic_banks and 'إيداع بنكي' in arabic_banks
        assert 'استلام النقد' in call("/cash-safe") and 'صرف النقد' in call("/cash-safe")
        assert 'إضافة نقد' in call("/dashboard")
        assert 'الدليل المحاسبي' in call("/accounts") and 'قيود اليومية' in call("/accounts")
        assert 'عمليات التذاكر والخدمات' in call("/services")
        assert 'إعادة إصدار' in call("/sale")

        call("/dashboard?lang=en")
        assert conn.execute("SELECT COUNT(*) FROM documents").fetchone()[0]==0

        assert "Who saved, edited, deleted" not in control and "Leave register" not in control
        for category, label in [("Company and accounting settings","Who saved, edited, deleted"),("Staff and permissions","Leave register")]:
            assert label in call("/settings?"+parse.urlencode({"category":category}))
        dashboard = call("/")
        assert 'class="register-filters no-print"' in register(dashboard) and 'class="register-empty"' in register(dashboard)
        assert "Recent transactions" in dashboard and "All transactions" in register(dashboard) and "Journal entries" not in dashboard and "board-more" in dashboard
        all_panel=register(dashboard)
        assert all_panel.count("General ledger")==1 and "No transactions recorded yet." in all_panel and "Gross profit" not in all_panel
        empty_sales=register(call("/dashboard?recent=sales"))
        assert empty_sales.count("General ledger")==1 and "Saved sales will appear here." in empty_sales and "Gross profit" in empty_sales
        assert "No transactions recorded yet." not in empty_sales and "recent=sales" in empty_sales
        assert "No transactions recorded yet." in register(call("/dashboard?recent=unknown"))
        ar_sales=register(call("/dashboard?recent=sales&lang=ar"))
        assert all(label in ar_sales for label in ("أحدث الحركات","جميع الحركات","المبيعات","مجمل الربح"))
        call("/dashboard?lang=en")
        assert "executive-register" in dashboard and "finance-cards" in dashboard and 'class="finance-trends' in dashboard and 'privacy-switch' in dashboard and "list=cash" in dashboard
        assert 'class="studio-brand"' in dashboard and "Account movement" in dashboard
        assert "Currency basis" in dashboard and "Book total in" in dashboard
        assert 'data-section="control" data-current' in call("/settings?category=Company+and+accounting+settings")
        assert 'data-section="banks" data-current' in call("/statement?list=bank")
        assert 'data-section="cash-safe" data-current' in call("/statement?list=safe")
        bank_page=call("/banks")
        assert 'class="bank-grid"' in bank_page and "Book balance" in bank_page
        assert 'Net book balances' in bank_page and 'class="bank-filters"' in bank_page
        assert 'class="bank-board"' not in call('/cash-safe')
        assert 'studio-responsive-report' in call("/reports?focus=sheet")
        assert 'studio-responsive-table' in call("/daily-review")
        cash_list=call("/statement?list=cash")
        cash_options=cash_list.split('id="statement-account"',1)[1].split("</select>",1)[0]
        assert 'value="cash:' in cash_options and 'value="customer:' not in cash_options and 'value="supplier:' not in cash_options
        assert 'name="quick_scope" value="cash"' in cash_list
        menu = call("/new")
        daily = menu.split('<div class="tc-quick">',1)[1].split("</div>",1)[0]
        assert daily.count("<a ") == 5 and 'href="/sale"' in daily and 'href="/transfer"' in daily and 'href="/fee"' in daily
        assert 'href="/balance-transfer"' in menu and 'id="tc-search"' in menu
        assert menu.count('class="tc-card"')==6 and menu.count('class="tc-row"')==27
        assert 'action=deposit#add-cash' in menu and 'action=withdrawal' in menu
        assert 'مركز المعاملات' in call('/new?lang=ar')
        call('/new?lang=en')
        assert 'href="/reverse"' in menu and 'href="/reverse"' not in daily
        assert "Journal entries" in call("/ledger")
        for section in ["dashboard","report","post","export","statements"]:
            call("/branches/2/office/"+section)
        # Old long addresses redirect to the short ones, keeping the branch only when it is not the main one.
        old = client.open(origin+"/branches/1/office/report?view=statement&from=2026-01-01")
        assert old.url == origin+"/statement?from=2026-01-01", old.url
        assert client.open(origin+"/branches/1/office/post?task=supplier_payment").url == origin+"/supplier-payment"
        assert client.open(origin+"/branches/2/office/dashboard").url == origin+"/dashboard?branch=2"
        assert client.open(origin+"/control").url == origin+"/settings"
        call("/settings", {"_token":token,"action":"party","branch":1,"kind":"customer","name":"Client A","currency":"USD"})
        for setup in ["cash","currency","rate","party","credit limit","supplier limit",
                      "installment","user","access","salary terms","leave",
                      "leave decision","company profile","company name","service category","numbering","close period"]:
            query = parse.urlencode({"setup":setup})
            assert 'name="action" value="'+setup+'"' in call("/settings?"+query)
        assert "Check day." in call("/settings?setup=rate", dict(_token=token, action="rate",
                                   branch=1, currency="SDG", rate="2500"))
        assert "Register supplier" in control
        supplier_form = call("/settings?setup=party&kind=supplier")
        assert re.search(r'<option value="supplier" selected', supplier_form)
        directory = call("/settings?directory=1")
        assert re.search(r'href="[^"]*account=customer(?:%3A|:)1[^"]*">Client A</a>', directory)
        invalid_rate = call("/settings?setup=rate", dict(_token=token, action="rate", branch=1,
                            currency="USD", day="2026-01-01", rate="2500"))
        assert "The reporting currency always uses a rate of 1." in invalid_rate
        assert conn.execute("SELECT COUNT(*) FROM rates WHERE currency='USD'").fetchone()==(0,)
        post = call("/sale")
        data = {"_token":token,"request_key":field(post,"request_key"),"day":"2026-01-01","kind":"sale",
                "service":"Visa","reference":"Test sale","passenger":"Test passenger","customer":1,"amount":"15.25","currency":"USD","mode":"preview"}
        assert "Enter the passenger name." in call("/new",{**data,"passenger":""})
        assert '<select name="supplier" required>' in post and 'Supplier / Creditor (optional)' not in post
        for svc in ('','Ticket'):
            assert 'Select a supplier or creditor for this ticket.' in call('/new',{**data,'service':svc,'mode':'save'})
        assert not conn.execute('SELECT id FROM documents').fetchone()
        review=call("/new",data)
        assert "Confirm posting" in review and 'class="card entry-review"' in review
        sale_page=call("/sale")
        assert sale_page.index('id="entry-details"') < sale_page.index('id="entry-booking"') < sale_page.index('id="entry-supplier"')
        assert 'data-fx-review' in sale_page
        assert '/deposit?cash=2' in call("/cash-safe?action=deposit")
        assert "Fields marked with an asterisk are required." in sale_page and 'class="form-summary studio-entry-summary"' in sale_page and 'Transaction summary' in sale_page
        assert 'form-studio.css?v=6' in sale_page and 'entry-heading-meta' in sale_page
        assert '<label class="entry-supplier-account">' in sale_page
        assert sale_page.index('id="entry-details"') < sale_page.index('id="entry-booking"') < sale_page.index('id="entry-supplier"')
        receipt_page=call("/receipt")
        assert receipt_page.index('id="entry-details"') < receipt_page.index('id="entry-amount"')
        assert "Amount and reference" in receipt_page

        assert 'name="mode" value="save"' in sale_page and 'name="mode" value="preview"' in sale_page
        assert '<details class="form-section focus-disclosure optional-notes">' in sale_page
        assert 'class="entry-heading"' in sale_page and 'with-summary entry-form' in sale_page
        pricing = sale_page.split('<details class="entry-options">',1)[1].split('</details>',1)[0]
        assert "Airline commission" in pricing and "Reference" in pricing
        for form in (sale_page,call("/reissue")):
            assert not any(f'name="{name}"' in form for name in ('service_fee','system_price','supplier_fee'))
            assert 'name="cost"' in form and 'name="amount"' in form and 'data-fee-caption' not in form
        assert all(f'name="{name}"' in pricing for name in ('reference','commission'))
        assert ' required' not in pricing and 'name="cost"' not in pricing
        legacy = call("/new",{**data,"mode":"edit","system_price":"100","service_fee":"3%","amount":""})
        assert "This draft used automatic fees" in legacy and 'name="cost" required' in legacy and 'name="service_fee"' not in legacy
        reopened = call("/new",{**data,"mode":"edit","commission":"3%"})
        assert '<details class="entry-options" open>' in reopened and 'value="3%"' in reopened
        for path in ('/receipt','/transfer','/payroll','/fee'):
            assert 'with-summary entry-form' in call(path)
        reverse_page=call("/reverse")
        assert '<input name="note" required' in reverse_page and 'optional-notes' not in reverse_page
        selected_statement=call("/statement?account=cash:1&list=bank")
        assert '<details class="focus-disclosure statement-filters">' in selected_statement
        assert 'class="stmt-more"' in selected_statement and "More actions" in selected_statement and 'download=csv' in selected_statement
        assert 'name="period" value="all"' in call("/reports")

        assert 'name="branch" value="2"' in call("/statement?branch=2")
        assert 'name="branch" value="2"' in call("/reports?branch=2")

        assert "Test sale" in call("/new",{**data,"mode":"edit"})
        assert conn.execute("SELECT COUNT(*) FROM documents").fetchone()[0]==0
        data["mode"]="confirm"
        assert "Service sale D-1" in call("/new",data)
        call("/new",data)
        assert conn.execute("SELECT COUNT(*) FROM documents").fetchone()[0]==1
        assert "15.25" in register(call("/dashboard"))
        sales=register(call("/dashboard?recent=sales"))
        assert "Test sale" in sales and "15.25 USD" in sales
        assert '<strong class="signature-profit"><bdi>15.25</bdi></strong>' in sales
        assert 'aria-label="Edit D-1"' in sales and 'aria-label="Delete D-1"' in sales
        assert "Test sale" not in register(call("/dashboard?branch=2&recent=sales"))
        call("/overview")
        call("/workbook")
        def entry(kind, **values):
            page = call("/"+kind)
            payload = dict(_token=token,request_key=field(page,"request_key"),day="2026-01-01",
                           reference="Office test",mode="confirm",kind=kind)
            call("/new",dict(payload,**values))
        entry("receipt",cash="1",customer="1",amount="5")
        all_panel=register(call("/dashboard"))
        sales=register(call("/dashboard?recent=sales"))
        assert "Test sale" in all_panel and "Office test" in all_panel
        assert "Test sale" in sales and "Office test" not in sales
        bank_in=call("/ledger?history=bank-in")
        assert re.search(r'href="/d/2\?back=',bank_in) and 'value="bank-in" selected' in bank_in
        assert "Client A" in bank_in.split('<table class="journal">',1)[1]  # Both sides of the entry are retained.
        assert 'href="/d/2?' not in call("/ledger?history=safe-out")
        sales_only=call("/ledger?history=sales")
        assert 'href="/d/1?' in sales_only and 'href="/d/2?' not in sales_only
        assert "D-2" in call("/export?history=bank-in") and "D-2" not in call("/export?history=safe-out")
        assert 'href="/dashboard?branch=2"' in call("/reports?branch=2")

        # Matching is retired: the endpoint is gone, and deleting a document removes any old allocation on it.
        call("/matches",dict(_token=token),404)
        conn.execute("INSERT INTO matches(branch_id,account,debit_doc,credit_doc,amount_minor,user_id,request_key,debit_base,credit_base) VALUES (1,'customer:1',1,2,500,2,?,500,500)",(str(uuid.uuid4()),))
        conn.commit()
        assert conn.execute("SELECT outstanding_minor FROM open_items WHERE id=1").fetchone()==(1025,)
        call("/new",dict(_token=token,amend=2,mode="void",reason="Old allocation"))
        assert conn.execute("SELECT COUNT(*) FROM matches").fetchone()==(0,)
        assert conn.execute("SELECT COUNT(*) FROM match_history").fetchone()==(1,)
        assert conn.execute("SELECT outstanding_minor FROM open_items WHERE id=1").fetchone()==(1525,)
        entry("receipt",cash="1",customer="1",amount="5")
        draft_key=str(uuid.uuid4())
        unfinished=dict(kind="sale",customer="1",currency="USD",day="2026-11-27",
                        amount="576",cost="500",cost_currency="USD",reference="00",passenger="Test passenger",request_key=draft_key)
        conn.execute("INSERT INTO requests(branch_id,requested_by,request_key,payload) VALUES (1,2,?,?)",
                     (draft_key,json.dumps(unfinished)))
        conn.commit()
        assert "Continue entry" in call("/")
        assert 'value="576"' in call("/new?draft=1")
        assert "Select a supplier or creditor for the cost" in call("/new",{**unfinished,"_token":token,"mode":"save"})
        assert conn.execute("SELECT state FROM requests").fetchone()==("pending",)
        corrected={**unfinished,"_token":token,"mode":"save","supplier":"new","new_supplier":"Supplier One"}
        for _ in range(2):
            assert "Saved to the ledger." in call("/new",corrected)
        doc=conn.execute("SELECT id FROM documents WHERE request_key=?",(draft_key,)).fetchone()[0]
        assert conn.execute("SELECT state,document_id FROM requests").fetchone()==("posted",doc)
        assert conn.execute("SELECT SUM(base_minor) FROM entries WHERE document_id=?",(doc,)).fetchone()==(0,)
        assert conn.execute("SELECT -SUM(base_minor) FROM entries WHERE account IN ('sales','service_cost') AND document_id=?",(doc,)).fetchone()==(7600,)
        assert "76.00" in call("/")
        statement_url="/statement?account=customer:1&from=2026-11-01&to=2026-11-30"
        # Admins reach the re-rate form from the control panel shortcuts and from a client's statement, with the client, currency and dates filled in.
        assert "Re-rate a client" in call("/settings")
        assert "Re-rate this account" not in call(statement_url)  # Client A is in the reporting currency
        rerate_form=call("/settings?setup=rerate&branch=1&account=customer:1&currency=SDG&from=2026-11-01&to=2026-11-30")
        assert re.search(r'<option value="customer:1" data-currencies="USD" data-branch="1" selected>',rerate_form) and '<option selected>SDG</option>' in rerate_form and 'value="2026-11-01"' in rerate_form and 'value="2026-11-30"' in rerate_form
        profit_url=statement_url+"&profit=detail&in=USD"
        profit_page=call(profit_url)
        assert "Profitability statement" in profit_page and "Test passenger" in profit_page and "Supplier One" in profit_page and "76.00" in profit_page
        assert "Profitability summary" in call(statement_url+"&profit=summary")
        assert "No trading transactions" in call(profit_url+"&service=absent")
        assert "كشف الربحية" in call(profit_url+"&lang=ar")
        with client.open(origin+profit_url+"&download=pdf") as pdf:
            assert pdf.read(5)==b"%PDF-"
        import xml.etree.ElementTree as ET
        workbook=ET.fromstring(call(profit_url+"&download=excel&lang=en"))
        assert "Supplier One" in "".join(workbook.itertext())
        call("/statement?account=cash:1&profit=detail",status=404)
        customer_copy=call(statement_url)
        assert "Closing balance" in customer_copy and "586.25" in customer_copy and "/edit/" in customer_copy and "Void" not in customer_copy
        assert 'class="statement-letterhead financial-letterhead"' in customer_copy and 'class="statement-figures statement-totals"' in customer_copy and "Total charges" in customer_copy and "Total payments" in customer_copy
        assert 'printed-line-details' in customer_copy and 'classification-note' in customer_copy
        assert "Supplier One" not in customer_copy.split('<article class="statement-paper">',1)[1].split('</article>',1)[0]
        assert "Closing balance" in call(statement_url+"&download=csv")
        with client.open(origin+statement_url+"&download=pdf") as pdf:
            assert pdf.headers["Content-Type"]=="application/pdf" and pdf.read(5)==b"%PDF-", pdf.headers
        assert 'href="/receipt?customer=1&amp;back=' in customer_copy
        assert ">Details<" in customer_copy and 'name="pnr"' in call("/sale")
        balances=call("/statement")
        assert 'id="so"' in balances and 'data-bucket="creditor"' in balances
        assert 'data-account="customer:1" data-name="Client A"' in balances
        assert re.search(r'href="/statement\?account=customer(?:%3A|:)1&amp;from=',balances)
        only_clients=call("/statement?list=customer").split('<div class="statement-balances">',1)[1]
        assert "Net owed to us" in only_clients and "Cash on hand" not in only_clients and "Net we owe" not in only_clients
        empty_supplier=call("/statement?list=supplier")
        assert "Supplier balances" in empty_supplier and "Net owed to us" not in empty_supplier
        supplier_options=empty_supplier.split('id="statement-account"',1)[1].split('</select>',1)[0]
        assert 'value="customer:1"' not in supplier_options and 'value="supplier:' in supplier_options


        receipt=call("/receipt?customer=1&back=/statement?account=customer:1")
        assert re.search(r'<option value="1"[^>]*selected>Client A',receipt) and 'name="back" value="/statement?account=customer:1"' in receipt
        call(statement_url,dict(_token=token,external="580",side="Dr"),403)
        call(statement_url.replace("customer:1","customer:999999"),status=404)
        call("/settings",dict(_token=token,action="currency",branch=1,code="GBP",precision="2",initial_rate="2000"))
        assert conn.execute("SELECT rate FROM rates WHERE currency='GBP'").fetchone()==("2000",)
        call("/settings",dict(_token=token,action="user",name="New staff",email="new@example.test",password=password,branch=1,role="cashier",salary_currency="USD"))
        assert conn.execute("SELECT p.name FROM employee_logins l JOIN parties p ON p.id=l.employee_id").fetchone()==("New staff",)
        call("/settings",dict(_token=token,action="numbering",branch=1,prefix="MT",next="100"))
        entry("fee",cash="1",amount="1")
        assert conn.execute("SELECT label FROM document_numbers").fetchone()==("MT-000100",)
        call("/reports?group=customer&from=2026-01-01&to=2026-12-31")
        ticket_supplier=conn.execute("SELECT id FROM parties WHERE name='Supplier One' AND branch_id=1").fetchone()[0]
        entry("sale",supplier=ticket_supplier,customer="1",amount="10",passenger="محمد أحمد",route="KRT/JED")
        travel=conn.execute("SELECT MAX(id) FROM documents WHERE kind='sale'").fetchone()[0]
        for term in ["محمد","KRT/JED"]:
            assert f"D-{travel}" in call("/ledger?search="+parse.quote(term))
        # A deleted sale and its hidden reversal drop out of recent sales; the ledger keeps both.
        assert f'href="/d/{travel}"' in call("/dashboard")
        call("/new",dict(_token=token,amend=travel,mode="void",reason="Entered twice"))
        assert f'href="/d/{travel}"' not in call("/dashboard") and f"D-{travel}" in call("/ledger?ledger_scope=audit")
        for endpoint in ("/ledger","/export","/workbook"):
            assert f"D-{travel}" not in call(endpoint+"?search=KRT%2FJED")
            assert f"D-{travel}" in call(endpoint+"?ledger_scope=audit&search=KRT%2FJED")
        call("/settings",dict(_token=token,action="rate",branch=1,currency="GBP",rate="٢٬٥٠٠",day="2026-02-01"))
        assert conn.execute("SELECT rate FROM rates WHERE currency='GBP' AND effective='2026-02-01'").fetchone()==("2500",)
        # The rate form names the pair and shows cross rates between foreign currencies, read through USD.
        call("/settings",dict(_token=token,action="rate",branch=1,currency="SDG",rate="25",day="2026-02-01"))
        # A second rate on the same date corrects the first instead of failing as a duplicate.
        assert "Saved." in call("/settings",dict(_token=token,action="rate",branch=1,currency="SDG",rate="2500",day="2026-02-01"))
        assert conn.execute("SELECT rate FROM rates WHERE currency='SDG' AND effective='2026-02-01'").fetchall()==[("2500",)]
        rates=call("/settings?setup=rate")
        assert "one USD buys" in rates and "Saved exchange rates" in rates and "Calculated cross rates" in rates and "<bdi>1 GBP</bdi>" in rates and "= SDG" in rates
        saved_rates=rates.split('<table class="saved-exchange-rates">',1)[1].split("</table>",1)[0]
        assert "<bdi>1 USD = 2000 GBP</bdi>" in saved_rates and "<bdi>1 USD = 2500 SDG</bdi>" in saved_rates
        assert "<bdi>2026-02-01</bdi>" in saved_rates and "1 USD = 25 SDG" not in saved_rates
        ar_rates=call("/settings?setup=rate&lang=ar")
        assert "أسعار الصرف المحفوظة" in ar_rates and "1 USD = 2500 SDG" in ar_rates
        call("/dashboard?lang=en")
        assert "<bdi>2,000</bdi>" in rates and "<bdi>1.25</bdi>" in rates and "<bdi>0.8</bdi>" in rates  # 1 USD = 2,000 GBP; 1 GBP = 1.25 SDG; 1 SDG = 0.8 GBP
        report=call("/reports?from=2026-01-01&to=2026-12-31")
        assert "Total assets" in report and "Aging of open balances" in report and "Unbalanced difference" not in report
        # From the start reaches back to the first entry, such as imported history before the go-live.
        first=conn.execute("SELECT MIN(day) FROM ledger WHERE branch_id=1").fetchone()[0]
        assert f'<time datetime="{first}">' in call("/statement?account=customer:1&period=all")
        assert f'value="{first}"' in call("/reports?period=all")
        assert "Outstanding" in call("/receipt")
        assert "Sales this month" in call("/dashboard") and "Bank and safe balances" in call("/dashboard") and "Match open items" not in call("/dashboard")
        assert "Total in" in call("/dashboard") and "Total in" in call("/reports")
        # Choosing GBP as the total currency is remembered across screens; report columns, sections and presets filter the output.
        gbp=call("/reports?in=GBP&period=year&cols[]=&show[]=&show[]=profit&account=customer:1")
        assert "<th><bdi>USD</bdi></th>" not in gbp and "<bdi>GBP</bdi></th></tr></thead>" in gbp and "Balance sheet at" not in gbp
        assert '<input type="hidden" name="show[]" value="profit">' in gbp
        assert '<option selected>GBP</option>' in call("/dashboard") and "<bdi>GBP</bdi>" in call("/ledger")
        call("/reports?in=USD")
        viewer_id=conn.execute("SELECT id FROM users WHERE email='viewer@example.test'").fetchone()[0]
        admin_id=conn.execute("SELECT id FROM users WHERE is_admin=1 ORDER BY id LIMIT 1").fetchone()[0]
        call("/settings",dict(_token=token,action="access",user=viewer_id,branch=1,role="admin"))
        assert conn.execute("SELECT is_admin FROM users WHERE id=?",(viewer_id,)).fetchone()==(1,)
        call("/settings",dict(_token=token,action="access",user=viewer_id,branch=1,role="viewer"))
        assert conn.execute("SELECT is_admin FROM users WHERE id=?",(viewer_id,)).fetchone()==(0,)
        assert "cannot remove your own" in call("/settings",dict(_token=token,action="access",user=admin_id,branch=1,role="viewer"))
        assert conn.execute("SELECT is_admin FROM users WHERE id=?",(admin_id,)).fetchone()==(1,)
        assert "Re-rated 0 entries." in call("/settings",dict(_token=token,action="rerate",branch=1,currency="SDG",**{"from":"2026-01-01"},to="2026-01-02",rate="3000",reason="None"))
        signed_in=client
        client=request.build_opener(request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        assert "Forgot password?" in call("/login")
        forgot=call("/forgot-password")
        assert "reset link is on its way" in call("/forgot-password",dict(_token=field(forgot,"_token"),email="viewer@example.test"))
        conn.execute("DELETE FROM password_reset_tokens"); conn.commit()
        forged=request.Request(origin+"/forgot-password",data=parse.urlencode(dict(_token=field(forgot,"_token"),email="viewer@example.test")).encode(),headers={"Host":"evil.example"})
        try: client.open(forged).close()
        except error.HTTPError: pass
        assert conn.execute("SELECT COUNT(*) FROM password_reset_tokens").fetchone()==(0,)
        call("/forgot-password",dict(_token=field(forgot,"_token"),email="viewer@example.test"))
        raw="ab"*32
        conn.execute("UPDATE password_reset_tokens SET token=? WHERE email='viewer@example.test'",(hashlib.sha256(raw.encode()).hexdigest(),))
        conn.commit()
        login=call("/login")
        assert 'type="password"' in login and "'Show'" in login
        for _ in range(7): locked=call("/login",{"email":"viewer@example.test","password":"wrong-password-1","_token":field(login,"_token")})
        assert "Too many sign-in attempts" in locked
        with client.open(origin+"/reset-password/"+raw) as response:
            assert "no-store" in response.headers["Cache-Control"]
            assert response.headers["Referrer-Policy"] == "no-referrer"
            assert "frame-ancestors" in response.headers["Content-Security-Policy"]
            reset=response.read().decode()
        assert "do not match" in call("/reset-password/"+raw,dict(_token=field(reset,"_token"),password="new-password-123",confirm="other-password-1"))
        assert "Password changed" in call("/reset-password/"+raw,dict(_token=field(reset,"_token"),password="new-password-123",confirm="new-password-123"))
        assert "invalid or has expired" in call("/reset-password/"+raw)
        login=call("/login")
        assert "Recent transactions" in call("/login",{"email":"viewer@example.test","password":"new-password-123","_token":field(login,"_token")})
        viewer_sales=register(call("/dashboard?recent=sales"))
        assert "Gross profit" in viewer_sales and 'class="row-actions"' not in viewer_sales
        # Exhaust the current IP allowance without exposing account existence.
        client=request.build_opener(request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        conn.execute("DELETE FROM password_reset_tokens")
        conn.execute("UPDATE password_reset_attempts SET attempts=10")
        conn.commit()
        assert "reset link is on its way" in call("/forgot-password",dict(_token=field(call("/forgot-password"),"_token"),email="viewer@example.test"))
        assert conn.execute("SELECT COUNT(*) FROM password_reset_tokens").fetchone()==(0,)
        client=signed_in
        with client.open(origin+"/ledger") as response:
            assert "no-store" in response.headers["Cache-Control"]
        assert "doc-back" not in call("/d/1?back=//evil.example") and "doc-back back-link" in call("/d/1?back=/dashboard")
        assert "Delete this entry?" in call("/d/1") and 'aria-label="Edit D-' in call("/ledger")
        assert "Accounting details" in call("/d/1") and "Net debit" not in call("/d/1") and "Journal entries" not in call("/d/1")
        assert "Due date" not in call("/transfer") and "Due date" not in call("/sale")
        print("PASS allocations, cancellations, management report, recovered sale, registrations, workbook and document numbering")
        ar = call("/dashboard?lang=ar")
        assert 'lang="ar" dir="rtl"' in ar and 'تسجيل عملية بيع' in ar
        assert 'العمليات اليومية' in ar and 'الحقول المعلّمة بنجمة مطلوبة.' in call("/sale")
        assert all(label in ar for label in ("الرئيسية","المزيد","البنوك","الخزينة"))

        assert 'تحصيل دفعة من عميل' in call("/dashboard")
        form_ar = call("/sale")
        assert 'المرجع · عمولة شركة الطيران' in form_ar and 'سعر البيع' in form_ar and 'name="kind" value="sale"' in form_ar
        assert 'لوحة الإدارة' in call("/settings")
        assert 'القيمة' in call("/reports")
        assert 'lang="en" dir="ltr"' in call("/?lang=en")
        print("PASS language switch, persistence, RTL reports and stable transaction codes")
        # Correct the posted fee, then void its replacement. Failed retries leave one audit event.
        fee=conn.execute("SELECT id FROM documents WHERE kind='fee'").fetchone()[0]
        endpoint="/new"
        assert 'name="amend"' in call("/edit/"+str(fee))
        change=dict(_token=token,amend=fee,mode="save",day="2026-01-01",reason="Test typo",cash=1,amount="2")
        call(endpoint,{**change,"amount":"invalid"})
        assert not conn.execute("SELECT id FROM documents WHERE reversal_of=?",(fee,)).fetchone()
        # Edit from the document page: Save lands on the replacement, not on the old document now marked deleted.
        with client.open(origin+endpoint,parse.urlencode({**change,"back":f"/d/{fee}"}).encode()) as landed: landed=landed.url
        call(endpoint,change)
        assert conn.execute("SELECT count(*) FROM audit_events WHERE action='Amend document'").fetchone()==(1,)
        amended=conn.execute("SELECT max(id) FROM documents WHERE kind='fee'").fetchone()[0]
        assert landed==origin+f"/d/{amended}", landed
        call(endpoint,dict(_token=token,amend=amended,mode="void",reason="Duplicate fee"))
        assert conn.execute("SELECT sum(base_minor) FROM ledger WHERE account='expense'").fetchone()==(0,)
        conn.execute("INSERT INTO documents(branch_id,user_id,kind,day,due,reference,details,request_key,fingerprint) VALUES(1,2,'legacy_ticket_cost','2026-01-02','2026-01-02','ARS','{}','import-1','test')")
        legacy=conn.execute("SELECT last_insert_rowid()").fetchone()[0]
        conn.executemany("INSERT INTO entries(document_id,account,currency,native_minor,base_minor,rate) VALUES(?,?,'USD',?,?,'1')",[(legacy,'service_cost',500,500),(legacy,'supplier:2',-500,-500)])
        conn.commit()
        assert 'value="5.00"' in call("/d/"+str(legacy))
        call(endpoint,dict(_token=token,amend=legacy,mode="save",reason="Supplier correction",reference="ARS corrected",ticket="00123",amount="6.00"))
        assert conn.execute("SELECT native_minor FROM entries JOIN documents ON documents.id=document_id WHERE reference='ARS corrected' AND account='supplier:2'").fetchone()==(-600,)
        call("/settings",dict(_token=token,action="party",branch=1,kind="customer",name="Typoo",currency="USD"))
        party=conn.execute("SELECT id FROM parties WHERE name='Typoo'").fetchone()[0]
        directory=call("/settings?directory=1")
        assert 'account-directory-search' in directory and 'Typoo' in directory and 'data-kind="customer"' in directory
        assert f'edit=party:{party}' in directory or f'edit=party%3A{party}' in directory
        assert 'value="Typoo"' in call(f"/settings?directory=1&edit=party:{party}")
        edit=dict(_token=token,directory="party",record=party,reason="Typo",name="Corrected",detail="Contact")
        assert 'Corrected' in call("/settings?directory=1&kind=customer",dict(edit,action="Edit account"))
        type_editor=call(f"/settings?directory=1&edit=party:{party}")
        assert 'name="account_kind"' in type_editor and 'name="confirm_type"' in type_editor
        assert 'Confirm the account type correction.' in call("/settings?directory=1&kind=customer",dict(edit,action="Edit account",account_kind="supplier"))
        assert conn.execute("SELECT kind FROM parties WHERE id=?",(party,)).fetchone()==("customer",)
        changed=call("/settings?directory=1&kind=customer",dict(edit,action="Edit account",account_kind="supplier",confirm_type="1"))
        assert 'Corrected' in changed and 'data-kind="supplier"' in changed
        assert conn.execute("SELECT kind,currency FROM parties WHERE id=?",(party,)).fetchone()==("supplier","USD")
        assert conn.execute("SELECT COUNT(*) FROM audit_events WHERE action='Edit account' AND json_extract(detail,'$.before.id')=? AND json_extract(detail,'$.kind')='supplier'",(party,)).fetchone()==(1,)
        call("/settings",dict(edit,action="Delete unused account"))
        assert not conn.execute("SELECT id FROM parties WHERE id=?",(party,)).fetchone()
        call("/settings",dict(edit,action="Delete unused account",record=1))
        assert conn.execute("SELECT id FROM parties WHERE id=1").fetchone()
        call("/settings",dict(_token=token,action="party",branch=1,kind="customer",name="Limited",currency="USD"))
        limited=conn.execute("SELECT id FROM parties WHERE name='Limited'").fetchone()[0]
        call("/settings",dict(_token=token,action="credit limit",party=limited,amount="100"))
        call("/settings",dict(edit,action="Delete unused account",record=limited))
        assert not conn.execute("SELECT id FROM parties WHERE id=?",(limited,)).fetchone()
        stale=str(uuid.uuid4())
        conn.execute("INSERT INTO requests(branch_id,requested_by,request_key,payload) VALUES (1,2,?,?)",(stale,json.dumps(dict(kind="fee",amount="1"))))
        conn.commit()
        stale_id=conn.execute("SELECT id FROM requests WHERE request_key=?",(stale,)).fetchone()[0]
        assert "Discard" in call("/")
        call(endpoint,dict(_token=token,mode="discard",draft=stale_id))
        assert conn.execute("SELECT state FROM requests WHERE id=?",(stale_id,)).fetchone()==("discarded",)
        # A general account in a second currency is named once in the statement picker, with its currency after it.
        entry("sale",supplier=ticket_supplier,customer="1",amount="100000",currency="GBP",passenger="Picker test")
        picker=call("/statement")
        assert ">Sales revenue · GBP</option>" in picker and "· GBP · GBP" not in picker
        print("PASS amendments, failed correction rollback, repeat submission, legacy amount, void, directory deletion and audit")
        print("PASS administrator access, setup, posting preview, confirmation, report and CSV")
        print("PASS staff login, logout, branch isolation, viewer restrictions, cashier posting, CSRF, retry and revocation")
        post = call("/sale")
        sale = {"_token":token,"request_key":field(post,"request_key"),"day":"2026-01-01","kind":"sale",
                "supplier":ticket_supplier,"reference":"Comma sale","passenger":"Test passenger","customer":1,"amount":"1,234.50","currency":"USD","mode":"preview"}
        assert "Confirm posting" in call("/new",sale)
        assert "Use at most 2 decimal places." in call("/new",{**sale,"amount":"١٫٢٣٤"})
        assert "Confirm posting" in call("/new",{**sale,"amount":"١٬٢٣٤٫٥"})
        expired = client.open(request.Request(origin+"/new",data=parse.urlencode({**sale,"_token":"bad"}).encode(),
                                              headers={"Referer":origin+"/sale"}))
        assert expired.status == 200 and "This form expired." in expired.read().decode() and expired.url.endswith("/sale")
        # Duplicate tickets, approvals, the and activity log.
        def sale_form(page, **values):
            return {"_token":field(page,"_token"),"request_key":field(page,"request_key"),"day":"2026-01-02","kind":"sale","reference":"Dup","supplier":ticket_supplier,
                    "passenger":"Test passenger","customer":1,"amount":"20","currency":"USD","mode":"save",**values}
        assert "Saved to the ledger." in call("/new",sale_form(call("/sale"),ticket="071-555"))
        twin = sale_form(call("/sale"),ticket="071-555")
        again = call("/new",twin)
        assert re.search(r"Ticket 071-555 is already on sale D-\d+\.",again) and 'name="duplicate_ok"' in again
        assert "Saved to the ledger." in call("/new",{**twin,"duplicate_ok":"1"})
        # A booking with three passengers saves three sales, and one invoice PDF lists them all.
        group=call("/new",sale_form(call("/sale"),reference="PNR-3",ticket="071-601",passenger2="Second",ticket2="071-602",passenger3="Third",amount3="15"))
        assert "Saved to the ledger." in group and "Customer invoice" in group
        document_actions=group.split('<section class="card studio-doc-actions">',1)[1].split('</section>',1)[0]
        assert 'download=invoice' in document_actions and 'window.print()' not in document_actions

        assert 'studio-document-workspace' in group and 'studio-doc-side' in group
        assert 'Whole customer account' in group and 'Outstanding on this sale' in group
        assert 'data-copy-reference=' in group and 'Download CSV' in group

        assert conn.execute("SELECT count(*) FROM documents WHERE reference='PNR-3'").fetchone()==(3,)
        first=conn.execute("SELECT min(id) FROM documents WHERE reference='PNR-3'").fetchone()[0]
        with client.open(origin+f"/d/{first}?download=invoice") as pdf:
            assert pdf.headers["Content-Type"]=="application/pdf" and pdf.read(5)==b"%PDF-"
        with client.open(origin+f"/d/{first}?download=document") as pdf:
            assert pdf.headers["Content-Type"]=="application/pdf" and pdf.read(5)==b"%PDF-"

        assert "Saved to the ledger." in call("/new",sale_form(call("/sale"),ticket="071-556"))
        sale_id=conn.execute("SELECT max(id) FROM documents WHERE kind='sale'").fetchone()[0]
        sale_path=f"/d/{sale_id}"
        pay_path=f"/receipt?sale={sale_id}"
        saved=call(sale_path)
        assert pay_path in saved and "Client statement" in saved and "Record another sale" in saved
        payment=call(pay_path)
        assert field(payment,"amount")=="20.00" and field(payment,"reference")=="Dup"
        payload=dict(_token=field(payment,"_token"),request_key=field(payment,"request_key"),
                     day="2026-01-02",reference="Dup",cash="1",amount="21")
        failed=call(pay_path,payload)
        assert "Allocation exceeds" in failed and field(failed,"amount")=="21"
        payload["amount"]="8"
        assert "Customer balance" in call(pay_path,payload)
        call(pay_path,payload)
        assert conn.execute("SELECT count(*),sum(native_minor) FROM entries e JOIN documents d ON d.id=e.document_id WHERE d.related_id=? AND e.account='cash:1'",(sale_id,)).fetchone()==(1,800)
        rest=call(pay_path)
        assert field(rest,"amount")=="12.00"
        payload.update(request_key=field(rest,"request_key"),amount="12")
        assert "Customer balance" in call(pay_path,payload)
        assert pay_path not in call(sale_path)
        assert conn.execute("SELECT outstanding_minor FROM open_items WHERE id=? AND account='customer:1'",(sale_id,)).fetchone()==(0,)
        print("PASS linked partial receipt, retry, overpayment, final settlement")
        call("/settings",dict(_token=token,action="approval limit",company=1,amount="100"))
        assert conn.execute("SELECT limit_minor FROM approval_limits WHERE company_id=1").fetchone()==(10000,)
        conn.execute("INSERT INTO users(id,name,email,password) VALUES (50,'Seller','seller@example.test',?)",(hashed,))
        conn.execute("INSERT INTO branch_staff VALUES (50,1,1,'cashier')")
        conn.commit()
        assert "Overdue customers" not in call("/")
        log = call("/settings/activity")
        assert "Saved entry" in log and "Open document D-" in log, log[-3000:]
        assert "No activity matches" in call("/settings/activity?search=nothing-like-this")
        admin, client = client, request.build_opener(request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        page = call("/login")
        call("/login", {"email":"seller@example.test","password":password,"_token":field(page,"_token")})
        call("/settings/activity",status=403)
        assert "Saved to the ledger." in call("/new",sale_form(call("/sale"),amount="50"))
        big = sale_form(call("/sale"),amount="500",reference="Big sale")
        assert "Sent to an administrator for approval." in call("/new",big)
        assert conn.execute("SELECT count(*) FROM documents WHERE reference='Big sale'").fetchone()==(0,)
        victim = conn.execute("SELECT max(id) FROM documents WHERE kind='sale' AND user_id=50").fetchone()[0]
        page = call(f"/d/{victim}")
        assert "An administrator approves deletions" in page
        assert "Sent to an administrator for approval." in call("/new",dict(_token=field(page,"_token"),amend=victim,mode="void",reason="Wrong customer"))
        assert "already waiting" in call("/new",dict(_token=field(page,"_token"),amend=victim,mode="void",reason="Again"))
        assert conn.execute("SELECT count(*) FROM documents WHERE reversal_of=?",(victim,)).fetchone()==(0,)
        board = call("/")
        assert "Waiting for approval" in board and "Withdraw" in board and 'value="approve"' not in board
        pending = [r[0] for r in conn.execute("SELECT id FROM requests WHERE state='pending' AND requested_by=50 ORDER BY id")]
        assert len(pending)==2
        call("/new",dict(_token=field(board,"_token"),mode="approve",draft=pending[0]),403)
        seller, client = client, admin
        board = call("/")
        assert "Waiting for your approval" in board and "Big sale" in board and "Wrong customer" in board
        for request_id in pending:
            assert "Approved and saved." in call("/new",dict(_token=token,mode="approve",draft=request_id))
        assert conn.execute("SELECT user_id FROM documents WHERE reference='Big sale'").fetchone()==(50,)
        assert conn.execute("SELECT count(*) FROM documents WHERE reversal_of=?",(victim,)).fetchone()==(1,)
        assert conn.execute("SELECT state,decision_by FROM requests WHERE requested_by=50").fetchall()==[("posted",2),("posted",2)]
        assert "Asked for approval" in call("/settings/activity?user=50") and "Approved" in call("/settings/activity?user=2")
        print("PASS duplicate tickets, approvals, and activity log")
        # A payment that leaves a bank or safe below zero waits for approval from staff; an administrator saves it with a warning.
        def fee(**values):
            page = call("/sale")
            return {"_token":field(page,"_token"),"request_key":field(page,"request_key"),"kind":"fee","cash":1,"currency":"USD","mode":"save",**values}
        saved = call("/new",fee(day="2025-01-01",amount="5",reference="Owner overdraft"))
        assert "Saved to the ledger." in saved and "below zero" in saved
        assert "Saved to the ledger." in call("/new",fee(kind="deposit",day="2025-01-02",amount="2000",reference="Owner top-up"))
        client = seller
        assert "Sent to an administrator for approval." in call("/new",fee(day="2025-01-01",amount="5",reference="Staff overdraft"))
        assert conn.execute("SELECT count(*) FROM documents WHERE reference='Staff overdraft'").fetchone()==(0,)
        assert "Saved to the ledger." in call("/new",fee(day="2026-12-31",amount="1",reference="Staff covered"))
        client = admin
        assert "Overdraws bank or safe" in call("/")
        print("PASS overdrafts need approval from staff and warn administrators")
        original_docs=conn.execute("SELECT COUNT(*) FROM documents").fetchone()[0]
        def quick(url,**values):
            page=call(url)
            assert 'name="action" value="quick-add"' in page
            return call("/settings",dict(_token=field(page,"_token"),action="quick-add",**values))
        new_client = quick("/statement?list=customer",branch=1,quick_page="statement",quick_scope="customer",kind="customer",
                           name="Quick sample client",currency="USD",**{"from":"2026-01-01","to":"2026-01-31"})
        assert "Saved." in new_client and "Quick sample client" in new_client and 'name="list" value="customer"' in new_client
        assert 'value="2026-01-01"' in new_client and "Opening balance" in new_client
        new_bank = quick("/banks?branch=2&action=deposit",branch=2,quick_page="banks",quick_view="deposit",kind="bank",
                         name="Quick sample bank",currency="USD")
        assert "Saved." in new_bank and "Quick sample bank" in new_bank and "<details open>" in new_bank
        assert conn.execute("SELECT branch_id,kind,currency FROM cash_accounts WHERE name='Quick sample bank'").fetchone()==(2,"bank","USD")
        assert "Quick sample bank" not in call("/banks")
        assert "Saved." in quick("/cash-safe",branch=1,quick_page="cash-safe",kind="safe",name="Quick sample safe",currency="USD")
        assert "Saved." in quick("/services",branch=1,quick_page="services",kind="service",name="Quick sample service")
        assert "Saved." in quick("/staff-salaries",branch=1,quick_page="staff-salaries",kind="employee",name="Quick sample employee",currency="USD")
        assert 'name="action" value="quick-add"' not in call("/statement?list=expenses")
        assert conn.execute("SELECT COUNT(*) FROM documents").fetchone()[0]==original_docs
        assert conn.execute("SELECT count(*) FROM audit_events WHERE detail LIKE '%Quick sample%'").fetchone()[0]>=5
        client=seller
        page=call("/statement?list=customer")
        assert 'name="action" value="quick-add"' not in page
        call("/settings",dict(_token=field(page,"_token"),action="quick-add",branch=1,quick_page="statement",quick_scope="customer",kind="customer",name="Not saved",currency="USD"),403)
        client=admin
        print("PASS contextual Quick Add, statement/date return, branch, audit and role restrictions")

        # A customer's native statement and saved sale must stay SDG even when
        # the report view is USD; the supplier remains USD. PDF is generated
        # from actual account entries, not the quote metadata.
        quick("/statement?list=customer",branch=1,quick_page="statement",quick_scope="customer",kind="customer",
              name="Test native SDG",currency="SDG")
        customer_id=conn.execute("SELECT id FROM parties WHERE name='Test native SDG'").fetchone()[0]
        supplier_id=conn.execute("SELECT id FROM parties WHERE name='Supplier One'").fetchone()[0]
        cross=call("/new",sale_form(call("/sale"),customer=customer_id,supplier=supplier_id,
                    amount="100",currency="USD",cost="100",cost_currency="USD",override="13100",reference="TEST-NATIVE-SDG"))
        assert "Saved to the ledger." in cross
        native_id=conn.execute("SELECT id FROM documents WHERE reference='TEST-NATIVE-SDG'").fetchone()[0]
        native=call(f"/d/{native_id}?in=USD")
        assert "Customer statement charge" in native and "1,310,000.00 SDG" in native and "100.00 USD" in native
        native_statement=call(f"/statement?account=customer:{customer_id}&from=2026-01-01&to=2026-01-31&in=USD")
        assert "1,310,000.00" in native_statement and 'class="view-currency"' not in native_statement
        assert "100.00 USD" not in native_statement.split('<article class="statement-paper">',1)[1].split('</article>',1)[0]
        with client.open(origin+f"/d/{native_id}?download=invoice&in=USD") as pdf:
            assert pdf.headers["Content-Type"]=="application/pdf" and pdf.read(5)==b"%PDF-"
        print("PASS native customer statement and saved sale use SDG irrespective of global currency")
        # Review a real same-ticket amendment using the HTTP form, then confirm.
        old_sale=call("/new",sale_form(call("/sale"),customer=customer_id,supplier=supplier_id,
                      amount="100",currency="SDG",cost="100",cost_currency="USD",override="13100",
                      reference="TEST-AMEND-SDG",ticket="QA-AMEND-TICKET"))
        assert "Saved to the ledger." in old_sale
        original=conn.execute("SELECT id FROM documents WHERE reference='TEST-AMEND-SDG' AND kind='sale'").fetchone()[0]
        edit_page=call(f"/edit/{original}")
        edit_payload=sale_form(edit_page,customer=customer_id,supplier=supplier_id,
                               amount="100",currency="USD",cost="100",cost_currency="USD",override="13100",
                               reference="TEST-AMEND-SDG",ticket="QA-AMEND-TICKET",amend=original,
                               reason="Correct quoted currency",mode="preview")
        before=conn.execute("SELECT COUNT(*) FROM documents").fetchone()[0]
        review=call(f"/edit/{original}",edit_payload)
        assert "Confirm posting" in review and "1,310,000.00 SDG" in review and "already on sale" not in review
        assert conn.execute("SELECT COUNT(*) FROM documents").fetchone()[0]==before
        assert conn.execute("SELECT COUNT(*) FROM documents WHERE reversal_of=?",(original,)).fetchone()==(0,)
        corrected=call(f"/edit/{original}",{**edit_payload,"mode":"confirm"})
        assert "Correction recorded." in corrected and "1,310,000.00 SDG" in corrected
        assert conn.execute("SELECT COUNT(*) FROM documents WHERE reversal_of=?",(original,)).fetchone()==(1,)
        assert conn.execute("SELECT COUNT(*) FROM documents d WHERE d.kind='sale' AND json_extract(d.details,'$.ticket')='QA-AMEND-TICKET' AND NOT EXISTS(SELECT 1 FROM documents x WHERE x.reversal_of=d.id)").fetchone()==(1,)
        print("PASS same-ticket amendment previews without posting, then reverses and replaces exactly once")
        receipt_id=conn.execute("SELECT id FROM documents d WHERE d.kind='receipt' AND d.reversal_of IS NULL AND NOT EXISTS(SELECT 1 FROM documents x WHERE x.reversal_of=d.id) ORDER BY id DESC LIMIT 1").fetchone()[0]
        receipt_page=call(f"/d/{receipt_id}")
        receipt_actions=receipt_page.split('<section class="card studio-doc-actions">',1)[1].split('</section>',1)[0]
        assert 'download=document' in receipt_actions and 'window.print()' not in receipt_actions
        with client.open(origin+f"/d/{receipt_id}?download=document") as pdf:
            assert pdf.headers["Content-Type"]=="application/pdf" and pdf.read(5)==b"%PDF-"
        assert 'Use the dedicated document PDF' in receipt_page
        assert 'window.print()' not in call(f"/statement?account=customer:{customer_id}").split('<section class="no-print stmt-bar"',1)[1].split('<article class="statement-paper">',1)[0]
        print("PASS dedicated PDF buttons for invoices, receipts and statements")
        # Whole-document pagination: matching entries, not just the most recent 500 lines.
        perf_ids=[]
        for i in range(105):
            doc=conn.execute("""INSERT INTO documents(branch_id,user_id,kind,day,due,reference,details,request_key,fingerprint)
                VALUES(1,1,'fee','2026-01-01','2026-01-01','PERF-PAGE','{}',?,?)""",
                (f"perf-page-{i}",f"perf-page-{i}")).lastrowid
            perf_ids.append(doc)
            conn.executemany("INSERT INTO entries(document_id,account,currency,native_minor,base_minor,rate) VALUES(?,?,'USD',?,?,'1')",
                [(doc,"expense",100,100),(doc,"cash:1",-100,-100)])
        conn.commit()
        first_page=call("/ledger?search=PERF-PAGE")
        second_page=call("/ledger?search=PERF-PAGE&page=2")
        def journal_docs(html):
            table=html.split('<table class="journal">',1)[1].split('</table>',1)[0]
            return {int(n) for n in re.findall(r'<bdi>D-(\d+)</bdi>',table)}
        a,b=journal_docs(first_page),journal_docs(second_page)
        c=journal_docs(call("/ledger?search=PERF-PAGE&page=3"))
        assert (len(a),len(b),len(c))==(50,50,5) and a|b|c==set(perf_ids)
        assert journal_docs(call("/ledger?search=PERF-PAGE&per_page=100"))==a|b
        assert "Next page" in first_page and "Previous page" in second_page
        assert "الصفحة التالية" in call("/ledger?search=PERF-PAGE&lang=ar")
        assert len(call("/export?search=PERF-PAGE&page=2").splitlines())==211
        assert "Next page" in call("/ledger?search=PERF-PAGE&lang=en")
        print("PASS whole-document pagination, Arabic navigation and complete CSV export")




        # A bank and cash safe with legacy USD booked values must still convert
        # their native balances using the current saved rates in every dashboard view.
        client=admin
        conn.executescript("""
            INSERT INTO companies VALUES (99,'FX test','USD');
            INSERT INTO branches VALUES (99,99,'FX test');
            INSERT INTO cash_accounts VALUES (9901,99,99,'FX USD bank','bank','USD'),
                (9902,99,99,'FX SDG bank','bank','SDG'),(9903,99,99,'FX AED safe','safe','AED');
            INSERT INTO rates VALUES (99,'SDG','2026-01-01','1'),(99,'SDG','2026-02-01','13000'),
                (99,'AED','2026-01-01','3.67'),(99,'SAR','2026-01-01','3.75');
        """)
        for account,currency,native,base,day in [(9901,"USD",25000,25000,"2026-01-01"),
                (9902,"SDG",130000000,130000000,"2026-01-01"),
                (9903,"AED",367000,100000,"2026-01-01"),
                (9901,"USD",900000,900000,"2099-01-01")]:
            key=str(uuid.uuid4())
            doc=conn.execute("""INSERT INTO documents(branch_id,user_id,kind,day,due,reference,details,request_key,fingerprint)
                VALUES(99,1,'opening',?,?,'FX-VIEW','{}',?,?)""",(day,day,key,key)).lastrowid
            conn.executemany("INSERT INTO entries(document_id,account,currency,native_minor,base_minor,rate) VALUES(?,?,?,?,?,?)",
                [(doc,f"cash:{account}",currency,native,base,"1"),(doc,"equity","USD",-base,-base,"1")])
        conn.commit()
        before=conn.execute("SELECT * FROM entries ORDER BY id").fetchall()
        for currency,expected in [("USD","1,350.00"),("SDG","17,550,000.00"),("AED","4,954.50"),("SAR","5,062.50")]:
            dashboard=call(f"/dashboard?branch=99&in={currency}&lang=en")
            assert dashboard.count('class="track"') >= 12 and "Net cash movement" in dashboard
            cards=dashboard.split('class="finance-cards"',1)[1].split("</a>",1)[0]
            assert f"<bdi>{expected} <small>{currency}</small>" in cards,cards
            assert "<small>SDG</small> <span>1,300,000.00</span>" in dashboard and "<small>AED</small> <span>3,670.00</span>" in dashboard
            assert "1 USD = 13000 SDG" in dashboard and "USD: 1,301,250.00" in dashboard
        assert conn.execute("SELECT * FROM entries ORDER BY id").fetchall()==before
        # A paid-ahead supplier and an overdrawn creditor must not affect available funds.
        for kind,name,ccy,n in [('creditor','Available AED','AED',36700),('creditor','Available USD','USD',2500),
                                ('creditor','Owed USD','USD',-7500),('supplier','Not a creditor','USD',50000)]:
            pid=conn.execute("INSERT INTO parties(branch_id,kind,name,currency) VALUES(99,?,?,?)",(kind,name,ccy)).lastrowid
            key=str(uuid.uuid4())
            doc=conn.execute("""INSERT INTO documents(branch_id,user_id,kind,day,due,reference,details,request_key,fingerprint)
                VALUES(99,1,'opening_party','2026-01-01','2026-01-01','CREDITOR-TEST','{}',?,?)""",(key,key)).lastrowid
            conn.executemany("INSERT INTO entries(document_id,account,currency,native_minor,base_minor,rate) VALUES(?,?,?,?,?,?)",
                [(doc,f"{kind}:{pid}",ccy,n,n,"1"),(doc,"equity","USD",-n,-n,"1")])
        conn.commit()
        for currency,credit,total in [('USD','125.00','1,475.00'),('AED','458.75','5,413.25')]:
            page=call(f"/dashboard?branch=99&in={currency}&lang=en")
            cards=page.split('class="finance-cards"',1)[1].split('</div>',1)[0]
            assert f'{credit} <small>{currency}' in cards and f'{total} <small>{currency}' in cards
            rows=page.split('id="creditor-balances"',1)[1].split('</section>',1)[0]
            assert 'Available AED' in rows and 'Owed USD' in rows and 'Not a creditor' not in rows
            assert f'0.00 {currency}' in rows.split('Owed USD')[1].split('</a>')[0]
        listing=call('/statement?branch=99&list=creditor')
        assert 'Available AED' in listing and 'Owed USD' in listing
        print("PASS creditor funds exclude suppliers and amounts owed in USD and AED")
        # A legacy 1:1 opening balance remains native on the card but its booked trend
        # exceeds the transaction limit in SDG. Switching currencies must stay read-only.
        key=str(uuid.uuid4())
        doc=conn.execute("""INSERT INTO documents(branch_id,user_id,kind,day,due,reference,details,request_key,fingerprint)
            VALUES(99,1,'opening',date('now'),date('now'),'SDG-VIEW','{}',?,?)""",(key,key)).lastrowid
        n=166442227697
        conn.executemany("INSERT INTO entries(document_id,account,currency,native_minor,base_minor,rate) VALUES(?,?,?,?,?,?)",
            [(doc,'cash:9902','SDG',n,n,'1'),(doc,'equity','USD',-n,-n,'1')])
        conn.commit()
        before=conn.execute("SELECT * FROM entries ORDER BY id").fetchall()
        for suffix in ('&in=SDG','','&recent=sales'):
            page=call('/dashboard?branch=99'+suffix)
            assert '1,681,972,276.97 <small>SDG' in page and '1,683,597,276.97 <small>SDG' in page
            assert '21,637,489,600,610.00' in page
        rates_before=conn.execute("SELECT * FROM rates ORDER BY branch_id,currency,effective").fetchall()
        ledger=call('/ledger?branch=99&in=SDG&search=SDG-VIEW')
        assert '1,664,422,276.97 SDG' in ledger and '21,637,489,600,610.00' in ledger
        # Both summary levels follow the selector, even for native SDG entries
        # booked at a different historical rate. Account amounts remain native.
        for unit,amount in [('USD','1,664,422,276.97'),('AED','6,108,429,756.48'),('SDG','21,637,489,600,610.00')]:
            ledger=call('/ledger?branch=99&search=SDG-VIEW&in='+unit)
            assert ledger.count(f'{amount} <small>{unit}</small>')==2
            assert f'0.00 <small>{unit}</small>' in ledger
            assert ledger.count(f'<bdi>{amount} {unit}</bdi>')>=2
            assert '1,664,422,276.97 SDG' in ledger
        filtered=call('/ledger?branch=99&search=SDG-VIEW&account=cash:9902')
        assert filtered.count('21,637,489,600,610.00 <small>SDG</small>')==2
        report=call('/reports?branch=99&in=SDG')
        assert '1,681,972,276.97' in report and '21,654,417,446,610.00' in report
        for path in ('/export','/workbook'):
            export=call(path+'?branch=99&in=SDG&search=SDG-VIEW')
            assert '1664422276.97' in export and '21637489600610.00' not in export
        assert conn.execute("SELECT * FROM rates ORDER BY branch_id,currency,effective").fetchall()==rates_before
        conn.execute("INSERT INTO rates VALUES(99,'SDG',date('now'),'999999')")
        conn.commit()
        for url in ('/reports?branch=99&focus=sheet','/ledger?branch=99&search=SDG-VIEW'):
            fallback=call(url+'&in=SDG')
            assert 'Unable to display these totals' in fallback and 'USD' in fallback
            assert ('SDG-VIEW' if 'ledger' in url else 'Total assets') in fallback
        print("PASS SDG report and ledger display, safe fallback, unchanged rates and booked exports")
        fallback=call('/dashboard?branch=99&in=SDG')
        assert 'Showing the reporting currency instead' in fallback and '2,915.72 <small>USD' in fallback
        assert '2,915.72 <small>USD' in call('/dashboard?branch=99')
        assert conn.execute("SELECT * FROM entries ORDER BY id").fetchall()==before
        print("PASS large SDG dashboard totals, session recovery and unchanged ledger")
        call("/dashboard?branch=1&in=USD")
        print("PASS dashboard currency switching preserves native and booked amounts, using saved rates and excluding future entries")
        for day,ref in [('2026-02-10','LEGACY-SDG-A'),('2026-01-10','LEGACY-SDG-B')]:
            key=str(uuid.uuid4())
            doc=conn.execute("""INSERT INTO documents(branch_id,user_id,kind,day,due,reference,details,request_key,fingerprint)
                VALUES(99,1,'opening',?,?,?,'{}',?,?)""",(day,day,ref,key,key)).lastrowid
            conn.executemany("INSERT INTO entries(document_id,account,currency,native_minor,base_minor,rate) VALUES(?,?,?,?,?,?)",
                [(doc,'cash:9902','SDG',1300000000,1300000000,'1'),(doc,'equity','SDG',-1300000000,-1300000000,'1')])
        conn.commit()
        unchanged=conn.execute("SELECT * FROM entries ORDER BY id").fetchall()
        params='?branch=99&in=USD&search=LEGACY-SDG'
        page=call('/ledger'+params)
        assert page.count('1,000.00 <small>USD</small>')==2 and 'Partial totals' in page and '13,000,000.00 SDG' in page
        assert '1 / 2</bdi> documents included' in page and 'need historical SDG rates' in page
        assert page.index('class="ledger-movement no-print"') < page.index('1,000.00 <small>USD')
        review=call('/ledger'+params+'&review_rates=1')
        assert 'LEGACY-SDG-B' in review and 'LEGACY-SDG-A' not in review
        assert 'Largest documents' in call('/ledger'+params+'&explain=1')
        for path in ('/export','/workbook'):
            missing=call(path+params+'&review_rates=1')
            assert 'LEGACY-SDG-B' in missing and 'LEGACY-SDG-A' not in missing
        pending=call('/ledger'+params+'-B')
        assert 'No documents have a usable rate' in pending and '0.00 <small>USD' not in pending
        assert '0 / 1</bdi>' in pending and '13,000,000.00 SDG' in pending
        assert '26,000,000.00 <small>USD</small>' in call('/ledger'+params+'&basis=booked')
        for path in ('/export','/workbook'):
            assert '1000.00' in call(path+params) and '13000000.00' in call(path+params+'&basis=booked')
        assert unchanged==conn.execute("SELECT * FROM entries ORDER BY id").fetchall()
        call("/dashboard?branch=1&in=USD")
        print("PASS dated SDG estimates, missing rates, original postings and exports")
        # Used legacy account can be corrected from the directory without recalculating its values.
        token=field(call("/settings?directory=1"),"_token")
        party=conn.execute("INSERT INTO parties(branch_id,kind,name,currency,detail) VALUES(99,'customer','Type test','SDG','Legacy')").lastrowid
        key=str(uuid.uuid4())
        original=conn.execute("""INSERT INTO documents(branch_id,user_id,kind,day,due,reference,details,request_key,fingerprint)
            VALUES(99,1,'opening_party','2026-01-03','2026-01-03','Legacy ref','{}',?,?)""",(key,key)).lastrowid
        conn.executemany("INSERT INTO entries(document_id,account,currency,native_minor,base_minor,rate) VALUES(?,?,?,?,?,?)",
            [(original,f"customer:{party}","SDG",-1300000,-100,"13000"),(original,"equity","USD",100,100,"1")])
        batch=conn.execute("INSERT INTO imports(branch_id,user_id,name,documents) VALUES(99,1,'test import',?)",(json.dumps([original]),)).lastrowid
        conn.commit()
        original_rows=conn.execute("SELECT * FROM entries WHERE document_id=?",(original,)).fetchall()
        form=dict(_token=token,action="Edit account",directory="party",record=party,account_kind="supplier",
            confirm_type="1",name="Type test",detail="Supplier",reason="Wrong type")
        changed=call("/settings?directory=1&kind=customer",form)
        assert "Saved." in changed and "Type test" in changed
        assert conn.execute("SELECT kind,currency FROM parties WHERE id=?",(party,)).fetchone()==("supplier","SDG")
        assert conn.execute("SELECT * FROM entries WHERE document_id=?",(original,)).fetchall()==original_rows
        replacement=json.loads(conn.execute("SELECT documents FROM imports WHERE id=?",(batch,)).fetchone()[0])[0]
        assert conn.execute("SELECT currency,native_minor,base_minor,rate FROM entries WHERE document_id=? AND account=?",(replacement,f"supplier:{party}")).fetchone()==("SDG",-1300000,-100,"13000")
        assert conn.execute("SELECT SUM(native_minor) FROM ledger WHERE branch_id=99 AND account=?",(f"customer:{party}",)).fetchone()==(0,)
        count=conn.execute("SELECT COUNT(*) FROM documents").fetchone()[0]
        call("/settings?directory=1",form)
        assert conn.execute("SELECT COUNT(*) FROM documents").fetchone()[0]==count
        print("PASS admin account type correction of imported history through directory, immutable original entries and retry safety")


        # Removing an imported account is admin-only, reverses its exact entries and hides it.
        assert 'name="account_currency"' in call(f"/settings?directory=1&edit=party:{party}")
        form=dict(_token=token,action="Archive mistaken account",directory="party",record=party,confirm_archive="1",reason="Mistaken import")
        assert "Saved." in call("/settings?directory=1",form)
        assert conn.execute("SELECT SUM(native_minor),SUM(base_minor) FROM ledger WHERE branch_id=99 AND account=?",(f"supplier:{party}",)).fetchone()==(0,0)
        assert conn.execute("SELECT party_id FROM archived_parties WHERE party_id=?",(party,)).fetchone()==(party,)
        assert "Type test" not in call("/settings?directory=1")
        assert "Type test" in call("/settings?directory=1&archived=1")
        # Currency can be corrected only before activity.
        unused=conn.execute("INSERT INTO parties(branch_id,kind,name,currency) VALUES(99,'customer','Unused currency','USD')").lastrowid
        conn.commit()
        assert "Saved." in call("/settings?directory=1",dict(_token=token,action="Edit account",directory="party",record=unused,account_currency="AED",name="Unused currency",reason="Correct currency"))
        assert conn.execute("SELECT currency FROM parties WHERE id=?",(unused,)).fetchone()==("AED",)
        # Set custom access through the admin form; cross-check direct routes and forged POST.
        access=call("/settings?setup=access")
        assert 'name="perm_sales"' in access and 'name="permission_mode"' in access
        call("/settings?setup=access",dict(_token=field(access,"_token"),action="access",user=50,branch=1,role="cashier",permission_mode="custom",perm_sales="1"))
        assert json.loads(conn.execute("SELECT permissions FROM staff_permissions WHERE user_id=50 AND branch_id=1").fetchone()[0])==["sales"]
        client=seller
        sales_menu=call("/new")
        assert set(re.findall(r'data-task="([^"]+)"',sales_menu))=={'sale','reissue','refund'}
        allowed=call("/sale")
        call("/")
        for path in ["/dashboard","/ledger","/statement","/reports","/banks","/cash-safe","/staff-salaries","/daily-review","/receipt","/settings?directory=1","/branches/1"]:
            call(path,status=403)
        call("/new",dict(_token=field(allowed,"_token"),kind="fee",mode="save"),403)
        call("/settings?directory=1",form,403)
        client=admin
        call("/settings?setup=access",dict(_token=token,action="access",user=50,branch=1,role="cashier",permission_mode="default"))
        client=seller
        call("/dashboard")
        client=admin
        print("PASS admin-only archive, unused currency correction, custom staff access and server-side denial")
        conn.execute("INSERT OR IGNORE INTO currencies VALUES ('EGP',2)")
        conn.execute("INSERT INTO rates VALUES(1,'EGP','2026-12-30','50')")
        buyer=conn.execute("INSERT INTO parties(branch_id,kind,name,currency) VALUES(1,'customer','Ticket buyer','EGP')").lastrowid
        duplicate=conn.execute("INSERT INTO parties(branch_id,kind,name,currency) VALUES(1,'creditor','Another creditor','EGP')").lastrowid
        other=conn.execute("INSERT INTO parties(branch_id,kind,name,currency) VALUES(1,'creditor','Ticket creditor','SDG')").lastrowid
        lender=conn.execute("INSERT INTO parties(branch_id,kind,name,currency) VALUES(1,'creditor','Ticket creditor - EGP','EGP')").lastrowid
        wallet=conn.execute("INSERT INTO cash_accounts(company_id,branch_id,name,kind,currency) VALUES(1,1,'Egypt safe','safe','EGP')").lastrowid
        conn.commit()
        directory='/settings?directory=1&kind=creditor'
        same=dict(_token=token,action='Edit account',directory='party',record=lender,account_kind='creditor',
                  name='Ticket creditor',reason='Use the same name across currencies')
        assert 'Saved.' in call(directory,same)
        assert 'An account with this name, type and currency already exists.' in call(directory,dict(same,record=duplicate))
        assert conn.execute("SELECT id,currency FROM parties WHERE kind='creditor' AND name='Ticket creditor' ORDER BY id").fetchall()==[(other,'SDG'),(lender,'EGP')]
        account=f'creditor:{lender}'
        sale_form=call('/sale?lang=en')
        assert f'value="{account}" data-currency="EGP"' in sale_form
        assert 'Ticket creditor' in call('/supplier-payment')
        def submit_ticket(kind, **values):
            page=call('/'+kind.replace('_','-'))
            return call('/new',dict(dict(kind=kind,mode='confirm',_token=field(page,'_token'),request_key=field(page,'request_key'),
                currency='EGP',day='2026-12-30'),**values))
        submit_ticket('deposit',cash=wallet,amount='6000')
        ticket=dict(customer=buyer,supplier=account,amount='5500',cost='5000',cost_currency='EGP',passenger='EGP test',reference='EGP ticket')
        assert 'Creditor account movement' in submit_ticket('sale',mode='preview',**ticket)
        submit_ticket('sale',**ticket)
        doc=conn.execute("SELECT id FROM documents WHERE reference='EGP ticket'").fetchone()[0]
        assert conn.execute('SELECT native_minor FROM entries WHERE document_id=? AND account=?',(doc,account)).fetchone()==(-500000,)
        assert conn.execute('SELECT SUM(base_minor) FROM entries WHERE document_id=?',(doc,)).fetchone()==(0,)
        assert '5,000.00' in call(f'/statement?account={account}&from=2026-12-30&to=2026-12-30')
        assert f'value="{account}" data-currency="EGP" selected' in call(f'/edit/{doc}')
        assert 'EGP ticket' in call('/repayment')
        pay=call(f'/supplier-payment?creditor={lender}&cash={wallet}')
        assert 'Pay a supplier or creditor' in pay and f'value="{account}" data-currency="EGP" selected' in pay
        assert f'data-account="{account}"' in pay and 'EGP ticket' in pay
        assert 'EGP ticket' not in call(f'/statement?account=creditor:{other}&from=2026-12-30&to=2026-12-30')
        assert 'Repay a creditor' in call(f'/statement?account={account}&from=2026-12-30&to=2026-12-30')
        values=dict(cash=wallet,supplier=account,amount='4000',related=doc,reference='EGP combined payment')
        preview=submit_ticket('supplier_payment',mode='preview',**values)
        assert 'Ticket creditor (creditor)' in preview and '4,000.00' in preview and 'Egypt safe' in preview
        submit_ticket('supplier_payment',**values)
        paid=conn.execute("SELECT id FROM documents WHERE kind='repayment' AND reference='EGP combined payment'").fetchone()[0]
        assert dict(conn.execute('SELECT account,native_minor FROM entries WHERE document_id=?',(paid,)))=={account:400000,f'cash:{wallet}':-400000}
        assert conn.execute("SELECT outstanding_minor FROM open_items WHERE id=? AND account=?",(doc,account)).fetchone()==(-100000,)
        submit_ticket('repayment',cash=wallet,creditor=lender,amount='1000',related=doc)
        assert conn.execute("SELECT outstanding_minor FROM open_items WHERE id=? AND account=?",(doc,account)).fetchone()==(0,)
        assert not conn.execute("SELECT 1 FROM entries WHERE account=?",(f'creditor:{other}',)).fetchone()
        print('PASS same creditor name across currencies, duplicate rejection and isolated statements and payments')
        assert '<select name="round_payment">' in pay and '<option value="">No rounding</option>' in pay
        bank=conn.execute("INSERT INTO cash_accounts(company_id,branch_id,name,kind,currency) VALUES(1,1,'Test SDG bank','bank','SDG')").lastrowid
        vendor=conn.execute("INSERT INTO parties(branch_id,kind,name,currency) VALUES(1,'supplier','Test EGP vendor','EGP')").lastrowid
        conn.commit()
        payment=dict(cash=bank,supplier=account,amount='15000000',currency='SDG',pair='239',reference='Rounded payment')
        assert '62,761.51' in submit_ticket('supplier_payment',mode='preview',**payment)
        payment['round_payment']='1'
        review=submit_ticket('supplier_payment',mode='preview',**payment)
        assert '62,761.51 EGP → 62,762.00 EGP (+0.49 EGP)' in review
        submit_ticket('supplier_payment',**payment)
        pid,details=conn.execute("SELECT id,details FROM documents WHERE reference='Rounded payment'").fetchone()
        assert json.loads(details)['pair']=='239' and '+0.49 EGP' in json.loads(details)['round_payment']
        movement=dict(conn.execute('SELECT account,native_minor FROM entries WHERE document_id=?',(pid,)))
        assert movement[account]==6276200 and movement[f'cash:{bank}']==-1500000000
        assert conn.execute('SELECT SUM(base_minor) FROM entries WHERE document_id=?',(pid,)).fetchone()==(0,)
        assert 'value="nearest" selected' in call(f'/edit/{pid}')
        original_payment=pid
        payment.update(pair='241',round_payment='down',reference='Rounded down')
        # The on-screen quote must match posting preview without creating a document.
        before_quote=conn.execute('SELECT COUNT(*) FROM documents').fetchone()
        page=call('/supplier-payment')
        params=dict(payment,kind='supplier_payment',mode='preview',day='2026-12-30',
            _token=field(page,'_token'),request_key=field(page,'request_key'))
        req=request.Request(origin+'/supplier-payment',parse.urlencode(params).encode(),{'X-Payment-Preview':'1'})
        with client.open(req) as response:
            quote=json.load(response)
        assert quote['received']=='62,240.00 EGP' and '-0.66 EGP' in quote['adjustment']
        assert conn.execute('SELECT COUNT(*) FROM documents').fetchone()==before_quote
        assert 'Balance after' in page and 'Customer total' in call('/sale')
        assert 'data-settings-search' in call('/settings')
        assert 'Gross salaries' in call('/staff-salaries?month=2026-12')
        assert 'Monthly sales revenue' in call('/reports?from=2026-12-01&to=2026-12-31')
        assert 'Total debits' in call(f'/ledger?search=D-{pid}')
        assert 'Customer credits' in call('/statement?list=customer&to=2026-12-30&from=2026-12-01')
        panel=call('/statement?list=creditor&from=2026-12-01&to=2026-12-30')
        assert f'data-key="{account}"' in panel and '62,762.00' in panel and 'data-min' in panel
        employee=conn.execute("INSERT INTO parties(branch_id,kind,name,currency) VALUES(1,'employee','Panel payroll test','USD')").lastrowid
        conn.commit()
        submit_ticket('payroll',employee=employee,currency='USD',amount='1234.50',allowance='10.10',deduction='8.15')
        salaries=call('/staff-salaries?month=2026-12')
        assert '1,244.60' in salaries and '1,236.45' in salaries and f'salary-payment?employee={employee}' in salaries
        assert '1,244.60' not in call('/staff-salaries?month=2026-11')
        assert 'شحن الرصيد' in call('/statement?list=creditor&lang=ar')
        assert 'Gross salaries' in call('/staff-salaries?month=2026-12&lang=en')
        print('PASS work panels and read-only payment quote')
        review=submit_ticket('supplier_payment',mode='preview',**payment)
        assert '62,240.66 EGP → 62,240.00 EGP (-0.66 EGP)' in review
        assert 'name="round_payment" value="down"' in review
        submit_ticket('supplier_payment',**payment)
        pid,details=conn.execute("SELECT id,details FROM documents WHERE reference='Rounded down'").fetchone()
        assert json.loads(details)['pair']=='241' and json.loads(details)['round_direction']=='down'
        movement=dict(conn.execute('SELECT account,native_minor FROM entries WHERE document_id=?',(pid,)))
        assert movement[account]==6224000 and movement[f'cash:{bank}']==-1500000000
        assert conn.execute('SELECT SUM(base_minor) FROM entries WHERE document_id=?',(pid,)).fetchone()==(0,)
        assert 'value="down" selected' in call(f'/edit/{pid}')
        def supplier_review(amount,mode='nearest'):
            return submit_ticket('supplier_payment',mode='preview',cash=wallet,supplier=vendor,amount=amount,round_payment=mode)
        assert '10.49 EGP → 10.00 EGP (-0.49 EGP)' in supplier_review('10.49')
        assert '10.50 EGP → 11.00 EGP (+0.50 EGP)' in supplier_review('10.50')
        assert 'Rounding would reduce' in supplier_review('0.49')
        assert '10.01 EGP → 11.00 EGP (+0.99 EGP)' in supplier_review('10.01','up')
        assert '10.00 EGP → 10.00 EGP (0.00 EGP)' in supplier_review('10','up')
        assert 'Choose a valid rounding method.' in supplier_review('10.25','invalid')
        print("PASS EGP creditor ticket, preview, statement, amendment and repayment")
        exact=dict(payment,pair='239',round_payment='exact',credited_amount='62,760',reference='Provider credit')
        review=submit_ticket('supplier_payment',mode='save',**exact)
        assert '62,761.51 EGP → 62,760.00 EGP (-1.51 EGP)' in review and 'Check against the provider statement' in review
        assert not conn.execute("SELECT id FROM documents WHERE reference='Provider credit'").fetchone()
        assert 'Enter a positive credited amount' in submit_ticket('supplier_payment',mode='preview',**dict(exact,credited_amount='0'))
        actor=conn.execute('SELECT name FROM users JOIN documents ON documents.user_id=users.id WHERE documents.id=?',(original_payment,)).fetchone()[0]
        cmd=[php,'scripts/reconcile-credit.php',str(original_payment),'Rounded payment',actor,'Ticket creditor','EGP','62762','62760','SDG','15000000','239']
        assert b'PREVIEW ONLY' in subprocess.check_output(cmd,env=env)
        assert b'SAVED' in subprocess.check_output(cmd+['--apply'],env=env)
        assert subprocess.run(cmd+['--apply'],env=env,capture_output=True).returncode!=0
        corrected=conn.execute("SELECT MAX(id) FROM documents WHERE reference='Rounded payment'").fetchone()[0]
        edit=call(f'/edit/{corrected}')
        assert 'value="exact" selected' in edit and 'value="62760.00"' in edit
        statement=call('/statement?account='+account+'&from=2026-12-01&to=2026-12-31')
        assert '62,760.00' in statement and '62,762.00' not in statement and '62,761.51' not in statement and 'Rounding adjustment' not in statement
        print('PASS exact provider credit, preview, balanced amendment, retry protection and clean statement')
        print("PASS optional supplier and creditor rounding with unchanged bank amount and pair rate")
        submit_ticket('sale',**{**ticket,'supplier':'creditor:new','new_supplier':'New EGP creditor','reference':'New EGP ticket','commission':'5%'})
        new_id=conn.execute("SELECT id FROM documents WHERE reference='New EGP ticket'").fetchone()[0]
        new_account='creditor:'+str(conn.execute("SELECT id FROM parties WHERE name='New EGP creditor' AND kind='creditor' AND currency='EGP'").fetchone()[0])
        assert conn.execute('SELECT native_minor FROM entries WHERE document_id=? AND account=?',(new_id,new_account)).fetchone()==(-475000,)
        submit_ticket('refund',customer=buyer,related=new_id,passenger='EGP test',void='1',reference='EGP void')
        assert conn.execute('SELECT SUM(native_minor) FROM ledger WHERE account=?',(new_account,)).fetchone()==(0,)
        # SDG quotes use the rate in effect on the chosen date, even after a later rate is saved.
        conn.execute("INSERT OR IGNORE INTO currencies VALUES ('EGP',2)")
        conn.commit()
        rate_url='/settings?setup=rate&lang=en'
        form=dict(_token=field(call(rate_url),'_token'),action='rate',branch=1,day='2026-12-23',currency='SDG',rate='13100')
        before=conn.execute('SELECT * FROM entries ORDER BY id').fetchall()
        assert 'Saved.' in call(rate_url,form)
        assert 'Saved.' in call(rate_url,dict(form,day='2099-01-01',rate='14500'))
        quote=dict(form,currency='EGP',day='2026-12-30',rate='241')
        assert 'Saved.' in call(rate_url,quote)
        result=call(rate_url,dict(quote,rate_basis='SDG',rate='٢٤١'))
        assert '1 USD = 54.356846 EGP' in result and '1 EGP = 241 SDG' in result
        assert 'name="rate_basis"' in result and 'Against SDG' in result
        assert 'Set an SDG rate on or before' in call(rate_url,dict(quote,day='1999-01-01',rate_basis='SDG'))
        assert 'Choose a different currency' in call(rate_url,dict(form,rate_basis='SDG'))
        assert conn.execute("SELECT rate FROM rates WHERE branch_id=1 AND currency='EGP' AND effective='2026-12-30'").fetchall()==[('54.356846',)]
        assert conn.execute('SELECT * FROM entries ORDER BY id').fetchall()==before
        print("PASS direct SDG quote, dated conversion, same-day correction and unchanged ledger")

        client = request.build_opener(request.HTTPCookieProcessor(http.cookiejar.CookieJar()))
        page = call("/login")
        for _ in range(8):
            page = call("/login", {"email":"viewer@example.test","password":"wrong","_token":field(page,"_token")})
        page = call("/login", {"email":"viewer@example.test","password":password,"_token":field(page,"_token")})
        assert "Too many sign-in attempts" in page and "Unable to sign in" not in page
        print("PASS thousands separators, Arabic digits, decimal limits, expired forms, keepalive and sign-in lockout")
    finally:
        server.terminate()
        server.wait()
