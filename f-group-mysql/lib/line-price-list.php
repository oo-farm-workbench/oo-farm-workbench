<?php
declare(strict_types=1);
// LINE 價目表：客戶按圖文選單「價目表」（或自己打「價目表」「菜單」…）時，bot 用 reply（免額度）回價目表圖片＋一行說明。
// 換新圖：把新檔放 public/，改下面兩個檔名（檔名帶日期＝cache-busting，LINE 與 Cloudflare 會快取舊網址）。
// LINE 規定：https、JPEG/PNG，originalContentUrl ≤ 10 MB、previewImageUrl ≤ 1 MB。
require_once __DIR__ . '/line-customer.php';

const LINE_PRICE_LIST_IMAGE = 'line-price-list-20261220.jpg';
const LINE_PRICE_LIST_PREVIEW = 'line-price-list-20261220-preview.jpg';
const LINE_PRICE_LIST_TEXT = '這是最新的蔬果供貨價目表（新台幣示範價）。要訂購請直接傳品項、規格、數量和希望到貨日。';

/** 整句是在要價目表（圖文選單送出的「價目表」、或「請給我菜單」這類短句）才回；句子裡有訂單內容的不算。 */
function linePriceListRequest(string $text): bool {
    $t = preg_replace('/[\s\p{P}\p{S}]+/u', '', $text) ?? '';
    if ($t === '' || mb_strlen($t, 'UTF-8') > 16) return false;
    return (bool)preg_match('/^(請|麻煩)?(有沒有|有)?(給我|給|提供|傳|想看|看|查看|查詢|我要|要)?(一下)?(最新|目前|今天)?(的)?'
        . '(價目表|價格表|價目|價錢表|報價單|菜單|蔬果菜單|供貨菜單|蔬果供貨菜單)(一下)?(嗎|呢|喔|哦)?$/u', $t);
}

/** 圖片網址的網域：OO_FARM_PUBLIC_BASE_URL（例如 https://line-bot.nycu.site），沒設就用這次請求的 Host（一律 https）。 */
function linePriceListBaseUrl(): ?string {
    $base = trim((string)getenv('OO_FARM_PUBLIC_BASE_URL'));
    if ($base !== '') return rtrim($base, '/');
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    if (!preg_match('/^[A-Za-z0-9.-]+(:\d{1,5})?$/D', $host)) return null;
    return 'https://' . $host;
}

function linePriceListMessages(): array {
    $base = linePriceListBaseUrl();
    if ($base === null) return [];
    return [
        ['type' => 'image', 'originalContentUrl' => $base . '/' . LINE_PRICE_LIST_IMAGE,
            'previewImageUrl' => $base . '/' . LINE_PRICE_LIST_PREVIEW],
        ['type' => 'text', 'text' => LINE_PRICE_LIST_TEXT],
    ];
}
