<?php

namespace App\Services\Ai\Retrieval;

use App\Services\Ai\Retrieval\Stores\BlobVectorStore;
use App\Services\Ai\Retrieval\Stores\MariaDbVectorStore;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Picks the vector store from `gocha.ai_retrieval.store`. `mariadb_vector` on
 * a server that has no vector functions falls back to the blob store (same
 * table, same rows), so a wrong setting slows a search down but cannot break it.
 */
final class VectorStoreFactory
{
    public const BLOB = 'blob';

    public const MARIADB_VECTOR = 'mariadb_vector';

    public static function make(): VectorStore
    {
        if ((string) config('gocha.ai_retrieval.store', self::BLOB) !== self::MARIADB_VECTOR) {
            return new BlobVectorStore;
        }

        $supported = Cache::remember('ai:retrieval:native_vectors', 3600, fn () => self::nativeVectors(self::serverVersion()) ? 1 : 0);
        if ($supported === 1) {
            return new MariaDbVectorStore;
        }

        if (Cache::add('ai:retrieval:store_fallback_logged', 1, 3600)) {
            Log::warning('gocha.ai_retrieval.store_fallback', ['wanted' => self::MARIADB_VECTOR, 'using' => self::BLOB]);
        }

        return new BlobVectorStore;
    }

    /** What `SELECT VERSION()` answers, or null when it cannot be asked (SQLite). */
    public static function serverVersion(): ?string
    {
        try {
            if (! in_array(DB::connection()->getDriverName(), ['mysql', 'mariadb'], true)) {
                return null;
            }
            $row = DB::selectOne('SELECT VERSION() AS version');

            return is_object($row) && is_string($row->version ?? null) ? $row->version : null;
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * True for MariaDB 11.7 or newer. MySQL (also 9.x, whose VECTOR type has
     * other function names and was not tested) and older MariaDB use the blob store.
     */
    public static function nativeVectors(?string $version): bool
    {
        if ($version === null || stripos($version, 'mariadb') === false) {
            return false;
        }
        if (preg_match('/(\d+)\.(\d+)\.\d+-MariaDB/i', $version, $m) !== 1) {
            return false;
        }

        return (int) $m[1] > 11 || ((int) $m[1] === 11 && (int) $m[2] >= 7);
    }
}
