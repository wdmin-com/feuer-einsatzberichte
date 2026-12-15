<?php
if (!defined('ABSPATH')) {
    exit;
}

$backup_manager = FEU_Einsatz_Backup_Manager::get_instance();
$archives = $backup_manager ? $backup_manager->get_archives() : [];
$ftp_import_status = $backup_manager ? $backup_manager->get_ftp_import_status() : [];
$restore_status = $backup_manager ? $backup_manager->get_restore_status() : ['status' => 'unavailable'];
$restore_active = in_array($restore_status['status'], ['queued', 'running'], true) || !empty($restore_status['busy']);
$restore_disabled = $restore_active || 'unavailable' === $restore_status['status'];
$restore_review = 'ready' === $restore_status['status'] ? (array) ($restore_status['review'] ?? []) : [];
$rollback = $backup_manager ? $backup_manager->get_archive_rollback() : [];
$restore_modes = [
    'auto' => __('Automatisch', 'feuer-einsatzberichte'),
    'migration' => __('Umzug auf eine andere Website', 'feuer-einsatzberichte'),
    'staging' => __('Kopie für eine Test-Website', 'feuer-einsatzberichte'),
    'restore' => __('Diese Website wiederherstellen', 'feuer-einsatzberichte'),
];
$retention_limit = max(1, absint(get_option('feu_einsatz_backup_retention_limit', 5)));

if (!function_exists('feu_einsatz_render_archive_notice')) {
    function feu_einsatz_render_archive_notice($message, $type = 'success') {
        if ('' === trim((string) $message)) {
            return;
        }

        echo '<div class="notice notice-' . esc_attr($type) . ' is-dismissible"><p>' . esc_html($message) . '</p></div>';
    }
}

if (!empty($_GET['archive_error'])) {
    feu_einsatz_render_archive_notice(rawurldecode((string) wp_unslash($_GET['archive_error'])), 'error');
}

if (!empty($_GET['archive_success'])) {
    feu_einsatz_render_archive_notice(__('Archiv wurde erstellt.', 'feuer-einsatzberichte'));
}

if (!empty($_GET['archive_uploaded'])) {
    feu_einsatz_render_archive_notice(__('Archiv wurde hochgeladen.', 'feuer-einsatzberichte'));
}

if (!empty($_GET['archive_deleted'])) {
    feu_einsatz_render_archive_notice(__('Archiv wurde gelöscht.', 'feuer-einsatzberichte'));
}

if (!empty($ftp_import_status['imported'])) {
    foreach ($ftp_import_status['imported'] as $imported_archive) {
        feu_einsatz_render_archive_notice(sprintf(__('FTP-Archiv erkannt und zur Wiederherstellung hinzugefügt: %s', 'feuer-einsatzberichte'), $imported_archive));
    }
}

if (!empty($ftp_import_status['issues'])) {
    foreach ($ftp_import_status['issues'] as $ftp_import_issue) {
        feu_einsatz_render_archive_notice((string) $ftp_import_issue, 'warning');
    }
}

$restore_state_labels = [
    'idle' => __('Kein Auftrag aktiv', 'feuer-einsatzberichte'),
    'queued' => __('Wartet auf Server-Worker', 'feuer-einsatzberichte'),
    'running' => __('In Bearbeitung', 'feuer-einsatzberichte'),
    'ready' => __('Geprüft · wartet auf Bestätigung', 'feuer-einsatzberichte'),
    'success' => __('Abgeschlossen', 'feuer-einsatzberichte'),
    'paused' => __('Unterbrochen', 'feuer-einsatzberichte'),
    'error' => __('Fehlgeschlagen', 'feuer-einsatzberichte'),
    'unavailable' => __('Nicht verfügbar', 'feuer-einsatzberichte'),
];
$restore_when = (int) ($restore_status['finished_at'] ?? $restore_status['updated_at'] ?? $restore_status['started_at'] ?? $restore_status['queued_at'] ?? 0);
?>

<div class="wrap feu-einsatz-archive-page feu-admin-page">
    <div class="feu-admin-page-header">
        <div class="feu-admin-page-heading">
            <h1><?php esc_html_e('Archive', 'feuer-einsatzberichte'); ?></h1>
        </div>
    </div>
    <section id="feu-einsatz-restore-status" class="feu-einsatz-archive-card feu-archive-operation" data-state="<?php echo esc_attr($restore_status['status']); ?>" aria-labelledby="feu-archive-operation-title">
        <div class="feu-archive-operation-head">
            <h2 id="feu-archive-operation-title"><?php echo esc_html($restore_active ? __('Aktueller Archivauftrag', 'feuer-einsatzberichte') : __('Letzter Archivauftrag', 'feuer-einsatzberichte')); ?></h2>
            <strong><?php echo esc_html($restore_state_labels[$restore_status['status']] ?? __('Status wird ermittelt', 'feuer-einsatzberichte')); ?></strong>
        </div>
        <?php if (!empty($restore_status['archive_label']) || !empty($restore_status['archive_id'])) : ?>
            <div class="feu-archive-operation-meta">
                <span><?php echo esc_html($restore_status['archive_label'] ?? ''); ?><?php if (!empty($restore_status['archive_id'])) : ?> <code>#<?php echo esc_html((string) $restore_status['archive_id']); ?></code><?php endif; ?></span>
                <?php if ($restore_when > 0) : ?>
                    <time data-feu-restore-time datetime="<?php echo esc_attr(wp_date(DATE_ATOM, $restore_when)); ?>"><?php echo esc_html(wp_date(get_option('date_format') . ' · ' . get_option('time_format'), $restore_when)); ?></time>
                <?php endif; ?>
            </div>
        <?php endif; ?>
        <p data-feu-restore-message aria-live="polite"><?php echo esc_html($restore_status['message'] ?? __('Wählen Sie ein Archiv aus, um eine Prüfung zu starten.', 'feuer-einsatzberichte')); ?></p>
        <?php if (!empty($restore_status['warning'])) : ?>
            <p><?php echo esc_html($restore_status['warning']); ?></p>
        <?php endif; ?>
    </section>
    <details class="feu-einsatz-archive-card feu-archive-import-help">
        <summary><?php esc_html_e('FTP-Import und WP-CLI', 'feuer-einsatzberichte'); ?></summary>
        <?php if (empty($ftp_import_status['zip_files']) && empty($ftp_import_status['issues'])) : ?>
            <p><?php esc_html_e('Im Importordner liegt derzeit keine ZIP-Datei.', 'feuer-einsatzberichte'); ?></p>
        <?php endif; ?>
        <p><?php esc_html_e('FTP-Import bis 2 GB: Laden Sie die Datei mit der Endung .part hoch, benennen Sie sie nach dem Transfer in .zip um und laden Sie diese Seite neu.', 'feuer-einsatzberichte'); ?> <code><?php echo esc_html((string) ($ftp_import_status['directory'] ?? 'wp-content/uploads/feuer-einsatzberichte-import')); ?></code></p>
        <p><?php esc_html_e('Für Aufträge aus dieser Seite muss auf dem Server regelmäßig der WP-CLI-Worker laufen.', 'feuer-einsatzberichte'); ?> <code>wp feu-einsatz archive work --user=administrator</code></p>
    </details>

    <?php if ($restore_review) : ?>
        <section class="feu-einsatz-archive-card">
            <h2><?php esc_html_e('Vorschau der Wiederherstellung', 'feuer-einsatzberichte'); ?></h2>
            <p><strong><?php echo esc_html($restore_status['archive_label']); ?></strong>
                <?php echo esc_html(sprintf(__('Format %1$d · Plugin %2$s · %3$s', 'feuer-einsatzberichte'), $restore_review['version'], $restore_review['plugin_version'] ?: '–', $restore_review['created_at'] ?: '–')); ?>
            </p>
            <p><?php echo esc_html(sprintf(__('Quelle %1$s → Ziel %2$s', 'feuer-einsatzberichte'), $restore_review['source'] ?: __('unbekannt', 'feuer-einsatzberichte'), $restore_review['target'])); ?></p>
            <ul>
                <li><?php echo esc_html(sprintf(__('%1$d vorhandene Einsatzberichte werden durch %2$d Archivberichte ersetzt.', 'feuer-einsatzberichte'), $restore_review['current_reports'], $restore_review['reports'])); ?></li>
                <li><?php echo esc_html(sprintf(__('%1$d Kommentare, %2$d Mannschaftseinträge, %3$d Anhänge (%4$s Dateien).', 'feuer-einsatzberichte'), $restore_review['comments'], $restore_review['participants'], $restore_review['attachments'], size_format($restore_review['media_bytes']))); ?></li>
                <li><?php echo esc_html(sprintf(__('%d vorhandene Kategorie-Slugs werden abgeglichen. Fremde Begriffe bleiben erhalten. Konflikte erhalten einen alternativen Slug.', 'feuer-einsatzberichte'), $restore_review['term_conflicts'])); ?></li>
                <?php if ($restore_review['missing_media']) : ?>
                    <li><?php echo esc_html(sprintf(__('%d referenzierte Bilddateien fehlen im ZIP.', 'feuer-einsatzberichte'), $restore_review['missing_media'])); ?></li>
                <?php endif; ?>
                <?php if (($rollback['archive_id'] ?? 0) === (int) $restore_status['archive_id']) : ?>
                    <li><?php echo esc_html(sprintf(__('%d Einsatzberichte wurden seit der letzten Wiederherstellung geändert. Beim Zurückkehren wird der aktuelle Stand zuerst gesichert.', 'feuer-einsatzberichte'), $restore_review['edited_since_restore'])); ?></li>
                <?php endif; ?>
            </ul>
            <p><?php echo esc_html($restore_modes[$restore_review['mode']] ?? ''); ?></p>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="feu_einsatz_restore_archive" />
                <input type="hidden" name="operation" value="apply" />
                <input type="hidden" name="archive_id" value="<?php echo esc_attr($restore_status['archive_id']); ?>" />
                <input type="hidden" name="review_token" value="<?php echo esc_attr($restore_status['review_token']); ?>" />
                <?php wp_nonce_field('feu_einsatz_restore_archive'); ?>
                <label><input type="checkbox" name="confirm_restore" value="1" required /> <?php esc_html_e('Ich bestätige den Austausch der Plugin-Daten auf der angegebenen Ziel-Website.', 'feuer-einsatzberichte'); ?></label>
                <p><button class="button button-primary" type="submit" <?php disabled($restore_disabled); ?>><?php esc_html_e('Geprüftes Archiv anwenden', 'feuer-einsatzberichte'); ?></button></p>
            </form>
        </section>
    <?php endif; ?>

    <?php if ($rollback && !$restore_disabled && (int) ($restore_status['archive_id'] ?? 0) !== (int) $rollback['archive_id']) : ?>
        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="feu-einsatz-archive-card">
            <h2><?php esc_html_e('Vorherigen Stand wiederherstellen', 'feuer-einsatzberichte'); ?></h2>
            <input type="hidden" name="action" value="feu_einsatz_restore_archive" />
            <input type="hidden" name="operation" value="prepare" />
            <input type="hidden" name="mode" value="restore" />
            <input type="hidden" name="archive_id" value="<?php echo esc_attr($rollback['archive_id']); ?>" />
            <?php wp_nonce_field('feu_einsatz_restore_archive'); ?>
            <p><?php esc_html_e('Öffnet eine Vorschau des Sicherungsarchivs vom letzten Austausch.', 'feuer-einsatzberichte'); ?></p>
            <button type="submit" class="button"><?php esc_html_e('Rückkehr zum vorherigen Stand prüfen', 'feuer-einsatzberichte'); ?></button>
        </form>
    <?php endif; ?>

    <div class="feu-einsatz-archive-grid">
        <details class="feu-einsatz-archive-card feu-archive-import-help">
            <summary><?php esc_html_e('Neues Archiv erstellen', 'feuer-einsatzberichte'); ?></summary>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                <input type="hidden" name="action" value="feu_einsatz_create_archive" />
                <?php wp_nonce_field('feu_einsatz_create_archive'); ?>
                <p>
                    <label for="feu_einsatz_archive_label"><strong><?php esc_html_e('Bezeichnung', 'feuer-einsatzberichte'); ?></strong></label><br />
                    <input type="text" class="regular-text" id="feu_einsatz_archive_label" name="feu_einsatz_archive_label" placeholder="<?php esc_attr_e('z. B. Stand vor großem Update', 'feuer-einsatzberichte'); ?>" />
                </p>
                <p class="description"><?php echo esc_html(sprintf(__('Es werden bis zu %d lokal erstellte Archive aufbewahrt. Hochgeladene und per FTP importierte Archive bleiben in der Liste.', 'feuer-einsatzberichte'), $retention_limit)); ?></p>
                <p><button type="submit" class="button button-primary"><?php esc_html_e('Archiv erstellen', 'feuer-einsatzberichte'); ?></button></p>
            </form>
        </details>

        <details class="feu-einsatz-archive-card feu-archive-import-help">
            <summary><?php esc_html_e('Archiv hochladen', 'feuer-einsatzberichte'); ?></summary>
            <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" enctype="multipart/form-data">
                <input type="hidden" name="action" value="feu_einsatz_upload_archive" />
                <?php wp_nonce_field('feu_einsatz_upload_archive'); ?>
                <p>
                    <label for="feu_einsatz_archive_file"><strong><?php esc_html_e('ZIP-Datei', 'feuer-einsatzberichte'); ?></strong></label><br />
                    <span class="feu-einsatz-archive-file-picker">
                        <input type="file" id="feu_einsatz_archive_file" name="feu_einsatz_archive_file" accept=".zip" required class="screen-reader-text" />
                        <label for="feu_einsatz_archive_file" class="button"><?php esc_html_e('ZIP-Datei auswählen', 'feuer-einsatzberichte'); ?></label>
                        <span data-feu-archive-file-name data-empty-label="<?php echo esc_attr__('Noch keine Datei ausgewählt', 'feuer-einsatzberichte'); ?>"><?php esc_html_e('Noch keine Datei ausgewählt', 'feuer-einsatzberichte'); ?></span>
                    </span>
                </p>
                <p class="description"><?php esc_html_e('Hochgeladene Archive erscheinen unten in der Liste und können danach wiederhergestellt oder heruntergeladen werden.', 'feuer-einsatzberichte'); ?></p>
                <p><button type="submit" class="button"><?php esc_html_e('Archiv hochladen', 'feuer-einsatzberichte'); ?></button></p>
            </form>
        </details>
    </div>

    <section class="feu-einsatz-archive-card">
        <h2><?php esc_html_e('Vorhandene Archive', 'feuer-einsatzberichte'); ?></h2>

        <?php if (empty($archives)) : ?>
            <p class="description"><?php esc_html_e('Aktuell sind keine Archive vorhanden.', 'feuer-einsatzberichte'); ?></p>
        <?php else : ?>
            <div class="feu-einsatz-table-scroll">
                <table class="wp-list-table widefat striped feu-admin-table">
                    <thead>
                        <tr>
                            <th><?php esc_html_e('Archiv', 'feuer-einsatzberichte'); ?></th>
                            <th><?php esc_html_e('Erstellt am', 'feuer-einsatzberichte'); ?></th>
                            <th><?php esc_html_e('Von', 'feuer-einsatzberichte'); ?></th>
                            <th><?php esc_html_e('Inhalt', 'feuer-einsatzberichte'); ?></th>
                            <th><?php esc_html_e('Aktionen', 'feuer-einsatzberichte'); ?></th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($archives as $archive) : ?>
                            <?php $summary = !empty($archive->manifest) ? json_decode((string) $archive->manifest, true) : []; ?>
                            <tr>
                                <td data-label="<?php echo esc_attr__('Archiv', 'feuer-einsatzberichte'); ?>">
                                    <strong><?php echo esc_html($archive->label ?: $archive->filename); ?></strong><br />
                                    <code><?php echo esc_html($archive->filename); ?></code><br />
                                    <span class="description"><?php echo esc_html(size_format((int) $archive->file_size)); ?></span>
                                </td>
                                <td data-label="<?php echo esc_attr__('Erstellt am', 'feuer-einsatzberichte'); ?>">
                                    <?php echo esc_html(date_i18n('d.m.Y H:i', strtotime((string) $archive->created_at))); ?>
                                    <?php if (!empty($archive->restored_at)) : ?>
                                        <br /><span class="description"><?php echo esc_html(sprintf(__('Zuletzt wiederhergestellt: %s', 'feuer-einsatzberichte'), date_i18n('d.m.Y H:i', strtotime((string) $archive->restored_at)))); ?></span>
                                    <?php endif; ?>
                                </td>
                                <td data-label="<?php echo esc_attr__('Von', 'feuer-einsatzberichte'); ?>">
                                    <?php echo esc_html($archive->created_by_name ?: __('Unbekannt', 'feuer-einsatzberichte')); ?><br />
                                    <span class="description"><?php echo esc_html([
                                        'created' => __('Erstellt', 'feuer-einsatzberichte'),
                                        'uploaded' => __('Hochgeladen', 'feuer-einsatzberichte'),
                                        'ftp' => __('Per FTP importiert', 'feuer-einsatzberichte'),
                                        'transfer' => __('Von einer anderen Website übernommen', 'feuer-einsatzberichte'),
                                        'safety' => __('Sicherung vor dem Austausch', 'feuer-einsatzberichte'),
                                        'restored' => __('Wiederhergestellt', 'feuer-einsatzberichte'),
                                    ][(string) $archive->source] ?? (string) $archive->source); ?></span>
                                </td>
                                <td data-label="<?php echo esc_attr__('Inhalt', 'feuer-einsatzberichte'); ?>">
                                    <?php if ('pending' === ($summary['manifest_validation'] ?? '')) : ?>
                                        <span class="description"><?php esc_html_e('ZIP-Struktur geprüft. Der Worker prüft die vollständige manifest.json vor der Wiederherstellung.', 'feuer-einsatzberichte'); ?></span>
                                    <?php else : ?>
                                    <div class="feu-einsatz-archive-summary">
                                        <span><?php echo esc_html(sprintf(__('Berichte: %d', 'feuer-einsatzberichte'), isset($summary['reports']) ? (int) $summary['reports'] : 0)); ?></span>
                                        <span><?php echo esc_html(sprintf(__('Kommentare: %d', 'feuer-einsatzberichte'), isset($summary['comments']) ? (int) $summary['comments'] : 0)); ?></span>
                                        <span><?php echo esc_html(sprintf(__('Anhänge: %d', 'feuer-einsatzberichte'), isset($summary['attachments']) ? (int) $summary['attachments'] : 0)); ?></span>
                                        <span><?php echo esc_html(sprintf(__('Statistik-Cache: %d', 'feuer-einsatzberichte'), isset($summary['statistics_cache']) ? (int) $summary['statistics_cache'] : 0)); ?></span>
                                        <span><?php echo esc_html(sprintf(__('Logs: %d', 'feuer-einsatzberichte'), isset($summary['logs']) ? (int) $summary['logs'] : 0)); ?></span>
                                    </div>
                                    <?php endif; ?>
                                </td>
                                <td data-label="<?php echo esc_attr__('Aktionen', 'feuer-einsatzberichte'); ?>">
                                    <div class="feu-archive-row-actions">
                                    <a class="button" href="<?php echo esc_url(wp_nonce_url(admin_url('admin-post.php?action=feu_einsatz_download_archive&archive_id=' . (int) $archive->id), 'feu_einsatz_download_archive')); ?>">
                                        <?php esc_html_e('Download', 'feuer-einsatzberichte'); ?>
                                    </a>
                                    <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" class="feu-einsatz-archive-restore-form">
                                        <input type="hidden" name="action" value="feu_einsatz_restore_archive" />
                                        <input type="hidden" name="operation" value="prepare" />
                                        <input type="hidden" name="archive_id" value="<?php echo esc_attr((int) $archive->id); ?>" />
                                        <?php wp_nonce_field('feu_einsatz_restore_archive'); ?>
                                        <select name="mode" aria-label="<?php esc_attr_e('Zweck der Wiederherstellung', 'feuer-einsatzberichte'); ?>" <?php disabled($restore_disabled); ?>>
                                            <?php foreach ($restore_modes as $mode_value => $mode_label) : ?>
                                                <option value="<?php echo esc_attr($mode_value); ?>" <?php selected($mode_value, (int) ($restore_status['archive_id'] ?? 0) === (int) $archive->id ? ($restore_status['mode'] ?? 'auto') : 'auto'); ?>><?php echo esc_html($mode_label); ?></option>
                                            <?php endforeach; ?>
                                        </select>
                                        <button class="button" type="submit" <?php disabled($restore_disabled); ?>>
                                            <?php esc_html_e('Archiv prüfen', 'feuer-einsatzberichte'); ?>
                                        </button>
                                    </form>
                                    <?php if (!$restore_disabled && (int) ($rollback['archive_id'] ?? 0) !== (int) $archive->id) : ?>
                                    <details class="feu-archive-import-help">
                                        <summary><?php esc_html_e('Weitere Aktionen', 'feuer-einsatzberichte'); ?></summary>
                                        <form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>" onsubmit="return confirm('<?php echo esc_js(sprintf(__('Das Archiv „%s“ dauerhaft löschen?', 'feuer-einsatzberichte'), $archive->label)); ?>');">
                                            <input type="hidden" name="action" value="feu_einsatz_delete_archive" />
                                            <input type="hidden" name="archive_id" value="<?php echo esc_attr((int) $archive->id); ?>" />
                                            <?php wp_nonce_field('feu_einsatz_delete_archive'); ?>
                                            <button type="submit" class="button feu-admin-danger-button"><?php esc_html_e('Archiv löschen', 'feuer-einsatzberichte'); ?></button>
                                        </form>
                                    </details>
                                    <?php endif; ?>
                                    </div>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            </div>
        <?php endif; ?>
    </section>
</div>

<?php if ($restore_active) : ?>
<script>
(function () {
    var statusNode = document.getElementById('feu-einsatz-restore-status');
    if (!statusNode || !window.fetch || !window.URLSearchParams) {
        return;
    }

    var ajaxUrl = <?php echo wp_json_encode(admin_url('admin-ajax.php')); ?>;
    var nonce = <?php echo wp_json_encode(wp_create_nonce('feu_einsatz_archive_restore_status')); ?>;
    var statusCopy = statusNode.querySelector('[data-feu-restore-message]');
    var statusBadge = statusNode.querySelector('.feu-archive-operation-head strong');
    var statusTime = statusNode.querySelector('[data-feu-restore-time]');
    var stateLabels = <?php echo wp_json_encode($restore_state_labels); ?>;
    var unavailable = <?php echo wp_json_encode(__('Status derzeit nicht erreichbar. Die Seite versucht es erneut.', 'feuer-einsatzberichte')); ?>;
    function poll() {
        var controller = new AbortController();
        var timeout = window.setTimeout(function () { controller.abort(); }, 10000);
        fetch(ajaxUrl, {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
            signal: controller.signal,
            body: new URLSearchParams({ action: 'feu_einsatz_archive_restore_status', nonce: nonce }).toString()
        }).then(function (response) {
            return response.json();
        }).then(function (payload) {
            if (!payload || !payload.success || !payload.data) {
                throw new Error('Invalid restore status');
            }
            var status = payload.data.status || 'idle';
            if ('running' === status || 'queued' === status || payload.data.busy) {
                statusNode.dataset.state = status;
                statusBadge.textContent = stateLabels[status] || statusBadge.textContent;
                if (statusTime && payload.data.time_display) {
                    statusTime.dateTime = payload.data.time_iso;
                    statusTime.textContent = payload.data.time_display;
                }
                if (payload.data.message) {
                    statusCopy.textContent = payload.data.message;
                }
                window.setTimeout(poll, 3000);
                return;
            }
            window.location.reload();
        }).catch(function () {
            statusCopy.textContent = unavailable;
            window.setTimeout(poll, 5000);
        }).finally(function () {
            window.clearTimeout(timeout);
        });
    }
    window.setTimeout(poll, 1000);
}());
</script>
<?php endif; ?>

