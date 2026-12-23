<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Project;
use App\Repositories\ProjectRepository;
use App\Services\HelperException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class ProjectController extends Controller
{
    public function __construct(private readonly ProjectRepository $projects)
    {
    }

    private function validated(Request $request, ?Project $project = null): array
    {
        $request->merge([
            'name' => trim((string) $request->input('name')),
            'folder' => rtrim(trim((string) $request->input('folder')), '/') ?: null,
            'site_ids' => array_values(array_filter((array) $request->input('site_ids', []), fn ($id) => $id !== '' && $id !== null)),
        ]);

        return $request->validate([
            'name' => ['required', 'string', 'max:100', Rule::unique('projects', 'name')->ignore($project?->id)],
            'folder' => ['nullable', 'string', 'max:500', Rule::unique('projects', 'folder')->ignore($project?->id), 'regex:#^/[A-Za-z0-9._/-]*$#', 'not_regex:#(^|/)\.\.(/|$)#'],
            'site_ids' => 'array',
            'site_ids.*' => 'integer|exists:sites,id',
            'notes' => 'nullable|string|max:2000',
        ], ['folder.regex' => 'The folder must be an absolute path, e.g. /var/www/sites/pay4me.', 'folder.not_regex' => 'The folder cannot contain "..".', 'folder.unique' => 'Another project already has this folder.']);
    }

    public function store(Request $request): JsonResponse
    {
        $project = $this->projects->save(null, $this->validated($request));

        return response()->json(['message' => "Project {$project->name} created.", 'id' => $project->id,
            'redirect_to' => "/projects/{$project->id}/show"]);
    }

    public function update(Request $request, Project $project): JsonResponse
    {
        $project = $this->projects->save($project, $this->validated($request, $project));

        return response()->json(['message' => 'Project saved.', 'id' => $project->id, 'redirect_to' => "/projects/{$project->id}/show"]);
    }

    public function destroy(Project $project): JsonResponse
    {
        $count = $this->projects->destroy($project);

        return response()->json(['message' => "Project {$project->name} deleted. Its {$count} site(s) are still there, without a project.",
            'redirect_to' => '/projects']);
    }

    public function detect(): JsonResponse
    {
        $r = $this->projects->detect();

        return response()->json(['message' => "{$r['created']} project(s) created from the server folders, {$r['grouped']} site(s) grouped into them.",
            'redirect_to' => '/projects']);
    }

    public function deploy(Request $request, Project $project): JsonResponse
    {
        try {
            $count = $this->projects->deploy($project, $request->user()?->id);
        } catch (HelperException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        return response()->json(['message' => "Running {$project->name}'s {$count} all.sh one after another — follow them below.",
            'redirect_to' => "/projects/{$project->id}/show"]);
    }
}
