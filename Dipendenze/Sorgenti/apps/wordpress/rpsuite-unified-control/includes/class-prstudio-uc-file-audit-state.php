<?php
if ( ! defined('ABSPATH') && ! defined('PRSTUDIO_UC_TESTING') ) { exit; }

/** Active filesystem audit continuations only; no durable audit history. */
final class PRSTUDIO_UC_File_Audit_State {
    private const KEY = 'prstudio_uc_active_file_audits_v1';
    private const TTL = 300;
    private const MAX_ACTIVE = 128;
    private const MAX_BYTES = 4194304;

    private static function error(string $code, int $status): WP_Error {
        return new WP_Error($code, 'Active filesystem audit state unavailable.', array('status'=>$status));
    }

    private static function owner(bool $write): ?string {
        $auth = PRSTUDIO_UC_Execution_Guard::authorized_context($write);
        if (is_array($auth)) {
            $principal = 'mcp:' . (string)$auth['client_id'];
        } elseif (PRSTUDIO_UC_Execution_Guard::has_authorization()) {
            return null; // Never fall back to a WordPress user for an insufficient MCP scope.
        } elseif (get_current_user_id() > 0 && WPAIB_Auth::can_administer()) {
            $principal = 'wp-admin:' . (string)get_current_user_id();
        } else {
            // Legacy direct REST: require the already verified key identity, not caller arguments.
            $key = WPAIB_Auth::api_key_from_request();
            $id = (string)(WPAIB_Auth::pairing_key_info()['id'] ?? '');
            if ($id === '' || $key === '' || (!is_ssl() && wp_get_environment_type() !== 'local') ||
                WPAIB_Auth::current_token_id() !== 'api-key:' . $id || !WPAIB_Auth::verify_pairing_key($key)) { return null; }
            $principal = 'api-key:' . $id;
        }
        return hash_hmac('sha256', 'file-audit|' . get_current_blog_id() . '|' . $principal, wp_salt('auth'));
    }

    private static function load(): array {
        $rows = get_transient(self::KEY);
        if ($rows === false) { return array(); }
        if (!is_array($rows) || count($rows) > self::MAX_ACTIVE) { throw new RuntimeException('Invalid active audit state'); }
        $encoded = wp_json_encode($rows);
        if (!is_string($encoded) || strlen($encoded) > self::MAX_BYTES) { throw new RuntimeException('Invalid active audit state size'); }
        foreach ($rows as $id=>$row) {
            if (!is_string($id) || !preg_match('/^fs-[a-f0-9-]{12}$/D', $id) || !is_array($row) ||
                !is_string($row['owner'] ?? null) || !preg_match('/^[a-f0-9]{64}$/D', $row['owner']) ||
                !is_int($row['expires'] ?? null) || !is_string($row['root'] ?? null) ||
                !is_string($row['created_at'] ?? null) || !is_array($row['baseline'] ?? null) || !is_array($row['last'] ?? null)) {
                throw new RuntimeException('Invalid active audit entry');
            }
        }
        return $rows;
    }

    private static function active(array $rows): array {
        $now = time();
        return array_filter($rows, static fn($row) => $row['expires'] > $now);
    }

    private static function lookup(array $rows, string $id, string $owner) {
        $row = $rows[$id] ?? null;
        if (!is_array($row) || $row['expires'] <= time() || !hash_equals($row['owner'], $owner)) {
            return self::error('prstudio_file_audit_not_found', 404);
        }
        return $row;
    }

    private static function save(array $rows): bool {
        $encoded = wp_json_encode($rows);
        if (!is_string($encoded) || strlen($encoded) > self::MAX_BYTES || count($rows) > self::MAX_ACTIVE || !$rows) { return false; }
        $ttl = max(array_column($rows, 'expires')) - time();
        if ($ttl <= 0 || $ttl > self::TTL) { return false; }
        set_transient(self::KEY, $rows, $ttl);
        return get_transient(self::KEY) === $rows;
    }

    /** MariaDB/MySQL connection-owned lock; no persistent mutex after process death. */
    private static function locked(callable $fn) {
        global $wpdb;
        $name = 'rpsuite-audit-' . substr(hash_hmac('sha256', DB_NAME . '|' . $wpdb->prefix, wp_salt('auth')), 0, 40);
        if ((string)$wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 2)', $name)) !== '1') {
            return self::error('prstudio_file_audit_state_busy', 503);
        }
        try {
            // Detect reconnect/lost ownership before modifying the shared transient.
            $owned = static fn() => (string)$wpdb->get_var($wpdb->prepare('SELECT IF(IS_USED_LOCK(%s) = CONNECTION_ID(), 1, 0)', $name)) === '1';
            return $fn($owned);
        } finally {
            $wpdb->get_var($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $name));
        }
    }

    public static function start(string $root, array $manifest) {
        $guard = PRSTUDIO_UC_Execution_Guard::assert_write();
        if (is_wp_error($guard)) { return $guard; }
        $owner = self::owner(true);
        if ($owner === null) { return self::error('prstudio_file_audit_owner_required', 403); }
        return self::locked(static function($owned) use ($root, $manifest, $owner) {
            $rows = self::active(self::load());
            if (count($rows) >= self::MAX_ACTIVE) { return self::error('prstudio_file_audit_state_limit', 429); }
            do { $id = 'fs-' . bin2hex(random_bytes(6)); } while (isset($rows[$id]));
            $row = array('owner'=>$owner, 'expires'=>time()+self::TTL, 'root'=>$root,
                'created_at'=>gmdate(DATE_ATOM), 'baseline'=>$manifest, 'last'=>$manifest);
            $rows[$id] = $row;
            if (!$owned() || !self::save($rows) || !$owned()) { return self::error('prstudio_file_audit_state_write_failed', 503); }
            return array('audit_id'=>$id, 'root'=>$root, 'files'=>count($manifest));
        });
    }

    public static function get(string $id, bool $write = false) {
        $owner = self::owner($write);
        if ($owner === null) { return self::error('prstudio_file_audit_owner_required', 403); }
        if (!preg_match('/^fs-[a-f0-9-]{12}$/D', $id)) { return self::error('prstudio_file_audit_not_found', 404); }
        return self::lookup(self::load(), $id, $owner);
    }

    /** Read-back of the exact active status receipt, not a new filesystem audit.
     * The existing owner, scope and expiry checks remain the authority.
     */
    public static function verify_status_receipt(string $id, array $data): bool {
        if (($data['audit_id'] ?? null) !== $id || !preg_match('/^fs-[a-f0-9]{12}$/D', $id)) { return false; }
        try {
            $entry = self::get($id);
            if (!is_array($entry)) { return false; }
            $control = $data['_control_outcome'] ?? array();
            return ($data['root'] ?? null) === $entry['root']
                && ($data['created_at'] ?? null) === $entry['created_at']
                && ($data['files'] ?? null) === count($entry['last'])
                && ($control['executed'] ?? null) === true
                && ($control['mutated'] ?? null) === false
                && ($control['verified'] ?? null) === true
                && ($control['reason'] ?? '') === 'file_audit_status';
        } catch (Throwable $error) {
            return false;
        }
    }

    public static function update_last(string $id, array $expected, array $manifest) {
        $guard = PRSTUDIO_UC_Execution_Guard::assert_write();
        if (is_wp_error($guard)) { return $guard; }
        $owner = self::owner(true);
        if ($owner === null) { return self::error('prstudio_file_audit_owner_required', 403); }
        return self::locked(static function($owned) use ($id, $expected, $manifest, $owner) {
            $rows = self::active(self::load());
            $row = self::lookup($rows, $id, $owner);
            if (is_wp_error($row)) { return $row; }
            if ($row !== $expected) { return self::error('prstudio_file_audit_state_conflict', 409); }
            $row['last'] = $manifest;
            $row['last_run_at'] = gmdate(DATE_ATOM);
            $rows[$id] = $row;
            if (!$owned() || !self::save($rows) || !$owned()) { return self::error('prstudio_file_audit_state_write_failed', 503); }
            return true;
        });
    }
}
