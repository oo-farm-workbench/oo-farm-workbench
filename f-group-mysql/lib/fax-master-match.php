<?php
declare(strict_types=1);

const FAX_ORDER_LINE_MAX_MILLI = 999_999_999_999;

function faxMatchText(?string $value): string
{
    $text = mb_convert_kana($value ?? '', 'as', 'UTF-8');
    $text = strtr($text, ['（' => '(', '）' => ')', '／' => '/', '．' => '.']);
    return mb_strtolower((string)preg_replace('/[\p{Z}\s]+/u', '', $text), 'UTF-8');
}

function faxMatchUnit(?string $value): string
{
    return match (faxMatchText($value)) {
        'kg', '公斤', '千克' => '公斤',
        'g', '公克', '克' => '公克',
        default => faxMatchText($value),
    };
}

function faxMatchMilli(mixed $value, int $max = 999_999_000): ?int
{
    if ((!is_int($value) && !is_float($value)) || !is_finite((float)$value) || $value <= 0 || $value > $max / 1000) {
        return null;
    }
    $milli = (int)round($value * 1000);
    return $milli > 0 && abs($value - $milli / 1000) <= 0.00000001 ? $milli : null;
}

function faxMatchPackage(?string $value): array
{
    $text = faxMatchText($value);
    if (preg_match('~^([0-9]+(?:\.[0-9]{1,3})?)(kg|公斤|千克|g|公克|克)(?:/([^/]+))?$~uD', $text, $parts)) {
        $weight = (float)$parts[1];
        if (faxMatchUnit($parts[2]) === '公克') {
            $weight /= 1000;
        }
        $grams = faxMatchMilli($weight);
        if ($grams !== null) {
            return ['label' => $text, 'grams' => $grams, 'unit' => faxMatchUnit($parts[3] ?? null)];
        }
    }
    return ['label' => $text, 'grams' => null, 'unit' => ''];
}

function faxNameCandidates(string $name, array $catalog, string $labelField, bool $includeAliasConflicts = false): array
{
    if ($name === '') {
        return ['matches' => [], 'suggestions' => []];
    }
    $exact = [];
    $aliases = [];
    $suggestions = [];
    foreach ($catalog as $entry) {
        $label = faxMatchText($entry[$labelField]);
        if ($name === $label) {
            $exact[] = $entry;
        } elseif (in_array($name, array_map('faxMatchText', $entry['aliases'] ?? []), true)) {
            $aliases[] = $entry;
        } elseif (mb_strlen($name, 'UTF-8') >= 2 && mb_strlen($label, 'UTF-8') >= 2
            && (str_starts_with($label, $name) || str_starts_with($name, $label))) {
            $suggestions[] = $entry;
        }
    }
    return ['matches' => $includeAliasConflicts ? [...$exact, ...$aliases] : ($exact ?: $aliases), 'suggestions' => array_slice($suggestions, 0, 8)];
}

function faxSourceUncertain(array $issues, array $fields, ?int $line): bool
{
    foreach ($issues as $issue) {
        if (in_array($issue->field, $fields, true) && ($issue->line_number === null || $issue->line_number === $line)) {
            return true;
        }
    }
    return false;
}

function faxMatchCustomer(stdClass $extracted, array $customers): array
{
    $name = faxMatchText($extracted->customer_name);
    $candidates = faxNameCandidates($name, $customers, 'display_name', true);
    $matches = $candidates['matches'];
    $status = match (true) {
        $name === '' => 'missing_customer',
        faxSourceUncertain($extracted->issues, ['customer_name'], null) => 'source_uncertain',
        count($matches) === 1 => 'matched',
        $matches !== [] => 'ambiguous_customer',
        default => 'unknown_customer',
    };
    $choices = array_map(static fn(array $row): array => ['customer_id' => $row['customer_id'], 'display_name' => $row['display_name']],
        $matches ?: $candidates['suggestions']);
    return ['status' => $status, 'customer' => $status === 'matched' ? $choices[0] : null, 'candidates' => $choices];
}

function faxProductChoice(array $row): array
{
    return array_intersect_key($row, array_flip(['sku_id', 'name', 'specification', 'source_unit']));
}

function faxMatchProduct(stdClass $item, array $issues, int $line, array $products): array
{
    $name = faxMatchText($item->product_name);
    $unit = faxMatchUnit($item->unit);
    $package = faxMatchPackage($item->package_spec);
    $candidates = faxNameCandidates($name, $products, 'name');
    $named = $candidates['matches'];
    $packages = [];
    $compatible = [];

    foreach ($named as $candidate) {
        $catalogUnit = faxMatchUnit($candidate['source_unit']);
        $catalogPackage = faxMatchPackage($candidate['specification']);
        $samePackage = $package['label'] === $catalogPackage['label'];
        if ($package['grams'] !== null && $catalogPackage['grams'] !== null) {
            // For a bare weight, the separate order-unit check supplies the package unit.
            $samePackage = $package['grams'] === $catalogPackage['grams']
                && ($package['unit'] === '' || $package['unit'] === $catalogPackage['unit']);
        }
        if (!$samePackage) {
            continue;
        }
        $packages[] = $candidate;
        if ($unit === $catalogUnit) {
            $compatible[] = $candidate;
        }
    }

    $status = match (true) {
        $name === '' => 'missing_product',
        $named === [] => 'unknown_product',
        faxSourceUncertain($issues, ['product_name', 'package_spec', 'unit'], $line) => 'source_uncertain',
        $package['label'] === '' => 'missing_package',
        $unit === '' => 'missing_unit',
        $packages === [] => 'package_conflict',
        $compatible === [] => 'unit_conflict',
        count($compatible) > 1 => 'ambiguous_product',
        default => 'matched',
    };
    $choices = $compatible ?: ($packages ?: ($named ?: $candidates['suggestions']));
    $selected = $status === 'matched' ? $compatible[0] : null;
    $weight = faxMatchWeight($item, $issues, $line, $selected);
    return [
        'line_number' => $line,
        'status' => $status,
        'product' => $selected === null ? null : faxProductChoice($selected),
        'candidates' => array_map('faxProductChoice', $choices),
    ] + $weight;
}

function faxMatchWeight(stdClass $item, array $issues, int $line, ?array $product): array
{
    $actual = faxMatchMilli($item->actual_weight_kg);
    $weight = [
        'weight_status' => 'unmatched_product',
        'required_weight_kg' => null,
        'actual_weight_kg' => $actual === null ? null : number_format($actual / 1000, 3, '.', ''),
    ];
    if ($product === null) {
        return $weight;
    }
    $quantity = faxMatchMilli($item->quantity);
    if ($quantity === null || faxSourceUncertain($issues, ['quantity'], $line)) {
        $weight['weight_status'] = $item->quantity === null ? 'missing_quantity'
            : ($quantity === null ? 'invalid_quantity' : 'source_uncertain');
        return $weight;
    }

    if ($product['conversion_mode'] === 'fixed'
        && in_array($product['source_unit'], ['箱', '袋'], true) && $quantity % 1000 !== 0) {
        $weight['weight_status'] = 'whole_unit_required';
        return $weight;
    }

    $weightUncertain = faxSourceUncertain($issues, ['actual_weight_kg'], $line);
    if ($product['conversion_mode'] === 'actual_weight') {
        if ($actual === null || $weightUncertain) {
            $weight['weight_status'] = $item->actual_weight_kg === null ? 'missing_actual_weight'
                : ($actual === null ? 'invalid_actual_weight' : 'source_uncertain');
            return $weight;
        }
        $required = $actual;
    } else {
        if ($item->actual_weight_kg !== null && ($actual === null || $weightUncertain)) {
            $weight['weight_status'] = $actual === null ? 'invalid_actual_weight' : 'source_uncertain';
            return $weight;
        }
        $factor = faxMatchMilli((float)$product['kg_per_unit'], FAX_ORDER_LINE_MAX_MILLI);
        if ($factor === null || $quantity > intdiv(FAX_ORDER_LINE_MAX_MILLI * 1000 + 499, $factor)) {
            $weight['weight_status'] = 'invalid_conversion';
            return $weight;
        }
        $required = intdiv($quantity * $factor + 500, 1000);
        if ($required === 0) {
            $weight['weight_status'] = 'invalid_conversion';
            return $weight;
        }
        if ($actual !== null && $actual !== $required) {
            $weight['weight_status'] = 'actual_weight_conflict';
            return $weight;
        }
    }
    $weight['weight_status'] = 'verified';
    $weight['required_weight_kg'] = number_format($required / 1000, 3, '.', '');
    return $weight;
}

function faxMatchMasterData(stdClass $extracted, array $customers, array $products): array
{
    $lines = [];
    foreach ($extracted->items as $index => $item) {
        $lines[] = faxMatchProduct($item, $extracted->issues, $index + 1, $products);
    }
    $duplicates = faxRepeatedSku(array_map(static fn(array $line) => $line['product']['sku_id'] ?? '', $lines));
    foreach ($lines as &$line) {
        $line['duplicate_sku'] = isset($duplicates[$line['product']['sku_id'] ?? '']);
    }
    unset($line);
    return ['customer' => faxMatchCustomer($extracted, $customers), 'lines' => $lines];
}

function faxRepeatedSku(array $keys): array
{
    return array_filter(array_count_values($keys), static fn(int $count, string|int $sku): bool => $sku !== '' && $count > 1, ARRAY_FILTER_USE_BOTH);
}

function faxMasterCatalog(PDO $db, bool $lock = false): array
{
    $lockClause = $lock ? ' LOCK IN SHARE MODE' : '';
    $customers = $db->query('SELECT customer_id, display_name FROM customers ORDER BY customer_id' . $lockClause)->fetchAll(PDO::FETCH_ASSOC);
    $products = $db->query('SELECT sku_id, name, specification, source_unit, conversion_mode, kg_per_unit
        FROM products ORDER BY sku_id' . $lockClause)->fetchAll(PDO::FETCH_ASSOC);
    // Reuse maintained demo aliases only for entries whose live name and specification still agree.
    $path = dirname(__DIR__, 2) . '/F組_模擬資料集/01_master_data.json';
    $raw = is_file($path) ? file_get_contents($path) : false;
    $seed = is_string($raw) ? json_decode($raw, true) : null;
    $customerAliases = array_column($seed['customers'] ?? [], null, 'customer_id');
    foreach ($customers as &$customer) {
        $name = $customer['display_name'];
        $entry = $customerAliases[$customer['customer_id']] ?? null;
        $aliases = $entry && faxMatchText($name) === faxMatchText($entry['display_name'])
            ? ($entry['aliases'] ?? []) : [];
        // The synthetic catalog explicitly tags fictitious customer names.
        $short = (string)preg_replace('/[（(]虛構[）)]\s*$/u', '', $name);
        if ($short !== $name && trim($short) !== '') {
            $aliases[] = trim($short);
        }
        $customer['aliases'] = $aliases;
    }
    unset($customer);
    $aliases = array_column($seed['products'] ?? [], null, 'sku_id');
    foreach ($products as &$product) {
        $entry = $aliases[$product['sku_id']] ?? null;
        if ($entry && faxMatchText($entry['name']) === faxMatchText($product['name'])
            && faxMatchText($entry['spec']) === faxMatchText($product['specification'])) {
            $product['aliases'] = $entry['aliases'] ?? [];
        }
    }
    unset($product);
    return [$customers, $products];
}
