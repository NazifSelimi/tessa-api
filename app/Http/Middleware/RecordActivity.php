<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\Activity\ActivityRecorder;
use App\Support\ApiUserResolver;
use App\Services\StylistInvitationService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Records what people do on the shop (Admin -> Activity). Only the routes
 * listed in ROUTES, plus every admin change, are recorded; request bodies are
 * never stored, only the few fields named here. Passwords and tokens never.
 */
class RecordActivity
{
    /** "METHOD route-uri" => action */
    private const ROUTES = [
        'POST api/v1/auth/login' => 'login',
        'POST api/v1/auth/register' => 'register',
        'POST api/v1/auth/apple' => 'login',
        'POST api/v1/auth/logout' => 'logout',
        'POST api/v1/auth/logout-others' => 'logout_others',
        'DELETE api/v1/auth/account' => 'account_deleted',
        'PUT api/v1/auth/profile' => 'profile_updated',
        'PUT api/v1/auth/password' => 'password_changed',
        'POST api/v1/auth/forgot-password' => 'password_reset_requested',
        'POST api/v1/auth/reset-password' => 'password_reset',
        'POST api/v1/auth/social/{provider}/link' => 'social_link_started',
        'DELETE api/v1/auth/social/{provider}' => 'social_unlinked',
        'GET api/v1/products/{product}' => 'product_viewed',
        'GET api/v1/products/search' => 'searched',
        'POST api/v1/cart/quote' => 'cart_viewed',
        'POST api/v1/coupons/validate' => 'coupon_checked',
        'POST api/v1/checkout' => 'order_placed',
        'POST api/v1/orders' => 'order_placed',
        'POST api/v1/orders/{order}/cancel' => 'order_cancelled',
        'POST api/v1/recommendations' => 'hair_quiz_completed',
        'POST api/v1/stylist-requests' => 'stylist_requested',
        'GET api/v1/stylist-invitations/{token}' => 'invite_opened',
        'POST api/v1/stylist-invitations/{token}/activate' => 'invite_activated',
    ];

    /** Failed attempts worth seeing (wrong password, refused order). */
    private const FAILURES = [
        'login' => 'login_failed',
        'register' => 'register_failed',
        'order_placed' => 'checkout_failed',
        'invite_activated' => 'invite_activation_failed',
    ];

    public function handle(Request $request, Closure $next): Response
    {
        $action = $this->actionFor($request);
        if ($action === null) {
            return $next($request);
        }

        // Resolve before the request runs: logout and account deletion remove the token.
        $user = $this->currentUser($request);
        $response = $next($request);

        try {
            $this->record($request, $response, $action, $user);
        } catch (Throwable) {
            // Recording must never change the answer the shopper gets.
        }

        return $response;
    }

    private function actionFor(Request $request): ?string
    {
        $route = $request->route();
        if (! $route || ! is_object($route)) {
            return null;
        }

        $uri = $route->uri();
        $key = $request->method().' '.$uri;
        if (isset(self::ROUTES[$key])) {
            return self::ROUTES[$key];
        }

        if (str_starts_with($uri, 'api/v1/admin/') && ! in_array($request->method(), ['GET', 'HEAD', 'OPTIONS'], true)) {
            return 'admin_change';
        }

        return null;
    }

    private function currentUser(Request $request): ?User
    {
        try {
            // Read the token directly: asking the sanctum guard would cache its user
            // for later requests in the same process (queue workers, tests).
            $guard = auth()->guard('sanctum');
            $user = $guard->hasUser() ? $guard->user() : ApiUserResolver::fromRequest($request);
        } catch (Throwable) {
            return null;
        }

        return $user instanceof User ? $user : null;
    }

    private function record(Request $request, Response $response, string $action, ?User $user): void
    {
        $status = $response->getStatusCode();
        $ok = $status >= 200 && $status < 300;
        $data = $this->responseData($response);

        if (! $ok) {
            if (! isset(self::FAILURES[$action]) || $status === 429) {
                return;
            }
            $meta = ['status' => $status];
            if (in_array($action, ['login', 'register'], true)) {
                // Who tried: the email or phone typed (never the password).
                $meta['login'] = mb_substr((string) ($request->input('identifier') ?? $request->input('email') ?? $request->input('phone')), 0, 120);
            }
            ActivityRecorder::record($request, self::FAILURES[$action], $user, meta: $meta);

            return;
        }

        $params = $request->route()?->parameters() ?? [];
        $subjectType = null;
        $subjectId = null;
        $meta = [];
        $dedupe = null;

        switch ($action) {
            case 'login':
            case 'register':
            case 'invite_activated':
                $user = $this->userFromResponse($data) ?? $user;
                if ($request->is('api/v1/auth/apple')) {
                    $meta['provider'] = 'apple';
                    $action = ($data['mode'] ?? null) === 'register' ? 'register' : 'login';
                }
                if ($action === 'invite_activated') {
                    $invitation = $this->invitation($params['token'] ?? null);
                    [$subjectType, $subjectId] = $invitation ? ['invitation', $invitation->id] : [null, null];
                }
                break;

            case 'invite_opened':
                $invitation = $this->invitation($params['token'] ?? null);
                [$subjectType, $subjectId] = $invitation ? ['invitation', $invitation->id] : [null, null];
                $meta['salon'] = $invitation?->business_name ?? $invitation?->display_name;
                $dedupe = 30;
                break;

            case 'profile_updated':
                $meta['fields'] = array_values(array_intersect(
                    array_keys($request->except(['password', 'current_password', 'password_confirmation'])),
                    ['first_name', 'last_name', 'email', 'phone', 'address', 'city', 'postcode', 'preferred_locale', 'business_name', 'business_address', 'business_city', 'business_phone']
                ));
                break;

            case 'social_link_started':
            case 'social_unlinked':
                $meta['provider'] = $params['provider'] ?? null;
                break;

            case 'product_viewed':
                $subjectType = 'product';
                $subjectId = isset($data['id']) ? (int) $data['id'] : (is_numeric($params['product'] ?? null) ? (int) $params['product'] : null);
                $dedupe = 10;
                break;

            case 'searched':
                $q = trim((string) $request->query('q', ''));
                if ($q === '') {
                    return;
                }
                $meta['q'] = mb_substr($q, 0, 100);
                $meta['results'] = is_array($data) && array_is_list($data) ? count($data) : null;
                $dedupe = 10;
                break;

            case 'cart_viewed':
                $items = collect((array) $request->input('items', []))
                    ->map(fn ($i) => [(int) ($i['product_id'] ?? 0), (int) ($i['qty'] ?? $i['quantity'] ?? 1)])
                    ->filter(fn ($i) => $i[0] > 0)
                    ->sortBy(0)->values()->all();
                if ($items === []) {
                    return;
                }
                $meta['items'] = $items;
                $meta['bundles'] = array_values(array_map('intval', (array) $request->input('bundle_ids', [])));
                $meta['coupon'] = $request->input('coupon_code') ?: null;
                $dedupe = 30;
                break;

            case 'coupon_checked':
                $meta['code'] = mb_substr((string) $request->input('code'), 0, 40);
                break;

            case 'order_placed':
                $subjectType = 'order';
                $subjectId = isset($data['id']) ? (int) $data['id'] : null;
                $meta['total'] = $data['total'] ?? null;
                $meta['items'] = isset($data['items']) && is_array($data['items']) ? count($data['items']) : null;
                $meta['guest'] = $user ? null : true;
                break;

            case 'order_cancelled':
                $subjectType = 'order';
                $subjectId = is_numeric($params['order'] ?? null) ? (int) $params['order'] : (is_object($params['order'] ?? null) ? (int) $params['order']->id : null);
                break;

            case 'admin_change':
                $meta['method'] = $request->method();
                $meta['route'] = substr($request->route()->uri(), strlen('api/v1/admin/'));
                $meta['ids'] = collect($params)
                    ->map(fn ($v) => is_object($v) && isset($v->id) ? $v->id : $v)
                    ->filter(fn ($v) => is_scalar($v) && strlen((string) $v) <= 64)
                    ->all();
                break;
        }

        ActivityRecorder::record($request, $action, $user, $subjectType, $subjectId, $meta, $dedupe);
    }

    private function responseData(Response $response): mixed
    {
        $type = (string) $response->headers->get('Content-Type');
        if (! str_contains($type, 'json')) {
            return null;
        }
        $decoded = json_decode((string) $response->getContent(), true);

        return is_array($decoded) ? ($decoded['data'] ?? null) : null;
    }

    private function userFromResponse(mixed $data): ?User
    {
        $id = is_array($data) ? ($data['user']['id'] ?? null) : null;

        return is_numeric($id) ? User::find((int) $id) : null;
    }

    private function invitation(?string $token)
    {
        if (! $token) {
            return null;
        }

        return app(StylistInvitationService::class)->resolve($token);
    }
}
