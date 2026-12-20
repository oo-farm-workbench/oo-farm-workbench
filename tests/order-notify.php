<?php
require_once '/srv/workbench/public/workbench-bootstrap.php';
require_once '/srv/workbench/lib/order-notify.php';
if (getenv('OO_FARM_ACCOUNTING_ENABLED') === '1') require_once '/srv/workbench/lib/accounting.php';
function checkNotify($ok,$label) { if (!$ok) {fwrite(STDERR,"FAIL $label\n");exit(1);} echo "PASS $label\n"; }
function notifyRequest($payload=null) {
 if (getenv('OO_FARM_ACCOUNTING_ENABLED') === '1' && ($payload['action'] ?? '') === 'reserve') {
  global $db;
  $sku=$payload['sku'];
  $price=accountingPrices($db)[$sku];
  $payload['pricing']=['expected_revision'=>0, 'operator'=>'通知測試', 'lines'=>[
   ['sku_id'=>$sku, 'basis'=>$price['basis'], 'unit_price'=>$price['unit_price'], 'default_price_id'=>$price['price_id']],
  ]];
 }

 $curl=curl_init(str_replace('line-webhook.php','api.php',getenv('WEBHOOK_URL')));
 curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_HTTPHEADER=>['Host: 127.0.0.1:8787','Origin: http://127.0.0.1:8787','Content-Type: application/json']]);
 if ($payload) curl_setopt_array($curl,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>json_encode($payload)]);
 $body=curl_exec($curl);return [curl_getinfo($curl,CURLINFO_RESPONSE_CODE),json_decode($body,true),$body];
}
function notifyWebhook($id,$text) {
 $payload=json_encode(['events'=>[['type'=>'message','timestamp'=>(int)(microtime(true)*1000),'source'=>['type'=>'user','userId'=>'U'.str_repeat('1',32)],'replyToken'=>'notify-'.$id,'message'=>['type'=>'text','id'=>$id,'text'=>$text]]]]);
 $curl=curl_init(getenv('WEBHOOK_URL'));curl_setopt_array($curl,[CURLOPT_RETURNTRANSFER=>true,CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$payload,CURLOPT_HTTPHEADER=>['Content-Type: application/json','X-Line-Signature: '.base64_encode(hash_hmac('sha256',$payload,'test-channel-secret',true))]]);curl_exec($curl);
 checkNotify(curl_getinfo($curl,CURLINFO_RESPONSE_CODE)===200,'webhook '.$id);
 return 'SRC-LINE-'.substr(hash('sha256',$id),0,26);
}
$db=connectFarmDatabase();
@unlink('/tmp/order-push.log');
$order=notifyWebhook('notify-order','我要2箱6kg的菠菜和1袋1kg玉米筍');
notifyWebhook('notify-order','我要2箱6kg的菠菜和1袋1kg玉米筍');
// 「菜單」「價目表」改回價目表圖片（tests/line-price-list.php），這裡只測其他非訂購訊息
foreach (['訂購須知','測試','查詢訂單','服務店面','你好'] as $i=>$text) notifyWebhook('notify-no-'.$i,$text);
checkNotify((int)$db->query("SELECT COUNT(*) FROM line_order_acknowledgements WHERE source_id='$order'")->fetchColumn()===1,'訂購回覆事件去重');
$replies=file_get_contents('/tmp/line-reply-calls.log');
checkNotify(substr_count($replies,'notify-notify-order')===1,'實際訂購回覆只發一次');
checkNotify(!str_contains($replies,'notify-notify-no-'),'選單與非訂購不回覆');
checkNotify(!str_contains($db->query('SELECT encrypted_user FROM line_delivery_targets LIMIT 1')->fetchColumn(),'U111111'),'收件 ID 加密保存');
[$code,$state,$raw]=notifyRequest();checkNotify(!str_contains($raw,'U111111')&&!str_contains($raw,'encrypted_user'),'state 不曝露收件資料');
$payload=['action'=>'reserve','source'=>$order,'customer_id'=>'C01','sku'=>'SKU-017','quantity'=>999999,'date'=>(new DateTimeImmutable('tomorrow'))->format('Y-m-d')];
[$code]=notifyRequest($payload);checkNotify($code===422&&!is_file('/tmp/order-push.log'),'預留失敗不推送');
$payload['quantity']=1;
file_put_contents('/tmp/order-push-mode','fail');
[$code,$state]=notifyRequest($payload);checkNotify($code===200,'推送失敗不影響預留成功');
$n=orderNotifyState($db)[$order];checkNotify($n['status']==='failed'&&preg_match('/^C01-\d{6}-\d{2,}$/',$n['public_number']),'失敗可見且編號持久化');
file_put_contents('/tmp/order-push-mode','accepted');
[$code]=notifyRequest(['action'=>'retry-order-notification','source'=>$order]);
checkNotify($code===200&&orderNotifyState($db)[$order]['status']==='sent','409 已接受視為成功');
$before=file('/tmp/order-push.log');
notifyRequest($payload);notifyRequest(['action'=>'retry-order-notification','source'=>$order]);
checkNotify(count(file('/tmp/order-push.log'))===count($before),'重複預留與重試不重發');
if (getenv('OO_FARM_ACCOUNTING_ENABLED') === '1') {
 $locked=$db->prepare('SELECT COUNT(*) FROM acc_order_price_sets WHERE order_id=?');
 $locked->execute(['ORD-'.$order]);
 checkNotify((int)$locked->fetchColumn()===1,'啟用帳務時通知重試與重送只保留一個價格快照');
}
$a=json_decode($before[0],true);$b=json_decode($before[1],true);checkNotify($a['key']===$b['key'],'失敗重送沿用 retry key');
checkNotify(orderNotifyState($db)[$order]['public_number']===$n['public_number'],'重試保持編號');
$db->prepare("UPDATE orders SET status='cancelled' WHERE source_id=?")->execute([$order]);
unlink('/tmp/order-push-mode');

// Legacy hash-only source: reservation succeeds, operator sees why delivery cannot happen.
$legacy='SRC-LINE-'.substr(hash('sha256','notify-legacy'),0,26);
// 收件時間用台北時間（和 webhook 一樣），訂單編號的日期＝接單日。
$db->prepare("INSERT INTO line_inbox (message_id,source_id,sender_code,raw_text,received_at) VALUES ('notify-legacy',?,'oldhashonly','菠菜 1 箱',?)")
    ->execute([$legacy,(new DateTimeImmutable('now',new DateTimeZone('Asia/Taipei')))->format('Y-m-d H:i:s')]);
$payload['source']=$legacy;
[$code,$state]=notifyRequest($payload);
$nLegacy=orderNotifyState($db)[$legacy];
checkNotify($code===200&&$nLegacy['status']==='failed'&&str_contains($nLegacy['error_text'],'沒有可用的 LINE 收件資料'),'歷史無 userId 不妨礙預留並清楚提示');
checkNotify($nLegacy['public_number']!==$n['public_number'],'不同訂單外部編號不重複');
$db->prepare("UPDATE order_notifications SET first_attempt=DATE_SUB(NOW(),INTERVAL 25 HOUR) WHERE source_id=?")->execute([$legacy]);
$before=count(file('/tmp/order-push.log'));
notifyRequest(['action'=>'retry-order-notification','source'=>$legacy]);
checkNotify(count(file('/tmp/order-push.log'))===$before&&str_contains(orderNotifyState($db)[$legacy]['error_text'],'期限已過'),'過期 retry key 不冒險重發');
$db->prepare("UPDATE orders SET status='cancelled' WHERE source_id=?")->execute([$legacy]);

$success=notifyWebhook('notify-success','菠菜 1 箱');
$payload['source']=$success;
[$code]=notifyRequest($payload);
checkNotify($code===200&&orderNotifyState($db)[$success]['status']==='sent','LINE 200 確認推送成功');
// A usable delivery target must also be blocked after the retry window.
$db->prepare("UPDATE order_notifications SET status='failed', first_attempt=DATE_SUB(NOW(),INTERVAL 25 HOUR)
    WHERE source_id=?")->execute([$success]);
$pushCount=count(file('/tmp/order-push.log'));
notifyRequest(['action'=>'retry-order-notification','source'=>$success]);
checkNotify(count(file('/tmp/order-push.log'))===$pushCount
    && str_contains(orderNotifyState($db)[$success]['error_text'],'期限已過'), '收件資料有效仍禁止重送過期 retry key');
$db->prepare("UPDATE orders SET status='cancelled' WHERE source_id=?")->execute([$success]);

// 舊格式通知編號（改號前產生的）：重新排入時改用訂單編號，舊號留在對照表、用舊號查得到；other customers have their own sequence.
$db->prepare("UPDATE order_notifications SET public_number='20261216-099' WHERE source_id=?")->execute([$legacy]);
$db->beginTransaction(); orderNotifyQueue($db,$legacy); $db->commit();
checkNotify(orderNotifyState($db)[$legacy]['public_number']===$nLegacy['public_number'],'舊格式通知編號改成訂單編號');
checkNotify((orderNumberLookup($db,'20261216-099')['order_no'] ?? null)===$nLegacy['public_number'],'舊格式編號仍可查到同一張單');
$q=$db->prepare('SELECT order_no FROM orders WHERE source_id=?');$q->execute([$legacy]);
checkNotify($q->fetchColumn()===$nLegacy['public_number'],'通知編號與 orders.order_no 一致');
$day=(new DateTimeImmutable('now',new DateTimeZone('Asia/Taipei')))->format('ymd');
$seq=(int)substr($n['public_number'],strrpos($n['public_number'],'-')+1);
checkNotify($nLegacy['public_number']==='C01-'.$day.'-'.str_pad((string)($seq+1),2,'0',STR_PAD_LEFT),'同客戶同日流水號遞增');
$other=notifyWebhook('notify-other-customer','菠菜 1 箱');
$payload['source']=$other; $payload['customer_id']='C70';
[$code]=notifyRequest($payload);
checkNotify($code===200&&orderNotifyState($db)[$other]['public_number']==='C70-'.$day.'-01','不同客戶每日獨立從01開始');
$db->prepare("UPDATE orders SET status='cancelled' WHERE source_id=?")->execute([$other]);
