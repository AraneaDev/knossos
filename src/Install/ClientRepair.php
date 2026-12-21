<?php

declare(strict_types=1);

namespace Knossos\Install;

use Knossos\Filesystem\RegularFileOpener;
use Knossos\Runtime\ClientDiagnostics;
use Knossos\Runtime\ClientRegistration;
use Knossos\Runtime\DataDirectory;

/**
 * Repair one missing checkout launcher in a user registration. Keep all
 * profile bytes private, including on failure. Only report a backup basename.
 *
 * @phpstan-type Metadata array{mode:int,dev:int,ino:int,gid:int,size:int,mtime:int,ctime:int}
 * @phpstan-type Snapshot array{contents:string,mode:int,dev:int,ino:int,gid:int,size:int,mtime:int,ctime:int}
 */
final readonly class ClientRepair
{
    private const LIMIT = 4_194_304;
    private const RESTART = 'Restart the client and confirm server_info in a fresh session.';
    private const MANUAL = 'Check the user registration and permissions manually. Run knossos doctor --clients.';

    public function __construct(private string $installationRoot) {}

    /**
     * Serialize cooperating writers across atomic renames by locking the
     * parent directory. No lock file or temporary file is needed for preview.
     *
     * @return array<string,string>
     */
    public function run(string $client, bool $execute = false): array
    {
        $base = ['client' => $client, 'scope' => 'user', 'live_connection' => 'unverified'];
        $path = ClientRegistration::path($client);
        if ($path === null || realpath($path) !== $path) {
            return $base + ['status' => 'manual', 'next' => self::MANUAL];
        }
        $lock = @fopen(dirname($path), 'r');
        if (!$lock) {
            return $base + ['status' => 'manual', 'next' => self::MANUAL];
        }
        try {
            if (!@flock($lock, ($execute ? LOCK_EX : LOCK_SH) | LOCK_NB)) {
                return $base + ['status' => 'conflict', 'next' => 'Close other writers and preview again.'];
            }
            return $base + $this->plan($client, $path, $execute);
        } finally {
            fclose($lock);
        }
    }

    /**
     * Validate the registration before and after the proposed substitution.
     *
     * @return array<string,string>
     */
    private function plan(string $client, string $path, bool $execute): array
    {
        $manual = ['status' => 'manual', 'next' => self::MANUAL];
        $before = self::snapshot($path);
        if ($before === null) {
            return $manual;
        }
        $old = ClientRegistration::parse($client, $before['contents'], $this->installationRoot);
        if ($old->kind === 'local' && $old->launcher === 'executable') {
            return ['status' => 'unchanged', 'next' => self::RESTART];
        }
        if ($old->kind !== 'stale' || $old->command === null || $old->dataDirectory === null || $old->rootsFile === null) {
            return $manual;
        }
        $launcher = $this->installationRoot . '/tools/mcp-serve';
        $contents = self::replaceLiteral($client, $before['contents'], $old->command, $launcher);
        if ($contents === null) {
            return $manual;
        }
        $new = ClientRegistration::parse($client, $contents, $this->installationRoot);
        if ($new->kind !== 'local' || $new->launcher !== 'executable' || $new->command !== $launcher
            || $new->dataDirectory !== $old->dataDirectory || $new->rootsFile !== $old->rootsFile) {
            return $manual;
        }
        $change = [
            'field' => ($client === 'codex' ? 'mcp_servers' : 'mcpServers') . '.knossos.command',
            'from' => 'missing tools/mcp-serve', 'to' => 'current tools/mcp-serve',
        ];
        if (!$execute) {
            return $change + ['status' => 'preview', 'next' => "Close the client and run knossos repair-client $client --execute to apply."];
        }
        return $change + $this->apply($client, $path, $before, $contents, $new);
    }

    /**
     * Only change a unique literal. The second parse must prove that this
     * really changed the intended command, even in the presence of comments,
     * nested objects, multiline strings and unrelated registrations.
     */
    private static function replaceLiteral(string $client, string $contents, string $old, string $launcher): ?string
    {
        $quoted = json_encode($launcher, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($quoted === false) {
            return null;
        }
        $tokens = $client === 'codex' ? ["'$old'"] : [];
        foreach ([0, JSON_UNESCAPED_SLASHES, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE] as $flags) {
            $tokens[] = json_encode($old, $flags | JSON_THROW_ON_ERROR);
        }
        $found = null;
        foreach (array_unique($tokens) as $token) {
            $count = substr_count($contents, $token);
            if ($count === 0) {
                continue;
            }
            if ($found !== null || $count !== 1) {
                return null;
            }
            $found = $token;
        }
        return $found === null ? null : str_replace($found, $quoted, $contents);
    }

    /**
     * Keep the original backup even after a successful rollback.
     *
     * @param Snapshot $before
     * @return array<string,string>
     */
    private function apply(string $client, string $path, array $before, string $contents, ClientRegistration $expected): array
    {
        if (self::snapshot($path) !== $before) {
            return ['status' => 'conflict', 'next' => 'Settings changed. Close other writers and preview again.'];
        }
        $backup = $path . '.knossos-' . bin2hex(random_bytes(12)) . '.bak';
        if (!self::create($backup, $before['contents'], 0600, $before['gid'])) {
            return ['status' => 'failed', 'next' => 'Cannot create private backup. Check profile permissions.'];
        }
        $report = ['backup' => basename($backup)];
        $conflict = $report + ['status' => 'conflict', 'next' => 'Check the settings and backup beside them before retrying.'];
        clearstatcache(true);
        if (ClientRegistration::parse($client, $before['contents'], $this->installationRoot)->kind !== 'stale') {
            return $conflict;
        }
        $after = self::replace($path, $before, $contents);
        if ($after === null) {
            return $conflict;
        }
        $actual = ClientRegistration::read($client, $this->installationRoot);
        $check = (new ClientDiagnostics($this->installationRoot, DataDirectory::databaseIn((string) $expected->dataDirectory)))->inspect($actual);
        if (self::snapshot($path) !== $after) {
            return $conflict;
        }
        if ($actual == $expected && $check['handshake'] === 'isolated_ok' && $check['version_agreement'] === 'match') {
            return $report + ['status' => 'applied', 'handshake' => 'isolated_ok', 'next' => self::RESTART];
        }
        if (self::replace($path, $after, $before['contents']) === null) {
            return $conflict;
        }
        return $report + ['status' => 'restored', 'next' => 'Verification failed. Original settings restored. Run knossos doctor --clients.'];
    }

    /**
     * Stage privately, then recheck bytes, identity and permissions immediately
     * before rename. Refuse rollback if another writer changed the new file.
     *
     * @param Snapshot $before
     * @return Snapshot|null
     */
    private static function replace(string $path, array $before, string $contents): ?array
    {
        $stage = $path . '.' . bin2hex(random_bytes(12)) . '.tmp';
        if (!self::create($stage, $contents, $before['mode'], $before['gid'])) {
            return null;
        }
        $staged = self::snapshot($stage);
        if ($staged === null || $staged['contents'] !== $contents || self::snapshot($path) !== $before || !@rename($stage, $path)) {
            @unlink($stage);
            return null;
        }
        $after = self::snapshot($path);
        if ($after === null) {
            return null;
        }
        $staged['ctime'] = $after['ctime'];
        return $after === $staged ? $after : null;
    }

    /** Exclusive creation prevents following a link or clobbering another backup. */
    private static function create(string $path, string $contents, int $mode, int $group): bool
    {
        $mask = umask(0077);
        try {
            $file = @fopen($path, 'xb');
        } finally {
            umask($mask);
        }
        if (!$file) {
            return false;
        }
        // A directory default ACL can override umask. Check the descriptor
        // itself before allowing even one byte of profile data onto disk.
        $private = @chmod($path, 0600) ? @fstat($file) : false;
        $ok = $private && ($private['mode'] & 07777) === 0600 && $private['nlink'] === 1
            && @fwrite($file, $contents) === strlen($contents) && @fsync($file)
            && ($private['gid'] === $group || @chgrp($path, $group)) && @chmod($path, $mode);
        if (!@fclose($file) || !$ok) {
            @unlink($path);
            return false;
        }
        return true;
    }

    /**
     * Read only a regular, user-owned file at its canonical location.
     *
     * @phpstan-impure Filesystem state may change between calls.
     * @return Snapshot|null
     */
    private static function snapshot(string $path): ?array
    {
        $before = self::metadata($path);
        if ($before === null) {
            return null;
        }
        $file = RegularFileOpener::open($path, self::LIMIT);
        if ($file === null) {
            return null;
        }
        try {
            $contents = @stream_get_contents($file, self::LIMIT + 1);
            // PHP stat timestamps have second precision. Compare a second
            // read too, to catch edits of the same size within that second.
            if ($contents === false || strlen($contents) !== $before['size'] || !@rewind($file)
                || @stream_get_contents($file, self::LIMIT + 1) !== $contents || self::metadata($path) !== $before) {
                return null;
            }
            return ['contents' => $contents] + $before;
        } finally {
            fclose($file);
        }
    }

    /**
     * Recheck ownership and the containing directory on both sides of each read.
     * Ignore atime because the read itself may update it.
     *
     * @phpstan-impure
     * @return Metadata|null
     */
    private static function metadata(string $path): ?array
    {
        clearstatcache(true);
        $stat = @lstat($path);
        $parent = @lstat(dirname($path));
        if (!$stat || !$parent || !function_exists('posix_geteuid') || realpath($path) !== $path
            || $parent['uid'] !== posix_geteuid() || ($parent['mode'] & 0022) !== 0 || !is_writable(dirname($path))
            || $stat['uid'] !== posix_geteuid() || $stat['nlink'] !== 1 || ($stat['mode'] & 0170000) !== 0100000
            || ($stat['mode'] & 07622) !== 0600 || !is_writable($path) || $stat['size'] > self::LIMIT) {
            return null;
        }
        return [
            'mode' => $stat['mode'] & 0777, 'dev' => $stat['dev'], 'ino' => $stat['ino'], 'size' => $stat['size'],
            'gid' => $stat['gid'], 'mtime' => $stat['mtime'], 'ctime' => $stat['ctime'],
        ];
    }
}
