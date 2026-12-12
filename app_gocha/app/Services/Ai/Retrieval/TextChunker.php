<?php

namespace App\Services\Ai\Retrieval;

/**
 * Cuts a text into overlapping pieces for embedding. Positions are in
 * characters of the text exactly as given, so a snippet can be read back from
 * the source later with mb_substr. A chat message is nearly always one piece.
 */
final class TextChunker
{
    /**
     * @return list<array{start: int, length: int, text: string}>
     */
    public static function chunk(string $text, int $maxChars = 800, int $overlapChars = 100): array
    {
        $maxChars = max(50, $maxChars);
        $overlapChars = max(0, min($overlapChars, intdiv($maxChars, 2)));
        $total = mb_strlen($text);
        if (trim($text) === '') {
            return [];
        }
        if ($total <= $maxChars) {
            return [['start' => 0, 'length' => $total, 'text' => $text]];
        }

        $chunks = [];
        $start = 0;
        while ($start < $total) {
            $length = min($maxChars, $total - $start);
            if ($start + $length < $total) {
                // End on the last sentence end or white space in the second half, when there is one.
                $piece = mb_substr($text, $start, $length);
                $half = intdiv($length, 2);
                $cut = null;
                if (preg_match_all('/[.!?。！？\n]\s|\s/u', $piece, $matches, PREG_OFFSET_CAPTURE)) {
                    $sentence = null;
                    $space = null;
                    foreach ($matches[0] as [$match, $byteOffset]) {
                        $end = mb_strlen(substr($piece, 0, $byteOffset)) + mb_strlen($match);
                        if ($end < $half) {
                            continue;
                        }
                        $space = $end;
                        if (mb_strlen($match) > 1) {
                            $sentence = $end;
                        }
                    }
                    $cut = $sentence ?? $space;
                }
                if ($cut !== null) {
                    $length = $cut;
                }
            }

            $piece = mb_substr($text, $start, $length);
            if (trim($piece) !== '') {
                $chunks[] = ['start' => $start, 'length' => $length, 'text' => $piece];
            }
            if ($start + $length >= $total) {
                break;
            }
            $start += max(1, $length - $overlapChars);
        }

        return $chunks;
    }
}
