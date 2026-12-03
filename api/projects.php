
<?php

require_once __DIR__ . "/../config/database.php";

header("Content-Type: application/json; charset=utf-8");
header("X-Content-Type-Options: nosniff");
header("Cache-Control: no-store");

try {

    $stmt = $pdo->prepare("
        SELECT
            id,
            title,
            slug,
            short_description,
            hero_description,
            card_image,
            detail_image,
            intro_label,
            intro_heading,
            intro_content,
            advantages_heading,
            advantages_description,
            advantages_json,
            cta_heading,
            cta_description,
            sort_order
        FROM projects
        WHERE status = 'published'
        ORDER BY sort_order ASC, id DESC
        LIMIT 500
    ");

    $stmt->execute();

    $projects = $stmt->fetchAll(PDO::FETCH_ASSOC);

    foreach ($projects as &$project) {

        $project["id"] = (int) $project["id"];
        $project["sort_order"] = (int) $project["sort_order"];

        $advantages = json_decode(
            $project["advantages_json"] ?? "[]",
            true
        );

        $project["advantages"] = is_array($advantages)
            ? $advantages
            : [];

        unset($project["advantages_json"]);
    }

    unset($project);

    echo json_encode([
        "success" => true,
        "count" => count($projects),
        "data" => $projects
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

} catch (Throwable $e) {

    error_log("Projects API error: " . $e->getMessage());

    http_response_code(500);

    echo json_encode([
        "success" => false,
        "message" => "Unable to retrieve projects."
    ]);
}
