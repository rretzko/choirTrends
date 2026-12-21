<?php

declare(strict_types=1);

/*
|--------------------------------------------------------------------------
| Current Deployment
|--------------------------------------------------------------------------
|
| The git commit and the time it was deployed, shown in the footer. The
| GitHub workflow writes deployment.json just before each Vapor deploy;
| the file is not in git, so both values are null in local development.
|
*/

$path = base_path('deployment.json');
$deployment = is_file($path) ? json_decode((string) file_get_contents($path), true) : null;

return [
    'commit' => $deployment['commit'] ?? null,
    'deployed_at' => $deployment['deployed_at'] ?? null,
];
