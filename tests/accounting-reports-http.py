"""ACC-5 report integration checks. Only run on a fresh ACC-5 test restore."""
import csv
import datetime
from decimal import Decimal
import io
import json
import os
from pathlib import Path
import subprocess
import time
from urllib.request import Request, urlopen
from urllib.parse import urlencode
import uuid

DB = "oo_farm_accounting_integration_acc6c_reports"
HOST = "http://127.0.0.1:8806"
MYSQL = os.getenv("ACC3_MYSQL", r"D:\XAMPP\mysql\bin\mysql.exe")


def sql(q):
    return subprocess.check_output([MYSQL,"--no-defaults","-uroot","--default-character-set=utf8mb4","-BN",DB],
        input=q.encode()).decode("utf8").strip()


def req(**params):
    return HOST+"/accounting-api.php?"+urlencode(params)


def get(**params):
    with urlopen(req(**params)) as r:
        return json.load(r)


def csv_data(report, **params):
    with urlopen(req(action="csv",report=report,**params)) as r:
        assert r.headers.get_content_type()=="text/csv"
        assert "attachment;" in r.headers["Content-Disposition"] and ".csv" in r.headers["Content-Disposition"]
        raw=r.read()
    assert raw.startswith(b"\xef\xbb\xbf")
    rows=list(csv.reader(io.StringIO(raw.decode("utf-8-sig"),newline="")))
    return raw, rows


def call(action, **payload):
    data=json.dumps(payload,ensure_ascii=False).encode()
    with urlopen(Request(req(action=action),data,{"Origin":HOST,"Content-Type":"application/json"})) as r:
        return json.load(r)


def check(condition, label):
    assert condition,label
    print("PASS "+label,flush=True)


def pay(ids, day, values, note=""):
    return call("pay",key=str(uuid.uuid4()),kind="payable",party=supplier,date=day,method="transfer",
        operator="ACC-5 isolation",reason="歷史補登測試",note=note,amount=str(sum(map(Decimal,values))),
        allocations=[dict(document_id=i,amount=v) for i,v in zip(ids,values)])["payment_id"]


assert sql("SELECT DATABASE()")==DB
assert sql("SELECT COUNT(*) FROM acc_documents")=="3"
today=get(action="balances",kind="receivable")["today"]
old=(datetime.date.fromisoformat(today).replace(day=1)-datetime.timedelta(days=1)).isoformat()
supplier="ACC-DEMO-S01"
raw,prices=csv_data("prices")
check(len(prices)==49 and "商品名稱" in prices[0],"BOM / Traditional Chinese / 48 prices")
with urlopen(HOST+"/api.php") as r:
    active=json.load(r)["accounting"]["prices"]
check(all(x[5]==active[x[0]]["unit_price"] and int(x[6])==int(active[x[0]]["revision"]) for x in prices[1:]),"effective price and revisions")
price=next(x for x in prices if x[0]=="SKU-D")
check(csv_data("prices",search="SKU-D",category=price[2])[1][1:]==[price],"price search and category")
Path(os.environ["ACC5_OUTPUT"],"prices-example.csv").write_bytes(raw)
sql("""INSERT INTO acc_product_prices(sku_id,basis,unit_price,effective_from,operator_label,is_simulated)
    VALUES('SKU-D','bag',999,UTC_TIMESTAMP(6),'ACC-5 isolation',1);""")
_,transactions=csv_data("transactions")
check({r[14] for r in transactions[1:] if r[14]}=={"92.00","100.00","190.00"} and next(r for r in transactions[1:] if r[14]=="92.00")[12]!="999.0000","historical 92/100 and immutable snapshot price")
demo=[r for r in transactions[1:] if r[3]=="ORD-SRC-FAX-faef022e7a116e9381bdad1b"]
check(len(demo)==2 and sum(Decimal(r[14] or 0) for r in demo)==190,"existing two-line demo total appears exactly once")
check(len(csv_data("transactions",source="no-matches")[1])==1,"header-only export on no matches")
for kind in ["receivable","payable"]:
    data=get(action="balances",kind=kind)
    rows=csv_data("balances",kind=kind)[1][1:]
    check({r[4]:tuple(r[6:9]) for r in rows}=={str(d["document_id"]):(d["total_amount"],d["paid"],d["outstanding"]) for d in data["documents"]},"balances match UI API "+kind)

# Controlled ledger-only report fixtures, using existing receipt photo bytes in the test schema.
def fixture(day):
    ref=str(uuid.uuid4())
    return int(sql(f"""INSERT INTO receipts SELECT '{ref}',sku_id,lot_reference,quantity,quantity_kg,operator_name,
        photo_mime,photo,request_digest,received_at FROM receipts LIMIT 1;
        INSERT INTO acc_documents(kind,receipt_id,supplier_id,request_digest,transaction_date,operator_label,is_simulated,total_amount)
        VALUES('payable','{ref}','{supplier}',REPEAT('a',64),'{day}','ACC5 isolation',1,100);
        SELECT LAST_INSERT_ID();"""))

first,second=fixture(old),fixture(old)
special='=1+2,"人工備註"\n第二行'
initial=pay([first,second],old,["35","50"],special)
before=get(action="statement",kind="payable",party=supplier,month=old[:7])["summary"]
pay([first],today,["15"])
call("reverse",payment_id=initial,operator="ACC-5 isolation",approver="Demo",reason="全額沖回測試")
after=get(action="statement",kind="payable",party=supplier,month=old[:7])["summary"]
check(before["closing"]==after["closing"]=="115.00" and before["current_balance"]!=after["current_balance"],"next month activity does not alter previous closing")
stmt=csv_data("statement",kind="payable",party=supplier,month=old[:7])[1]
check(any(r[:2]==["期末未結清",after["closing"]] for r in stmt) and any(r[:2]==["目前未結清",after["current_balance"]] for r in stmt)
    and any("台北" in x for x in stmt[0]),"statement CSV matches ACC-4 period and generated timestamp")
events=csv_data("payments",kind="payable",party=supplier)[1][1:]
payment_rows=[r for r in events if r[1]=="P-"+str(initial)]
check(sum(Decimal(r[8] or 0) for r in payment_rows if r[0]=="收付款")==85 and sum(Decimal(r[11]) for r in payment_rows)==0
    and len(payment_rows)==4 and sum(Decimal(r[8] or 0) for r in payment_rows if r[0]=="沖回")==-85,"multiallocation total once and independent reversal rows")
check(any(r[13]=="'"+special and r[14]=="歷史補登測試" and r[5]==old for r in payment_rows),"formula protection, commas, quotes, newline and backdated registration")
params={"kind":"payable","party":supplier,"status":"partial","from":old,"to":old}
filtered=csv_data("balances",**params)[1][1:]
check([int(r[4]) for r in filtered]==[first] and get(action="balances",**params)["documents"][0]["document_id"]==first
    and len(csv_data("balances",kind="payable",party="NO-PARTY")[1])==1,"filters match UI for partial balance; empty account export")
doc=sql("SELECT document_id FROM acc_documents WHERE shipment_order_id='ORD-SRC-FAX-da7139b56dc70fb0e76e554a'")
sql(f"""UPDATE acc_document_lines SET amount=46 WHERE document_id={doc};
    INSERT INTO acc_document_lines SELECT document_id,2,sku_id,specification,basis,unit_price,billed_quantity,46
    FROM acc_document_lines WHERE document_id={doc} AND line_no=1;""")
two=csv_data("transactions",kind="receivable", source="da7139b56dc70fb0e76e554a")[1][1:]
check(sorted(r[-1] for r in two)==["","92.00"] and sum(Decimal(r[-2]) for r in two)==92,"two-line document total is exported once")

# 1,200 new ledgers add enough output to exercise pagination and multipage prints.
sql(f"""INSERT INTO receipts(receipt_id,sku_id,lot_reference,quantity,quantity_kg,operator_name,photo_mime,photo,request_digest)
    SELECT CONCAT('acc5-bulk-',LPAD(seq,26,'0')),'SKU-D','ACC5 bulk',1,1,'ACC5 isolation','image/png',X'00',REPEAT('b',64)
    FROM seq_1_to_1200;
    INSERT INTO acc_documents(kind,receipt_id,supplier_id,request_digest,transaction_date,operator_label,is_simulated,total_amount)
    SELECT 'payable',receipt_id,'{supplier}',REPEAT('b',64),'{today}','ACC5 isolation',1,1
    FROM receipts WHERE receipt_id LIKE 'acc5-bulk-%';
    INSERT INTO acc_document_lines(document_id,line_no,sku_id,specification,basis,unit_price,billed_quantity,amount)
    SELECT document_id,1,'SKU-D','1 kg','kg',1,1,1 FROM acc_documents WHERE receipt_id LIKE 'acc5-bulk-%';""")
start=time.perf_counter()
screen=get(action="overview",kind="payable")
query_ms=round((time.perf_counter()-start)*1000)
start=time.perf_counter()
large,csv_rows=csv_data("transactions",kind="payable")
export_ms=round((time.perf_counter()-start)*1000)
assert screen["total"]==len(csv_rows)-1 and len(screen["documents"])==20 and len(csv_rows)>1200
print(f"PASS bulk {len(csv_rows)-1} matched rows, {len(large)} bytes, query {query_ms} ms, export+decode {export_ms} ms",flush=True)
