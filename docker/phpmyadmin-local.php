<?php
if (($_SERVER['HTTP_HOST'] ?? '') !== getenv('OO_FARM_PMA_HOST')) {
    http_response_code(403);
    exit;
}
