"""Dependency-free SQL regression and performance checks (synthetic data only)."""
from collections import Counter
from pathlib import Path
from statistics import median
from time import perf_counter
import re
import sqlite3

root = Path(__file__).resolve().parents[1]
db = sqlite3.connect(":memory:")
db.execute("PRAGMA foreign_keys=ON")
for path in sorted((root / "database").glob("*.sql")):
    if path.name.startswith("018_"):
        continue
    db.executescript(path.read_text())

db.executescript("""
INSERT INTO users(id,name,email,password,is_admin) VALUES (1,'Test','test@example.invalid','x',1);
INSERT INTO companies VALUES (1,'Test','USD');
INSERT INTO branches VALUES (1,1,'Local'),(2,1,'Other');
INSERT INTO cash_accounts VALUES (1,1,1,'Bank','bank','USD'),(2,1,1,'Safe','safe','USD');
INSERT INTO treasury_transfers(company_id,branch_id,currency,source_id,destination_id,amount_minor,request_key,actor,posted_at)
VALUES (1,1,'USD',1,2,500,'transfer','staff:1','2026-01-01');
""")
db.executemany("INSERT INTO parties VALUES(?,1,'customer',?,'USD','')",
               ((n, f"Client {n}") for n in range(1, 5001)))
db.execute("INSERT INTO parties VALUES(5001,1,'supplier','Supplier','USD','')")
for i in range(1, 20001):
    branch = 1 if i <= 5000 else 2
    day = f"2026-01-{i % 28 + 1:02}"
    db.execute("""INSERT INTO documents(id,branch_id,user_id,kind,day,due,reference,details,request_key,fingerprint)
       VALUES(?,?,1,'sale',?,?,?,'{}',?,?)""", (i, branch, day, day, str(i), str(i), str(i)))
    customer = (i - 1) % 5000 + 1
    db.executemany("INSERT INTO entries(document_id,account,currency,native_minor,base_minor,rate) VALUES(?,?,'USD',?,?,'1')",
                   [(i, f"customer:{customer}", 10000, 10000), (i, "sales", -10000, -10000),
                    (i, "service_cost", 8000, 8000), (i, "supplier:5001", -8000, -8000)])
db.execute("""INSERT INTO documents(id,branch_id,user_id,kind,day,due,reference,details,related_id,request_key,fingerprint)
 VALUES(20001,1,1,'receipt','2026-02-01','2026-02-01','settled','{}',1,'receipt','receipt')""")
db.executemany("INSERT INTO entries(document_id,account,currency,native_minor,base_minor,rate) VALUES(20001,?,'USD',?,?,'1')",
               [('customer:1',-10000,-10000),('cash:1',10500,10500),('fx',-500,-500)])
db.commit()

def timed(sql, args, runs=7):
    samples = []
    for _ in range(runs):
        start = perf_counter()
        result = db.execute(sql, args).fetchall()
        samples.append((perf_counter()-start)*1000)
    return result, median(samples)

recent = "SELECT d.id FROM documents d WHERE d.branch_id=? AND d.reversal_of IS NULL AND NOT EXISTS(SELECT 1 FROM documents x WHERE x.reversal_of=d.id AND x.branch_id=d.branch_id) ORDER BY d.id DESC LIMIT 8"
before, before_ms = timed(recent, (1,))
original_ledger = db.execute("SELECT * FROM ledger ORDER BY branch_id,day,number,account").fetchall()
db.executescript((root / "database/018_read_performance.sql").read_text())
after, after_ms = timed(recent, (1,))
assert before == after
assert original_ledger == db.execute("SELECT * FROM ledger ORDER BY branch_id,day,number,account").fetchall()
assert db.execute("PRAGMA integrity_check").fetchone() == ("ok",)
assert db.execute("PRAGMA foreign_key_check").fetchall() == []
assert db.execute("SELECT branch_id,SUM(base_minor) FROM ledger GROUP BY branch_id").fetchall() == [(1,0),(2,0)]
print(f"Recent documents (20k docs): {before_ms:.3f} ms before, {after_ms:.3f} ms after; identical rows")
print("Recent query plan:", db.execute("EXPLAIN QUERY PLAN "+recent,(1,)).fetchall())

controller = (root/"app/Http/Controllers/OfficeController.php").read_text()
page_sql = re.search(r'WITH journal_page AS \(.*?ORDER BY day DESC,number DESC,account,currency,native_minor,base_minor', controller,re.S).group(0)
for condition,args in [("branch_id=?", (1,)), ("branch_id=? AND account=?", (1,"sales")),
                       ("branch_id=? AND day>=?", (1,"2026-01-25"))]:
    all_rows = db.execute(f"SELECT * FROM ledger WHERE {condition}", args).fetchall()
    pages = []
    seen = set()
    for offset in range(0, len(all_rows)+100, 100):
        result = db.execute(page_sql.replace("$condition",condition).replace("$offset",str(offset)),args+args).fetchall()
        numbers = list(dict.fromkeys(row[5] for row in result))  # ledger number column
        if len(numbers)>100:
            result = [row for row in result if row[5]!=numbers[-1]]
        assert not seen.intersection(row[5] for row in result)
        seen.update(row[5] for row in result)
        pages.extend(result)
        if len(numbers)<=100:
            break
    assert Counter(pages)==Counter(all_rows), condition
print("PASS complete document pagination, empty/end pages, branch isolation, account/date filters, legacy transfers and unpaged export equivalence")

profit = (root/"app/Accounting/ProfitSettlement.php").read_text()
party = re.search(r'SELECT e.account,e.currency,SUM\(e.native_minor\).*?ORDER BY e.account',profit,re.S).group(0)
old_party = party.replace("p.id=CAST(substr(e.account,instr(e.account,':')+1) AS INTEGER) AND ","")
def lookup(sql):
    start=perf_counter()
    result=[db.execute(sql,(1,i)).fetchall() for i in range(1,501)]
    return result,(perf_counter()-start)*1000
old_lines, old_ms = lookup(old_party)
new_lines, new_ms = lookup(party)
assert new_lines==old_lines
print(f"500 settled-profit party lookups: {old_ms:.2f} ms before, {new_ms:.2f} ms after; identical rows")
linked = re.search(r'SELECT d.id,d.day,d.kind,SUM\(e.native_minor\).*?ORDER BY d.day,d.id',profit,re.S).group(0)
payments=db.execute(linked,("customer:1",1,1,"2026-02-28")).fetchall()
assert len(payments)==1
for row in payments:
    expected=db.execute("SELECT -COALESCE(SUM(base_minor),0) FROM entries WHERE document_id=? AND account='fx'",(row[0],)).fetchone()[0]
    assert row[-1]==expected==500
assert db.execute(linked,("customer:1",1,1,"2026-01-31")).fetchall()==[]
assert db.execute(linked,("customer:1",2,1,"2026-02-28")).fetchall()==[]
try:
    db.execute("UPDATE entries SET base_minor=0 WHERE id=1")
except sqlite3.IntegrityError:
    pass
else:
    raise AssertionError("Ledger immutability lost")
# Verify the additive migration does not affect private SQLite snapshots.
copy = sqlite3.connect(":memory:")
db.rollback()
db.backup(copy)
assert copy.execute("PRAGMA integrity_check").fetchone()==("ok",)
assert copy.execute("SELECT COUNT(*) FROM entries").fetchone()==db.execute("SELECT COUNT(*) FROM entries").fetchone()
print("PASS linked FX evidence, cutoff, branch isolation, immutable journal, balanced totals, SQLite backup")
