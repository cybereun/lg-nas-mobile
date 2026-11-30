<?php
if (function_exists('ob_gzhandler') && !headers_sent() && isset($_SERVER['HTTP_ACCEPT_ENCODING']) && strpos($_SERVER['HTTP_ACCEPT_ENCODING'], 'gzip') !== false) {
    @ob_start('ob_gzhandler');
}
header('Content-Type: text/html; charset=utf-8');
header('Cache-Control: no-cache, must-revalidate');
readfile(dirname(__FILE__) . '/index.html');
?>
