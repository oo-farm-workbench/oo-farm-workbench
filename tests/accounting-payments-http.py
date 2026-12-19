"""ACC-4 isolated HTTP integration tests. Requires a fresh restore of the ACC-3E demonstration data."""
import datetime
import json
import os
import subprocess
import threading
import uuid
from concurrent.futures import ThreadPoolExecutor
from urllib.request import Request, urlopen
from urllib.error import HTTPError

DB = "oo_farm_accounting_integration_acc6c_payments"
ORIGINS = ["http://127.0.0.1:8804", "http://127.0.0.1:8805"]
MYSQL = os.getenv("ACC3_MYSQL",r"D:\XAMPP\mysql\bin\mysql.exe")


def sql(statement):
    return subprocess.check_output([MYSQL,"--no-defaults","-uroot","-BN",DB],
        input=statement.encode()).decode().strip()


def call(action, body=None, port=0, expected=200):
    origin=ORIGINS[port]
    req=Request(origin+"/accounting-api.php?action="+action,
        json.dumps(body).encode() if body is not None else None,
        {"Origin":origin,"Content-Type":"application/json"})
    try:
        res=urlopen(req, timeout=10)
    except HTTPError as error:
        res=error
    with res:
        result=json.load(res)
        if expected is not None:
            assert res.status==expected,(action,res.status,result)
        return res.status,result


def values(kind="receivable", extra=""):
    return call("balances&kind="+kind+extra)[1]


def payment(parts,kind="receivable",party="C02",amount=None,date=None):
    from decimal import Decimal
    return dict(kind=kind,party=party,operator="isolated test",method="transfer",
        date=date or today,amount=amount or str(sum(Decimal(x) for _,x in parts)),
        reason="isolated fixture",key=str(uuid.uuid4()),
        allocations=[{"document_id":i,"amount":x} for i,x in parts])


def pay(parts,**kwargs):
    return call("pay",payment(parts,**kwargs))[1]["payment_id"]


def reverse(pid, expected=200):
    return call("reverse",dict(payment_id=pid,operator="test",approver="test supervisor",reason="test reversal"),expected=expected)


def check(ok,label):
    assert ok,label
    print("PASS",label,flush=True)


def fixture(party,day):
    ref=str(uuid.uuid4())
    return int(sql(f"""INSERT INTO receipts SELECT '{ref}',sku_id,lot_reference,quantity,quantity_kg,operator_name,
        photo_mime,photo,request_digest,received_at FROM receipts LIMIT 1;
        INSERT INTO acc_documents(kind,receipt_id,supplier_id,request_digest,transaction_date,operator_label,is_simulated,total_amount)
        VALUES('payable','{ref}','{party}',REPEAT('a',64),'{day}','ACC4 isolation',1,100);
        SELECT LAST_INSERT_ID();"""))


assert sql("SELECT DATABASE()")==DB
assert sql("SELECT COUNT(*) FROM acc_payments")=="0"
ar=values(); ap=values("payable"); today=ar["today"]
sale=ar["documents"][0]; purchase=ap["documents"][0]
arid=sale["document_id"]; apid=purchase["document_id"]; supplier=purchase["party_id"]
check(sale["outstanding"]=="92.00" and purchase["outstanding"]=="100.00","baseline AR/AP")
first=payment([(arid,"50")])
pid=call("pay",first)[1]["payment_id"]
check(values()["documents"][0]["outstanding"]=="42.00","AR partial collection")
check(call("pay",first)[1]["replayed"] and sql("SELECT COUNT(*) FROM acc_payments")=="1","request idempotency")
call("pay",{**first,"operator":"changed"},expected=422)
last=pay([(arid,"42")])
check(values()["documents"][0]["status"]=="settled","AR settled")
reverse(last)
check(values()["documents"][0]["status"]=="partial","full reversal restores partial")
reverse(last,422)
check(sql("SELECT COUNT(*) FROM acc_payment_reversals")=="1","duplicate reversal rejected")
apargs=dict(kind="payable",party=supplier)
pay([(apid,"20")],**apargs)
check(values("payable")["documents"][0]["outstanding"]=="80.00","AP partial")
other=fixture(supplier,today)
pay([(apid,"80"),(other,"9.99")],**apargs)
check([x["outstanding"] for x in values("payable")["documents"]]==["0.00","90.01"],"AP settled and multi-document allocations")
foreign=fixture("ACC-DEMO-S02",today)
for rows in [[(other,"1"),(foreign,"1")],[(other,"1"),(arid,"1")]]:
    call("pay",payment(rows,**apargs),expected=422)
check(values("payable")["documents"][1]["outstanding"]=="90.01","mixed party/direction roll back")
for amount in ["0","-1","1.001","1e2","9999999999999","99"]:
    call("pay",payment([(arid,amount)],amount=amount),expected=422)
check(values()["documents"][0]["outstanding"]=="42.00","invalid and excessive payments")
barrier=threading.Barrier(2)
def race(port):
    barrier.wait()
    return call("pay",payment([(arid,"30")]),port,None)[0]
with ThreadPoolExecutor(max_workers=2) as pool:
    codes=sorted(pool.map(race,[0,1]))
check(codes==[200,422] and values()["documents"][0]["outstanding"]=="12.00","two HTTP workers competing for same balance")
before=sql("SELECT COUNT(*) FROM acc_payments;SELECT COUNT(*) FROM acc_payment_allocations")
sql("CREATE TRIGGER acc4_failure BEFORE INSERT ON acc_payment_allocations FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='isolated error'")
try:
    call("pay",payment([(arid,"1")]),expected=500)
finally:
    sql("DROP TRIGGER acc4_failure")
check(before==sql("SELECT COUNT(*) FROM acc_payments;SELECT COUNT(*) FROM acc_payment_allocations"),"injected SQL error rolls back header and allocations")
start=datetime.date.fromisoformat(today).replace(day=1)
prior=(start-datetime.timedelta(days=1)).isoformat()
old=fixture(supplier,prior)
p=pay([(old,"25")],date=prior,**apargs)
pay([(old,"15")],**apargs)
reverse(p)
def statement(month):
    return call("statement&kind=payable&party="+supplier+"&month="+month)[1]
previous=statement(prior[:7]);current=statement(today[:7])
check(previous["summary"]["closing"]=="75.00" and current["summary"]["opening"]=="75.00","month cutoff and next opening")
check(previous["summary"]["payments"]=="25.00" and previous["summary"]["reversals"]=="0.00"
    and current["summary"]["reversals"]=="25.00" and previous["summary"]["current_balance"]==current["summary"]["closing"],"next month payment and reversal excluded from prior closing")
check(len(previous["events"])==1 and previous["events"][0]["entry_reason"]=="isolated fixture","backdated audit and allocation trace")
call("pay",payment([(old,"1")],date=prior,**apargs),expected=422)
check(sql("SELECT COUNT(*) FROM acc_documents WHERE shipment_order_id LIKE 'ORD-SRC-HIST-%'")=="0","no phantom historical receivables")
