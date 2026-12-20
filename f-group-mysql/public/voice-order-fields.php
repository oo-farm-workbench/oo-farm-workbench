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

const VOICE_NUMBER = '(?:\d+(?:\.\d+)?|[零〇一二兩三四五六七八九十百千]+(?:點[零〇一二兩三四五六七八九]+)?)';

/**
 * 逐字稿裡出現的品名；較長的品名優先（「葡萄柚」不會同時算成「葡萄」，「地瓜葉」不會算成「地瓜」）。
 */
function voiceProductNames(string $text, array $products): array {
    $names = array_values(array_unique(array_column(array_values(array_filter($products,
        fn($p) => str_contains($text, $p['name']))), 'name')));
    usort($names, fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
    $found = [];
    foreach ($names as $name) {
        if (!str_contains($text, $name)) continue;
        $found[] = $name;
        $text = str_replace($name, '＃', $text);
    }
    return $found;
}

/**
 * 一段文字裡的單一品項：品名＋包裝規格＋數量（多個品名時商品與數量留空）。
 */
function extractVoiceItem(string $text, array $products): array {
    $names = voiceProductNames($text, $products);
    $number = VOICE_NUMBER;
    $kg = '(?:kg|公斤)';
    $scalePattern = '/每\s*(箱|袋)\s*(' . $number . ')\s*' . $kg
        . '|(' . $number . ')\s*' . $kg . '\s*(?:[／\/]\s*(箱|袋)|裝)/iu';
    // 「一箱高麗菜3kg」「高麗菜五公斤」：只提到一個品名、一個公斤數，且剛好是該品名某個包裝規格時，當成包裝規格。
    if (!preg_match($scalePattern, $text)) {
        $namedFixed = array_values(array_filter($products, fn($p) => in_array($p['name'], $names, true)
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
    $named = array_values(array_filter($products, fn($p) => in_array($p['name'], $names, true)));
    if (count($names) === 1 && $specKg !== null) {
        $named = array_values(array_filter($named, fn($p) => $p['conversion_mode'] === 'fixed'
            && (float)$p['kg_per_unit'] === $specKg && (!$specUnit || $p['source_unit'] === $specUnit)));
    }
    $product = count($named) === 1 && count($scales) <= 1 ? $named[0] : null;
    // 同一品名有多種包裝規格、訊息沒寫規格（「高麗菜5箱」）：數量單位只對得上其中一種就用它；
    // 否則不猜，商品留空並列出候選規格，數量照樣帶出。
    $candidates = [];
    if (!$product && count($names) === 1 && count($named) > 1 && count($scales) === 0) {
        $unitNames = array_keys(array_filter($amounts, fn($list) => count($list) === 1));
        $byUnit = array_values(array_filter($named, fn($p) => count($unitNames) === 1 && $p['source_unit'] === $unitNames[0]));
        if (count($byUnit) === 1) $product = $byUnit[0];
        else $candidates = $byUnit ?: $named;
        // 「高麗菜大箱」「小袋的」：客戶自己說了大／小，從候選裡挑公斤數最大／最小的那一種
        if (!$product && preg_match('/([大小])\s*(?:箱|袋|包|份|的|裝)/u', $text, $size)) {
            $sized = array_values(array_filter($candidates, fn($p) => (float)($p['kg_per_unit'] ?? 0) > 0));
            usort($sized, fn($a, $b) => (float)$a['kg_per_unit'] <=> (float)$b['kg_per_unit']);
            $pick = $size[1] === '大' ? end($sized) : reset($sized);
            $sizes = array_map(fn($p) => (float)$p['kg_per_unit'], $sized);
            if ($pick && count($sized) === count($candidates) && count(array_unique($sizes)) === count($sizes)) {
                $product = $pick;
                $candidates = [];
            }
        }
    }
    // 只有「品名＋數字」沒寫單位（「高麗菜 3」「地瓜葉2」「洋蔥兩個」「兩顆高麗菜」）：數量照樣帶出，單位當成主檔包裝單位並標記待確認。
    $looseQuantity = $looseWord = null;
    if (!$amounts && count($names) === 1 && count($scales) === 0) {
        $name = preg_quote($names[0], '/');
        $word = '(個|顆|份|件|盒|把|粒|顆的)?';
        $stop = '(?![\d.／\/:：月日號點時年-]|\s*(?:箱|袋|kg|公斤|斤|克|g|元|塊|號|月|日))';
        if (preg_match('/' . $name . '\s*(?:[大小]\s*(?:箱|袋|包|份|的|裝)\s*)?[:：]?\s*(' . $number . ')\s*' . $word . $stop . '/iu', $text, $loose)
            || preg_match('/(?<![\d.\/／])(' . $number . ')\s*(個|顆|份|件|盒|把|粒)\s*(?:的)?\s*' . $name . '/iu', $text, $loose)) {
            $value = voiceNumber($loose[1]);
            if ($value !== null && $value >= 1 && $value <= 9999 && abs($value - round($value)) < .00000001) {
                $looseQuantity = $value;
                $looseWord = $loose[2] ?? '';
            }
        }
    }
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
        if ($quantity === null && $looseQuantity !== null) {
            $units = array_unique(array_column($product ? [$product] : $candidates, 'source_unit'));
            $quantity = $looseQuantity;
            $unit = count($units) === 1 ? reset($units) : null;
        }
    }
    return ['product' => $product, 'quantity' => $quantity, 'unit' => $unit, 'weight' => $weight,
        'names' => $names, 'text' => $text, 'candidates' => $product ? [] : $candidates,
        'unit_word' => $quantity !== null && $quantity === $looseQuantity && !$amounts ? $looseWord : null];
}

function voiceLine(array $item): array {
    $product = $item['product'];
    return ['sku_id' => $product['sku_id'] ?? null, 'name' => $product['name'] ?? ($item['names'][0] ?? null),
        'quantity' => $item['quantity'], 'source_unit' => $item['unit'], 'weight_kg' => $item['weight'],
        'product_unit' => $product['source_unit'] ?? null,
        'unit_guessed' => $item['unit_word'] ?? null,
        'actual_weight' => ($product['conversion_mode'] ?? '') === 'actual_weight',
        'candidates' => array_map(fn($p) => ['sku_id' => $p['sku_id'], 'specification' => $p['specification'] ?? null,
            'source_unit' => $p['source_unit'], 'kg_per_unit' => isset($p['kg_per_unit']) ? (float)$p['kg_per_unit'] : null],
            $item['candidates'] ?? [])];
}

/**
 * 客戶回覆規格的短訊息（工作台問過「要哪種規格」之後）：「10公斤」「5kg的」「大箱」「都要小的」「2」「第1種」。
 * 回傳 ['kg'=>5.0]｜['size'=>'large'|'small']｜['number'=>2]，不是規格回覆回 null。
 */
function voiceSpecReply(string $text): ?array {
    $t = preg_replace('/[\s，,。.!！~～、]+$/u', '', trim(mb_convert_kana($text, 'as'))) ?? '';
    $t = preg_replace('/\s+/u', '', $t) ?? '';
    $t = preg_replace('/^(?:那|我|那我)?(?:要|選|就|改|改成|換成|用)?/u', '', $t) ?? '';
    $t = preg_replace('/(?:的|那種|那個|那款|規格|就好|好了|謝謝|喔|哦|唷)+$/u', '', $t) ?? '';
    if ($t === '' || mb_strlen($t) > 10) return null;
    if (preg_match('/^(\d+(?:\.\d+)?|[一二兩三四五六七八九十]+)\s*(?:kg|公斤)(?:裝|箱|袋|包)?$/iu', $t, $m)) {
        $kg = voiceNumber($m[1]);
        return $kg !== null && $kg > 0 ? ['kg' => $kg] : null;
    }
    if (preg_match('/^(?:都要|全部要|全部|都)?([大小])(?:箱|袋|包|份|裝)?$/u', $t, $m)) return ['size' => $m[1] === '大' ? 'large' : 'small'];
    if (preg_match('/^(?:第|選項)?([1-9]|[一二兩三四五六七八九])(?:號|種|項)?$/u', $t, $m)) {
        $n = voiceNumber($m[1]);
        return $n !== null ? ['number' => (int)$n] : null;
    }
    return null;
}

/** 沒寫包裝單位的數量：「訊息只寫 3（沒寫單位），先當作 3 箱」。 */
function voiceGuessNote(array $line): string {
    $n = rtrim(rtrim(number_format((float)$line['quantity'], 3, '.', ''), '0'), '.');
    return '訊息只寫「' . $n . ($line['unit_guessed'] ?? '') . '」沒寫包裝單位，' . ($line['source_unit'] ? '先當作 ' . $n . ' ' . $line['source_unit'] : '請確認數量單位');
}

/** 核對提示：「第1項（高麗菜）有 5 kg／箱、3 kg／箱 兩種規格，請選規格」。 */
function voiceCandidateNote(array $line): string {
    $specs = array_map(fn($c) => $c['specification'] ?: ($c['kg_per_unit'] ? $c['kg_per_unit'] . ' kg／' . $c['source_unit'] : $c['sku_id']),
        $line['candidates'] ?? []);
    return $specs ? '選包裝規格（' . implode('、', $specs) . '）' : '確認商品與包裝規格';
}

/**
 * 多品項：用「和、跟、還有、以及、、、，、換行」等切段，每段各自擷取品名＋包裝規格＋數量。
 * 只有數量、沒有品名的片段（「菠菜，兩箱」）併到前一個還沒聽到數量的品項；同一商品出現兩次就合併數量。
 */
function extractVoiceLines(string $text, array $products): array {
    $parts = preg_split('/還有|以及|另外|再來|加上|和|跟|[、，,；;。！!？?\n\r]/u', $text);
    $amountPattern = '/' . VOICE_NUMBER . '\s*(?:箱|袋|kg|公斤)/iu';
    $segments = [];
    $carry = '';
    foreach ($parts as $part) {
        $part = trim($part);
        if ($part === '') continue;
        $hasAmount = (bool)preg_match($amountPattern, $part);
        if (voiceProductNames($part, $products)) {
            $segments[] = ['text' => $carry . $part, 'amount' => $hasAmount || $carry !== ''];
            $carry = '';
        } elseif ($hasAmount) {
            $last = array_key_last($segments);
            if ($last !== null && !$segments[$last]['amount']) {
                $segments[$last]['text'] .= ' ' . $part;
                $segments[$last]['amount'] = true;
            } else {
                $carry .= $part . ' ';
            }
        }
    }
    $lines = [];
    foreach ($segments as $segment) {
        $line = voiceLine(extractVoiceItem($segment['text'], $products));
        foreach ($lines as &$existing) {
            if ($line['sku_id'] && $existing['sku_id'] === $line['sku_id'] && $existing['source_unit'] === $line['source_unit']
                && $existing['quantity'] !== null && $line['quantity'] !== null) {
                $existing['quantity'] += $line['quantity'];
                if ($existing['weight_kg'] !== null && $line['weight_kg'] !== null) $existing['weight_kg'] += $line['weight_kg'];
                continue 2;
            }
        }
        unset($existing);
        $lines[] = $line;
    }
    return $lines;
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

    $number = VOICE_NUMBER;
    $item = extractVoiceItem($text, $products);
    ['product' => $product, 'quantity' => $quantity, 'unit' => $unit, 'weight' => $weight, 'names' => $names] = $item;
    $date = extractVoiceDate($text, $number, $callDate);
    $notes = [];
    if (!$customer) $notes[] = '確認客戶代碼或店名' . ($customerCandidates
        ? '（可能是：' . implode('、', array_map(fn($row) => $row['customer_id'] . ' ' . $row['name'], $customerCandidates)) . '）' : '');
    if (count($names) > 1) {
        // 多品項：逐項擷取，舊的單一欄位維持空白，明細放在 lines。
        $lines = extractVoiceLines($text, $products);
        $notes[] = '聽到多個品項，請逐項核對';
        foreach ($lines as $index => $line) {
            $label = '第' . ($index + 1) . '項' . ($line['name'] ? '（' . $line['name'] . '）' : '');
            if ($line['unit_guessed'] !== null) $notes[] = $label . voiceGuessNote($line);
            if (!$line['sku_id']) $notes[] = $label . voiceCandidateNote($line);
            elseif (!$line['quantity'] || $line['source_unit'] !== $line['product_unit']) $notes[] = $label . '確認數量與單位';
            elseif ($line['actual_weight'] && !$line['weight_kg']) $notes[] = $label . '確認實秤公斤數';
        }
    } else {
        $single = voiceLine($item);
        if ($single['unit_guessed'] !== null) $notes[] = voiceGuessNote($single);
        if (!$product) $notes[] = ($single['candidates'] ? ($single['name'] ?? '') : '') . voiceCandidateNote($single);
        if (!$quantity || ($product && $unit !== $product['source_unit'])
            || (!$product && $single['candidates'] && array_diff(array_column($single['candidates'], 'source_unit'), [$unit])))
            $notes[] = '確認訂購數量與單位';
        if ($product && $product['conversion_mode'] === 'actual_weight' && !$weight) $notes[] = '確認實秤公斤數';
        $lines = $product || $quantity || $single['candidates'] ? [$single] : [];
    }
    if (!$date) $notes[] = '確認交貨日期';
    return [
        'customer_id'=>$customer, 'sku_id'=>$product['sku_id'] ?? null, 'quantity'=>$quantity, 'source_unit'=>$unit,
        'weight_kg'=>$weight, 'delivery_date'=>$date, 'customer_candidates'=>array_column($customerCandidates, 'customer_id'),
        'lines'=>array_map(fn($line) => array_filter(array_intersect_key($line,
            array_flip(['sku_id', 'name', 'quantity', 'source_unit', 'weight_kg', 'candidates', 'unit_guessed'])),
            fn($value, $key) => ($key !== 'candidates' || $value) && ($key !== 'unit_guessed' || $value !== null), ARRAY_FILTER_USE_BOTH), $lines),
        'review_note'=>$notes ? '待人工核對：' . implode('、', $notes) . '。' : '已擷取主要欄位，請對照逐字稿確認。',
    ];
}
