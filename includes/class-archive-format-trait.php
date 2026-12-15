<?php
if (!defined('ABSPATH')) {
    exit;
}

trait FEU_Einsatz_Archive_Format_Trait {

    private function archive_records(array $manifest, string $kind): iterable {
        if (2 !== ($manifest['manifest_version'] ?? 1)) {
            yield from $manifest[$kind] ?? $manifest['tables'][$kind] ?? [];
            return;
        }

        $descriptor = $manifest['records'][$kind];
        $path = trailingslashit($manifest['_directory']) . $descriptor['path'];
        $handle = @fopen($path, 'rb');
        if (!$handle) {
            throw new RuntimeException(sprintf(__('Archivdaten fehlen: %s.', 'feuer-einsatzberichte'), $descriptor['path']));
        }
        $max_row_size = min(self::MAX_ARCHIVE_UNCOMPRESSED_BYTES, $this->get_max_archive_manifest_bytes());
        $count = 0;
        try {
            while (($line = fgets($handle, 65536)) !== false) {
                while (!str_ends_with($line, "\n") && strlen($line) < $max_row_size && false !== ($part = fgets($handle, 65536))) {
                    $line .= $part;
                }
                if (!str_ends_with($line, "\n") || strlen($line) > $max_row_size) {
                    throw new RuntimeException(sprintf(__('Ein Datensatz in %s ist unvollständig oder zu groß für den verfügbaren PHP-Speicher.', 'feuer-einsatzberichte'), $descriptor['path']));
                }
                $row = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
                if (!is_array($row) || !array_key_exists('value', $row) || !isset($row['key']) || (!is_string($row['key']) && !is_int($row['key']))) {
                    throw new RuntimeException(sprintf(__('Ungültiger Datensatz in %s.', 'feuer-einsatzberichte'), $descriptor['path']));
                }
                $count++;
                yield $row['key'] => $row['value'];
            }
        } finally {
            fclose($handle);
        }
        if ($count !== $descriptor['count']) {
            throw new RuntimeException(sprintf(__('Die Anzahl der Datensätze in %s stimmt nicht mit dem Manifest überein.', 'feuer-einsatzberichte'), $descriptor['path']));
        }
    }

    private function normalize_streamed_manifest(array $manifest) {
        if (!isset($manifest['records']) || !is_array($manifest['records'])) {
            return $this->invalid_archive_manifest();
        }
        foreach (self::ARCHIVE_SECTIONS as $kind) {
            $descriptor = $manifest['records'][$kind] ?? null;
            if (!is_array($descriptor) || 'records/' . $kind . '.ndjson' !== ($descriptor['path'] ?? null)
                || !is_int($descriptor['count'] ?? null) || $descriptor['count'] < 0
                || !is_string($descriptor['sha256'] ?? null) || !preg_match('/^[0-9a-f]{64}$/D', $descriptor['sha256'])) {
                return $this->invalid_archive_manifest();
            }
        }
        unset($manifest['_directory']);
        return $manifest;
    }

    private function invalid_archive_manifest() {
        return new WP_Error('manifest_invalid', __('manifest.json ist ungültig oder das Archivformat wird nicht unterstützt.', 'feuer-einsatzberichte'));
    }

    private function write_archive_section(string $directory, string $kind, iterable $rows): array {
        $records_dir = trailingslashit($directory) . 'records';
        if (!wp_mkdir_p($records_dir)) {
            throw new RuntimeException(__('Das Verzeichnis für Archivdaten konnte nicht erstellt werden.', 'feuer-einsatzberichte'));
        }
        $relative = 'records/' . $kind . '.ndjson';
        $path = trailingslashit($directory) . $relative;
        $handle = fopen($path, 'wb');
        if (!$handle) {
            throw new RuntimeException(__('Archivdaten konnten nicht geschrieben werden.', 'feuer-einsatzberichte'));
        }
        $count = 0;
        try {
            foreach ($rows as $key => $value) {
                $line = wp_json_encode(['key' => $key, 'value' => $value], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if (!is_string($line) || strlen($line) + 1 !== fwrite($handle, $line . "\n")) {
                    throw new RuntimeException(__('Archivdaten konnten nicht vollständig geschrieben werden.', 'feuer-einsatzberichte'));
                }
                $count++;
            }
        } finally {
            fclose($handle);
        }
        return ['path' => $relative, 'count' => $count, 'sha256' => hash_file('sha256', $path)];
    }

    private function write_streamed_manifest(array $payload, string $directory): void {
        $json = wp_json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if (!is_string($json) || strlen($json) !== file_put_contents(trailingslashit($directory) . 'manifest.json', $json)) {
            throw new RuntimeException(__('manifest.json konnte nicht geschrieben werden.', 'feuer-einsatzberichte'));
        }
    }

    private function read_staged_manifest(string $directory) {
        $path = trailingslashit($directory) . 'manifest.json';
        $size = @filesize($path);
        if (!$size || $size < 2) {
            return $this->invalid_archive_manifest();
        }
        $memory = $this->check_manifest_memory($size);
        if (is_wp_error($memory)) {
            return $memory;
        }
        $json = @file_get_contents($path, false, null, 0, $size + 1);
        if (!is_string($json) || strlen($json) !== $size) {
            return $this->invalid_archive_manifest();
        }
        $manifest = $this->normalize_restore_manifest(json_decode($json, true));
        if (!is_wp_error($manifest)) {
            $manifest['_directory'] = $directory;
        }
        return $manifest;
    }

    private function verify_staged_records(array $manifest): void {
        if (2 !== ($manifest['manifest_version'] ?? 1)) {
            return;
        }
        foreach (self::ARCHIVE_SECTIONS as $kind) {
            $descriptor = $manifest['records'][$kind];
            $path = trailingslashit($manifest['_directory']) . $descriptor['path'];
            $digest = is_file($path) ? hash_file('sha256', $path) : false;
            if (!$digest || !hash_equals($descriptor['sha256'], $digest)) {
                throw new RuntimeException(sprintf(__('Prüfsumme stimmt nicht: %s.', 'feuer-einsatzberichte'), $descriptor['path']));
            }
            // Read each record at least once before applying any changes.
            foreach ($this->archive_records($manifest, $kind) as $key => $row) {
                if (!in_array($kind, ['options', 'transients'], true) && !is_array($row)) {
                    throw new RuntimeException(sprintf(__('Ungültiger Datensatz in %s.', 'feuer-einsatzberichte'), $descriptor['path']));
                }
            }
        }
    }
}
