<?php

namespace App\Http\Controllers\Api\V1\Admin;

use App\Http\Controllers\Controller;
use App\Models\ActivityLog;
use App\Models\Product;
use App\Models\StylistInvitation;
use App\Models\User;
use App\Support\ApiResponse;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

/**
 * Admin -> Activity: what shoppers, salons and admins did, newest first.
 * Filtering by one account also shows what that browser did as a guest
 * before signing in (same visitor id).
 */
class AdminActivityController extends Controller
{
    public function index(Request $request)
    {
        $data = $request->validate([
            'user_id' => ['nullable', 'integer'],
            'visitor_id' => ['nullable', 'string', 'max:64'],
            'action' => ['nullable', 'string', 'max:500'],
            'who' => ['nullable', 'in:all,guests,customers,stylists,admins,signed_in'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'q' => ['nullable', 'string', 'max:100'],
            'subject_type' => ['nullable', 'in:product,order,invitation'],
            'subject_id' => ['nullable', 'integer'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:200'],
        ]);

        $base = $this->filtered($data);

        $counts = (clone $base)->reorder()->selectRaw('action, COUNT(*) AS n')->groupBy('action')->pluck('n', 'action');

        $actions = array_filter(array_map('trim', explode(',', (string) ($data['action'] ?? ''))));
        $query = (clone $base)->when($actions, fn ($q) => $q->whereIn('action', $actions));

        $page = $query->with('user:id,first_name,last_name,email,phone,role,is_stylist')
            ->orderByDesc('id')
            ->paginate((int) ($data['per_page'] ?? 50));

        $items = $page->getCollection();
        $labels = $this->labels($items);

        return ApiResponse::ok(
            $items->map(fn (ActivityLog $log) => $this->present($log, $labels))->values(),
            200,
            [
                'total' => $page->total(),
                'page' => $page->currentPage(),
                'perPage' => $page->perPage(),
                'lastPage' => $page->lastPage(),
                'actions' => $counts,
            ],
        );
    }

    private function filtered(array $data): Builder
    {
        $query = ActivityLog::query();

        if (! empty($data['user_id'])) {
            $userId = (int) $data['user_id'];
            // That browser's guest steps (before sign-in) belong to the same person.
            $visitors = ActivityLog::where('user_id', $userId)->whereNotNull('visitor_id')->distinct()->pluck('visitor_id');
            $query->where(fn ($q) => $q->where('user_id', $userId)
                ->orWhere(fn ($g) => $g->whereNull('user_id')->whereIn('visitor_id', $visitors)));
        }

        if (! empty($data['visitor_id'])) {
            $query->where('visitor_id', $data['visitor_id']);
        }

        match ($data['who'] ?? 'all') {
            'guests' => $query->whereNull('user_id'),
            'signed_in' => $query->whereNotNull('user_id'),
            'customers' => $query->whereHas('user', fn ($u) => $u->where('role', User::ROLE_USER)->where('is_stylist', false)),
            'stylists' => $query->whereHas('user', fn ($u) => $u->where(fn ($s) => $s->where('role', User::ROLE_STYLIST)->orWhere('is_stylist', true))),
            'admins' => $query->whereHas('user', fn ($u) => $u->where('role', User::ROLE_ADMIN)),
            default => null,
        };

        if (! empty($data['from'])) {
            $query->where('created_at', '>=', \Carbon\Carbon::parse($data['from'])->startOfDay());
        }
        if (! empty($data['to'])) {
            $query->where('created_at', '<=', \Carbon\Carbon::parse($data['to'])->endOfDay());
        }

        if (! empty($data['subject_type'])) {
            $query->where('subject_type', $data['subject_type'])
                ->when(! empty($data['subject_id']), fn ($q) => $q->where('subject_id', (int) $data['subject_id']));
        }

        if (! empty($data['q'])) {
            $term = '%'.addcslashes($data['q'], '%_\\').'%';
            $query->where(fn ($q) => $q
                ->whereHas('user', fn ($u) => $u->where('first_name', 'like', $term)
                    ->orWhere('last_name', 'like', $term)
                    ->orWhere('email', 'like', $term)
                    ->orWhere('phone', 'like', $term))
                ->orWhere('meta', 'like', $term)
                ->orWhere('ip', 'like', $term));
        }

        return $query;
    }

    /** Product and invitation names for the rows on this page, in two queries. */
    private function labels(Collection $items): array
    {
        $productIds = $items->where('subject_type', 'product')->pluck('subject_id')
            ->merge($items->flatMap(fn ($l) => collect($l->meta['items'] ?? [])->pluck(0)))
            ->filter()->unique()->values();

        $invitationIds = $items->where('subject_type', 'invitation')->pluck('subject_id')->filter()->unique();

        return [
            'product' => $productIds->isEmpty() ? [] : Product::query()->whereIn('id', $productIds)->pluck('name', 'id')->all(),
            'invitation' => $invitationIds->isEmpty() ? [] : StylistInvitation::whereIn('id', $invitationIds)
                ->get(['id', 'business_name', 'display_name'])
                ->mapWithKeys(fn ($i) => [$i->id => $i->business_name ?: $i->display_name])->all(),
        ];
    }

    private function present(ActivityLog $log, array $labels): array
    {
        $meta = $log->meta ?? [];
        if (isset($meta['items']) && is_array($meta['items']) && $log->action === 'cart_viewed') {
            $meta['items'] = array_map(fn ($i) => [
                'productId' => $i[0] ?? null,
                'quantity' => $i[1] ?? 1,
                'name' => $labels['product'][$i[0] ?? 0] ?? null,
            ], $meta['items']);
        }

        $user = $log->user;

        return [
            'id' => $log->id,
            'at' => $log->created_at?->toISOString(),
            'action' => $log->action,
            'user' => $user ? [
                'id' => $user->id,
                'name' => trim($user->first_name.' '.$user->last_name),
                'email' => $user->email,
                'phone' => $user->phone,
                'type' => $user->isAdmin() ? 'admin' : ($user->isStylist() || $user->is_stylist ? 'stylist' : 'customer'),
            ] : null,
            'visitorId' => $log->visitor_id,
            'subject' => $log->subject_type ? [
                'type' => $log->subject_type,
                'id' => $log->subject_id,
                'label' => match ($log->subject_type) {
                    'product' => $labels['product'][$log->subject_id] ?? null,
                    'invitation' => $labels['invitation'][$log->subject_id] ?? null,
                    'order' => $log->subject_id ? '#'.$log->subject_id : null,
                    default => null,
                },
            ] : null,
            'meta' => $meta ?: null,
            'ip' => $log->ip,
            'device' => $this->device((string) $log->user_agent),
        ];
    }

    private function device(string $ua): ?string
    {
        if ($ua === '') {
            return null;
        }
        $os = match (true) {
            str_contains($ua, 'iPhone') => 'iPhone',
            str_contains($ua, 'iPad') => 'iPad',
            str_contains($ua, 'Android') => 'Android',
            str_contains($ua, 'Mac OS') => 'Mac',
            str_contains($ua, 'Windows') => 'Windows',
            str_contains($ua, 'Linux') => 'Linux',
            default => 'Other',
        };
        $browser = match (true) {
            str_contains($ua, 'Capacitor') || str_contains($ua, 'TessaApp') => 'app',
            str_contains($ua, 'Edg/') => 'Edge',
            str_contains($ua, 'Firefox') => 'Firefox',
            str_contains($ua, 'Chrome') || str_contains($ua, 'CriOS') => 'Chrome',
            str_contains($ua, 'Safari') => 'Safari',
            default => null,
        };

        return $browser ? "$os · $browser" : $os;
    }
}
