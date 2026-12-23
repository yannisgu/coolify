<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\GiteaApp;
use App\Models\PrivateKey;
use App\Rules\SafeExternalUrl;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use OpenApi\Attributes as OA;

class GiteaController extends Controller
{
    private function removeSensitiveData(GiteaApp $giteaApp, int $teamId): Collection
    {
        $sensitiveFields = ['client_secret', 'access_token', 'refresh_token', 'webhook_secret'];

        if (request()->attributes->get('can_read_sensitive', false) === true && $giteaApp->team_id === $teamId) {
            $giteaApp->makeVisible($sensitiveFields);
        } else {
            $giteaApp->makeHidden($sensitiveFields);
        }

        return serializeApiResponse($giteaApp);
    }

    #[OA\Get(
        summary: 'List',
        description: 'List all Gitea apps for the current team (and system-wide sources).',
        path: '/gitea-apps',
        operationId: 'list-gitea-apps',
        security: [
            ['bearerAuth' => []],
        ],
        tags: ['Gitea Apps'],
        responses: [
            new OA\Response(
                response: 200,
                description: 'List of Gitea apps.',
                content: [
                    new OA\MediaType(
                        mediaType: 'application/json',
                        schema: new OA\Schema(
                            type: 'array',
                            items: new OA\Items(
                                type: 'object',
                                properties: [
                                    'id' => ['type' => 'integer'],
                                    'uuid' => ['type' => 'string'],
                                    'name' => ['type' => 'string'],
                                    'organization' => ['type' => 'string', 'nullable' => true],
                                    'api_url' => ['type' => 'string'],
                                    'html_url' => ['type' => 'string'],
                                    'custom_user' => ['type' => 'string'],
                                    'custom_port' => ['type' => 'integer'],
                                    'client_id' => ['type' => 'string', 'nullable' => true],
                                    'redirect_uri' => ['type' => 'string', 'nullable' => true],
                                    'is_system_wide' => ['type' => 'boolean'],
                                    'is_public' => ['type' => 'boolean'],
                                    'is_connected' => ['type' => 'boolean', 'description' => 'True when the OAuth connection is complete and the source can deploy private repositories.'],
                                    'team_id' => ['type' => 'integer'],
                                ]
                            )
                        )
                    ),
                ]
            ),
            new OA\Response(
                response: 401,
                ref: '#/components/responses/401',
            ),
            new OA\Response(
                response: 400,
                ref: '#/components/responses/400',
            ),
        ]
    )]
    public function list_gitea_apps(Request $request): JsonResponse
    {
        $teamId = getTeamIdFromToken();
        if (is_null($teamId)) {
            return invalidTokenResponse();
        }

        $giteaApps = GiteaApp::where(function ($query) use ($teamId) {
            $query->where('team_id', $teamId)
                ->orWhere('is_system_wide', true);
        })->get();

        return response()->json($giteaApps->map(
            fn (GiteaApp $giteaApp) => $this->removeSensitiveData($giteaApp, $teamId)->put('is_connected', $giteaApp->isConnected())
        ));
    }

    private const WRITABLE_FIELDS = [
        'name',
        'html_url',
        'api_url',
        'custom_user',
        'custom_port',
        'organization',
        'client_id',
        'client_secret',
        'webhook_secret',
        'private_key_uuid',
        'is_system_wide',
    ];

    /**
     * Validation rules for the writable fields; $creating makes name and html_url required.
     *
     * @return array<string, mixed>
     */
    private function sourceRules(bool $creating): array
    {
        return [
            'name' => [$creating ? 'required' : 'sometimes', 'string', 'max:255'],
            'html_url' => [$creating ? 'required' : 'sometimes', 'string', 'url', SafeExternalUrl::forGitSource()],
            'api_url' => ['nullable', 'string', 'url', SafeExternalUrl::forGitSource()],
            'custom_user' => ['sometimes', 'string', 'max:255'],
            'custom_port' => ['sometimes', 'integer', 'min:1', 'max:65535'],
            'organization' => ['nullable', 'string', 'max:255'],
            'client_id' => ['nullable', 'string', 'max:255'],
            'client_secret' => ['nullable', 'string'],
            'webhook_secret' => ['sometimes', 'string', 'min:16'],
            'private_key_uuid' => ['nullable', 'string'],
            'is_system_wide' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * Validate the body against the writable fields. Returns the payload ready for the model, or an error response.
     *
     * @return array<string, mixed>|JsonResponse
     */
    private function validatedSourcePayload(Request $request, int $teamId, bool $creating, ?GiteaApp $giteaApp = null): array|JsonResponse
    {
        $return = validateIncomingRequest($request);
        if ($return instanceof JsonResponse) {
            return $return;
        }

        $allowedFields = self::WRITABLE_FIELDS;
        if (isCloud()) {
            $allowedFields = array_values(array_diff($allowedFields, ['is_system_wide']));
        }

        $validator = customApiValidator($request->all(), $this->sourceRules($creating));
        $extraFields = array_diff(array_keys($request->all()), $allowedFields);
        if ($validator->fails() || ! empty($extraFields)) {
            $errors = $validator->errors();
            foreach ($extraFields as $field) {
                $errors->add($field, 'This field is not allowed.');
            }

            return response()->json([
                'message' => 'Validation failed.',
                'errors' => $errors,
            ], 422);
        }

        $payload = $request->only($allowedFields);

        if (array_key_exists('html_url', $payload)) {
            $payload['html_url'] = rtrim($payload['html_url'], '/');
            // Follow the web URL unless the API URL is set explicitly or was customised before.
            $previousDerived = $giteaApp ? rtrim((string) $giteaApp->html_url, '/').'/api/v1' : null;
            if (! filled($payload['api_url'] ?? null) && ($creating || $giteaApp->api_url === $previousDerived)) {
                $payload['api_url'] = $payload['html_url'].'/api/v1';
            }
        }
        if (filled($payload['api_url'] ?? null)) {
            $payload['api_url'] = rtrim($payload['api_url'], '/');
        } else {
            unset($payload['api_url']);
        }

        if (array_key_exists('private_key_uuid', $payload)) {
            $privateKeyUuid = $payload['private_key_uuid'];
            unset($payload['private_key_uuid']);
            if (filled($privateKeyUuid)) {
                $privateKey = PrivateKey::where('team_id', $teamId)->where('uuid', $privateKeyUuid)->first();
                if (! $privateKey) {
                    return response()->json(['message' => 'Private key not found.'], 404);
                }
                $payload['private_key_id'] = $privateKey->id;
            } else {
                $payload['private_key_id'] = null;
            }
        }

        if (array_key_exists('is_system_wide', $payload)) {
            $payload['is_system_wide'] = filter_var($payload['is_system_wide'], FILTER_VALIDATE_BOOLEAN);
            if ($payload['is_system_wide'] && ! $giteaApp?->is_system_wide) {
                $this->authorize('makeSystemWide', GiteaApp::class);
            }
        }

        return $payload;
    }

    /**
     * The OAuth callback of this instance, which Gitea / Forgejo must list as the redirect URI of the OAuth app.
     */
    private function defaultRedirectUri(): ?string
    {
        $base = rtrim((string) (instanceSettings()->fqdn ?: config('app.url')), '/');

        return $base === '' ? null : $base.'/webhooks/source/gitea/redirect';
    }

    private function teamGiteaApp(string $uuid, int $teamId): ?GiteaApp
    {
        return GiteaApp::where('uuid', $uuid)->where('team_id', $teamId)->first();
    }

    private function sourceResponse(GiteaApp $giteaApp, int $teamId, int $status = 200): JsonResponse
    {
        return response()->json(
            $this->removeSensitiveData($giteaApp, $teamId)
                ->put('is_connected', $giteaApp->isConnected())
                ->put('uses_static_token', $giteaApp->usesStaticToken()),
            $status
        );
    }

    #[OA\Get(
        summary: 'Get',
        description: 'Get a Gitea / Forgejo app of the current team by UUID.',
        path: '/gitea-apps/{uuid}',
        operationId: 'get-gitea-app-by-uuid',
        security: [['bearerAuth' => []]],
        tags: ['Gitea Apps'],
        parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'The Gitea / Forgejo app.'),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
        ]
    )]
    public function gitea_app_by_uuid(Request $request, string $uuid): JsonResponse
    {
        $teamId = getTeamIdFromToken();
        if (is_null($teamId)) {
            return invalidTokenResponse();
        }

        $giteaApp = $this->teamGiteaApp($uuid, (int) $teamId);
        if (! $giteaApp) {
            return response()->json(['message' => 'Gitea app not found.'], 404);
        }

        return $this->sourceResponse($giteaApp, (int) $teamId);
    }

    #[OA\Post(
        summary: 'Create',
        description: 'Create a Gitea / Forgejo app. Connect it afterwards with POST /gitea-apps/{uuid}/connect (an access token) or with the OAuth flow in the UI (client_id and client_secret of an OAuth app whose redirect URI is the returned redirect_uri).',
        path: '/gitea-apps',
        operationId: 'create-gitea-app',
        security: [['bearerAuth' => []]],
        tags: ['Gitea Apps'],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(
                mediaType: 'application/json',
                schema: new OA\Schema(
                    type: 'object',
                    required: ['name', 'html_url'],
                    properties: [
                        'name' => ['type' => 'string'],
                        'html_url' => ['type' => 'string', 'description' => 'Web URL of the instance, e.g. https://codeberg.org.'],
                        'api_url' => ['type' => 'string', 'description' => 'API URL. Defaults to html_url + /api/v1.'],
                        'custom_user' => ['type' => 'string', 'description' => 'SSH user. Default git.'],
                        'custom_port' => ['type' => 'integer', 'description' => 'SSH port. Default 22.'],
                        'organization' => ['type' => 'string', 'nullable' => true, 'description' => 'Comma-separated owners whose repositories the source may deploy. Empty allows all.'],
                        'client_id' => ['type' => 'string', 'nullable' => true, 'description' => 'OAuth app client ID (only for OAuth tokens).'],
                        'client_secret' => ['type' => 'string', 'nullable' => true, 'description' => 'OAuth app client secret (only for OAuth tokens).'],
                        'webhook_secret' => ['type' => 'string', 'description' => 'Secret of the webhooks that call /webhooks/source/gitea/events. Generated when omitted.'],
                        'private_key_uuid' => ['type' => 'string', 'nullable' => true, 'description' => 'Private key used for SSH clones when the source is not connected.'],
                        'is_system_wide' => ['type' => 'boolean'],
                    ],
                ),
            ),
        ),
        responses: [
            new OA\Response(response: 201, description: 'Gitea / Forgejo app created.'),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function create_gitea_app(Request $request): JsonResponse
    {
        $teamId = getTeamIdFromToken();
        if (is_null($teamId)) {
            return invalidTokenResponse();
        }
        $this->authorize('create', GiteaApp::class);

        $payload = $this->validatedSourcePayload($request, (int) $teamId, creating: true);
        if ($payload instanceof JsonResponse) {
            return $payload;
        }

        $giteaApp = GiteaApp::create([
            'custom_user' => 'git',
            'custom_port' => 22,
            'is_system_wide' => false,
            'is_public' => false,
            'redirect_uri' => $this->defaultRedirectUri(),
            ...$payload,
            'webhook_secret' => $payload['webhook_secret'] ?? Str::random(32),
            'team_id' => $teamId,
        ]);

        auditLog('api.gitea_app.created', [
            'team_id' => $teamId,
            'gitea_app_uuid' => $giteaApp->uuid,
            'gitea_app_name' => $giteaApp->name,
        ]);

        return $this->sourceResponse($giteaApp->refresh(), (int) $teamId, 201);
    }

    #[OA\Patch(
        summary: 'Update',
        description: 'Update a Gitea / Forgejo app of the current team.',
        path: '/gitea-apps/{uuid}',
        operationId: 'update-gitea-app-by-uuid',
        security: [['bearerAuth' => []]],
        tags: ['Gitea Apps'],
        parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(
                mediaType: 'application/json',
                schema: new OA\Schema(
                    type: 'object',
                    properties: [
                        'name' => ['type' => 'string'],
                        'html_url' => ['type' => 'string'],
                        'api_url' => ['type' => 'string'],
                        'custom_user' => ['type' => 'string'],
                        'custom_port' => ['type' => 'integer'],
                        'organization' => ['type' => 'string', 'nullable' => true],
                        'client_id' => ['type' => 'string', 'nullable' => true],
                        'client_secret' => ['type' => 'string', 'nullable' => true],
                        'webhook_secret' => ['type' => 'string'],
                        'private_key_uuid' => ['type' => 'string', 'nullable' => true],
                        'is_system_wide' => ['type' => 'boolean'],
                    ],
                ),
            ),
        ),
        responses: [
            new OA\Response(response: 200, description: 'Gitea / Forgejo app updated.'),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function update_gitea_app(Request $request, string $uuid): JsonResponse
    {
        $teamId = getTeamIdFromToken();
        if (is_null($teamId)) {
            return invalidTokenResponse();
        }

        $giteaApp = $this->teamGiteaApp($uuid, (int) $teamId);
        if (! $giteaApp) {
            return response()->json(['message' => 'Gitea app not found.'], 404);
        }
        $this->authorize('update', $giteaApp);

        $payload = $this->validatedSourcePayload($request, (int) $teamId, creating: false, giteaApp: $giteaApp);
        if ($payload instanceof JsonResponse) {
            return $payload;
        }

        $giteaApp->update($payload);

        auditLog('api.gitea_app.updated', [
            'team_id' => $teamId,
            'gitea_app_uuid' => $giteaApp->uuid,
            'gitea_app_name' => $giteaApp->name,
            'changed_fields' => array_values(array_diff(array_keys($request->all()), ['client_secret', 'webhook_secret'])),
        ]);

        return $this->sourceResponse($giteaApp->refresh(), (int) $teamId);
    }

    #[OA\Post(
        summary: 'Connect',
        description: 'Connect a Gitea / Forgejo app with an access token instead of the OAuth flow in the UI. Send a personal access token (scopes read:user, read:organization, read:repository) alone; it is used as is and never refreshed. Or send an OAuth access token with its refresh_token and expires_in; the app then needs client_id and client_secret to refresh it. The token is checked with GET /user before it is stored.',
        path: '/gitea-apps/{uuid}/connect',
        operationId: 'connect-gitea-app-by-uuid',
        security: [['bearerAuth' => []]],
        tags: ['Gitea Apps'],
        parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        requestBody: new OA\RequestBody(
            required: true,
            content: new OA\MediaType(
                mediaType: 'application/json',
                schema: new OA\Schema(
                    type: 'object',
                    required: ['access_token'],
                    properties: [
                        'access_token' => ['type' => 'string'],
                        'refresh_token' => ['type' => 'string', 'nullable' => true],
                        'expires_in' => ['type' => 'integer', 'nullable' => true, 'description' => 'Seconds until the OAuth access token expires.'],
                    ],
                ),
            ),
        ),
        responses: [
            new OA\Response(response: 200, description: 'Connected. The response names the Gitea / Forgejo user of the token in login.'),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 422, ref: '#/components/responses/422'),
        ]
    )]
    public function connect_gitea_app(Request $request, string $uuid): JsonResponse
    {
        $teamId = getTeamIdFromToken();
        if (is_null($teamId)) {
            return invalidTokenResponse();
        }

        $giteaApp = $this->teamGiteaApp($uuid, (int) $teamId);
        if (! $giteaApp) {
            return response()->json(['message' => 'Gitea app not found.'], 404);
        }
        $this->authorize('update', $giteaApp);

        $return = validateIncomingRequest($request);
        if ($return instanceof JsonResponse) {
            return $return;
        }

        $allowedFields = ['access_token', 'refresh_token', 'expires_in'];
        $validator = customApiValidator($request->all(), [
            'access_token' => ['required', 'string'],
            'refresh_token' => ['nullable', 'string'],
            'expires_in' => ['nullable', 'integer', 'min:1'],
        ]);
        $extraFields = array_diff(array_keys($request->all()), $allowedFields);
        if ($validator->fails() || ! empty($extraFields)) {
            $errors = $validator->errors();
            foreach ($extraFields as $field) {
                $errors->add($field, 'This field is not allowed.');
            }

            return response()->json(['message' => 'Validation failed.', 'errors' => $errors], 422);
        }

        $refreshToken = $request->input('refresh_token');
        if (filled($refreshToken) && (blank($giteaApp->client_id) || blank($giteaApp->client_secret))) {
            return response()->json([
                'message' => 'Validation failed.',
                'errors' => ['refresh_token' => ['Set client_id and client_secret on the app first: an OAuth token is refreshed with them.']],
            ], 422);
        }

        try {
            $response = Http::Gitea($giteaApp->apiUrlBase(), $request->input('access_token'))
                ->timeout(10)
                ->get('/user');
        } catch (\Throwable $e) {
            return response()->json(['message' => 'Could not reach the Gitea / Forgejo API: '.$e->getMessage()], 422);
        }

        if (! $response->successful()) {
            return response()->json([
                'message' => 'Validation failed.',
                'errors' => ['access_token' => ['Gitea / Forgejo rejected the token: '.data_get($response->json(), 'message', 'HTTP '.$response->status())]],
            ], 422);
        }

        $giteaApp->update([
            'access_token' => $request->input('access_token'),
            'refresh_token' => filled($refreshToken) ? $refreshToken : null,
            'expires_at' => filled($refreshToken) ? time() + (int) ($request->input('expires_in') ?: 3600) : null,
        ]);

        auditLog('api.gitea_app.connected', [
            'team_id' => $teamId,
            'gitea_app_uuid' => $giteaApp->uuid,
            'gitea_app_name' => $giteaApp->name,
            'static_token' => blank($refreshToken),
        ]);

        return response()->json([
            'message' => 'Gitea app connected.',
            'login' => data_get($response->json(), 'login'),
            'is_connected' => $giteaApp->refresh()->isConnected(),
            'uses_static_token' => $giteaApp->usesStaticToken(),
        ]);
    }

    #[OA\Delete(
        summary: 'Delete',
        description: 'Delete a Gitea / Forgejo app that no application uses.',
        path: '/gitea-apps/{uuid}',
        operationId: 'delete-gitea-app-by-uuid',
        security: [['bearerAuth' => []]],
        tags: ['Gitea Apps'],
        parameters: [new OA\Parameter(name: 'uuid', in: 'path', required: true, schema: new OA\Schema(type: 'string'))],
        responses: [
            new OA\Response(response: 200, description: 'Gitea / Forgejo app deleted.'),
            new OA\Response(response: 401, ref: '#/components/responses/401'),
            new OA\Response(response: 404, ref: '#/components/responses/404'),
            new OA\Response(response: 409, description: 'The app is used by applications.'),
        ]
    )]
    public function delete_gitea_app(string $uuid): JsonResponse
    {
        $teamId = getTeamIdFromToken();
        if (is_null($teamId)) {
            return invalidTokenResponse();
        }

        $giteaApp = $this->teamGiteaApp($uuid, (int) $teamId);
        if (! $giteaApp) {
            return response()->json(['message' => 'Gitea app not found.'], 404);
        }
        $this->authorize('delete', $giteaApp);

        $count = $giteaApp->applications()->count();
        if ($count > 0) {
            return response()->json([
                'message' => "This Gitea app is being used by {$count} application(s). Please delete all applications first.",
            ], 409);
        }

        $name = $giteaApp->name;
        $giteaApp->delete();

        auditLog('api.gitea_app.deleted', [
            'team_id' => $teamId,
            'gitea_app_uuid' => $uuid,
            'gitea_app_name' => $name,
        ]);

        return response()->json(['message' => 'Gitea app deleted.']);
    }
}
