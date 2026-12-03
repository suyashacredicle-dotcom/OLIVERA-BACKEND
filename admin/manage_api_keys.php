
<?php

// --------------------------------------------------
// OLIVERA API KEY MANAGEMENT
// --------------------------------------------------

require_once __DIR__ . "/../includes/permissions.php";
require_once __DIR__ . "/../config/database.php";
require_once __DIR__ . "/../includes/activity_logger.php";

requirePermission("manage_api_keys");

// --------------------------------------------------
// SECURITY HEADERS
// --------------------------------------------------

if (!headers_sent()) {
    header("X-Content-Type-Options: nosniff");
    header("X-Frame-Options: SAMEORIGIN");
    header("Referrer-Policy: strict-origin-when-cross-origin");
    header("Cache-Control: no-store, no-cache, must-revalidate, max-age=0");
    header("Pragma: no-cache");
}

// --------------------------------------------------
// ESCAPE OUTPUT
// --------------------------------------------------

function apiKeyEscape($value): string
{
    return htmlspecialchars(
        (string)$value,
        ENT_QUOTES | ENT_SUBSTITUTE,
        "UTF-8"
    );
}

// --------------------------------------------------
// CSRF TOKEN
// --------------------------------------------------

if (
    empty($_SESSION["csrf_token"]) ||
    !is_string($_SESSION["csrf_token"])
) {
    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));
}

// --------------------------------------------------
// FLASH MESSAGES
// --------------------------------------------------

$message = $_SESSION["api_key_message"] ?? "";
$messageType = $_SESSION["api_key_message_type"] ?? "success";
$oneTimeSecret = $_SESSION["api_key_one_time_secret"] ?? null;

unset(
    $_SESSION["api_key_message"],
    $_SESSION["api_key_message_type"],
    $_SESSION["api_key_one_time_secret"]
);

// --------------------------------------------------
// VALIDATE CSRF
// --------------------------------------------------

function apiKeyValidateCsrf(): void
{
    $submitted = $_POST["csrf_token"] ?? "";
    $stored = $_SESSION["csrf_token"] ?? "";

    if (
        !is_string($submitted) ||
        !is_string($stored) ||
        !hash_equals($stored, $submitted)
    ) {
        http_response_code(403);
        exit("Invalid request. Please reload the page.");
    }
}

// --------------------------------------------------
// CREATE API KEY
// --------------------------------------------------

if (
    $_SERVER["REQUEST_METHOD"] === "POST" &&
    isset($_POST["create_api_key"])
) {

    apiKeyValidateCsrf();

    $name = $_POST["name"] ?? "";
    $expiry = $_POST["expiry"] ?? "90";

    if (!is_string($name) || !is_string($expiry)) {

        $_SESSION["api_key_message"] = "Invalid input.";
        $_SESSION["api_key_message_type"] = "error";

    } else {

        $name = trim($name);

        $allowedExpiry = ["30", "90", "180", "365", "never"];

        if ($name === "") {

            $_SESSION["api_key_message"] = "Please enter a key name.";
            $_SESSION["api_key_message_type"] = "error";

        } elseif (strlen($name) > 100) {

            $_SESSION["api_key_message"] =
                "Key name cannot exceed 100 characters.";

            $_SESSION["api_key_message_type"] = "error";

        } elseif (!in_array($expiry, $allowedExpiry, true)) {

            $_SESSION["api_key_message"] = "Invalid expiration selection.";
            $_SESSION["api_key_message_type"] = "error";

        } else {

            try {

                // Generate 256-bit cryptographically secure secret.
                $secret = bin2hex(random_bytes(32));

                // Prefix identifies the credential type.
                $apiKey = "oliv_" . $secret;

                // Store only its SHA-256 hash.
                $keyHash = hash("sha256", $apiKey);

                $keyPrefix = substr($apiKey, 0, 12);

                $expiresAt = null;

                if ($expiry !== "never") {
                    $days = (int)$expiry;

                    $expiresAt = (new DateTimeImmutable(
                        "now",
                        new DateTimeZone("UTC")
                    ))
                    ->modify("+{$days} days")
                    ->format("Y-m-d H:i:s");
                }

                $adminId = (int)$_SESSION["admin_id"];

                // Initial scopes are deliberately minimal.
                // Actual endpoint permissions will be enforced
                // by the API middleware we add next.
                $scopes = json_encode(
                    ["health:read"],
                    JSON_THROW_ON_ERROR
                );

                $stmt = $pdo->prepare("
                    INSERT INTO api_keys
                    (
                        admin_id,
                        name,
                        key_prefix,
                        key_hash,
                        scopes,
                        expires_at
                    )
                    VALUES
                    (
                        :admin_id,
                        :name,
                        :key_prefix,
                        :key_hash,
                        :scopes,
                        :expires_at
                    )
                ");

                $stmt->execute([
                    ":admin_id" => $adminId,
                    ":name" => $name,
                    ":key_prefix" => $keyPrefix,
                    ":key_hash" => $keyHash,
                    ":scopes" => $scopes,
                    ":expires_at" => $expiresAt
                ]);

                logActivity(
                    $pdo,
                    "API_KEY_CREATED",
                    "Created API key named: " . $name
                );

                $_SESSION["api_key_one_time_secret"] = $apiKey;

                $_SESSION["api_key_message"] =
                    "API key created successfully. Copy it now; it will not be shown again.";

                $_SESSION["api_key_message_type"] = "success";

            } catch (Throwable $e) {

                error_log("API key creation failed: " . $e->getMessage());

                $_SESSION["api_key_message"] =
                    "Unable to create API key. Please try again.";

                $_SESSION["api_key_message_type"] = "error";
            }
        }
    }

    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));

    header("Location: manage_api_keys.php");
    exit;
}

// --------------------------------------------------
// REVOKE API KEY
// --------------------------------------------------

if (
    $_SERVER["REQUEST_METHOD"] === "POST" &&
    isset($_POST["revoke_api_key"])
) {

    apiKeyValidateCsrf();

    $keyId = filter_var(
        $_POST["key_id"] ?? null,
        FILTER_VALIDATE_INT
    );

    if (!$keyId || $keyId <= 0) {

        $_SESSION["api_key_message"] = "Invalid API key selected.";
        $_SESSION["api_key_message_type"] = "error";

    } else {

        try {

            $stmt = $pdo->prepare("
                UPDATE api_keys
                SET revoked_at = UTC_TIMESTAMP()
                WHERE id = ?
                  AND revoked_at IS NULL
            ");

            $stmt->execute([$keyId]);

            if ($stmt->rowCount() > 0) {

                logActivity(
                    $pdo,
                    "API_KEY_REVOKED",
                    "Revoked API key record ID: " . (int)$keyId
                );

                $_SESSION["api_key_message"] =
                    "API key revoked successfully.";

                $_SESSION["api_key_message_type"] = "success";

            } else {

                $_SESSION["api_key_message"] =
                    "Key not found or already revoked.";

                $_SESSION["api_key_message_type"] = "error";
            }

        } catch (Throwable $e) {

            error_log("API key revocation failed: " . $e->getMessage());

            $_SESSION["api_key_message"] =
                "Unable to revoke API key.";

            $_SESSION["api_key_message_type"] = "error";
        }
    }

    $_SESSION["csrf_token"] = bin2hex(random_bytes(32));

    header("Location: manage_api_keys.php");
    exit;
}

// --------------------------------------------------
// LOAD API KEYS
// --------------------------------------------------

try {

    $stmt = $pdo->query("
        SELECT
            id,
            admin_id,
            name,
            key_prefix,
            scopes,
            created_at,
            expires_at,
            last_used_at,
            revoked_at
        FROM api_keys
        ORDER BY id DESC
    ");

    $apiKeys = $stmt->fetchAll(PDO::FETCH_ASSOC);

} catch (Throwable $e) {

    error_log("API key listing failed: " . $e->getMessage());

    http_response_code(500);
    exit("Unable to load API keys.");
}

// --------------------------------------------------
// DETERMINE STATUS
// --------------------------------------------------

function apiKeyStatus(array $key): string
{
    if (!empty($key["revoked_at"])) {
        return "Revoked";
    }

    if (
        !empty($key["expires_at"]) &&
        strtotime($key["expires_at"] . " UTC") <= time()
    ) {
        return "Expired";
    }

    return "Active";
}

?>

<!DOCTYPE html>
<html lang="en">

<head>

<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1">

<title>API Keys | Olivera Admin</title>

<link rel="stylesheet" href="assets/css/admin.css">
<link rel="stylesheet" href="assets/css/admin-sidebar.css">

<style>

:root {
    --navy: #071b38;
    --navy-light: #102b50;
    --gold: #d6a63b;
    --gold-light: #edca76;
    --ivory: #f7f5ef;
    --text: #172b46;
    --muted: #68768a;
    --border: #e9e2d4;
}

* {
    box-sizing: border-box;
}

body {
    margin: 0;
    background: var(--ivory);
    color: var(--text);
    font-family: "Segoe UI", Arial, sans-serif;
}

.main-content {
    width: calc(100% - 255px);
    min-height: 100vh;
    margin-left: 255px;
    padding: 28px;
}

.page-container {
    max-width: 1500px;
    margin: auto;
}

.page-header {
    padding: 25px 28px;
    margin-bottom: 25px;
    background: linear-gradient(120deg, var(--navy), var(--navy-light));
    border-radius: 13px;
    color: white;
}

.page-header h1 {
    margin: 0 0 8px;
    font-size: 26px;
}

.page-header p {
    margin: 0;
    color: #d7dfeb;
    font-size: 13px;
    line-height: 1.6;
}

.card {
    padding: 25px;
    margin-bottom: 24px;
    background: white;
    border: 1px solid var(--border);
    border-radius: 12px;
    box-shadow: 0 3px 12px rgba(7,27,56,.035);
}

.card h2 {
    margin: 0 0 8px;
    color: var(--navy);
    font-size: 20px;
}

.description {
    margin: 0 0 22px;
    color: var(--muted);
    font-size: 13px;
    line-height: 1.6;
}

.form-grid {
    display: grid;
    grid-template-columns: 2fr 1fr;
    gap: 20px;
}

label {
    display: block;
    margin-bottom: 8px;
    font-size: 13px;
    font-weight: 700;
}

input,
select {
    width: 100%;
    height: 45px;
    padding: 0 12px;
    border: 1px solid var(--border);
    border-radius: 8px;
    background: white;
}

input:focus,
select:focus {
    outline: none;
    border-color: var(--gold);
    box-shadow: 0 0 0 3px rgba(214,166,59,.12);
}

.button {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-height: 43px;
    padding: 0 18px;
    border: 1px solid var(--gold);
    border-radius: 8px;
    background: linear-gradient(120deg,var(--gold-light),var(--gold));
    color: var(--navy);
    font-weight: 750;
    cursor: pointer;
    text-decoration: none;
}

.button-danger {
    border: 1px solid #e4b6b2;
    background: #fff1ef;
    color: #9b3028;
}

.message {
    padding: 15px;
    margin-bottom: 20px;
    border-radius: 8px;
    line-height: 1.5;
    font-size: 13px;
}

.success {
    background: #edf7ee;
    border: 1px solid #c9e5cf;
    color: #27653a;
}

.error {
    background: #fbefed;
    border: 1px solid #efcfca;
    color: #a33128;
}

.secret-box {
    padding: 18px;
    border: 1px solid var(--gold);
    background: #fffaf0;
    border-radius: 10px;
    overflow-wrap: anywhere;
}

.secret-box code {
    display: block;
    padding: 13px;
    margin: 12px 0;
    background: white;
    border: 1px solid var(--border);
    border-radius: 6px;
    font-size: 13px;
}

.warning {
    color: #9b3028;
    font-weight: 700;
    font-size: 13px;
}

.table-wrap {
    width: 100%;
    overflow-x: auto;
}

table {
    width: 100%;
    border-collapse: collapse;
    min-width: 850px;
}

th,
td {
    padding: 13px 12px;
    border-bottom: 1px solid var(--border);
    text-align: left;
    vertical-align: middle;
    font-size: 13px;
}

th {
    background: #faf8f2;
    color: var(--navy);
}

.status {
    display: inline-block;
    padding: 5px 10px;
    border-radius: 30px;
    font-size: 11px;
    font-weight: 750;
}

.status-active {
    background: #e8f6eb;
    color: #23733b;
}

.status-expired {
    background: #fff2d8;
    color: #875c0b;
}

.status-revoked {
    background: #fde8e6;
    color: #9b3028;
}

.inline-form {
    display: inline;
}

.muted {
    color: var(--muted);
    font-size: 12px;
}

.bottom-link {
    color: var(--navy);
    font-weight: 700;
    text-decoration: none;
}

@media(max-width:1000px) {
    .main-content {
        width: calc(100% - 220px);
        margin-left: 220px;
        padding: 20px;
    }
}

@media(max-width:700px) {
    .main-content {
        width: 100%;
        margin-left: 0;
        padding: 15px;
    }

    .form-grid {
        grid-template-columns: 1fr;
    }

    .card {
        padding: 18px;
    }
}

</style>

</head>

<body>

<?php require __DIR__ . "/includes/admin_sidebar.php"; ?>

<main class="main-content">

<div class="page-container">

<header class="page-header">
    <h1>API Key Management</h1>
    <p>Create and revoke credentials for approved integrations with the Olivera backend.</p>
</header>

<?php if ($message !== ""): ?>
<div class="message <?php echo $messageType === "error" ? "error" : "success"; ?>">
    <?php echo apiKeyEscape($message); ?>
</div>
<?php endif; ?>

<?php if (is_string($oneTimeSecret) && $oneTimeSecret !== ""): ?>

<section class="card">

    <h2>Your new API key</h2>

    <div class="secret-box">

        <p><strong>Copy this key now.</strong> It will not be stored or displayed again.</p>

        <code id="newApiKey"><?php echo apiKeyEscape($oneTimeSecret); ?></code>

        <button
            type="button"
            class="button"
            onclick="copyApiKey()"
        >
            Copy API Key
        </button>

        <p class="warning">
            Treat this credential like a password. Do not share it publicly,
            commit it to Git, or place it in frontend JavaScript.
        </p>

    </div>

</section>

<?php endif; ?>

<section class="card">

    <h2>Create API Key</h2>

    <p class="description">
        Generate a private backend credential. The secret is displayed only once.
    </p>

    <form method="POST">

        <input
            type="hidden"
            name="csrf_token"
            value="<?php echo apiKeyEscape($_SESSION["csrf_token"]); ?>"
        >

        <div class="form-grid">

            <div>
                <label for="name">Key name / integration</label>

                <input
                    type="text"
                    id="name"
                    name="name"
                    maxlength="100"
                    placeholder="Example: CRM integration"
                    required
                >
            </div>

            <div>
                <label for="expiry">Expiration</label>

                <select id="expiry" name="expiry">
                    <option value="30">30 days</option>
                    <option value="90" selected>90 days</option>
                    <option value="180">180 days</option>
                    <option value="365">1 year</option>
                    <option value="never">Never expires</option>
                </select>
            </div>

        </div>

        <p style="margin-top:22px">
            <button
                class="button"
                type="submit"
                name="create_api_key"
                value="1"
            >
                + Generate API Key
            </button>
        </p>

    </form>

</section>

<section class="card">

    <h2>Existing API Keys</h2>

    <p class="description">
        Secrets are never displayed in this list. Revoke any credential that
        is no longer required or may have been exposed.
    </p>

    <div class="table-wrap">

        <table>

            <thead>
                <tr>
                    <th>Name</th>
                    <th>Prefix</th>
                    <th>Created</th>
                    <th>Expires</th>
                    <th>Last Used</th>
                    <th>Status</th>
                    <th>Action</th>
                </tr>
            </thead>

            <tbody>

            <?php if (empty($apiKeys)): ?>

                <tr>
                    <td colspan="7">No API keys have been created.</td>
                </tr>

            <?php else: ?>

                <?php foreach ($apiKeys as $key): ?>

                    <?php $status = apiKeyStatus($key); ?>

                    <tr>

                        <td>
                            <strong><?php echo apiKeyEscape($key["name"]); ?></strong>
                            <div class="muted">ID: <?php echo (int)$key["id"]; ?></div>
                        </td>

                        <td>
                            <code><?php echo apiKeyEscape($key["key_prefix"]); ?>…</code>
                        </td>

                        <td><?php echo apiKeyEscape($key["created_at"]); ?></td>

                        <td>
                            <?php echo $key["expires_at"] ? apiKeyEscape($key["expires_at"]) : "Never"; ?>
                        </td>

                        <td>
                            <?php echo $key["last_used_at"] ? apiKeyEscape($key["last_used_at"]) : "Not used"; ?>
                        </td>

                        <td>
                            <span class="status status-<?php echo strtolower(apiKeyEscape($status)); ?>">
                                <?php echo apiKeyEscape($status); ?>
                            </span>
                        </td>

                        <td>

                            <?php if ($status === "Active"): ?>

                                <form
                                    method="POST"
                                    class="inline-form"
                                    onsubmit="return confirm('Revoke this API key? Applications using it will lose access.');"
                                >

                                    <input
                                        type="hidden"
                                        name="csrf_token"
                                        value="<?php echo apiKeyEscape($_SESSION["csrf_token"]); ?>"
                                    >

                                    <input
                                        type="hidden"
                                        name="key_id"
                                        value="<?php echo (int)$key["id"]; ?>"
                                    >

                                    <button
                                        type="submit"
                                        name="revoke_api_key"
                                        value="1"
                                        class="button button-danger"
                                    >
                                        Revoke
                                    </button>

                                </form>

                            <?php else: ?>

                                <span class="muted">Unavailable</span>

                            <?php endif; ?>

                        </td>

                    </tr>

                <?php endforeach; ?>

            <?php endif; ?>

            </tbody>

        </table>

    </div>

</section>

<a href="dashboard.php" class="bottom-link">
    ← Back to Dashboard
</a>

</div>
</main>

<script>

function copyApiKey() {

    const keyElement = document.getElementById("newApiKey");

    if (!keyElement) {
        return;
    }

    const value = keyElement.textContent.trim();

    navigator.clipboard.writeText(value)
        .then(function() {
            alert("API key copied.");
        })
        .catch(function() {
            alert("Clipboard access failed. Please select and copy the key manually.");
        });
}

</script>

</body>
</html>

