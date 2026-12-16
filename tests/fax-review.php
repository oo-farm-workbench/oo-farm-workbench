<?php
declare(strict_types=1);

require_once dirname(__DIR__) . '/f-group-mysql/lib/fax-recognition.php';

function expectReview(bool $pass, string $test): void
{
    if (!$pass) {
        throw new RuntimeException($test);
    }
    echo "PASS $test\n";
}

function reviewIssue(string $reason, string $kind, int $page): stdClass
{
    return (object)['reason' => $reason, 'kind' => $kind, 'page' => $page, 'field' => 'quantity', 'line_number' => 1];
}

$raw = [reviewIssue('數量空白', 'missing', 1), reviewIssue('數量空白。', 'missing', 2), reviewIssue('第二個原因', 'missing', 1)];
$before = serialize($raw);
$display = faxDisplayIssues($raw, [reviewIssue('欄位空值', 'undetermined', 1)]);
expectReview(count($display) === 2 && $display[0]['pages'] === [1, 2], 'duplicate issue merges evidence pages and distinct reasons stay visible');
expectReview(serialize($raw) === $before, 'display does not mutate source classifications');
expectReview(in_array('undetermined', faxSchema('2')['properties']['issues']['items']['properties']['kind']['enum'], true)
    && !in_array('undetermined', faxSchema('1')['properties']['issues']['items']['properties']['kind']['enum'], true), 'schema versions retain their categories');

$source = (object)[
    'customer_name' => '測試客戶', 'order_date' => '2026-12-08', 'delivery_date' => '2026-12-09',
    'notes' => null, 'issues' => [$raw[0]],
    'items' => [(object)['product_name' => '菠菜', 'package_spec' => '1 kg／袋', 'unit' => '袋',
        'quantity' => null, 'actual_weight_kg' => null]],
];
$catalog = [
    [['customer_id' => 'C00', 'display_name' => '測試客戶']],
    [['sku_id' => 'SKU-017', 'name' => '菠菜', 'specification' => '6 kg／箱', 'source_unit' => '箱',
        'conversion_mode' => 'fixed', 'kg_per_unit' => '6.000']],
];
$issues = faxDisplayIssues($source->issues, []);
$line = (object)['sku_id' => 'SKU-017', 'package_spec' => '1 kg／袋', 'unit' => '袋',
    'quantity' => '1', 'actual_weight_kg' => '', 'quantity_confirmed' => true];
$draft = (object)[
    'customer_id' => 'C00', 'order_date' => '2026-12-08', 'delivery_date' => '2026-12-09',
    'notes' => '人工備註', 'operator' => '測試', 'reason' => '確認新規格', 'lines' => [$line],
    'resolutions' => (object)[$issues[0]['id'] => '人工已回查並確認'],
];

$before = serialize($source);
$result = faxReviewValidate($source, $issues, $catalog, $draft, faxReviewDateBounds('2026-01-01 00:00:00'));
expectReview(!$result['ready'] && in_array('package_conflict', array_column($result['issues'], 'code'), true),
    'explicit selection cannot bypass incompatible package');
$line->package_spec = '6 kg／箱';
$line->unit = '箱';
$line->quantity_confirmed = false;
$result = faxReviewValidate($source, $issues, $catalog, $draft, faxReviewDateBounds('2026-01-01 00:00:00'));
expectReview(!$result['ready'] && $result['draft']['lines'][0]['required_weight_kg'] === null,
    'changed package blocks reuse of an unconfirmed quantity');
$line->quantity_confirmed = true;
$result = faxReviewValidate($source, $issues, $catalog, $draft, faxReviewDateBounds('2026-01-01 00:00:00'));
expectReview($result['ready'] && $result['draft']['lines'][0]['required_weight_kg'] === '6.000',
    'verified correction recalculates weight');
$line->quantity = '';
$result = faxReviewValidate($source, $issues, $catalog, $draft, faxReviewDateBounds('2026-01-01 00:00:00'));
expectReview(!$result['ready'] && in_array('missing_quantity', array_column($result['issues'], 'code'), true),
    'required quantity remains missing despite a resolution note');
expectReview(serialize($source) === $before, 'manual validation never replaces source data');

$bounds = faxReviewDateBounds('2024-02-28 16:00:00');
expectReview($bounds['min_delivery_date'] === '2024-02-29' && $bounds['max_delivery_date'] === '2025-03-01',
    'Taipei receipt and leap year follow PHP date policy');

$customers = [
    ['customer_id' => 'C01', 'display_name' => 'Exact Shop'],
    ['customer_id' => 'C02', 'display_name' => 'Alternate Shop', 'aliases' => ['Exact Shop']],
];
$customer = faxMatchCustomer((object)['customer_name' => 'Exact Shop', 'issues' => []], $customers);
expectReview($customer['status'] === 'ambiguous_customer' && $customer['customer'] === null,
    'conflicting exact customer name and alias require review');
foreach (['0', '-1', '1000000', '0.0009', '1.0001'] as $number) {
    expectReview(faxReviewNumber($number) === null, 'reject invalid review quantity ' . $number);
}
expectReview(faxReviewNumber('0.001') === 0.001 && faxReviewNumber('999999') === 999999.0, 'inclusive quantity boundaries');

expectReview(faxRepeatedSku(['', '', 'SKU-A', 'SKU-A']) === ['SKU-A' => 2], 'unmatched rows are not duplicate SKUs');

function reviewRejection(callable $operation): ?string
{
    try {
        $operation();
    } catch (FaxException $error) {
        return $error->reason . '|' . $error->detail;
    }
    return null;
}
$bounds = faxReviewDateBounds('2026-01-01 00:00:00');
$badDraft = clone $draft;
$badDraft->customer_id = str_repeat('C', 25);
expectReview(reviewRejection(static fn() => faxReviewValidate($source, $issues, $catalog, $badDraft, $bounds)) === 'invalid_review|customer_id:24',
    'invalid_review names the over-long field');
$badDraft = clone $draft;
$badDraft->lines = [$line, $line];
expectReview(reviewRejection(static fn() => faxReviewValidate($source, $issues, $catalog, $badDraft, $bounds)) === 'invalid_review|line_count:1',
    'invalid_review reports the expected line count');
$badDraft = clone $draft;
$badLine = clone $line;
$badLine->quantity = 12;
$badDraft->lines = [$badLine];
expectReview(reviewRejection(static fn() => faxReviewValidate($source, $issues, $catalog, $badDraft, $bounds)) === 'invalid_review|lines.1.quantity:32',
    'invalid_review reports line and field');
$badDraft = clone $draft;
$badDraft->lines = ['not an object'];
expectReview(reviewRejection(static fn() => faxReviewValidate($source, $issues, $catalog, $badDraft, $bounds)) === 'invalid_review|line_format:1',
    'invalid_review reports malformed line');
