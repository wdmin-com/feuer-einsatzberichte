<?php
if (!defined('ABSPATH')) {
    exit;
}

require_once __DIR__ . '/class-archive-restore-job-trait.php';
require_once __DIR__ . '/class-archive-format-trait.php';
require_once __DIR__ . '/class-archive-transfer-trait.php';

class FEU_Einsatz_Backup_Manager {

    use FEU_Einsatz_Archive_Restore_Job_Trait;
    use FEU_Einsatz_Archive_Format_Trait;
    use FEU_Einsatz_Archive_Transfer_Trait;

    const MAX_ARCHIVE_UPLOAD_BYTES = 536870912;
    const MAX_ARCHIVE_FTP_BYTES = 2147483648;
    const MAX_ARCHIVE_FILE_COUNT = 20000;
    const MAX_ARCHIVE_UNCOMPRESSED_BYTES = 2000000000;
    private const ARCHIVE_SECTIONS = [
        'options', 'transients', 'reports', 'comments', 'terms', 'keyword_terms', 'attachments',
        'participants', 'stats', 'statistics_cache', 'organizations', 'logs',
    ];

    private static $instance = null;

    private $db;

    private $ftp_import_status = [
        'directory' => '',
        'zip_files' => 0,
        'imported' => [],
        'issues' => [],
    ];

    public static function boot($database) {
        if (!(self::$instance instanceof self)) {
            self::$instance = new self($database);
        }

        return self::$instance;
    }

    public static function get_instance() {
        return self::$instance;
    }

    private function __construct($database) {
        $this->db = $database;
        $this->init_hooks();
    }

    private function init_hooks() {
        add_action('admin_post_feu_einsatz_create_archive', [$this, 'handle_create_archive']);
        add_action('admin_post_feu_einsatz_upload_archive', [$this, 'handle_upload_archive']);
        add_action('admin_post_feu_einsatz_restore_archive', [$this, 'handle_restore_archive']);
        add_filter('wp_insert_post_empty_content', [$this, 'block_report_save_during_restore'], 10, 2);
        add_filter('pre_delete_post', [$this, 'block_report_delete_during_restore'], 10, 2);
        add_filter('map_meta_cap', [$this, 'block_report_edit_capability_during_restore'], 100, 4);
        add_action('wp_ajax_feu_einsatz_archive_restore_status', [$this, 'ajax_archive_restore_status']);
        add_action('admin_post_feu_einsatz_delete_archive', [$this, 'handle_delete_archive']);
        add_action('admin_post_feu_einsatz_download_archive', [$this, 'handle_download_archive']);

        if (defined('WP_CLI') && WP_CLI && class_exists('WP_CLI')) {
            WP_CLI::add_command('feu-einsatz archive', [$this, 'cli_archive']);
        }
    }

    /** Run archive inspection and restoration directly from the server CLI. */
    public function cli_archive($args, $assoc_args) {
        $subcommand = sanitize_key((string) ($args[0] ?? 'list'));
        if (!in_array($subcommand, ['list', 'status', 'work', 'prepare', 'apply', 'restore', 'rollback', 'export', 'import', 'sync'], true)) {
            WP_CLI::error('Usage: wp feu-einsatz archive list|status|work|prepare|apply|restore|rollback|export|import|sync --user=<administrator>');
        }

        if (!current_user_can('manage_options')) {
            WP_CLI::error('Run this command as a WordPress administrator with --user=<administrator>.');
        }

        if ('list' === $subcommand) {
            foreach ($this->get_archives() as $archive) {
                WP_CLI::line((string) wp_json_encode([
                    'id' => (int) $archive->id,
                    'label' => (string) $archive->label,
                    'filename' => (string) $archive->filename,
                    'bytes' => (int) $archive->file_size,
                    'source' => (string) $archive->source,
                    'created_at' => (string) $archive->created_at,
                    'restored_at' => (string) $archive->restored_at,
                ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }
            foreach ($this->ftp_import_status['issues'] as $issue) {
                WP_CLI::warning($issue);
            }
            return;
        }

        if ('status' === $subcommand) {
            WP_CLI::line((string) wp_json_encode($this->get_restore_status(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            return;
        }

        // WP-CLI can set its process limit to unlimited during bootstrap.
        // Use the PHP configuration or an explicit worker limit for large jobs.
        $memory_limit = $assoc_args['memory-limit'] ?? get_cfg_var('memory_limit');
        if (is_string($memory_limit) && '' !== $memory_limit
            && (!preg_match('/^(?:-1|[1-9][0-9]*[KMG]?)$/i', $memory_limit) || false === ini_set('memory_limit', $memory_limit))) {
            WP_CLI::error('Invalid or unavailable PHP memory limit. Use --memory-limit=1024M or update the CLI PHP configuration.');
        }

        $argument = (string) ($args[1] ?? '');
        if ('export' === $subcommand) {
            $result = $this->export_portable_archive($argument, sanitize_text_field($assoc_args['label'] ?? ''));
            if (is_wp_error($result)) {
                WP_CLI::error($result->get_error_message());
            }
            WP_CLI::line((string) wp_json_encode($result, JSON_UNESCAPED_SLASHES));
            return;
        }
        if (in_array($subcommand, ['import', 'sync'], true)) {
            $mode = $this->normalize_archive_mode($assoc_args['mode'] ?? 'auto');
            if (!$mode) {
                WP_CLI::error('Use --mode=auto, --mode=restore, --mode=migration or --mode=staging.');
            }
            $result = $this->import_portable_archive($argument, (string) ($assoc_args['sha256'] ?? ''));
            if (is_wp_error($result)) {
                WP_CLI::error($result->get_error_message());
            }
            WP_CLI::line((string) wp_json_encode(['id' => (int) $result->id, 'label' => $result->label]));
            if ('sync' === $subcommand) {
                $review = $this->run_archive_restore((int) $result->id, '', null, 'prepare', $mode);
                if (is_wp_error($review)) {
                    WP_CLI::error($review->get_error_message());
                }
                WP_CLI::line((string) wp_json_encode($review['review'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
            }
            return;
        }

        $mode = $this->normalize_archive_mode($assoc_args['mode'] ?? ('prepare' === $subcommand ? 'auto' : 'restore'));
        if ('' === $mode) {
            WP_CLI::error('Use --mode=auto, --mode=restore, --mode=migration or --mode=staging.');
        }
        $operation = $subcommand;
        $archive_id = 'work' === $subcommand ? null : absint($argument);
        if ('rollback' === $subcommand) {
            if ('ROLLBACK' !== ($assoc_args['confirm'] ?? '')) {
                WP_CLI::error('Required: wp feu-einsatz archive rollback --user=<administrator> --confirm=ROLLBACK');
            }
            $archive_id = (int) ($this->get_archive_rollback()['archive_id'] ?? 0);
            $operation = 'restore';
            $mode = 'restore';
        } elseif (in_array($subcommand, ['restore', 'apply'], true) && 'RESTORE' !== ($assoc_args['confirm'] ?? '')) {
            WP_CLI::error('Add --confirm=RESTORE after verifying the target site.');
        }
        if ('work' !== $subcommand && !$archive_id) {
            WP_CLI::error('No archive ID or rollback point is available.');
        }

        $result = $this->run_archive_restore($archive_id, '', null, $operation, $mode);
        if (is_wp_error($result)) {
            if ('work' === $subcommand && 'restore_busy' === $result->get_error_code()) {
                return;
            }
            WP_CLI::error($result->get_error_message());
        }
        if (true === $result) {
            WP_CLI::success('Archive restored successfully.');
        } elseif (is_array($result)) {
            WP_CLI::line((string) wp_json_encode($result['review'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }
    }

    private function verify_request($action) {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Keine Berechtigung', 'feuer-einsatzberichte'));
        }

        check_admin_referer($action);
    }

    private function get_upload_data() {
        return wp_upload_dir();
    }

    private function get_max_archive_upload_bytes() {
        return max(1048576, (int) apply_filters('feu_einsatz_max_archive_upload_bytes', self::MAX_ARCHIVE_UPLOAD_BYTES));
    }

    /**
     * Keep manifest decoding within the current PHP memory budget while allowing
     * larger backups on sites with more available memory.
     */
    private function get_max_archive_manifest_bytes() {
        $memory_limit_setting = trim((string) ini_get('memory_limit'));
        $memory_limit_bytes = function_exists('wp_convert_hr_to_bytes')
            ? (int) wp_convert_hr_to_bytes($memory_limit_setting)
            : 0;

        if ('' === $memory_limit_setting || '-1' === $memory_limit_setting || $memory_limit_bytes < 1) {
            return self::MAX_ARCHIVE_UNCOMPRESSED_BYTES;
        }

        $working_reserve = 32 * 1024 * 1024;
        $available_bytes = max(0, $memory_limit_bytes - memory_get_usage(true) - $working_reserve);
        $decode_expansion_factor = 12;

        return intdiv($available_bytes, $decode_expansion_factor);
    }

    private function check_manifest_memory($size) {
        $budget = $this->get_max_archive_manifest_bytes();
        if ($size <= $budget) {
            return true;
        }

        return new WP_Error('manifest_memory_limit', sprintf(
            __('manifest.json ist %1$s groß. Bei PHP memory_limit=%2$s bleiben in diesem Prozess rund %3$s für das sichere Einlesen verfügbar. Erhöhen Sie das Speicherlimit des WP-CLI-Workers und versuchen Sie es erneut.', 'feuer-einsatzberichte'),
            size_format($size),
            ini_get('memory_limit'),
            size_format($budget)
        ));
    }

    private function is_valid_uploaded_archive_file($tmp_name, $file_name = '') {
        $tmp_name = (string) $tmp_name;
        $file_name = sanitize_file_name((string) $file_name);

        if ('' === $tmp_name || !file_exists($tmp_name)) {
            return false;
        }

        $filetype = wp_check_filetype_and_ext($tmp_name, $file_name, ['zip' => 'application/zip']);
        $allowed_mimes = [
            'application/zip',
            'application/x-zip',
            'application/x-zip-compressed',
            'multipart/x-zip',
        ];

        if (!empty($filetype['ext']) && 'zip' === $filetype['ext'] && !empty($filetype['type']) && in_array($filetype['type'], $allowed_mimes, true)) {
            return true;
        }

        if (class_exists('finfo')) {
            $finfo = new finfo(FILEINFO_MIME_TYPE);
            $mime = strtolower((string) $finfo->file($tmp_name));

            if (in_array($mime, $allowed_mimes, true)) {
                return true;
            }
        }

        return '504b0304' === bin2hex((string) file_get_contents($tmp_name, false, null, 0, 4));
    }

    private function is_plugin_option_name($option_name) {
        $option_name = sanitize_key((string) $option_name);

        return '' !== $option_name && 0 === strpos($option_name, 'feu_einsatz_');
    }

    private function is_plugin_transient_name($option_name) {
        $option_name = sanitize_key((string) $option_name);

        return '' !== $option_name
            && (
                0 === strpos($option_name, '_transient_feu_einsatz_')
                || 0 === strpos($option_name, '_transient_timeout_feu_einsatz_')
            );
    }

    private function is_allowed_report_meta_key($meta_key) {
        $meta_key = (string) $meta_key;

        return '_thumbnail_id' === $meta_key || 0 === strpos($meta_key, '_feu_einsatz_');
    }

    private function is_allowed_attachment_restore_file($relative_file, $mime_type = '') {
        $relative_file = $this->normalize_upload_relative_path($relative_file);
        $mime_type = strtolower(trim((string) $mime_type));

        if ('' === $relative_file) {
            return false;
        }

        $extension = strtolower((string) pathinfo($relative_file, PATHINFO_EXTENSION));
        $allowed_extensions = ['jpg', 'jpeg', 'jpe', 'png', 'gif', 'webp'];
        $allowed_mime_types = ['image/jpeg', 'image/png', 'image/gif', 'image/webp'];

        if (!in_array($extension, $allowed_extensions, true)) {
            return false;
        }

        if ('' !== $mime_type && !in_array($mime_type, $allowed_mime_types, true)) {
            return false;
        }

        return true;
    }

    private function normalize_upload_relative_path($path) {
        $path = ltrim(str_replace('\\', '/', trim((string) $path)), '/');

        if (
            '' === $path
            || false !== strpos($path, "\0")
            || preg_match('#^[A-Za-z]:#', $path)
            || false !== strpos($path, ':')
        ) {
            return '';
        }

        $segments = explode('/', $path);
        $normalized = [];

        foreach ($segments as $segment) {
            if ('' === $segment || '.' === $segment || '..' === $segment) {
                return '';
            }

            $normalized[] = $segment;
        }

        return implode('/', $normalized);
    }

    private function parse_archive_entry_name($entry_name) {
        $entry_name = ltrim(str_replace('\\', '/', (string) $entry_name), '/');

        if (
            '' === $entry_name
            || false !== strpos($entry_name, "\0")
            || preg_match('#^[A-Za-z]:#', $entry_name)
            || preg_match('#(^|/)\.\.(/|$)#', $entry_name)
        ) {
            return false;
        }

        $is_dir = '/' === substr($entry_name, -1);
        $normalized_name = $is_dir ? rtrim($entry_name, '/') : $entry_name;

        if ('manifest.json' === $normalized_name && !$is_dir) {
            return [
                'type' => 'manifest',
                'is_dir' => false,
                'relative' => 'manifest.json',
                'path' => 'manifest.json',
            ];
        }

        if ('uploads' === $normalized_name && $is_dir) {
            return [
                'type' => 'uploads_root',
                'is_dir' => true,
                'relative' => '',
                'path' => 'uploads',
            ];
        }

        if (('records' === $normalized_name && $is_dir)
            || (!$is_dir && preg_match('#^records/[a-z_]+\.ndjson$#D', $normalized_name))) {
            return ['type' => 'records', 'is_dir' => $is_dir, 'path' => $normalized_name];
        }

        if (0 !== strpos($normalized_name, 'uploads/')) {
            return false;
        }

        $relative = $this->normalize_upload_relative_path(substr($normalized_name, strlen('uploads/')));

        if ('' === $relative) {
            return false;
        }

        return [
            'type' => 'upload',
            'is_dir' => $is_dir,
            'relative' => $relative,
            'path' => 'uploads/' . $relative,
        ];
    }

    private function validate_zip_archive($zip) {
        if (!(class_exists('ZipArchive') && $zip instanceof ZipArchive)) {
            return new WP_Error('archive_invalid', __('Archiv konnte nicht verarbeitet werden.', 'feuer-einsatzberichte'));
        }

        $file_count = (int) $zip->numFiles;

        if ($file_count < 1) {
            return new WP_Error('archive_empty', __('Archiv ist leer.', 'feuer-einsatzberichte'));
        }

        if ($file_count > self::MAX_ARCHIVE_FILE_COUNT) {
            return new WP_Error('archive_too_large', __('Archiv enthaelt zu viele Dateien und wurde aus Sicherheitsgruenden blockiert.', 'feuer-einsatzberichte'));
        }

        $manifest_size = 0;
        $paths = [];
        $total_uncompressed_bytes = 0;

        for ($index = 0; $index < $file_count; $index++) {
            $stat = $zip->statIndex($index);

            if (!is_array($stat) || empty($stat['name'])) {
                return new WP_Error('archive_invalid_entry', __('Archiv enthält ungültige Einträge.', 'feuer-einsatzberichte'));
            }

            $entry = $this->parse_archive_entry_name($stat['name']);

            if (false === $entry) {
                return new WP_Error('archive_invalid_path', __('Archiv enthaelt unzulaessige Dateipfade und wurde blockiert.', 'feuer-einsatzberichte'));
            }

            if (isset($paths[$entry['path']])) {
                return new WP_Error('archive_duplicate_entry', __('Das Archiv enthält einen Dateipfad mehrfach.', 'feuer-einsatzberichte'));
            }
            $paths[$entry['path']] = true;
            $entry_size = isset($stat['size']) ? max(0, (int) $stat['size']) : 0;

            if ('manifest' === $entry['type']) {
                if ('manifest.json' !== $stat['name'] || $entry_size < 2) {
                    return new WP_Error('manifest_invalid', __('manifest.json ist ungültig.', 'feuer-einsatzberichte'));
                }
                $manifest_size = $entry_size;
            }

            $total_uncompressed_bytes += $entry_size;

            if ($total_uncompressed_bytes > self::MAX_ARCHIVE_UNCOMPRESSED_BYTES) {
                return new WP_Error('archive_uncompressed_limit', __('Archiv wurde blockiert, weil das entpackte Volumen zu gross ist.', 'feuer-einsatzberichte'));
            }
        }

        if (!$manifest_size) {
            return new WP_Error('manifest_missing', __('manifest.json fehlt im Archiv.', 'feuer-einsatzberichte'));
        }

        return $manifest_size;
    }

    private function extract_archive_safely($zip, $extract_dir, $start_index = 0, $checkpoint = null) {
        $file_count = (int) $zip->numFiles;

        for ($index = $start_index; $index < $file_count; $index++) {
            $stat = $zip->statIndex($index);

            if (!is_array($stat) || empty($stat['name'])) {
                return new WP_Error('archive_invalid_entry', __('Archiv enthält ungültige Einträge.', 'feuer-einsatzberichte'));
            }

            $entry = $this->parse_archive_entry_name($stat['name']);

            if (false === $entry) {
                return new WP_Error('archive_invalid_path', __('Archiv enthaelt unzulaessige Dateipfade und wurde blockiert.', 'feuer-einsatzberichte'));
            }

            if ($checkpoint && $index > $start_index && $index % 25 === 0) {
                $checkpoint($index, $file_count);
            }
            if ('records' === $entry['type']) {
                $destination = trailingslashit($extract_dir) . $entry['path'];
            } elseif ('manifest' === $entry['type']) {
                $destination = trailingslashit($extract_dir) . 'manifest.json';
            } elseif ('uploads_root' === $entry['type']) {
                $destination = trailingslashit($extract_dir) . 'uploads';
            } else {
                $destination = trailingslashit($extract_dir) . 'uploads/' . $entry['relative'];
            }

            if ($entry['is_dir']) {
                if (!wp_mkdir_p($destination)) {
                    return new WP_Error('archive_extract_failed', __('Archiv konnte nicht sicher entpackt werden.', 'feuer-einsatzberichte'));
                }

                continue;
            }

            if (!wp_mkdir_p(dirname($destination))) {
                return new WP_Error('archive_extract_failed', __('Archiv konnte nicht sicher entpackt werden.', 'feuer-einsatzberichte'));
            }

            $stream = $zip->getStream($stat['name']);

            if (!is_resource($stream)) {
                return new WP_Error('archive_extract_failed', __('Archiv konnte nicht sicher entpackt werden.', 'feuer-einsatzberichte'));
            }

            $temporary = $destination . '.part';
            $handle = @fopen($temporary, 'wb');

            if (false === $handle) {
                fclose($stream);

                return new WP_Error('archive_extract_failed', __('Archiv konnte nicht sicher entpackt werden.', 'feuer-einsatzberichte'));
            }

            $size = (int) $stat['size'];
            $written = stream_copy_to_stream($stream, $handle, $size + 1);
            $input_closed = fclose($stream);
            $output_closed = fclose($handle);

            if ($size !== $written || !$input_closed || !$output_closed
                || hash_file('crc32b', $temporary) !== sprintf('%08x', $stat['crc']) || !@rename($temporary, $destination)) {
                @unlink($temporary);

                return new WP_Error('archive_extract_failed', __('Archiv konnte nicht sicher entpackt werden.', 'feuer-einsatzberichte'));
            }
        }

        if ($checkpoint) {
            $checkpoint($file_count, $file_count);
        }
        return true;
    }

    private function normalize_restore_manifest($manifest) {
        if (is_array($manifest) && 2 === ($manifest['manifest_version'] ?? null)) {
            return $this->normalize_streamed_manifest($manifest);
        }
        if (!is_array($manifest) || !isset($manifest['reports'], $manifest['options'])
            || !is_array($manifest['reports']) || !is_array($manifest['options'])
            || (isset($manifest['manifest_version']) && 1 !== $manifest['manifest_version'])) {
            return new WP_Error('manifest_invalid', __('manifest.json ist ungültig.', 'feuer-einsatzberichte'));
        }

        $manifest['options'] = isset($manifest['options']) && is_array($manifest['options']) ? $manifest['options'] : [];
        $manifest['transients'] = isset($manifest['transients']) && is_array($manifest['transients']) ? $manifest['transients'] : [];
        $manifest['reports'] = isset($manifest['reports']) && is_array($manifest['reports']) ? $manifest['reports'] : [];
        $manifest['comments'] = isset($manifest['comments']) && is_array($manifest['comments']) ? $manifest['comments'] : [];
        $manifest['terms'] = isset($manifest['terms']) && is_array($manifest['terms']) ? $manifest['terms'] : [];
        $manifest['keyword_terms'] = isset($manifest['keyword_terms']) && is_array($manifest['keyword_terms']) ? $manifest['keyword_terms'] : [];
        $manifest['attachments'] = isset($manifest['attachments']) && is_array($manifest['attachments']) ? $manifest['attachments'] : [];

        $tables = isset($manifest['tables']) && is_array($manifest['tables']) ? $manifest['tables'] : [];

        foreach (['participants', 'stats', 'statistics_cache', 'organizations', 'logs'] as $table_key) {
            $tables[$table_key] = isset($tables[$table_key]) && is_array($tables[$table_key]) ? $tables[$table_key] : [];
        }

        $manifest['tables'] = $tables;

        return $manifest;
    }

    private function ensure_private_directory($path) {
        if (!file_exists($path)) {
            wp_mkdir_p($path);
        }

        $index_php_file = trailingslashit($path) . 'index.php';
        if (!file_exists($index_php_file)) {
            file_put_contents($index_php_file, "<?php\n// Silence is golden.\n");
        }

        $index_file = trailingslashit($path) . 'index.html';
        if (!file_exists($index_file)) {
            file_put_contents($index_file, '');
        }

        $htaccess_file = trailingslashit($path) . '.htaccess';
        if (!file_exists($htaccess_file)) {
            file_put_contents(
                $htaccess_file,
                "Options -Indexes\n<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\ndeny from all\n</IfModule>\n"
            );
        }

        $web_config_file = trailingslashit($path) . 'web.config';
        if (!file_exists($web_config_file)) {
            file_put_contents(
                $web_config_file,
                "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n<configuration>\n  <system.webServer>\n    <directoryBrowse enabled=\"false\" />\n    <security>\n      <authorization>\n        <remove users=\"*\" roles=\"\" verbs=\"\" />\n        <add accessType=\"Deny\" users=\"*\" />\n      </authorization>\n    </security>\n  </system.webServer>\n</configuration>\n"
            );
        }
    }

    public function get_archive_storage_dir() {
        if (defined('FEU_EINSATZ_ARCHIVE_DIR') && '' !== trim((string) FEU_EINSATZ_ARCHIVE_DIR)) {
            $path = wp_normalize_path((string) FEU_EINSATZ_ARCHIVE_DIR);
        } else {
            $upload_data = $this->get_upload_data();
            $directory_key = substr(hash_hmac('sha256', home_url('/'), wp_salt('auth')), 0, 24);
            $path = trailingslashit($upload_data['basedir']) . '.feu-private-' . $directory_key;
        }

        $this->ensure_private_directory($path);

        return $path;
    }

    public function get_temp_dir() {
        $path = trailingslashit($this->get_archive_storage_dir()) . '.temp';
        $this->ensure_private_directory($path);

        return $path;
    }

    private function create_work_directory($prefix) {
        $base_dir = trailingslashit($this->get_temp_dir()) . sanitize_key($prefix) . '-' . wp_generate_uuid4();

        wp_mkdir_p($base_dir);

        return $base_dir;
    }

    private function delete_directory_recursive($path) {
        if (!file_exists($path)) {
            return;
        }

        if (is_file($path) || is_link($path)) {
            @unlink($path);
            return;
        }

        $items = scandir($path);

        if (!is_array($items)) {
            return;
        }

        foreach ($items as $item) {
            if ('.' === $item || '..' === $item) {
                continue;
            }

            $this->delete_directory_recursive(trailingslashit($path) . $item);
        }

        @rmdir($path);
    }

    private function count_directory_files($path) {
        if (is_file($path) || is_link($path)) {
            return 1;
        }

        $items = is_dir($path) ? scandir($path) : false;
        if (!is_array($items)) {
            return 0;
        }

        $count = 0;
        foreach ($items as $item) {
            if ('.' === $item || '..' === $item) {
                continue;
            }
            $count += $this->count_directory_files(trailingslashit($path) . $item);
        }

        return $count;
    }

    private function add_directory_to_zip($zip, $folder_path, $base_path) {
        $items = scandir($folder_path);
        $added_entries = 0;

        if (!is_array($items)) {
            return 0;
        }

        foreach ($items as $item) {
            if ('.' === $item || '..' === $item) {
                continue;
            }

            $absolute_path = trailingslashit($folder_path) . $item;
            $relative_path = ltrim(str_replace('\\', '/', substr($absolute_path, strlen($base_path))), '/');

            if (is_dir($absolute_path)) {
                if (!$zip->addEmptyDir($relative_path)) {
                    return new WP_Error('zip_add_directory_failed', __('Ordner konnte nicht in das Archiv aufgenommen werden.', 'feuer-einsatzberichte'));
                }

                $added_entries++;
                $nested_result = $this->add_directory_to_zip($zip, $absolute_path, $base_path);

                if (is_wp_error($nested_result)) {
                    return $nested_result;
                }

                $added_entries += (int) $nested_result;
            } else {
                if (!$zip->addFile($absolute_path, $relative_path)) {
                    return new WP_Error('zip_add_file_failed', __('Datei konnte nicht in das Archiv aufgenommen werden.', 'feuer-einsatzberichte'));
                }

                $added_entries++;
            }
        }

        return $added_entries;
    }

    private function create_zip_from_directory($source_dir, $zip_path, array $media_files = []) {
        if (!class_exists('ZipArchive')) {
            return new WP_Error('missing_zip', __('ZipArchive ist auf diesem Server nicht verfügbar.', 'feuer-einsatzberichte'));
        }

        $zip = new ZipArchive();
        $result = $zip->open($zip_path, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        if (true !== $result) {
            return new WP_Error('zip_open_failed', __('Archiv konnte nicht erstellt werden.', 'feuer-einsatzberichte'));
        }

        $entries_result = $this->add_directory_to_zip($zip, $source_dir, trailingslashit($source_dir));

        if (is_wp_error($entries_result)) {
            $zip->close();
            @unlink($zip_path);

            return $entries_result;
        }

        if ((int) $entries_result < 1) {
            $zip->close();
            @unlink($zip_path);

            return new WP_Error('zip_empty', __('Archiv wurde erzeugt, enthaelt aber keine Dateien.', 'feuer-einsatzberichte'));
        }

        foreach ($media_files as $relative => $file) {
            if (!$zip->addFile($file, 'uploads/' . $relative)) {
                $zip->close();
                @unlink($zip_path);
                return new WP_Error('zip_add_file_failed', sprintf(__('Die Datei %s konnte nicht in das Archiv aufgenommen werden.', 'feuer-einsatzberichte'), $relative));
            }
        }

        if (true !== $zip->close()) {
            @unlink($zip_path);

            return new WP_Error('zip_close_failed', __('Archiv konnte nicht sauber abgeschlossen werden.', 'feuer-einsatzberichte'));
        }

        clearstatcache(true, $zip_path);

        if (!file_exists($zip_path)) {
            return new WP_Error('zip_missing', __('Archivdatei wurde nicht geschrieben.', 'feuer-einsatzberichte'));
        }

        if ((int) filesize($zip_path) < 32) {
            @unlink($zip_path);

            return new WP_Error('zip_too_small', __('Archiv wurde erzeugt, ist aber ungueltig oder leer.', 'feuer-einsatzberichte'));
        }

        return $zip_path;
    }

    private function get_current_user_summary() {
        $user = wp_get_current_user();

        return [
            'id' => get_current_user_id(),
            'login' => $user instanceof WP_User ? (string) $user->user_login : '',
            'display_name' => $user instanceof WP_User ? (string) $user->display_name : '',
            'email' => $user instanceof WP_User ? (string) $user->user_email : '',
        ];
    }

    private function get_plugin_option_names() {
        global $wpdb;

        $names = $wpdb->get_col(
            "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE 'feu_einsatz_%'"
        );

        return array_values(array_filter((array) $names, static function ($name) {
            return str_starts_with((string) $name, 'feu_einsatz_');
        }));
    }

    private function collect_plugin_options() {
        $options = [];

        foreach ((array) $this->get_plugin_option_names() as $option_name) {
            $options[$option_name] = get_option($option_name);
        }

        return $options;
    }

    private function collect_plugin_transients() {
        global $wpdb;

        $rows = $wpdb->get_results(
            "SELECT option_name, option_value FROM {$wpdb->options}
             WHERE option_name LIKE '_transient_feu_einsatz_%'
             OR option_name LIKE '_transient_timeout_feu_einsatz_%'"
        );

        $transients = [];

        foreach ((array) $rows as $row) {
            if (
                !str_starts_with($row->option_name, '_transient_feu_einsatz_')
                && !str_starts_with($row->option_name, '_transient_timeout_feu_einsatz_')
            ) {
                continue;
            }
            $transients[$row->option_name] = maybe_unserialize($row->option_value);
        }

        return $transients;
    }

    private function get_report_post_ids() {
        global $wpdb;

        $post_ids = $wpdb->get_col(
            $wpdb->prepare(
                "SELECT DISTINCT pm.post_id FROM {$wpdb->postmeta} pm
                 INNER JOIN {$wpdb->posts} p ON p.ID = pm.post_id
                 WHERE p.post_type IN ('post', 'einsatzbericht')
                   AND pm.meta_key = %s AND pm.meta_value = %s",
                '_feu_einsatz_einsatzbericht',
                '1'
            )
        );
        if ('' !== (string) $wpdb->last_error) {
            throw new RuntimeException(__('Die vorhandenen Einsatzberichte konnten nicht für das Archiv gelesen werden.', 'feuer-einsatzberichte'));
        }
        return array_map('absint', (array) $post_ids);
    }

    private function collect_report_records(): iterable {
        global $wpdb;

        $report_post_ids = $this->get_report_post_ids();

        foreach ($report_post_ids as $post_id) {
            $post = get_post($post_id);

            if (!($post instanceof WP_Post)) {
                continue;
            }

            $meta_rows = $wpdb->get_results(
                $wpdb->prepare(
                    "SELECT meta_key, meta_value FROM {$wpdb->postmeta} WHERE post_id = %d",
                    $post_id
                )
            );

            $meta = [];

            foreach ((array) $meta_rows as $meta_row) {
                if (0 !== strpos((string) $meta_row->meta_key, '_feu_einsatz_') && '_thumbnail_id' !== (string) $meta_row->meta_key) {
                    continue;
                }

                $meta[] = [
                    'key' => (string) $meta_row->meta_key,
                    'value' => maybe_unserialize($meta_row->meta_value),
                ];
            }

            $author = get_userdata((int) $post->post_author);

            $report_keyword_ids = taxonomy_exists(FEU_Einsatz_Report_Taxonomy::TAXONOMY)
                ? wp_get_object_terms($post_id, FEU_Einsatz_Report_Taxonomy::TAXONOMY, ['fields' => 'ids'])
                : [];
            if (is_wp_error($report_keyword_ids)) {
                $report_keyword_ids = [];
            }

            yield [
                'id' => (int) $post_id,
                'post' => [
                    'post_type' => (string) $post->post_type,
                    'post_title' => (string) $post->post_title,
                    'post_content' => (string) $post->post_content,
                    'post_excerpt' => (string) $post->post_excerpt,
                    'post_status' => (string) $post->post_status,
                    'post_date' => (string) $post->post_date,
                    'post_date_gmt' => (string) $post->post_date_gmt,
                    'post_password' => (string) $post->post_password,
                    'post_name' => (string) $post->post_name,
                    'comment_status' => (string) $post->comment_status,
                    'ping_status' => (string) $post->ping_status,
                    'menu_order' => (int) $post->menu_order,
                    'author_login' => $author instanceof WP_User ? (string) $author->user_login : '',
                ],
                'categories' => array_map('absint', wp_get_post_categories($post_id)),
                'stichworte' => array_map('absint', (array) $report_keyword_ids),
                'meta' => $meta,
            ];
        }
    }

    private function collect_comment_records(array $report_ids): iterable {
        foreach (array_chunk($report_ids, 100) as $post_ids) {
            for ($offset = 0; ; $offset += 250) {
                $comments = get_comments([
                    'post__in' => $post_ids, 'status' => 'all', 'orderby' => 'comment_ID',
                    'order' => 'ASC', 'number' => 250, 'offset' => $offset,
                    'cache_results' => false, 'update_comment_meta_cache' => false,
                ]);
                foreach ($comments as $comment) {
                    $user = !empty($comment->user_id) ? get_userdata((int) $comment->user_id) : null;
                    yield [
                        'comment_id' => (int) $comment->comment_ID,
                        'post_id' => (int) $comment->comment_post_ID,
                        'parent_id' => (int) $comment->comment_parent,
                        'author' => (string) $comment->comment_author,
                        'author_email' => (string) $comment->comment_author_email,
                        'author_url' => (string) $comment->comment_author_url,
                        'content' => (string) $comment->comment_content,
                        'date' => (string) $comment->comment_date,
                        'approved' => (string) $comment->comment_approved,
                        'type' => (string) $comment->comment_type,
                        'user_login' => $user instanceof WP_User ? (string) $user->user_login : '',
                    ];
                }
                if (count($comments) < 250) {
                    break;
                }
            }
        }
    }

    private function collect_term_records($report_records, array $keyword_terms) {
        $term_ids = array_column($keyword_terms, 'legacy_category_id');

        foreach ((array) $report_records as $report) {
            foreach ((array) $report['categories'] as $term_id) {
                $term_ids[] = absint($term_id);
            }
        }

        foreach ((array) get_option('feu_einsatz_categories', []) as $term_id) {
            $term_ids[] = absint($term_id);
        }

        $term_ids = array_values(array_unique(array_filter($term_ids)));
        $terms = [];

        foreach ($term_ids as $term_id) {
            $term = get_term($term_id, 'category');

            if (!$term || is_wp_error($term)) {
                continue;
            }

            $terms[$term_id] = [
                'term_id' => (int) $term->term_id,
                'name' => (string) $term->name,
                'slug' => (string) $term->slug,
                'description' => (string) $term->description,
                'parent' => (int) $term->parent,
            ];

            foreach (array_reverse(get_ancestors($term->term_id, 'category')) as $ancestor_id) {
                $ancestor = get_term($ancestor_id, 'category');

                if ($ancestor && !is_wp_error($ancestor)) {
                    $terms[$ancestor_id] = [
                        'term_id' => (int) $ancestor->term_id,
                        'name' => (string) $ancestor->name,
                        'slug' => (string) $ancestor->slug,
                        'description' => (string) $ancestor->description,
                        'parent' => (int) $ancestor->parent,
                    ];
                }
            }
        }

        return array_values($terms);
    }

    private function collect_keyword_term_records($report_records) {
        if (!taxonomy_exists(FEU_Einsatz_Report_Taxonomy::TAXONOMY)) {
            return [];
        }
        $ids = FEU_Einsatz_Report_Taxonomy::enabled()
            ? FEU_Einsatz_Report_Taxonomy::get_selected_ids()
            : [];
        foreach ((array) $report_records as $report) {
            $ids = array_merge($ids, array_map('absint', (array) ($report['stichworte'] ?? [])));
        }
        $records = [];
        foreach (array_values(array_unique(array_filter($ids))) as $id) {
            foreach (array_merge(array_reverse(get_ancestors($id, FEU_Einsatz_Report_Taxonomy::TAXONOMY)), [$id]) as $candidate_id) {
                $term = get_term((int) $candidate_id, FEU_Einsatz_Report_Taxonomy::TAXONOMY);
                if (!($term instanceof WP_Term)) {
                    continue;
                }
                $records[(int) $term->term_id] = [
                    'term_id' => (int) $term->term_id,
                    'name' => (string) $term->name,
                    'slug' => (string) $term->slug,
                    'description' => (string) $term->description,
                    'parent' => (int) $term->parent,
                    'legacy_category_id' => (int) get_term_meta((int) $term->term_id, FEU_Einsatz_Report_Taxonomy::LEGACY_TERM_META, true),
                ];
            }
        }
        return array_values($records);
    }

    private function get_table_rows($table_name): iterable {
        global $wpdb;

        $last_id = 0;
        do {
            $rows = $wpdb->get_results($wpdb->prepare("SELECT * FROM {$table_name} WHERE id > %d ORDER BY id LIMIT 250", $last_id), ARRAY_A);
            if (null === $rows || '' !== (string) $wpdb->last_error) {
                throw new RuntimeException(sprintf(__('Die Tabelle %s konnte nicht für das Archiv gelesen werden.', 'feuer-einsatzberichte'), $table_name));
            }
            foreach ($rows as $row) {
                yield $row;
                $last_id = (int) $row['id'];
            }
        } while (250 === count($rows));
    }

    private function collect_plugin_attachment_ids(iterable $report_records) {
        $attachment_ids = [];

        foreach ($report_records as $report) {
            foreach ((array) $report['meta'] as $meta_row) {
                $key = isset($meta_row['key']) ? (string) $meta_row['key'] : '';
                $value = isset($meta_row['value']) ? $meta_row['value'] : null;

                if (in_array($key, ['_thumbnail_id', '_feu_einsatz_generated_map_thumbnail_id'], true)) {
                    $attachment_ids[] = absint($value);
                }

                if ('_feu_einsatz_gallery' === $key && is_array($value)) {
                    $attachment_ids = array_merge($attachment_ids, array_map('absint', $value));
                }
            }
        }

        $participant_rows = $this->get_table_rows($this->db->get_participant_table_name());

        foreach ($participant_rows as $participant_row) {
            $gallery_ids = isset($participant_row['gallery_ids']) ? json_decode((string) $participant_row['gallery_ids'], true) : [];
            $attachment_ids = array_merge($attachment_ids, array_map('absint', (array) $gallery_ids));
            $attachment_ids[] = isset($participant_row['primary_image_id']) ? absint($participant_row['primary_image_id']) : 0;
        }

        foreach (['feu_einsatz_photo_watermark_image_id', 'feu_einsatz_area_station_logo_id'] as $image_option) {
            $attachment_ids[] = absint(get_option($image_option, 0));
        }

        return array_values(array_unique(array_filter($attachment_ids)));
    }

    private function is_plugin_owned_attachment($attachment_id) {
        $attachment_id = absint($attachment_id);

        if (!$attachment_id || 'attachment' !== get_post_type($attachment_id)) {
            return false;
        }

        if ('1' === (string) get_post_meta($attachment_id, '_feu_einsatz_generated_map_preview', true)) {
            return true;
        }

        $attached_file = wp_normalize_path((string) get_attached_file($attachment_id));
        if ('' === $attached_file) {
            return false;
        }

        $upload_data = $this->get_upload_data();
        $upload_base = trailingslashit(wp_normalize_path((string) $upload_data['basedir']));
        $relative_file = 0 === strpos($attached_file, $upload_base)
            ? ltrim(substr($attached_file, strlen($upload_base)), '/')
            : '';

        return '' !== $relative_file && (
            0 === strpos($relative_file, 'feuer-einsatzberichte/')
            || 0 === strpos($relative_file, 'feuer-einsatzberichte-watermarked/')
            || 0 === strpos($relative_file, 'feuer-einsatzberichte-area/')
        );
    }

    private function get_attachment_file_variants($attachment_id) {
        $variants = [];
        $attached_file = get_post_meta($attachment_id, '_wp_attached_file', true);

        if (!empty($attached_file)) {
            $variants[] = (string) $attached_file;
        }

        $metadata = wp_get_attachment_metadata($attachment_id);

        if (is_array($metadata)) {
            $base_dir = !empty($attached_file) ? dirname((string) $attached_file) : '';

            if (!empty($metadata['sizes']) && is_array($metadata['sizes'])) {
                foreach ($metadata['sizes'] as $size_data) {
                    if (empty($size_data['file'])) {
                        continue;
                    }

                    $variants[] = ('.' === $base_dir || '' === $base_dir)
                        ? (string) $size_data['file']
                        : trailingslashit($base_dir) . $size_data['file'];
                }
            }

            if (!empty($metadata['original_image'])) {
                $variants[] = ('.' === $base_dir || '' === $base_dir)
                    ? (string) $metadata['original_image']
                    : trailingslashit($base_dir) . $metadata['original_image'];
            }
        }

        return array_values(array_unique(array_filter($variants)));
    }

    private function build_attachment_record($attachment_id) {
        $attachment = get_post($attachment_id);

        if (!($attachment instanceof WP_Post) || 'attachment' !== $attachment->post_type) {
            return null;
        }

        return [
            'id' => (int) $attachment_id,
            'post_title' => (string) $attachment->post_title,
            'post_excerpt' => (string) $attachment->post_excerpt,
            'post_content' => (string) $attachment->post_content,
            'post_date' => (string) $attachment->post_date,
            'post_mime_type' => (string) $attachment->post_mime_type,
            'alt' => (string) get_post_meta($attachment_id, '_wp_attachment_image_alt', true),
            'attached_file' => (string) get_post_meta($attachment_id, '_wp_attached_file', true),
            'metadata' => wp_get_attachment_metadata($attachment_id),
            'files' => $this->get_attachment_file_variants($attachment_id),
        ];
    }

    private function collect_attachment_records($attachment_ids) {
        $records = [];

        foreach ((array) $attachment_ids as $attachment_id) {
            $record = $this->build_attachment_record(absint($attachment_id));

            if (!empty($record)) {
                $records[] = $record;
            }
        }

        return $records;
    }

    private function build_manifest_summary($payload) {
        $summary = [
            'archive_key' => isset($payload['archive_key']) ? (string) $payload['archive_key'] : '',
            'label' => isset($payload['label']) ? (string) $payload['label'] : '',
            'created_at' => isset($payload['created_at']) ? $payload['created_at'] : current_time('mysql'),
            'reports' => isset($payload['reports']) && is_array($payload['reports']) ? count($payload['reports']) : 0,
            'comments' => isset($payload['comments']) && is_array($payload['comments']) ? count($payload['comments']) : 0,
            'attachments' => isset($payload['attachments']) && is_array($payload['attachments']) ? count($payload['attachments']) : 0,
            'participants' => isset($payload['tables']['participants']) && is_array($payload['tables']['participants']) ? count($payload['tables']['participants']) : 0,
            'statistics_cache' => isset($payload['tables']['statistics_cache']) && is_array($payload['tables']['statistics_cache']) ? count($payload['tables']['statistics_cache']) : 0,
            'organizations' => isset($payload['tables']['organizations']) && is_array($payload['tables']['organizations']) ? count($payload['tables']['organizations']) : 0,
            'logs' => isset($payload['tables']['logs']) && is_array($payload['tables']['logs']) ? count($payload['tables']['logs']) : 0,
        ];
        if (2 === ($payload['manifest_version'] ?? 1)) {
            foreach (array_intersect_key($payload['records'], $summary) as $kind => $descriptor) {
                $summary[$kind] = $descriptor['count'];
            }
        }
        return $summary;
    }

    private function build_backup_payload(string $directory, array &$media_files): array {
        $report_ids = [];
        $references = [];
        $reports = (function () use (&$report_ids, &$references) {
            foreach ($this->collect_report_records() as $report) {
                $report_ids[] = $report['id'];
                $references[] = [
                    'categories' => $report['categories'],
                    'stichworte' => $report['stichworte'],
                    'meta' => array_filter($report['meta'], static function ($row) {
                        return in_array($row['key'], ['_thumbnail_id', '_feu_einsatz_generated_map_thumbnail_id', '_feu_einsatz_gallery'], true);
                    }),
                ];
                yield $report;
            }
        })();
        $sections = ['reports' => $this->write_archive_section($directory, 'reports', $reports)];
        $keywords = $this->collect_keyword_term_records($references);
        $attachments = $this->collect_attachment_records($this->collect_plugin_attachment_ids($references));
        $media_files = $this->collect_archive_media_files($attachments);
        $sources = [
            'options' => $this->collect_plugin_options(),
            'transients' => $this->collect_plugin_transients(),
            'comments' => $this->collect_comment_records($report_ids),
            'terms' => $this->collect_term_records($references, $keywords),
            'keyword_terms' => $keywords,
            'attachments' => $attachments,
            'participants' => $this->get_table_rows($this->db->get_participant_table_name()),
            'stats' => $this->get_table_rows($this->db->get_stats_table_name()),
            'statistics_cache' => $this->get_table_rows($this->db->get_statistics_cache_table_name()),
            'organizations' => $this->get_table_rows($this->db->get_organization_table_name()),
            'logs' => $this->get_table_rows($this->db->get_log_table_name()),
        ];
        unset($references);
        foreach ($sources as $kind => $rows) {
            $sections[$kind] = $this->write_archive_section($directory, $kind, $rows);
        }
        $creator = $this->get_current_user_summary();
        $upload_data = $this->get_upload_data();

        return [
            'manifest_version' => 2,
            'records' => $sections,
            'created_at' => current_time('mysql'),
            'creator' => $creator,
            'site' => [
                'name' => get_bloginfo('name'),
                'home_url' => home_url('/'),
                'site_url' => site_url('/'),
                'upload_basedir' => $upload_data['basedir'],
                'upload_baseurl' => $upload_data['baseurl'],
            ],
            'plugin' => [
                'version' => FEU_EINSATZ_VERSION,
                'schema_version' => (string) get_option('feu_einsatz_schema_version', ''),
            ],
        ];
    }

    private function collect_archive_media_files(array $attachments): array {
        $upload_data = $this->get_upload_data();
        $files = [];

        foreach ($attachments as $attachment) {
            foreach ($attachment['files'] as $relative_file) {
                $relative_file = $this->normalize_upload_relative_path($relative_file);

                if ('' === $relative_file) {
                    continue;
                }

                $source_path = trailingslashit($upload_data['basedir']) . $relative_file;
                if (is_file($source_path)) {
                    $files[$relative_file] = $source_path;
                }
            }
        }
        return $files;
    }

    public function create_archive($label = '', $enforce_retention = true) {
        $lock = $this->acquire_restore_lock();
        if (is_wp_error($lock)) {
            return $lock;
        }
        try {
            return $this->build_archive($label, $enforce_retention, 'created');
        } finally {
            fclose($lock);
        }
    }

    private function build_archive($label, $enforce_retention, $source) {
        $work_dir = $this->create_work_directory('archive-build');
        $archive_key = 'feuer-einsatzberichte-archive-' . gmdate('YmdHis') . '-' . wp_generate_password(8, false, false);
        $archive_filename = sanitize_file_name($archive_key . '.zip');
        $archive_path = trailingslashit($this->get_archive_storage_dir()) . $archive_filename;
        $archive_label = '' !== trim((string) $label)
            ? trim((string) $label)
            : sprintf(__('Archiv %s', 'feuer-einsatzberichte'), current_time('d.m.Y H:i'));

        try {
            $media_files = [];
            $payload = $this->build_backup_payload($work_dir, $media_files);
            $payload['archive_key'] = $archive_key;
            $payload['label'] = $archive_label;
            $payload['source'] = $source;
            $summary = $this->build_manifest_summary($payload);
            $payload['summary'] = $summary;

            $this->write_streamed_manifest($payload, $work_dir);

            $zip_result = $this->create_zip_from_directory($work_dir, $archive_path, $media_files);

            if (is_wp_error($zip_result)) {
                return $zip_result;
            }
            $zip = new ZipArchive();
            $validation = new WP_Error('archive_invalid', __('Das erstellte Archiv konnte nicht erneut geprüft werden.', 'feuer-einsatzberichte'));
            if (true === $zip->open($archive_path, ZipArchive::RDONLY)) {
                $validation = $this->validate_zip_archive($zip);
                $zip->close();
            }
            if (is_wp_error($validation)) {
                @unlink($archive_path);
                return $validation;
            }

            $creator = $this->get_current_user_summary();
            $record_result = $this->db->save_archive([
                'archive_key' => $archive_key,
                'filename' => $archive_filename,
                'label' => $archive_label,
                'file_size' => file_exists($archive_path) ? filesize($archive_path) : 0,
                'created_by' => $creator['id'],
                'created_by_name' => $creator['display_name'] ?: $creator['login'],
                'source' => $source,
                'manifest' => $summary,
            ]);

            if (false === $record_result) {
                return new WP_Error('archive_record_failed', __('Archiv wurde erstellt, aber die Archivliste konnte nicht aktualisiert werden.', 'feuer-einsatzberichte'));
            }
            $record = $this->db->get_archive_by_key($archive_key);
            if (!$record) {
                return new WP_Error('archive_record_failed', __('Der neue Eintrag konnte nicht aus der Archivliste gelesen werden.', 'feuer-einsatzberichte'));
            }

            if ($enforce_retention) {
                $this->enforce_retention_limit();
            }

            FEU_Einsatz_Logger::log(
                'archive_created',
                'archive',
                0,
                __('Archiv erstellt', 'feuer-einsatzberichte'),
                [
                    'archive_key' => $archive_key,
                    'filename' => $archive_filename,
                    'summary' => $summary,
                ]
            );

            return [
                'archive_key' => $archive_key,
                'filename' => $archive_filename,
                'path' => $archive_path,
                'id' => (int) $record->id,
                'summary' => $summary,
            ];
        } catch (Throwable $error) {
            return new WP_Error('archive_create_failed', $error->getMessage());
        } finally {
            $this->delete_directory_recursive($work_dir);
        }
    }

    private function read_manifest_from_zip($archive_path, $defer_large_manifest = false) {
        if (!class_exists('ZipArchive') || !file_exists($archive_path)) {
            return new WP_Error('archive_missing', __('Archiv konnte nicht gelesen werden.', 'feuer-einsatzberichte'));
        }

        $zip = new ZipArchive();
        $result = $zip->open($archive_path);

        if (true !== $result) {
            return new WP_Error('archive_open_failed', __('Archiv konnte nicht geöffnet werden.', 'feuer-einsatzberichte'));
        }

        try {
            $size = $this->validate_zip_archive($zip);
            if (is_wp_error($size)) {
                return $size;
            }

            $memory = $this->check_manifest_memory($size);
            if ($defer_large_manifest && ($size > 1048576 || is_wp_error($memory))) {
                return ['summary' => ['manifest_validation' => 'pending']];
            }
            if (is_wp_error($memory)) {
                return $memory;
            }

            $content = $zip->getFromName('manifest.json', $size + 1);
            if (!is_string($content) || strlen($content) !== $size) {
                return new WP_Error('manifest_read_failed', __('manifest.json konnte nicht vollständig gelesen werden.', 'feuer-einsatzberichte'));
            }
            return $this->normalize_restore_manifest(json_decode($content, true));
        } finally {
            $zip->close();
        }
    }

    private function register_uploaded_archive($archive_path, $source = 'uploaded', $manifest_override = null) {
        $manifest = is_array($manifest_override) ? $manifest_override : $this->read_manifest_from_zip($archive_path, true);

        if (is_wp_error($manifest)) {
            return $manifest;
        }

        $archive_key = is_string($manifest['archive_key'] ?? null) ? substr(sanitize_key($manifest['archive_key']), 0, 64) : '';
        if ('' === $archive_key || $this->db->get_archive_by_key($archive_key)) {
            $archive_key = 'feu-einsatz-upload-' . wp_generate_uuid4();
        }

        $creator = $this->get_current_user_summary();
        $manifest_creator = !empty($manifest['creator']) && is_array($manifest['creator']) ? $manifest['creator'] : [];
        $original_creator_name = '';

        if (!empty($manifest_creator['display_name'])) {
            $original_creator_name = (string) $manifest_creator['display_name'];
        } elseif (!empty($manifest_creator['login'])) {
            $original_creator_name = (string) $manifest_creator['login'];
        }

        $original_creator_id = !empty($manifest_creator['login'])
            ? $this->map_user_by_login((string) $manifest_creator['login'])
            : 0;
        $summary = !empty($manifest['summary']) && is_array($manifest['summary'])
            ? $manifest['summary']
            : $this->build_manifest_summary($manifest);

        $result = $this->db->save_archive([
            'archive_key' => $archive_key,
            'filename' => basename($archive_path),
            'label' => !empty($manifest['label']) ? $manifest['label'] : basename($archive_path),
            'file_size' => file_exists($archive_path) ? filesize($archive_path) : 0,
            'created_by' => $original_creator_id,
            'created_by_name' => '' !== $original_creator_name ? $original_creator_name : ($creator['display_name'] ?: $creator['login']),
            'source' => $source,
            'notes' => !empty($manifest['notes']) ? (string) $manifest['notes'] : '',
            'manifest' => $summary,
            'created_at' => 'ftp' === $source
                ? current_time('mysql')
                : (!empty($manifest['created_at']) ? (string) $manifest['created_at'] : current_time('mysql')),
        ]);

        if (false === $result) {
            return new WP_Error('archive_register_failed', __('Archiv konnte nicht in der Liste registriert werden.', 'feuer-einsatzberichte'));
        }

        return $this->db->get_archive_by_key($archive_key);
    }

    private function enforce_retention_limit() {
        $limit = max(1, absint(get_option('feu_einsatz_backup_retention_limit', 5)));
        $archives = array_values(array_filter($this->db->get_archives(500), static function ($archive) {
            return 'created' === $archive->source;
        }));

        if (count($archives) <= $limit) {
            return;
        }

        $archives_to_delete = array_slice($archives, $limit);

        foreach ($archives_to_delete as $archive) {
            $job = $this->read_restore_job();
            if (in_array($job['status'], ['queued', 'running'], true) && (int) $archive->id === (int) $job['archive_id']) {
                continue;
            }
            $archive_path = trailingslashit($this->get_archive_storage_dir()) . $archive->filename;

            if (file_exists($archive_path)) {
                @unlink($archive_path);
            }

            $this->db->delete_archive((int) $archive->id);

            FEU_Einsatz_Logger::log(
                'archive_pruned',
                'archive',
                (int) $archive->id,
                __('Archiv wegen Aufbewahrungslimit entfernt', 'feuer-einsatzberichte'),
                [
                    'filename' => $archive->filename,
                    'retention_limit' => $limit,
                ]
            );
        }
    }

    public function get_archives() {
        $this->import_ftp_archives();
        return $this->db->get_archives(200);
    }

    public function get_ftp_import_status() {
        return $this->ftp_import_status;
    }

    /** Register valid ZIP files placed in the documented FTP import folder. */
    private function import_ftp_archives() {
        $this->ftp_import_status = [
            'directory' => '',
            'zip_files' => 0,
            'imported' => [],
            'issues' => [],
        ];

        $uploads = $this->get_upload_data();
        if (!empty($uploads['error']) || empty($uploads['basedir'])) {
            $this->ftp_import_status['issues'][] = !empty($uploads['error'])
                ? (string) $uploads['error']
                : __('Der WordPress-Upload-Ordner ist nicht verfügbar.', 'feuer-einsatzberichte');

            return;
        }

        $incoming_dir = trailingslashit($uploads['basedir']) . 'feuer-einsatzberichte-import';
        $this->ftp_import_status['directory'] = $incoming_dir;
        $this->ensure_private_directory($incoming_dir);
        if (!is_dir($incoming_dir) || !is_readable($incoming_dir)) {
            $this->ftp_import_status['issues'][] = __('Der FTP-Importordner kann nicht gelesen werden. Bitte Ordnerrechte und den Upload-Pfad prüfen.', 'feuer-einsatzberichte');

            return;
        }

        if (!is_writable($incoming_dir)) {
            $this->ftp_import_status['issues'][] = __('Der FTP-Importordner ist nicht beschreibbar. PHP muss Dateien daraus verschieben oder entfernen können.', 'feuer-einsatzberichte');

            return;
        }

        $import_lock = @fopen(trailingslashit($incoming_dir) . '.import.lock', 'c+b');
        if (false === $import_lock) {
            $this->ftp_import_status['issues'][] = __('Der FTP-Import konnte nicht gesperrt werden. Bitte Ordnerrechte prüfen.', 'feuer-einsatzberichte');
            return;
        }
        try {
            if (flock($import_lock, LOCK_EX | LOCK_NB)) {
                $this->scan_ftp_archives($incoming_dir);
            } else {
                $this->ftp_import_status['issues'][] = __('Der FTP-Import wird bereits geprüft. Laden Sie die Seite erneut.', 'feuer-einsatzberichte');
            }
        } finally {
            fclose($import_lock);
        }
    }

    private function scan_ftp_archives($incoming_dir) {
        $files = scandir($incoming_dir);
        if (!is_array($files)) {
            $this->ftp_import_status['issues'][] = __('Die Dateien im FTP-Importordner konnten nicht gelesen werden.', 'feuer-einsatzberichte');

            return;
        }

        $zip_files = array_values(array_filter($files, static function ($file) use ($incoming_dir) {
            $path = trailingslashit($incoming_dir) . $file;
            return !is_link($path) && is_file($path)
                && 'zip' === strtolower(pathinfo($file, PATHINFO_EXTENSION));
        }));
        $this->ftp_import_status['zip_files'] = count($zip_files);

        $storage_dir = $this->get_archive_storage_dir();
        $storage_stat = @stat($storage_dir);
        $is_cli = 'cli' === PHP_SAPI;
        $deadline = microtime(true) + 2;
        foreach ($zip_files as $file) {
            if (!$is_cli && microtime(true) >= $deadline) {
                $this->ftp_import_status['issues'][] = __('Weitere ZIP-Dateien werden beim nächsten Seitenaufruf geprüft.', 'feuer-einsatzberichte');
                break;
            }
            $source_path = trailingslashit($incoming_dir) . $file;
            $source_stat = @stat($source_path);
            $size = $source_stat['size'] ?? false;
            if (false === $size || $size < 1) {
                $this->ftp_import_status['issues'][] = sprintf(__('Die Datei %s ist leer oder kann nicht gelesen werden.', 'feuer-einsatzberichte'), $file);

                continue;
            }

            if ($size > self::MAX_ARCHIVE_FTP_BYTES) {
                $this->ftp_import_status['issues'][] = sprintf(
                    __('Die Datei %1$s überschreitet das FTP-Limit von %2$s.', 'feuer-einsatzberichte'),
                    $file,
                    size_format(self::MAX_ARCHIVE_FTP_BYTES)
                );

                continue;
            }

            $manifest = $this->read_manifest_from_zip($source_path, true);
            if (is_wp_error($manifest)) {
                $this->ftp_import_status['issues'][] = sprintf('%1$s: %2$s', $file, $manifest->get_error_message());

                continue;
            }

            $destination = trailingslashit($storage_dir) . wp_unique_filename($storage_dir, sanitize_file_name($file));
            clearstatcache(true, $source_path);
            $current_stat = @stat($source_path);
            if (!$current_stat || $source_stat['size'] !== $current_stat['size'] || $source_stat['mtime'] !== $current_stat['mtime']) {
                $this->ftp_import_status['issues'][] = sprintf(__('Die Datei %s wird noch übertragen. Laden Sie die Seite nach dem FTP-Upload erneut.', 'feuer-einsatzberichte'), $file);
                continue;
            }
            $same_device = $storage_stat && $source_stat['dev'] === $storage_stat['dev'];
            if (!$same_device || !@rename($source_path, $destination)) {
                if (!$is_cli) {
                    $this->ftp_import_status['issues'][] = sprintf(__('Die Datei %s konnte nicht direkt verschoben werden. Prüfen Sie die Archivpfade oder übernehmen Sie sie mit wp feu-einsatz archive list.', 'feuer-einsatzberichte'), $file);
                    continue;
                }
                if (!@copy($source_path, $destination) || (int) @filesize($destination) !== $size) {
                    @unlink($destination);
                    $this->ftp_import_status['issues'][] = sprintf(__('Die Datei %s konnte nicht in den internen Archivspeicher übernommen werden. Bitte Schreibrechte prüfen.', 'feuer-einsatzberichte'), $file);

                    continue;
                }
                if (!@unlink($source_path)) {
                    @unlink($destination);
                    $this->ftp_import_status['issues'][] = sprintf(__('Die Datei %s konnte nach dem Kopieren nicht aus dem FTP-Ordner entfernt werden. Bitte Schreibrechte prüfen.', 'feuer-einsatzberichte'), $file);

                    continue;
                }
            }

            $registered = $this->register_uploaded_archive($destination, 'ftp', $manifest);
            if (is_wp_error($registered)) {
                if (!file_exists($source_path) && ($same_device ? @rename($destination, $source_path) : ($is_cli && @copy($destination, $source_path)))) {
                    if (file_exists($destination) && (int) @filesize($source_path) === $size) {
                        @unlink($destination);
                    }
                }
                $this->ftp_import_status['issues'][] = sprintf('%1$s: %2$s', $file, $registered->get_error_message());

                continue;
            }

            $this->ftp_import_status['imported'][] = sanitize_file_name($file);
        }

    }

    /**
     * Permanently removes every managed archive file, including orphaned files.
     * Database records are removed separately by FEU_Einsatz_Database.
     */
    public function purge_all_archive_files(): int {
        $deleted_files = 0;
        $directories = [$this->get_archive_storage_dir()];
        $upload_data = $this->get_upload_data();

        if (empty($upload_data['error']) && !empty($upload_data['basedir'])) {
            $directories[] = trailingslashit($upload_data['basedir']) . 'feuer-einsatzberichte-archives';
        }

        foreach (array_unique($directories) as $directory) {
            if (!is_dir($directory)) {
                continue;
            }

            $items = scandir($directory);
            if (!is_array($items)) {
                continue;
            }

            foreach ($items as $item) {
                if ('.' === $item || '..' === $item) {
                    continue;
                }

                $path = trailingslashit($directory) . $item;
                $deleted_files += $this->count_directory_files($path);
                $this->delete_directory_recursive($path);
            }
        }

        $this->ensure_private_directory($this->get_archive_storage_dir());
        return $deleted_files;
    }

    private function get_archive_path($archive) {
        $filename = sanitize_file_name(wp_basename((string) $archive->filename));

        if ('' === $filename) {
            $filename = 'invalid-archive.zip';
        }

        $archive_path = trailingslashit($this->get_archive_storage_dir()) . $filename;

        if (!file_exists($archive_path)) {
            $upload_data = $this->get_upload_data();
            $legacy_path = trailingslashit($upload_data['basedir']) . 'feuer-einsatzberichte-archives/' . $filename;

            if (file_exists($legacy_path) && is_readable($legacy_path)) {
                wp_mkdir_p(dirname($archive_path));

                if (@rename($legacy_path, $archive_path) || @copy($legacy_path, $archive_path)) {
                    if (file_exists($legacy_path) && file_exists($archive_path)) {
                        wp_delete_file($legacy_path);
                    }
                }
            }
        }

        return $archive_path;
    }

    private function restore_options($manifest) {
        foreach ($this->archive_records($manifest, 'options') as $option_name => $value) {
            if (!$this->is_plugin_option_name($option_name) || ('restore' !== $this->archive_mode() && !$this->is_portable_archive_option($option_name))) {
                continue;
            }

            update_option($option_name, $this->replace_archive_site_urls($value, $manifest));
        }

        if ('restore' !== $this->archive_mode()) {
            return;
        }
        foreach ($this->archive_records($manifest, 'transients') as $option_name => $value) {
            if (!$this->is_plugin_transient_name($option_name)) {
                continue;
            }

            update_option($option_name, $value, false);
        }
    }

    private function restore_upload_directories($extract_dir, $manifest) {
        $upload_source = trailingslashit($extract_dir) . 'uploads';

        if (!file_exists($upload_source)) {
            return;
        }

        $upload_data = $this->get_upload_data();
        $allowed_files = [];

        foreach ($this->archive_records($manifest, 'attachments') as $attachment_data) {
            $attachment_files = [];

            if (!empty($attachment_data['attached_file'])) {
                $attachment_files[] = $attachment_data['attached_file'];
            }

            if (!empty($attachment_data['files']) && is_array($attachment_data['files'])) {
                $attachment_files = array_merge($attachment_files, $attachment_data['files']);
            }

            foreach ($attachment_files as $relative_file) {
                $relative_file = $this->normalize_upload_relative_path($relative_file);

                if (!$this->is_allowed_attachment_restore_file($relative_file)) {
                    continue;
                }

                $allowed_files[$relative_file] = true;
            }
        }

        foreach (array_keys($allowed_files) as $relative_file) {
            $source_file = trailingslashit($upload_source) . $relative_file;
            $destination_relative = $this->archive_media_relative_path($relative_file);
            $destination_file = trailingslashit($upload_data['basedir']) . $destination_relative;

            if (!file_exists($source_file)) {
                continue;
            }

            if (!wp_get_image_mime($source_file)) {
                throw new RuntimeException(sprintf(__('Die Upload-Datei %s ist kein gültiges Bild.', 'feuer-einsatzberichte'), $relative_file));
            }

            if (!wp_mkdir_p(dirname($destination_file)) || !@copy($source_file, $destination_file)) {
                throw new RuntimeException(sprintf(__('Die Upload-Datei %s konnte nicht wiederhergestellt werden.', 'feuer-einsatzberichte'), $relative_file));
            }
            $this->archive_media_paths[$relative_file] = $destination_relative;
        }
    }

    /** Resolve parent IDs from the archive before comparing or inserting terms. */
    private function restore_term_tree(array $records, $taxonomy, array $legacy_map = []) {
        $children = [];
        $seen = [];
        foreach ($records as $record) {
            $id = absint($record['term_id'] ?? 0);
            if (!$id || isset($seen[$id]) || empty($record['slug'])) {
                throw new RuntimeException(__('Das Archiv enthält einen ungültigen oder doppelten Kategorie-Eintrag.', 'feuer-einsatzberichte'));
            }
            $seen[$id] = true;
            $children[absint($record['parent'] ?? 0)][] = $record;
        }

        $pending = $children[0] ?? [];
        $map = [];
        for ($index = 0; $index < count($pending); $index++) {
            $record = $pending[$index];
            $id = (int) $record['term_id'];
            $parent = $map[absint($record['parent'] ?? 0)] ?? 0;
            $legacy_id = $legacy_map[absint($record['legacy_category_id'] ?? 0)] ?? 0;
            $map[$id] = $this->restore_term($record, $taxonomy, $parent, $legacy_id);
            foreach ($children[$id] ?? [] as $child) {
                $pending[] = $child;
            }
        }

        if (count($map) !== count($records)) {
            throw new RuntimeException(__('Die Kategorien im Archiv enthalten einen fehlenden übergeordneten Eintrag oder einen Zyklus.', 'feuer-einsatzberichte'));
        }

        return $map;
    }

    private function restore_term(array $record, $taxonomy, $parent, $legacy_id) {
        $slug = sanitize_title((string) $record['slug']);
        $name = sanitize_text_field((string) ($record['name'] ?? $slug));
        $description = wp_kses_post((string) ($record['description'] ?? ''));
        if ('' === $slug || '' === $name) {
            throw new RuntimeException(__('Eine Kategorie im Archiv hat keinen gültigen Namen oder Slug.', 'feuer-einsatzberichte'));
        }
        $keyword = FEU_Einsatz_Report_Taxonomy::TAXONOMY === $taxonomy;
        $matches = static function ($term) use ($name, $parent, $keyword, $legacy_id) {
            return $term instanceof WP_Term && (string) $term->name === $name && (int) $term->parent === $parent
                && (!$keyword || absint(get_term_meta($term->term_id, FEU_Einsatz_Report_Taxonomy::LEGACY_TERM_META, true)) === $legacy_id);
        };

        // Reuse a matching term as-is. A conflicting term belongs to the existing site.
        for ($attempt = 0; ; $attempt++) {
            $suffix = $attempt ? '-restore-' . absint($record['term_id']) . ($attempt > 1 ? '-' . $attempt : '') : '';
            $candidate = _truncate_post_slug($slug, 200 - strlen($suffix)) . $suffix;
            $existing = get_term_by('slug', $candidate, $taxonomy);
            if ($existing instanceof WP_Term) {
                if ($matches($existing)) {
                    return (int) $existing->term_id;
                }
                continue;
            }

            $inserted = wp_insert_term($name, $taxonomy, [
                'slug' => $candidate,
                'description' => $description,
                'parent' => $parent,
            ]);
            if (is_wp_error($inserted)) {
                if ('term_exists' === $inserted->get_error_code()) {
                    $existing = get_term((int) $inserted->get_error_data(), $taxonomy);
                    if ($existing instanceof WP_Term && $candidate === $existing->slug && $matches($existing)) {
                        return (int) $existing->term_id;
                    }
                    continue;
                }
                throw new RuntimeException($inserted->get_error_message());
            }

            $term_id = (int) $inserted['term_id'];
            if ($keyword && $legacy_id) {
                $added = add_term_meta($term_id, FEU_Einsatz_Report_Taxonomy::LEGACY_TERM_META, $legacy_id, true);
                if (!$added || is_wp_error($added)) {
                    throw new RuntimeException(__('Die Zuordnung zur bisherigen Kategorie konnte nicht gespeichert werden.', 'feuer-einsatzberichte'));
                }
            }
            return $term_id;
        }
    }

    private function map_user_by_login($user_login) {
        $user_login = trim((string) $user_login);

        if ('' === $user_login) {
            return 0;
        }

        $user = get_user_by('login', $user_login);

        return $user instanceof WP_User ? (int) $user->ID : 0;
    }

    private function restore_attachments($manifest) {
        require_once ABSPATH . 'wp-admin/includes/image.php';

        $attachment_map = [];
        $upload_data = $this->get_upload_data();

        foreach ($this->archive_records($manifest, 'attachments') as $attachment_data) {
            $relative_file = isset($attachment_data['attached_file'])
                ? $this->normalize_upload_relative_path($attachment_data['attached_file'])
                : '';
            $mime_type = isset($attachment_data['post_mime_type']) ? (string) $attachment_data['post_mime_type'] : '';

            if ('' === $relative_file || !$this->is_allowed_attachment_restore_file($relative_file, $mime_type)) {
                continue;
            }

            $relative_file = $this->archive_media_paths[$relative_file] ?? '';
            $absolute_file = trailingslashit($upload_data['basedir']) . $relative_file;

            if ('' === $relative_file || !is_file($absolute_file)) {
                continue;
            }

            $attachment_id = wp_insert_attachment(
                [
                    'post_mime_type' => $mime_type,
                    'post_title' => isset($attachment_data['post_title']) ? sanitize_text_field($attachment_data['post_title']) : basename($relative_file),
                    'post_excerpt' => isset($attachment_data['post_excerpt']) ? wp_kses_post($attachment_data['post_excerpt']) : '',
                    'post_content' => isset($attachment_data['post_content']) ? wp_kses_post($attachment_data['post_content']) : '',
                    'post_status' => 'inherit',
                    'post_date' => isset($attachment_data['post_date']) ? $attachment_data['post_date'] : current_time('mysql'),
                    'guid' => trailingslashit($upload_data['baseurl']) . str_replace('\\', '/', $relative_file),
                ],
                $absolute_file,
                0,
                true
            );

            if (is_wp_error($attachment_id) || !$attachment_id) {
                throw new RuntimeException(__('Ein vorhandener Anhang konnte nicht wiederhergestellt werden.', 'feuer-einsatzberichte'));
            }

            $metadata = wp_generate_attachment_metadata($attachment_id, $absolute_file);

            if (is_array($metadata)) {
                wp_update_attachment_metadata($attachment_id, $metadata);
            }

            if (!empty($attachment_data['alt'])) {
                update_post_meta($attachment_id, '_wp_attachment_image_alt', sanitize_text_field($attachment_data['alt']));
            }

            $attachment_map[(int) $attachment_data['id']] = (int) $attachment_id;
        }

        return $attachment_map;
    }

    private function remap_attachment_references($key, $value, $attachment_map) {
        if (in_array($key, ['_thumbnail_id', '_feu_einsatz_generated_map_thumbnail_id'], true)) {
            return isset($attachment_map[(int) $value]) ? (int) $attachment_map[(int) $value] : 0;
        }

        if ('_feu_einsatz_gallery' === $key && is_array($value)) {
            return array_values(array_filter(array_map(static function($attachment_id) use ($attachment_map) {
                $attachment_id = absint($attachment_id);

                return isset($attachment_map[$attachment_id]) ? (int) $attachment_map[$attachment_id] : 0;
            }, $value)));
        }

        return $value;
    }

    private function truncate_table($table_name) {
        global $wpdb;

        if (false === $wpdb->query("DELETE FROM {$table_name}")) {
            throw new RuntimeException(sprintf(__('Die Tabelle %s konnte nicht für die Wiederherstellung vorbereitet werden.', 'feuer-einsatzberichte'), $table_name));
        }
    }

    private function insert_restore_row($table_name, array $row, array $formats) {
        global $wpdb;

        if (false === $wpdb->insert($table_name, $row, $formats)) {
            throw new RuntimeException(sprintf(__('Ein Datensatz konnte nicht in %s wiederhergestellt werden.', 'feuer-einsatzberichte'), $table_name));
        }
    }

    private function restore_reports($manifest, $term_map, $attachment_map, $keyword_map = []) {
        $post_map = [];
        $allowed_statuses = ['draft', 'pending', 'private', 'publish', 'future', 'trash'];

        foreach ($this->archive_records($manifest, 'reports') as $report_data) {
            $post_data = isset($report_data['post']) && is_array($report_data['post']) ? $report_data['post'] : [];
            $post_status = isset($post_data['post_status']) ? sanitize_key($post_data['post_status']) : 'draft';

            if (!in_array($post_status, $allowed_statuses, true)) {
                $post_status = 'draft';
            }

            $post_id = wp_insert_post(wp_slash([
                'post_type' => FEU_Einsatz_Report_Post_Type::POST_TYPE,
                'post_title' => isset($post_data['post_title']) ? sanitize_text_field($post_data['post_title']) : '',
                'post_content' => isset($post_data['post_content']) ? wp_kses_post($this->replace_archive_site_urls($post_data['post_content'], $manifest)) : '',
                'post_excerpt' => isset($post_data['post_excerpt']) ? wp_kses_post($this->replace_archive_site_urls($post_data['post_excerpt'], $manifest)) : '',
                'post_status' => $post_status,
                'post_date' => isset($post_data['post_date']) ? $post_data['post_date'] : current_time('mysql'),
                'post_date_gmt' => $post_data['post_date_gmt'] ?? '',
                'post_password' => $post_data['post_password'] ?? '',
                'post_name' => isset($post_data['post_name']) ? sanitize_title($post_data['post_name']) : '',
                'comment_status' => !empty($post_data['comment_status']) && 'open' === $post_data['comment_status'] ? 'open' : 'closed',
                'ping_status' => 'closed',
                'menu_order' => isset($post_data['menu_order']) ? (int) $post_data['menu_order'] : 0,
                'post_author' => $this->map_user_by_login(isset($post_data['author_login']) ? $post_data['author_login'] : '') ?: get_current_user_id(),
            ]), true);

            if (is_wp_error($post_id) || !$post_id) {
                throw new RuntimeException(__('Einsatzbericht konnte nicht wiederhergestellt werden.', 'feuer-einsatzberichte'));
            }

            $expected_slug = isset($post_data['post_name']) ? sanitize_title((string) $post_data['post_name']) : '';
            if ('' !== $expected_slug && $expected_slug !== (string) get_post_field('post_name', $post_id)) {
                throw new RuntimeException(__('URL-Konflikt beim Wiederherstellen eines Einsatzberichts.', 'feuer-einsatzberichte'));
            }

            $post_map[(int) $report_data['id']] = (int) $post_id;

            $categories = array_values(array_filter(array_map(static function($term_id) use ($term_map) {
                $term_id = absint($term_id);

                return isset($term_map[$term_id]) ? (int) $term_map[$term_id] : 0;
            }, (array) $report_data['categories'])));

            // A current keyword cutover keeps category terms for historical URL
            // metadata, but reports must not regain standard blog-category links.
            if (!empty($categories) && !FEU_Einsatz_Report_Taxonomy::enabled()) {
                $assigned = wp_set_post_categories($post_id, $categories, false);
                if (is_wp_error($assigned) || false === $assigned) {
                    throw new RuntimeException(__('Die Kategorien konnten dem Einsatzbericht nicht zugeordnet werden.', 'feuer-einsatzberichte'));
                }
            }

            $keywords = array_values(array_filter(array_map(static function ($term_id) use ($keyword_map) {
                return (int) ($keyword_map[absint($term_id)] ?? 0);
            }, (array) ($report_data['stichworte'] ?? []))));
            if ($keywords) {
                $assigned = wp_set_object_terms($post_id, $keywords, FEU_Einsatz_Report_Taxonomy::TAXONOMY, false);
                if (is_wp_error($assigned)) {
                    throw new RuntimeException($assigned->get_error_message());
                }
            }

            foreach ((array) $report_data['meta'] as $meta_row) {
                $key = isset($meta_row['key']) ? (string) $meta_row['key'] : '';
                $value = isset($meta_row['value']) ? $meta_row['value'] : null;

                if ('' === $key || !$this->is_allowed_report_meta_key($key)) {
                    continue;
                }

                $value = $this->remap_attachment_references($key, $value, $attachment_map);
                $value = $this->replace_archive_site_urls($value, $manifest);
                if (FEU_Einsatz_Report_Taxonomy::PRIMARY_META === $key) {
                    $value = (int) ($keyword_map[absint($value)] ?? 0);
                } elseif (FEU_Einsatz_Report_Post_Type::PRIMARY_CATEGORY_META === $key) {
                    $value = (int) ($term_map[absint($value)] ?? 0);
                }
                update_post_meta($post_id, $key, wp_slash($value));
            }

            update_post_meta($post_id, FEU_Einsatz_Report_Post_Type::MARKER_META, '1');
            $scheme = (string) get_post_meta($post_id, FEU_Einsatz_Report_Post_Type::URL_SCHEME_META, true);
            if ('category' === $scheme) {
                $category_slug = sanitize_title((string) get_post_meta($post_id, FEU_Einsatz_Report_Post_Type::CATEGORY_SLUG_META, true));
                if ('' === $category_slug || (!$categories && !$keywords)) {
                    throw new RuntimeException(__('Die URL-Kategorie eines Einsatzberichts fehlt im Archiv.', 'feuer-einsatzberichte'));
                }
                // Published URL segments are independent of term slugs changed during import.
                update_post_meta($post_id, FEU_Einsatz_Report_Post_Type::CATEGORY_SLUG_META, $category_slug);
            } else {
                update_post_meta($post_id, FEU_Einsatz_Report_Post_Type::URL_SCHEME_META, 'legacy');
                update_post_meta($post_id, FEU_Einsatz_Report_Post_Type::LEGACY_PATH_META, 'einsaetze/' . get_post_field('post_name', $post_id) . '/');
            }
        }

        return $post_map;
    }

    private function restore_comments($manifest, $post_map) {
        $comment_map = [];
        $staging = 'staging' === $this->archive_mode();

        foreach ($this->archive_records($manifest, 'comments') as $comment_data) {
            $old_post_id = isset($comment_data['post_id']) ? absint($comment_data['post_id']) : 0;

            if (!$old_post_id || !isset($post_map[$old_post_id])) {
                continue;
            }

            $comment_id = wp_insert_comment([
                'comment_post_ID' => (int) $post_map[$old_post_id],
                'comment_author' => $staging ? __('Testkommentar', 'feuer-einsatzberichte') : sanitize_text_field($comment_data['author'] ?? ''),
                'comment_author_email' => $staging ? '' : sanitize_email($comment_data['author_email'] ?? ''),
                'comment_author_url' => $staging ? '' : esc_url_raw($this->replace_archive_site_urls($comment_data['author_url'] ?? '', $manifest)),
                'comment_content' => isset($comment_data['content']) ? wp_kses_post($this->replace_archive_site_urls($comment_data['content'], $manifest)) : '',
                'comment_date' => isset($comment_data['date']) ? $comment_data['date'] : current_time('mysql'),
                'comment_approved' => isset($comment_data['approved']) ? $comment_data['approved'] : 1,
                'comment_type' => isset($comment_data['type']) ? $comment_data['type'] : 'comment',
                'user_id' => $staging ? 0 : $this->map_user_by_login($comment_data['user_login'] ?? ''),
                'comment_parent' => 0,
            ]);

            if (!$comment_id) {
                throw new RuntimeException(__('Ein Kommentar konnte nicht wiederhergestellt werden.', 'feuer-einsatzberichte'));
            }
            $comment_map[(int) $comment_data['comment_id']] = (int) $comment_id;
        }

        foreach ($this->archive_records($manifest, 'comments') as $comment_data) {
            $old_comment_id = isset($comment_data['comment_id']) ? absint($comment_data['comment_id']) : 0;
            $old_parent_id = isset($comment_data['parent_id']) ? absint($comment_data['parent_id']) : 0;

            if (!$old_comment_id || !$old_parent_id || !isset($comment_map[$old_comment_id], $comment_map[$old_parent_id])) {
                continue;
            }

            wp_update_comment([
                'comment_ID' => $comment_map[$old_comment_id],
                'comment_parent' => $comment_map[$old_parent_id],
            ]);
        }
    }

    private function restore_organizations($manifest) {
        $table_name = $this->db->get_organization_table_name();
        $this->truncate_table($table_name);

        foreach ($this->archive_records($manifest, 'organizations') as $row) {
            $this->insert_restore_row($table_name, [
                'id' => isset($row['id']) ? (int) $row['id'] : 0,
                'name' => isset($row['name']) ? $row['name'] : '',
                'color' => sanitize_hex_color(isset($row['color']) ? $row['color'] : '#0a4b78') ?: '#0a4b78',
                'post_link' => esc_url_raw($this->replace_archive_site_urls($row['post_link'] ?? '', $manifest)),
                'is_archived' => !empty($row['is_archived']) ? 1 : 0,
                'sort_order' => isset($row['sort_order']) ? (int) $row['sort_order'] : 0,
                'created_at' => isset($row['created_at']) ? $row['created_at'] : current_time('mysql'),
            ], ['%d', '%s', '%s', '%s', '%d', '%d', '%s']);
        }
    }

    private function restore_participants($manifest, $attachment_map, $term_map) {
        $table_name = $this->db->get_participant_table_name();
        $this->truncate_table($table_name);

        foreach ($this->archive_records($manifest, 'participants') as $row) {
            $category_ids = !empty($row['category_ids']) ? json_decode((string) $row['category_ids'], true) : [];
            $category_ids = array_values(array_filter(array_map(static function($term_id) use ($term_map) {
                $term_id = absint($term_id);

                return isset($term_map[$term_id]) ? (int) $term_map[$term_id] : 0;
            }, (array) $category_ids)));
            $gallery_ids = !empty($row['gallery_ids']) ? json_decode((string) $row['gallery_ids'], true) : [];
            $gallery_ids = array_values(array_filter(array_map(static function($attachment_id) use ($attachment_map) {
                $attachment_id = absint($attachment_id);

                return isset($attachment_map[$attachment_id]) ? (int) $attachment_map[$attachment_id] : 0;
            }, (array) $gallery_ids)));

            $primary_image_id = isset($row['primary_image_id']) ? absint($row['primary_image_id']) : 0;
            $primary_image_id = isset($attachment_map[$primary_image_id]) ? (int) $attachment_map[$primary_image_id] : 0;

            $this->insert_restore_row($table_name, [
                'id' => isset($row['id']) ? (int) $row['id'] : 0,
                'vorname' => isset($row['vorname']) ? $row['vorname'] : '',
                'nachname' => isset($row['nachname']) ? $row['nachname'] : '',
                'job_title' => isset($row['job_title']) ? $row['job_title'] : '',
                'entry_date' => isset($row['entry_date']) ? $row['entry_date'] : '',
                'rank_title' => isset($row['rank_title']) ? $row['rank_title'] : '',
                'member_function' => isset($row['member_function']) ? $row['member_function'] : '',
                'education' => isset($row['education']) ? $row['education'] : '',
                'description' => isset($row['description']) ? $row['description'] : '',
                'sort_order' => isset($row['sort_order']) ? (int) $row['sort_order'] : 0,
                'category_ids' => wp_json_encode($category_ids),
                'gallery_ids' => wp_json_encode($gallery_ids),
                'primary_image_id' => $primary_image_id,
                'default_functions' => isset($row['default_functions']) ? $row['default_functions'] : '',
                'external_provider' => isset($row['external_provider']) ? sanitize_key($row['external_provider']) : '',
                'external_id' => isset($row['external_id']) ? absint($row['external_id']) : 0,
                'external_name_locked' => !empty($row['external_name_locked']) ? 1 : 0,
                'is_archived' => !empty($row['is_archived']) ? 1 : 0,
                'is_deleted' => !empty($row['is_deleted']) ? 1 : 0,
                'created_at' => isset($row['created_at']) ? $row['created_at'] : current_time('mysql'),
            ], ['%d', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%s', '%d', '%s', '%s', '%d', '%s', '%s', '%d', '%d', '%d', '%d', '%s']);
        }
    }

    private function restore_statistics_cache($manifest) {
        $table_name = $this->db->get_statistics_cache_table_name();
        $this->truncate_table($table_name);

        foreach ($this->archive_records($manifest, 'statistics_cache') as $row) {
            $this->insert_restore_row($table_name, [
                'id' => isset($row['id']) ? (int) $row['id'] : 0,
                'teilnehmer_id' => isset($row['teilnehmer_id']) ? (int) $row['teilnehmer_id'] : 0,
                'jahr' => isset($row['jahr']) ? (int) $row['jahr'] : 0,
                'maschinist' => isset($row['maschinist']) ? (int) $row['maschinist'] : 0,
                'gruppenfuhrer' => isset($row['gruppenfuhrer']) ? (int) $row['gruppenfuhrer'] : 0,
                'pa_tf_traeger1' => isset($row['pa_tf_traeger1']) ? (int) $row['pa_tf_traeger1'] : 0,
                'pa_traeger2' => isset($row['pa_traeger2']) ? (int) $row['pa_traeger2'] : 0,
                'melder' => isset($row['melder']) ? (int) $row['melder'] : 0,
                'wasser1' => isset($row['wasser1']) ? (int) $row['wasser1'] : 0,
                'wasser2' => isset($row['wasser2']) ? (int) $row['wasser2'] : 0,
                'schlauch1' => isset($row['schlauch1']) ? (int) $row['schlauch1'] : 0,
                'schlauch2' => isset($row['schlauch2']) ? (int) $row['schlauch2'] : 0,
                'keine_funktion' => isset($row['keine_funktion']) ? (int) $row['keine_funktion'] : 0,
                'gesamt_einsaetze' => isset($row['gesamt_einsaetze']) ? (int) $row['gesamt_einsaetze'] : 0,
                'letztes_update' => isset($row['letztes_update']) ? $row['letztes_update'] : current_time('mysql'),
            ], ['%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%d', '%s']);
        }
    }

    private function restore_stats($manifest, $post_map) {
        $table_name = $this->db->get_stats_table_name();
        $this->truncate_table($table_name);

        foreach ($this->archive_records($manifest, 'stats') as $row) {
            $old_post_id = isset($row['post_id']) ? absint($row['post_id']) : 0;

            if (!$old_post_id || !isset($post_map[$old_post_id])) {
                continue;
            }

            $this->insert_restore_row($table_name, [
                'id' => isset($row['id']) ? (int) $row['id'] : 0,
                'post_id' => (int) $post_map[$old_post_id],
                'teilnehmer_id' => isset($row['teilnehmer_id']) ? (int) $row['teilnehmer_id'] : 0,
                'funktion' => isset($row['funktion']) ? $row['funktion'] : '',
                'created_at' => isset($row['created_at']) ? $row['created_at'] : current_time('mysql'),
            ], ['%d', '%d', '%d', '%s', '%s']);
        }
    }

    private function restore_logs($manifest) {
        $table_name = $this->db->get_log_table_name();
        $this->truncate_table($table_name);

        foreach ($this->archive_records($manifest, 'logs') as $row) {
            $this->insert_restore_row($table_name, [
                'id' => isset($row['id']) ? (int) $row['id'] : 0,
                'user_id' => isset($row['user_id']) ? (int) $row['user_id'] : 0,
                'user_name' => isset($row['user_name']) ? $row['user_name'] : '',
                'action_type' => isset($row['action_type']) ? $row['action_type'] : '',
                'entity_type' => isset($row['entity_type']) ? $row['entity_type'] : '',
                'entity_id' => isset($row['entity_id']) ? (int) $row['entity_id'] : 0,
                'message' => isset($row['message']) ? $row['message'] : '',
                'details' => isset($row['details']) ? $row['details'] : '',
                'page_slug' => isset($row['page_slug']) ? $row['page_slug'] : '',
                'page_url' => isset($row['page_url']) ? $row['page_url'] : '',
                'ip_address' => isset($row['ip_address']) ? $row['ip_address'] : '',
                'created_at' => isset($row['created_at']) ? $row['created_at'] : current_time('mysql'),
            ], ['%d', '%d', '%s', '%s', '%s', '%d', '%s', '%s', '%s', '%s', '%s', '%s']);
        }
    }

    private function remap_restored_options($term_map, $attachment_map, $keyword_map = []) {
        $mapped_categories = array_values(array_filter(array_map(static function($term_id) use ($term_map) {
            $term_id = absint($term_id);

            return isset($term_map[$term_id]) ? (int) $term_map[$term_id] : 0;
        }, (array) get_option('feu_einsatz_categories', []))));

        update_option('feu_einsatz_categories', $mapped_categories);

        $archived_keyword_ids = (array) get_option(FEU_Einsatz_Report_Taxonomy::SELECTED_OPTION, []);
        $mapped_keywords = array_values(array_filter(array_map(static function ($term_id) use ($keyword_map) {
            return (int) ($keyword_map[absint($term_id)] ?? 0);
        }, $archived_keyword_ids)));
        update_option(FEU_Einsatz_Report_Taxonomy::SELECTED_OPTION, $mapped_keywords);
        if (FEU_Einsatz_Report_Taxonomy::enabled() && $archived_keyword_ids && !$mapped_keywords) {
            throw new RuntimeException(__('Aktive Einsatzstichworte fehlen im Archiv.', 'feuer-einsatzberichte'));
        }
        // A restored archive has new post IDs; the old cutover rollback snapshot is unsafe.
        delete_option('feu_einsatz_keyword_migration_run');
        delete_option('feu_einsatz_keyword_migration_lock');

        foreach (['feu_einsatz_photo_watermark_image_id', 'feu_einsatz_area_station_logo_id'] as $image_option) {
            $old_id = absint(get_option($image_option, 0));
            update_option($image_option, (int) ($attachment_map[$old_id] ?? 0));
        }
    }

    private function delete_plugin_options_and_transients() {
        global $wpdb;

        foreach ((array) $this->get_plugin_option_names() as $option_name) {
            if ('restore' === $this->archive_mode() || $this->is_portable_archive_option($option_name)) {
                delete_option($option_name);
            }
        }

        foreach (array_keys($this->collect_plugin_transients()) as $option_name) {
            delete_option($option_name);
        }
    }

    private function collect_current_plugin_attachment_ids() {
        $report_records = $this->collect_report_records();

        return array_values(array_filter(
            $this->collect_plugin_attachment_ids($report_records),
            [$this, 'is_plugin_owned_attachment']
        ));
    }

    private function purge_current_plugin_data() {
        $report_post_ids = $this->get_report_post_ids();
        $attachment_ids = $this->collect_current_plugin_attachment_ids();

        foreach ($report_post_ids as $post_id) {
            if (!wp_delete_post($post_id, true)) {
                throw new RuntimeException(sprintf(__('Der vorhandene Einsatzbericht %d konnte nicht ersetzt werden.', 'feuer-einsatzberichte'), $post_id));
            }
        }

        foreach ($attachment_ids as $attachment_id) {
            if ($this->is_plugin_owned_attachment($attachment_id)) {
                $preserve_file = '__return_empty_string';
                add_filter('wp_delete_file', $preserve_file, PHP_INT_MAX);
                try {
                    if (!wp_delete_attachment($attachment_id, true)) {
                        throw new RuntimeException(sprintf(__('Der vorhandene Anhang %d konnte nicht ersetzt werden.', 'feuer-einsatzberichte'), $attachment_id));
                    }
                } finally {
                    remove_filter('wp_delete_file', $preserve_file, PHP_INT_MAX);
                }
            }
        }

        $this->truncate_table($this->db->get_participant_table_name());
        $this->truncate_table($this->db->get_stats_table_name());
        $this->truncate_table($this->db->get_statistics_cache_table_name());
        $this->truncate_table($this->db->get_organization_table_name());

        $this->delete_plugin_options_and_transients();
        wp_cache_flush();
    }

    public function restore_archive_file($archive_path, $archive_record = null) {
        if ('cli' !== PHP_SAPI) {
            return new WP_Error('restore_requires_cli', __('Archivwiederherstellungen werden über den WP-CLI-Worker ausgeführt.', 'feuer-einsatzberichte'));
        }

        return $this->run_archive_restore($archive_record ? (int) $archive_record->id : null, (string) $archive_path, $archive_record);
    }

    private function perform_archive_restore($archive_path, $archive_record) {
        $prepared = $this->prepare_archive($archive_path);
        if (is_wp_error($prepared)) {
            return $prepared;
        }
        $extract_dir = $prepared['directory'];
        try {
            // Keep previous media paths usable until and after the database commit.
            $this->archive_media_root = 'feuer-einsatzberichte/restore-' . $this->restore_job['job_id'];
            $this->archive_media_paths = [];
            $this->restore_upload_directories($extract_dir, $prepared['manifest']);
            unset($prepared['manifest']);
            $this->restore_job['mutating'] = true;
            $this->update_restore_progress('safety-backup', __('Berichte sind vorübergehend schreibgeschützt. Die Sicherung für die Rückkehr zum vorherigen Stand wird erstellt …', 'feuer-einsatzberichte'));
            if ('apply' === $this->restore_job['operation']
                && !hash_equals($this->restore_job['review']['target_revision'] ?? '', $this->archive_target_snapshot()['revision'])) {
                return new WP_Error('archive_review_changed', __('Die Berichte am Ziel wurden seit der Vorschau geändert. Prüfen Sie das Archiv erneut.', 'feuer-einsatzberichte'));
            }
            $safety_archive = $this->build_archive(
                sprintf(__('Automatische Sicherung vor Wiederherstellung %s', 'feuer-einsatzberichte'), current_time('d.m.Y H:i')),
                false,
                'safety'
            );

            if (is_wp_error($safety_archive)) {
                return new WP_Error('restore_safety_archive_failed', sprintf(
                    __('Wiederherstellung abgebrochen: Die automatische Sicherung konnte nicht erstellt werden. %s', 'feuer-einsatzberichte'),
                    $safety_archive->get_error_message()
                ));
            }

            $manifest = $this->read_staged_manifest($extract_dir);
            if (is_wp_error($manifest)) {
                return $manifest;
            }
            $committed = false;

            $database = new FEU_Einsatz_Database();
            $database->create_tables();
            $this->verify_archive_transaction_tables();
            global $wpdb;
            $wpdb->last_error = '';
            if (false === $wpdb->query('START TRANSACTION')) {
                return new WP_Error('restore_transaction_failed', __('Die Datenbanktransaktion konnte nicht gestartet werden.', 'feuer-einsatzberichte'));
            }

            try {
                $this->update_restore_progress('clear', __('Vorhandene Plugin-Daten werden ersetzt …', 'feuer-einsatzberichte'));
                $this->purge_current_plugin_data();
                $this->restore_options($manifest);

                $this->update_restore_progress('terms', __('Kategorien und Einsatzstichwörter werden wiederhergestellt …', 'feuer-einsatzberichte'));
                $term_map = $this->restore_term_tree(iterator_to_array($this->archive_records($manifest, 'terms'), false), 'category');
                $keyword_map = $this->restore_term_tree(iterator_to_array($this->archive_records($manifest, 'keyword_terms'), false), FEU_Einsatz_Report_Taxonomy::TAXONOMY, $term_map);
                $this->update_restore_progress('records', __('Bilder, Mannschaft und Einsatzberichte werden wiederhergestellt …', 'feuer-einsatzberichte'));
                $attachment_map = $this->restore_attachments($manifest);
                $this->restore_organizations($manifest);
                $this->restore_participants($manifest, $attachment_map, $term_map);
                $post_map = $this->restore_reports($manifest, $term_map, $attachment_map, $keyword_map);
                $this->update_restore_progress('statistics', __('Kommentare und Statistiken werden wiederhergestellt …', 'feuer-einsatzberichte'));
                $this->restore_comments($manifest, $post_map);
                $this->restore_stats($manifest, $post_map);
                if (!method_exists($database, 'rebuild_all_statistics') || false === $database->rebuild_all_statistics()) {
                    $this->restore_statistics_cache($manifest);
                }
                if ('restore' === $this->archive_mode()) {
                    $this->restore_logs($manifest);
                }
                $this->remap_restored_options($term_map, $attachment_map, $keyword_map);

                if ('' !== (string) $wpdb->last_error) {
                    throw new RuntimeException((string) $wpdb->last_error);
                }

                $this->update_restore_progress('commit', __('Die wiederhergestellten Daten werden bestätigt …', 'feuer-einsatzberichte'));
                if ($archive_record && false === $this->db->save_archive([
                    'id' => (int) $archive_record->id,
                    'archive_key' => (string) $archive_record->archive_key,
                    'filename' => (string) $archive_record->filename,
                    'label' => (string) $archive_record->label,
                    'file_size' => (int) $archive_record->file_size,
                    'created_by' => (int) $archive_record->created_by,
                    'created_by_name' => (string) $archive_record->created_by_name,
                    'source' => (string) $archive_record->source,
                    'notes' => (string) $archive_record->notes,
                    'manifest' => $this->build_manifest_summary($manifest),
                    'created_at' => (string) $archive_record->created_at,
                    'restored_at' => current_time('mysql'),
                ])) {
                    throw new RuntimeException(__('Der Wiederherstellungszeitpunkt konnte nicht gespeichert werden.', 'feuer-einsatzberichte'));
                }
                $rollback = [
                    'archive_id' => $safety_archive['id'],
                    'job_id' => $this->restore_job['job_id'],
                    'applied_at_gmt' => current_time('mysql', true),
                    'from_reports' => $safety_archive['summary']['reports'],
                    'to_reports' => count($post_map),
                ];
                if (!update_option('feu_archive_rollback', $rollback, false)) {
                    throw new RuntimeException(__('Der Rückkehrpunkt konnte nicht gespeichert werden.', 'feuer-einsatzberichte'));
                }
                if (false === $wpdb->query('COMMIT')) {
                    throw new RuntimeException(__('Die Datenbank konnte die Wiederherstellung nicht bestätigen.', 'feuer-einsatzberichte'));
                }
                $committed = true;
            } catch (Throwable $error) {
                $rolled_back = false !== $wpdb->query('ROLLBACK');
                // WordPress object caches are not transactional. Discard any
                // options, posts and metadata cached while the failed restore
                // was running so the current request cannot expose rolled-back
                // values.
                wp_cache_flush();

                return new WP_Error(
                    'archive_restore_failed',
                    sprintf(
                        __('Wiederherstellung fehlgeschlagen: %1$s. %2$s Die automatische Sicherung bleibt erhalten und enthält auch die Upload-Dateien.', 'feuer-einsatzberichte'),
                        rtrim($error->getMessage(), '.'),
                        $rolled_back ? __('Die Datenbanktransaktion wurde zurückgesetzt.', 'feuer-einsatzberichte') : __('Der Rollback der Datenbank konnte nicht bestätigt werden.', 'feuer-einsatzberichte')
                    )
                );
            }

            try {
                do_action('feu_einsatz_reports_restored', array_values(array_map('absint', $post_map)));
                flush_rewrite_rules(false);
                wp_cache_flush();
                FEU_Einsatz_Logger::log(
                    'archive_restored',
                    'archive',
                    $archive_record ? (int) $archive_record->id : 0,
                    __('Archiv wiederhergestellt', 'feuer-einsatzberichte'),
                    ['filename' => basename($archive_path), 'summary' => $this->build_manifest_summary($manifest)]
                );
            } catch (Throwable $error) {
                $this->restore_job['warning'] = sprintf(__('Die Daten wurden gespeichert. Die Nachbearbeitung meldet einen Fehler: %s', 'feuer-einsatzberichte'), $error->getMessage());
            }

            return true;
        } finally {
            if (!empty($committed)) {
                $this->delete_directory_recursive($extract_dir);
                @unlink($this->restore_job_path('.stage.json'));
            } elseif ('' !== $this->archive_media_root) {
                $this->delete_directory_recursive(trailingslashit($this->get_upload_data()['basedir']) . $this->archive_media_root);
            }
            $this->archive_media_root = '';
            $this->archive_media_paths = [];
        }
    }

    public function handle_create_archive() {
        $this->verify_request('feu_einsatz_create_archive');

        $label = isset($_POST['feu_einsatz_archive_label']) ? sanitize_text_field(wp_unslash($_POST['feu_einsatz_archive_label'])) : '';
        $result = $this->create_archive($label);

        $redirect_url = add_query_arg(
            is_wp_error($result)
                ? ['page' => 'feu-einsatz-archive', 'archive_error' => rawurlencode($result->get_error_message())]
                : ['page' => 'feu-einsatz-archive', 'archive_success' => 1],
            admin_url('admin.php')
        );

        wp_safe_redirect($redirect_url);
        exit;
    }

    public function handle_upload_archive() {
        $this->verify_request('feu_einsatz_upload_archive');

        if (empty($_FILES['feu_einsatz_archive_file']) || !is_array($_FILES['feu_einsatz_archive_file'])) {
            wp_safe_redirect(add_query_arg([
                'page' => 'feu-einsatz-archive',
                'archive_error' => rawurlencode(__('Bitte wählen Sie zuerst eine ZIP-Datei aus.', 'feuer-einsatzberichte')),
            ], admin_url('admin.php')));
            exit;
        }

        $upload = $_FILES['feu_einsatz_archive_file'];
        $upload_error = isset($upload['error']) ? (int) $upload['error'] : UPLOAD_ERR_NO_FILE;

        if (
            UPLOAD_ERR_OK !== $upload_error
            || empty($upload['tmp_name'])
            || !is_uploaded_file($upload['tmp_name'])
        ) {
            wp_safe_redirect(add_query_arg([
                'page' => 'feu-einsatz-archive',
                'archive_error' => rawurlencode(__('Archiv konnte nicht hochgeladen werden.', 'feuer-einsatzberichte')),
            ], admin_url('admin.php')));
            exit;
        }

        $file_size = isset($upload['size']) ? (int) $upload['size'] : 0;

        if ($file_size < 1) {
            wp_safe_redirect(add_query_arg([
                'page' => 'feu-einsatz-archive',
                'archive_error' => rawurlencode(__('Die hochgeladene Datei ist leer.', 'feuer-einsatzberichte')),
            ], admin_url('admin.php')));
            exit;
        }

        if ($file_size > $this->get_max_archive_upload_bytes()) {
            wp_safe_redirect(add_query_arg([
                'page' => 'feu-einsatz-archive',
                'archive_error' => rawurlencode(__('Die ZIP-Datei ist für den sicheren Import zu groß.', 'feuer-einsatzberichte')),
            ], admin_url('admin.php')));
            exit;
        }

        $file_name = sanitize_file_name((string) $upload['name']);

        if ('zip' !== strtolower(pathinfo($file_name, PATHINFO_EXTENSION))) {
            wp_safe_redirect(add_query_arg([
                'page' => 'feu-einsatz-archive',
                'archive_error' => rawurlencode(__('Nur ZIP-Archive sind erlaubt.', 'feuer-einsatzberichte')),
            ], admin_url('admin.php')));
            exit;
        }

        if (!$this->is_valid_uploaded_archive_file((string) $upload['tmp_name'], $file_name)) {
            wp_safe_redirect(add_query_arg([
                'page' => 'feu-einsatz-archive',
                'archive_error' => rawurlencode(__('Die hochgeladene Datei ist kein gueltiges ZIP-Archiv.', 'feuer-einsatzberichte')),
            ], admin_url('admin.php')));
            exit;
        }

        $storage_dir = $this->get_archive_storage_dir();
        $destination = trailingslashit($storage_dir) . wp_unique_filename($storage_dir, $file_name);

        if (!move_uploaded_file($upload['tmp_name'], $destination)) {
            wp_safe_redirect(add_query_arg([
                'page' => 'feu-einsatz-archive',
                'archive_error' => rawurlencode(__('Archiv konnte nicht hochgeladen werden.', 'feuer-einsatzberichte')),
            ], admin_url('admin.php')));
            exit;
        }

        $result = $this->register_uploaded_archive($destination, 'uploaded');

        if (is_wp_error($result)) {
            @unlink($destination);
            wp_safe_redirect(add_query_arg([
                'page' => 'feu-einsatz-archive',
                'archive_error' => rawurlencode($result->get_error_message()),
            ], admin_url('admin.php')));
            exit;
        }

        FEU_Einsatz_Logger::log(
            'archive_uploaded',
            'archive',
            (int) $result->id,
            __('Archiv hochgeladen', 'feuer-einsatzberichte'),
            ['filename' => basename($destination)]
        );

        wp_safe_redirect(add_query_arg([
            'page' => 'feu-einsatz-archive',
            'archive_uploaded' => 1,
        ], admin_url('admin.php')));
        exit;
    }

    public function handle_restore_archive() {
        $this->verify_request('feu_einsatz_restore_archive');

        $archive_id = isset($_POST['archive_id']) ? absint(wp_unslash($_POST['archive_id'])) : 0;
        $operation = sanitize_key(wp_unslash($_POST['operation'] ?? 'prepare'));
        $mode = sanitize_key(wp_unslash($_POST['mode'] ?? 'restore'));
        $review_token = sanitize_text_field(wp_unslash($_POST['review_token'] ?? ''));
        $result = 'apply' === $operation && '1' !== ($_POST['confirm_restore'] ?? '')
            ? new WP_Error('restore_review_required', __('Bestätigen Sie den Austausch anhand der Vorschau.', 'feuer-einsatzberichte'))
            : $this->queue_archive_restore($archive_id, $operation, $mode, $review_token);
        $redirect = ['page' => 'feu-einsatz-archive'];
        if (is_wp_error($result)) {
            $redirect['archive_error'] = rawurlencode($result->get_error_message());
        }

        wp_safe_redirect(add_query_arg($redirect, admin_url('admin.php')));
        exit;
    }

    public function ajax_archive_restore_status() {
        check_ajax_referer('feu_einsatz_archive_restore_status', 'nonce');
        if (!current_user_can('manage_options')) {
            wp_send_json_error(['message' => __('Keine Berechtigung', 'feuer-einsatzberichte')], 403);
        }

        $status = $this->get_restore_status();
        $timestamp = (int) ($status['finished_at'] ?? $status['updated_at'] ?? $status['started_at'] ?? $status['queued_at'] ?? 0);
        if ($timestamp > 0) {
            $status['time_iso'] = wp_date(DATE_ATOM, $timestamp);
            $status['time_display'] = wp_date(get_option('date_format') . ' · ' . get_option('time_format'), $timestamp);
        }
        wp_send_json_success($status);
    }

    public function handle_delete_archive() {
        $this->verify_request('feu_einsatz_delete_archive');

        if ('POST' !== ($_SERVER['REQUEST_METHOD'] ?? '')) {
            wp_die(esc_html__('Das Löschen erfordert eine Bestätigung über das Archivformular.', 'feuer-einsatzberichte'), '', ['response' => 405]);
        }
        $archive_id = isset($_POST['archive_id']) && is_scalar($_POST['archive_id']) ? absint(wp_unslash($_POST['archive_id'])) : 0;
        $lock = $this->acquire_restore_lock();
        $error = is_wp_error($lock) ? $lock : null;
        if (!$error) {
            try {
                $job = $this->reconcile_restore_job();
                if ($archive_id === (int) ($this->get_archive_rollback()['archive_id'] ?? 0)) {
                    $error = new WP_Error('archive_rollback_protected', __('Die aktuelle Sicherung für die Rückkehr zum vorherigen Stand kann nicht gelöscht werden.', 'feuer-einsatzberichte'));
                } elseif ('queued' === $job['status'] && $archive_id === (int) $job['archive_id']) {
                    $error = new WP_Error('restore_queued', __('Dieses Archiv wartet auf Wiederherstellung.', 'feuer-einsatzberichte'));
                } else {
                    $archive = $this->db->get_archive($archive_id);
                    if ($archive) {
                        $archive_path = $this->get_archive_path($archive);
                        if (is_file($archive_path) && !@unlink($archive_path)) {
                            $error = new WP_Error('archive_delete_failed', __('Die Archivdatei konnte nicht gelöscht werden.', 'feuer-einsatzberichte'));
                        } else {
                            $this->db->delete_archive($archive_id);
                            FEU_Einsatz_Logger::log('archive_deleted', 'archive', $archive_id, __('Archiv gelöscht', 'feuer-einsatzberichte'), ['filename' => $archive->filename]);
                        }
                    } else {
                        $error = new WP_Error('archive_not_found', __('Das gewählte Archiv ist nicht mehr vorhanden.', 'feuer-einsatzberichte'));
                    }
                }
            } finally {
                fclose($lock);
            }
        }

        $redirect = ['page' => 'feu-einsatz-archive'];
        if ($error) {
            $redirect['archive_error'] = rawurlencode($error->get_error_message());
        } else {
            $redirect['archive_deleted'] = 1;
        }
        wp_safe_redirect(add_query_arg($redirect, admin_url('admin.php')));
        exit;
    }

    public function handle_download_archive() {
        $this->verify_request('feu_einsatz_download_archive');

        $archive_id = isset($_GET['archive_id']) ? absint(wp_unslash($_GET['archive_id'])) : 0;
        $archive = $this->db->get_archive($archive_id);

        if (!$archive) {
            wp_die(esc_html__('Archiv wurde nicht gefunden.', 'feuer-einsatzberichte'));
        }

        $archive_path = $this->get_archive_path($archive);

        if (!file_exists($archive_path)) {
            wp_die(esc_html__('Archivdatei fehlt.', 'feuer-einsatzberichte'));
        }

        nocache_headers();
        header('X-Content-Type-Options: nosniff');
        header('Content-Type: application/zip');
        header('Content-Disposition: attachment; filename="' . basename($archive_path) . '"');
        header('Content-Length: ' . filesize($archive_path));
        readfile($archive_path);
        exit;
    }
}


