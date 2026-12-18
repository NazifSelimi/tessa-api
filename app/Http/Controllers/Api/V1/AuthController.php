<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ForgotPasswordRequest;
use App\Http\Requests\Api\V1\ChangePasswordRequest;
use App\Http\Requests\Api\V1\LoginRequest;
use App\Http\Requests\Api\V1\ProfileUpdateRequest;
use App\Http\Requests\Api\V1\RegisterRequest;
use App\Http\Requests\Api\V1\ResetPasswordRequest;
use App\Http\Resources\UserResource;
use App\Mail\PasswordResetMail;
use App\Models\User;
use App\Support\AccessTokens;
use App\Support\AppleIdentityToken;
use Laravel\Sanctum\PersonalAccessToken;
use App\Support\ApiResponse;
use App\Support\PhoneLogin;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

class AuthController extends Controller
{
    private const SOCIAL_PROVIDERS = ['google', 'facebook'];

    public function login(LoginRequest $request)
    {
        $request->authenticate();

        $user = $request->user();

        $token = AccessTokens::issue($user, 'api');

        return ApiResponse::ok([
            'token' => $token,
            'user' => new UserResource($user),
        ]);
    }

    public function register(RegisterRequest $request)
    {
        $data = $request->validated();

        $user = new User();
        $user->first_name = $data['first_name'];
        $user->last_name = $data['last_name'];
        $user->email = $data['email'];
        $user->phone = $data['phone'];
        $user->address = $data['address'];
        $user->city = $data['city'];
        $user->postcode = $data['postcode'];
        $user->password = Hash::make($data['password']);
        $this->synchronizePhoneLogin($user, $data['phone']);
        $user->save();

        $token = AccessTokens::issue($user, 'api');

        return ApiResponse::ok([
            'token' => $token,
            'user' => new UserResource($user),
        ]);
    }

    public function socialRedirect(Request $request, string $provider): RedirectResponse
    {
        if (!$this->isSupportedSocialProvider($provider)) {
            return $this->redirectSocialError($provider, 'Unsupported social provider.');
        }

        $state = Str::random(64);

        Cache::put(
            $this->socialStateCacheKey($provider, $state),
            [
                'intent' => $request->query('intent', 'login'),
                'redirect' => $this->normalizeFrontendRedirect($request->query('redirect', '/')),
                'account_type' => $request->query('account_type', 'customer'),
                'client' => $request->query('client') === 'app' ? 'app' : 'web',
            ],
            now()->addMinutes(10)
        );

        return redirect()->away($this->buildSocialAuthorizationUrl($provider, $state));
    }

    public function socialCallback(Request $request, string $provider): RedirectResponse
    {
        if (!$this->isSupportedSocialProvider($provider)) {
            return $this->redirectSocialError($provider, 'Unsupported social provider.');
        }

        $providerError = $request->query('error_description') ?: $request->query('error');
        if ($providerError) {
            return $this->redirectSocialError($provider, (string) $providerError);
        }

        $state = (string) $request->query('state', '');
        $code = (string) $request->query('code', '');

        if ($state === '' || $code === '') {
            return $this->redirectSocialError($provider, 'Missing OAuth callback parameters.');
        }

        $stateData = Cache::pull($this->socialStateCacheKey($provider, $state));

        if (!is_array($stateData)) {
            return $this->redirectSocialError($provider, 'Authentication session expired. Please try again.');
        }

        $this->socialClient = ($stateData['client'] ?? 'web') === 'app' ? 'app' : 'web';

        if (!empty($stateData['link_user_id'])) {
            return $this->finishSocialLink($provider, $code, $stateData);
        }

        try {
            $socialProfile = $this->fetchSocialUserProfile($provider, $code);
            [$user, $isNewUser] = $this->resolveSocialUser($provider, $socialProfile);
            $token = AccessTokens::issue($user, $provider . '-oauth');

            return $this->redirectSocialSuccess(
                $provider,
                $token,
                $user,
                [
                    'intent' => (string) ($stateData['intent'] ?? 'login'),
                    'redirect' => $this->normalizeFrontendRedirect($stateData['redirect'] ?? '/'),
                    'account_type' => (string) ($stateData['account_type'] ?? 'customer'),
                    'mode' => $isNewUser ? 'register' : 'login',
                ]
            );
        } catch (Throwable $e) {
            Log::warning('Social authentication failed', [
                'provider' => $provider,
                'message' => $e->getMessage(),
            ]);

            return $this->redirectSocialError($provider, $e->getMessage());
        }
    }

    /**
     * Sign in with Apple from the iPhone app. The app signs in with Apple on the
     * phone and sends us Apple's identity token; we check it and return our own
     * token. Apple gives the person's name only the first time, so the app sends
     * it along and we keep it for new accounts.
     */
    public function appleSignIn(Request $request)
    {
        $data = $request->validate([
            'identity_token' => ['required', 'string', 'max:5000'],
            'nonce' => ['nullable', 'string', 'max:200'],
            'first_name' => ['nullable', 'string', 'max:100'],
            'last_name' => ['nullable', 'string', 'max:100'],
        ]);

        try {
            $claims = AppleIdentityToken::verify($data['identity_token'], $data['nonce'] ?? null);
            $emailVerified = filter_var($claims['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN);

            [$user, $isNewUser] = $this->resolveSocialUser('apple', [
                'id' => (string) $claims['sub'],
                'email' => (string) ($claims['email'] ?? ''),
                'email_verified' => $emailVerified,
                'first_name' => trim((string) ($data['first_name'] ?? '')),
                'last_name' => trim((string) ($data['last_name'] ?? '')),
            ]);
        } catch (Throwable $e) {
            Log::warning('Apple sign-in failed', ['message' => $e->getMessage()]);

            return ApiResponse::error($e->getMessage(), 422);
        }

        return ApiResponse::ok([
            'token' => AccessTokens::issue($user, 'apple-oauth'),
            'user' => new UserResource($user),
            'mode' => $isNewUser ? 'register' : 'login',
        ]);
    }

    public function me(Request $request)
    {
        return ApiResponse::ok(new UserResource($request->user()));
    }

    public function logout(Request $request)
    {
        $request->user()->currentAccessToken()?->delete();

        return ApiResponse::ok(['logged_out' => true]);
    }

    /**
     * The customer deletes their own account (required by Apple and Google for
     * apps with sign-up). Orders stay for the shop's books, but every personal
     * detail on the account is wiped, all sign-ins end and the account is
     * soft-deleted so it can't sign in again. Admin accounts can't delete
     * themselves here, so the shop is never left without an admin by mistake.
     */
    public function deleteAccount(Request $request)
    {
        $request->validate(['confirm' => ['required', 'accepted']]);

        $user = $request->user();
        if ($user->isAdmin()) {
            return ApiResponse::error(__('Admin accounts cannot be deleted from the shop.'), 403);
        }

        DB::transaction(function () use ($user) {
            $user->tokens()->delete();
            DB::table('device_tokens')->where('user_id', $user->id)->delete();

            $user->forceFill([
                'first_name' => 'Deleted',
                'last_name' => 'user',
                'email' => 'deleted-' . $user->id . '-' . Str::lower(Str::random(8)) . '@deleted.invalid',
                // Empty text, not null: older databases have these columns as NOT NULL.
                'phone' => '',
                'address' => '',
                'city' => '',
                'postcode' => '',
                'avatar' => null,
                'google_id' => null,
                'facebook_id' => null,
                'apple_id' => null,
                'password' => Hash::make(Str::random(64)),
                'remember_token' => null,
            ]);
            if (array_key_exists('phone_login', $user->getAttributes())) {
                $user->phone_login = null;
            }
            $user->save();
            $user->delete(); // soft delete
        });

        return ApiResponse::ok(['deleted' => true]);
    }

    /**
     * Starts linking Google / Facebook to the signed-in account. The browser cannot
     * send our bearer token on the provider redirect, so the user id travels in the
     * one-time state instead; the callback then links exactly this account, whatever
     * email the provider account has (plain sign-in would make a new account).
     */
    public function linkSocialStart(Request $request, string $provider)
    {
        if (!$this->isSupportedSocialProvider($provider)) {
            return ApiResponse::error('Unsupported social provider.', 422);
        }

        $state = Str::random(64);
        Cache::put(
            $this->socialStateCacheKey($provider, $state),
            [
                'intent' => 'link',
                'link_user_id' => $request->user()->id,
                'redirect' => $this->normalizeFrontendRedirect($request->input('redirect', '/')),
                'client' => $request->input('client') === 'app' ? 'app' : 'web',
            ],
            now()->addMinutes(10)
        );

        return ApiResponse::ok(['url' => $this->buildSocialAuthorizationUrl($provider, $state)]);
    }

    private function finishSocialLink(string $provider, string $code, array $stateData): RedirectResponse
    {
        try {
            $user = User::find($stateData['link_user_id']);
            if (!$user) {
                throw new \RuntimeException('Your account could not be found. Please sign in again.');
            }

            $profile = $this->fetchSocialUserProfile($provider, $code);
            $providerId = trim((string) ($profile['id'] ?? ''));
            if ($providerId === '') {
                throw new \RuntimeException('The provider did not return a valid account identifier.');
            }

            $field = $provider . '_id';
            $other = User::withTrashed()->where($field, $providerId)->whereKeyNot($user->getKey())->exists();
            if ($other) {
                throw new \RuntimeException('This ' . ucfirst($provider) . ' account is already used by another Tessa account.');
            }

            $user->forceFill([$field => $providerId])->save();

            return $this->redirectSocialSuccess($provider, AccessTokens::issue($user, $provider . '-oauth'), $user, [
                'intent' => 'link',
                'redirect' => $this->normalizeFrontendRedirect($stateData['redirect'] ?? '/'),
                'account_type' => $user->isStylist() ? 'stylist' : 'customer',
                'mode' => 'login',
            ]);
        } catch (Throwable $e) {
            Log::warning('Social link failed', ['provider' => $provider, 'message' => $e->getMessage()]);

            return $this->redirectSocialError($provider, $e->getMessage());
        }
    }

    /**
     * The customer disconnects Google, Facebook or Apple from their account.
     * We keep no access token from these services, only the account id that
     * links them; removing it means that service no longer signs in here.
     * Signing in with it again later links it again (same verified email).
     * Email/phone and password sign-in keep working ("Forgot password" sets one).
     */
    public function unlinkSocial(Request $request, string $provider)
    {
        $user = $request->user();
        $user->forceFill([$provider . '_id' => null])->save();

        return ApiResponse::ok(new UserResource($user->fresh()));
    }

    public function logoutOthers(Request $request)
    {
        return ApiResponse::ok(['signed_out' => $this->revokeOtherTokens($request)]);
    }

    /**
     * Deletes the user's sign-in tokens except the current one. AI assistant
     * tokens are kept, unless $withAiTokens (a new password removes them too).
     */
    private function revokeOtherTokens(Request $request, bool $withAiTokens = false): int
    {
        $current = $request->user()->currentAccessToken();

        return $request->user()->tokens()
            ->when($current instanceof PersonalAccessToken, fn ($q) => $q->whereKeyNot($current->getKey()))
            ->when(! $withAiTokens, fn ($q) => $q->where('name', 'not like', AccessTokens::AI_PREFIX . '%'))
            ->delete();
    }

    public function updateProfile(ProfileUpdateRequest $request)
    {
        $user = $request->user();
        $data = $request->validated();

        if (array_key_exists('first_name', $data)) {
            $user->first_name = $data['first_name'];
        }

        if (array_key_exists('last_name', $data)) {
            $user->last_name = $data['last_name'];
        }

        if (array_key_exists('email', $data)) {
            $user->email = $data['email'];
        }

        if (array_key_exists('phone', $data)) {
            $user->phone = $data['phone'];
            $this->synchronizePhoneLogin($user, $data['phone']);
        }

        if (array_key_exists('address', $data)) {
            $user->address = $data['address'];
        }

        if (array_key_exists('city', $data)) {
            $user->city = $data['city'];
        }

        if (array_key_exists('postcode', $data)) {
            $user->postcode = $data['postcode'];
        }

        if (array_key_exists('preferred_locale', $data)) {
            $user->preferred_locale = $data['preferred_locale'];
        }

        $user->save();

        return ApiResponse::ok(new UserResource($user));
    }

    public function changePassword(ChangePasswordRequest $request)
    {
        $user = $request->user();

        if (!Hash::check($request->input('current_password'), $user->password)) {
            return ApiResponse::error(__('The current password is incorrect.'), 422, [
                'current_password' => [__('The current password is incorrect.')],
            ]);
        }

        $user->password = Hash::make($request->input('password'));
        $user->save();

        // A new password signs out every other phone/browser and every AI assistant
        // key (owner rule Q10); this one stays in.
        $this->revokeOtherTokens($request, withAiTokens: true);

        return ApiResponse::ok(null, 200, [], __('Password updated. Other sign-ins and AI assistant keys were signed out.'));
    }

    public function forgotPassword(ForgotPasswordRequest $request)
    {
        $user = User::where('email', $request->email)->first();

        if ($user) {
            $token = Str::random(64);
            
            DB::table('password_reset_tokens')->updateOrInsert(
                ['email' => $user->email],
                [
                    'email' => $user->email,
                    'token' => Hash::make($token),
                    'created_at' => now(),
                ]
            );

            // Always sent (not switchable); logged in the outbox like every email.
            app(\App\Services\Mail\EmailService::class)->send($user->email, new PasswordResetMail($user, $token), [
                'type' => 'password-reset',
                'user_id' => $user->id,
                'locale' => \App\Listeners\EmailLocale::forUser($user),
            ]);
        }

        // Always return success to prevent email enumeration
        return ApiResponse::ok(
            null,
            200,
            [],
            __('If an account exists with that email, a reset link has been sent.')
        );
    }

    public function resetPassword(ResetPasswordRequest $request)
    {
        $resetRecord = DB::table('password_reset_tokens')
            ->where('email', $request->email)
            ->first();

        if (!$resetRecord || !Hash::check($request->token, $resetRecord->token)) {
            return ApiResponse::error('Invalid or expired reset token', 422);
        }

        // Check if token is not older than 60 minutes
        if (!$resetRecord->created_at || \Illuminate\Support\Carbon::parse($resetRecord->created_at)->lte(now()->subMinutes(60))) {
            return ApiResponse::error('Reset token has expired', 422);
        }

        $user = User::where('email', $request->email)->first();
        if (!$user) {
            return ApiResponse::error('User not found', 404);
        }

        $user->password = Hash::make($request->password);
        $user->save();

        // Sign out every existing session: whoever knew the old password may hold one.
        $user->tokens()->delete();

        // Delete the reset token
        DB::table('password_reset_tokens')
            ->where('email', $request->email)
            ->delete();

        return ApiResponse::ok(null, 200, [], 'Password has been reset successfully');
    }

    private function isSupportedSocialProvider(string $provider): bool
    {
        return in_array($provider, self::SOCIAL_PROVIDERS, true);
    }

    private function socialStateCacheKey(string $provider, string $state): string
    {
        return 'social-auth:' . $provider . ':' . $state;
    }

    private function normalizeFrontendRedirect(?string $redirect): string
    {
        $redirect = trim((string) $redirect);

        if ($redirect === '') {
            return '/';
        }

        $parts = parse_url($redirect);
        $path = $parts['path'] ?? $redirect;

        if (!str_starts_with($path, '/')) {
            $path = '/' . ltrim($path, '/');
        }

        $query = isset($parts['query']) ? '?' . $parts['query'] : '';
        $fragment = isset($parts['fragment']) ? '#' . $parts['fragment'] : '';

        return $path . $query . $fragment;
    }

    private function buildSocialAuthorizationUrl(string $provider, string $state): string
    {
        $redirectUri = $this->socialRedirectUri($provider);

        return match ($provider) {
            'google' => 'https://accounts.google.com/o/oauth2/v2/auth?' . http_build_query([
                'client_id' => config('services.google.client_id'),
                'redirect_uri' => $redirectUri,
                'response_type' => 'code',
                'scope' => 'openid email profile',
                'state' => $state,
                'prompt' => 'select_account',
            ]),
            'facebook' => sprintf(
                'https://www.facebook.com/%s/dialog/oauth?%s',
                config('services.facebook.graph_version', 'v23.0'),
                http_build_query([
                    'client_id' => config('services.facebook.client_id'),
                    'redirect_uri' => $redirectUri,
                    'response_type' => 'code',
                    'scope' => 'email,public_profile',
                    'state' => $state,
                ])
            ),
        };
    }

    private function fetchSocialUserProfile(string $provider, string $code): array
    {
        return match ($provider) {
            'google' => $this->fetchGoogleUserProfile($code),
            'facebook' => $this->fetchFacebookUserProfile($code),
        };
    }

    private function fetchGoogleUserProfile(string $code): array
    {
        $tokenResponse = Http::asForm()->post('https://oauth2.googleapis.com/token', [
            'code' => $code,
            'client_id' => config('services.google.client_id'),
            'client_secret' => config('services.google.client_secret'),
            'redirect_uri' => $this->socialRedirectUri('google'),
            'grant_type' => 'authorization_code',
        ]);

        if ($tokenResponse->failed()) {
            throw new \RuntimeException('Google login could not be completed.');
        }

        $accessToken = (string) $tokenResponse->json('access_token');
        if ($accessToken === '') {
            throw new \RuntimeException('Google did not return an access token.');
        }

        $profileResponse = Http::withToken($accessToken)
            ->acceptJson()
            ->get('https://openidconnect.googleapis.com/v1/userinfo');

        if ($profileResponse->failed()) {
            throw new \RuntimeException('Google profile could not be loaded.');
        }

        $profile = $profileResponse->json();

        return [
            'id' => (string) ($profile['sub'] ?? ''),
            'email' => (string) ($profile['email'] ?? ''),
            'first_name' => (string) ($profile['given_name'] ?? ''),
            'last_name' => (string) ($profile['family_name'] ?? ''),
            'name' => (string) ($profile['name'] ?? ''),
            'avatar' => (string) ($profile['picture'] ?? ''),
            'email_verified' => filter_var($profile['email_verified'] ?? false, FILTER_VALIDATE_BOOLEAN),
        ];
    }

    private function fetchFacebookUserProfile(string $code): array
    {
        $graphVersion = config('services.facebook.graph_version', 'v23.0');

        $tokenResponse = Http::acceptJson()->get(
            sprintf('https://graph.facebook.com/%s/oauth/access_token', $graphVersion),
            [
                'client_id' => config('services.facebook.client_id'),
                'client_secret' => config('services.facebook.client_secret'),
                'redirect_uri' => $this->socialRedirectUri('facebook'),
                'code' => $code,
            ]
        );

        if ($tokenResponse->failed()) {
            throw new \RuntimeException('Facebook login could not be completed.');
        }

        $accessToken = (string) $tokenResponse->json('access_token');
        if ($accessToken === '') {
            throw new \RuntimeException('Facebook did not return an access token.');
        }

        $profileResponse = Http::acceptJson()->get(
            sprintf('https://graph.facebook.com/%s/me', $graphVersion),
            [
                'fields' => 'id,name,email,first_name,last_name,picture.type(large)',
                'access_token' => $accessToken,
            ]
        );

        if ($profileResponse->failed()) {
            throw new \RuntimeException('Facebook profile could not be loaded.');
        }

        $profile = $profileResponse->json();

        return [
            'id' => (string) ($profile['id'] ?? ''),
            'email' => (string) ($profile['email'] ?? ''),
            'first_name' => (string) ($profile['first_name'] ?? ''),
            'last_name' => (string) ($profile['last_name'] ?? ''),
            'name' => (string) ($profile['name'] ?? ''),
            'avatar' => (string) data_get($profile, 'picture.data.url', ''),
            // The Graph API does not say whether the email was verified.
            'email_verified' => false,
        ];
    }

    private function resolveSocialUser(string $provider, array $profile): array
    {
        $providerId = trim((string) ($profile['id'] ?? ''));
        $email = trim(Str::lower((string) ($profile['email'] ?? '')));

        if ($providerId === '') {
            throw new \RuntimeException('The provider did not return a valid account identifier.');
        }

        $providerField = $provider . '_id';

        $emailVerified = (bool) ($profile['email_verified'] ?? false);

        $user = User::withTrashed()->where($providerField, $providerId)->first();

        // Apple may leave the email out once the account is linked; we only need it for new links.
        if ($email === '' && !$user) {
            throw new \RuntimeException('Your ' . ucfirst($provider) . ' account did not provide an email address.');
        }

        $isNewUser = false;

        if (!$user && ($existing = User::withTrashed()->where('email', $email)->first())) {
            // Linking by email alone would hand the account to whoever controls that
            // address at the provider, so only link verified emails to non-admins.
            if (filled($existing->{$providerField})) {
                throw new \RuntimeException('This email is already linked to another ' . ucfirst($provider) . ' account.');
            }

            if (!$emailVerified || $existing->isAdmin()) {
                throw new \RuntimeException('An account with this email already exists. Please sign in with your email or phone and password.');
            }

            $user = $existing;
        }

        // A soft-deleted user was removed by an admin; social sign-in must not undo that.
        if ($user && $user->trashed()) {
            throw new \RuntimeException('This account is no longer active. Please contact Tessa.');
        }

        if (!$user) {
            $user = new User();
            $user->email = $email;
            $user->phone = '';
            $user->address = '';
            $user->city = '';
            $user->postcode = '';
            $user->password = Hash::make(Str::random(40));
            $user->role = User::ROLE_USER;
            $isNewUser = true;
        }

        $name = trim((string) ($profile['name'] ?? ''));
        $firstName = trim((string) ($profile['first_name'] ?? ''));
        $lastName = trim((string) ($profile['last_name'] ?? ''));

        if ($firstName === '' && $name !== '') {
            $nameParts = preg_split('/\s+/', $name, 2) ?: [];
            $firstName = $nameParts[0] ?? '';
            $lastName = $nameParts[1] ?? '';
        }

        if (($user->first_name ?? '') === '') {
            $user->first_name = $firstName;
        }

        if (($user->last_name ?? '') === '') {
            $user->last_name = $lastName;
        }

        if ($name !== '' && property_exists($user, 'name') && ($user->name ?? '') === '') {
            $user->name = $name;
        }

        $user->{$providerField} = $providerId;
        $user->email_verified_at = $user->email_verified_at ?? ($emailVerified ? now() : null);

        $avatar = trim((string) ($profile['avatar'] ?? ''));
        if ($avatar !== '') {
            $user->avatar = $avatar;
        }

        $user->save();

        return [$user, $isNewUser];
    }

    private function socialRedirectUri(string $provider): string
    {
        return (string) config('services.' . $provider . '.redirect');
    }

    /** 'app' when sign-in started in the Tessa mobile app; the result then goes back to the app. */
    private string $socialClient = 'web';

    private function frontendSocialCallbackUrl(): string
    {
        if ($this->socialClient === 'app') {
            return (string) config('tessa.app_social_auth_callback_url');
        }

        return rtrim((string) config('tessa.frontend_url'), '/') . (string) config('tessa.social_auth_callback_path');
    }

    private function synchronizePhoneLogin(User $user, string $phone): void
    {
        PhoneLogin::sync($user, $phone);
    }

    private function redirectSocialSuccess(string $provider, string $token, User $user, array $meta): RedirectResponse
    {
        // The OAuth callback is a redirect, so the activity middleware cannot see who signed in.
        \App\Support\Activity\ActivityRecorder::record(
            request(),
            ($meta['intent'] ?? null) === 'link' ? 'social_linked' : (($meta['mode'] ?? null) === 'register' ? 'register' : 'login'),
            $user,
            meta: ['provider' => $provider],
        );

        $userPayload = json_encode((new UserResource($user))->resolve());
        $userEncoded = rtrim(strtr(base64_encode($userPayload ?: '{}'), '+/', '-_'), '=');

        $query = http_build_query([
            'token' => $token,
            'user' => $userEncoded,
            'provider' => $provider,
            'intent' => $meta['intent'] ?? 'login',
            'account_type' => $meta['account_type'] ?? 'customer',
            'mode' => $meta['mode'] ?? 'login',
            'redirect' => $meta['redirect'] ?? '/',
        ]);

        // Keep the bearer token out of HTTP requests, referrer headers and
        // server logs. The frontend callback already reads fragment parameters.
        return redirect()->away($this->frontendSocialCallbackUrl() . '#' . $query);
    }

    private function redirectSocialError(string $provider, string $message): RedirectResponse
    {
        $query = http_build_query([
            'error' => $message,
            'provider' => $provider,
        ]);

        return redirect()->away($this->frontendSocialCallbackUrl() . '#' . $query);
    }
}
