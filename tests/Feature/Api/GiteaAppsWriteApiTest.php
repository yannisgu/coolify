<?php

use App\Models\Application;
use App\Models\Environment;
use App\Models\GiteaApp;
use App\Models\InstanceSettings;
use App\Models\PrivateKey;
use App\Models\Project;
use App\Models\Server;
use App\Models\StandaloneDocker;
use App\Models\Team;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

/**
 * Http::GitSource() pins DNS before Http::fake() answers, so use a public IP
 * literal that needs no DNS lookup. No request leaves the test.
 */
const GITEA_WRITE_TEST_URL = 'https://1.1.1.1';

function giteaWriteTestSource(Team $team, array $attributes = []): GiteaApp
{
    return GiteaApp::create([
        'name' => 'Team Gitea',
        'api_url' => GITEA_WRITE_TEST_URL.'/api/v1',
        'html_url' => GITEA_WRITE_TEST_URL,
        'webhook_secret' => 'gitea-webhook-secret',
        'team_id' => $team->id,
        'is_system_wide' => false,
        'is_public' => false,
        ...$attributes,
    ]);
}

beforeEach(function () {
    Queue::fake();
    Server::flushIdentityMap();
    InstanceSettings::forceCreate(['id' => 0, 'is_api_enabled' => true, 'fqdn' => 'https://coolify.example.com']);

    $this->team = Team::factory()->create();
    $this->user = User::factory()->create();
    $this->team->members()->attach($this->user->id, ['role' => 'owner']);
    session(['currentTeam' => $this->team]);
    $this->headers = ['Authorization' => 'Bearer '.$this->user->createToken('gitea-write-test', ['*'])->plainTextToken];
});

describe('POST /api/v1/gitea-apps', function () {
    test('creates a source with derived API URL, SSH defaults, webhook secret and redirect URI', function () {
        $response = $this->withHeaders($this->headers)
            ->postJson('/api/v1/gitea-apps', ['name' => 'Forgejo', 'html_url' => GITEA_WRITE_TEST_URL.'/', 'custom_port' => 2222, 'organization' => 'acme'])
            ->assertCreated()
            ->assertJsonPath('is_connected', false);

        $source = GiteaApp::where('uuid', $response->json('uuid'))->firstOrFail();
        expect($source->team_id)->toBe($this->team->id)
            ->and($source->html_url)->toBe(GITEA_WRITE_TEST_URL)
            ->and($source->api_url)->toBe(GITEA_WRITE_TEST_URL.'/api/v1')
            ->and($source->custom_user)->toBe('git')
            ->and($source->custom_port)->toBe(2222)
            ->and($source->organization)->toBe('acme')
            ->and(strlen((string) $source->webhook_secret))->toBe(32)
            ->and($source->redirect_uri)->toBe('https://coolify.example.com/webhooks/source/gitea/redirect')
            ->and($response->json('webhook_secret'))->toBe($source->webhook_secret);
    });

    test('rejects unknown fields and a missing html_url', function () {
        $this->withHeaders($this->headers)
            ->postJson('/api/v1/gitea-apps', ['name' => 'Forgejo', 'access_token' => 'x'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['html_url', 'access_token']);

        expect(GiteaApp::count())->toBe(0);
    });

    test('accepts only private keys of the team', function () {
        $foreignKey = PrivateKey::factory()->create(['team_id' => Team::factory()->create()->id]);

        $this->withHeaders($this->headers)
            ->postJson('/api/v1/gitea-apps', ['name' => 'Forgejo', 'html_url' => GITEA_WRITE_TEST_URL, 'private_key_uuid' => $foreignKey->uuid])
            ->assertNotFound();

        $ownKey = PrivateKey::factory()->create(['team_id' => $this->team->id]);
        $uuid = $this->withHeaders($this->headers)
            ->postJson('/api/v1/gitea-apps', ['name' => 'Forgejo', 'html_url' => GITEA_WRITE_TEST_URL, 'private_key_uuid' => $ownKey->uuid])
            ->assertCreated()
            ->json('uuid');

        expect(GiteaApp::whereUuid($uuid)->value('private_key_id'))->toBe($ownKey->id);
    });
});

describe('PATCH /api/v1/gitea-apps/{uuid}', function () {
    test('updates fields and moves a derived API URL along with html_url', function () {
        $source = giteaWriteTestSource($this->team);

        $this->withHeaders($this->headers)
            ->patchJson("/api/v1/gitea-apps/{$source->uuid}", ['name' => 'Renamed', 'html_url' => 'https://8.8.8.8', 'client_id' => 'cid', 'client_secret' => 'csecret'])
            ->assertOk()
            ->assertJsonPath('name', 'Renamed');

        $source->refresh();
        expect($source->api_url)->toBe('https://8.8.8.8/api/v1')
            ->and($source->client_id)->toBe('cid')
            ->and($source->client_secret)->toBe('csecret');
    });

    test('keeps a custom API URL when html_url changes', function () {
        $source = giteaWriteTestSource($this->team, ['api_url' => 'https://9.9.9.9/api/v1']);

        $this->withHeaders($this->headers)
            ->patchJson("/api/v1/gitea-apps/{$source->uuid}", ['html_url' => 'https://8.8.8.8'])
            ->assertOk();

        expect($source->refresh()->api_url)->toBe('https://9.9.9.9/api/v1');
    });

    test('returns 404 for a source of another team', function () {
        $source = giteaWriteTestSource(Team::factory()->create(), ['is_system_wide' => true]);

        $this->withHeaders($this->headers)
            ->patchJson("/api/v1/gitea-apps/{$source->uuid}", ['name' => 'Taken'])
            ->assertNotFound();

        expect($source->refresh()->name)->toBe('Team Gitea');
    });
});

describe('POST /api/v1/gitea-apps/{uuid}/connect', function () {
    test('stores a personal access token that is used without refresh', function () {
        $source = giteaWriteTestSource($this->team);
        Http::fake([
            GITEA_WRITE_TEST_URL.'/api/v1/user' => Http::response(['login' => 'coolify-bot']),
            '*' => Http::response(['message' => 'Not Found'], 404),
        ]);

        $this->withHeaders($this->headers)
            ->postJson("/api/v1/gitea-apps/{$source->uuid}/connect", ['access_token' => 'pat-token'])
            ->assertOk()
            ->assertJsonPath('login', 'coolify-bot')
            ->assertJsonPath('is_connected', true)
            ->assertJsonPath('uses_static_token', true);

        $source->refresh();
        expect($source->access_token)->toBe('pat-token')
            ->and($source->refresh_token)->toBeNull()
            ->and($source->expires_at)->toBeNull()
            ->and($source->isConnected())->toBeTrue()
            ->and(generateGiteaCloneToken($source))->toBe('pat-token');
        Http::assertSent(fn ($request) => $request->url() === GITEA_WRITE_TEST_URL.'/api/v1/user'
            && $request->hasHeader('Authorization', 'Bearer pat-token'));
        Http::assertNotSent(fn ($request) => str_contains($request->url(), '/login/oauth/access_token'));
    });

    test('rejects a token that Gitea refuses and keeps the source unconnected', function () {
        $source = giteaWriteTestSource($this->team);
        Http::fake(['*' => Http::response(['message' => 'user does not exist'], 401)]);

        $this->withHeaders($this->headers)
            ->postJson("/api/v1/gitea-apps/{$source->uuid}/connect", ['access_token' => 'bad'])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['access_token']);

        expect($source->refresh()->access_token)->toBeNull();
    });

    test('stores an OAuth token with refresh token and expiry when the source has OAuth credentials', function () {
        $source = giteaWriteTestSource($this->team);
        Http::fake([GITEA_WRITE_TEST_URL.'/api/v1/user' => Http::response(['login' => 'someone'])]);

        $this->withHeaders($this->headers)
            ->postJson("/api/v1/gitea-apps/{$source->uuid}/connect", ['access_token' => 'oauth', 'refresh_token' => 'refresh', 'expires_in' => 600])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['refresh_token']);

        $source->update(['client_id' => 'cid', 'client_secret' => 'csecret']);
        $this->withHeaders($this->headers)
            ->postJson("/api/v1/gitea-apps/{$source->uuid}/connect", ['access_token' => 'oauth', 'refresh_token' => 'refresh', 'expires_in' => 600])
            ->assertOk()
            ->assertJsonPath('uses_static_token', false);

        $source->refresh();
        expect($source->refresh_token)->toBe('refresh')
            ->and($source->expires_at)->toBeGreaterThan(time() + 500)
            ->and($source->isConnected())->toBeTrue();
    });

    test('lets a token-connected source create an application', function () {
        $source = giteaWriteTestSource($this->team, ['access_token' => 'pat-token']);
        $server = Server::factory()->create(['team_id' => $this->team->id]);
        $project = Project::factory()->create(['team_id' => $this->team->id]);
        $environment = Environment::factory()->create(['project_id' => $project->id]);
        StandaloneDocker::where('server_id', $server->id)->firstOrFail();
        Http::fake([
            GITEA_WRITE_TEST_URL.'/api/v1/repos/acme/app' => Http::response(['id' => 7, 'full_name' => 'acme/app', 'owner' => ['login' => 'acme']]),
            '*' => Http::response(['message' => 'Not Found'], 404),
        ]);

        $uuid = $this->withHeaders($this->headers)
            ->postJson('/api/v1/applications/private-gitea-app', [
                'project_uuid' => $project->uuid,
                'environment_uuid' => $environment->uuid,
                'server_uuid' => $server->uuid,
                'gitea_app_uuid' => $source->uuid,
                'git_repository' => 'acme/app',
                'git_branch' => 'main',
                'build_pack' => 'nixpacks',
                'ports_exposes' => '3000',
                'autogenerate_domain' => false,
            ])
            ->assertCreated()
            ->json('uuid');

        $application = Application::whereUuid($uuid)->firstOrFail();
        expect($application->source_id)->toBe($source->id)
            ->and($application->repository_project_id)->toBe(7);
    });
});

describe('DELETE /api/v1/gitea-apps/{uuid}', function () {
    test('deletes an unused source and refuses one in use', function () {
        $unused = giteaWriteTestSource($this->team);
        $this->withHeaders($this->headers)->deleteJson("/api/v1/gitea-apps/{$unused->uuid}")->assertOk();
        expect(GiteaApp::whereKey($unused->id)->exists())->toBeFalse();

        $used = giteaWriteTestSource($this->team);
        Application::factory()->create(['source_id' => $used->id, 'source_type' => GiteaApp::class]);
        $this->withHeaders($this->headers)->deleteJson("/api/v1/gitea-apps/{$used->uuid}")->assertStatus(409);
        expect(GiteaApp::whereKey($used->id)->exists())->toBeTrue();
    });
});
