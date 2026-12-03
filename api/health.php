
<?php

// --------------------------------------------------
// OLIVERA PUBLIC API HEALTH ENDPOINT
// --------------------------------------------------

require_once __DIR__ . "/../includes/api_auth.php";

// --------------------------------------------------
// REQUIRE API SCOPE
// --------------------------------------------------

$apiKeyRecord = apiRequireScope("health:read");

// --------------------------------------------------
// RESPONSE
// --------------------------------------------------

apiJsonResponse(200, [
    "success" => true,
    "message" => "Olivera API is operational.",
    "api" => "Olivera Home Developers API",
    "version" => "1.0.0",
    "authenticated" => true,
    "key_name" => $apiKeyRecord["name"],
    "timestamp" => gmdate("Y-m-d\TH:i:s\Z")
]);
