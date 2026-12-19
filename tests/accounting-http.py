"""ACC-3 HTTP regression adapted to the consolidated ACC-6C isolated catalog.

The two loopback PHP workers must share that database and an isolated fax directory.
Apply accounting migration and demo prices first, and disable external AI.
The local MariaDB administrator is used only for fixtures, checks and failure injection.
"""
import base64
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime, timedelta, timezone
import hashlib
import json
import os
from pathlib import Path
import subprocess
import threading
import urllib.error
import urllib.request
import uuid

SCHEMA = "oo_farm_accounting_integration_acc6c_posting"
ORIGINS = ["http://127.0.0.1:8796", "http://127.0.0.1:8797"]
ROOT = Path(__file__).resolve().parents[1]
MYSQL = os.environ.get("ACC3_MYSQL", r"D:\XAMPP\mysql\bin\mysql.exe")


def sql(statement):
    return subprocess.check_output(
        [MYSQL, "--no-defaults", "-uroot", "--batch", "--skip-column-names",
         "--default-character-set=utf8mb4", SCHEMA], input=statement.encode()
    ).decode().strip()


def http(path="api.php", payload=None, status=200, port=0, content_type="application/json"):
    origin = ORIGINS[port]
    if isinstance(payload, dict):
        payload = json.dumps(payload, ensure_ascii=False).encode()
    request = urllib.request.Request(f"{origin}/{path}", payload,
        {"Content-Type": content_type, "Origin": origin})
    try:
        response = urllib.request.urlopen(request, timeout=15)
    except urllib.error.HTTPError as error:
        response = error
    with response:
        data = json.load(response)
        assert response.code == status, (path, response.code, data)
        return data


def check(condition, case):
    assert condition, case
    print("PASS", case, flush=True)


def state():
    return http()["accounting"]


def pricing(*skus, revision=0, overrides=None, reason=""):
    defaults = state()["prices"]
    lines = []
    for sku in skus:
        price = defaults[sku]
        basis, amount = (overrides or {}).get(sku,(price["basis"],price["unit_price"]))
        lines.append(dict(sku_id=sku,basis=basis,unit_price=amount,default_price_id=price["price_id"]))
    return dict(expected_revision=revision,operator="ACC3-TEST",reason=reason,lines=lines)


def reserve(source, sku, count, price, weight="", status=200):
    return http(payload=dict(action="reserve",source=source,sku=sku,quantity=str(count),weight=weight,
        date=today,customer_id="C02",pricing=price),status=status)


def order_snapshot(source):
    return sql(f"""SELECT l.estimated_amount FROM acc_order_price_sets s JOIN acc_order_price_lines l
        USING(price_set_id) WHERE order_id='ORD-{source}' AND s.revision_no=(SELECT MAX(revision_no)
        FROM acc_order_price_sets WHERE order_id='ORD-{source}') ORDER BY line_no""")


def stock(sku):
    return sql(f"SELECT on_hand_kg,reserved_kg,available_kg FROM inventory_availability WHERE sku_id='{sku}'")


def shipment(source, sku="D", qty="2", weight=""):
    return dict(action="ship",source=source,barcode="CASE14-"+sku,quantity=qty,
        weight=weight,lot="ACC3-SHIP",operator="ACC3-TEST",photo=photo)


def receipt(sku="A", qty="2", basis="box", price="125.5000", weight=""):
    return dict(action="receive",receipt_id=str(uuid.uuid4()),sku="SKU-"+sku,barcode="CASE14-"+sku,
        quantity=qty,weight=weight,lot="ACC3-RECEIVE",operator="ACC3-TEST",photo=photo,
        supplier_id="ACC-DEMO-S01",purchase_basis=basis,purchase_price=price)


def fax_order(filename, lines):
    data=(ROOT/"tests/fixtures/fax"/filename).read_bytes()
    boundary="acc3"+uuid.uuid4().hex
    payload=(f'--{boundary}\r\nContent-Disposition: form-data; name="document"; filename="{filename}"\r\n'
        "Content-Type: application/pdf\r\n\r\n").encode()+data+f"\r\n--{boundary}--\r\n".encode()
    fax_id=http("fax-api.php?action=upload",payload,
        content_type="multipart/form-data; boundary="+boundary)["document"]["id"]
    draft=dict(customer_id="C02",order_date=today,delivery_date=today,notes="",operator="ACC3-TEST",
        reason="Synthetic ACC-3 acceptance scenario",lines=lines,resolutions={})
    saved=http(f"fax-api.php?action=save-review&id={fax_id}&source=manual",
        dict(request_id=uuid.uuid4().hex,expected_revision=0,draft=draft))
    assert saved["ready"], saved
    return http(f"fax-api.php?action=create-pending-order&id={fax_id}",dict(revision=saved["revision"],
        creator_label="ACC3-TEST"))["order"]["order_id"]


def fax_line(sku,spec,unit,quantity):
    return dict(sku_id=sku,package_spec=spec,unit=unit,quantity=quantity,actual_weight_kg="",
        quantity_confirmed=True)


def concurrent_post(payload):
    barrier = threading.Barrier(2)
    def send(port):
        barrier.wait(timeout=5)
        return http(payload=payload,port=port)
    with ThreadPoolExecutor(max_workers=2) as pool:
        return list(pool.map(send,[0,1]))


today=datetime.now(timezone(timedelta(hours=8))).date().isoformat()
photo=base64.b64encode((ROOT/"tests/fixtures/fax/missing-unit.png").read_bytes()).decode()
assert sql("SELECT DATABASE()")==SCHEMA
assert sql("SELECT COUNT(*) FROM acc_documents")=="0", "restore an unused test schema"
assert len(state()["prices"])==48
check(sql("SELECT COUNT(*) FROM acc_product_prices")=="48","48 demo prices after overlapping seed replays")
check(sql("SELECT COUNT(*) FROM orders WHERE status='shipped'")=="202","202 historical headers, no accounting sources")
line_id="SRC-LINE-"+"3"*26
phone_id="SRC-PHONE-"+"4"*24
sql(f"""INSERT INTO line_inbox(message_id,source_id,sender_code,raw_text,received_at)
 VALUES('ACC3-LINE','{line_id}','012345abcdef','synthetic line',NOW());
 INSERT INTO phone_inbox(source_id,raw_text,received_at,call_date)
 VALUES('{phone_id}','synthetic phone',NOW(),CURRENT_DATE);""")
reserve(line_id,"SKU-A",2,pricing("SKU-A"))
check(order_snapshot(line_id)=="300.00","LINE reserves two team-priced 150 TWD boxes and locks 300.00")
reserve(phone_id,"SKU-D",2,pricing("SKU-D",overrides={"SKU-D":("bag","3.3350")},reason="ACC3 adjustment"))
check(order_snapshot(phone_id)=="6.67","real PHONE entry and half-up quantity times unit price")
check(sql(f"SELECT change_reason FROM acc_order_price_sets WHERE order_id='ORD-{phone_id}'")=="ACC3 adjustment",
    "override reason is saved")
before=state()["prices"]["SKU-A"]
http(payload=dict(action="accounting-price",sku="SKU-A",basis="box",unit_price="180",operator="ACC3-TEST",
    expected_price_id=before["price_id"]))
check(order_snapshot(line_id)=="300.00","default price update preserves locked order values")
reserve("SRC-DEMO-04","SKU-A",99999,pricing("SKU-A"),status=422)
check(sql("SELECT COUNT(*) FROM acc_order_price_sets WHERE order_id='ORD-SRC-DEMO-04'")=="0",
    "insufficient stock leaves no locked snapshot")
for bad in ["0","-1","1e3","1.00001","10000000000"]:
    reserve("SRC-DEMO-04","SKU-D",2,pricing("SKU-D",overrides={"SKU-D":("bag",bad)},reason="invalid"),status=422)
reserve("SRC-DEMO-04","SKU-E",1,pricing("SKU-E",overrides={"SKU-E":("box","10")},reason="invalid"),weight="2.375",status=422)
check(sql("SELECT COUNT(*) FROM orders WHERE order_id='ORD-SRC-DEMO-04'")=="0","invalid prices and units roll back order writes")
http(payload=dict(action="cancel",source=line_id))
check(sql(f"SELECT COUNT(*) FROM acc_documents WHERE shipment_order_id='ORD-{line_id}'")=="0","cancel without shipment creates no sale")
order_id=fax_order("multiple-text.pdf",[fax_line("SKU-A","5 kg\uFF0F\u7BB1","\u7BB1","2"),
    fax_line("SKU-D","1 kg\uFF0F\u888B","\u888B","2")])
fax_price=pricing("SKU-A","SKU-D",overrides={"SKU-D":("bag","2.3350")},reason="ACC3 multi-line")
http("fax-api.php?action=reserve-fax",dict(order_id=order_id,pricing=fax_price))
check(order_snapshot(order_id[4:])=="360.00\n4.67","two fax lines independently rounded and locked (total 364.67)")
http(payload=shipment(order_id[4:]),status=422)
check(sql(f"SELECT COUNT(*) FROM shipments WHERE order_id='{order_id}'")=="0","flat payload cannot ship a multi-item order")
multi_shipment=shipment(order_id[4:])
multi_shipment["lines"]=[
    dict(line_no=1,barcode="CASE14-A",lot="ACC3-MULTI",quantity="2",weight=""),
    dict(line_no=2,barcode="CASE14-D",lot="ACC3-MULTI",quantity="2",weight=""),
]
http(payload=multi_shipment)
check(sql(f"""SELECT d.total_amount,COUNT(*) FROM acc_documents d JOIN acc_document_lines l USING(document_id)
    WHERE d.shipment_order_id='{order_id}' GROUP BY d.document_id""")=="364.67\t2",
    "multi-item shipment uses both locked snapshots and one receivable")
before=stock("SKU-A")
purchase=receipt()
concurrent_post(purchase)
check(sql(f"SELECT COUNT(*),MIN(total_amount) FROM acc_documents WHERE receipt_id='{purchase['receipt_id']}'")=="1\t251.00",
    "two independent receipt workers post only once")
check(float(stock("SKU-A").split("\t")[0])-float(before.split("\t")[0])==10,"actual receipt adds exactly 10 kg once")
http(payload={**purchase,"purchase_price":"126.00"},status=422)
actual=receipt("E","1","kg","20.1250","2.375")
http(payload=actual)
check(sql(f"SELECT l.billed_quantity,l.amount FROM acc_document_lines l JOIN acc_documents d USING(document_id) WHERE receipt_id='{actual['receipt_id']}'")=="2.375\t47.80",
    "variable weight billed by actual kilograms")
shot=shipment(phone_id)
before=stock("SKU-D")
concurrent_post(shot)
check(sql(f"SELECT COUNT(*),MIN(total_amount) FROM acc_documents WHERE shipment_order_id='ORD-{phone_id}'")=="1\t6.67",
    "two independent shipping workers post one sale at the locked price")
check(float(before.split("\t")[0])-float(stock("SKU-D").split("\t")[0])==2
      and float(before.split("\t")[1])-float(stock("SKU-D").split("\t")[1])==2, "shipment deducts 2 kg and releases reservation")
http(payload={**shot,"lot":"ACC3-OTHER"},status=422)
reserve("SRC-DEMO-05","SKU-D",1,pricing("SKU-D"))
bad_ship=shipment("SRC-DEMO-05",qty="1")
bad_receipt=receipt()
before_stock={sku:stock(sku) for sku in ("SKU-A","SKU-D")}
before_docs=sql("SELECT COUNT(*) FROM acc_documents")
sql("CREATE TRIGGER acc3_force_line_failure BEFORE INSERT ON acc_document_lines FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='ACC3 isolated failure'")
try:
    http(payload=bad_receipt,status=500)
    http(payload=bad_ship,status=500)
finally:
    sql("DROP TRIGGER acc3_force_line_failure")
check(all(stock(sku)==value for sku,value in before_stock.items()) and sql("SELECT COUNT(*) FROM acc_documents")==before_docs
    and sql(f"SELECT COUNT(*) FROM receipts WHERE receipt_id='{bad_receipt['receipt_id']}'")=="0"
    and sql("SELECT COUNT(*) FROM shipments WHERE order_id='ORD-SRC-DEMO-05'")=="0"
    and sql("SELECT status FROM orders WHERE order_id='ORD-SRC-DEMO-05'")=="reserved",
    "failure after header creation rolls back stock, shipment, receipt, reservation and ledger")
sql("INSERT INTO orders VALUES('ORD-SRC-DEMO-03','SRC-DEMO-03','C02','FAX',CURRENT_DATE,'reserved',CURRENT_DATE); INSERT INTO order_lines VALUES('ORD-SRC-DEMO-03',1,'SKU-D',1,1);")
legacy=shipment("SRC-DEMO-03",qty="1")
http(payload=legacy,status=422)
check(sql("SELECT status FROM orders WHERE order_id='ORD-SRC-DEMO-03'")=="reserved","legacy reserved without a quote blocks shipping")
http(payload=dict(action="accounting-confirm-reserved",order_id="ORD-SRC-DEMO-03",pricing=pricing("SKU-D",reason="Legacy confirmation")))
http(payload=legacy)
check(sql("SELECT COUNT(*) FROM acc_documents WHERE shipment_order_id='ORD-SRC-DEMO-03'")=="1","manual legacy confirmation enables fixed bag shipment")
check(sql("SELECT COUNT(*) FROM fax_extraction_runs")=="0","no Gemini invoked")
check(sql("SELECT COUNT(*) FROM acc_documents WHERE shipment_order_id LIKE 'ORD-SRC-HIST-%'")=="0","no fabricated seed receivables")
