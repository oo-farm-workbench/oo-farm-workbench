<?php
declare(strict_types=1);

function voiceNumber(string $value): ?float {
    if (is_numeric($value)) return (float)$value;
    $digits = ['零'=>0, '〇'=>0, '一'=>1, '二'=>2, '兩'=>2, '三'=>3, '四'=>4, '五'=>5, '六'=>6, '七'=>7, '八'=>8, '九'=>9];
    $places = ['十'=>10, '百'=>100, '千'=>1000];
    $parts = explode('點', $value, 2);
    $number = 0;
    $digit = null;
    foreach (mb_str_split($parts[0]) as $char) {
        if (isset($digits[$char])) {
            $digit = ($digit ?? 0) * 10 + $digits[$char];
        } elseif (isset($places[$char])) {
            $number += ($digit ?: 1) * $places[$char];
            $digit = null;
        } else {
            return null;
        }
    }
    $number += $digit ?? 0;
    if (isset($parts[1])) {
        $decimal = '';
        foreach (mb_str_split($parts[1]) as $char) {
            if (!isset($digits[$char])) return null;
            $decimal .= (string)$digits[$char];
        }
        $number += (float)('0.' . $decimal);
    }
    return (float)$number;
}

function extractVoiceDate(string $text, string $number, DateTimeImmutable $callDate): ?string {
    $dates = [];
    preg_match_all('/(?:(20\d{2}|[二零〇一兩三四五六七八九]{4})(?:年|[-\/]))?(' . $number . ')(?:月|[-\/])('
        . $number . ')(?:日|號|(?=[,，。\s]|$))/u', $text, $absolute, PREG_SET_ORDER);
    foreach ($absolute as [, $year, $month, $day]) {
        $y = (int)($year === '' ? $callDate->format('Y') : voiceNumber($year));
        $m = (int)voiceNumber($month);
        $d = (int)voiceNumber($day);
        if (!checkdate($m, $d, $y)) continue;
        // A date mentioned only by month and day may be next January.
        if ($year === '' && $m === 1 && $callDate->format('n') === '12') $y++;
        $dates[] = sprintf('%04d-%02d-%02d', $y, $m, $d);
    }
    if (str_contains($text, '大後天')) {
        $dates[] = $callDate->modify('+3 days')->format('Y-m-d');
        $text = str_replace('大後天', '', $text);
    }
    foreach (['今天'=>0, '明天'=>1, '後天'=>2] as $word => $offset) {
        if (str_contains($text, $word)) $dates[] = $callDate->modify("+$offset day")->format('Y-m-d');
    }
    $dates = array_values(array_unique(array_filter($dates, fn($date) => $date >= $callDate->format('Y-m-d'))));
    return count($dates) === 1 ? $dates[0] : null;
}

require_once dirname(__DIR__) . '/lib/fax-master-match.php';

/**
 * 逐字稿沒有完整店名時，用傳真同一套模糊相似度（共同前綴／bigram）找客戶候選，只寫進核對提示，不自動選客戶。
 * 逐字稿是整段話，所以拿和店名等長的片段逐一比對，取最高分；門檻 0.7（至少前兩字相同或高度重疊）。
 */
function voiceCustomerCandidates(string $text, array $customers, int $limit = 3): array {
    $chars = mb_str_split(faxMatchText($text), 1, 'UTF-8');
    $found = [];
    foreach ($customers as $order => $customer) {
        $name = faxMatchText(preg_replace('/[（(]虛構[）)]$/u', '', $customer['display_name']));
        $length = mb_strlen($name, 'UTF-8');
        if ($length < 3) continue;
        $best = 0.0;
        for ($start = 0; $start + $length <= count($chars); $start++) {
            $best = max($best, faxNameSimilarity(implode('', array_slice($chars, $start, $length)), $name));
        }
        if ($best >= 0.7) {
            $found[] = ['score' => $best, 'order' => $order, 'customer_id' => $customer['customer_id'],
                'name' => preg_replace('/[（(]虛構[）)]$/u', '', $customer['display_name'])];
        }
    }
    usort($found, fn($a, $b) => [$b['score'], $a['order']] <=> [$a['score'], $b['order']]);
    return array_slice($found, 0, $limit);
}

function extractVoiceOrder(string $transcript, DateTimeImmutable $callDate, array $customers, array $products): array {
    $text = strtr(mb_convert_kana($transcript, 'as'), [
        '两'=>'兩','号'=>'號','后'=>'後','点'=>'點','装'=>'裝','单'=>'單','丽'=>'麗','萝'=>'蘿','卜'=>'蔔',
        '蒸饭'=>'蒸飯','雾'=>'霧','马铃薯'=>'馬鈴薯','凤梨'=>'鳳梨','芦花'=>'蘆花','黄瓜'=>'黃瓜',
        '龙果'=>'龍果','青葱'=>'青蔥','柠檬'=>'檸檬','包心菜'=>'高麗菜',
        // 語音辨識常見的高麗菜誤字
        '搞理菜'=>'高麗菜','高利菜'=>'高麗菜','高力菜'=>'高麗菜','告麗菜'=>'高麗菜','高丽菜'=>'高麗菜',
    ]);
    $customerIds = [];
    $customerText = preg_replace_callback('/(?<![A-Za-z0-9])C\s*([零〇一二兩三四五六七八九十百千]+)/iu',
        fn($match) => 'C' . str_pad((string)(int)voiceNumber($match[1]), 2, '0', STR_PAD_LEFT), $text);
    $customerText = preg_replace('/(\bC)\s+(?=\d)/iu', '$1', $customerText);
    foreach ($customers as $customer) {
        $id = $customer['customer_id'];
        $name = preg_replace('/[（(]虛構[）)]$/u', '', $customer['display_name']);
        if (preg_match('/(?<![A-Z0-9])' . preg_quote($id, '/') . '(?![A-Z0-9])/i', $customerText)
            || ($name && str_contains($text, $name))) $customerIds[] = $id;
    }
    $customer = count($customerIds) === 1 ? $customerIds[0] : null;
    $customerCandidates = $customerIds ? [] : voiceCustomerCandidates($text, $customers);

    $number = '(?:\d+(?:\.\d+)?|[零〇一二兩三四五六七八九十百千]+(?:點[零〇一二兩三四五六七八九]+)?)';
    $kg = '(?:kg|公斤)';
    $scalePattern = '/每\s*(箱|袋)\s*(' . $number . ')\s*' . $kg
        . '|(' . $number . ')\s*' . $kg . '\s*(?:[／\/]\s*(箱|袋)|裝)/iu';
    // 「一箱高麗菜3kg」「高麗菜五公斤」：只提到一個品名、一個公斤數，且剛好是該品名某個包裝規格時，當成包裝規格。
    if (!preg_match($scalePattern, $text)) {
        $namedFixed = array_values(array_filter($products, fn($p) => str_contains($text, $p['name'])
            && $p['conversion_mode'] === 'fixed' && (float)$p['kg_per_unit'] > 0));
        $kgPattern = '/(' . $number . ')\s*' . $kg . '(?!\s*(?:裝|[／\/]))/iu';
        if (count(array_unique(array_column($namedFixed, 'name'))) === 1
                && preg_match_all($kgPattern, $text, $looseKg) === 1) {
            $kgValue = voiceNumber($looseKg[1][0]);
            $sizes = array_map(fn($p) => (float)$p['kg_per_unit'], $namedFixed);
            if ($kgValue !== null && in_array($kgValue, $sizes, true)) {
                $text = preg_replace($kgPattern, '$0裝', $text, 1);
            }
        }
    }
    preg_match_all($scalePattern, $text, $scales, PREG_SET_ORDER | PREG_UNMATCHED_AS_NULL);
    $specKg = count($scales) === 1 ? voiceNumber($scales[0][2] ?? $scales[0][3]) : null;
    $specUnit = count($scales) === 1 ? ($scales[0][1] ?? $scales[0][4]) : null;
    $quantityText = preg_replace($scalePattern, ' ', $text);
    preg_match_all('/(' . $number . ')\s*(箱|袋|' . $kg . ')/iu', $quantityText, $quantities, PREG_SET_ORDER);
    $amounts = [];
    foreach ($quantities as [, $rawQuantity, $rawUnit]) {
        if (preg_match('/^[一二兩三四五六七八九]{2,}$/u', $rawQuantity)) continue;
        $quantity = voiceNumber($rawQuantity);
        if ($quantity < .001 || $quantity > 999999 || abs($quantity - round($quantity, 3)) > .00000001) continue;
        $unit = in_array($rawUnit, ['箱', '袋'], true) ? $rawUnit : '公斤';
        $amounts[$unit][] = $quantity;
    }

    // Match the catalog; avoid choosing between two pack sizes or multiple products.
    $named = array_values(array_filter($products, fn($p) => str_contains($text, $p['name'])));
    $names = array_unique(array_column($named, 'name'));
    if (count($names) === 1 && $specKg !== null) {
        $named = array_values(array_filter($named, fn($p) => $p['conversion_mode'] === 'fixed'
            && (float)$p['kg_per_unit'] === $specKg && (!$specUnit || $p['source_unit'] === $specUnit)));
    }
    $product = count($named) === 1 && count($scales) <= 1 ? $named[0] : null;
    $quantity = $unit = $weight = null;
    if (count($names) <= 1) {
        $wanted = $product['source_unit'] ?? null;
        if ($wanted && count($amounts[$wanted] ?? []) === 1) {
            $quantity = $amounts[$wanted][0];
            $unit = $wanted;
        } elseif (count($amounts) === 1 && count(reset($amounts)) === 1) {
            $unit = array_key_first($amounts);
            $quantity = $amounts[$unit][0];
        }
        if ($product && $product['conversion_mode'] === 'actual_weight' && count($amounts['公斤'] ?? []) === 1) {
            $weight = $amounts['公斤'][0];
        }
    }
    $date = extractVoiceDate($text, $number, $callDate);
    $notes = [];
    if (!$customer) $notes[] = '確認客戶代碼或店名' . ($customerCandidates
        ? '（可能是：' . implode('、', array_map(fn($row) => $row['customer_id'] . ' ' . $row['name'], $customerCandidates)) . '）' : '');
    if (count($names) > 1) $notes[] = '聽到多個品項，請逐項核對';
    elseif (!$product) $notes[] = '確認商品與包裝規格';
    if (!$quantity || ($product && $unit !== $product['source_unit'])) $notes[] = '確認訂購數量與單位';
    if ($product && $product['conversion_mode'] === 'actual_weight' && !$weight) $notes[] = '確認實秤公斤數';
    if (!$date) $notes[] = '確認交貨日期';
    return [
        'customer_id'=>$customer, 'sku_id'=>$product['sku_id'] ?? null, 'quantity'=>$quantity, 'source_unit'=>$unit,
        'weight_kg'=>$weight, 'delivery_date'=>$date, 'customer_candidates'=>array_column($customerCandidates, 'customer_id'),
        'review_note'=>$notes ? '待人工核對：' . implode('、', $notes) . '。' : '已擷取主要欄位，請對照逐字稿確認。',
    ];
}
