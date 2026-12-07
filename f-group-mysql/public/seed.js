const [master, inbox] = [
  {
    "dataset_version": "case14-pdf01-v1",
    "catalog_version": 1,
    "synthetic": true,
    "timezone": "Asia/Taipei",
    "warehouse_id": "WH-01",
    "customers": [
      {
        "customer_id": "C01",
        "display_name": "禾日便當（虛構）",
        "sales_staff_id": "STAFF-01"
      },
      {
        "customer_id": "C02",
        "display_name": "小滿麵攤（虛構）",
        "sales_staff_id": "STAFF-01"
      }
    ],
    "products": [
      {
        "sku_id": "SKU-A",
        "name": "高麗菜",
        "spec": "5 kg／箱",
        "aliases": [
          "包心菜",
          "高麗菜"
        ],
        "barcode": "CASE14-A",
        "base_unit": "kg",
        "active": true,
        "expiry_managed": false,
        "category": "蔬菜"
      },
      {
        "sku_id": "SKU-B",
        "name": "高麗菜",
        "spec": "3 kg／箱",
        "aliases": [
          "包心菜",
          "高麗菜"
        ],
        "barcode": "CASE14-B",
        "base_unit": "kg",
        "active": true,
        "expiry_managed": false,
        "category": "蔬菜"
      },
      {
        "sku_id": "SKU-C",
        "name": "青江菜",
        "spec": "2 kg／袋",
        "aliases": [
          "青江菜",
          "湯匙菜",
          "青菜"
        ],
        "barcode": "CASE14-C",
        "base_unit": "kg",
        "active": true,
        "expiry_managed": false,
        "category": "蔬菜"
      },
      {
        "sku_id": "SKU-D",
        "name": "小白菜",
        "spec": "1 kg／袋",
        "aliases": [
          "小白菜",
          "青菜"
        ],
        "barcode": "CASE14-D",
        "base_unit": "kg",
        "active": true,
        "expiry_managed": false,
        "category": "蔬菜"
      },
      {
        "sku_id": "SKU-E",
        "name": "白蘿蔔",
        "spec": "變動重量箱",
        "aliases": [
          "白蘿蔔",
          "菜頭"
        ],
        "barcode": "CASE14-E",
        "base_unit": "kg",
        "active": true,
        "expiry_managed": false,
        "category": "蔬菜"
      },
      {
        "sku_id": "SKU-F",
        "name": "紅蘿蔔",
        "spec": "散裝",
        "aliases": [
          "紅蘿蔔",
          "胡蘿蔔"
        ],
        "barcode": "CASE14-F",
        "base_unit": "kg",
        "active": true,
        "expiry_managed": false,
        "category": "蔬菜"
      },
      {
        "sku_id": "SKU-G",
        "name": "番茄",
        "spec": "3 kg／箱",
        "aliases": [
          "番茄",
          "蕃茄"
        ],
        "category": "蔬菜",
        "barcode": "CASE14-G",
        "base_unit": "kg",
        "active": true,
        "expiry_managed": false
      },
      {
        "sku_id": "SKU-H",
        "name": "小黃瓜",
        "spec": "2 kg／袋",
        "aliases": [
          "小黃瓜",
          "胡瓜"
        ],
        "category": "蔬菜",
        "barcode": "CASE14-H",
        "base_unit": "kg",
        "active": true,
        "expiry_managed": false
      },
      {
        "sku_id": "SKU-I",
        "name": "玉米筍",
        "spec": "1 kg／袋",
        "aliases": [
          "玉米筍"
        ],
        "category": "蔬菜",
        "barcode": "CASE14-I",
        "base_unit": "kg",
        "active": true,
        "expiry_managed": false
      },
      {
        "sku_id": "SKU-J",
        "name": "地瓜",
        "spec": "5 kg／箱",
        "aliases": [
          "地瓜",
          "甘薯"
        ],
        "category": "蔬菜",
        "barcode": "CASE14-J",
        "base_unit": "kg",
        "active": true,
        "expiry_managed": false
      },
      {
        "sku_id": "SKU-K",
        "name": "香蕉",
        "spec": "5 kg／箱",
        "aliases": [
          "香蕉"
        ],
        "category": "水果",
        "barcode": "CASE14-K",
        "base_unit": "kg",
        "active": true,
        "expiry_managed": false
      },
      {
        "sku_id": "SKU-L",
        "name": "芭樂",
        "spec": "3 kg／箱",
        "aliases": [
          "芭樂",
          "番石榴"
        ],
        "category": "水果",
        "barcode": "CASE14-L",
        "base_unit": "kg",
        "active": true,
        "expiry_managed": false
      },
      {
        "sku_id": "SKU-M",
        "name": "鳳梨",
        "spec": "6 kg／箱",
        "aliases": [
          "鳳梨",
          "旺來"
        ],
        "category": "水果",
        "barcode": "CASE14-M",
        "base_unit": "kg",
        "active": true,
        "expiry_managed": false
      },
      {
        "sku_id": "SKU-N",
        "name": "柳橙",
        "spec": "5 kg／箱",
        "aliases": [
          "柳橙",
          "柳丁"
        ],
        "category": "水果",
        "barcode": "CASE14-N",
        "base_unit": "kg",
        "active": true,
        "expiry_managed": false
      },
      {
        "sku_id": "SKU-O",
        "name": "紅肉火龍果",
        "spec": "3 kg／箱",
        "aliases": [
          "紅肉火龍果",
          "紅龍果"
        ],
        "category": "水果",
        "barcode": "CASE14-O",
        "base_unit": "kg",
        "active": true,
        "expiry_managed": false
      },
      {
        "sku_id": "SKU-P",
        "name": "木瓜",
        "spec": "4 kg／箱",
        "aliases": [
          "木瓜"
        ],
        "category": "水果",
        "barcode": "CASE14-P",
        "base_unit": "kg",
        "active": true,
        "expiry_managed": false
      }
    ],
    "unit_rules": [
      {
        "sku_id": "SKU-A",
        "source_unit": "箱",
        "base_unit": "kg",
        "mode": "fixed",
        "factor": "5.000",
        "version": 1
      },
      {
        "sku_id": "SKU-B",
        "source_unit": "箱",
        "base_unit": "kg",
        "mode": "fixed",
        "factor": "3.000",
        "version": 1
      },
      {
        "sku_id": "SKU-C",
        "source_unit": "袋",
        "base_unit": "kg",
        "mode": "fixed",
        "factor": "2.000",
        "version": 1
      },
      {
        "sku_id": "SKU-D",
        "source_unit": "袋",
        "base_unit": "kg",
        "mode": "fixed",
        "factor": "1.000",
        "version": 1
      },
      {
        "sku_id": "SKU-E",
        "source_unit": "箱",
        "base_unit": "kg",
        "mode": "actual_weight",
        "factor": null,
        "version": 1
      },
      {
        "sku_id": "SKU-F",
        "source_unit": "公斤",
        "base_unit": "kg",
        "mode": "fixed",
        "factor": "1.000",
        "version": 1
      },
      {
        "sku_id": "SKU-G",
        "source_unit": "箱",
        "base_unit": "kg",
        "mode": "fixed",
        "factor": "3.000",
        "version": 1
      },
      {
        "sku_id": "SKU-H",
        "source_unit": "袋",
        "base_unit": "kg",
        "mode": "fixed",
        "factor": "2.000",
        "version": 1
      },
      {
        "sku_id": "SKU-I",
        "source_unit": "袋",
        "base_unit": "kg",
        "mode": "fixed",
        "factor": "1.000",
        "version": 1
      },
      {
        "sku_id": "SKU-J",
        "source_unit": "箱",
        "base_unit": "kg",
        "mode": "fixed",
        "factor": "5.000",
        "version": 1
      },
      {
        "sku_id": "SKU-K",
        "source_unit": "箱",
        "base_unit": "kg",
        "mode": "fixed",
        "factor": "5.000",
        "version": 1
      },
      {
        "sku_id": "SKU-L",
        "source_unit": "箱",
        "base_unit": "kg",
        "mode": "fixed",
        "factor": "3.000",
        "version": 1
      },
      {
        "sku_id": "SKU-M",
        "source_unit": "箱",
        "base_unit": "kg",
        "mode": "fixed",
        "factor": "6.000",
        "version": 1
      },
      {
        "sku_id": "SKU-N",
        "source_unit": "箱",
        "base_unit": "kg",
        "mode": "fixed",
        "factor": "5.000",
        "version": 1
      },
      {
        "sku_id": "SKU-O",
        "source_unit": "箱",
        "base_unit": "kg",
        "mode": "fixed",
        "factor": "3.000",
        "version": 1
      },
      {
        "sku_id": "SKU-P",
        "source_unit": "箱",
        "base_unit": "kg",
        "mode": "fixed",
        "factor": "4.000",
        "version": 1
      }
    ],
    "lots": [
      {
        "lot_id": "LOT-A01",
        "sku_id": "SKU-A",
        "warehouse_id": "WH-01",
        "received_date": "2026-11-30"
      },
      {
        "lot_id": "LOT-B01",
        "sku_id": "SKU-B",
        "warehouse_id": "WH-01",
        "received_date": "2026-11-30"
      },
      {
        "lot_id": "LOT-C01",
        "sku_id": "SKU-C",
        "warehouse_id": "WH-01",
        "received_date": "2026-11-30"
      },
      {
        "lot_id": "LOT-D01",
        "sku_id": "SKU-D",
        "warehouse_id": "WH-01",
        "received_date": "2026-11-30"
      },
      {
        "lot_id": "LOT-E01",
        "sku_id": "SKU-E",
        "warehouse_id": "WH-01",
        "received_date": "2026-11-30"
      },
      {
        "lot_id": "LOT-F01",
        "sku_id": "SKU-F",
        "warehouse_id": "WH-01",
        "received_date": "2026-11-30"
      },
      {
        "lot_id": "LOT-G01",
        "sku_id": "SKU-G",
        "warehouse_id": "WH-01",
        "received_date": "2026-11-30"
      },
      {
        "lot_id": "LOT-H01",
        "sku_id": "SKU-H",
        "warehouse_id": "WH-01",
        "received_date": "2026-11-30"
      },
      {
        "lot_id": "LOT-I01",
        "sku_id": "SKU-I",
        "warehouse_id": "WH-01",
        "received_date": "2026-11-30"
      },
      {
        "lot_id": "LOT-J01",
        "sku_id": "SKU-J",
        "warehouse_id": "WH-01",
        "received_date": "2026-11-30"
      },
      {
        "lot_id": "LOT-K01",
        "sku_id": "SKU-K",
        "warehouse_id": "WH-01",
        "received_date": "2026-11-30"
      },
      {
        "lot_id": "LOT-L01",
        "sku_id": "SKU-L",
        "warehouse_id": "WH-01",
        "received_date": "2026-11-30"
      },
      {
        "lot_id": "LOT-M01",
        "sku_id": "SKU-M",
        "warehouse_id": "WH-01",
        "received_date": "2026-11-30"
      },
      {
        "lot_id": "LOT-N01",
        "sku_id": "SKU-N",
        "warehouse_id": "WH-01",
        "received_date": "2026-11-30"
      },
      {
        "lot_id": "LOT-O01",
        "sku_id": "SKU-O",
        "warehouse_id": "WH-01",
        "received_date": "2026-11-30"
      },
      {
        "lot_id": "LOT-P01",
        "sku_id": "SKU-P",
        "warehouse_id": "WH-01",
        "received_date": "2026-11-30"
      }
    ],
    "opening_movements": [
      {
        "movement_id": "MOV-A",
        "lot_id": "LOT-A01",
        "type": "receipt",
        "quantity_kg": "20.000",
        "source_document_id": "RCV-OPENING-01",
        "posting_key": "OPEN-SKU-A",
        "posted_at": "2026-11-30T08:00:00+08:00",
        "operator_id": "STAFF-02"
      },
      {
        "movement_id": "MOV-B",
        "lot_id": "LOT-B01",
        "type": "receipt",
        "quantity_kg": "9.000",
        "source_document_id": "RCV-OPENING-01",
        "posting_key": "OPEN-SKU-B",
        "posted_at": "2026-11-30T08:00:00+08:00",
        "operator_id": "STAFF-02"
      },
      {
        "movement_id": "MOV-C",
        "lot_id": "LOT-C01",
        "type": "receipt",
        "quantity_kg": "10.000",
        "source_document_id": "RCV-OPENING-01",
        "posting_key": "OPEN-SKU-C",
        "posted_at": "2026-11-30T08:00:00+08:00",
        "operator_id": "STAFF-02"
      },
      {
        "movement_id": "MOV-D",
        "lot_id": "LOT-D01",
        "type": "receipt",
        "quantity_kg": "8.000",
        "source_document_id": "RCV-OPENING-01",
        "posting_key": "OPEN-SKU-D",
        "posted_at": "2026-11-30T08:00:00+08:00",
        "operator_id": "STAFF-02"
      },
      {
        "movement_id": "MOV-E",
        "lot_id": "LOT-E01",
        "type": "receipt",
        "quantity_kg": "18.000",
        "source_document_id": "RCV-OPENING-01",
        "posting_key": "OPEN-SKU-E",
        "posted_at": "2026-11-30T08:00:00+08:00",
        "operator_id": "STAFF-02"
      },
      {
        "movement_id": "MOV-F",
        "lot_id": "LOT-F01",
        "type": "receipt",
        "quantity_kg": "12.000",
        "source_document_id": "RCV-OPENING-01",
        "posting_key": "OPEN-SKU-F",
        "posted_at": "2026-11-30T08:00:00+08:00",
        "operator_id": "STAFF-02"
      },
      {
        "movement_id": "MOV-G",
        "lot_id": "LOT-G01",
        "type": "receipt",
        "quantity_kg": "24.000",
        "source_document_id": "RCV-OPENING-01",
        "posting_key": "OPEN-SKU-G",
        "posted_at": "2026-11-30T08:00:00+08:00",
        "operator_id": "STAFF-02"
      },
      {
        "movement_id": "MOV-H",
        "lot_id": "LOT-H01",
        "type": "receipt",
        "quantity_kg": "16.000",
        "source_document_id": "RCV-OPENING-01",
        "posting_key": "OPEN-SKU-H",
        "posted_at": "2026-11-30T08:00:00+08:00",
        "operator_id": "STAFF-02"
      },
      {
        "movement_id": "MOV-I",
        "lot_id": "LOT-I01",
        "type": "receipt",
        "quantity_kg": "12.000",
        "source_document_id": "RCV-OPENING-01",
        "posting_key": "OPEN-SKU-I",
        "posted_at": "2026-11-30T08:00:00+08:00",
        "operator_id": "STAFF-02"
      },
      {
        "movement_id": "MOV-J",
        "lot_id": "LOT-J01",
        "type": "receipt",
        "quantity_kg": "30.000",
        "source_document_id": "RCV-OPENING-01",
        "posting_key": "OPEN-SKU-J",
        "posted_at": "2026-11-30T08:00:00+08:00",
        "operator_id": "STAFF-02"
      },
      {
        "movement_id": "MOV-K",
        "lot_id": "LOT-K01",
        "type": "receipt",
        "quantity_kg": "35.000",
        "source_document_id": "RCV-OPENING-01",
        "posting_key": "OPEN-SKU-K",
        "posted_at": "2026-11-30T08:00:00+08:00",
        "operator_id": "STAFF-02"
      },
      {
        "movement_id": "MOV-L",
        "lot_id": "LOT-L01",
        "type": "receipt",
        "quantity_kg": "24.000",
        "source_document_id": "RCV-OPENING-01",
        "posting_key": "OPEN-SKU-L",
        "posted_at": "2026-11-30T08:00:00+08:00",
        "operator_id": "STAFF-02"
      },
      {
        "movement_id": "MOV-M",
        "lot_id": "LOT-M01",
        "type": "receipt",
        "quantity_kg": "36.000",
        "source_document_id": "RCV-OPENING-01",
        "posting_key": "OPEN-SKU-M",
        "posted_at": "2026-11-30T08:00:00+08:00",
        "operator_id": "STAFF-02"
      },
      {
        "movement_id": "MOV-N",
        "lot_id": "LOT-N01",
        "type": "receipt",
        "quantity_kg": "30.000",
        "source_document_id": "RCV-OPENING-01",
        "posting_key": "OPEN-SKU-N",
        "posted_at": "2026-11-30T08:00:00+08:00",
        "operator_id": "STAFF-02"
      },
      {
        "movement_id": "MOV-O",
        "lot_id": "LOT-O01",
        "type": "receipt",
        "quantity_kg": "18.000",
        "source_document_id": "RCV-OPENING-01",
        "posting_key": "OPEN-SKU-O",
        "posted_at": "2026-11-30T08:00:00+08:00",
        "operator_id": "STAFF-02"
      },
      {
        "movement_id": "MOV-P",
        "lot_id": "LOT-P01",
        "type": "receipt",
        "quantity_kg": "20.000",
        "source_document_id": "RCV-OPENING-01",
        "posting_key": "OPEN-SKU-P",
        "posted_at": "2026-11-30T08:00:00+08:00",
        "operator_id": "STAFF-02"
      }
    ],
    "suppliers": [
      {
        "supplier_id": "SUP-01",
        "display_name": "晨田農產（虛構）"
      }
    ],
    "users": [
      {
        "user_id": "STAFF-01",
        "roles": [
          "A01"
        ]
      },
      {
        "user_id": "STAFF-02",
        "roles": [
          "A02",
          "A03"
        ]
      },
      {
        "user_id": "STAFF-03",
        "roles": [
          "A04"
        ]
      },
      {
        "user_id": "STAFF-04",
        "roles": [
          "A05"
        ]
      }
    ]
  },
  {
    "sources": [
      {
        "source_id": "SRC-DEMO-01",
        "channel": "LINE",
        "customer_id": "C01",
        "event_id": "DEMO-LINE-01",
        "raw_text": "明天高麗菜5公斤裝先來兩箱",
        "received_at": "2026-11-30T16:00:00+08:00",
        "status": "received"
      },
      {
        "source_id": "SRC-DEMO-02",
        "channel": "PHONE",
        "customer_id": "C01",
        "transcribed_by": "STAFF-01",
        "raw_text": "剛剛LINE那筆高麗菜5公斤裝改三箱，交期照舊",
        "received_at": "2026-11-30T16:00:00+08:00",
        "status": "received"
      },
      {
        "source_id": "SRC-DEMO-03",
        "channel": "FAX",
        "customer_id": "C02",
        "registered_by": "STAFF-01",
        "attachment_path": "attachments/fax-001.png",
        "raw_text": "2026-12-01 小白菜 1 kg／袋，2 袋",
        "received_at": "2026-11-30T16:00:00+08:00",
        "status": "received"
      },
      {
        "source_id": "SRC-DEMO-04",
        "channel": "LINE",
        "customer_id": "C02",
        "event_id": "DEMO-LINE-02",
        "raw_text": "明天青菜兩箱",
        "received_at": "2026-11-30T16:00:00+08:00",
        "status": "received"
      },
      {
        "source_id": "SRC-DEMO-05",
        "channel": "LINE",
        "customer_id": "C02",
        "event_id": "DEMO-LINE-03",
        "raw_text": "明天要柳橙5公斤裝兩箱",
        "received_at": "2026-11-30T16:00:00+08:00",
        "status": "received"
      }
    ],
    "scenarios": [
      {
        "id": "AC-01",
        "actions": [
          "傳 SRC-DEMO-01 三次，保持同 event_id",
          "以新 event_id 傳相同文字"
        ],
        "expected": [
          "原事件只保留一筆",
          "新事件保留並標示疑似重複"
        ]
      },
      {
        "id": "FR-05",
        "actions": [
          "覆核 SRC-DEMO-01",
          "由人員將 SRC-DEMO-02 附至同一訂單並覆核改量"
        ],
        "expected": [
          "保留兩筆來源與修改紀錄",
          "若庫存足夠，預留由 10 kg 調整為 15 kg"
        ]
      },
      {
        "id": "AC-04",
        "actions": [
          "嘗試確認 SRC-DEMO-04"
        ],
        "expected": [
          "SKU 或換算缺漏，阻擋確認"
        ]
      }
    ]
  }
];
