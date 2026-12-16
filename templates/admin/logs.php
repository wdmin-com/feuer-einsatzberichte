<?php
if (!defined('ABSPATH')) {
    exit;
}

$logger = FEU_Einsatz_Logger::get_instance();
$search = isset($_GET['s']) ? sanitize_text_field(wp_unslash($_GET['s'])) : '';
$action_filter = isset($_GET['log_action']) ? sanitize_key(wp_unslash($_GET['log_action'])) : '';
$entity_filter = isset($_GET['log_entity']) ? sanitize_key(wp_unslash($_GET['log_entity'])) : '';
$show_all_events = 'all' === ($_GET['log_view'] ?? '') || 'page_visit' === $action_filter;
$parse_log_date = static function ($value): string {
    if (!is_string($value) || !preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D', $value, $parts)) {
        return '';
    }
    return checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1]) ? $value : '';
};
$from_date = $parse_log_date($_GET['log_from'] ?? '');
$through_date = $parse_log_date($_GET['log_through'] ?? '');
if ('' !== $from_date && '' !== $through_date && $from_date > $through_date) {
    [$from_date, $through_date] = [$through_date, $from_date];
}
$paged = max(1, isset($_GET['paged']) ? absint(wp_unslash($_GET['paged'])) : 1);
$allowed_per_page = [20, 50, 100];
$per_page = isset($_GET['per_page']) ? absint(wp_unslash($_GET['per_page'])) : 20;
if (!in_array($per_page, $allowed_per_page, true)) {
    $per_page = 20;
}
$offset = ($paged - 1) * $per_page;
$log_filters = [
    'action_type' => $action_filter,
    'entity_type' => $entity_filter,
    'search' => $search,
    'exclude_visits' => !$show_all_events,
    'from' => $from_date,
    'through' => $through_date,
];
$logs = $logger ? $logger->get_logs($log_filters + ['limit' => $per_page, 'offset' => $offset]) : [];
$total_logs = $logger ? $logger->count_logs($log_filters) : 0;
$total_pages = max(1, (int) ceil($total_logs / $per_page));
$action_choices = $logger ? $logger->get_action_choices() : [];
$entity_choices = $logger ? $logger->get_entity_choices() : [];
$filters_active = '' !== $search || '' !== $action_filter || '' !== $entity_filter || $show_all_events || '' !== $from_date || '' !== $through_date;
?>

<div class="wrap feu-einsatz-logs-page feu-admin-page">
    <div class="feu-admin-page-header">
        <div class="feu-admin-page-heading">
            <span class="feu-admin-page-eyebrow"><?php esc_html_e('Monitoring', 'feuer-einsatzberichte'); ?></span>
            <h1><?php esc_html_e('Plugin-Logs', 'feuer-einsatzberichte'); ?></h1>
        </div>
    </div>
    <form method="get" class="feu-einsatz-log-filter-bar">
        <input type="hidden" name="page" value="feu-einsatz-logs" />
        <label class="screen-reader-text" for="feu-einsatz-log-view"><?php esc_html_e('Ereignisse anzeigen', 'feuer-einsatzberichte'); ?></label>
        <select name="log_view" id="feu-einsatz-log-view">
            <option value="important" <?php selected(!$show_all_events); ?>><?php esc_html_e('Wichtige Ereignisse', 'feuer-einsatzberichte'); ?></option>
            <option value="all" <?php selected($show_all_events); ?>><?php esc_html_e('Alle Ereignisse', 'feuer-einsatzberichte'); ?></option>
        </select>
        <label class="screen-reader-text" for="feu-einsatz-log-search"><?php esc_html_e('Logs durchsuchen', 'feuer-einsatzberichte'); ?></label>
        <input type="search"
               id="feu-einsatz-log-search"
               name="s"
               value="<?php echo esc_attr($search); ?>"
               placeholder="<?php esc_attr_e('Suche in Bereich, Aktion oder Details', 'feuer-einsatzberichte'); ?>"
               class="regular-text" />

        <label class="screen-reader-text" for="feu-einsatz-log-action"><?php esc_html_e('Nach Aktion filtern', 'feuer-einsatzberichte'); ?></label>
        <select name="log_action" id="feu-einsatz-log-action">
            <option value=""><?php esc_html_e('Alle Aktionen', 'feuer-einsatzberichte'); ?></option>
            <?php foreach ($action_choices as $action_key => $action_label) : ?>
                <option value="<?php echo esc_attr($action_key); ?>" <?php selected($action_filter, $action_key); ?>>
                    <?php echo esc_html($action_label); ?>
                </option>
            <?php endforeach; ?>
        </select>

        <label for="feu-einsatz-log-from"><?php esc_html_e('Von', 'feuer-einsatzberichte'); ?>
            <input id="feu-einsatz-log-from" type="date" name="log_from" value="<?php echo esc_attr($from_date); ?>" />
        </label>
        <label for="feu-einsatz-log-through"><?php esc_html_e('Bis', 'feuer-einsatzberichte'); ?>
            <input id="feu-einsatz-log-through" type="date" name="log_through" value="<?php echo esc_attr($through_date); ?>" />
        </label>

        <label class="screen-reader-text" for="feu-einsatz-log-entity"><?php esc_html_e('Nach Bereich filtern', 'feuer-einsatzberichte'); ?></label>
        <select name="log_entity" id="feu-einsatz-log-entity">
            <option value=""><?php esc_html_e('Alle Bereiche', 'feuer-einsatzberichte'); ?></option>
            <?php foreach ($entity_choices as $entity_key => $entity_label) : ?>
                <?php if ('' === (string) $entity_key) { continue; } ?>
                <option value="<?php echo esc_attr($entity_key); ?>" <?php selected($entity_filter, $entity_key); ?>>
                    <?php echo esc_html($entity_label); ?>
                </option>
            <?php endforeach; ?>
        </select>

        <label class="screen-reader-text" for="feu-einsatz-log-per-page"><?php esc_html_e('Einträge pro Seite', 'feuer-einsatzberichte'); ?></label>
        <select name="per_page" id="feu-einsatz-log-per-page">
            <?php foreach ($allowed_per_page as $page_size) : ?>
                <option value="<?php echo esc_attr((string) $page_size); ?>" <?php selected($per_page, $page_size); ?>>
                    <?php echo esc_html(sprintf(__('%d Einträge', 'feuer-einsatzberichte'), $page_size)); ?>
                </option>
            <?php endforeach; ?>
        </select>

        <button type="submit" class="button button-primary"><?php esc_html_e('Filtern', 'feuer-einsatzberichte'); ?></button>

        <?php if ($filters_active) : ?>
            <a class="button" href="<?php echo esc_url(admin_url('admin.php?page=feu-einsatz-logs')); ?>">
                <?php esc_html_e('Filter zurücksetzen', 'feuer-einsatzberichte'); ?>
            </a>
        <?php endif; ?>
    </form>

    <?php if (empty($logs)) : ?>
        <div class="feu-einsatz-log-empty-card">
            <h2><?php esc_html_e('Keine Log-Einträge gefunden', 'feuer-einsatzberichte'); ?></h2>
            <p class="description"><?php esc_html_e('Für die aktuelle Filterkombination wurden keine passenden Aktionen gefunden.', 'feuer-einsatzberichte'); ?></p>
        </div>
    <?php else : ?>
        <div class="feu-einsatz-table-scroll">
            <table class="wp-list-table widefat striped feu-einsatz-log-table feu-admin-table">
                <thead>
                    <tr>
                        <th><?php esc_html_e('Datum und Uhrzeit', 'feuer-einsatzberichte'); ?></th>
                        <th><?php esc_html_e('Benutzer', 'feuer-einsatzberichte'); ?></th>
                        <th><?php esc_html_e('Bereich', 'feuer-einsatzberichte'); ?></th>
                        <th><?php esc_html_e('Aktion', 'feuer-einsatzberichte'); ?></th>
                        <th><?php esc_html_e('Änderungen', 'feuer-einsatzberichte'); ?></th>
                        <th><?php esc_html_e('Ergebnis', 'feuer-einsatzberichte'); ?></th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($logs as $log) : ?>
                        <?php
                        $detail_sections = $logger ? $logger->get_log_detail_sections($log) : ['summary' => [], 'changes' => []];
                        $action_label = $logger ? $logger->get_action_label($log->action_type) : $log->action_type;
                        $area_label = $logger ? $logger->get_log_area_label($log) : ($log->entity_type ?: '-');
                        $message_text = $logger ? $logger->get_log_message($log) : $log->message;
                        $subject_label = $logger ? $logger->get_log_subject_label($log) : '';
                        $action_type = (string) $log->action_type;
                        $status_class = 'is-success';
                        $status_label = __('Erfolgreich', 'feuer-einsatzberichte');
                        $change_lines = [];

                        if ('page_visit' === $action_type) {
                            $status_class = 'is-view';
                            $status_label = __('Ansicht', 'feuer-einsatzberichte');
                        } elseif ('runtime_error' === $action_type) {
                            $status_class = 'is-error';
                            $status_label = __('Fehlgeschlagen', 'feuer-einsatzberichte');
                        }

                        if (!empty($detail_sections['changes'])) {
                            foreach (array_slice($detail_sections['changes'], 0, 4) as $change_item) {
                                $before = '' !== trim((string) ($change_item['before'] ?? '')) ? (string) $change_item['before'] : '-';
                                $after = '' !== trim((string) ($change_item['after'] ?? '')) ? (string) $change_item['after'] : '-';
                                $change_lines[] = $change_item['label'] . ': ' . $before . ' -> ' . $after;
                            }
                        } elseif ('page_visit' !== $action_type && !empty($detail_sections['summary'])) {
                            foreach (array_slice($detail_sections['summary'], 0, 3) as $detail_item) {
                                $change_lines[] = $detail_item['label'] . ': ' . $detail_item['value'];
                            }
                        } elseif ('page_visit' !== $action_type) {
                            $change_lines[] = __('Keine protokollierten Änderungen.', 'feuer-einsatzberichte');
                        }
                        ?>
                        <tr>
                            <td data-label="<?php echo esc_attr__('Datum und Uhrzeit', 'feuer-einsatzberichte'); ?>">
                                <strong><?php echo esc_html(date_i18n('d.m.Y H:i:s', strtotime((string) $log->created_at))); ?></strong>
                            </td>
                            <td data-label="<?php echo esc_attr__('Benutzer', 'feuer-einsatzberichte'); ?>">
                                <?php echo esc_html($log->user_name ?: __('System', 'feuer-einsatzberichte')); ?>
                            </td>
                            <td data-label="<?php echo esc_attr__('Bereich', 'feuer-einsatzberichte'); ?>">
                                <div class="feu-einsatz-log-area-text"><?php echo esc_html($area_label); ?></div>
                            </td>
                            <td data-label="<?php echo esc_attr__('Aktion', 'feuer-einsatzberichte'); ?>">
                                <div class="feu-einsatz-log-action-text"><?php echo esc_html($action_label); ?></div>
                                <?php if ('page_visit' !== $action_type && '' !== trim((string) $message_text) && $message_text !== $action_label) : ?>
                                    <div class="feu-einsatz-log-action-note"><?php echo esc_html($message_text); ?></div>
                                <?php endif; ?>
                                <?php if ('' !== trim((string) $subject_label)) : ?>
                                    <div class="feu-einsatz-log-action-subject"><?php echo esc_html($subject_label); ?></div>
                                <?php endif; ?>
                            </td>
                            <td data-label="<?php echo esc_attr__('Änderungen', 'feuer-einsatzberichte'); ?>">
                                <div class="feu-einsatz-log-change-list">
                                    <?php foreach ($change_lines as $change_line) : ?>
                                        <div class="feu-einsatz-log-change-item"><?php echo esc_html($change_line); ?></div>
                                    <?php endforeach; ?>
                                </div>
                            </td>
                            <td data-label="<?php echo esc_attr__('Ergebnis', 'feuer-einsatzberichte'); ?>">
                                <span class="feu-einsatz-log-status <?php echo esc_attr($status_class); ?>">
                                    <?php echo esc_html($status_label); ?>
                                </span>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>

    <?php if ($total_pages > 1) : ?>
        <div class="tablenav bottom">
            <div class="tablenav-pages">
                <?php
                echo wp_kses_post(paginate_links([
                    'base' => add_query_arg([
                        'page' => 'feu-einsatz-logs',
                        's' => $search,
                        'log_action' => $action_filter,
                        'log_entity' => $entity_filter,
                        'log_view' => $show_all_events ? 'all' : 'important',
                        'log_from' => $from_date,
                        'log_through' => $through_date,
                        'per_page' => $per_page,
                        'paged' => '%#%',
                    ], admin_url('admin.php')),
                    'format' => '',
                    'current' => $paged,
                    'total' => $total_pages,
                ]));
                ?>
            </div>
        </div>
    <?php endif; ?>
</div>
