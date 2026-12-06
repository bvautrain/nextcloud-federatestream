<?php

declare(strict_types=1);

namespace OCA\FederatedStream\Sabre;

final class RangeHeaderParser {
    /**
     * @return array{start:int,end:int}|null Null means ignore unsupported/multi-range.
     * @throws UnsatisfiableRangeException
     */
    public function parse(?string $header, int $size): ?array {
        if ($header === null || trim($header) === '') {
            return null;
        }
        $header = trim($header);
        if (!preg_match('/^bytes=(\d*)-(\d*)$/i', $header, $matches)) {
            // Multi-range and malformed ranges are deliberately ignored; the
            // server returns the full representation, which HTTP permits.
            return null;
        }
        if ($matches[1] === '' && $matches[2] === '') {
            return null;
        }
        if ($size <= 0) {
            throw new UnsatisfiableRangeException();
        }

        if ($matches[1] === '') {
            $suffix = filter_var($matches[2], FILTER_VALIDATE_INT);
            if ($suffix === false || $suffix <= 0) {
                throw new UnsatisfiableRangeException();
            }
            $start = max(0, $size - $suffix);
            return ['start' => $start, 'end' => $size - 1];
        }

        $start = filter_var($matches[1], FILTER_VALIDATE_INT);
        $end = $matches[2] === '' ? $size - 1 : filter_var($matches[2], FILTER_VALIDATE_INT);
        if ($start === false || $end === false || $start < 0 || $start >= $size || $end < $start) {
            throw new UnsatisfiableRangeException();
        }
        return ['start' => $start, 'end' => min($end, $size - 1)];
    }
}
