<?php
declare(strict_types=1);
/**
 * LINE 語音訂購：轉寫完成後「不主動推播」任何辨識內容（yy 2026-12-20：語音不用推播，每則 push 都吃推播額度）。
 * 文字訂單在 webhook 當下用 reply（免額度）回辨識內容；語音要等 worker 轉寫完，replyToken 多半已過期，只能 push，所以不回。
 * 這裡只做一件事：聽得出商品＋數量的訂購語音，在 line_order_acknowledgements 記一筆（不送任何訊息），
 * 讓客戶之後回「確認」時，lib/order-drafts.php orderDraftConfirm 能對應到這則語音，覆核卡顯示「客戶已確認」。
 * - 寒暄、聽不清楚的語音不記；已建單、沒有 LINE 帳號（電話錄音 CLI、示範單）不記。
 * - 預留後推訂單編號照舊（lib/order-notify.php orderNotifyQueue，語音和文字一致）。
 */
require_once __DIR__ . '/order-notify.php';
require_once __DIR__ . '/order-drafts.php';

/** 語音逐字稿是否為訂購內容（語音規則「菠菜，六公斤裝，兩箱」或文字訂單同一套 isOrderText 任一成立）。 */
function voiceOrderHeard(PDO $db, string $transcript, string $receivedAt): bool {
    $products = $db->query('SELECT sku_id, name, specification, source_unit, conversion_mode, kg_per_unit FROM products')->fetchAll();
    $customers = $db->query('SELECT customer_id, display_name FROM customers')->fetchAll();
    $fields = extractVoiceOrder($transcript, new DateTimeImmutable(substr($receivedAt, 0, 10)), $customers, $products);
    $heard = (bool)array_filter($fields['lines'] ?? [], fn($l) => (!empty($l['sku_id']) || !empty($l['candidates'])) && ($l['quantity'] ?? 0) > 0);
    return $heard || isOrderText($db, $transcript);
}

/**
 * worker 轉寫完成（草稿已 commit）後呼叫。不送任何 LINE 訊息。
 * 回傳 'marked'（之後回「確認」可對應）／'skipped'。不在交易內呼叫（orderNotifyReady 可能要建表）。
 */
function voiceOrderAck(PDO $db, string $source): string {
    if (!preg_match('/^SRC-PHONE-[a-f0-9]{24}$/D', $source)) return 'skipped';
    orderNotifyReady($db, true);
    $q = $db->prepare("SELECT sender_code, received_at, status FROM line_audio_jobs WHERE source_id = ?");
    $q->execute([$source]);
    $job = $q->fetch();
    if (!$job || $job['status'] !== 'done' || !$job['sender_code']) return 'skipped';
    $q = $db->prepare('SELECT raw_text FROM phone_inbox WHERE source_id = ?');
    $q->execute([$source]);
    $transcript = $q->fetchColumn();
    if (!is_string($transcript) || trim($transcript) === '') return 'skipped';
    $q = $db->prepare('SELECT 1 FROM orders WHERE source_id = ?');
    $q->execute([$source]);
    if ($q->fetchColumn()) return 'skipped';
    if (!voiceOrderHeard($db, $transcript, (string)$job['received_at'])) return 'skipped';
    $claim = $db->prepare('INSERT IGNORE INTO line_order_acknowledgements VALUES (?)');
    $claim->execute([$source]);
    return $claim->rowCount() === 1 ? 'marked' : 'skipped';
}
