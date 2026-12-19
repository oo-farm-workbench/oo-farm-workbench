<?php
declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('zend.exception_ignore_args', '1');

require_once dirname(__DIR__) . '/public/workbench-bootstrap.php';
require_once __DIR__ . '/fax-recognition.php';
require_once __DIR__ . '/fax-order-reservation.php';

function faxJson(array $data, int $status = 200): never
{
    $body = json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    header('Content-Type: application/json; charset=utf-8');
    http_response_code($status);
    echo $body;
    exit;
}

function faxReviewPositiveNumber(mixed $value): int
{
    if (!is_string($value) || !preg_match('/^[1-9][0-9]{0,9}$/D', $value) || (int)$value > 4294967295) {
        throw new FaxException('invalid_attempt', 422);
    }
    return (int)$value;
}

function faxHandleRequest(?callable $clientFactory = null): never
{
    header('Cache-Control: no-store');
    header('X-Content-Type-Options: nosniff');
    header('Cross-Origin-Resource-Policy: same-origin');

    try {
        if (!isLocalWorkbenchRequest()) {
            throw new FaxException('local_required', 403);
        }

        $method = $_SERVER['REQUEST_METHOD'] ?? '';
        $action = $_GET['action'] ?? '';
        $id = is_string($_GET['id'] ?? null) ? $_GET['id'] : '';
        if (!in_array($method, ['GET', 'POST'], true)) {
            header('Allow: GET, POST');
            throw new FaxException('method_not_allowed', 405);
        }

        $db = connectFarmDatabase();
        faxRequireIntegration($db);
        if (in_array($action, ['reserve', 'cancel', 'modify', 'pick', 'ship'], true)) {
            throw new FaxException('feature_disabled', 409);
        }

        if ($action !== 'upload') {
            faxRequireSchema($db);
        }

        if ($method === 'POST' && $action === 'reserve-fax') {
            if (!faxOrderSchemaReady($db)) {
                throw new FaxException('order_migration_required', 503);
            }
            $type = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0]));
            $limit = accountingEnabled($db) ? 65536 : 1024;
            $body = file_get_contents('php://input', false, null, 0, $limit + 1);
            if ($type !== 'application/json' || !is_string($body) || strlen($body) > $limit) {
                throw new FaxException('invalid_fax_order', 422);
            }
            try {
                $input = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new FaxException('invalid_fax_order', 422);
            }
            if (!is_array($input) || array_diff(array_keys($input), ['order_id','pricing']) || !is_string($input['order_id'] ?? null)) {
                throw new FaxException('invalid_fax_order', 422);
            }
            try {
                $reservation = reserveFaxOrder($db, $input['order_id'], $input['pricing'] ?? null);
            } catch (DomainException $error) {
                throw new FaxException('accounting_price_invalid', 422, $error->getMessage());
            }
            faxJson($reservation, $reservation['shortages'] === [] ? 200 : 409);
        }

        if ($method === 'POST' && $action === 'cancel-fax') {
            if (!faxOrderSchemaReady($db)) {
                throw new FaxException('order_migration_required', 503);
            }
            $type = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0]));
            $body = file_get_contents('php://input', false, null, 0, 1025);
            if ($type !== 'application/json' || !is_string($body) || strlen($body) > 1024) {
                throw new FaxException('invalid_fax_order', 422);
            }
            try {
                $input = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new FaxException('invalid_fax_order', 422);
            }
            if (!is_array($input) || array_keys($input) !== ['order_id'] || !is_string($input['order_id'])) {
                throw new FaxException('invalid_fax_order', 422);
            }
            faxJson(cancelFaxOrder($db, $input['order_id']));
        }

        if ($method === 'GET' && $action === 'order-status') {
            faxJson(faxOrderState($db, $id));
        }
        if ($method === 'POST' && $action === 'create-pending-order') {
            if (!faxOrderSchemaReady($db)) {
                throw new FaxException('order_migration_required', 503);
            }
            $type = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0]));
            $body = file_get_contents('php://input', false, null, 0, 4097);
            if ($type !== 'application/json' || !is_string($body) || strlen($body) > 4096) {
                throw new FaxException('invalid_order', 422);
            }
            try {
                $input = json_decode($body, false, 8, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new FaxException('invalid_order', 422);
            }
            if (!$input instanceof stdClass || array_diff(array_keys(get_object_vars($input)), ['revision', 'creator_label'])
                || !is_int($input->revision ?? null) || $input->revision < 1 || $input->revision > 4294967295
                || !is_string($input->creator_label ?? null) || mb_strlen($input->creator_label) > 80) {
                throw new FaxException('invalid_order', 422);
            }
            faxJson(faxCreatePendingOrder($db, $id, $input->revision, trim($input->creator_label)));
        }

        if ($method === 'GET' && $action === 'status') {
            faxJson(faxState($db, $id));
        }
        if ($method === 'GET' && $action === 'original') {
            $document = faxDocument($db, $id);
            $bytes = faxOriginal($document);
            $mime = faxFileType($bytes);
            if ($mime !== $document['mime_type']) {
                throw new FaxException('invalid_file', 422);
            }
            $extension = ['application/pdf' => 'pdf', 'image/png' => 'png', 'image/jpeg' => 'jpg'][$mime];
            header('Content-Type: ' . $mime);
            header('Content-Disposition: attachment; filename="fax.' . $extension . '"');
            header("Content-Security-Policy: sandbox; default-src 'none'");
            header('Content-Length: ' . strlen($bytes));
            echo $bytes;
            exit;
        }

        if ($method === 'POST' && $action === 'upload') {
            if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > FarmAiClient::MAX_FILE_BYTES + 65536) {
                throw new FaxException('file_too_large', 413);
            }
            if (count($_FILES) !== 1 || !is_array($_FILES['document'] ?? null)) {
                throw new FaxException('invalid_upload', 422);
            }
            $upload = faxStoreUpload($db, $_FILES['document']);
            faxJson(faxState($db, $upload['id']) + ['upload_duplicate' => $upload['duplicate']]);
        }
        if ($method === 'GET' && $action === 'review-documents') {
            faxJson(['documents' => faxDocuments($db)]);
        }
        if ($method === 'GET' && $action === 'result') {
            faxJson(['result' => faxHistoryResult($db, $id, faxReviewPositiveNumber($_GET['attempt'] ?? null))]);
        }

        if ($method === 'GET' && $action === 'manual-review') {
            $document = faxDocument($db, $id);
            [$customers, $products] = faxMasterCatalog($db);
            faxJson(['manual' => true, 'date_bounds' => faxReviewDateBounds($document['received_at']),
                'review_catalog' => [
                    'customers' => array_map(static fn(array $row): array =>
                        ['customer_id' => $row['customer_id'], 'display_name' => $row['display_name']], $customers),
                    'products' => array_map('faxProductChoice', $products),
                ]]);
        }
        if ($method === 'GET' && $action === 'review-history') {
            faxJson(faxReviewHistory($db, $id));
        }
        if ($method === 'GET' && $action === 'review-version') {
            faxJson(faxReviewVersion($db, $id, faxReviewPositiveNumber($_GET['revision'] ?? null)));
        }
        if ($method === 'GET' && $action === 'review-source') {
            faxJson(faxHistoryResult($db, $id, faxReviewPositiveNumber($_GET['attempt'] ?? null)));
        }

        if ($method === 'POST' && in_array($action, ['validate-review', 'save-review'], true)) {
            $contentType = strtolower(trim(explode(';', $_SERVER['CONTENT_TYPE'] ?? '', 2)[0]));
            if ($contentType !== 'application/json') {
                throw new FaxException('invalid_review', 422, 'content_type');
            }
            if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 262144) {
                throw new FaxException('invalid_review', 422, 'too_large');
            }
            $body = file_get_contents('php://input', false, null, 0, 262145);
            if (!is_string($body) || strlen($body) > 262144) {
                throw new FaxException('invalid_review', 422, 'too_large');
            }
            try {
                $draft = json_decode($body, false, 64, JSON_THROW_ON_ERROR);
            } catch (JsonException) {
                throw new FaxException('invalid_review', 422, 'json_syntax');
            }
            if (!$draft instanceof stdClass) {
                throw new FaxException('invalid_review', 422, 'json_not_object');
            }
            $mode = $_GET['source'] ?? 'ai';
            if (!in_array($mode, ['ai', 'manual'], true) || ($mode === 'manual' && isset($_GET['attempt']))) {
                throw new FaxException('invalid_review', 422, 'source_mode');
            }
            $attempt = $mode === 'manual' ? null : faxReviewPositiveNumber($_GET['attempt'] ?? null);
            faxJson($action === 'save-review'
                ? faxReviewSave($db, $id, $attempt, $draft)
                : faxReviewCheckSource($db, $id, $attempt, $draft));
        }

        if ($method === 'POST' && in_array($action, ['recognize', 'retry'], true)) {
            $retryAfterAttempt = null;
            if ($action === 'retry') {
                $attempt = $_GET['attempt'] ?? '';
                if (!is_string($attempt) || !preg_match('/^[1-9][0-9]{0,8}$/D', $attempt)) {
                    throw new FaxException('invalid_attempt', 422);
                }
                $retryAfterAttempt = (int)$attempt;
            }
            faxJson(faxRunRecognition($db, $id, $retryAfterAttempt, $clientFactory));
        }

        throw new FaxException('not_found', 404);
    } catch (FaxException $error) {
        faxJson(['error' => $error->reason] + ($error->detail === null ? [] : ['detail' => $error->detail]), $error->httpStatus);
    } catch (FarmAiException $error) {
        faxJson(['error' => $error->reason], 503);
    } catch (PDOException $error) {
        $missingTable = $error->getCode() === '42S02';
        faxJson(['error' => $missingTable ? 'migration_required' : 'database_unavailable'], 503);
    } catch (Throwable) {
        faxJson(['error' => 'request_failed'], 500);
    }
}
