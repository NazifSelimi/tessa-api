<?php

namespace App\Support\Activity;

use App\Models\ActivityLog;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Writes one activity row. Never throws: a full disk or a missing table must
 * not break a sign-in or an order.
 */
final class ActivityRecorder
{
    /**
     * @param  array<string, mixed>  $meta
     */
    public static function record(
        Request $request,
        string $action,
        ?User $user = null,
        ?string $subjectType = null,
        ?int $subjectId = null,
        array $meta = [],
        ?int $dedupeMinutes = null,
    ): void {
        try {
            $visitor = self::visitorId($request);
            if ($user === null && $visitor === null && ! $request->ip()) {
                return;
            }

            $meta = array_filter($meta, fn ($v) => $v !== null && $v !== '' && $v !== []);

            // Reloading a product page or the cart should not fill the log.
            if ($dedupeMinutes) {
                $last = ActivityLog::query()
                    ->where('action', $action)
                    ->where('created_at', '>=', now()->subMinutes($dedupeMinutes))
                    ->when($user, fn ($q) => $q->where('user_id', $user->id))
                    ->when(! $user && $visitor, fn ($q) => $q->whereNull('user_id')->where('visitor_id', $visitor))
                    ->when(! $user && ! $visitor, fn ($q) => $q->whereNull('user_id')->whereNull('visitor_id')->where('ip', $request->ip()))
                    ->latest('id')
                    ->first();

                if ($last
                    && $last->subject_type === $subjectType
                    && (int) $last->subject_id === (int) $subjectId
                    && ($last->meta ?? []) == $meta) {
                    return;
                }
            }

            ActivityLog::create([
                'user_id' => $user?->id,
                'visitor_id' => $visitor,
                'action' => $action,
                'subject_type' => $subjectType,
                'subject_id' => $subjectId,
                'meta' => $meta ?: null,
                'ip' => $request->ip(),
                'user_agent' => Str::limit((string) $request->userAgent(), 250, ''),
            ]);
        } catch (Throwable $e) {
            Log::warning('Activity log write failed', ['action' => $action, 'message' => $e->getMessage()]);
        }
    }

    public static function visitorId(Request $request): ?string
    {
        $id = (string) $request->header('X-Visitor-Id', '');

        return preg_match('/^[A-Za-z0-9-]{8,64}$/', $id) ? $id : null;
    }
}
