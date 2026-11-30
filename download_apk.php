<?php
$apk = dirname(__FILE__) . '/LG_NAS_Mobile.apk';
if (!is_file($apk)) {
    header('HTTP/1.1 404 Not Found');
    exit;
}
header('Content-Type: application/vnd.android.package-archive');
header('Content-Disposition: attachment; filename="LG_NAS_Mobile.apk"');
header('Content-Length: ' . filesize($apk));
header('Cache-Control: no-cache, must-revalidate');
readfile($apk);
exit;
?>
