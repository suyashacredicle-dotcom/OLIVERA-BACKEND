
<?php

// --------------------------------------------------
// OLIVERA PUBLIC API HEALTH ENDPOINT
// No secret API key required.
// --------------------------------------------------

header("Content-Type: application/json; charset=utf-8");
header("X-Content-Type-Options: nosniff");
header("Cache-Control: no-store");

http_response_code(200);

echo json_encode([
    "success" => true,
    "message" => "Olivera public API is operational.",
    "api" => "Olivera Home Developers",
    "version" => "1.0.0"
], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
