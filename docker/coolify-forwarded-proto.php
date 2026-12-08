<?php
// Coolify 部署用：Cloudflare tunnel 以 HTTPS 對外，送到 PHP 時是 HTTP。
// 依 X-Forwarded-Proto 補上 $_SERVER['HTTPS']，讓工作台的 Origin 檢查能比對 https://網域。
// 網站 port 只開在 127.0.0.1，這個標頭只會由本機的 cloudflared 送進來。
if (strtolower($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https') {
    $_SERVER['HTTPS'] = 'on';
}
