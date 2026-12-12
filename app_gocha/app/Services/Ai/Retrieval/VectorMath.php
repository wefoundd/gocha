<?php

namespace App\Services\Ai\Retrieval;

/**
 * Vectors as stored by the retrieval index (docs/design/ai-retrieval.md):
 * unit length, packed as little-endian float32, 4 bytes per dimension. That
 * is also the binary format of a MariaDB VECTOR column, so the same bytes can
 * be copied into one.
 */
final class VectorMath
{
    /**
     * @param  list<float>  $vector
     * @return list<float> the same direction with length 1 (unchanged when it is all zeros)
     */
    public static function normalize(array $vector): array
    {
        $sum = 0.0;
        foreach ($vector as $value) {
            $sum += $value * $value;
        }
        if ($sum <= 0.0) {
            return array_values($vector);
        }
        $length = sqrt($sum);
        $unit = [];
        foreach ($vector as $value) {
            $unit[] = $value / $length;
        }

        return $unit;
    }

    /** @param  list<float>  $vector */
    public static function pack(array $vector): string
    {
        return pack('g*', ...$vector);
    }

    /** @return list<float> */
    public static function unpack(string $binary): array
    {
        if ($binary === '' || strlen($binary) % 4 !== 0) {
            return [];
        }

        return array_values((array) unpack('g*', $binary));
    }

    /**
     * Cosine similarity of two unit vectors of the same size.
     *
     * @param  list<float>  $a
     * @param  list<float>  $b
     */
    public static function dot(array $a, array $b): float
    {
        $sum = 0.0;
        foreach ($a as $i => $value) {
            $sum += $value * $b[$i];
        }

        return $sum;
    }
}
