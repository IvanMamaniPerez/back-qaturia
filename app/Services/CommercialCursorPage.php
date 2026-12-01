<?php

namespace App\Services;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

class CommercialCursorPage
{
    /** @template TModel of \Illuminate\Database\Eloquent\Model
     * @param Builder<TModel> $query
     * @return array{rows: Collection<int, TModel>, nextCursor: string|null, hasMore: bool} */
    public function read(Builder $query, string $scope, ?string $cursor, int $limit): array
    {
        if ($cursor !== null) {
            $parts = explode('.', $cursor);
            $decoded = base64_decode($parts[0], true);
            $position = $decoded ? json_decode($decoded, true) : null;
            if (count($parts) !== 2 || ! hash_equals(hash_hmac('sha256', $parts[0], config('app.key')), $parts[1])
                || ! is_array($position) || ($position['scope'] ?? null) !== $scope || ! is_string($position['at'] ?? null) || ! is_string($position['id'] ?? null)) {
                throw ValidationException::withMessages(['cursor' => 'INVALID_COMMERCIAL_CURSOR']);
            }
            $query->where(fn ($query) => $query->where('updated_at', '>', $position['at'])->orWhere(fn ($query) => $query->where('updated_at', $position['at'])->where('id', '>', $position['id'])));
        }
        $rows = $query->orderBy('updated_at')->orderBy('id')->limit($limit + 1)->get();
        $more = $rows->count() > $limit;
        $rows = $rows->take($limit);
        $last = $rows->last();
        if ($last) {
            $payload = base64_encode(json_encode(['scope' => $scope, 'at' => $last->getRawOriginal('updated_at'), 'id' => $last->getKey()], JSON_THROW_ON_ERROR));
            $cursor = $payload.'.'.hash_hmac('sha256', $payload, config('app.key'));
        }

        return ['rows' => $rows, 'nextCursor' => $cursor, 'hasMore' => $more];
    }
}
