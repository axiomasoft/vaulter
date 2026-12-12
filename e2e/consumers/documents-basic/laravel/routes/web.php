<?php

declare(strict_types=1);

use App\Models\Project;
use App\Models\User;
use App\Office\OfficeProject;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Vaulter\Drive\Facades\Vaulter;

Route::get('/', function () {
    $path = public_path('app/index.html');
    abort_unless(is_file($path), 404);

    return response((string) file_get_contents($path), 200, ['Content-Type' => 'text/html; charset=UTF-8']);
});

Route::post('/projects/{project}/open', function (Request $request, Project $project, OfficeProject $office) {
    $actor = $request->user();
    $isOwner = $actor->getKey() === $project->owner_id;
    abort_unless($isOwner || $actor->getKey() === $project->reviewer_id, 403);

    $materials = $office->open(
        project: $project,
        actor: $actor,
        templateVersion: 'v1',
        memo: ['type' => 'doc', 'content' => [
            ['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Review the estimate']]],
        ]],
        reviewer: User::query()->findOrFail($project->reviewer_id),
        createMissing: $isOwner,
    );

    return ['driveId' => $isOwner ? Vaulter::findDrive($project)?->snapshot()->id : null] + $materials;
})->middleware('auth.basic');
