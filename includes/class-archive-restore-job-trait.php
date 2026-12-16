<?php
if (!defined('ABSPATH')) {
    exit;
}

trait FEU_Einsatz_Archive_Restore_Job_Trait {

    private $restore_job = [];

    private function restore_job_path($suffix) {
        global $wpdb;

        return trailingslashit($this->get_archive_storage_dir())
            . '.restore-' . substr(hash('sha256', DB_NAME . ':' . $wpdb->options), 0, 20) . $suffix;
    }

    /** Keep this file's inode in place. The OS releases its lock when the worker exits. */
    private function acquire_restore_lock() {
        $handle = @fopen($this->restore_job_path('.lock'), 'c+b');
        if (false === $handle) {
            return new WP_Error('restore_lock_unavailable', __('Der Archivspeicher ist nicht beschreibbar. Die Wiederherstellung kann nicht gesperrt werden.', 'feuer-einsatzberichte'));
        }

        $would_block = 0;
        if (!flock($handle, LOCK_EX | LOCK_NB, $would_block)) {
            fclose($handle);
            return new WP_Error($would_block ? 'restore_busy' : 'restore_lock_unavailable', $would_block
                ? __('Eine andere Archivoperation läuft bereits.', 'feuer-einsatzberichte')
                : __('Der Archivspeicher unterstützt keine Wiederherstellungssperre.', 'feuer-einsatzberichte'));
        }

        return $handle;
    }

    private function read_restore_job() {
        $path = $this->restore_job_path('.json');
        $json = is_file($path) ? @file_get_contents($path) : false;
        $status = is_string($json) ? json_decode($json, true) : null;

        return is_array($status) ? $status : ['status' => 'idle'];
    }

    private function save_restore_job(array $status) {
        $path = $this->restore_job_path('.json');
        $temporary = $path . '.tmp';
        $json = wp_json_encode($status);
        if (!is_string($json) || strlen($json) !== @file_put_contents($temporary, $json) || !@rename($temporary, $path)) {
            @unlink($temporary);
            return false;
        }

        return true;
    }

    /** Called with the lock held. A running job without a lock cannot still be writing. */
    private function reconcile_restore_job() {
        $status = $this->read_restore_job();
        $interrupted = 'running' === $status['status'];
        $expired = 'queued' === $status['status'] && time() - (int) $status['queued_at'] >= 15 * MINUTE_IN_SECONDS;
        if ($interrupted || $expired) {
            $committed = $interrupted && !empty($status['job_id']) && ($this->get_archive_rollback()['job_id'] ?? null) === $status['job_id'];
            $can_resume = $interrupted && 'prepare' === ($status['operation'] ?? '') && !$committed;
            $status['status'] = $committed ? 'success' : ($can_resume ? 'paused' : 'error');
            $status['finished_at'] = time();
            if ($committed) {
                $status['message'] = __('Die Datenbank hat die Wiederherstellung bestätigt.', 'feuer-einsatzberichte');
            } elseif ($can_resume) {
                $status['message'] = __('Die Vorbereitung wurde unterbrochen. Prüfen Sie dasselbe Archiv erneut, um am letzten gespeicherten Stand fortzufahren.', 'feuer-einsatzberichte');
            } elseif ($interrupted) {
                $status['message'] = sprintf(__('Der Wiederherstellungsprozess wurde in diesem Schritt beendet: %s Prüfen Sie den letzten Wiederherstellungszeitpunkt und die automatische Sicherung.', 'feuer-einsatzberichte'), $status['message']);
            } else {
                $status['message'] = __('Der Server-Worker hat den Auftrag innerhalb von 15 Minuten nicht gestartet. Prüfen Sie den Worker oder starten Sie die Wiederherstellung direkt per WP-CLI.', 'feuer-einsatzberichte');
            }
            $this->save_restore_job($status);
        }

        return $status;
    }

    public function get_restore_status() {
        $lock = $this->acquire_restore_lock();
        if (is_wp_error($lock)) {
            if ('restore_busy' === $lock->get_error_code()) {
                return $this->read_restore_job() + ['busy' => true];
            }

            return ['status' => 'unavailable', 'message' => $lock->get_error_message()];
        }

        try {
            return $this->reconcile_restore_job();
        } finally {
            fclose($lock);
        }
    }

    private function archive_job_data($archive, $path = '') {
        return [
            'archive_id' => $archive ? (int) $archive->id : 0,
            'archive_label' => $archive ? (string) $archive->label : basename($path),
            'requested_by' => get_current_user_id(),
        ];
    }

    private function queue_archive_restore($archive_id, $operation = 'prepare', $mode = 'restore', $review_token = '') {
        if (!in_array($operation, ['prepare', 'apply'], true) || !$this->normalize_archive_mode($mode)) {
            return new WP_Error('restore_invalid_operation', __('Unbekannter Archivauftrag.', 'feuer-einsatzberichte'));
        }
        $lock = $this->acquire_restore_lock();
        if (is_wp_error($lock)) {
            return $lock;
        }

        try {
            $previous = $this->reconcile_restore_job();
            if ('queued' === $previous['status']) {
                return new WP_Error('restore_queued', __('Eine Wiederherstellung wartet bereits auf den Server-Worker.', 'feuer-einsatzberichte'));
            }
            $archive = $this->db->get_archive($archive_id);
            if (!$archive) {
                return new WP_Error('archive_missing', __('Archiv wurde nicht gefunden.', 'feuer-einsatzberichte'));
            }
            if ('apply' === $operation) {
                if (!$this->is_prepared_archive($previous, $archive_id) || !hash_equals($previous['review_token'], $review_token)) {
                    return new WP_Error('restore_review_required', __('Prüfen Sie dieses Archiv erneut und bestätigen Sie die aktuelle Vorschau.', 'feuer-einsatzberichte'));
                }
                $status = $previous;
            } else {
                $status = $this->archive_job_data($archive) + ['mode' => $mode];
            }
            $status['operation'] = $operation;
            $status['status'] = 'queued';
            $status['queued_at'] = time();
            $status['requested_by'] = get_current_user_id();
            $status['message'] = __('Auftrag gespeichert. Er wartet auf den WP-CLI-Worker des Servers.', 'feuer-einsatzberichte');

            return $this->save_restore_job($status) ? true : $this->restore_job_write_error();
        } finally {
            fclose($lock);
        }
    }

    private function is_prepared_archive(array $status, $archive_id): bool {
        return 'ready' === $status['status'] && (int) $archive_id === (int) ($status['archive_id'] ?? 0)
            && !empty($status['fingerprint']) && !empty($status['review_token']);
    }

    private function restore_job_write_error() {
        return new WP_Error('restore_status_write_failed', __('Der Wiederherstellungsstatus konnte nicht gespeichert werden. Prüfen Sie den Archivspeicher.', 'feuer-einsatzberichte'));
    }

    /** A null archive ID consumes the queued job. An explicit ID runs a confirmed CLI job. */
    private function run_archive_restore($archive_id = null, $archive_path = '', $archive_record = null, $operation = 'restore', $mode = 'restore') {
        $lock = $this->acquire_restore_lock();
        if (is_wp_error($lock)) {
            return $lock;
        }

        try {
            $status = $this->reconcile_restore_job();
            $queued = 'queued' === $status['status'];
            if (null === $archive_id && '' === $archive_path) {
                if (!$queued) {
                    return false;
                }
                $archive_id = (int) $status['archive_id'];
                $operation = $status['operation'] ?? 'restore';
                $mode = $status['mode'] ?? 'restore';
            } elseif ('apply' === $operation) {
                if (!$this->is_prepared_archive($status, $archive_id)) {
                    return new WP_Error('restore_review_required', __('Prüfen Sie das Archiv vor dem Anwenden.', 'feuer-einsatzberichte'));
                }
                $mode = $status['mode'];
            }
            if ($queued && ((int) $status['archive_id'] !== $archive_id || $operation !== ($status['operation'] ?? 'restore'))) {
                return new WP_Error('restore_queued', __('Ein Archivauftrag wartet bereits. Führen Sie den Worker aus.', 'feuer-einsatzberichte'));
            }

            if ('' === $archive_path) {
                $archive_record = $this->db->get_archive($archive_id);
                $archive_path = $archive_record ? $this->get_archive_path($archive_record) : '';
            }

            $this->restore_job = ($queued || 'apply' === $operation ? $status : $this->archive_job_data($archive_record, $archive_path));
            $this->restore_job['operation'] = $operation;
            $this->restore_job['mode'] = $mode;
            $this->restore_job['job_id'] = wp_generate_uuid4();
            unset($this->restore_job['finished_at'], $this->restore_job['mutating'], $this->restore_job['warning']);
            $this->restore_job['status'] = 'running';
            $this->restore_job['started_at'] = time();
            $this->restore_job['message'] = __('Wiederherstellung wird vorbereitet …', 'feuer-einsatzberichte');
            if (!$this->save_restore_job($this->restore_job)) {
                return $this->restore_job_write_error();
            }

            @set_time_limit(0);
            try {
                if ('' === $archive_path) {
                    $result = new WP_Error('archive_missing', __('Archiv wurde nicht gefunden.', 'feuer-einsatzberichte'));
                } elseif ('prepare' === $operation) {
                    $result = $this->prepare_archive($archive_path);
                } else {
                    $result = $this->perform_archive_restore($archive_path, $archive_record);
                }
            } catch (Throwable $error) {
                $result = new WP_Error('archive_restore_failed', $error->getMessage());
            }

            $ready = 'prepare' === $operation && !is_wp_error($result);
            $this->restore_job['status'] = is_wp_error($result) ? 'error' : ($ready ? 'ready' : 'success');
            $this->restore_job['finished_at'] = time();
            unset($this->restore_job['mutating']);
            if ($ready) {
                $this->restore_job['review_token'] = wp_generate_uuid4();
                $this->restore_job['review'] = $result['review'];
                $this->restore_job['fingerprint'] = $result['fingerprint'];
            }
            $this->restore_job['message'] = is_wp_error($result)
                ? $result->get_error_message()
                : ($ready ? __('Vorbereitung abgeschlossen. Prüfen Sie die Vorschau und bestätigen Sie die Wiederherstellung.', 'feuer-einsatzberichte')
                    : __('Archiv wurde wiederhergestellt.', 'feuer-einsatzberichte'));
            if (!$this->save_restore_job($this->restore_job)) {
                return $this->restore_job_write_error();
            }

            return $ready ? $this->restore_job : $result;
        } finally {
            $this->restore_job = [];
            fclose($lock);
        }
    }

    private function update_restore_progress($phase, $message) {
        $this->restore_job['phase'] = $phase;
        $this->restore_job['message'] = $message;
        $this->restore_job['updated_at'] = time();
        $this->save_restore_job($this->restore_job);
        if (defined('WP_CLI') && WP_CLI) {
            WP_CLI::log($message);
        }
    }
}
