<?php

declare(strict_types=1);

namespace OCA\FederatedStream\Policy;

/**
 * Fail-closed filename policy. Only a file with a known final extension can
 * ever be considered a candidate for streaming. Matching is case-insensitive.
 */
final class ExtensionFilter {
    /** @return list<string> */
    public function defaultExtensions(): array {
        return [
            '.doc', '.docx', '.docm', '.dot', '.dotx', '.dotm', '.odt', '.ott', '.rtf', '.pdf',
            '.xls', '.xlsx', '.xlsm', '.xlsb', '.xlt', '.xltx', '.ods', '.ots', '.csv',
            '.ppt', '.pptx', '.pptm', '.pps', '.ppsx', '.pot', '.potx', '.odp', '.otp',
            '.txt', '.md', '.epub', '.odg',
        ];
    }

    /**
     * Parse one extension per line; normalize case and leading dot.
     * Invalid entries are discarded rather than interpreted loosely.
     *
     * @return list<string>
     */
    public function parseLines(string $lines): array {
        $normalized = [];
        foreach (preg_split('/\R/u', $lines) ?: [] as $line) {
            $entry = strtolower(trim($line));
            if ($entry === '') {
                continue;
            }
            $entry = ltrim($entry, '.');
            if (!preg_match('/\A[a-z0-9][a-z0-9_+-]{0,31}\z/D', $entry)) {
                continue;
            }
            $normalized['.' . $entry] = true;
        }
        return array_keys($normalized);
    }

    /**
     * True means the filename may be considered by a future stream adapter.
     * Missing or malformed extensions always stay on Nextcloud's native path.
     *
     * @param list<string> $excludedExtensions
     */
    public function isStreamCandidate(
        string $filename,
        string $serverMimeType,
        bool $filterEnabled,
        array $excludedExtensions,
    ): bool {
        $filename = str_replace("\\", '/', $filename);
        $basename = basename($filename);
        $extension = strtolower(pathinfo($basename, PATHINFO_EXTENSION));

        if ($basename === '' || $extension === ''
            || (str_starts_with($basename, '.') && strpos(substr($basename, 1), '.') === false)
            || !preg_match('/\A[a-z0-9][a-z0-9_+-]{0,31}\z/D', $extension)) {
            return false;
        }

        if (!$filterEnabled) {
            return true;
        }

        $normalized = $this->parseLines(implode("\n", $excludedExtensions));
        if (in_array('.' . $extension, $normalized, true)) {
            return false;
        }

        // Defense in depth using the server-side MIME value, never a browser header.
        $mime = strtolower(trim(explode(';', $serverMimeType)[0]));
        if ($this->isDocumentMime($mime)) {
            return false;
        }

        return true;
    }

    private function isDocumentMime(string $mime): bool {
        if ($mime === '') {
            return false;
        }
        $exact = [
            'application/pdf',
            'application/msword',
            'application/rtf',
            'text/rtf',
            'text/csv',
            'application/vnd.ms-excel',
            'application/vnd.ms-powerpoint',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.template',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.template',
            'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'application/vnd.openxmlformats-officedocument.presentationml.slideshow',
            'application/vnd.oasis.opendocument.text',
            'application/vnd.oasis.opendocument.spreadsheet',
            'application/vnd.oasis.opendocument.presentation',
            'application/epub+zip',
            'text/plain',
            'text/markdown',
        ];
        return in_array($mime, $exact, true)
            || str_starts_with($mime, 'application/vnd.ms-word.')
            || str_starts_with($mime, 'application/vnd.ms-excel.')
            || str_starts_with($mime, 'application/vnd.ms-powerpoint.');
    }
}
