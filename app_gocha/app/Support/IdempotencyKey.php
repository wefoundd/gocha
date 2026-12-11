<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * The client's idempotency key for creating an order or reservation (3-10):
 * body field `idempotencyKey`, or the `Idempotency-Key` header.
 */
final class IdempotencyKey
{
    /**
     * @return array<string, list<string>>
     */
    public static function rules(Request $request): array
    {
        if (! $request->has('idempotencyKey') && $request->hasHeader('Idempotency-Key')) {
            $request->merge(['idempotencyKey' => $request->header('Idempotency-Key')]);
        }

        return [
            'idempotencyKey' => ['required', 'string', 'min:8', 'max:64', 'regex:/^[A-Za-z0-9._:-]+$/'],
        ];
    }
}
