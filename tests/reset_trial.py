"""Exercise an explicit, backup-first cutover on synthetic data only."""
import os
import sqlite3
import subprocess
import tempfile
from pathlib import Path

root = Path(__file__).resolve().parents[1]
os.chdir(root)
with tempfile.TemporaryDirectory() as tmp:
    target = Path(tmp) / "trial.sqlite"
    target.touch()
    backups = Path(tmp) / "backups"
    env = dict(os.environ, APP_KEY="a"*32, APP_ENV="test", DB_CONNECTION="sqlite",
               DB_DATABASE=str(target), ACCOUNTING_BACKUPS=str(backups))
    subprocess.run(["php", "artisan", "migrate"], env=env, check=True)
    with sqlite3.connect(target) as db:
        db.execute("PRAGMA foreign_keys=ON")
        db.executescript("""
        INSERT INTO users(id,name,email,password,is_admin) VALUES(1,'Admin','admin@example.invalid','synthetic',1),(2,'Staff','staff@example.invalid','synthetic',0);
        INSERT INTO companies VALUES(1,'Trial','USD');
        INSERT INTO branches VALUES(1,1,'Sudan');
        INSERT INTO branch_staff VALUES(2,1,1,'cashier');
        INSERT INTO cash_accounts VALUES(1,1,1,'Safe','safe','USD'),(2,1,1,'Bank','bank','USD');
        INSERT INTO parties VALUES(1,1,'customer','Customer','USD',''),(2,1,'supplier','Supplier','USD',''),(3,1,'employee','Staff','USD','');
        INSERT INTO parties VALUES(4,1,'customer','Archived trial account','USD','');
        INSERT INTO archived_parties(party_id,actor_id,reason) VALUES(4,1,'Mistaken import');
        INSERT INTO staff_permissions VALUES(2,1,'["sales","dashboard"]');
        INSERT INTO employee_logins VALUES(2,3);
        INSERT INTO employee_terms VALUES(3,'Agent',30000);
        INSERT INTO staff_leave(employee_id,starts,ends,reason) VALUES(3,'2027-01-01','2027-01-02','Leave');
        INSERT INTO rates VALUES(1,'SDG','2026-01-01','3000');
        INSERT INTO credit_limits VALUES(1,100000);
        INSERT INTO supplier_fees VALUES(2,'3');
        INSERT INTO fixed_assets VALUES(1,1,'Office computer');
        INSERT INTO company_profiles(company_id,address,contact,registration) VALUES(1,'Sudan','Office','Synthetic');
        INSERT INTO numbering VALUES(1,'MT',42);
        INSERT INTO approval_limits VALUES(1,50000);
        INSERT INTO documents(id,branch_id,user_id,kind,day,due,reference,details,request_key,fingerprint)
          VALUES(7,1,1,'opening','2026-01-01','2026-01-01','Trial opening','{}','test-open','fp');
        INSERT INTO entries(document_id,account,currency,native_minor,base_minor,rate) VALUES
          (7,'cash:1','USD',15000,15000,'1'),(7,'equity','USD',-15000,-15000,'1');
        INSERT INTO documents(id,branch_id,user_id,kind,day,due,reference,details,related_id,reversal_of,request_key,fingerprint)
          VALUES(8,1,1,'reverse','2026-01-02','2026-01-02','Trial reversal','{}',7,7,'test-rev','fp2');
        INSERT INTO entries(document_id,account,currency,native_minor,base_minor,rate) VALUES
          (8,'cash:1','USD',-15000,-15000,'1'),(8,'equity','USD',15000,15000,'1');
        INSERT INTO treasury_transfers(company_id,branch_id,currency,source_id,destination_id,amount_minor,request_key,actor)
          VALUES(1,1,'USD',1,2,500,'legacy','staff:1');
        INSERT INTO requests(branch_id,requested_by,request_key,payload,state,document_id) VALUES
          (1,1,'draft','{}','pending',NULL),(1,1,'posted','{}','posted',7);
        INSERT INTO schedules(document_id,due,amount_minor) VALUES(7,'2027-01-01',100);
        INSERT INTO imports(branch_id,user_id,name,documents) VALUES(1,1,'Trial CSV','[7]');
        INSERT INTO reconciliations(cash_id,day,statement_minor,ledger_minor,user_id) VALUES(1,'2026-01-01',100,100,1);
        INSERT INTO supplier_checks(party_id,day,statement_minor,ledger_minor,user_id) VALUES(2,'2026-01-01',100,100,1);
        INSERT INTO statement_checks(branch_id,account,currency,as_of,ledger_minor,external_minor,user_id) VALUES(1,'customer:1','USD','2026-01-01',0,0,1);
        INSERT INTO periods VALUES(1,'2026-01-01');
        INSERT INTO account_maturity_reviews(branch_id,account,currency,day,native_balance,base_balance,line_count,noncurrent_minor,reason,user_id) VALUES(1,'customer:1','USD','2026-01-01',100,100,1,0,'Test',1);
        INSERT INTO matches(branch_id,account,debit_doc,credit_doc,amount_minor,user_id,request_key,debit_base,credit_base) VALUES(1,'cash:1',7,8,100,1,'test-match',100,100);
        INSERT INTO match_history(branch_id,account,debit_doc,credit_doc,amount_minor,user_id,request_key,removed_by) VALUES(1,'cash:1',7,8,100,1,'test-history',1);
        INSERT INTO profit_share_closes(branch_id,account,account_name,month,currency,sales_minor,cost_minor,commission_minor,profit_minor,basis,distributable_minor,retained_minor,snapshot,created_by)
          VALUES(1,'customer:1','Trial','2026-01','USD',100,0,0,100,'profit',100,0,'{}',1);
        INSERT INTO profit_share_sources VALUES(1,7);
        INSERT INTO profit_share_allocations VALUES(1,'trial','Trial',10000,100,100,'USD',8);
        INSERT INTO profit_share_dependencies VALUES(1,8);
        INSERT INTO profit_share_cancellations(close_id,reversed_documents,reason,created_by) VALUES(1,'[8]','Trial',1);
        INSERT INTO audit_events(user_id,action,detail) VALUES(1,'post','D-7 opening'),(1,'staff password','Staff'),(1,'party','Customer');
        """)
    clear = "profit_share_dependencies profit_share_sources profit_share_allocations profit_share_cancellations profit_share_closes matches match_history schedules document_numbers requests imports statement_checks supplier_checks reconciliations account_maturity_reviews entries documents treasury_transfers periods".split()
    def snapshot(path=target):
        with sqlite3.connect(path) as db:
            tables = [r[0] for r in db.execute("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'")]
            return {t:db.execute('SELECT * FROM "'+t+'" ORDER BY rowid').fetchall() for t in tables}
    def run(*args, ok=True):
        result=subprocess.run(["php","scripts/reset-trial.php",*args],env=env,capture_output=True,text=True)
        assert (result.returncode==0)==ok, (result.stdout,result.stderr)
        return result
    args=("--apply","--confirm=RESET-TRIAL-ENTRIES","--actor=admin@example.invalid")
    before=snapshot()
    assert all(before[t] for t in clear), [t for t in clear if not before[t]]
    assert "Dry run only" in run().stdout and snapshot()==before and not backups.exists()
    run("--apply",ok=False)
    run("--apply","--confirm=RESET-TRIAL-ENTRIES","--actor=staff@example.invalid",ok=False)
    assert snapshot()==before and not backups.exists()
    # A failure after deletes must restore all rows and guards.
    with sqlite3.connect(target) as db:
        db.execute("CREATE TRIGGER test_reset_abort AFTER DELETE ON documents BEGIN SELECT RAISE(ABORT,'synthetic rollback'); END")
    run(*args,ok=False)
    assert snapshot()==before
    for backup in backups.glob("*.sqlite"):
        assert snapshot(backup)==before
    with sqlite3.connect(target) as db:
        db.execute("DROP TRIGGER test_reset_abort")
    assert "Trial reset verified" in run(*args).stdout
    after=snapshot()
    for table in before:
        if table in clear: assert after[table]==[], table
        elif table!="audit_events": assert after[table]==before[table], table
    assert {r[2] for r in after["audit_events"]}=={"staff password","party","Trial reset"}
    for backup in backups.glob("*.sqlite"):
        assert snapshot(backup)==before
        assert backup.stat().st_mode & 0o777 == 0o600
    with sqlite3.connect(target) as db:
        assert db.execute("SELECT COUNT(*) FROM ledger").fetchone()==(0,)
        assert db.execute("PRAGMA integrity_check").fetchone()==("ok",)
        assert not db.execute("PRAGMA foreign_key_check").fetchall()
        assert db.execute("SELECT next_number FROM numbering").fetchone()==(44,)
    assert "Nothing to reset" in run(*args).stdout and snapshot()==after
    # A real subsequent posting works and immutable-entry protections remain.
    code = """require 'bootstrap/runtime.php'; $b=new App\\Accounting\\Books(App\\Database::open(),1,1);
    $b->transact(['kind'=>'opening','cash'=>'1','amount'=>'20','day'=>'2026-12-23','reference'=>'Live opening',
    'request_key'=>'12345678-1234-4234-a234-1234567890ab']);"""
    subprocess.run(["php","-r",code],env=env,check=True)
    with sqlite3.connect(target) as db:
        assert db.execute("SELECT label FROM document_numbers").fetchone()==("MT-000044",)
        assert db.execute("SELECT SUM(base_minor) FROM ledger").fetchone()==(0,)
        try: db.execute("DELETE FROM entries")
        except sqlite3.IntegrityError: pass
        else: raise AssertionError("Immutable guard missing")
    print("PASS dry run, explicit admin confirmation, full backup and rollback, zero trial ledger, retained master data, preserved audit and live posting")
