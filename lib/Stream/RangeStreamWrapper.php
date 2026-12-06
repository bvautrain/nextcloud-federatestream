<?php

declare(strict_types=1);

namespace OCA\FederatedStream\Stream;

/** PHP resource wrapper consumed by Sabre's response writer. */
final class RangeStreamWrapper {
    /** @var array<string,RemoteRangeSession> */
    private static array $sessions = [];
    private ?RemoteRangeSession $session = null;

    public $context;

    public static function open(RemoteRangeSession $session) {
        if (!in_array('federatedstream', stream_get_wrappers(), true)) {
            if (!stream_wrapper_register('federatedstream', self::class)) {
                throw new \RuntimeException('Impossible d’enregistrer le flux FederatedStream.');
            }
        }

        $id = bin2hex(random_bytes(16));
        self::$sessions[$id] = $session;
        $resource = fopen('federatedstream://' . $id, 'rb');
        if (!is_resource($resource)) {
            unset(self::$sessions[$id]);
            throw new \RuntimeException('Impossible d’ouvrir le flux de sortie FederatedStream.');
        }
        return $resource;
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool {
        if ($mode !== 'rb') {
            return false;
        }
        $id = parse_url($path, PHP_URL_HOST);
        if (!is_string($id) || !isset(self::$sessions[$id])) {
            return false;
        }
        $this->session = self::$sessions[$id];
        unset(self::$sessions[$id]);
        return true;
    }

    public function stream_read(int $count): string {
        if ($this->session === null) {
            return '';
        }
        return $this->session->read($count);
    }

    public function stream_eof(): bool {
        return $this->session === null || $this->session->eof();
    }

    public function stream_tell(): int {
        return $this->session?->tell() ?? 0;
    }

    /** @return array<int|string,int> */
    public function stream_stat(): array {
        $size = $this->session?->size() ?? 0;
        return [
            0 => 0, 'dev' => 0,
            1 => 0, 'ino' => 0,
            2 => 0100444, 'mode' => 0100444,
            3 => 1, 'nlink' => 1,
            4 => 0, 'uid' => 0,
            5 => 0, 'gid' => 0,
            6 => 0, 'rdev' => 0,
            7 => $size, 'size' => $size,
            8 => 0, 'atime' => 0,
            9 => 0, 'mtime' => 0,
            10 => 0, 'ctime' => 0,
            11 => -1, 'blksize' => -1,
            12 => (int)ceil($size / 512), 'blocks' => (int)ceil($size / 512),
        ];
    }

    public function stream_seek(int $offset, int $whence = SEEK_SET): bool {
        return false;
    }

    public function stream_set_option(int $option, int $arg1, int $arg2): bool {
        return false;
    }

    public function stream_close(): void {
        $this->session?->close();
        $this->session = null;
    }
}
