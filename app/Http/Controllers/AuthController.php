<?php

namespace App\Http\Controllers;

use App\Actions\Fortify\PasswordValidationRules;
use App\Actions\Fortify\ResetUserPassword;
use App\Helpers\TokenHelper;
use App\Http\Requests\Api\GrowhitAccessRequest;
use App\Http\Requests\Api\GrowhitRegistrationRequest;
use App\Http\Requests\UpdateUserProfilePhotoRequest;
use App\Http\Requests\UpdateUserVoiceSampleRequest;
use App\Jobs\EnrollUserVoiceSample;
use App\Models\Team;
use App\Models\User;
use App\Services\Billing\AssistantSubscriptionService;
use App\Services\Billing\TeamDefaultPaymentMethodStatus;
use App\Services\GrowhitPlayerRegistration;
use App\Services\MeetingSpeakerLibrary;
use App\Services\TeamClientContextActivator;
use App\Services\TeamModulesByPricingPlanSyncer;
use App\Services\TeamSiteAssistantPromptService;
use App\Support\AuthIntendedUrlGuard;
use App\Support\ChatMessageAvatar;
use App\Support\DemoTeam;
use App\Support\DemoVisitor;
use App\Support\EnsureRegisteredUserRole;
use App\Support\SpamRegistrationName;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AuthController extends Controller
{
    use PasswordValidationRules;

    public function __construct(
        private TeamClientContextActivator $teamClientContextActivator,
    ) {}

    public function register(Request $request)
    {
        $rules = [
            'name' => ['required', 'string', 'max:255', function (string $attribute, mixed $value, \Closure $fail): void
            {
                if (is_string($value) && SpamRegistrationName::isRandomToken($value))
                {
                    $fail('Escribí un nombre real.');
                }
            }],
            'email' => 'required|string|email|max:255|unique:users',
            'password' => 'required|string|min:6',
            'ref' => 'nullable|string|max:64',
        ];

        $messages = [
            'name.required' => 'El campo nombre es obligatorio',
            'name.string' => 'El campo nombre debe ser una cadena de texto',
            'email.required' => 'El campo email es obligatorio',
            'email.string' => 'El campo email debe ser una cadena de texto',
            'email.unique' => 'El email ya está registrado. Por favor, use otro',
            'email.email' => 'El correo electrónico no es válido',
            'password.required' => 'El campo contraseña es obligatorio',
            'password.string' => 'El campo contraseña debe ser una cadena de texto',
            'password.min' => 'La contraseña debe tener al menos 6 caracteres',
        ];

        $validator = Validator::make($request->all(), $rules, $messages);

        if ($validator->fails())
        {
            return response()->json($validator->errors(), 400);
        }

        $user = $this->createAccount($request->name, $request->email, $request->password);
        $this->applyAffiliateReferralFromRequest($request, $user->fresh());

        return $this->registrationResponse($user);
    }

    public function gameLead(GrowhitAccessRequest $request, GrowhitPlayerRegistration $players): JsonResponse
    {
        $players->capture($request->validated('email'), null, $request->validated('game_url'));

        return response()->json(['success' => true], 202);
    }

    public function gameRecommend(GrowhitAccessRequest $request, GrowhitPlayerRegistration $players): JsonResponse
    {
        $players->recommend($request->user(), $request->validated('email'), $request->validated('game_url'));

        return response()->json([
            'success' => true,
            'credits' => (int) config('growhit.referral_credits', 50),
        ], 202);
    }

    public function verifyGame(GrowhitAccessRequest $request, GrowhitPlayerRegistration $players): JsonResponse
    {
        $pending = $players->pending($request->validated('hash'));
        $teammate = ($pending['kind'] ?? '') === 'teammate';

        return response()->json([
            'email' => $pending['email'],
            'existing' => User::query()->whereRaw('LOWER(email) = ?', [$pending['email']])->exists(),
            'referral' => ! empty($pending['referrerId']),
            'teammate' => $teammate,
            'teamName' => $pending['teamName'] ?? null,
            'positionName' => $pending['positionName'] ?? null,
        ])->header('Cache-Control', 'private, no-store');
    }

    public function registerGame(GrowhitRegistrationRequest $request, GrowhitPlayerRegistration $players): JsonResponse
    {
        $profile = $request->validated();
        $user = $players->complete($profile, fn (string $email): User => $this->createAccount(
            $profile['firstName'].' '.$profile['lastName'],
            $email,
            $profile['password'],
        ));

        return $this->registrationResponse($user);
    }

    private function createAccount(string $name, string $email, string $password): User
    {
        $user = User::create(['name' => $name, 'email' => $email, 'password' => Hash::make($password)]);
        $this->createPersonalTeamForApiUser($user);

        return $user;
    }

    private function registrationResponse(User $user): JsonResponse
    {
        event(new Registered($user->fresh()));

        $user->load(['currentTeam', 'roles']);
        $token = $user->createToken('IDONEO Access Token')->plainTextToken;
        $profile = $this->profilePayload($user);

        return response()->json([
            'email' => $user->email,
            'token' => $token,
            'user' => $profile,
            'current_team' => $profile['current_team'],
        ], 200);
    }

    public function login(Request $request, GrowhitPlayerRegistration $players)
    {
        $rules = [
            'email' => 'required',
            'password' => 'required|string',
            'remember_me' => 'boolean',
            'team_id' => 'nullable|integer|exists:teams,id',
            'hash' => ['nullable', 'string', 'regex:/\A[a-f0-9]{64}\z/'],
        ];

        $request->validate($rules);

        $user = User::where('email', $request->email)->first();

        if ($user && Hash::check($request->password, $user->password))
        {
            if ($request->filled('team_id'))
            {
                $this->teamClientContextActivator->activate($user, (int) $request->team_id);
            }

            EnsureRegisteredUserRole::assignIfMissing($user);

            if ($user->currentTeam === null)
            {
                $team = $user->allTeams()->first();
                if ($team !== null)
                {
                    $user->switchTeam($team);
                }
            }

            if ($request->filled('hash'))
            {
                $players->acceptInvite((string) $request->input('hash'), $user);
            }

            $user->load(['currentTeam', 'roles']);
            $token = $user->createToken('IDONEO Access Token')->plainTextToken;
            $profile = $this->profilePayload($user);

            $response = [
                'email' => $user->email,
                'token' => $token,
                'user' => $profile,
                'current_team' => $profile['current_team'],
            ];

            return response()->json($response, 200);
        }

        $response = ['message' => 'Los datos de acceso son incorrectos'];

        return response()->json($response, 401);
    }

    public function loginWithGoogle(Request $request)
    {
        $validated = $request->validate([
            'id_token' => ['required', 'string'],
        ]);

        $identity = $this->googleIdentityFromIdToken($validated['id_token']);
        if ($identity === null)
        {
            return response()->json([
                'message' => 'No se pudo verificar la cuenta de Google.',
            ], 401);
        }

        $user = User::query()->whereRaw('LOWER(email) = ?', [$identity['email']])->first();

        if ($user === null)
        {
            $user = User::create([
                'name' => $identity['name'],
                'email' => $identity['email'],
                'password' => Hash::make(Str::random(40)),
            ]);
            $user->forceFill(['email_verified_at' => now()])->save();

            $this->createPersonalTeamForApiUser($user);
            event(new Registered($user->fresh()));
        }

        EnsureRegisteredUserRole::assignIfMissing($user);

        if ($user->currentTeam === null)
        {
            $team = $user->allTeams()->first();
            if ($team !== null)
            {
                $user->switchTeam($team);
            }
        }

        $user->load(['currentTeam', 'roles']);
        $token = $user->createToken('IDONEO Access Token')->plainTextToken;
        $profile = $this->profilePayload($user);

        return response()->json([
            'email' => $user->email,
            'token' => $token,
            'user' => $profile,
            'current_team' => $profile['current_team'],
        ], 200);
    }

    /**
     * @return array{email: string, name: string}|null
     */
    private function googleIdentityFromIdToken(string $idToken): ?array
    {
        $clientId = (string) config('services.google.client_id');
        if ($clientId === '')
        {
            return null;
        }

        $response = Http::timeout(8)->acceptJson()->get('https://oauth2.googleapis.com/tokeninfo', [
            'id_token' => $idToken,
        ]);

        if (! $response->ok())
        {
            return null;
        }

        $payload = $response->json();
        if (! is_array($payload))
        {
            return null;
        }

        $email = strtolower(trim((string) ($payload['email'] ?? '')));
        $audience = (string) ($payload['aud'] ?? '');
        $issuer = (string) ($payload['iss'] ?? '');
        $verified = filter_var($payload['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN);
        $allowedIssuers = ['accounts.google.com', 'https://accounts.google.com'];

        if ($email === '' || ! $verified || ! hash_equals($clientId, $audience) || ! in_array($issuer, $allowedIssuers, true))
        {
            return null;
        }

        $name = trim((string) ($payload['name'] ?? ''));
        if ($name === '' || SpamRegistrationName::isRandomToken($name))
        {
            $name = Str::before($email, '@');
        }

        return [
            'email' => $email,
            'name' => $name,
        ];
    }

    public function loginWithSignedToken(Request $request)
    {
        $validated = $request->validate([
            'token' => ['required', 'string'],
            'team_id' => ['nullable', 'integer', 'exists:teams,id'],
        ]);

        $user = TokenHelper::validateSignedToken($validated['token']);
        if ($user === null)
        {
            return response()->json([
                'message' => 'Token inválido o expirado',
            ], 401);
        }

        if (! empty($validated['team_id']))
        {
            $this->teamClientContextActivator->activate($user, (int) $validated['team_id']);
        } elseif (! $user->currentTeam)
        {
            $team = $user->allTeams()->first();
            if ($team)
            {
                $user->switchTeam($team);
            }
        }

        EnsureRegisteredUserRole::assignIfMissing($user);
        $user->load(['currentTeam', 'roles']);
        $token = $user->createToken('IDONEO Access Token')->plainTextToken;
        $profile = $this->profilePayload($user);

        return response()->json([
            'email' => $user->email,
            'token' => $token,
            'user' => $profile,
            'current_team' => $profile['current_team'],
        ]);
    }

    public function portalSession(Request $request)
    {
        $secret = (string) config('services.revisionalpha.portal_secret');
        $given = (string) $request->input('secret', '');

        if ($secret === '' || ! hash_equals($secret, $given))
        {
            return response()->json([
                'message' => 'No autorizado',
            ], 401);
        }

        $validated = $request->validate([
            'email' => ['required', 'email'],
            'name' => ['nullable', 'string', 'max:255'],
            'team_id' => ['nullable', 'integer', 'exists:teams,id'],
            'provision' => ['sometimes', 'boolean'],
        ]);

        $user = User::where('email', $validated['email'])->first();
        if ($user === null)
        {
            if (! $request->boolean('provision'))
            {
                return response()->json([
                    'message' => 'No hay una cuenta de IDONEO para este email.',
                ], 404);
            }

            $name = trim((string) ($validated['name'] ?? ''));
            $user = User::create([
                'name' => $name !== '' ? $name : explode('@', $validated['email'])[0],
                'email' => $validated['email'],
                'password' => Hash::make(Str::random(40)),
            ]);
            $this->createPersonalTeamForApiUser($user);
            EnsureRegisteredUserRole::assignIfMissing($user);
        }

        $teamId = (int) ($validated['team_id'] ?? config('organization.revision_alpha_team_id'));
        if ($teamId > 0)
        {
            $this->teamClientContextActivator->ensureClientMembership($user, $teamId);
        } elseif (! $user->currentTeam)
        {
            $team = $user->allTeams()->first();
            if ($team)
            {
                $user->switchTeam($team);
            }
        }

        EnsureRegisteredUserRole::assignIfMissing($user);
        $user->load(['currentTeam', 'roles']);
        $token = $user->createToken('Revision Alpha Portal')->plainTextToken;
        $profile = $this->profilePayload($user);

        return response()->json([
            'email' => $user->email,
            'token' => $token,
            'user' => $profile,
            'current_team' => $profile['current_team'],
        ]);
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json([
            'message' => 'Su sesión se ha cerrado correctamente',
        ]);
    }

    /**
     * Return authenticated user with current team (for API clients e.g. IDONEO app).
     */
    public function user(Request $request)
    {
        return response()->json($this->profilePayload($request->user()));
    }

    public function teams(Request $request)
    {
        $user = $request->user();
        $user->load(['ownedTeams', 'teams']);
        $currentId = (int) $user->current_team_id;

        $teams = $user->allTeams()
            ->unique('id')
            ->values()
            ->map(function (Team $team) use ($user, $currentId)
            {
                $pivotRole = $team->pivot?->role ?? null;

                return [
                    'id' => (int) $team->id,
                    'name' => (string) $team->name,
                    'is_owner' => $user->ownsTeam($team),
                    'is_current' => (int) $team->id === $currentId,
                    'role' => $user->ownsTeam($team) ? 'owner' : (is_string($pivotRole) ? $pivotRole : null),
                ];
            });

        return response()->json([
            'teams' => $teams,
        ]);
    }

    public function switchCurrentTeam(Request $request)
    {
        $validated = $request->validate([
            'team_id' => ['required', 'integer'],
        ]);

        $user = $request->user();
        $team = Team::query()->withoutGlobalScopes()->find($validated['team_id']);

        if (! $team || ! $user->switchTeam($team))
        {
            return response()->json([
                'message' => 'No pertenecés a ese equipo.',
            ], 403);
        }

        $user->unsetRelation('currentTeam');
        $user->unsetRelation('roles');

        return response()->json($this->profilePayload($user->fresh()));
    }

    public function updateProfile(Request $request)
    {
        $user = $request->user();

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:255', 'unique:users,email,'.$user->id],
            'phone' => ['nullable', 'string', 'max:50'],
        ]);

        $phoneDigits = preg_replace('/\D+/', '', (string) ($validated['phone'] ?? ''));

        $user->fill([
            'name' => $validated['name'],
            'email' => $validated['email'],
            'phone' => $phoneDigits !== '' ? (int) $phoneDigits : null,
        ]);
        $user->save();

        return response()->json([
            'success' => true,
            'message' => __('Perfil actualizado correctamente.'),
            'user' => $this->profilePayload($user->fresh(['currentTeam', 'roles'])),
        ]);
    }

    public function showProfilePhoto(Request $request)
    {
        $user = $request->user();
        $path = $user?->profile_photo_path;
        if (! is_string($path) || $path === '')
        {
            return response()->noContent();
        }

        $disk = Storage::disk((string) config('jetstream.profile_photo_disk', 'public'));
        if (! $disk->exists($path))
        {
            return response()->noContent();
        }

        return $disk->response($path);
    }

    public function updateProfilePhoto(UpdateUserProfilePhotoRequest $request)
    {
        $user = $request->user();
        $user->updateProfilePhoto($request->file('photo'));

        return response()->json([
            'success' => true,
            'message' => __('Foto de perfil actualizada.'),
            'user' => $this->profilePayload($user->fresh(['currentTeam', 'roles'])),
        ]);
    }

    public function showCoverPhoto(Request $request)
    {
        $user = $request->user();
        $path = $user?->cover_photo_path;

        if (! is_string($path) || $path === '')
        {
            return response()->noContent();
        }

        $disk = Storage::disk((string) config('jetstream.profile_photo_disk', 'public'));

        if (! $disk->exists($path))
        {
            return response()->noContent();
        }

        return $disk->response($path);
    }

    public function updateCoverPhoto(UpdateUserProfilePhotoRequest $request)
    {
        $user = $request->user();
        $user->updateCoverPhoto($request->file('photo'));

        return response()->json([
            'success' => true,
            'message' => __('Banner actualizado.'),
            'user' => $this->profilePayload($user->fresh(['currentTeam', 'roles'])),
        ]);
    }

    public function deleteCoverPhoto(Request $request)
    {
        $user = $request->user();

        if (! $user)
        {
            return response()->json(['success' => false], 401);
        }

        $user->deleteCoverPhoto();

        return response()->json([
            'success' => true,
            'message' => __('Banner eliminado.'),
            'user' => $this->profilePayload($user->fresh(['currentTeam', 'roles'])),
        ]);
    }

    public function showVoiceSample(Request $request)
    {
        $path = $request->user()?->voice_sample_path;
        if (! is_string($path) || $path === '')
        {
            abort(404);
        }

        $disk = Storage::disk('local');
        if (! $disk->exists($path))
        {
            abort(404);
        }

        return $disk->response($path);
    }

    public function updateVoiceSample(UpdateUserVoiceSampleRequest $request)
    {
        $user = $request->user();
        $user->updateVoiceSample($request->file('voice_sample'));
        EnrollUserVoiceSample::dispatch($user->id);

        return response()->json([
            'success' => true,
            'message' => __('Voice sample saved.'),
            'user' => $this->profilePayload($user->fresh(['currentTeam', 'roles'])),
        ]);
    }

    public function deleteVoiceSample(Request $request, MeetingSpeakerLibrary $library)
    {
        $user = $request->user();
        if (! $user)
        {
            return response()->json(['success' => false], 401);
        }

        $library->forgetUser($user);
        $user->deleteVoiceSample();

        return response()->json([
            'success' => true,
            'message' => __('Voice sample removed.'),
            'user' => $this->profilePayload($user->fresh(['currentTeam', 'roles'])),
        ]);
    }

    public function deleteProfilePhoto(Request $request)
    {
        $user = $request->user();
        if (! $user)
        {
            return response()->json(['success' => false], 401);
        }

        $user->deleteProfilePhoto();

        return response()->json([
            'success' => true,
            'message' => __('Foto de perfil eliminada.'),
            'user' => $this->profilePayload($user->fresh(['currentTeam', 'roles'])),
        ]);
    }

    public function updatePassword(Request $request)
    {
        $user = $request->user();

        $validated = $request->validate([
            'current_password' => ['nullable', 'string'],
            'password' => $this->passwordRules(),
        ]);

        if (! empty($validated['current_password']) && ! Hash::check($validated['current_password'], $user->password))
        {
            throw ValidationException::withMessages([
                'current_password' => [__('La contraseña actual no es correcta.')],
            ]);
        }

        $user->forceFill([
            'password' => Hash::make($validated['password']),
        ])->save();

        return response()->json([
            'success' => true,
            'message' => __('Contraseña actualizada correctamente.'),
        ]);
    }

    public function forgotPassword(Request $request)
    {
        $request->validate([
            'email' => ['required', 'email'],
            'frontend_url' => ['nullable', 'string', 'max:255'],
            'brand' => ['nullable', 'string', 'max:64', 'in:'.implode(',', \App\Support\FrontendAppBrand::allowedKeys())],
        ]);

        Password::sendResetLink($request->only('email'));

        return response()->json([
            'success' => true,
            'message' => __('Te enviamos un enlace para restablecer la contraseña si el email existe.'),
        ]);
    }

    public function resetPassword(Request $request)
    {
        $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'email'],
            'password' => $this->passwordRules(),
        ]);

        $status = Password::reset(
            $request->only('email', 'password', 'password_confirmation', 'token'),
            function (User $user) use ($request): void
            {
                app(ResetUserPassword::class)->reset($user, $request->only('password', 'password_confirmation'));
            },
        );

        if ($status !== Password::PASSWORD_RESET)
        {
            return response()->json([
                'message' => __('No se pudo restablecer la contraseña. El enlace puede haber caducado.'),
            ], 422);
        }

        $user = User::query()->where('email', $request->string('email')->toString())->first();
        if ($user === null)
        {
            return response()->json([
                'message' => __('No se pudo restablecer la contraseña. El enlace puede haber caducado.'),
            ], 422);
        }

        EnsureRegisteredUserRole::assignIfMissing($user);
        $user->load(['currentTeam', 'roles']);
        $token = $user->createToken('IDONEO Access Token')->plainTextToken;
        $profile = $this->profilePayload($user);

        return response()->json([
            'success' => true,
            'message' => __('Contraseña actualizada. Ya estás dentro.'),
            'email' => $user->email,
            'token' => $token,
            'user' => $profile,
            'current_team' => $profile['current_team'],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function profilePayload(User $user): array
    {
        $user->loadMissing(['currentTeam', 'roles']);
        $team = $user->currentTeam;
        $embed = $team ? app(TeamSiteAssistantPromptService::class)->publicEmbedForTeam($team) : null;

        return [
            'id' => $user->id,
            'name' => $user->name,
            'email' => $user->email,
            'phone' => $user->phone !== null ? (string) $user->phone : null,
            'role' => $user->actsAsClientOnTeam($team) ? 'Client' : $this->formatUserRoleLabel($user),
            'membership_role' => $team ? $user->teamRole($team)?->key : null,
            'profile_photo_url' => ChatMessageAvatar::forUser($user)['photo_url'] ?? null,
            'has_voice_sample' => filled($user->voice_sample_path),
            'voice_sample_ready' => filled($user->voice_speaker_id),
            'cover_photo_url' => filled($user->cover_photo_path)
                ? Storage::disk((string) config('jetstream.profile_photo_disk', 'public'))->url($user->cover_photo_path)
                : null,
            'current_team' => $team ? [
                'id' => $team->id,
                'name' => $team->name,
                'slug' => Str::slug($team->name),
                'embed_api_base' => $embed['api_base'] ?? null,
                'is_owner' => $user->ownsTeam($team),
                'can_manage' => $user->canManageTeam($team),
                'apps' => app(AssistantSubscriptionService::class)->appsPayload($team),
                'billing' => [
                    'default_payment_method' => app(TeamDefaultPaymentMethodStatus::class)->forTeam($team),
                ],
            ] : null,
            'provider_team' => $this->providerTeamPayload($user),
        ];
    }

    /**
     * Role on the Revision Alpha team. Independent of current_team_id.
     *
     * @return array{id: int, role: string|null, is_owner: bool}|null
     */
    private function providerTeamPayload(User $user): ?array
    {
        $teamId = (int) config('organization.revision_alpha_team_id', 0);
        $team = $teamId > 0 ? Team::query()->find($teamId) : null;
        if (! $team instanceof Team)
        {
            return null;
        }

        return [
            'id' => $team->id,
            'role' => $user->ownsTeam($team) ? 'owner' : $user->teamRole($team)?->key,
            'is_owner' => $user->ownsTeam($team),
        ];
    }

    private function formatUserRoleLabel(User $user): string
    {
        return $user->roles
            ->pluck('name')
            ->map(fn (string $name) => ucfirst($name))
            ->implode(', ');
    }

    /**
     * Login user with token for auto-access to client area
     */
    public function loginWithToken($token)
    {
        try
        {
            // First check if token was revoked before trying to validate
            $payload = TokenHelper::getTokenPayload($token);
            if ($payload)
            {
                $userId = $payload['user_id'] ?? null;
                $purpose = $payload['purpose'] ?? 'autologin';
                if ($userId)
                {
                    $revocationKey = "user_token_revocation_{$userId}_{$purpose}";
                    $revocationTimestamp = \Illuminate\Support\Facades\Cache::get($revocationKey);
                    if ($revocationTimestamp && isset($payload['iat']) && $payload['iat'] < $revocationTimestamp)
                    {
                        // Token was revoked - show 403
                        abort(403, 'Este link de acceso ha sido revocado y ya no es válido.');
                    }

                    // Also check if individual token was revoked by jti
                    if (isset($payload['jti']))
                    {
                        $revokedKey = 'revoked_token_'.$payload['jti'];
                        if (\Illuminate\Support\Facades\Cache::has($revokedKey))
                        {
                            abort(403, 'Este link de acceso ha sido revocado y ya no es válido.');
                        }
                    }
                }
            }

            // First, try to parse as signed token (new format)
            $user = TokenHelper::validateSignedToken($token);

            // If signed token validation fails, try Sanctum token (legacy)
            if (! $user)
            {
                $user = $this->validateSanctumToken($token);
            }

            if (! $user)
            {
                return redirect()->route('login')->withErrors(['error' => 'Token inválido o expirado']);
            }

            // Log the user in using the session guard
            auth()->login($user, true);
            DemoVisitor::clear(request());

            // Ensure a current team is bound before the dashboard request.
            // Users with null current_team_id otherwise hit 500 until a later request.
            if (! $user->currentTeam)
            {
                $team = $user->allTeams()->first();
                if ($team)
                {
                    $user->switchTeam($team);
                }
            }

            if (! $user->currentTeam)
            {
                DemoTeam::joinUserWithoutTeam($user);
            }

            if (! $user->currentTeam)
            {
                return redirect()->route('error-without-team');
            }

            // Honor url.intended when present; otherwise analytics (no role-based redirect).
            $default = route('dashboard');
            $intended = session()->pull('url.intended', $default);
            $target = AuthIntendedUrlGuard::sanitizeIntendedUrl($intended, $default);

            return redirect()->to($target);
        } catch (\Exception $e)
        {
            \Log::error('Error in token login: '.$e->getMessage());

            return redirect()->route('login')->withErrors(['error' => 'Error al procesar el token']);
        }
    }

    /**
     * Validate Sanctum token (legacy support)
     */
    private function validateSanctumToken($token)
    {
        try
        {
            $accessToken = \Laravel\Sanctum\PersonalAccessToken::findToken($token);

            if (! $accessToken || $accessToken->expires_at < now())
            {
                return null;
            }

            $user = $accessToken->tokenable;

            if ($user)
            {
                // Revoke the token since it was used for single login
                $accessToken->delete();
                \Log::info('Sanctum token validated and revoked', ['user_id' => $user->id]);
            }

            return $user;
        } catch (\Exception $e)
        {
            \Log::error('Error validating Sanctum token: '.$e->getMessage());

            return null;
        }
    }

    /**
     * Auto-login as the admin (owner) of the demo team. Public route for demo access.
     */
    public function demoLogin(): RedirectResponse
    {
        $team = DemoTeam::autoLoginTeam();

        if (! $team)
        {
            return redirect()->route('login')->withErrors(['error' => __('Demo team not found.')]);
        }

        $user = User::withoutGlobalScopes()->find($team->user_id);

        if (! $user)
        {
            return redirect()->route('login')->withErrors(['error' => __('Demo team has no owner.')]);
        }

        auth()->login($user, true);
        $user->forceFill(['current_team_id' => $team->id])->save();
        request()->session()->regenerate();
        DemoVisitor::start(request());

        if ($user->hasRole('admin'))
        {
            return redirect()->route('dashboard');
        }
        if ($user->hasRole('collaborator'))
        {
            return redirect()->route('dashboard.collaborator');
        }
        if ($user->hasRole('client'))
        {
            return redirect()->route('dashboard.client');
        }

        return redirect()->route('dashboard');
    }

    /**
     * Issue a Sanctum token for the demo team owner. Public route for Axis /demo auto-login.
     */
    public function demoApiLogin(): JsonResponse
    {
        $team = DemoTeam::autoLoginTeam();

        if (! $team)
        {
            return response()->json([
                'message' => 'Demo team not found.',
            ], 404);
        }

        $user = User::withoutGlobalScopes()->find($team->user_id);

        if (! $user)
        {
            return response()->json([
                'message' => 'Demo team has no owner.',
            ], 404);
        }

        EnsureRegisteredUserRole::assignIfMissing($user);
        $user->forceFill(['current_team_id' => $team->id])->save();
        $user->unsetRelation('currentTeam');
        $user->load(['currentTeam', 'roles']);
        $token = $user->createToken(DemoVisitor::TOKEN_NAME)->plainTextToken;
        $profile = $this->profilePayload($user);

        return response()->json([
            'email' => $user->email,
            'token' => $token,
            'user' => $profile,
            'current_team' => $profile['current_team'],
        ], 200);
    }

    private function createPersonalTeamForApiUser(User $user): void
    {
        $team = $user->ownedTeams()->save(Team::forceCreate([
            'user_id' => $user->id,
            'name' => explode(' ', $user->name, 2)[0]."'s Team",
            'personal_team' => true,
        ]));

        $user->forceFill([
            'current_team_id' => $team->id,
        ])->save();

        app(TeamModulesByPricingPlanSyncer::class)->syncForHumanoPricingPlan(
            $team,
            (string) config('humano_pricing.registration_team_plan_slug', 'hunter'),
        );
    }

    private function applyAffiliateReferralFromRequest(Request $request, ?User $user): void
    {
        if ($user === null)
        {
            return;
        }

        $ref = trim((string) $request->input('ref', ''));
        if ($ref === '' || ! str_starts_with(strtolower($ref), 'cus_'))
        {
            return;
        }

        $referrer = Team::findByStripeCustomerId($ref);
        $team = $user->currentTeam;
        if ($referrer === null || $team === null || (int) $team->id === (int) $referrer->id)
        {
            return;
        }

        if (trim((string) ($team->referred_by ?? '')) !== '')
        {
            return;
        }

        $team->forceFill(['referred_by' => $ref])->save();
    }
}
