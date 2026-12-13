<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\ActivateStylistInvitationRequest;
use App\Http\Resources\UserResource;
use App\Services\StylistInvitationService;
use App\Support\ApiResponse;
use Illuminate\Http\Request;

class StylistInvitationController extends Controller
{
    /** Filter value for invitations that have no city at all. */
    public const NO_CITY = '(none)';

    public function __construct(private readonly StylistInvitationService $invitations) {}

    public function index(Request $request)
    {
        $data = $request->validate([
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:100'],
            'search' => ['nullable', 'string', 'max:255'],
            // A city as the list shows it (salon city, else own city); NO_CITY for invitations without one.
            'city' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'string', 'in:activated,pending,expired,revoked'],
        ]);

        // The city shown for an invitation: the salon's city, else the person's own city.
        $cityExpr = "COALESCE(NULLIF(TRIM(business_city), ''), NULLIF(TRIM(city), ''))";

        $invitations = \App\Models\StylistInvitation::query()
            ->select([
                'id', 'source_reference', 'display_name', 'email', 'phone', 'city',
                'business_name', 'business_city', 'expires_at', 'activated_at', 'revoked_at', 'activated_user_id',
            ])
            ->when($data['search'] ?? null, function ($query, string $search) {
                $query->where(function ($query) use ($search) {
                    $query->where('display_name', 'like', "%{$search}%")
                        ->orWhere('email', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%")
                        ->orWhere('business_name', 'like', "%{$search}%");
                });
            })
            ->when($data['city'] ?? null, function ($query, string $city) use ($cityExpr) {
                $city === self::NO_CITY
                    ? $query->whereRaw("{$cityExpr} IS NULL")
                    : $query->whereRaw("{$cityExpr} = ?", [$city]);
            })
            ->when($data['status'] ?? null, function ($query, string $status) {
                match ($status) {
                    'activated' => $query->whereNotNull('activated_at'),
                    'revoked' => $query->whereNull('activated_at')->whereNotNull('revoked_at'),
                    'expired' => $query->whereNull('activated_at')->whereNull('revoked_at')->where('expires_at', '<=', now()),
                    'pending' => $query->whereNull('activated_at')->whereNull('revoked_at')->where('expires_at', '>', now()),
                };
            })
            // Activated list: newest sign-up first.
            ->when(($data['status'] ?? null) === 'activated', fn ($query) => $query->orderByDesc('activated_at'))
            ->latest('id')
            ->paginate($data['per_page'] ?? 25);

        $activity = $this->activityFor($invitations->getCollection()->pluck('activated_user_id')->filter()->all());

        // Every city with its number of invitations, for the city filter (largest first).
        $cities = \App\Models\StylistInvitation::query()
            ->selectRaw("COALESCE({$cityExpr}, ?) AS name, COUNT(*) AS count", [self::NO_CITY])
            ->groupBy('name')
            ->orderByDesc('count')
            ->orderBy('name')
            ->get()
            ->map(fn ($row) => ['name' => $row->name, 'count' => (int) $row->count])
            ->values();

        return ApiResponse::ok(
            $invitations->getCollection()->map(fn ($invitation) => [
                'id' => (string) $invitation->id,
                'source_reference' => $invitation->source_reference,
                'display_name' => $invitation->display_name,
                'email' => $invitation->email,
                'phone' => $invitation->phone,
                'city' => $invitation->city,
                'business_name' => $invitation->business_name,
                'business_city' => $invitation->business_city,
                'status' => $invitation->activated_at ? 'activated' : ($invitation->revoked_at ? 'revoked' : ($invitation->expires_at->isPast() ? 'expired' : 'pending')),
                'expires_at' => $invitation->expires_at->toISOString(),
                'activated_at' => $invitation->activated_at?->toISOString(),
                // What the salon did after activating (null until activated).
                'activity' => $invitation->activated_user_id ? ($activity[$invitation->activated_user_id] ?? null) : null,
            ])->values(),
            200,
            [
                'current_page' => $invitations->currentPage(),
                'per_page' => $invitations->perPage(),
                'total' => $invitations->total(),
                'last_page' => $invitations->lastPage(),
                'cities' => $cities,
                'status_counts' => $this->statusCounts(),
            ],
        );
    }

    /**
     * Per activated user: Google linked, orders (not cancelled) with total and last date,
     * items in the cart, and the last time they used the site while signed in.
     *
     * @param  list<int>  $userIds
     * @return array<int, array<string, mixed>>
     */
    private function activityFor(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        $users = \App\Models\User::withTrashed()->whereIn('id', $userIds)->get(['id', 'google_id', 'deleted_at'])->keyBy('id');
        $orders = \Illuminate\Support\Facades\DB::table('orders')
            ->whereIn('user_id', $userIds)->whereNull('deleted_at')->where('status', '!=', \App\Models\Order::STATUS_CANCELLED)
            ->groupBy('user_id')
            ->selectRaw('user_id, COUNT(*) AS orders, SUM(total) AS total, MAX(created_at) AS last_order')
            ->get()->keyBy('user_id');
        $carts = \Illuminate\Support\Facades\DB::table('carts')
            ->whereIn('user_id', $userIds)->groupBy('user_id')
            ->selectRaw('user_id, SUM(quantity) AS items')->pluck('items', 'user_id');
        $seen = \Illuminate\Support\Facades\DB::table('personal_access_tokens')
            ->whereIn('tokenable_id', $userIds)->where('tokenable_type', \App\Models\User::class)
            ->groupBy('tokenable_id')
            ->selectRaw('tokenable_id, MAX(COALESCE(last_used_at, created_at)) AS last_seen')->pluck('last_seen', 'tokenable_id');

        $toIso = fn ($value) => $value ? \Illuminate\Support\Carbon::parse($value)->toISOString() : null;

        return collect($userIds)->mapWithKeys(fn ($id) => [$id => [
            'user_id' => (int) $id,
            'google' => (bool) $users->get($id)?->google_id,
            'account_deleted' => (bool) $users->get($id)?->deleted_at,
            'orders' => (int) ($orders->get($id)->orders ?? 0),
            'orders_total' => round((float) ($orders->get($id)->total ?? 0), 2),
            'last_order_at' => $toIso($orders->get($id)->last_order ?? null),
            'cart_items' => (int) ($carts[$id] ?? 0),
            'last_seen_at' => $toIso($seen[$id] ?? null),
        ]])->all();
    }

    /** @return array{activated: int, pending: int, expired: int, revoked: int} */
    private function statusCounts(): array
    {
        $row = \App\Models\StylistInvitation::query()->selectRaw(
            'SUM(activated_at IS NOT NULL) AS activated,
             SUM(activated_at IS NULL AND revoked_at IS NOT NULL) AS revoked,
             SUM(activated_at IS NULL AND revoked_at IS NULL AND expires_at <= ?) AS expired,
             SUM(activated_at IS NULL AND revoked_at IS NULL AND expires_at > ?) AS pending',
            [now(), now()],
        )->first();

        return [
            'activated' => (int) $row->activated,
            'pending' => (int) $row->pending,
            'expired' => (int) $row->expired,
            'revoked' => (int) $row->revoked,
        ];
    }

    public function show(string $token)
    {
        $invitation = $this->invitations->resolve($token);

        if (! $invitation) {
            return ApiResponse::error('This activation link is invalid.', 404);
        }

        if (! $invitation->isAvailable()) {
            return ApiResponse::error('This activation link has expired or has already been used.', 410);
        }

        return ApiResponse::ok([
            'display_name' => $invitation->display_name,
            'email' => $invitation->email,
            'phone' => $invitation->phone,
            'address' => $invitation->address,
            'city' => $invitation->city,
            'postal_code' => $invitation->postal_code,
            'business_name' => $invitation->business_name,
            'business_address' => $invitation->business_address,
            'business_city' => $invitation->business_city,
            'business_phone' => $invitation->business_phone,
            'missing_fields' => $this->invitations->missingFields($invitation),
            'expires_at' => $invitation->expires_at->toISOString(),
        ]);
    }

    public function activate(ActivateStylistInvitationRequest $request, string $token)
    {
        $invitation = $this->invitations->resolve($token);

        if (! $invitation) {
            return ApiResponse::error('This activation link is invalid.', 404);
        }

        if (! $invitation->isAvailable()) {
            return ApiResponse::error('This activation link has expired or has already been used.', 410);
        }

        $user = $this->invitations->activate($invitation, $request->validated());

        return ApiResponse::ok([
            'token' => \App\Support\AccessTokens::issue($user, 'stylist-activation'),
            'user' => new UserResource($user),
        ], 201, [], 'Stylist account activated successfully.');
    }

    public function create(Request $request)
    {
        $data = $request->validate([
            'source_reference' => ['nullable', 'string', 'max:100'],
            'display_name' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'email', 'max:255'],
            'phone' => ['nullable', 'string', 'max:30'],
            'address' => ['nullable', 'string', 'max:255'],
            'city' => ['nullable', 'string', 'max:100'],
            'postal_code' => ['nullable', 'string', 'max:20'],
            'business_name' => ['nullable', 'string', 'max:255'],
            'business_address' => ['nullable', 'string', 'max:255'],
            'business_city' => ['nullable', 'string', 'max:100'],
            'business_phone' => ['nullable', 'string', 'max:30'],
        ]);

        [$invitation, $token] = $this->invitations->create($data);

        return ApiResponse::ok([
            'id' => (string) $invitation->id,
            'activation_url' => rtrim(config('app.frontend_url', config('app.url')), '/') . '/stylist/activate/' . $token,
            'expires_at' => $invitation->expires_at->toISOString(),
        ], 201, [], 'Stylist activation link created successfully.');
    }

    public function reissue(string $id)
    {
        $invitation = \App\Models\StylistInvitation::findOrFail($id);

        if ($invitation->activated_at) {
            return ApiResponse::error('An activated account cannot receive a new invitation.', 422);
        }

        [$invitation, $token] = $this->invitations->reissue($invitation);

        return ApiResponse::ok([
            'id' => (string) $invitation->id,
            'activation_url' => rtrim(config('app.frontend_url'), '/') . '/stylist/activate/' . $token,
            'expires_at' => $invitation->expires_at->toISOString(),
        ], 200, [], 'Activation link regenerated successfully.');
    }

    public function revoke(string $id)
    {
        $invitation = \App\Models\StylistInvitation::findOrFail($id);

        if ($invitation->activated_at) {
            return ApiResponse::error('An activated account cannot be revoked.', 422);
        }

        $invitation->update(['revoked_at' => now()]);

        return ApiResponse::ok(null, 200, [], 'Invitation revoked successfully.');
    }
}
