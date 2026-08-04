<?php
// debug_license.php — SIRF TESTING/DEBUG ke liye. Kaam khatam hote hi delete kar dein.
require_once __DIR__ . '/logic/license.php';

echo "<pre style='font-family:monospace;font-size:14px;background:#111;color:#0f0;padding:20px;'>";

echo "Server time (now): " . date('Y-m-d H:i:s') . " (unix: " . time() . ")\n\n";

echo "── Raw decoded .license_data ──\n";
$data = lic_read();
print_r($data);

if (!empty($data['active_end'])) {
    echo "\nactive_end (unix): " . $data['active_end'] . "\n";
    echo "active_end (readable): " . date('Y-m-d H:i:s', $data['active_end']) . "\n";
    echo "Seconds remaining: " . ($data['active_end'] - time()) . "\n";
}

echo "\n── lic_check() result ──\n";
print_r(lic_check());

echo "</pre>";