"""ACC-6B integration checks. Run with two local workers on the isolated _test schema only."""
import base64
from concurrent.futures import ThreadPoolExecutor
from datetime import datetime, timedelta, timezone
from decimal import Decimal
import json
import os
from pathlib import Path
import subprocess
import threading
import urllib.error
import urllib.request
import uuid

SCHEMA="oo_farm_accounting_integration_acc6c_multi"
ORIGINS=["http://127.0.0.1:8810","http://127.0.0.1:8811"]
MYSQL=os.environ.get("ACC3_MYSQL",r"D:\XAMPP\mysql\bin\mysql.exe")
FIXTURES=Path(__file__).resolve().parent/"fixtures/fax"
TODAY=datetime.now(timezone(timedelta(hours=8))).date().isoformat()
PHOTO=base64.b64encode((FIXTURES/"missing-unit.png").read_bytes()).decode()


def sql(query):
    return subprocess.check_output([MYSQL,"--no-defaults","-uroot","--default-character-set=utf8mb4","-BN",SCHEMA],
        input=query.encode()).decode().strip()


def http(payload=None,path="api.php",status=200,port=0,media="application/json"):
    address=ORIGINS[port]
    data=json.dumps(payload).encode() if isinstance(payload,dict) else payload
    request=urllib.request.Request(address+"/"+path,data,{"Content-Type":media,"Origin":address})
    try:
        response=urllib.request.urlopen(request,timeout=20)
    except urllib.error.HTTPError as error:
        response=error
    with response:
        result=json.load(response)
        assert response.status==status,(path,response.status,result)
        return result


def check(value,name):
    assert value,name
    print("PASS",name,flush=True)


def pricing(skus,revision=0,reason=""):
    catalog=http()["accounting"]["prices"]
    return dict(expected_revision=revision,operator="ACC6B acceptance",reason=reason,
        lines=[dict(sku_id=sku,basis=catalog[sku]["basis"],unit_price=catalog[sku]["unit_price"],
                    default_price_id=catalog[sku]["price_id"]) for sku in skus])


def line(sku,quantity="1",weight=""):
    return dict(sku=sku,quantity=quantity,weight=weight)


def reserve(source,lines,revision=0,status=200,reason=""):
    payload=dict(action="reserve",source=source,customer_id="C02",date=TODAY,lines=lines,
        pricing=pricing([x["sku"] for x in lines],revision,reason))
    return http(payload,status=status)


def ship_line(number,sku,quantity="1",weight=""):
    return dict(line_no=number,barcode="CASE14-"+sku,lot="ACC6B-SYNTHETIC",quantity=quantity,weight=weight)


def ship(source,*lines):
    return dict(action="ship",source=source,lines=list(lines),operator="ACC6B acceptance",photo=PHOTO)


def receipt():
    return dict(action="receive",receipt_id=str(uuid.uuid4()),sku="SKU-A",barcode="CASE14-A",quantity="1",
        weight="",lot="ACC6B-SYNTHETIC",operator="ACC6B acceptance",photo=PHOTO,
        supplier_id="ACC-DEMO-S01",purchase_basis="box",purchase_price="75.1250")


def stock():
    return sql("SELECT sku_id,on_hand_kg,reserved_kg,available_kg FROM inventory_availability ORDER BY sku_id")


def state_of(source):
    oid="ORD-"+source
    return sql(f"""SELECT CONCAT_WS(':',status,(SELECT COUNT(*) FROM shipments WHERE order_id='{oid}'),
        (SELECT COUNT(*) FROM shipment_lines WHERE order_id='{oid}'),
        (SELECT COUNT(*) FROM acc_documents WHERE shipment_order_id='{oid}'))
        FROM orders WHERE order_id='{oid}'""")


def fault(trigger,ddl,callback):
    sql("DELIMITER $$\n"+ddl+"$$\nDELIMITER ;\n")
    try:
        callback()
    finally:
        sql("DROP TRIGGER "+trigger)


def fax_order():
    name="instruction.pdf"
    data=(FIXTURES/name).read_bytes()
    boundary="acc6"+uuid.uuid4().hex
    payload=(f'--{boundary}\r\nContent-Disposition: form-data; name="document"; filename="{name}"\r\n'
             "Content-Type: application/pdf\r\n\r\n").encode()+data+f"\r\n--{boundary}--\r\n".encode()
    fax_id=http(payload,"fax-api.php?action=upload",media="multipart/form-data; boundary="+boundary)["document"]["id"]
    draft=dict(customer_id="C02",order_date=TODAY,delivery_date=TODAY,notes="ACC6B synthetic",operator="ACC6B acceptance",
        reason="Synthetic multi-item acceptance",resolutions={},lines=[
            dict(sku_id="SKU-A",package_spec="5 kg／箱",unit="箱",quantity="1",actual_weight_kg="",quantity_confirmed=True),
            dict(sku_id="SKU-D",package_spec="1 kg／袋",unit="袋",quantity="1",actual_weight_kg="",quantity_confirmed=True)])
    saved=http(dict(request_id=uuid.uuid4().hex,expected_revision=0,draft=draft),f"fax-api.php?action=save-review&id={fax_id}&source=manual")
    assert saved["ready"],saved
    return http(dict(revision=saved["revision"],creator_label="ACC6B acceptance"),
        f"fax-api.php?action=create-pending-order&id={fax_id}")["order"]["order_id"]


assert sql("SELECT DATABASE()")==SCHEMA
assert sql("SELECT COUNT(*) FROM acc_documents")=="3","Use a new isolated upgrade copy"
base=http()
assert len(base["accounting"]["prices"])==48 and not base["line_ready"]
line_source="SRC-LINE-"+"a"*26
phone_source="SRC-PHONE-"+"b"*24
later_source="SRC-PHONE-"+"c"*24
sql(f"""INSERT INTO line_inbox(message_id,source_id,sender_code,raw_text,received_at)
 VALUES('ACC6B-LINE','{line_source}','012345abcdef','高麗菜5kg 1箱 胡蘿蔔1箱','{TODAY} 12:00');
 INSERT INTO phone_inbox(source_id,raw_text,received_at,call_date,review_note)
 VALUES('{phone_source}','高麗菜5kg 1箱 小白菜1袋','{TODAY} 12:00','{TODAY}',''),
 ('{later_source}','ACC6B isolated browser','{TODAY} 12:00','{TODAY}','');""")
base=http()
check(any(x["source_id"]==line_source for x in base["line_sources"]) and
      any(x["source_id"]==phone_source for x in base["phone_sources"]),"LINE and PHONE sources listed")
items=[line("SKU-A"),line("SKU-E",weight="2.375")]
reserve(line_source,items)
reserve(line_source,items)
check(sql(f"SELECT COUNT(*) FROM acc_order_price_sets WHERE order_id='ORD-{line_source}'")=="1","same reserve replay keeps one price snapshot")
number=sql(f"SELECT public_number FROM order_notifications WHERE source_id='{line_source}'")
check(number.startswith("C02-"),"team public number retained")
before=stock()
reserve(phone_source,[line("SKU-A"),line("SKU-D","999999")],status=422)
check(stock()==before and not state_of(phone_source),"insufficient second line leaves no reservation")
price=pricing(["SKU-A","SKU-D"])
price["lines"][1]["default_price_id"]=0
http(dict(action="reserve",source=phone_source,customer_id="C02",date=TODAY,lines=[line("SKU-A"),line("SKU-D")],pricing=price),status=422)
check(stock()==before and not state_of(phone_source),"stale second price rolls back all")
reserve(phone_source,[line("SKU-A"),line("SKU-D")])
reserve(phone_source,[line("SKU-A","2"),line("SKU-D")],revision=1,reason="Changed quantity")
check(sql(f"SELECT COUNT(*) FROM acc_order_price_sets WHERE order_id='ORD-{phone_source}'")=="2","edit appends a price snapshot")
http(dict(action="cancel",source=phone_source))
check(state_of(phone_source)=="cancelled:0:0:0","cancel releases reservation without receivable")
fax_id=fax_order()
http(dict(order_id=fax_id,pricing=pricing(["SKU-A","SKU-D"])),"fax-api.php?action=reserve-fax")
check(state_of(fax_id[4:])=="reserved:0:0:0","manual FAX multi-item reservation locks prices")
valid=ship(line_source,ship_line(1,"A"),ship_line(2,"E",weight="2.375"))
before=stock()
http(ship(line_source,ship_line(1,"A"),ship_line(2,"E",weight="2.376")),status=422)
check(stock()==before and state_of(line_source)=="reserved:0:0:0","bad second item has no partial writes")
fault("acc6_fail_ship_line","""CREATE TRIGGER acc6_fail_ship_line BEFORE INSERT ON shipment_lines FOR EACH ROW
    BEGIN IF NEW.line_no=2 THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='ACC6B line insert failure'; END IF; END""",
    lambda:http(valid,status=500))
check(stock()==before and state_of(line_source)=="reserved:0:0:0","second shipment line SQL failure rolls back first line and inventory")
fault("acc6_fail_post","CREATE TRIGGER acc6_fail_post BEFORE INSERT ON acc_document_lines FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='ACC6B posting failure'",
    lambda:http(valid,status=500))
check(stock()==before and state_of(line_source)=="reserved:0:0:0","ledger failure rolls back shipment, reservation and inventory")
gate=threading.Barrier(2)
def post(port):
    gate.wait(5)
    return http(valid,port=port)
with ThreadPoolExecutor(max_workers=2) as pool:
    list(pool.map(post,[0,1]))
result=sql(f"""SELECT l.line_no,l.billed_quantity,l.amount,d.total_amount FROM acc_document_lines l
 JOIN acc_documents d USING(document_id) WHERE d.shipment_order_id='ORD-{line_source}' ORDER BY l.line_no""")
check(result=="1\t1.000\t150.00\t209.38\n2\t2.375\t59.38\t209.38" and state_of(line_source)=="shipped:1:2:1",
      "one sale with exact two-line billing and concurrent idempotency")
after=stock()
for sku,delta in [("SKU-A",Decimal("5.000")),("SKU-E",Decimal("2.375"))]:
    get=lambda snap:[Decimal(x) for x in next(r for r in snap.splitlines() if r.startswith(sku+"\t")).split("\t")[1:]]
    a,b=get(before),get(after)
    assert a[0]-b[0]==a[1]-b[1]==delta and a[2]==b[2]
http({**valid,"lines":[ship_line(1,"A"),{**ship_line(2,"E",weight="2.375"),"lot":"OTHER"}]},status=422)
check(stock()==after,"changed replay rejected with no extra deduction")
purchase=receipt()
before=stock()
fault("acc6_fail_payable","CREATE TRIGGER acc6_fail_payable BEFORE INSERT ON acc_document_lines FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='ACC6B receipt failure'",
    lambda:http(purchase,status=500))
check(before==stock() and sql(f"SELECT COUNT(*) FROM receipts WHERE receipt_id='{purchase['receipt_id']}'")=="0","failed receipt accounting rolls back receipt and stock")
http(purchase)
http(purchase)
check(sql(f"SELECT COUNT(*),MIN(total_amount) FROM acc_documents WHERE receipt_id='{purchase['receipt_id']}'")=="1\t75.13","receipt atomically posts AP and is idempotent")
reserve(phone_source,[line("SKU-D")],revision=2,reason="Reconfirm after cancel")
single=dict(action="ship",source=phone_source,barcode="CASE14-D",lot="ACC6B-SYNTHETIC",quantity="1",operator="ACC6B acceptance",photo=PHOTO)
http(single)
check(state_of(phone_source)=="shipped:1:1:1","legacy flat single-item shipment still works")
prior=http()["accounting"]["prices"]["SKU-A"]
http(dict(action="accounting-price",sku="SKU-A",basis="box",unit_price="151.2345",operator="ACC6B tester",expected_price_id=prior["price_id"]))
check(sql("SELECT unit_price FROM products WHERE sku_id='SKU-A'")=="151.23" and
      sql(f"SELECT total_amount FROM acc_documents WHERE shipment_order_id='ORD-{line_source}'")=="209.38","price mirror and historical amount")
check(sql("SELECT COUNT(*) FROM acc_documents WHERE shipment_order_id LIKE 'ORD-SRC-HIST-%'")=="0","no historical phantom AR")
print("BROWSER_READY",fax_id,flush=True)
