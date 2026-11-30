<?php
/**
 * tests/test_live_endpoint_stress.php
 * Final phase live stress and verification testing against the live production endpoint.
 */

$target = "https://sti-armes.freedev.app/auth/login.php";
echo "=======================================================\n";
echo " STI-ARMES Live Endpoint Verification & Stress Test\n";
echo " Target: $target\n";
echo "=======================================================\n\n";

$latencies = [];
$successCount = 0;

$cookieFile = sys_get_temp_dir() . '/sti_test_cookies.txt';
if (file_exists($cookieFile)) {
    @unlink($cookieFile);
}

for ($i = 1; $i <= 5; $i++) {
    $start = microtime(true);
    $ch = curl_init($target);
    curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
    curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
    curl_setopt($ch, CURLOPT_SSL_VERIFYPEER, false);
    curl_setopt($ch, CURLOPT_TIMEOUT, 45);
    curl_setopt($ch, CURLOPT_COOKIEJAR, $cookieFile);
    curl_setopt($ch, CURLOPT_COOKIEFILE, $cookieFile);
    curl_setopt($ch, CURLOPT_HTTPHEADER, [
        'Accept: text/html,application/xhtml+xml,application/xml;q=0.9,*/*;q=0.8',
        'Accept-Language: en-US,en;q=0.9',
        'Connection: keep-alive',
        'Cache-Control: max-age=0'
    ]);
    curl_setopt($ch, CURLOPT_USERAGENT, "Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/120.0.0.0 Safari/537.36");
    
    $bodyText = curl_exec($ch);
    $duration = (microtime(true) - $start) * 1000;
    $httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);

    $latencies[] = $duration;
    $bodyLen = strlen($bodyText ?? '');
    $isHtml = (strpos($bodyText, '<html') !== false || strpos($bodyText, '<!DOCTYPE') !== false || strpos($bodyText, 'login') !== false);

    if ($httpCode === 200 && $bodyLen > 200 && $isHtml) {
        $successCount++;
        echo " [PASS] Request $i: HTTP $httpCode | Latency: " . round($duration, 2) . "ms | Body: {$bodyLen} bytes | Valid HTML Response\n";
    } else {
        echo " [FAIL] Request $i: HTTP $httpCode | Latency: " . round($duration, 2) . "ms | Body: {$bodyLen} bytes\n";
    }
    if ($i < 5) {
        usleep(300000); // 0.3s pause between requests
    }
}

$avg = round(array_sum($latencies) / count($latencies), 2);
$min = round(min($latencies), 2);
$max = round(max($latencies), 2);

echo "\n-------------------------------------------------------\n";
echo " Live Endpoint Stress Summary:\n";
echo " - Requests Completed: $successCount/5\n";
echo " - Min Latency: {$min}ms\n";
echo " - Avg Latency: {$avg}ms\n";
echo " - Max Latency: {$max}ms\n";
echo "-------------------------------------------------------\n";

if ($successCount === 5) {
    echo " ALL 5 LIVE REQUESTS PASSED. Live domain is healthy and stable.\n";
    exit(0);
} else {
    echo " LIVE TEST FAILED.\n";
    exit(1);
}
