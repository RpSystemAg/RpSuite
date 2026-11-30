<?php
if (!defined('ABSPATH') && !defined('PRSTUDIO_UC_TESTING')) { exit; }

/** Exact record lookup in an immutable, release-verified JSON Lines archive. */
final class PRSTUDIO_UC_Indexed_Records {
    private static array $tables = array();
    private static array $recent = array();

    public static function get(string $data, string $index, string $key): ?array {
        if (!isset(self::$tables[$index])) {
            $raw = is_readable($index) ? gzdecode(file_get_contents($index), 4 * 1024 * 1024) : false;
            if (!is_string($raw)) { throw new RuntimeException('runtime_record_index_unavailable'); }
            $table = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
            if (!is_array($table)) { throw new RuntimeException('runtime_record_index_invalid'); }
            self::$tables[$index] = $table;
        }
        $location = self::$tables[$index][$key] ?? null;
        if ($location === null) { return null; }
        if (!is_string($location) || !preg_match('/^(\d+):(\d+)$/D', $location, $match)) {
            throw new RuntimeException('runtime_record_offset_invalid');
        }
        $size = (int)$match[2];
        if ($size < 2 || $size > 512 * 1024) { throw new RuntimeException('runtime_record_size_invalid'); }
        $slot = $index . '|' . $location;
        if (isset(self::$recent[$slot])) { return self::$recent[$slot]; }
        $raw = file_get_contents($data, false, null, (int)$match[1], $size);
        if (!is_string($raw) || strlen($raw) !== $size) { throw new RuntimeException('runtime_record_unavailable'); }
        $row = json_decode($raw, true, 128, JSON_THROW_ON_ERROR);
        if (!is_array($row)) { throw new RuntimeException('runtime_record_invalid'); }
        if ($size <= 16384) {
            if (count(self::$recent) >= 64) { array_shift(self::$recent); }
            self::$recent[$slot] = $row;
        }
        return $row;
    }
}
