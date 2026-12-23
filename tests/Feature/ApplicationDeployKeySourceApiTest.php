<?php

use App\Models\Application;
use App\Models\Environment;
use App\Models\GithubApp;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\Server;
use App\Models\StandaloneDocker;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function () {
    InstanceSettings::unguarded(fn () => InstanceSettings::firstOrCreate(['id' => 0], ['is_api_enabled' => true]));

    $this->team = Team::factory()->create();
    $this->user = User::factory()->create();
    $this->team->members()->attach($this->user->id, ['role' => 'owner']);
    session(['currentTeam' => $this->team]);
    $this->token = $this->user->createToken('deploy-key-source-test', ['*'])->plainTextToken;

    $server = Server::factory()->create(['team_id' => $this->team->id]);
    $destination = StandaloneDocker::query()->where('server_id', $server->id)->firstOrFail();
    $project = Project::factory()->create(['team_id' => $this->team->id]);
    $environment = Environment::factory()->create(['project_id' => $project->id]);

    $this->githubApp = GithubApp::create([
        'name' => 'org-a',
        'team_id' => $this->team->id,
        'api_url' => 'https://api.github.com',
        'html_url' => 'https://github.com',
        'is_public' => false,
        'app_id' => 1,
        'installation_id' => 1,
    ]);
    $this->deployKey = PrivateKey::factory()->create(['team_id' => $this->team->id, 'is_git_related' => true]);

    $this->application = Application::factory()->create([
        'environment_id' => $environment->id,
        'destination_id' => $destination->id,
        'destination_type' => $destination->getMorphClass(),
        'git_repository' => 'org-a/repository',
        'source_id' => $this->githubApp->id,
        'source_type' => GithubApp::class,
        'repository_project_id' => 111,
        'private_key_id' => null,
    ]);
});

function patchApplicationDeployKey(array $payload)
{
    return test()->withHeaders(['Authorization' => 'Bearer '.test()->token])
        ->patchJson('/api/v1/applications/'.test()->application->uuid, $payload);
}

test('PATCH moves a GitHub App application to a deploy key and an SSH repository', function (string $repository) {
    patchApplicationDeployKey([
        'private_key_uuid' => $this->deployKey->uuid,
        'git_repository' => $repository,
    ])->assertOk();

    $application = $this->application->refresh();
    expect($application->private_key_id)->toBe($this->deployKey->id)
        ->and($application->source_id)->toBeNull()
        ->and($application->source_type)->toBeNull()
        ->and($application->repository_project_id)->toBeNull()
        ->and($application->git_repository)->toBe($repository)
        ->and($application->deploymentType())->toBe('deploy_key');
})->with([
    'ssh with port' => ['ssh://git@code.example.com:2222/acme/repository.git'],
    'scp style' => ['git@code.example.com:acme/repository.git'],
]);

test('PATCH rejects a deploy key while the repository is not an SSH URL', function () {
    patchApplicationDeployKey(['private_key_uuid' => $this->deployKey->uuid])
        ->assertUnprocessable()
        ->assertInvalid(['git_repository']);

    patchApplicationDeployKey([
        'private_key_uuid' => $this->deployKey->uuid,
        'git_repository' => 'https://code.example.com/acme/repository.git',
    ])->assertUnprocessable()->assertInvalid(['git_repository']);

    $application = $this->application->refresh();
    expect($application->private_key_id)->toBeNull()
        ->and($application->source_id)->toBe($this->githubApp->id);
});

test('PATCH rejects a private key of another team', function () {
    $otherKey = PrivateKey::factory()->create(['team_id' => Team::factory()->create()->id]);

    patchApplicationDeployKey([
        'private_key_uuid' => $otherKey->uuid,
        'git_repository' => 'git@code.example.com:acme/repository.git',
    ])->assertNotFound();

    expect($this->application->refresh()->private_key_id)->toBeNull();
});

test('PATCH rejects private_key_uuid together with a source', function () {
    patchApplicationDeployKey([
        'private_key_uuid' => $this->deployKey->uuid,
        'github_app_uuid' => $this->githubApp->uuid,
        'git_repository' => 'git@code.example.com:acme/repository.git',
    ])->assertUnprocessable()->assertInvalid(['private_key_uuid']);

    expect($this->application->refresh()->private_key_id)->toBeNull();
});

test('PATCH rejects a deploy key for applications without a git repository', function (array $attributes) {
    $this->application->forceFill($attributes)->saveQuietly();

    patchApplicationDeployKey([
        'private_key_uuid' => $this->deployKey->uuid,
        'git_repository' => 'git@code.example.com:acme/repository.git',
    ])->assertUnprocessable()->assertInvalid(['private_key_uuid']);

    expect($this->application->refresh()->private_key_id)->toBeNull();
})->with([
    'inline dockerfile' => [['build_pack' => 'dockerfile', 'dockerfile' => "FROM nginx:alpine\n"]],
    'docker image' => [['build_pack' => 'dockerimage']],
]);

test('PATCH moves a deploy key application to a Gitea App and drops the key', function () {
    // A public IP literal: Http::GitSource() pins DNS before Http::fake() answers.
    $giteaApp = \App\Models\GiteaApp::create([
        'name' => 'forgejo',
        'team_id' => $this->team->id,
        'api_url' => 'https://1.1.1.1/api/v1',
        'html_url' => 'https://1.1.1.1',
        'access_token' => 'oauth-token',
        'refresh_token' => 'refresh-token',
        'expires_at' => time() + 3600,
        'is_public' => false,
    ]);
    \Illuminate\Support\Facades\Http::fake([
        'https://1.1.1.1/api/v1/repos/acme/repository' => \Illuminate\Support\Facades\Http::response(['id' => 77, 'full_name' => 'acme/repository', 'owner' => ['login' => 'acme']]),
        '*' => \Illuminate\Support\Facades\Http::response(['message' => 'Not Found'], 404),
    ]);
    $this->application->update([
        'private_key_id' => $this->deployKey->id,
        'source_id' => null,
        'source_type' => null,
        'repository_project_id' => null,
        'git_repository' => 'ssh://git@1.1.1.1:2222/acme/repository.git',
    ]);

    patchApplicationDeployKey(['gitea_app_uuid' => $giteaApp->uuid])
        ->assertUnprocessable()
        ->assertJsonValidationErrors(['git_repository']);
    expect($this->application->refresh()->private_key_id)->toBe($this->deployKey->id);

    patchApplicationDeployKey(['gitea_app_uuid' => $giteaApp->uuid, 'git_repository' => 'acme/repository'])->assertOk();

    $application = $this->application->refresh();
    expect($application->private_key_id)->toBeNull()
        ->and($application->source_id)->toBe($giteaApp->id)
        ->and($application->source_type)->toBe(\App\Models\GiteaApp::class)
        ->and($application->git_repository)->toBe('acme/repository')
        ->and($application->repository_project_id)->toBe(77)
        ->and($application->deploymentType())->toBe('source');
});
