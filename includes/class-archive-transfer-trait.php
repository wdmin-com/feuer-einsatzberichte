<?php
if (!defined('ABSPATH')) {
    exit;
}

trait FEU_Einsatz_Archive_Transfer_Trait {

    private $archive_media_root = '';
    private $archive_media_paths = [];

    private function normalize_archive_mode($mode): string {
        return in_array($mode, ['auto', 'restore', 'migration', 'staging'], true) ? $mode : '';
    }

    private function archive_mode(): string {
        return $this->restore_job['mode'] ?? 'restore';
    }

    private function prepare_archive(string $archive_path) {
        $this->update_restore_progress('validate', __('Archiv und verfügbarer Speicherplatz werden geprüft …', 'feuer-einsatzberichte'));
        if (!class_exists('ZipArchive') || !is_file($archive_path)) {
            return new WP_Error('archive_missing', __('Archivdatei oder ZipArchive ist nicht verfügbar.', 'feuer-einsatzberichte'));
        }
        $digest = hash_file('sha256', $archive_path);
        $expected = $this->restore_job['fingerprint'] ?? '';
        if (!$digest || ('' !== $expected && !hash_equals($expected, $digest))) {
            return new WP_Error('archive_changed', __('Das Archiv hat sich seit der Prüfung geändert. Prüfen Sie es erneut.', 'feuer-einsatzberichte'));
        }
        $directory = $this->restore_job_path('.stage');
        $state_path = $this->restore_job_path('.stage.json');
        $state = is_file($state_path) ? json_decode((string) file_get_contents($state_path), true) : [];
        if (($state['fingerprint'] ?? '') !== $digest || !is_dir($directory)) {
            $this->delete_directory_recursive($directory);
            $state = ['fingerprint' => $digest, 'entries' => 0];
            if (!wp_mkdir_p($directory)) {
                return new WP_Error('archive_prepare_failed', __('Das Arbeitsverzeichnis konnte nicht erstellt werden.', 'feuer-einsatzberichte'));
            }
        }

        $zip = new ZipArchive();
        if (true !== $zip->open($archive_path, ZipArchive::RDONLY)) {
            return new WP_Error('archive_open_failed', __('Archiv konnte nicht geöffnet werden.', 'feuer-einsatzberichte'));
        }
        try {
            $validation = $this->validate_zip_archive($zip);
            if (is_wp_error($validation)) {
                return $validation;
            }
            $memory = $this->check_manifest_memory($validation);
            if (is_wp_error($memory)) {
                return $memory;
            }
            $start = min((int) $zip->numFiles, max(0, (int) $state['entries']));
            $remaining = 0;
            for ($index = $start; $index < $zip->numFiles; $index++) {
                $remaining += (int) $zip->statIndex($index)['size'];
            }
            $available = @disk_free_space($directory);
            if (false !== $available && $available < $remaining) {
                return new WP_Error('archive_disk_space', __('Für die Vorbereitung fehlt freier Speicherplatz im Archivverzeichnis.', 'feuer-einsatzberichte'));
            }
            $checkpoint = function ($entries, $total) use ($digest, $state_path) {
                $json = wp_json_encode(['fingerprint' => $digest, 'entries' => $entries]);
                $temporary = $state_path . '.tmp';
                if (!is_string($json) || strlen($json) !== @file_put_contents($temporary, $json) || !@rename($temporary, $state_path)) {
                    throw new RuntimeException(__('Der Fortschritt der Vorbereitung konnte nicht gespeichert werden.', 'feuer-einsatzberichte'));
                }
                $this->update_restore_progress('extract', sprintf(__('Dateien geprüft und vorbereitet: %1$d von %2$d.', 'feuer-einsatzberichte'), $entries, $total));
            };
            $checkpoint($start, (int) $zip->numFiles);
            $extracted = $start < $zip->numFiles
                ? $this->extract_archive_safely($zip, $directory, $start, $checkpoint)
                : true;
            if (is_wp_error($extracted)) {
                return $extracted;
            }
        } finally {
            $zip->close();
        }

        $this->update_restore_progress('review', __('Datensätze, Medien und mögliche Konflikte werden geprüft …', 'feuer-einsatzberichte'));
        $manifest = $this->read_staged_manifest($directory);
        if (is_wp_error($manifest)) {
            return $manifest;
        }
        if ('auto' === $this->archive_mode()) {
            $source = untrailingslashit((string) ($manifest['site']['home_url'] ?? ''));
            $this->restore_job['mode'] = $source && $source !== untrailingslashit(home_url('/')) ? 'migration' : 'restore';
        }
        $this->verify_staged_records($manifest);
        $summary = $this->build_manifest_summary($manifest);
        $conflicts = $this->review_archive_terms($manifest, 'terms', 'category')
            + $this->review_archive_terms($manifest, 'keyword_terms', FEU_Einsatz_Report_Taxonomy::TAXONOMY);
        $missing_media = 0;
        $media_bytes = 0;
        $checked = [];
        foreach ($this->archive_records($manifest, 'attachments') as $attachment) {
            $primary = $this->normalize_upload_relative_path($attachment['attached_file'] ?? '');
            foreach (array_merge([$primary], (array) ($attachment['files'] ?? [])) as $file) {
                $file = $this->normalize_upload_relative_path($file);
                if (!$this->is_allowed_attachment_restore_file($file) || isset($checked[$file])) {
                    continue;
                }
                $checked[$file] = true;
                $path = trailingslashit($directory) . 'uploads/' . $file;
                $bytes = @filesize($path);
                if (false === $bytes) {
                    $missing_media++;
                } else {
                    if (!wp_get_image_mime($path)) {
                        throw new RuntimeException(sprintf(__('Die Upload-Datei %s ist kein gültiges Bild.', 'feuer-einsatzberichte'), $file));
                    }
                    $media_bytes += $bytes;
                }
            }
        }
        $uploads = $this->get_upload_data();
        $free = @disk_free_space($uploads['basedir']);
        if (false !== $free && $free < $media_bytes) {
            return new WP_Error('archive_disk_space', __('Für die vorbereiteten Medien fehlt freier Speicherplatz im WordPress-Uploadverzeichnis.', 'feuer-einsatzberichte'));
        }
        $target = $this->archive_target_snapshot();
        $review = [
            'version' => (int) ($manifest['manifest_version'] ?? 1),
            'plugin_version' => sanitize_text_field($manifest['plugin']['version'] ?? ''),
            'created_at' => sanitize_text_field($manifest['created_at'] ?? ''),
            'source' => sanitize_url($manifest['site']['home_url'] ?? ''),
            'target' => home_url('/'),
            'reports' => $summary['reports'],
            'current_reports' => $target['reports'],
            'target_revision' => $target['revision'],
            'edited_since_restore' => $target['edited_since_restore'],
            'mode' => $this->archive_mode(),
            'comments' => $summary['comments'],
            'participants' => $summary['participants'],
            'attachments' => $summary['attachments'],
            'missing_media' => $missing_media,
            'media_bytes' => $media_bytes,
            'term_conflicts' => $conflicts,
        ];
        return ['fingerprint' => $digest, 'review' => $review, 'manifest' => $manifest, 'directory' => $directory];
    }

    private function archive_target_snapshot(): array {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT DISTINCT p.ID, p.post_status, p.post_modified_gmt
               FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} pm ON p.ID = pm.post_id
              WHERE p.post_type IN ('post', 'einsatzbericht') AND pm.meta_key = %s AND pm.meta_value = '1'
              ORDER BY p.ID",
            FEU_Einsatz_Report_Post_Type::MARKER_META
        ), ARRAY_A);
        $rows = is_array($rows) ? $rows : [];
        $restored_at = $this->get_archive_rollback()['applied_at_gmt'] ?? '';
        $edited = 0;
        if ($restored_at) {
            foreach ($rows as $row) {
                if ($row['post_modified_gmt'] > $restored_at) {
                    $edited++;
                }
            }
        }
        return [
            'reports' => count($rows),
            'revision' => hash('sha256', (string) wp_json_encode($rows)),
            'edited_since_restore' => $edited,
        ];
    }

    private function verify_archive_transaction_tables(): void {
        global $wpdb;

        if (defined('DB_ENGINE') && 'sqlite' === DB_ENGINE) {
            return;
        }
        $tables = array_unique([
            $wpdb->posts, $wpdb->postmeta, $wpdb->comments, $wpdb->commentmeta, $wpdb->options,
            $wpdb->terms, $wpdb->term_taxonomy, $wpdb->term_relationships, $wpdb->termmeta,
            $this->db->get_archive_table_name(), $this->db->get_organization_table_name(),
            $this->db->get_participant_table_name(), $this->db->get_stats_table_name(),
            $this->db->get_statistics_cache_table_name(), $this->db->get_log_table_name(),
        ]);
        $placeholders = implode(', ', array_fill(0, count($tables), '%s'));
        $status = $wpdb->get_results($wpdb->prepare("SHOW TABLE STATUS WHERE Name IN ({$placeholders})", array_values($tables)));
        $engines = is_array($status) ? wp_list_pluck($status, 'Engine', 'Name') : [];
        foreach ($tables as $table) {
            if ('innodb' !== strtolower((string) ($engines[$table] ?? ''))) {
                throw new RuntimeException(sprintf(__('Die Tabelle %s konnte nicht als transaktionssicher (InnoDB) bestätigt werden.', 'feuer-einsatzberichte'), $table));
            }
        }
    }

    private function review_archive_terms(array $manifest, string $kind, string $taxonomy): int {
        $records = iterator_to_array($this->archive_records($manifest, $kind), false);
        $parents = [];
        foreach ($records as $record) {
            $id = absint($record['term_id'] ?? 0);
            if (!$id || isset($parents[$id]) || !sanitize_title($record['slug'] ?? '')) {
                throw new RuntimeException(__('Das Archiv enthält einen ungültigen oder doppelten Kategorie-Eintrag.', 'feuer-einsatzberichte'));
            }
            $parents[$id] = absint($record['parent'] ?? 0);
        }
        $validated = [0 => true];
        foreach ($parents as $id => $parent) {
            $seen = [];
            while (!isset($validated[$id])) {
                if (!isset($parents[$id]) || isset($seen[$id])) {
                    throw new RuntimeException(__('Das Archiv enthält einen fehlenden Kategorie-Elternteil oder einen Zyklus.', 'feuer-einsatzberichte'));
                }
                $seen[$id] = true;
                $id = $parents[$id];
            }
            $validated += $seen;
        }
        $conflicts = 0;
        foreach ($records as $record) {
            $term = get_term_by('slug', sanitize_title($record['slug']), $taxonomy);
            if ($term instanceof WP_Term && ((string) $term->name !== sanitize_text_field($record['name'] ?? $record['slug'])
                || !empty($record['legacy_category_id']) || !empty($record['parent']) || $term->parent)) {
                $conflicts++;
            }
        }
        return $conflicts;
    }

    private function is_portable_archive_option(string $name): bool {
        return !preg_match('/(?:password|passwd|secret|token|api_key|webhook|pin_(?:hash|code)|(?:migration|rebuild|queue|cron|setup|rollback|logging|log_level|capability|access)_)/i', $name)
            && !in_array($name, ['feu_einsatz_schema_version', 'feu_einsatz_db_version'], true);
    }

    /** A transfer is scoped to plugin data. WordPress identity and accounts belong to the target. */
    private function replace_archive_site_urls($value, array $manifest) {
        if (is_array($value)) {
            foreach ($value as $key => $item) {
                $value[$key] = $this->replace_archive_site_urls($item, $manifest);
            }
            return $value;
        }
        if (!is_string($value) || '' === $value) {
            return $value;
        }

        $site = is_array($manifest['site'] ?? null) ? $manifest['site'] : [];
        $uploads = $this->get_upload_data();
        $paths = [];
        foreach (['upload_baseurl' => $uploads['baseurl'], 'upload_basedir' => $uploads['basedir']] as $key => $target) {
            $source = is_string($site[$key] ?? null) ? untrailingslashit($site[$key]) : '';
            if ('' === $source) {
                continue;
            }
            if (str_contains($value, $source . '/')) {
                $value = preg_replace_callback(
                    '~' . preg_quote($source . '/', '~') . '([^\s"\'<>?#),]+)~',
                    function ($match) use ($target) {
                        $relative = $match[1];
                        $mapped = $this->archive_media_paths[rawurldecode($relative)] ?? null;
                        if ($mapped && str_contains($relative, '%')) {
                            $mapped = implode('/', array_map('rawurlencode', explode('/', $mapped)));
                        }
                        return trailingslashit($target) . ($mapped ?? $relative);
                    },
                    $value
                );
            }
        }
        if ('restore' !== $this->archive_mode()) {
            foreach (['home_url' => home_url('/'), 'site_url' => site_url('/')] as $key => $target) {
                $source = is_string($site[$key] ?? null) ? untrailingslashit($site[$key]) : '';
                if (preg_match('#^https?://[^/]+#i', $source) && $source !== untrailingslashit($target)) {
                    $paths[$source . '/'] = trailingslashit($target);
                }
            }
        }
        return $paths ? strtr($value, $paths) : $value;
    }

    private function archive_media_relative_path(string $relative): string {
        return $this->archive_media_root . '/' . substr(hash('sha256', dirname($relative)), 0, 20) . '/' . basename($relative);
    }

    private function copy_archive_file(string $source, string $destination) {
        $input = @fopen($source, 'rb');
        if (!$input) {
            return new WP_Error('archive_copy_failed', __('Die Archivdatei konnte nicht gelesen werden.', 'feuer-einsatzberichte'));
        }
        $output = @fopen($destination, 'xb');
        if (!$output) {
            fclose($input);
            return new WP_Error('archive_copy_failed', __('Zieldatei ist bereits vorhanden oder kann nicht geschrieben werden.', 'feuer-einsatzberichte'));
        }
        $size = fstat($input)['size'] ?? -1;
        $bytes = stream_copy_to_stream($input, $output);
        fclose($input);
        $closed = fclose($output);
        if ($size !== $bytes || !$closed) {
            @unlink($destination);
            return new WP_Error('archive_copy_failed', __('Das Archiv konnte nicht vollständig kopiert werden.', 'feuer-einsatzberichte'));
        }
        return true;
    }

    private function export_portable_archive(string $destination, string $label) {
        if ('zip' !== strtolower(pathinfo($destination, PATHINFO_EXTENSION)) || file_exists($destination)) {
            return new WP_Error('archive_export_path', __('Geben Sie einen neuen Zielpfad mit der Endung .zip an.', 'feuer-einsatzberichte'));
        }
        $lock = $this->acquire_restore_lock();
        if (is_wp_error($lock)) {
            return $lock;
        }
        try {
            $archive = $this->build_archive($label, false, 'created');
            if (is_wp_error($archive)) {
                return $archive;
            }
            $copied = $this->copy_archive_file($archive['path'], $destination);
            return is_wp_error($copied) ? $copied : [
                'id' => $archive['id'],
                'file' => $destination,
                'sha256' => hash_file('sha256', $destination),
            ];
        } finally {
            fclose($lock);
        }
    }

    private function import_portable_archive(string $source, string $checksum = '') {
        if (!is_file($source) || 'zip' !== strtolower(pathinfo($source, PATHINFO_EXTENSION))
            || filesize($source) > self::MAX_ARCHIVE_FTP_BYTES) {
            return new WP_Error('archive_import_path', __('Geben Sie eine vorhandene ZIP-Datei bis 2 GiB an.', 'feuer-einsatzberichte'));
        }
        $storage = $this->get_archive_storage_dir();
        $temporary = trailingslashit($storage) . 'transfer-' . wp_generate_uuid4() . '.part';
        $copied = $this->copy_archive_file($source, $temporary);
        if (is_wp_error($copied)) {
            return $copied;
        }
        try {
            $digest = hash_file('sha256', $temporary);
            if (!$digest || ('' !== $checksum && !hash_equals(strtolower($checksum), $digest))) {
                return new WP_Error('archive_checksum_mismatch', __('Die ZIP-Prüfsumme stimmt nicht mit der Quelle überein.', 'feuer-einsatzberichte'));
            }
            $manifest = $this->read_manifest_from_zip($temporary, true);
            if (is_wp_error($manifest)) {
                return $manifest;
            }
            $filename = sanitize_file_name(basename($source));
            $destination = trailingslashit($storage) . 'transfer-' . wp_generate_uuid4() . '-' . $filename;
            if (!@rename($temporary, $destination)) {
                return new WP_Error('archive_copy_failed', __('Die Archivdatei konnte nicht übernommen werden.', 'feuer-einsatzberichte'));
            }
            $archive = $this->register_uploaded_archive($destination, 'transfer', $manifest);
            if (is_wp_error($archive)) {
                @unlink($destination);
            }
            return $archive;
        } finally {
            if (is_file($temporary)) {
                @unlink($temporary);
            }
        }
    }

    public function get_archive_rollback(): array {
        global $wpdb;

        $rollback = maybe_unserialize($wpdb->get_var($wpdb->prepare(
            "SELECT option_value FROM {$wpdb->options} WHERE option_name = %s",
            'feu_archive_rollback'
        )));
        if (!is_array($rollback) || empty($rollback['archive_id'])) {
            return [];
        }
        $archive = $this->db->get_archive((int) $rollback['archive_id']);
        return $archive && 'safety' === $archive->source ? $rollback : [];
    }

    private function is_report_write_frozen(): bool {
        if (!empty($this->restore_job['mutating'])) {
            return false;
        }
        $job = $this->read_restore_job();
        if ('running' !== $job['status'] || empty($job['mutating'])) {
            return false;
        }
        $status = $this->get_restore_status();
        return 'running' === $status['status'] && !empty($status['busy']) && !empty($status['mutating']);
    }

    public function block_report_save_during_restore($empty, $post_data) {
        $post_id = (int) ($post_data['ID'] ?? 0);
        $is_report = FEU_Einsatz_Report_Post_Type::POST_TYPE === ($post_data['post_type'] ?? '')
            || ($post_id && FEU_Einsatz_Report_Post_Type::is_marked_report($post_id));
        return $empty || ($is_report && $this->is_report_write_frozen());
    }

    public function block_report_delete_during_restore($delete, $post) {
        return FEU_Einsatz_Report_Post_Type::is_marked_report($post) && $this->is_report_write_frozen() ? false : $delete;
    }

    public function block_report_edit_capability_during_restore($caps, $cap, $user_id, $args) {
        if (in_array($cap, ['edit_post', 'delete_post'], true) && !empty($args[0])
            && FEU_Einsatz_Report_Post_Type::is_marked_report((int) $args[0]) && $this->is_report_write_frozen()) {
            return ['do_not_allow'];
        }
        return $caps;
    }
}
