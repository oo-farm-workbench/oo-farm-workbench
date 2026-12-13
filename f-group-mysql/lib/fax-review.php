<?php
declare(strict_types=1);

require_once __DIR__ . '/fax-master-match.php';

function faxReviewDateBounds(string $receivedAt): array
{
    $utc = new DateTimeImmutable($receivedAt, new DateTimeZone('UTC'));
    $taipei = $utc->setTimezone(new DateTimeZone('Asia/Taipei'));
    $day = $taipei->setTime(0, 0);
    return [
        'received_at' => $taipei->format(DATE_ATOM),
        'min_delivery_date' => $day->format('Y-m-d'),
        'max_delivery_date' => $day->modify('+1 year')->format('Y-m-d'),
    ];
}

function faxReviewText(mixed $value, int $limit): string
{
    if (!is_string($value) || mb_strlen($value, 'UTF-8') > $limit) {
        throw new FaxException('invalid_review', 422);
    }
    return trim($value);
}

function faxReviewNumber(string $value): ?float
{
    if (!is_numeric($value)) {
        return null;
    }
    $number = (float)$value;
    return faxMatchMilli($number) === null ? null : $number;
}

function faxReviewValidate(?stdClass $extracted, array $sourceIssues, array $catalog, stdClass $draft, array $bounds): array
{
    [$customers, $products] = $catalog;
    $customerById = array_column($customers, null, 'customer_id');
    $productById = array_column($products, null, 'sku_id');
    $manual = $extracted === null;
    $original = $manual ? [] : faxMatchMasterData($extracted, $customers, $products);
    $issues = [];
    $add = static function (string $field, ?int $line, string $code) use (&$issues): void {
        $issues[] = ['field' => $field, 'line_number' => $line, 'code' => $code];
    };
    $customerId = faxReviewText($draft->customer_id ?? '', 24);
    if (!isset($customerById[$customerId])) {
        $add('customer_name', null, $customerId === '' ? 'missing_customer' : 'unknown_customer');
    }
    $orderDate = faxReviewText($draft->order_date ?? '', 10);
    $deliveryDate = faxReviewText($draft->delivery_date ?? '', 10);
    foreach (['order_date' => $orderDate, 'delivery_date' => $deliveryDate] as $field => $date) {
        if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $parts)
            || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1])) {
            $add($field, null, $date === '' ? 'required_date' : 'invalid_date');
        } elseif ($field === 'delivery_date' && ($date < $bounds['min_delivery_date'] || $date > $bounds['max_delivery_date'])) {
            $add($field, null, 'delivery_out_of_range');
        }
    }
    $notes = faxReviewText($draft->notes ?? '', 3000);
    $operator = faxReviewText($draft->operator ?? '', 80);
    $reason = faxReviewText($draft->reason ?? '', 1000);
    if ($operator === '') {
        $add('operator', null, 'required_operator');
    }
    $changed = $customerId !== ($original['customer']['customer']['customer_id'] ?? '')
        || $orderDate !== ($extracted->order_date ?? '') || $deliveryDate !== ($extracted->delivery_date ?? '')
        || $notes !== trim($extracted->notes ?? '');

    $proposed = $draft->lines ?? null;
    if (!is_array($proposed) || !array_is_list($proposed) || ($manual ? (count($proposed) < 1 || count($proposed) > 100)
            : count($proposed) !== max(1, count($extracted->items)))) {
        throw new FaxException('invalid_review', 422);
    }
    $lines = [];
    foreach ($proposed as $index => $entry) {
        if (!$entry instanceof stdClass) {
            throw new FaxException('invalid_review', 422);
        }
        $line = $index + 1;
        $sku = faxReviewText($entry->sku_id ?? '', 24);
        $spec = faxReviewText($entry->package_spec ?? '', 180);
        $unit = faxReviewText($entry->unit ?? '', 32);
        $quantity = faxReviewText($entry->quantity ?? '', 32);
        $actual = faxReviewText($entry->actual_weight_kg ?? '', 32);
        $confirmed = ($entry->quantity_confirmed ?? null) === true;
        $confirmedActual = ($entry->actual_weight_confirmed ?? null) === true;
        $qtyValue = faxReviewNumber($quantity);
        $actualValue = faxReviewNumber($actual);
        $source = $extracted->items[$index] ?? null;
        $product = $productById[$sku] ?? null;
        $reselected = !$manual && ($sku !== ($original['lines'][$index]['product']['sku_id'] ?? '')
            || faxMatchText($spec) !== faxMatchText($source->package_spec ?? null)
            || faxMatchUnit($unit) !== faxMatchUnit($source->unit ?? null));
        $changed = $changed || $reselected || $qtyValue !== (isset($source->quantity) ? (float)$source->quantity : null)
            || $actualValue !== (isset($source->actual_weight_kg) ? (float)$source->actual_weight_kg : null);

        if ($product === null) {
            $add('sku_id', $line, $sku === '' ? 'required_sku' : 'unknown_product');
        }
        if ($qtyValue === null) {
            $add('quantity', $line, $quantity === '' ? 'missing_quantity' : 'invalid_quantity');
        }
        if ($actual !== '' && $actualValue === null) {
            $add('actual_weight_kg', $line, 'invalid_actual_weight');
        }
        if ($actualValue !== null && !$confirmedActual) {
            $add('actual_weight_kg', $line, 'confirm_actual_weight');
        }
        if ($reselected && !$confirmed) {
            $add('quantity', $line, 'confirm_changed_package_quantity');
        }
        $required = null;
        if ($product !== null) {
            $editedItem = (object)[
                'product_name' => $product['name'], 'package_spec' => $spec, 'unit' => $unit,
                'quantity' => $qtyValue, 'actual_weight_kg' => $actualValue,
            ];
            $verified = faxMatchProduct($editedItem, [], $line, [$product]);
            if ($verified['status'] !== 'matched') {
                $add(in_array($verified['status'], ['unit_conflict', 'missing_unit'], true) ? 'unit' : 'package_spec',
                    $line, $verified['status']);
            } elseif (($actual === '' || $actualValue !== null)
                && !in_array($verified['weight_status'], ['verified', 'missing_quantity'], true)) {
                $field = $verified['weight_status'] === 'whole_unit_required' ? 'quantity' : 'actual_weight_kg';
                $add($field, $line, $verified['weight_status']);
            }
            if ((!$reselected || $confirmed) && ($actual === '' || ($actualValue !== null && $confirmedActual))) {
                $required = $verified['required_weight_kg'];
            }
        }
        $lines[] = [
            'sku_id' => $sku, 'package_spec' => $spec, 'unit' => $unit, 'quantity' => $quantity,
            'actual_weight_kg' => $actual, 'quantity_confirmed' => $confirmed,
            'actual_weight_confirmed' => $confirmedActual, 'required_weight_kg' => $required,
        ];
    }

    $duplicates = faxRepeatedSku(array_column($lines, 'sku_id'));
    foreach ($lines as $index => $line) {
        if (isset($productById[$line['sku_id']], $duplicates[$line['sku_id']])) {
            $add('sku_id', $index + 1, 'duplicate_sku');
        }
    }

    $provided = $draft->resolutions ?? new stdClass();
    if (!$provided instanceof stdClass) {
        throw new FaxException('invalid_review', 422);
    }
    $resolutions = [];
    foreach ($sourceIssues as $issue) {
        $key = $issue['id'];
        $resolution = faxReviewText($provided->{$key} ?? '', 500);
        $resolutions[$key] = $resolution;
        if ($resolution === '') {
            $add($issue['field'], $issue['line_number'], 'unresolved_source_issue');
        }
    }
    if (($manual || $changed || array_filter($resolutions) !== []) && $reason === '') {
        $add('reason', null, 'required_reason');
    }

    return [
        'ready' => $issues === [],
        'date_bounds' => $bounds,
        'issues' => $issues,
        'draft' => [
            'customer_id' => $customerId, 'order_date' => $orderDate, 'delivery_date' => $deliveryDate,
            'notes' => $notes, 'operator' => $operator, 'reason' => $reason,
            'lines' => $lines, 'resolutions' => (object)$resolutions,
        ],
    ];
}
