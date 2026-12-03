
<?php

// --------------------------------------------------
// API AUTHENTICATION MIDDLEWARE
// --------------------------------------------------

require_once __DIR__ . "/../config/database.php";

// --------------------------------------------------
// SECURITY HEADERS
// --------------------------------------------------

header("Content-Type: application/json; charset=utf-8");
header("X-Content-Type-Options: nosniff");
header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
header("Pragma: no-cache");

// --------------------------------------------------
// JSON RESPONSE
// --------------------------------------------------

function apiJsonResponse(int $statusCode, array $response): void
{
    http_response_code($statusCode);

    echo json_encode(
        $response,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE
    );

    exit;
}

// --------------------------------------------------
// READ BEARER TOKEN
// --------------------------------------------------

function apiGetBearerToken(): ?string
{
    $authorization = "";

    if (isset($_SERVER["HTTP_AUTHORIZATION"])) {
        $authorization = trim($_SERVER["HTTP_AUTHORIZATION"]);
    }

    if (
        $authorization === "" &&
        function_exists("getallheaders")
    ) {
        $headers = getallheaders();

        foreach ($headers as $name => $value) {
            if (strtolower($name) === "authorization") {
                $authorization = trim($value);
                break;
            }
        }
    }

    if (
        !preg_match(
            '/^Bearer\s+([a-zA-Z0-9_-]+)$/i',
            $authorization,
            $matches
        )
    ) {
        return null;
    }

    return $matches[1];
}

// --------------------------------------------------
// API KEY AUTHENTICATION
// --------------------------------------------------

function apiAuthenticate(PDO $pdo): array
{
    $apiKey = apiGetBearerToken();

    if ($apiKey === null) {
        apiJsonResponse(401, [
            "success" => false,
            "error" => "Missing or invalid Authorization header."
        ]);
    }

    // Validate expected key format.
    if (!preg_match('/^oliv_[a-f0-9]{64}$/', $apiKey)) {
        apiJsonResponse(401, [
            "success" => false,
            "error" => "Invalid API key."
        ]);
    }

    // Hash the provided key before database lookup.
    $keyHash = hash("sha256", $apiKey);

    try {
        $stmt = $pdo->prepare("
            SELECT
                id,
                admin_id,
                name,
                key_hash,
                scopes,
                expires_at,
                revoked_at
            FROM api_keys
            WHERE key_hash = :key_hash
            LIMIT 1
        ");

        $stmt->execute([
            "key_hash" => $keyHash
        ]);

        $apiKeyRecord = $stmt->fetch(PDO::FETCH_ASSOC);

    } catch (PDOException $e) {
        error_log("API authentication database error: " . $e->getMessage());

        apiJsonResponse(500, [
            "success" => false,
            "error" => "API authentication service unavailable."
        ]);
    }

    if (!$apiKeyRecord) {
        apiJsonResponse(401, [
            "success" => false,
            "error" => "Invalid API key."
        ]);
    }

    // Constant-time hash verification.
    if (!hash_equals($apiKeyRecord["key_hash"], $keyHash)) {
        apiJsonResponse(401, [
            "success" => false,
            "error" => "Invalid API key."
        ]);
    }

    // Reject revoked keys.
    if (!empty($apiKeyRecord["revoked_at"])) {
        apiJsonResponse(401, [
            "success" => false,
            "error" => "This API key has been revoked."
        ]);
    }

    // Reject expired keys.
    if (
        !empty($apiKeyRecord["expires_at"]) &&
        strtotime($apiKeyRecord["expires_at"]) <= time()
    ) {
        apiJsonResponse(401, [
            "success" => false,
            "error" => "This API key has expired."
        ]);
    }

    // Decode permitted scopes.
    $scopes = json_decode(
        $apiKeyRecord["scopes"],
        true
    );

    if (!is_array($scopes)) {
        apiJsonResponse(401, [
            "success" => false,
            "error" => "API key configuration is invalid."
        ]);
    }

    $apiKeyRecord["scopes"] = $scopes;

    // Update last-used timestamp.
    try {
        $update = $pdo->prepare("
            UPDATE api_keys
            SET last_used_at = UTC_TIMESTAMP()
            WHERE id = :id
        ");

        $update->execute([
            "id" => $apiKeyRecord["id"]
        ]);

    } catch (PDOException $e) {
        error_log("API last-used update error: " . $e->getMessage());
    }

    return $apiKeyRecord;
}

// --------------------------------------------------
// REQUIRE SPECIFIC API SCOPE
// --------------------------------------------------

function apiRequireScope(string $requiredScope): array
{
    global $pdo;

    $apiKeyRecord = apiAuthenticate($pdo);

    if (
        !in_array(
            $requiredScope,
            $apiKeyRecord["scopes"],
            true
        )
    ) {
        apiJsonResponse(403, [
            "success" => false,
            "error" => "This API key does not have permission for this endpoint.",
            "required_scope" => $requiredScope
        ]);
    }

    return $apiKeyRecord;
}
