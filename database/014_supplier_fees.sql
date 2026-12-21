-- Outside suppliers (consolidators such as Air Royal) add their own service fee to the system price. The saved fee fills in on the sale form:
-- an amount in the supplier's currency, or a percentage of the system price such as "3%".
CREATE TABLE IF NOT EXISTS supplier_fees (party_id INTEGER PRIMARY KEY REFERENCES parties, fee TEXT NOT NULL);
