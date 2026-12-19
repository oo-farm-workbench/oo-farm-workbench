<?php
declare(strict_types=1);

require_once __DIR__ . '/workbench-bootstrap.php';
require_once dirname(__DIR__) . '/lib/accounting.php';

require_once dirname(__DIR__) . '/lib/settlements.php';

require_once dirname(__DIR__) . '/lib/accounting-reports.php';

header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
try {
    if (!isLocalWorkbenchRequest()) {
        http_response_code(403);
        echo '{"error":"帳務查詢僅限本機工作台。"}';
        exit;
    }
    $db = connectFarmDatabase();
    if (!accountingEnabled($db)) {
        http_response_code(404);
        echo '{"error":"此站尚未啟用帳務。"}';
        exit;
    }
    $query = $_GET['action'] ?? 'overview';
    if ($_SERVER['REQUEST_METHOD']==='POST') {
        if (strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE']??'')[0]))!=='application/json')
            throw new DomainException('請使用 JSON。');
        $input=json_decode(file_get_contents('php://input'),true);
        if (!is_array($input)) throw new DomainException('收付款資料格式無效。');
        $db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $db->beginTransaction();
        $view=match ($query) {
            'pay'=>cashSave($db,$input),
            'reverse'=>cashReverse($db,$input),
            default=>throw new DomainException('收付款動作無效。'),
        };
    } elseif ($_SERVER['REQUEST_METHOD']==='GET') {
        $db->beginTransaction();
        if ($query==='csv') {
            $type=$_GET['report']??'';
            if (!is_string($type)) throw new DomainException('報表類型無效。');
            $stream=fopen('php://temp','w+b');
            reportWriteCsv($stream,reportCsv($db,$_GET,$type));
            $db->commit();
            $suffix=$type==='statement'?$_GET['month']??substr(cashToday(),0,7):cashToday();
            header('Content-Type: text/csv; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
            header('Content-Disposition: attachment; filename="accounting-'.$type.'-'.$suffix.'.csv"');
            rewind($stream);
            fpassthru($stream);
            fclose($stream);
            exit;
        }
        if ($query==='print') {
            $statement=reportStatement($db,$_GET);
            header('Content-Type: text/html; charset=utf-8');
            require dirname(__DIR__) . '/lib/accounting-statement-print.php';
            $db->commit();
            exit;
        }
    $view = match ($query) {
        'overview' => accountingOverview($db,$_GET),
        'balances','statement','cash-summary'=>cashRead($db,$_GET),
        'detail' => accountingDocumentDetail($db,$_GET['id'] ?? null),
        default => throw new DomainException('帳務查詢動作無效。'),
    };
    } else { http_response_code(405); exit; }
    $db->commit();
    echo json_encode($view,JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
} catch (DomainException $error) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    http_response_code(422);
    echo json_encode(['error'=>$error->getMessage()],JSON_UNESCAPED_UNICODE);
} catch (Throwable $error) {
    if (isset($db) && $db->inTransaction()) $db->rollBack();
    error_log('Accounting operation failed: '.$error->getCode());
    http_response_code(500);
    echo '{"error":"暫時無法讀取帳務資料。"}';
}
