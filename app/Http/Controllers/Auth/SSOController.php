<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Student;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Laravel\Socialite\Facades\Socialite;

class SSOController extends Controller
{
    private const POST_LOGIN_REDIRECT_KEY = 'sso_post_login_redirect';

    public function redirectToProvider(Request $request)
    {
        if ($request->filled('redirect_uri')) {
            $requestedRedirect = (string) $request->query('redirect_uri');
            if (!$this->isAllowedPostLoginRedirect($requestedRedirect)) {
                abort(400, 'Invalid redirect_uri target.');
            }
            $request->session()->put(self::POST_LOGIN_REDIRECT_KEY, $requestedRedirect);
        }

        if (empty(config('services.keycloak.base_url'))) {
            if (app()->environment(['local', 'testing']) && config('services.keycloak.allow_mock')) {
                return redirect()->route('auth.sso.mock');
            }

            return redirect()->route('login')->withErrors([
                'sso' => 'SSO provider is not configured.',
            ]);
        }

        $this->validateProviderCallbackUri();

        return Socialite::driver('keycloak')->redirect();
    }

    public function handleProviderCallback(Request $request)
    {
        if ($request->filled('error')) {
            Log::warning('Keycloak SSO returned an error response.', [
                'error' => (string) $request->query('error'),
            ]);

            return redirect()->route('login')->withErrors([
                'sso' => 'SSO authentication failed. Please try again.',
            ]);
        }

        if (!$request->filled('state') || !$request->filled('code')) {
            return redirect()->route('login')->withErrors([
                'sso' => 'Invalid SSO callback parameters.',
            ]);
        }

        try {
            $socialUser = Socialite::driver('keycloak')->user();
        } catch (\Throwable $e) {
            Log::warning('Keycloak SSO authentication failed: ' . $e->getMessage());

            return redirect()->route('login')->withErrors([
                'sso' => 'SSO authentication failed. Please try again.',
            ]);
        }

        $raw = method_exists($socialUser, 'getRaw') ? (array) $socialUser->getRaw() : [];
        $email = $socialUser->getEmail();
        $emailVerified = (bool) ($raw['email_verified'] ?? false);

        if (empty($email) || !$emailVerified) {
            Log::warning('Keycloak SSO rejected unverified or missing email.', [
                'sub' => $socialUser->getId(),
            ]);

            return redirect()->route('login')->withErrors([
                'sso' => 'A verified email address is required for SSO sign-in.',
            ]);
        }

        return $this->loginOrRegisterSocialUser(
            $request,
            $socialUser->getName() ?? $socialUser->getNickname(),
            $email
        );
    }

    public function handleMockLogin(Request $request)
    {
        if (!app()->environment(['local', 'testing']) || !config('services.keycloak.allow_mock')) {
            abort(403, 'Mock SSO is disabled.');
        }

        return $this->loginOrRegisterSocialUser($request, 'OAuth Student', 'oauth_student@ims.com');
    }

    protected function loginOrRegisterSocialUser(Request $request, ?string $name, string $email)
    {
        $user = User::where('email', $email)->first();

        if (!$user) {
            $user = User::create([
                'name' => $name ?? 'SSO User',
                'email' => $email,
                'password' => bcrypt(Str::random(32)),
                'role' => 'student',
            ]);
        }

        if ($user->role === 'student') {
            $profileExists = Student::where('user_id', $user->id)->exists();
            if (!$profileExists) {
                $year = date('Y');
                $random = random_int(1000, 9999);
                $studentId = "TEMP-{$year}-{$random}";

                Student::create([
                    'user_id' => $user->id,
                    'student_id' => $studentId,
                    'status' => 'applicant',
                    'academic_history' => 'SSO Onboarded Student',
                    'demographic_data' => 'OAuth Registered',
                ]);
            }
        }

        try {
            if (class_exists(\Spatie\Permission\Models\Role::class)) {
                $roleExists = \Spatie\Permission\Models\Role::where('name', $user->role)->exists();
                if ($roleExists) {
                    $user->assignRole($user->role);
                }
            }
        } catch (\Exception $e) {
            // Role table might not be seeded yet
        }

        auth()->login($user, false);
        $request->session()->regenerate();

        $candidateRedirect = $request->session()->pull(self::POST_LOGIN_REDIRECT_KEY)
            ?? $request->session()->pull('url.intended');

        return redirect()->to($this->resolveSafeRedirectUri($candidateRedirect));
    }

    /**
     * Verify configured OAuth2 callback URI matches explicit allowlist when configured.
     */
    protected function validateProviderCallbackUri(): void
    {
        $allowed = (array) config('services.keycloak.allowed_redirect_uris', []);
        $configured = (string) config('services.keycloak.redirect');

        if (!empty($allowed) && !in_array($configured, $allowed, true)) {
            Log::error('Configured KEYCLOAK_REDIRECT_URI is not in KEYCLOAK_ALLOWED_REDIRECT_URIS.');
            abort(500, 'SSO redirect configuration error.');
        }
    }

    /**
     * Check whether a post-login redirect target matches the explicit allowlist.
     */
    protected function isAllowedPostLoginRedirect(?string $target): bool
    {
        if (!is_string($target)) {
            return false;
        }

        $target = trim($target);
        if ($target === '' || preg_match('/[\x00-\x1F\x7F\\\\]/', $target)) {
            return false;
        }

        if (str_starts_with($target, '//')) {
            return false;
        }

        $allowlist = (array) config('services.keycloak.allowed_post_login_redirects', ['/dashboard', '/profile']);
        if (empty($allowlist)) {
            $allowlist = ['/dashboard', '/profile'];
        }

        if (str_starts_with($target, '/')) {
            $parsed = parse_url($target);
            if ($parsed === false || isset($parsed['scheme']) || isset($parsed['host'])) {
                return false;
            }

            $path = $parsed['path'] ?? '/';
            foreach ($allowlist as $allowed) {
                if (str_starts_with($allowed, '/') && $path === $allowed) {
                    return true;
                }
            }

            return false;
        }

        $parsed = parse_url($target);
        if ($parsed === false || !isset($parsed['scheme'], $parsed['host'])) {
            return false;
        }

        if (!in_array(strtolower($parsed['scheme']), ['http', 'https'], true)) {
            return false;
        }

        $origin = strtolower($parsed['scheme']) . '://' . strtolower($parsed['host'])
            . (isset($parsed['port']) ? ':' . $parsed['port'] : '');
        $path = $parsed['path'] ?? '/';

        foreach ($allowlist as $allowed) {
            if ($allowed === $target || ($origin . $path) === rtrim($allowed, '/')) {
                return true;
            }
        }

        $appParsed = parse_url((string) config('app.url'));
        if ($appParsed && isset($appParsed['scheme'], $appParsed['host'])) {
            $appOrigin = strtolower($appParsed['scheme']) . '://' . strtolower($appParsed['host'])
                . (isset($appParsed['port']) ? ':' . $appParsed['port'] : '');
            if ($origin === $appOrigin) {
                foreach ($allowlist as $allowed) {
                    if (str_starts_with($allowed, '/') && $path === $allowed) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * Resolve a safe allowlisted post-login redirect URI, falling back to /dashboard.
     */
    protected function resolveSafeRedirectUri(?string $target): string
    {
        if ($this->isAllowedPostLoginRedirect($target)) {
            return (string) $target;
        }

        return route('dashboard', absolute: false);
    }
}
