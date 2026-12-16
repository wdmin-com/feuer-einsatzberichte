<?php
if (!defined('ABSPATH')) {
    exit;
}

if (function_exists('wp_enqueue_media')) {
    wp_enqueue_media();
}

$jahre = array_values(array_unique(array_map('intval', (array) $this->db->get_available_years())));
$jahre = array_values(array_filter($jahre));
rsort($jahre);
$aktuelles_jahr = (int) date('Y');
if (empty($jahre)) {
    $jahre = [$aktuelles_jahr];
}

$default_jahr = in_array($aktuelles_jahr, $jahre, true) ? $aktuelles_jahr : (int) $jahre[0];

$allowed_tabs = ['overview', 'categories', 'calendar', 'activity-map', 'participants', 'presentation-settings', 'social-report'];
$active_tab = 'overview';
if (isset($_REQUEST['feu_einsatz_stats_tab'])) {
    $tab_request = wp_unslash($_REQUEST['feu_einsatz_stats_tab']);
    $requested_tab = is_scalar($tab_request) ? sanitize_key((string) $tab_request) : '';
    if (in_array($requested_tab, $allowed_tabs, true)) {
        $active_tab = $requested_tab;
    }
}

$requested_year = isset($_REQUEST['jahr']) ? absint(wp_unslash($_REQUEST['jahr'])) : 0;
$jahr = in_array($requested_year, $jahre, true) ? $requested_year : $default_jahr;
$social_report_periods = [
    'week' => __('Diese Woche', 'feuer-einsatzberichte'),
    'month' => __('Dieser Monat', 'feuer-einsatzberichte'),
    'quarter' => __('Dieses Quartal', 'feuer-einsatzberichte'),
    'half_year' => __('Dieses Halbjahr', 'feuer-einsatzberichte'),
    'year' => __('Dieses Kalenderjahr', 'feuer-einsatzberichte'),
    'custom' => __('Individueller Zeitraum', 'feuer-einsatzberichte'),
];
$social_report_period_request = isset($_GET['feu_einsatz_report_period']) ? wp_unslash($_GET['feu_einsatz_report_period']) : '';
$social_report_period = is_scalar($social_report_period_request)
    ? sanitize_key((string) $social_report_period_request)
    : 'month';
if (!isset($social_report_periods[$social_report_period])) {
    $social_report_period = 'month';
}
$social_report_today = current_datetime()->setTime(0, 0);
$social_report_date_to = $social_report_today;
$social_report_date_from = $social_report_today->modify('first day of this month');
$social_report_parse_date = static function($value) {
    if (!is_scalar($value)) {
        return null;
    }

    $value = (string) $value;
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
        return null;
    }

    $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, wp_timezone());
    return $date && $date->format('Y-m-d') === $value ? $date : null;
};

switch ($social_report_period) {
    case 'week':
        $social_report_date_from = $social_report_today->modify('monday this week');
        break;
    case 'quarter':
        $quarter_start_month = (int) (floor(((int) $social_report_today->format('n') - 1) / 3) * 3) + 1;
        $social_report_date_from = $social_report_today->setDate((int) $social_report_today->format('Y'), $quarter_start_month, 1);
        break;
    case 'half_year':
        $half_year_start_month = (int) $social_report_today->format('n') <= 6 ? 1 : 7;
        $social_report_date_from = $social_report_today->setDate((int) $social_report_today->format('Y'), $half_year_start_month, 1);
        break;
    case 'year':
        $social_report_date_from = $social_report_today->setDate((int) $social_report_today->format('Y'), 1, 1);
        break;
    case 'custom':
        $custom_from = $social_report_parse_date($_GET['feu_einsatz_report_date_from'] ?? '');
        $custom_to = $social_report_parse_date($_GET['feu_einsatz_report_date_to'] ?? '');
        $social_report_date_from = $custom_from ?: $social_report_date_from;
        $social_report_date_to = $custom_to ?: $social_report_today;
        if ($social_report_date_from > $social_report_date_to) {
            [$social_report_date_from, $social_report_date_to] = [$social_report_date_to, $social_report_date_from];
        }
        break;
}
$social_report_from_iso = $social_report_date_from->format('Y-m-d');
$social_report_to_iso = $social_report_date_to->format('Y-m-d');
$social_report_date_label = $social_report_date_from->format('d.m.Y') . ' – ' . $social_report_date_to->format('d.m.Y');
$social_report_category_stats = $this->db->get_category_statistics_for_period($social_report_from_iso, $social_report_to_iso);
$social_report_total = 0;
$social_report_categories = [];
$social_report_colors = ['#0f6cbd', '#e05a33', '#0f9f6e', '#8b5cf6', '#d97706', '#db2777', '#0891b2', '#65a30d', '#c2410c', '#475569'];
foreach ((array) $social_report_category_stats as $category_index => $category_stat) {
    $category_count = max(0, (int) ($category_stat->anzahl ?? 0));
    $social_report_total += $category_count;
    $social_report_categories[] = [
        'name' => (string) ($category_stat->kategorie_name ?? __('Ohne Einsatzstichwort', 'feuer-einsatzberichte')),
        'count' => $category_count,
        'color' => $social_report_colors[$category_index % count($social_report_colors)],
    ];
}
$selected_participant_id = isset($_GET['participant']) ? absint(wp_unslash($_GET['participant'])) : 0;
$participant_stats_notice = null;
$minimum_participation = max(0, min(100, (int) get_option('feu_einsatz_minimum_participation', 30)));
$presentation_settings_notice = null;
$presentation_setting_options = [
    'welcome' => ['page' => 1, 'title' => __('Willkommen', 'feuer-einsatzberichte'), 'blocks' => [__('Logo aus Einstellungen', 'feuer-einsatzberichte')]],
    'overview' => ['page' => 2, 'title' => __('Übersicht', 'feuer-einsatzberichte'), 'blocks' => [__('Einsätze', 'feuer-einsatzberichte'), __('Stärkster Monat', 'feuer-einsatzberichte'), __('Top-Einsatzstichwort', 'feuer-einsatzberichte')]],
    'categories' => ['page' => 3, 'title' => __('Einsatzstichworte', 'feuer-einsatzberichte'), 'blocks' => [__('Einsatzstichwort-Balken', 'feuer-einsatzberichte'), __('Einsatzstichwort-Anteile', 'feuer-einsatzberichte')]],
    'calendar' => ['page' => 4, 'title' => __('Kalender', 'feuer-einsatzberichte'), 'blocks' => [__('Einsätze nach Wochentag', 'feuer-einsatzberichte'), __('Stärkste Tage', 'feuer-einsatzberichte'), __('Monatsverteilung', 'feuer-einsatzberichte')]],
    'activity_map' => ['page' => 5, 'title' => __('Aktivitätskarte', 'feuer-einsatzberichte'), 'blocks' => [__('Live-Karte', 'feuer-einsatzberichte')]],
    'participants' => ['page' => 6, 'title' => __('Mannschaft', 'feuer-einsatzberichte'), 'blocks' => [__('Top 3 Mitglieder', 'feuer-einsatzberichte'), __('Mannschaftsliste', 'feuer-einsatzberichte')]],
];
$presentation_setting_keys = array_keys($presentation_setting_options);
$presentation_enabled_settings = get_option('feu_einsatz_statistics_presentation_sections', $presentation_setting_keys);
if (!is_array($presentation_enabled_settings)) {
    $presentation_enabled_settings = $presentation_setting_keys;
}
$presentation_enabled_settings = array_values(array_intersect($presentation_setting_keys, array_map('sanitize_key', $presentation_enabled_settings)));
if (empty($presentation_enabled_settings)) {
    $presentation_enabled_settings = $presentation_setting_keys;
}
$presentation_custom_pages = get_option('feu_einsatz_statistics_presentation_custom_pages', []);
if (!is_array($presentation_custom_pages)) {
    $presentation_custom_pages = [];
}
$presentation_custom_pages = array_values(array_filter(array_map(static function($page) {
    if (!is_array($page)) {
        return null;
    }

    return [
        'enabled' => !empty($page['enabled']) ? 1 : 0,
        'title' => sanitize_text_field((string) ($page['title'] ?? '')),
        'subtitle' => sanitize_text_field((string) ($page['subtitle'] ?? '')),
        'content' => wp_kses_post((string) ($page['content'] ?? '')),
    ];
}, $presentation_custom_pages)));
$presentation_logo_size = max(20, min(140, absint(get_option('feu_einsatz_statistics_presentation_logo_size', 72))));
$presentation_background_id = absint(get_option('feu_einsatz_statistics_presentation_background_image_id', 0));
$presentation_background_url = $presentation_background_id > 0 ? (string) wp_get_attachment_image_url($presentation_background_id, 'large') : '';
$presentation_background_opacity = max(0, min(100, absint(get_option('feu_einsatz_statistics_presentation_background_opacity', 28))));
$presentation_background_darkness = max(0, min(100, absint(get_option('feu_einsatz_statistics_presentation_background_darkness', 18))));
$presentation_background_pages = get_option('feu_einsatz_statistics_presentation_background_pages', []);
if (!is_array($presentation_background_pages)) {
    $presentation_background_pages = [];
}
$presentation_background_pages = array_values(array_map('sanitize_key', $presentation_background_pages));

if (isset($_POST['feu_einsatz_presentation_settings_action'])) {
    if (check_admin_referer('feu_einsatz_statistics_presentation_settings', 'feu_einsatz_statistics_presentation_settings_nonce')) {
        $presentation_action = sanitize_key(wp_unslash($_POST['feu_einsatz_presentation_settings_action']));
        $submitted_presentation_settings = isset($_POST['feu_einsatz_presentation_sections'])
            ? array_map('sanitize_key', (array) wp_unslash($_POST['feu_einsatz_presentation_sections']))
            : [];
        $presentation_enabled_settings = array_values(array_intersect($presentation_setting_keys, $submitted_presentation_settings));

        if (empty($presentation_enabled_settings)) {
            $presentation_enabled_settings = ['welcome'];
        }

        $submitted_titles = isset($_POST['feu_einsatz_presentation_custom_title'])
            ? (array) wp_unslash($_POST['feu_einsatz_presentation_custom_title'])
            : [];
        $submitted_subtitles = isset($_POST['feu_einsatz_presentation_custom_subtitle'])
            ? (array) wp_unslash($_POST['feu_einsatz_presentation_custom_subtitle'])
            : [];
        $submitted_contents = isset($_POST['feu_einsatz_presentation_custom_content'])
            ? (array) wp_unslash($_POST['feu_einsatz_presentation_custom_content'])
            : [];
        $submitted_enabled = isset($_POST['feu_einsatz_presentation_custom_enabled'])
            ? array_map('absint', (array) wp_unslash($_POST['feu_einsatz_presentation_custom_enabled']))
            : [];
        $submitted_order = isset($_POST['feu_einsatz_presentation_custom_order'])
            ? array_map('absint', (array) wp_unslash($_POST['feu_einsatz_presentation_custom_order']))
            : array_map('absint', array_keys($submitted_titles));
        $submitted_background_pages = isset($_POST['feu_einsatz_presentation_background_pages'])
            ? array_values(array_map('sanitize_key', (array) wp_unslash($_POST['feu_einsatz_presentation_background_pages'])))
            : [];
        $presentation_custom_pages = [];
        $custom_background_pages = [];
        $handled_custom_page_indexes = [];

        foreach ($submitted_order as $page_index) {
            if (isset($handled_custom_page_indexes[$page_index]) || !array_key_exists($page_index, $submitted_titles)) {
                continue;
            }

            $handled_custom_page_indexes[$page_index] = true;
            $page_title = $submitted_titles[$page_index];
            $title = sanitize_text_field((string) $page_title);
            $subtitle = isset($submitted_subtitles[$page_index]) ? sanitize_text_field((string) $submitted_subtitles[$page_index]) : '';
            $content = isset($submitted_contents[$page_index]) ? wp_kses_post((string) $submitted_contents[$page_index]) : '';

            if ('' === $title && '' === $subtitle && '' === trim(wp_strip_all_tags($content))) {
                continue;
            }

            $new_page_index = count($presentation_custom_pages);
            $presentation_custom_pages[] = [
                'enabled' => in_array((int) $page_index, $submitted_enabled, true) ? 1 : 0,
                'title' => $title ?: __('Eigene Seite', 'feuer-einsatzberichte'),
                'subtitle' => $subtitle,
                'content' => $content,
            ];

            if (in_array('custom_' . (string) $page_index, $submitted_background_pages, true)) {
                $custom_background_pages[] = 'custom_' . (string) $new_page_index;
            }
        }

        if ('add_custom_page' === $presentation_action) {
            $presentation_custom_pages[] = [
                'enabled' => 1,
                'title' => __('Neue Präsentationsseite', 'feuer-einsatzberichte'),
                'subtitle' => '',
                'content' => '',
            ];
        }

        $presentation_logo_size = isset($_POST['feu_einsatz_presentation_logo_size'])
            ? max(20, min(140, absint(wp_unslash($_POST['feu_einsatz_presentation_logo_size']))))
            : $presentation_logo_size;
        $presentation_background_id = isset($_POST['feu_einsatz_presentation_background_image_id'])
            ? absint(wp_unslash($_POST['feu_einsatz_presentation_background_image_id']))
            : $presentation_background_id;
        $presentation_background_opacity = isset($_POST['feu_einsatz_presentation_background_opacity'])
            ? max(0, min(100, absint(wp_unslash($_POST['feu_einsatz_presentation_background_opacity']))))
            : $presentation_background_opacity;
        $presentation_background_darkness = isset($_POST['feu_einsatz_presentation_background_darkness'])
            ? max(0, min(100, absint(wp_unslash($_POST['feu_einsatz_presentation_background_darkness']))))
            : $presentation_background_darkness;
        $presentation_background_pages = array_values(array_unique(array_merge(
            array_values(array_intersect($presentation_setting_keys, $submitted_background_pages)),
            $custom_background_pages
        )));
        $presentation_background_url = $presentation_background_id > 0 ? (string) wp_get_attachment_image_url($presentation_background_id, 'large') : '';

        update_option('feu_einsatz_statistics_presentation_sections', $presentation_enabled_settings, false);
        update_option('feu_einsatz_statistics_presentation_custom_pages', $presentation_custom_pages, false);
        update_option('feu_einsatz_statistics_presentation_logo_size', $presentation_logo_size, false);
        update_option('feu_einsatz_statistics_presentation_background_image_id', $presentation_background_id, false);
        update_option('feu_einsatz_statistics_presentation_background_opacity', $presentation_background_opacity, false);
        update_option('feu_einsatz_statistics_presentation_background_darkness', $presentation_background_darkness, false);
        update_option('feu_einsatz_statistics_presentation_background_pages', $presentation_background_pages, false);
        $presentation_settings_notice = ['type' => 'success', 'message' => __('Präsentations-Einstellungen wurden gespeichert.', 'feuer-einsatzberichte')];
        $active_tab = 'presentation-settings';
    } else {
        $presentation_settings_notice = ['type' => 'error', 'message' => __('Sicherheitsprüfung fehlgeschlagen. Bitte laden Sie die Seite neu.', 'feuer-einsatzberichte')];
        $active_tab = 'presentation-settings';
    }
}

if (isset($_POST['feu_einsatz_stats_action'])) {
    if (check_admin_referer('feu_einsatz_statistics_participation_settings', 'feu_einsatz_statistics_participation_nonce')) {
        $stats_action = sanitize_key(wp_unslash($_POST['feu_einsatz_stats_action']));

        if ('save_minimum_participation' === $stats_action) {
            $submitted_minimum = isset($_POST['feu_einsatz_minimum_participation']) && is_scalar($_POST['feu_einsatz_minimum_participation'])
                ? trim((string) wp_unslash($_POST['feu_einsatz_minimum_participation']))
                : '';
            if (current_user_can('manage_options') && preg_match('/^\d{1,3}$/', $submitted_minimum) && (int) $submitted_minimum <= 100) {
                $minimum_participation = (int) $submitted_minimum;
                update_option('feu_einsatz_minimum_participation', $minimum_participation, false);
                $participant_stats_notice = ['type' => 'success', 'message' => __('Mindestbeteiligung wurde gespeichert.', 'feuer-einsatzberichte')];
            } else {
                $participant_stats_notice = ['type' => 'error', 'message' => __('Die Mindestbeteiligung muss zwischen 0 und 100 Prozent liegen.', 'feuer-einsatzberichte')];
            }
            $active_tab = 'participants';
        }
    } else {
        $participant_stats_notice = ['type' => 'error', 'message' => __('Sicherheitsprüfung fehlgeschlagen. Bitte laden Sie die Seite neu.', 'feuer-einsatzberichte')];
        $active_tab = 'participants';
    }
}

if ($selected_participant_id > 0) {
    $active_tab = 'participants';
}

$statistics_dashboard_data = $this->db->get_statistics_dashboard_data($jahr);
$total = $statistics_dashboard_data['total'];
$total_calls = max(0, (int) ($total['total_einsaetze'] ?? 0));
$categories = $statistics_dashboard_data['categories'];
$participants = $statistics_dashboard_data['participants'];
$presentation_participants = $participants;
$daily_stats = $statistics_dashboard_data['daily_stats'];
$daily_report_entries = $statistics_dashboard_data['daily_report_entries'];
$activity_map_points = $statistics_dashboard_data['activity_map_points'];
$mapped_report_count = count(array_unique(array_column($activity_map_points, 'id')));
$unmapped_report_count = max(0, $total_calls - $mapped_report_count);
$participant_distribution_chart_data = [];

usort($participants, static function($a, $b) {
    return (int) $b->gesamt_einsaetze <=> (int) $a->gesamt_einsaetze;
});
usort($presentation_participants, static function($a, $b) {
    return (int) $b->gesamt_einsaetze <=> (int) $a->gesamt_einsaetze;
});

$category_history_totals = [];
$category_history_rows = [];
foreach ($jahre as $history_year) {
    $history_categories = $this->db->get_category_statistics((int) $history_year);
    $category_history_totals[$history_year] = 0;
    foreach ($history_categories as $history_category) {
        $category_name = (string) $history_category->kategorie_name;
        $category_key = sanitize_title($category_name);
        $category_count = (int) $history_category->anzahl;
        if (!isset($category_history_rows[$category_key])) {
            $category_history_rows[$category_key] = ['name' => $category_name, 'count' => 0, 'years' => []];
        }
        $category_history_rows[$category_key]['count'] += $category_count;
        $category_history_rows[$category_key]['years'][$history_year] = ($category_history_rows[$category_key]['years'][$history_year] ?? 0) + $category_count;
        $category_history_totals[$history_year] += $category_count;
    }
}
uasort($category_history_rows, static function($a, $b) {
    return $b['count'] <=> $a['count'] ?: strnatcasecmp($a['name'], $b['name']);
});

$count_by_date = [];
foreach ($daily_stats as $stat) {
    $count_by_date[$stat->datum] = (int) $stat->anzahl;
}

$daily_reports_by_date = [];
foreach ($daily_report_entries as $entry) {
    if (empty($entry->datum)) {
        continue;
    }

    $daily_reports_by_date[(string) $entry->datum][] = [
        'post_id' => isset($entry->post_id) ? (int) $entry->post_id : 0,
        'title' => isset($entry->post_title) ? (string) $entry->post_title : '',
        'time' => isset($entry->event_time) ? (string) $entry->event_time : '',
        'street' => FEU_Einsatz_Template_Helpers::strip_house_number_from_street((string) ($entry->street ?? '')),
        'edit_url' => (!empty($entry->post_id) && current_user_can('edit_post', (int) $entry->post_id))
            ? admin_url('admin.php?page=feu-einsatz-bericht-bearbeiten&post=' . absint($entry->post_id))
            : get_permalink((int) $entry->post_id),
    ];
}

$participant_distribution_period_labels = [
    'all' => __('Gesamtzeitraum', 'feuer-einsatzberichte'),
    'quarter' => __('Quartal', 'feuer-einsatzberichte'),
    'month' => __('Monat', 'feuer-einsatzberichte'),
    'week' => __('Woche', 'feuer-einsatzberichte'),
];

foreach ($participant_distribution_period_labels as $period_key => $period_label) {
    $distribution_rows = $this->db->get_call_participant_distribution($period_key, 'all' === $period_key ? $jahr : null);
    $distribution_total_calls = 0;
    $labels = [];
    $counts = [];

    foreach ($distribution_rows as $distribution_row) {
        $participant_count = isset($distribution_row['teilnehmer_count']) ? max(0, (int) $distribution_row['teilnehmer_count']) : 0;
        $call_count = isset($distribution_row['call_count']) ? max(0, (int) $distribution_row['call_count']) : 0;

        if ($call_count < 1) {
            continue;
        }

        $distribution_total_calls += $call_count;
        $labels[] = sprintf(
            _n('%d Person', '%d Personen', $participant_count, 'feuer-einsatzberichte'),
            $participant_count
        );
        $counts[] = $call_count;
    }

    $percentages = [];
    foreach ($counts as $count_value) {
        $percentages[] = $distribution_total_calls > 0 ? round(($count_value / $distribution_total_calls) * 100, 1) : 0;
    }

    $participant_distribution_chart_data[$period_key] = [
        'label' => $period_label,
        'labels' => $labels,
        'counts' => $counts,
        'percentages' => $percentages,
        'total_calls' => $distribution_total_calls,
    ];
}

$max_count = !empty($count_by_date) ? max(array_values($count_by_date)) : 1;
$month_names = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
$days_in_month = [31, 28, 31, 30, 31, 30, 31, 31, 30, 31, 30, 31];
if (($jahr % 4 === 0 && $jahr % 100 !== 0) || $jahr % 400 === 0) {
    $days_in_month[1] = 29;
}

$weekday_names = [
    1 => __('Montag', 'feuer-einsatzberichte'),
    2 => __('Dienstag', 'feuer-einsatzberichte'),
    3 => __('Mittwoch', 'feuer-einsatzberichte'),
    4 => __('Donnerstag', 'feuer-einsatzberichte'),
    5 => __('Freitag', 'feuer-einsatzberichte'),
    6 => __('Samstag', 'feuer-einsatzberichte'),
    7 => __('Sonntag', 'feuer-einsatzberichte'),
];
$weekday_counts = array_fill_keys(array_keys($weekday_names), 0);

foreach ($count_by_date as $date_string => $count) {
    $weekday_index = (int) date('N', strtotime($date_string));
    if (isset($weekday_counts[$weekday_index])) {
        $weekday_counts[$weekday_index] += $count;
    }
}

arsort($weekday_counts);
$top_weekdays = [];
foreach (array_slice($weekday_counts, 0, 3, true) as $weekday_index => $weekday_total) {
    if ($weekday_total <= 0) {
        continue;
    }

    $top_weekdays[] = [
        'label' => $weekday_names[$weekday_index],
        'count' => $weekday_total,
    ];
}

$peak_days = [];
$sorted_days = $count_by_date;
arsort($sorted_days);
foreach (array_slice($sorted_days, 0, 5, true) as $date_string => $count) {
    if ($count <= 0) {
        continue;
    }

    $peak_days[] = [
        'date' => date_i18n('d.m.Y', strtotime($date_string)),
        'count' => $count,
    ];
}

$monthly_totals = array_fill(1, 12, 0);
foreach ($count_by_date as $date_string => $count) {
    $month_index = (int) date('n', strtotime($date_string));
    if (isset($monthly_totals[$month_index])) {
        $monthly_totals[$month_index] += (int) $count;
    }
}

$active_day_count = count(array_filter($count_by_date, static function($count) {
    return (int) $count > 0;
}));
$busiest_month_index = 0;
$busiest_month_total = 0;
foreach ($monthly_totals as $month_index => $month_total) {
    if ((int) $month_total > $busiest_month_total) {
        $busiest_month_index = (int) $month_index;
        $busiest_month_total = (int) $month_total;
    }
}
$busiest_month_label = $busiest_month_total > 0 ? ($month_names[$busiest_month_index - 1] ?? '') : '';
$top_category_label = __('Keine Daten', 'feuer-einsatzberichte');
$top_category_total = 0;
if (!empty($categories)) {
    foreach ($categories as $category_entry) {
        if ((int) $category_entry->anzahl > $top_category_total) {
            $top_category_total = (int) $category_entry->anzahl;
            $top_category_label = (string) $category_entry->kategorie_name;
        }
    }
}

$statistics_organization_name = trim((string) get_option('feu_einsatz_photo_watermark_text', get_bloginfo('name')));
if ('' === $statistics_organization_name) {
    $statistics_organization_name = get_bloginfo('name');
}
$statistics_logo_id = absint(get_option('feu_einsatz_area_station_logo_id', 0));
if (!$statistics_logo_id) {
    $statistics_logo_id = absint(get_option('feu_einsatz_social_share_logo_id', 0));
}
$statistics_logo_url = $statistics_logo_id > 0 ? (string) wp_get_attachment_image_url($statistics_logo_id, 'large') : '';
$statistics_station_feature = FEU_Einsatz_Template_Helpers::get_station_feature_from_settings();

$category_total_count = 0;
$category_visual_rows = [];
$category_color_palette = ['#0f6cbd', '#e05a33', '#0f9f6e', '#8b5cf6', '#d97706', '#db2777', '#0891b2', '#65a30d', '#c2410c', '#475569'];
$category_color_usage = [];
foreach ((array) $categories as $category_entry) {
    $category_total_count += isset($category_entry->anzahl) ? (int) $category_entry->anzahl : 0;
}

foreach ((array) $categories as $category_index => $category_entry) {
    $category_count = isset($category_entry->anzahl) ? (int) $category_entry->anzahl : 0;
    $category_percent = $category_total_count > 0 ? round(($category_count / $category_total_count) * 100, 1) : 0;
    $configured_color = sanitize_hex_color((string) ($category_entry->farbe ?? ''));
    $configured_color = $configured_color ? strtolower($configured_color) : '';
    $generic_colors = ['#0a4b78', '#0073aa'];

    // Default colours used by older category records make every doughnut
    // segment look identical. Preserve a consciously chosen unique colour,
    // otherwise assign a stable, high-contrast palette colour for this view.
    if ('' === $configured_color || in_array($configured_color, $generic_colors, true) || isset($category_color_usage[$configured_color])) {
        $configured_color = $category_color_palette[$category_index % count($category_color_palette)];
    }
    $category_color_usage[$configured_color] = true;

    $category_visual_rows[] = [
        'name' => isset($category_entry->kategorie_name) ? (string) $category_entry->kategorie_name : __('Ohne Einsatzstichwort', 'feuer-einsatzberichte'),
        'count' => $category_count,
        'percent' => $category_percent,
        'color' => $configured_color,
    ];
}

$participant_ranking_max = !empty($participants)
    ? max(array_map(static function($participant) {
        return isset($participant->gesamt_einsaetze) ? (int) $participant->gesamt_einsaetze : 0;
    }, $participants))
    : 0;

$activity_map_svg = '';

if (!empty($activity_map_points)) {
    $activity_map_distance = static function(array $point_a, array $point_b) {
        $earth_radius = 6371000;
        $delta_lat = deg2rad((float) $point_b['latitude'] - (float) $point_a['latitude']);
        $delta_lng = deg2rad((float) $point_b['longitude'] - (float) $point_a['longitude']);
        $lat1 = deg2rad((float) $point_a['latitude']);
        $lat2 = deg2rad((float) $point_b['latitude']);
        $distance = sin($delta_lat / 2) * sin($delta_lat / 2)
            + cos($lat1) * cos($lat2) * sin($delta_lng / 2) * sin($delta_lng / 2);

        return $earth_radius * 2 * atan2(sqrt($distance), sqrt(1 - $distance));
    };

    $activity_map_clusters = [];

    foreach ($activity_map_points as $activity_point) {
        if (
            !isset($activity_point['latitude'], $activity_point['longitude'])
            || !is_numeric($activity_point['latitude'])
            || !is_numeric($activity_point['longitude'])
        ) {
            continue;
        }

        $matched_cluster_index = null;

        foreach ($activity_map_clusters as $cluster_index => $cluster) {
            if ($activity_map_distance($cluster['center'], $activity_point) <= 350) {
                $matched_cluster_index = $cluster_index;
                break;
            }
        }

        if (null === $matched_cluster_index) {
            $activity_map_clusters[] = [
                'center' => [
                    'latitude' => (float) $activity_point['latitude'],
                    'longitude' => (float) $activity_point['longitude'],
                ],
                'count' => 1,
                'points' => [$activity_point],
            ];
            continue;
        }

        $activity_map_clusters[$matched_cluster_index]['points'][] = $activity_point;
        $activity_map_clusters[$matched_cluster_index]['count'] += 1;

        $lat_sum = 0.0;
        $lng_sum = 0.0;

        foreach ($activity_map_clusters[$matched_cluster_index]['points'] as $cluster_point) {
            $lat_sum += (float) $cluster_point['latitude'];
            $lng_sum += (float) $cluster_point['longitude'];
        }

        $point_count = count($activity_map_clusters[$matched_cluster_index]['points']);

        $activity_map_clusters[$matched_cluster_index]['center']['latitude'] = $lat_sum / $point_count;
        $activity_map_clusters[$matched_cluster_index]['center']['longitude'] = $lng_sum / $point_count;
    }

    if (!empty($activity_map_clusters)) {
        $cluster_latitudes = array_map(static function($cluster) {
            return (float) $cluster['center']['latitude'];
        }, $activity_map_clusters);
        $cluster_longitudes = array_map(static function($cluster) {
            return (float) $cluster['center']['longitude'];
        }, $activity_map_clusters);
        $min_lat = min($cluster_latitudes);
        $max_lat = max($cluster_latitudes);
        $min_lng = min($cluster_longitudes);
        $max_lng = max($cluster_longitudes);
        $lat_range = max($max_lat - $min_lat, 0.01);
        $lng_range = max($max_lng - $min_lng, 0.01);
        $max_cluster_count = max(array_map(static function($cluster) {
            return (int) $cluster['count'];
        }, $activity_map_clusters));

        $activity_map_primary_label = static function(array $cluster) {
            $labels = [];

            foreach ($cluster['points'] as $point) {
                $label = '';

                if (!empty($point['street'])) {
                    $label = sanitize_text_field((string) $point['street']);
                } elseif (!empty($point['city'])) {
                    $label = sanitize_text_field((string) $point['city']);
                }

                if ('' === $label) {
                    $label = 'Aktivitaetszone';
                }

                if (!isset($labels[$label])) {
                    $labels[$label] = 0;
                }

                $labels[$label]++;
            }

            arsort($labels);

            return key($labels) ?: 'Aktivitaetszone';
        };

        ob_start();
        ?>
        <svg class="feu-einsatz-activity-map-svg" viewBox="0 0 1600 920" role="img" aria-labelledby="ebActivityMapTitle ebActivityMapDesc" preserveAspectRatio="xMidYMid meet">
            <title id="ebActivityMapTitle"><?php echo esc_html(sprintf(__('Aktivitätskarte %s', 'feuer-einsatzberichte'), $jahr)); ?></title>
            <desc id="ebActivityMapDesc"><?php echo esc_html__('Visualisierung der Aktivitaetszonen aus gespeicherten Einsatzkoordinaten.', 'feuer-einsatzberichte'); ?></desc>
            <defs>
                <linearGradient id="ebActivityGradient" x1="0%" y1="0%" x2="100%" y2="100%">
                    <stop offset="0%" stop-color="#f8fbff"></stop>
                    <stop offset="100%" stop-color="#edf4fb"></stop>
                </linearGradient>
            </defs>
            <rect width="1600" height="920" fill="url(#ebActivityGradient)"></rect>
            <rect x="72" y="170" width="1456" height="620" rx="28" fill="#ffffff" stroke="#cbd5e1" stroke-width="3"></rect>
            <text x="72" y="84" fill="#0f172a" font-size="44" font-family="Arial, sans-serif" font-weight="700">Aktivitätskarte</text>
            <text x="72" y="122" fill="#475569" font-size="24" font-family="Arial, sans-serif">Zonen mit hoechster Einsatzdichte im Jahr <?php echo esc_html($jahr); ?></text>
            <?php for ($grid_x = 0; $grid_x <= 5; $grid_x++) : ?>
                <?php $line_x = 72 + ((1456 / 5) * $grid_x); ?>
                <line x1="<?php echo esc_attr(number_format($line_x, 2, '.', '')); ?>" y1="170" x2="<?php echo esc_attr(number_format($line_x, 2, '.', '')); ?>" y2="790" stroke="rgba(148,163,184,0.22)" stroke-width="1"></line>
            <?php endfor; ?>
            <?php for ($grid_y = 0; $grid_y <= 4; $grid_y++) : ?>
                <?php $line_y = 170 + ((620 / 4) * $grid_y); ?>
                <line x1="72" y1="<?php echo esc_attr(number_format($line_y, 2, '.', '')); ?>" x2="1528" y2="<?php echo esc_attr(number_format($line_y, 2, '.', '')); ?>" stroke="rgba(148,163,184,0.22)" stroke-width="1"></line>
            <?php endfor; ?>
            <?php foreach ($activity_map_clusters as $cluster) : ?>
                <?php
                $relative_x = ((float) $cluster['center']['longitude'] - $min_lng) / $lng_range;
                $relative_y = ((float) $cluster['center']['latitude'] - $min_lat) / $lat_range;
                $x = 72 + 70 + ($relative_x * (1456 - 140));
                $y = 170 + 620 - 70 - ($relative_y * (620 - 140));
                $intensity = $max_cluster_count > 0 ? ((int) $cluster['count'] / $max_cluster_count) : 0;
                $radius = 26 + ((int) $cluster['count'] * 10);
                $fill = $intensity > 0.66 ? 'rgba(197,48,48,0.30)' : ($intensity > 0.33 ? 'rgba(214,158,46,0.30)' : 'rgba(10,75,120,0.30)');
                $stroke = $intensity > 0.66 ? '#c53030' : ($intensity > 0.33 ? '#d69e2e' : '#0a4b78');
                $label = wp_html_excerpt($activity_map_primary_label($cluster), 26, '...');
                $city_label = !empty($cluster['points'][0]['city'])
                    ? wp_html_excerpt(sanitize_text_field((string) $cluster['points'][0]['city']), 22, '...')
                    : '';
                ?>
                <circle cx="<?php echo esc_attr(number_format($x, 2, '.', '')); ?>" cy="<?php echo esc_attr(number_format($y, 2, '.', '')); ?>" r="<?php echo esc_attr((string) $radius); ?>" fill="<?php echo esc_attr($fill); ?>" stroke="<?php echo esc_attr($stroke); ?>" stroke-width="5"></circle>
                <circle cx="<?php echo esc_attr(number_format($x, 2, '.', '')); ?>" cy="<?php echo esc_attr(number_format($y, 2, '.', '')); ?>" r="<?php echo esc_attr(number_format(max(8, $radius * 0.22), 2, '.', '')); ?>" fill="#ffffff"></circle>
                <text x="<?php echo esc_attr(number_format($x, 2, '.', '')); ?>" y="<?php echo esc_attr(number_format($y + 8, 2, '.', '')); ?>" fill="#0f172a" font-size="24" font-family="Arial, sans-serif" font-weight="700" text-anchor="middle"><?php echo esc_html((string) $cluster['count']); ?></text>
                <text x="<?php echo esc_attr(number_format($x + $radius + 16, 2, '.', '')); ?>" y="<?php echo esc_attr(number_format($y - 4, 2, '.', '')); ?>" fill="#0f172a" font-size="20" font-family="Arial, sans-serif" font-weight="600"><?php echo esc_html($label); ?></text>
                <?php if ('' !== $city_label) : ?>
                    <text x="<?php echo esc_attr(number_format($x + $radius + 16, 2, '.', '')); ?>" y="<?php echo esc_attr(number_format($y + 24, 2, '.', '')); ?>" fill="#64748b" font-size="18" font-family="Arial, sans-serif"><?php echo esc_html($city_label); ?></text>
                <?php endif; ?>
            <?php endforeach; ?>
            <text x="72" y="872" fill="#334155" font-size="20" font-family="Arial, sans-serif">Quelle: Einsatzkoordinaten aus den gespeicherten Einsatzberichten</text>
        </svg>
        <?php
        $activity_map_svg = (string) ob_get_clean();
    }
}

if (!function_exists('feu_einsatz_render_statistics_presentation')) {
    function feu_einsatz_render_statistics_presentation(array $args) {
        $presentation_settings = is_array($args['presentation_settings'] ?? null) ? $args['presentation_settings'] : [];
        $is_presentation_enabled = static function($key) use ($presentation_settings) {
            return in_array((string) $key, $presentation_settings, true);
        };
        $year = (int) ($args['year'] ?? date('Y'));
        $organization_name = trim((string) ($args['organization_name'] ?? ''));
        $logo_url = (string) ($args['logo_url'] ?? '');
        $logo_size = max(20, min(140, (int) ($args['logo_size'] ?? 72)));
        $background_url = (string) ($args['background_url'] ?? '');
        $background_opacity = max(0, min(100, (int) ($args['background_opacity'] ?? 28))) / 100;
        $background_darkness = max(0, min(100, (int) ($args['background_darkness'] ?? 18))) / 100;
        $background_pages = is_array($args['background_pages'] ?? null) ? $args['background_pages'] : [];
        $total_stats = is_array($args['total_stats'] ?? null) ? $args['total_stats'] : [];
        $category_rows = is_array($args['category_rows'] ?? null) ? $args['category_rows'] : [];
        $top_weekdays = is_array($args['top_weekdays'] ?? null) ? $args['top_weekdays'] : [];
        $peak_days = is_array($args['peak_days'] ?? null) ? $args['peak_days'] : [];
        $monthly_totals = is_array($args['monthly_totals'] ?? null) ? $args['monthly_totals'] : [];
        $month_names = is_array($args['month_names'] ?? null) ? $args['month_names'] : [];
        $participants = is_array($args['participants'] ?? null) ? $args['participants'] : [];
        $custom_pages = is_array($args['custom_pages'] ?? null) ? $args['custom_pages'] : [];
        $activity_map_svg = (string) ($args['activity_map_svg'] ?? '');
        $station_feature = is_array($args['station_feature'] ?? null) ? $args['station_feature'] : [];
        $top_category_label = (string) ($args['top_category_label'] ?? __('Keine Daten', 'feuer-einsatzberichte'));
        $busiest_month_label = (string) ($args['busiest_month_label'] ?? '');
        $total_calls = (int) ($total_stats['total_einsaetze'] ?? 0);
        $participant_count = count($participants);
        $top_three = array_slice($participants, 0, 3);
        $minimum_participation = max(0, min(100, (int) ($args['minimum_participation'] ?? 30)));
        $max_month_total = !empty($monthly_totals) ? max(array_map('intval', $monthly_totals)) : 0;
        $top_months = [];
        foreach ($monthly_totals as $month_index => $month_total) {
            if ((int) $month_total <= 0) {
                continue;
            }
            $top_months[] = [
                'label' => (string) ($month_names[$month_index - 1] ?? ''),
                'count' => (int) $month_total,
            ];
        }
        usort($top_months, static function($a, $b) {
            return (int) $b['count'] <=> (int) $a['count'];
        });
        $top_months = array_slice($top_months, 0, 3);
        $generated_label = sprintf(
            /* translators: 1: year, 2: time */
            __('Live-Daten %1$s · aktualisiert %2$s', 'feuer-einsatzberichte'),
            (string) $year,
            date_i18n('H:i')
        );
        $slide_number = 0;
        $render_slide_background = static function($page_key) use ($background_url, $background_opacity, $background_darkness, $background_pages) {
            if ('' === $background_url || !in_array((string) $page_key, $background_pages, true)) {
                return;
            }
            ?>
            <div class="feu-einsatz-presentation-slide-background" aria-hidden="true">
                <span style="background-image: url('<?php echo esc_url($background_url); ?>'); opacity: <?php echo esc_attr(number_format($background_opacity, 2, '.', '')); ?>;"></span>
                <i style="opacity: <?php echo esc_attr(number_format($background_darkness, 2, '.', '')); ?>;"></i>
            </div>
            <?php
        };
        ?>
        <div class="feu-einsatz-statistics-presentation-deck" id="feu-einsatz-statistics-presentation-deck" hidden aria-modal="true" role="dialog" aria-label="<?php esc_attr_e('Statistik-Präsentation', 'feuer-einsatzberichte'); ?>" style="--feu-presentation-logo-size: <?php echo esc_attr((string) $logo_size); ?>%;">
            <div class="feu-einsatz-presentation-live-badge">
                <span class="ti ti-activity"></span>
                <?php echo esc_html($generated_label); ?>
            </div>
            <div class="feu-einsatz-presentation-stage">
                <?php if ($is_presentation_enabled('welcome')): ?>
                <?php $slide_number++; ?>
                <section class="feu-einsatz-presentation-slide is-active" data-feu-presentation-slide="<?php echo esc_attr((string) $slide_number); ?>">
                    <?php $render_slide_background('welcome'); ?>
                    <div class="feu-einsatz-presentation-welcome">
                        <div class="feu-einsatz-presentation-welcome-copy">
                            <span><i class="ti ti-chart-infographic" aria-hidden="true"></i><?php esc_html_e('Willkommen bei den Statistiken', 'feuer-einsatzberichte'); ?></span>
                            <h2><?php echo esc_html($organization_name); ?></h2>
                            <strong><?php echo esc_html((string) $year); ?></strong>
                        </div>
                        <div class="feu-einsatz-presentation-welcome-logo">
                            <?php if ('' !== $logo_url): ?>
                                <img src="<?php echo esc_url($logo_url); ?>" alt="<?php echo esc_attr($organization_name); ?>">
                            <?php else: ?>
                                <span class="ti ti-shield-half-filled" aria-hidden="true"></span>
                            <?php endif; ?>
                        </div>
                    </div>
                </section>
                <?php endif; ?>

                <?php if ($is_presentation_enabled('overview')): ?>
                <?php $slide_number++; ?>
                <section class="feu-einsatz-presentation-slide<?php echo 1 === $slide_number ? ' is-active' : ''; ?>" data-feu-presentation-slide="<?php echo esc_attr((string) $slide_number); ?>">
                    <?php $render_slide_background('overview'); ?>
                    <h2><span class="ti ti-dashboard" aria-hidden="true"></span><?php esc_html_e('Übersicht', 'feuer-einsatzberichte'); ?></h2>
                    <div class="feu-einsatz-presentation-kpis">
                        <div><span><?php esc_html_e('Einsätze', 'feuer-einsatzberichte'); ?></span><strong><?php echo esc_html((string) $total_calls); ?></strong></div>
                        <div class="feu-einsatz-presentation-list-kpi">
                            <span><?php esc_html_e('Stärkster Monat', 'feuer-einsatzberichte'); ?></span>
                            <?php if (!$top_months) : ?>
                                <p><?php esc_html_e('Keine Einsätze im gewählten Jahr.', 'feuer-einsatzberichte'); ?></p>
                            <?php endif; ?>
                            <?php foreach ($top_months as $top_month): ?>
                                <p><strong><?php echo esc_html($top_month['label'] ?: '-'); ?></strong><em><?php echo esc_html(sprintf(_n('mit %d Einsatz', 'mit %d Einsätzen', (int) $top_month['count'], 'feuer-einsatzberichte'), (int) $top_month['count'])); ?></em></p>
                            <?php endforeach; ?>
                        </div>
                        <div><span><?php esc_html_e('Top-Einsatzstichwort', 'feuer-einsatzberichte'); ?></span><strong><?php echo esc_html($top_category_label); ?></strong></div>
                    </div>
                </section>
                <?php endif; ?>

                <?php if ($is_presentation_enabled('categories')): ?>
                <?php $slide_number++; ?>
                <section class="feu-einsatz-presentation-slide<?php echo 1 === $slide_number ? ' is-active' : ''; ?>" data-feu-presentation-slide="<?php echo esc_attr((string) $slide_number); ?>">
                    <?php $render_slide_background('categories'); ?>
                    <h2><span class="ti ti-category" aria-hidden="true"></span><?php esc_html_e('Einsatzstichworte', 'feuer-einsatzberichte'); ?></h2>
                    <div class="feu-einsatz-presentation-category-grid">
                        <?php foreach ($category_rows as $category_row): ?>
                            <div class="feu-einsatz-presentation-category-row" title="<?php echo esc_attr(sprintf(_n('%1$s: %2$d Einsatz (%3$s%%)', '%1$s: %2$d Einsätze (%3$s%%)', (int) $category_row['count'], 'feuer-einsatzberichte'), $category_row['name'], (int) $category_row['count'], number_format_i18n((float) $category_row['percent'], 1))); ?>" style="--feu-category-color: <?php echo esc_attr($category_row['color']); ?>; --feu-category-percent: <?php echo esc_attr(number_format((float) $category_row['percent'], 2, '.', '')); ?>%;">
                                <span><?php echo esc_html($category_row['name']); ?></span>
                                <div aria-hidden="true"><em></em></div>
                                <strong><?php echo esc_html((string) $category_row['count']); ?></strong>
                            </div>
                        <?php endforeach; ?>
                    </div>
                </section>
                <?php endif; ?>

                <?php if ($is_presentation_enabled('calendar')): ?>
                <?php $slide_number++; ?>
                <section class="feu-einsatz-presentation-slide<?php echo 1 === $slide_number ? ' is-active' : ''; ?>" data-feu-presentation-slide="<?php echo esc_attr((string) $slide_number); ?>">
                    <?php $render_slide_background('calendar'); ?>
                    <h2><span class="ti ti-calendar-stats" aria-hidden="true"></span><?php esc_html_e('Kalender', 'feuer-einsatzberichte'); ?></h2>
                    <div class="feu-einsatz-presentation-calendar-grid">
                        <div>
                            <h3><?php esc_html_e('Einsätze nach Wochentag', 'feuer-einsatzberichte'); ?></h3>
                            <?php foreach ($top_weekdays as $weekday): ?>
                                <p><span><?php echo esc_html((string) ($weekday['label'] ?? '')); ?></span><strong><?php echo esc_html((string) ($weekday['count'] ?? 0)); ?></strong></p>
                            <?php endforeach; ?>
                        </div>
                        <div>
                            <h3><?php esc_html_e('Stärkste Tage', 'feuer-einsatzberichte'); ?></h3>
                            <?php foreach ($peak_days as $peak_day): ?>
                                <p><span><?php echo esc_html((string) ($peak_day['date'] ?? '')); ?></span><strong><?php echo esc_html((string) ($peak_day['count'] ?? 0)); ?></strong></p>
                            <?php endforeach; ?>
                        </div>
                    </div>
                    <div class="feu-einsatz-presentation-months">
                        <?php foreach ($monthly_totals as $month_index => $month_total): ?>
                            <?php $month_percent = $max_month_total > 0 ? (((int) $month_total / $max_month_total) * 100) : 0; ?>
                            <?php $month_label = (string) ($month_names[$month_index - 1] ?? ''); ?>
                            <?php $month_short = 3 === $month_index ? 'Mär' : substr($month_label, 0, 3); ?>
                            <?php $month_tooltip = sprintf(_n('%1$s: %2$d Einsatz', '%1$s: %2$d Einsätze', (int) $month_total, 'feuer-einsatzberichte'), $month_label, (int) $month_total); ?>
                            <span title="<?php echo esc_attr($month_tooltip); ?>" data-feu-stat-tooltip="<?php echo esc_attr($month_tooltip); ?>" style="--feu-month-height: <?php echo esc_attr(number_format(max(6, $month_percent), 2, '.', '')); ?>%;"><b><?php echo esc_html((string) (int) $month_total); ?></b><em></em><strong><?php echo esc_html($month_short); ?></strong></span>
                        <?php endforeach; ?>
                    </div>
                </section>
                <?php endif; ?>

                <?php if ($is_presentation_enabled('activity_map')): ?>
                <?php $slide_number++; ?>
                <section class="feu-einsatz-presentation-slide<?php echo 1 === $slide_number ? ' is-active' : ''; ?>" data-feu-presentation-slide="<?php echo esc_attr((string) $slide_number); ?>" data-feu-presentation-kind="activity-map">
                    <?php $render_slide_background('activity_map'); ?>
                    <h2><span class="ti ti-map-2" aria-hidden="true"></span><?php esc_html_e('Aktivitätskarte', 'feuer-einsatzberichte'); ?></h2>
                    <div class="feu-einsatz-presentation-map feu-einsatz-presentation-map--live" id="feu-einsatz-presentation-activity-map">
                        <div class="feu-einsatz-presentation-activity-live-map" id="feu-einsatz-presentation-activity-live-map"></div>
                        <div class="feu-einsatz-presentation-map-fallback">
                            <?php echo $activity_map_svg; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
                        </div>
                    </div>
                </section>
                <?php endif; ?>

                <?php if ($is_presentation_enabled('participants')): ?>
                <?php $slide_number++; ?>
                <section class="feu-einsatz-presentation-slide<?php echo 1 === $slide_number ? ' is-active' : ''; ?>" data-feu-presentation-slide="<?php echo esc_attr((string) $slide_number); ?>" data-feu-presentation-kind="participants">
                    <?php $render_slide_background('participants'); ?>
                    <h2><span class="ti ti-users-group" aria-hidden="true"></span><?php echo esc_html(sprintf(__('Mannschaft · %d Mitglieder', 'feuer-einsatzberichte'), $participant_count)); ?></h2>
                    <div class="feu-einsatz-presentation-participant-summary">
                        <?php if (!empty($top_three)): ?>
                            <div class="feu-einsatz-presentation-winners feu-einsatz-presentation-podium">
                                <?php foreach ([1, 0, 2] as $winner_index): ?>
                                    <?php if (!isset($top_three[$winner_index])) { continue; } ?>
                                    <?php $participant = $top_three[$winner_index]; ?>
                                    <?php $rank = $winner_index + 1; ?>
                                    <?php $presentation_percent = FEU_Einsatz_Template_Helpers::participant_participation_percent($participant->gesamt_einsaetze, $total_calls); ?>
                                    <p class="feu-einsatz-presentation-podium-rank-<?php echo esc_attr((string) $rank); ?>">
                                        <span class="feu-einsatz-presentation-podium-head">
                                            <span class="feu-einsatz-presentation-podium-trophy"><i class="ti ti-trophy" aria-hidden="true"></i></span>
                                            <strong><?php echo esc_html(sprintf(__('%d. Platz', 'feuer-einsatzberichte'), $rank)); ?></strong>
                                        </span>
                                        <span class="feu-einsatz-presentation-participant-name"><?php echo esc_html(FEU_Einsatz_Template_Helpers::format_participant_name($participant->vorname, $participant->nachname)); ?></span>
                                        <small class="feu-einsatz-presentation-participation <?php echo FEU_Einsatz_Template_Helpers::participant_below_minimum($participant->gesamt_einsaetze, $total_calls, $minimum_participation) ? 'is-below-minimum' : ''; ?>">
                                            <span class="feu-einsatz-presentation-participation-value"><?php echo esc_html(number_format_i18n($presentation_percent, 1)); ?> %</span>
                                            <span class="feu-einsatz-presentation-participation-context"><?php echo esc_html(sprintf(__('%1$d / %2$d Einsätze', 'feuer-einsatzberichte'), (int) $participant->gesamt_einsaetze, $total_calls)); ?></span>
                                        </small>
                                    </p>
                                <?php endforeach; ?>
                            </div>
                        <?php endif; ?>
                    </div>
                    <?php if (count($participants) > 3): ?>
                        <div class="feu-einsatz-presentation-participant-list-block">
                            <div class="feu-einsatz-presentation-participant-list-head">
                                <h3><?php esc_html_e('Weitere Platzierungen', 'feuer-einsatzberichte'); ?></h3>
                                <span><?php echo esc_html(sprintf(_n('%d Mitglied', '%d Mitglieder', count($participants) - 3, 'feuer-einsatzberichte'), count($participants) - 3)); ?></span>
                            </div>
                            <div class="feu-einsatz-presentation-participant-list">
                                <?php foreach (array_slice($participants, 3) as $participant_index => $participant): ?>
                                    <p>
                                        <span class="feu-einsatz-presentation-participant-rank"><?php echo esc_html((string) ($participant_index + 4)); ?></span>
                                        <span class="feu-einsatz-presentation-participant-name"><?php echo esc_html(FEU_Einsatz_Template_Helpers::format_participant_name($participant->vorname, $participant->nachname)); ?></span>
                                        <?php $presentation_percent = FEU_Einsatz_Template_Helpers::participant_participation_percent($participant->gesamt_einsaetze, $total_calls); ?>
                                        <small class="feu-einsatz-presentation-participation <?php echo FEU_Einsatz_Template_Helpers::participant_below_minimum($participant->gesamt_einsaetze, $total_calls, $minimum_participation) ? 'is-below-minimum' : ''; ?>">
                                            <span class="feu-einsatz-presentation-participation-context"><?php echo esc_html(sprintf(__('%1$d / %2$d', 'feuer-einsatzberichte'), (int) $participant->gesamt_einsaetze, $total_calls)); ?></span>
                                            <span class="feu-einsatz-presentation-participation-value"><?php echo esc_html(number_format_i18n($presentation_percent, 1)); ?> %</span>
                                        </small>
                                    </p>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endif; ?>
                </section>
                <?php endif; ?>

                <?php foreach ($custom_pages as $custom_page_index => $custom_page): ?>
                    <?php if (empty($custom_page['enabled'])) { continue; } ?>
                    <?php $slide_number++; ?>
                    <?php $custom_page_key = 'custom_' . (string) $custom_page_index; ?>
                    <section class="feu-einsatz-presentation-slide<?php echo 1 === $slide_number ? ' is-active' : ''; ?>" data-feu-presentation-slide="<?php echo esc_attr((string) $slide_number); ?>">
                        <?php $render_slide_background($custom_page_key); ?>
                        <h2><span class="ti ti-file-text" aria-hidden="true"></span><?php echo esc_html((string) ($custom_page['title'] ?? __('Eigene Seite', 'feuer-einsatzberichte'))); ?></h2>
                        <?php if (!empty($custom_page['subtitle'])): ?>
                            <p class="feu-einsatz-presentation-subtitle"><?php echo esc_html((string) $custom_page['subtitle']); ?></p>
                        <?php endif; ?>
                        <div class="feu-einsatz-presentation-custom-content">
                            <?php echo wp_kses_post((string) ($custom_page['content'] ?? '')); ?>
                        </div>
                    </section>
                <?php endforeach; ?>
            </div>
            <div class="feu-einsatz-presentation-controls">
                <button type="button" class="button" data-feu-presentation-prev><?php esc_html_e('Zurück', 'feuer-einsatzberichte'); ?></button>
                <span><strong data-feu-presentation-current>1</strong> / <em data-feu-presentation-total><?php echo esc_html((string) max(1, $slide_number)); ?></em></span>
                <button type="button" class="button button-primary" data-feu-presentation-next><?php esc_html_e('Weiter', 'feuer-einsatzberichte'); ?></button>
                <button type="button" class="button" data-feu-presentation-close><?php esc_html_e('Schließen', 'feuer-einsatzberichte'); ?></button>
            </div>
        </div>
        <?php
    }
}
?>

<div class="wrap feu-einsatz-statistics feu-admin-page">
    <div class="feu-admin-page-header">
        <div class="feu-admin-page-heading">
            <h1><?php echo esc_html(sprintf(__('Statistiken %s', 'feuer-einsatzberichte'), $jahr)); ?></h1>
        </div>
        <div class="feu-admin-page-actions">
            <button type="button" class="button button-secondary" id="feu-einsatz-statistics-presentation-toggle">
                <span class="ti ti-presentation"></span>
                <?php esc_html_e('Präsentation', 'feuer-einsatzberichte'); ?>
            </button>
            <button type="button" class="button button-primary" id="feu-einsatz-export-statistics-pdf">
                <span class="ti ti-file-download"></span>
                <?php esc_html_e('PDF herunterladen', 'feuer-einsatzberichte'); ?>
            </button>
        </div>
    </div>

    <?php if (!empty($participant_stats_notice)): ?>
        <div class="notice notice-<?php echo esc_attr($participant_stats_notice['type']); ?> is-dismissible">
            <p><?php echo esc_html($participant_stats_notice['message']); ?></p>
        </div>
    <?php endif; ?>

    <?php if (!empty($presentation_settings_notice)): ?>
        <div class="notice notice-<?php echo esc_attr($presentation_settings_notice['type']); ?> is-dismissible">
            <p><?php echo esc_html($presentation_settings_notice['message']); ?></p>
        </div>
    <?php endif; ?>

    <form method="post" action="" class="feu-einsatz-statistics-toolbar" id="feu-einsatz-statistics-toolbar">
        <div class="feu-einsatz-toolbar-field">
            <label for="jahr-select"><?php esc_html_e('Jahr:', 'feuer-einsatzberichte'); ?></label>
            <select name="jahr" id="jahr-select">
                <?php foreach ($jahre as $j): ?>
                    <option value="<?php echo esc_attr($j); ?>" <?php selected($j, $jahr); ?>><?php echo esc_html($j); ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <input type="hidden" name="feu_einsatz_stats_tab" value="<?php echo esc_attr($active_tab); ?>" class="feu-einsatz-stats-tab-input">
        <input type="submit" value="<?php esc_attr_e('Aktualisieren', 'feuer-einsatzberichte'); ?>" class="button button-primary">
    </form>

    <div class="feu-einsatz-stats-tabs" role="tablist" aria-label="<?php esc_attr_e('Statistikbereiche', 'feuer-einsatzberichte'); ?>">
        <button type="button" class="button feu-einsatz-stats-tab <?php echo 'overview' === $active_tab ? 'is-active' : ''; ?>" data-target="overview" id="feu-einsatz-stats-tab-overview" role="tab" aria-controls="feu-einsatz-stats-panel-overview" aria-selected="<?php echo 'overview' === $active_tab ? 'true' : 'false'; ?>"><?php esc_html_e('Übersicht', 'feuer-einsatzberichte'); ?></button>
        <button type="button" class="button feu-einsatz-stats-tab <?php echo 'categories' === $active_tab ? 'is-active' : ''; ?>" data-target="categories" id="feu-einsatz-stats-tab-categories" role="tab" aria-controls="feu-einsatz-stats-panel-categories" aria-selected="<?php echo 'categories' === $active_tab ? 'true' : 'false'; ?>"><?php esc_html_e('Einsätze nach Einsatzstichwort', 'feuer-einsatzberichte'); ?></button>
        <button type="button" class="button feu-einsatz-stats-tab <?php echo 'social-report' === $active_tab ? 'is-active' : ''; ?>" data-target="social-report" id="feu-einsatz-stats-tab-social-report" role="tab" aria-controls="feu-einsatz-stats-panel-social-report" aria-selected="<?php echo 'social-report' === $active_tab ? 'true' : 'false'; ?>">
            <span class="ti ti-brand-instagram" aria-hidden="true"></span>
            <?php esc_html_e('Social-Media-Bericht', 'feuer-einsatzberichte'); ?>
        </button>
        <button type="button" class="button feu-einsatz-stats-tab <?php echo 'calendar' === $active_tab ? 'is-active' : ''; ?>" data-target="calendar" id="feu-einsatz-stats-tab-calendar" role="tab" aria-controls="feu-einsatz-stats-panel-calendar" aria-selected="<?php echo 'calendar' === $active_tab ? 'true' : 'false'; ?>"><?php esc_html_e('Kalender', 'feuer-einsatzberichte'); ?></button>
        <button type="button" class="button feu-einsatz-stats-tab <?php echo 'activity-map' === $active_tab ? 'is-active' : ''; ?>" data-target="activity-map" id="feu-einsatz-stats-tab-activity-map" role="tab" aria-controls="feu-einsatz-stats-panel-activity-map" aria-selected="<?php echo 'activity-map' === $active_tab ? 'true' : 'false'; ?>"><?php esc_html_e('Aktivitätskarte', 'feuer-einsatzberichte'); ?></button>
        <button type="button" class="button feu-einsatz-stats-tab <?php echo 'participants' === $active_tab ? 'is-active' : ''; ?>" data-target="participants" id="feu-einsatz-stats-tab-participants" role="tab" aria-controls="feu-einsatz-stats-panel-participants" aria-selected="<?php echo 'participants' === $active_tab ? 'true' : 'false'; ?>">
            <?php esc_html_e('Mannschaft-Ranking', 'feuer-einsatzberichte'); ?>
        </button>
        <button type="button" class="button feu-einsatz-stats-tab <?php echo 'presentation-settings' === $active_tab ? 'is-active' : ''; ?>" data-target="presentation-settings" id="feu-einsatz-stats-tab-presentation-settings" role="tab" aria-controls="feu-einsatz-stats-panel-presentation-settings" aria-selected="<?php echo 'presentation-settings' === $active_tab ? 'true' : 'false'; ?>">
            <span class="ti ti-slideshow"></span>
            <?php esc_html_e('Präsentation einstellen', 'feuer-einsatzberichte'); ?>
        </button>
    </div>

    <section class="feu-einsatz-stats-panel <?php echo 'overview' === $active_tab ? 'is-active' : ''; ?>" data-panel="overview" id="feu-einsatz-stats-panel-overview" role="tabpanel" aria-labelledby="feu-einsatz-stats-tab-overview">
    <div class="stats-cards feu-einsatz-stat-visual-grid" id="feu-einsatz-statistics-summary-cards">
        <div class="stat-card feu-einsatz-stat-visual-card is-primary" style="--feu-stat-progress: <?php echo esc_attr((string) min(100, max(0, (int) ($total['total_einsaetze'] ?? 0)))); ?>%;">
            <div class="feu-einsatz-stat-card-top">
                <span class="feu-einsatz-stat-icon ti ti-flame"></span>
                <span class="stat-label"><?php esc_html_e('Einsätze', 'feuer-einsatzberichte'); ?></span>
            </div>
            <div class="stat-value" data-feu-count-up="<?php echo esc_attr((string) (int) ($total['total_einsaetze'] ?? 0)); ?>"><?php echo esc_html($total['total_einsaetze']); ?></div>
            <span class="feu-einsatz-stat-scope"><?php echo esc_html(sprintf(__('Ausgewähltes Jahr: %d', 'feuer-einsatzberichte'), $jahr)); ?></span>
            <div class="feu-einsatz-stat-meter" aria-hidden="true"><span></span></div>
        </div>
        <div class="stat-card feu-einsatz-stat-visual-card is-people" style="--feu-stat-progress: <?php echo esc_attr((string) min(100, max(0, (int) ($total['total_teilnehmer_alle'] ?? 0)))); ?>%;" title="<?php esc_attr_e('Aktuelle Mannschaftsprofile ohne archivierte, gelöschte oder bereits zusammengeführte Dubletten.', 'feuer-einsatzberichte'); ?>">
            <div class="feu-einsatz-stat-card-top">
                <span class="feu-einsatz-stat-icon ti ti-users"></span>
                <span class="stat-label"><?php esc_html_e('Mitglieder gesamt', 'feuer-einsatzberichte'); ?></span>
            </div>
            <div class="stat-value" data-feu-count-up="<?php echo esc_attr((string) (int) ($total['total_teilnehmer_alle'] ?? 0)); ?>"><?php echo esc_html((string) (int) ($total['total_teilnehmer_alle'] ?? 0)); ?></div>
            <span class="feu-einsatz-stat-scope"><?php esc_html_e('Aktiver Mannschaftsbestand', 'feuer-einsatzberichte'); ?></span>
            <div class="feu-einsatz-stat-meter" aria-hidden="true"><span></span></div>
        </div>
        <div class="stat-card feu-einsatz-stat-visual-card is-average" style="--feu-stat-progress: <?php echo esc_attr((string) min(100, max(0, ((float) ($total['avg_teilnehmer'] ?? 0)) * 10))); ?>%;">
            <div class="feu-einsatz-stat-card-top">
                <span class="feu-einsatz-stat-icon ti ti-chart-arcs"></span>
                <span class="stat-label"><?php esc_html_e('Durchschnitt pro Einsatz', 'feuer-einsatzberichte'); ?></span>
            </div>
            <div class="stat-value" data-feu-count-up="<?php echo esc_attr((string) (float) ($total['avg_teilnehmer'] ?? 0)); ?>" data-feu-count-decimals="1"><?php echo esc_html($total['avg_teilnehmer']); ?></div>
            <span class="feu-einsatz-stat-scope"><?php echo esc_html(sprintf(__('Ausgewähltes Jahr: %d', 'feuer-einsatzberichte'), $jahr)); ?></span>
            <div class="feu-einsatz-stat-meter" aria-hidden="true"><span></span></div>
        </div>
        <div class="stat-card feu-einsatz-stat-visual-card is-days" style="--feu-stat-progress: <?php echo esc_attr((string) min(100, max(0, ($active_day_count / 366) * 100))); ?>%;">
            <div class="feu-einsatz-stat-card-top">
                <span class="feu-einsatz-stat-icon ti ti-calendar-stats"></span>
                <span class="stat-label"><?php esc_html_e('Einsatztage', 'feuer-einsatzberichte'); ?></span>
            </div>
            <div class="stat-value" data-feu-count-up="<?php echo esc_attr((string) $active_day_count); ?>"><?php echo esc_html($active_day_count); ?></div>
            <span class="feu-einsatz-stat-scope"><?php echo esc_html(sprintf(__('Ausgewähltes Jahr: %d', 'feuer-einsatzberichte'), $jahr)); ?></span>
            <div class="feu-einsatz-stat-meter" aria-hidden="true"><span></span></div>
        </div>
    </div>

    <?php if ($busiest_month_total > 0) : ?>
    <section class="feu-einsatz-command-visual" aria-label="<?php esc_attr_e('Operativer Statistiküberblick', 'feuer-einsatzberichte'); ?>">
        <div class="feu-einsatz-command-radar" aria-hidden="true">
            <span class="feu-einsatz-command-radar-ring"></span>
            <span class="feu-einsatz-command-radar-ring"></span>
            <span class="feu-einsatz-command-radar-ring"></span>
            <strong data-feu-count-up="<?php echo esc_attr((string) (int) ($total['total_einsaetze'] ?? 0)); ?>"><?php echo esc_html((int) ($total['total_einsaetze'] ?? 0)); ?></strong>
        </div>
        <div class="feu-einsatz-command-main">
            <h2><?php esc_html_e('Schwerpunkte im gewählten Jahr', 'feuer-einsatzberichte'); ?></h2>
            <div class="feu-einsatz-command-metrics">
                <span><strong><?php echo esc_html($busiest_month_label ?: '-'); ?></strong><?php esc_html_e('stärkster Monat', 'feuer-einsatzberichte'); ?></span>
                <span><strong><?php echo esc_html($top_category_label); ?></strong><?php esc_html_e('Top-Einsatzstichwort', 'feuer-einsatzberichte'); ?></span>
            </div>
        </div>
        <div class="feu-einsatz-command-months" aria-label="<?php esc_attr_e('Monatsverteilung', 'feuer-einsatzberichte'); ?>">
            <?php foreach ($monthly_totals as $month_index => $month_total): ?>
                <?php $month_height = $busiest_month_total > 0 ? max(8, ((int) $month_total / $busiest_month_total) * 100) : 8; ?>
                <span class="feu-einsatz-command-month" style="--feu-month-height: <?php echo esc_attr(number_format($month_height, 2, '.', '')); ?>%;" title="<?php echo esc_attr(($month_names[$month_index - 1] ?? '') . ': ' . (int) $month_total); ?>">
                    <span></span>
                    <em><?php echo esc_html(substr($month_names[$month_index - 1] ?? '', 0, 1)); ?></em>
                </span>
            <?php endforeach; ?>
        </div>
    </section>
    <?php else : ?>
        <p class="feu-admin-empty-state"><?php esc_html_e('Für das gewählte Jahr liegen keine Einsätze vor.', 'feuer-einsatzberichte'); ?></p>
    <?php endif; ?>

    <section class="feu-einsatz-admindek-visuals" aria-label="<?php esc_attr_e('Grafische Statistikübersicht', 'feuer-einsatzberichte'); ?>">
        <div class="feu-einsatz-admindek-card feu-einsatz-admindek-card--wide feu-einsatz-admindek-card--monthly">
            <div class="feu-einsatz-admindek-card-head">
                <div>
                    <span><i class="ti ti-chart-line"></i><?php esc_html_e('Monatsverlauf', 'feuer-einsatzberichte'); ?></span>
                    <h2><?php esc_html_e('Einsätze pro Monat', 'feuer-einsatzberichte'); ?></h2>
                </div>
                <strong><?php echo esc_html((string) (int) ($total['total_einsaetze'] ?? 0)); ?></strong>
            </div>
            <div class="feu-einsatz-admindek-chart-wrap">
                <canvas id="feu-einsatz-admindek-monthly-chart" height="120"></canvas>
            </div>
        </div>

        <div class="feu-einsatz-admindek-card feu-einsatz-admindek-card--categories">
            <div class="feu-einsatz-admindek-card-head">
                <div>
                    <span><i class="ti ti-chart-bar"></i><?php esc_html_e('Einsatzstichworte', 'feuer-einsatzberichte'); ?></span>
                    <h2><?php esc_html_e('Häufigste Stichworte', 'feuer-einsatzberichte'); ?></h2>
                </div>
            </div>
            <?php if (!empty($category_visual_rows)): ?>
                <div class="feu-einsatz-overview-category-list">
                    <?php foreach (array_slice($category_visual_rows, 0, 5) as $category_row): ?>
                        <div class="feu-einsatz-overview-category-row" style="--feu-category-color: <?php echo esc_attr($category_row['color']); ?>; --feu-category-percent: <?php echo esc_attr(number_format((float) $category_row['percent'], 2, '.', '')); ?>%;">
                            <div><span><?php echo esc_html($category_row['name']); ?></span><strong><?php echo esc_html((string) $category_row['count']); ?></strong></div>
                            <span class="feu-einsatz-overview-category-track" aria-hidden="true"><i></i></span>
                        </div>
                    <?php endforeach; ?>
                </div>
                <p class="feu-einsatz-overview-category-foot"><?php echo esc_html(sprintf(__('Insgesamt %d Einsätze · %d Stichworte', 'feuer-einsatzberichte'), $category_total_count, count($category_visual_rows))); ?></p>
            <?php else: ?>
                <p class="description"><?php esc_html_e('Keine Einsatzstichworte für dieses Jahr vorhanden.', 'feuer-einsatzberichte'); ?></p>
            <?php endif; ?>
        </div>

        <div class="feu-einsatz-admindek-card feu-einsatz-admindek-card--weekdays">
            <div class="feu-einsatz-admindek-card-head">
                <div>
                    <span><i class="ti ti-calendar-week"></i><?php esc_html_e('Wochentagsverteilung', 'feuer-einsatzberichte'); ?></span>
                    <h2><?php esc_html_e('Einsätze nach Wochentag', 'feuer-einsatzberichte'); ?></h2>
                </div>
            </div>
            <div class="feu-einsatz-admindek-progress-list">
                <?php $top_weekday_max = !empty($top_weekdays) ? max(array_map(static fn($entry) => (int) $entry['count'], $top_weekdays)) : 0; ?>
                <?php foreach ($top_weekdays as $weekday_entry): ?>
                    <?php $weekday_percent = $top_weekday_max > 0 ? (((int) $weekday_entry['count'] / $top_weekday_max) * 100) : 0; ?>
                    <div class="feu-einsatz-admindek-progress-row" title="<?php echo esc_attr(sprintf(_n('%1$s: %2$d Einsatz', '%1$s: %2$d Einsätze', (int) $weekday_entry['count'], 'feuer-einsatzberichte'), (string) $weekday_entry['label'], (int) $weekday_entry['count'])); ?>">
                        <p><span><?php echo esc_html((string) $weekday_entry['label']); ?></span><strong><?php echo esc_html((string) (int) $weekday_entry['count']); ?></strong></p>
                        <em><i style="width: <?php echo esc_attr(number_format(max(4, $weekday_percent), 2, '.', '')); ?>%;"></i></em>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>

        <div class="feu-einsatz-admindek-card feu-einsatz-admindek-card--peak-days">
            <div class="feu-einsatz-admindek-card-head">
                <div>
                    <span><i class="ti ti-calendar-star"></i><?php esc_html_e('Spitzen-Tage', 'feuer-einsatzberichte'); ?></span>
                    <h2><?php esc_html_e('Höchste Tageswerte', 'feuer-einsatzberichte'); ?></h2>
                </div>
            </div>
            <div class="feu-einsatz-admindek-progress-list">
                <?php $peak_day_max = !empty($peak_days) ? max(array_map(static fn($entry) => (int) $entry['count'], $peak_days)) : 0; ?>
                <?php foreach (array_slice($peak_days, 0, 4) as $peak_day): ?>
                    <?php $peak_percent = $peak_day_max > 0 ? (((int) $peak_day['count'] / $peak_day_max) * 100) : 0; ?>
                    <div class="feu-einsatz-admindek-progress-row" title="<?php echo esc_attr(sprintf(_n('%1$s: %2$d Einsatz', '%1$s: %2$d Einsätze', (int) $peak_day['count'], 'feuer-einsatzberichte'), (string) $peak_day['date'], (int) $peak_day['count'])); ?>">
                        <p><span><?php echo esc_html((string) $peak_day['date']); ?></span><strong><?php echo esc_html((string) (int) $peak_day['count']); ?></strong></p>
                        <em><i style="width: <?php echo esc_attr(number_format(max(4, $peak_percent), 2, '.', '')); ?>%;"></i></em>
                    </div>
                <?php endforeach; ?>
            </div>
        </div>
    </section>

    </section>

    <section class="feu-einsatz-stats-panel <?php echo 'presentation-settings' === $active_tab ? 'is-active' : ''; ?>" data-panel="presentation-settings" id="feu-einsatz-stats-panel-presentation-settings" role="tabpanel" aria-labelledby="feu-einsatz-stats-tab-presentation-settings">
        <form method="post" action="" class="feu-einsatz-presentation-settings-panel">
            <?php wp_nonce_field('feu_einsatz_statistics_presentation_settings', 'feu_einsatz_statistics_presentation_settings_nonce'); ?>
            <input type="hidden" name="feu_einsatz_presentation_settings_action" value="save" data-feu-presentation-settings-action>
            <input type="hidden" name="jahr" value="<?php echo esc_attr((string) $jahr); ?>">
            <input type="hidden" name="feu_einsatz_stats_tab" value="presentation-settings" class="feu-einsatz-stats-tab-input">
            <div class="feu-einsatz-presentation-settings-head">
                <span class="ti ti-slideshow"></span>
                <div>
                    <h2><?php esc_html_e('Präsentation einstellen', 'feuer-einsatzberichte'); ?></h2>
                    <p><?php esc_html_e('Steuern Sie die Präsentation nach Seiten, aktivieren Sie einzelne Seiten und erstellen Sie eigene Seiten mit Editor.', 'feuer-einsatzberichte'); ?></p>
                </div>
            </div>
            <div class="feu-einsatz-presentation-page-settings">
                <?php foreach ($presentation_setting_options as $setting_key => $setting_config): ?>
                    <article class="feu-einsatz-presentation-page-card">
                        <div class="feu-einsatz-presentation-page-number"><?php echo esc_html((string) $setting_config['page']); ?></div>
                        <div>
                            <h3><?php echo esc_html($setting_config['title']); ?></h3>
                            <p><?php echo esc_html(implode(' · ', (array) $setting_config['blocks'])); ?></p>
                        </div>
                        <label class="feu-einsatz-presentation-setting-toggle">
                            <input type="checkbox" name="feu_einsatz_presentation_sections[]" value="<?php echo esc_attr($setting_key); ?>" <?php checked(in_array($setting_key, $presentation_enabled_settings, true)); ?>>
                            <span class="ti ti-check"></span>
                            <strong><?php esc_html_e('Anzeigen', 'feuer-einsatzberichte'); ?></strong>
                        </label>
                        <label class="feu-einsatz-presentation-setting-toggle">
                            <input type="checkbox" name="feu_einsatz_presentation_background_pages[]" value="<?php echo esc_attr($setting_key); ?>" <?php checked(in_array($setting_key, $presentation_background_pages, true)); ?>>
                            <span class="ti ti-photo"></span>
                            <strong><?php esc_html_e('Hintergrund', 'feuer-einsatzberichte'); ?></strong>
                        </label>
                    </article>
                <?php endforeach; ?>
            </div>

            <div class="feu-einsatz-presentation-design-settings">
                <div class="feu-einsatz-presentation-settings-head">
                    <span class="ti ti-adjustments"></span>
                    <div>
                        <h2><?php esc_html_e('Design', 'feuer-einsatzberichte'); ?></h2>
                        <p><?php esc_html_e('Logo-Größe und Hintergrundbild für Präsentationsseiten einstellen.', 'feuer-einsatzberichte'); ?></p>
                    </div>
                </div>
                <div class="feu-einsatz-presentation-design-grid">
                    <label>
                        <span><?php esc_html_e('Logo-Größe', 'feuer-einsatzberichte'); ?></span>
                        <input type="range" min="20" max="140" step="1" name="feu_einsatz_presentation_logo_size" value="<?php echo esc_attr((string) $presentation_logo_size); ?>">
                        <strong><?php echo esc_html((string) $presentation_logo_size); ?>%</strong>
                    </label>
                    <label>
                        <span><?php esc_html_e('Hintergrundbild ID', 'feuer-einsatzberichte'); ?></span>
                        <input type="number" min="0" step="1" name="feu_einsatz_presentation_background_image_id" value="<?php echo esc_attr((string) $presentation_background_id); ?>" data-feu-presentation-background-id>
                        <button type="button" class="button button-secondary" data-feu-presentation-background-select><?php esc_html_e('Bild wählen', 'feuer-einsatzberichte'); ?></button>
                    </label>
                    <label>
                        <span><?php esc_html_e('Transparenz', 'feuer-einsatzberichte'); ?></span>
                        <input type="range" min="0" max="100" step="1" name="feu_einsatz_presentation_background_opacity" value="<?php echo esc_attr((string) $presentation_background_opacity); ?>">
                        <strong><?php echo esc_html((string) $presentation_background_opacity); ?>%</strong>
                    </label>
                    <label>
                        <span><?php esc_html_e('Abdunklung', 'feuer-einsatzberichte'); ?></span>
                        <input type="range" min="0" max="100" step="1" name="feu_einsatz_presentation_background_darkness" value="<?php echo esc_attr((string) $presentation_background_darkness); ?>">
                        <strong><?php echo esc_html((string) $presentation_background_darkness); ?>%</strong>
                    </label>
                </div>
                <?php if ('' !== $presentation_background_url): ?>
                    <div class="feu-einsatz-presentation-background-preview">
                        <img src="<?php echo esc_url($presentation_background_url); ?>" alt="">
                    </div>
                <?php endif; ?>
            </div>

            <div class="feu-einsatz-presentation-custom-pages">
                <div class="feu-einsatz-presentation-settings-head">
                    <span class="ti ti-file-plus"></span>
                    <div>
                        <h2><?php esc_html_e('Eigene Seiten', 'feuer-einsatzberichte'); ?></h2>
                        <p><?php esc_html_e('Eigene Präsentationsseiten werden nach den Statistikseiten angezeigt.', 'feuer-einsatzberichte'); ?></p>
                    </div>
                </div>
                <?php if (empty($presentation_custom_pages)): ?>
                    <p class="description"><?php esc_html_e('Noch keine eigenen Seiten angelegt.', 'feuer-einsatzberichte'); ?></p>
                <?php endif; ?>
                <?php foreach ($presentation_custom_pages as $custom_page_index => $custom_page): ?>
                    <article class="feu-einsatz-presentation-editor-card">
                        <input type="hidden" name="feu_einsatz_presentation_custom_order[]" value="<?php echo esc_attr((string) $custom_page_index); ?>">
                        <div class="feu-einsatz-presentation-editor-head">
                            <span class="feu-einsatz-presentation-page-number"><?php echo esc_html((string) (7 + $custom_page_index)); ?></span>
                            <div class="feu-einsatz-presentation-page-move">
                                <button type="button" class="button button-secondary" data-feu-presentation-page-move="up" title="<?php esc_attr_e('Seite nach oben verschieben', 'feuer-einsatzberichte'); ?>">
                                    <span class="ti ti-arrow-up"></span>
                                </button>
                                <button type="button" class="button button-secondary" data-feu-presentation-page-move="down" title="<?php esc_attr_e('Seite nach unten verschieben', 'feuer-einsatzberichte'); ?>">
                                    <span class="ti ti-arrow-down"></span>
                                </button>
                            </div>
                            <label>
                                <span><?php esc_html_e('Seitentitel', 'feuer-einsatzberichte'); ?></span>
                                <input type="text" class="regular-text" name="feu_einsatz_presentation_custom_title[<?php echo esc_attr((string) $custom_page_index); ?>]" value="<?php echo esc_attr((string) ($custom_page['title'] ?? '')); ?>">
                            </label>
                            <label>
                                <span><?php esc_html_e('Untertitel', 'feuer-einsatzberichte'); ?></span>
                                <input type="text" class="regular-text" name="feu_einsatz_presentation_custom_subtitle[<?php echo esc_attr((string) $custom_page_index); ?>]" value="<?php echo esc_attr((string) ($custom_page['subtitle'] ?? '')); ?>">
                            </label>
                            <label class="feu-einsatz-presentation-setting-toggle">
                                <input type="checkbox" name="feu_einsatz_presentation_custom_enabled[]" value="<?php echo esc_attr((string) $custom_page_index); ?>" <?php checked(!empty($custom_page['enabled'])); ?>>
                                <span class="ti ti-check"></span>
                                <strong><?php esc_html_e('Anzeigen', 'feuer-einsatzberichte'); ?></strong>
                            </label>
                            <label class="feu-einsatz-presentation-setting-toggle">
                                <input type="checkbox" name="feu_einsatz_presentation_background_pages[]" value="<?php echo esc_attr('custom_' . (string) $custom_page_index); ?>" <?php checked(in_array('custom_' . (string) $custom_page_index, $presentation_background_pages, true)); ?>>
                                <span class="ti ti-photo"></span>
                                <strong><?php esc_html_e('Hintergrund', 'feuer-einsatzberichte'); ?></strong>
                            </label>
                        </div>
                        <?php
                        wp_editor(
                            (string) ($custom_page['content'] ?? ''),
                            'feu_einsatz_presentation_custom_content_' . (int) $custom_page_index,
                            [
                                'textarea_name' => 'feu_einsatz_presentation_custom_content[' . (int) $custom_page_index . ']',
                                'textarea_rows' => 8,
                                'media_buttons' => false,
                                'teeny' => true,
                            ]
                        );
                        ?>
                    </article>
                <?php endforeach; ?>
            </div>

            <div class="feu-einsatz-presentation-settings-actions">
                <button type="submit" class="button button-secondary" data-feu-add-presentation-page>
                    <span class="ti ti-plus"></span>
                    <?php esc_html_e('Neue Seite hinzufügen', 'feuer-einsatzberichte'); ?>
                </button>
                <button type="submit" class="button button-primary">
                    <span class="ti ti-device-floppy"></span>
                    <?php esc_html_e('Präsentation speichern', 'feuer-einsatzberichte'); ?>
                </button>
            </div>
        </form>
    </section>

    <section class="feu-einsatz-stats-panel <?php echo 'categories' === $active_tab ? 'is-active' : ''; ?>" data-panel="categories" id="feu-einsatz-stats-panel-categories" role="tabpanel" aria-labelledby="feu-einsatz-stats-tab-categories">
        <div class="feu-einsatz-panel-card">
            <h2><?php esc_html_e('Einsätze nach Einsatzstichwort', 'feuer-einsatzberichte'); ?></h2>
            <div class="feu-einsatz-category-summary-head">
                <p class="description"><?php esc_html_e('So verteilen sich die Einsätze im ausgewählten Jahr auf die Einsatzstichworte.', 'feuer-einsatzberichte'); ?></p>
                <strong class="feu-einsatz-category-total"><?php echo esc_html((string) $category_total_count); ?> <?php esc_html_e('Einsätze', 'feuer-einsatzberichte'); ?></strong>
            </div>
            <?php if (!empty($category_visual_rows)): ?>
                <div class="feu-einsatz-category-ranking" role="table" aria-label="<?php esc_attr_e('Einsatzstichworte: Anzahl und Anteil', 'feuer-einsatzberichte'); ?>">
                    <div class="feu-einsatz-category-ranking-head" role="row">
                        <span role="columnheader"><?php esc_html_e('Einsatzstichwort', 'feuer-einsatzberichte'); ?></span>
                        <span role="columnheader"><?php esc_html_e('Anteil', 'feuer-einsatzberichte'); ?></span>
                        <span role="columnheader"><?php esc_html_e('Einsätze', 'feuer-einsatzberichte'); ?></span>
                    </div>
                    <?php foreach ($category_visual_rows as $category_row): ?>
                        <div class="feu-einsatz-category-ranking-row" role="row" style="--feu-category-color: <?php echo esc_attr($category_row['color']); ?>; --feu-category-percent: <?php echo esc_attr(number_format((float) $category_row['percent'], 2, '.', '')); ?>%;">
                            <strong role="cell"><?php echo esc_html($category_row['name']); ?></strong>
                            <div class="feu-einsatz-category-ranking-share" role="cell">
                                <span class="feu-einsatz-category-ranking-track" aria-hidden="true"><i></i></span>
                                <span><?php echo esc_html(number_format_i18n((float) $category_row['percent'], 1)); ?>%</span>
                            </div>
                            <b role="cell"><?php echo esc_html((string) $category_row['count']); ?></b>
                        </div>
                    <?php endforeach; ?>
                </div>
            <?php else: ?>
                <p class="feu-einsatz-category-empty"><?php esc_html_e('Für dieses Jahr liegen noch keine Einsätze vor.', 'feuer-einsatzberichte'); ?></p>
            <?php endif; ?>
            <div class="feu-einsatz-category-history">
                <h3><?php esc_html_e('Einsatzstichworte nach Jahren', 'feuer-einsatzberichte'); ?></h3>
                <p class="description"><?php esc_html_e('Jede Zahl zeigt die Einsätze mit diesem Stichwort im jeweiligen Jahr. Die Linie darunter zeigt den Anteil am Jahreswert.', 'feuer-einsatzberichte'); ?></p>
                <div class="feu-einsatz-category-history-scroll" role="region" tabindex="0" aria-label="<?php esc_attr_e('Vergleich der Einsatzstichworte nach Jahren', 'feuer-einsatzberichte'); ?>">
                    <table class="feu-einsatz-category-history-table">
                        <thead><tr><th scope="col"><?php esc_html_e('Einsatzstichwort', 'feuer-einsatzberichte'); ?></th>
                            <?php foreach ($jahre as $history_year): ?>
                                <th scope="col" <?php echo (int) $history_year === (int) $jahr ? 'class="is-selected-year"' : ''; ?>><?php echo esc_html((string) $history_year); ?><small><?php echo esc_html((string) $category_history_totals[$history_year]); ?> <?php esc_html_e('Einsätze', 'feuer-einsatzberichte'); ?></small></th>
                            <?php endforeach; ?>
                        </tr></thead>
                        <tbody>
                            <?php foreach ($category_history_rows as $history_row): ?>
                                <tr><th scope="row"><?php echo esc_html($history_row['name']); ?></th>
                                    <?php foreach ($jahre as $history_year): ?>
                                        <?php $history_count = (int) ($history_row['years'][$history_year] ?? 0); $history_share = $category_history_totals[$history_year] > 0 ? ($history_count / $category_history_totals[$history_year]) * 100 : 0; ?>
                                        <td <?php echo (int) $history_year === (int) $jahr ? 'class="is-selected-year"' : ''; ?>>
                                            <strong><?php echo $history_count > 0 ? esc_html((string) $history_count) : '&ndash;'; ?></strong>
                                            <span class="feu-einsatz-category-history-meter" aria-hidden="true"><i style="width: <?php echo esc_attr(number_format($history_share, 2, '.', '')); ?>%;"></i></span>
                                        </td>
                                    <?php endforeach; ?>
                                </tr>
                            <?php endforeach; ?>
                            <?php if (empty($category_history_rows)): ?><tr><td colspan="<?php echo esc_attr((string) (count($jahre) + 1)); ?>"><?php esc_html_e('Noch keine Daten vorhanden.', 'feuer-einsatzberichte'); ?></td></tr><?php endif; ?>
                        </tbody>
                    </table>
                </div>
            </div>
            <div class="feu-einsatz-day-popover" id="feu-einsatz-day-popover" role="dialog" aria-labelledby="feu-einsatz-day-popover-title" hidden>
                <div class="feu-einsatz-day-popover-card">
                    <div class="feu-einsatz-day-popover-head">
                        <strong id="feu-einsatz-day-popover-title"><?php esc_html_e('Einsätze am Tag', 'feuer-einsatzberichte'); ?></strong>
                        <button type="button" class="button-link" id="feu-einsatz-day-popover-close" aria-label="<?php esc_attr_e('Vorschau schließen', 'feuer-einsatzberichte'); ?>">&times;</button>
                    </div>
                    <div id="feu-einsatz-day-popover-content"></div>
                </div>
            </div>
        </div>
    </section>

    <section class="feu-einsatz-stats-panel <?php echo 'social-report' === $active_tab ? 'is-active' : ''; ?>" data-panel="social-report" id="feu-einsatz-stats-panel-social-report" role="tabpanel" aria-labelledby="feu-einsatz-stats-tab-social-report">
        <div class="feu-einsatz-panel-card feu-einsatz-social-report-builder">
            <div class="feu-einsatz-panel-header">
                <div>
                    <h2><?php esc_html_e('Social-Media-Bericht erstellen', 'feuer-einsatzberichte'); ?></h2>
                    <p class="description"><?php esc_html_e('Wählen Sie einen Zeitraum. Der Bericht zeigt die Einsatzanzahl nach Einsatzstichwort und lässt sich als PNG-Bild speichern.', 'feuer-einsatzberichte'); ?></p>
                </div>
            </div>

            <form method="get" action="" class="feu-einsatz-social-report-filter" id="feu-einsatz-social-report-filter">
                <?php $statistics_page_slug = isset($_GET['page']) && is_scalar($_GET['page']) ? sanitize_key((string) wp_unslash($_GET['page'])) : 'feu-einsatz-statistiken'; ?>
                <input type="hidden" name="page" value="<?php echo esc_attr($statistics_page_slug); ?>">
                <input type="hidden" name="jahr" value="<?php echo esc_attr((string) $jahr); ?>">
                <input type="hidden" name="feu_einsatz_stats_tab" value="social-report">
                <label>
                    <span><?php esc_html_e('Zeitraum', 'feuer-einsatzberichte'); ?></span>
                    <select name="feu_einsatz_report_period" id="feu-einsatz-report-period">
                        <?php foreach ($social_report_periods as $period_key => $period_label): ?>
                            <option value="<?php echo esc_attr($period_key); ?>" <?php selected($social_report_period, $period_key); ?>><?php echo esc_html($period_label); ?></option>
                        <?php endforeach; ?>
                    </select>
                </label>
                <div class="feu-einsatz-social-report-custom-fields" data-feu-social-report-custom-fields <?php echo 'custom' === $social_report_period ? '' : 'hidden'; ?>>
                    <label>
                        <span><?php esc_html_e('Von', 'feuer-einsatzberichte'); ?></span>
                        <input type="date" name="feu_einsatz_report_date_from" value="<?php echo esc_attr($social_report_from_iso); ?>">
                    </label>
                    <label>
                        <span><?php esc_html_e('Bis', 'feuer-einsatzberichte'); ?></span>
                        <input type="date" name="feu_einsatz_report_date_to" value="<?php echo esc_attr($social_report_to_iso); ?>">
                    </label>
                </div>
                <button type="submit" class="button button-primary">
                    <span class="ti ti-refresh" aria-hidden="true"></span>
                    <?php esc_html_e('Bericht anzeigen', 'feuer-einsatzberichte'); ?>
                </button>
            </form>

            <div class="feu-einsatz-social-report-preview" id="feu-einsatz-social-report-preview">
                <div class="feu-einsatz-social-report-preview-head">
                    <div>
                        <span class="feu-einsatz-social-report-eyebrow"><?php echo esc_html($social_report_periods[$social_report_period]); ?></span>
                        <h3><?php esc_html_e('Einsatzbericht', 'feuer-einsatzberichte'); ?></h3>
                        <p><?php echo esc_html($social_report_date_label); ?></p>
                    </div>
                    <div class="feu-einsatz-social-report-total">
                        <strong><?php echo esc_html(number_format_i18n($social_report_total)); ?></strong>
                        <span><?php echo esc_html(_n('Einsatz', 'Einsätze', $social_report_total, 'feuer-einsatzberichte')); ?></span>
                    </div>
                </div>
                <div class="feu-einsatz-social-report-preview-list">
                    <?php if (empty($social_report_categories)): ?>
                        <p class="description"><?php esc_html_e('In diesem Zeitraum liegen keine veröffentlichten Einsatzberichte vor.', 'feuer-einsatzberichte'); ?></p>
                    <?php else: ?>
                        <?php foreach ($social_report_categories as $social_category): ?>
                            <?php $social_percent = $social_report_total > 0 ? (int) round(($social_category['count'] / $social_report_total) * 100) : 0; ?>
                            <div class="feu-einsatz-social-report-row" style="--feu-social-report-color: <?php echo esc_attr($social_category['color']); ?>; --feu-social-report-share: <?php echo esc_attr((string) $social_percent); ?>%;">
                                <span class="feu-einsatz-social-report-dot" aria-hidden="true"></span>
                                <strong><?php echo esc_html($social_category['name']); ?></strong>
                                <span class="feu-einsatz-social-report-bar" aria-hidden="true"><i></i></span>
                                <b><?php echo esc_html(number_format_i18n($social_category['count'])); ?></b>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
                <div class="feu-einsatz-social-report-preview-footer">
                    <span><?php echo esc_html($statistics_organization_name); ?></span>
                    <span><?php esc_html_e('Bericht für den angegebenen Zeitraum', 'feuer-einsatzberichte'); ?></span>
                </div>
            </div>
            <div class="feu-einsatz-social-report-actions">
                <button type="button" class="button button-primary" id="feu-einsatz-social-report-download">
                    <span class="ti ti-photo-down" aria-hidden="true"></span>
                    <?php esc_html_e('Als PNG-Bild speichern', 'feuer-einsatzberichte'); ?>
                </button>
                    <span class="description"><?php esc_html_e('Hochformat (1080 × 1920 Pixel) mit Zeitraum, Gesamtzahl und allen Einsatzstichworten.', 'feuer-einsatzberichte'); ?></span>
            </div>
        </div>
    </section>

    <section class="feu-einsatz-stats-panel <?php echo 'calendar' === $active_tab ? 'is-active' : ''; ?>" data-panel="calendar" id="feu-einsatz-stats-panel-calendar" role="tabpanel" aria-labelledby="feu-einsatz-stats-tab-calendar">
        <div class="feu-einsatz-panel-card">
            <div class="feu-einsatz-panel-header">
                <div>
                    <h2><?php esc_html_e('Kalender', 'feuer-einsatzberichte'); ?></h2>
                    <p class="description"><?php esc_html_e('Monatsansicht mit Tagesverteilung der Einsätze. Auf Mobilgeräten können die Monatskarten horizontal gescrollt werden.', 'feuer-einsatzberichte'); ?></p>
                </div>
            </div>

            <div class="feu-einsatz-calendar-insights">
                <div class="feu-einsatz-insight-card">
                    <h3><?php esc_html_e('Einsätze nach Wochentag', 'feuer-einsatzberichte'); ?></h3>
                    <?php if (empty($top_weekdays)): ?>
                        <p class="description"><?php esc_html_e('Noch keine Tagesdaten für dieses Jahr.', 'feuer-einsatzberichte'); ?></p>
                    <?php else: ?>
                        <ul class="feu-einsatz-insight-list">
                            <?php foreach ($top_weekdays as $weekday_entry): ?>
                                <li><span><?php echo esc_html($weekday_entry['label']); ?></span><strong><?php echo esc_html($weekday_entry['count']); ?></strong></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </div>
                <div class="feu-einsatz-insight-card">
                    <h3><?php esc_html_e('Spitzen-Tage', 'feuer-einsatzberichte'); ?></h3>
                    <?php if (empty($peak_days)): ?>
                        <p class="description"><?php esc_html_e('Noch keine Einsätze für dieses Jahr.', 'feuer-einsatzberichte'); ?></p>
                    <?php else: ?>
                        <ul class="feu-einsatz-insight-list">
                            <?php foreach ($peak_days as $peak_day): ?>
                                <li><span><?php echo esc_html($peak_day['date']); ?></span><strong><?php echo esc_html($peak_day['count']); ?></strong></li>
                            <?php endforeach; ?>
                        </ul>
                    <?php endif; ?>
                </div>
            </div>

            <div class="feu-einsatz-chart-card">
                <div class="feu-einsatz-chart-card-header">
                    <div>
                        <h3><?php esc_html_e('Einsätze pro Tag', 'feuer-einsatzberichte'); ?></h3>
                        <p class="description"><?php esc_html_e('Kompakte Jahresansicht mit allen Tagen und der Anzahl der Einsätze pro Tag.', 'feuer-einsatzberichte'); ?></p>
                    </div>
                </div>
                <div class="feu-einsatz-chart-canvas-wrap feu-einsatz-chart-canvas-wrap-compact">
                    <canvas id="dailyTimelineChart" height="64"></canvas>
                </div>
            </div>

            <div class="feu-einsatz-active-days-card">
                <div class="feu-einsatz-chart-card-header">
                    <div>
                        <h3><?php esc_html_e('Tage mit Einsätzen', 'feuer-einsatzberichte'); ?></h3>
                        <p class="description"><?php esc_html_e('Schnelle Liste aller Tage mit mindestens einem Einsatz.', 'feuer-einsatzberichte'); ?></p>
                    </div>
                </div>
                <div class="feu-einsatz-active-days-list">
                    <?php if (empty($sorted_days)): ?>
                        <div class="feu-einsatz-empty-card"><?php esc_html_e('Noch keine Einsätze für dieses Jahr.', 'feuer-einsatzberichte'); ?></div>
                    <?php else: ?>
                        <?php foreach ($sorted_days as $date_string => $count): ?>
                            <?php if ((int) $count <= 0) { continue; } ?>
                            <div class="feu-einsatz-active-day-item">
                                <span><?php echo esc_html(date_i18n('d.m.Y', strtotime($date_string))); ?></span>
                                <strong><?php echo esc_html($count); ?></strong>
                            </div>
                        <?php endforeach; ?>
                    <?php endif; ?>
                </div>
            </div>

            <div class="feu-einsatz-calendar-months-card">
                <div class="feu-einsatz-chart-card-header">
                    <div>
                        <h3><?php esc_html_e('Kalenderansicht', 'feuer-einsatzberichte'); ?></h3>
                        <p class="description"><?php esc_html_e('Kompakte Monatskarten mit allen Tagen und der Anzahl der Einsätze.', 'feuer-einsatzberichte'); ?></p>
                    </div>
                </div>
                <div class="feu-einsatz-calendar-month-grid">
                    <?php $weekday_headers = ['Mo', 'Di', 'Mi', 'Do', 'Fr', 'Sa', 'So']; ?>
                    <?php for ($month = 0; $month < 12; $month++): ?>
                        <?php
                        $month_number = $month + 1;
                        $first_day_weekday = (int) date('N', strtotime(sprintf('%04d-%02d-01', $jahr, $month_number)));
                        ?>
                        <div class="feu-einsatz-month-card">
                            <h4><?php echo esc_html($month_names[$month]); ?></h4>
                            <div class="feu-einsatz-month-weekdays">
                                <?php foreach ($weekday_headers as $weekday_header): ?>
                                    <span><?php echo esc_html($weekday_header); ?></span>
                                <?php endforeach; ?>
                            </div>
                            <div class="feu-einsatz-month-days">
                                <?php for ($empty = 1; $empty < $first_day_weekday; $empty++): ?>
                                    <span class="feu-einsatz-month-day feu-einsatz-month-day-empty" aria-hidden="true"></span>
                                <?php endfor; ?>

                                <?php for ($day = 1; $day <= $days_in_month[$month]; $day++): ?>
                                    <?php
                                    $date_str = sprintf('%04d-%02d-%02d', $jahr, $month_number, $day);
                                    $count = isset($count_by_date[$date_str]) ? (int) $count_by_date[$date_str] : 0;
                                    $intensity = $max_count > 0 ? max(0.12, min(1, $count / $max_count)) : 0.12;
                                    $style = $count > 0 ? 'style="--feu-einsatz-day-intensity:' . esc_attr((string) $intensity) . ';"' : '';
                                    $day_classes = $count > 0 ? 'is-active' : '';
                                    if ($count > 0 && $intensity >= 0.55) {
                                        $day_classes .= ' is-intense';
                                    }
                                    ?>
                                    <?php
                                    $day_label = sprintf(_n('%1$s: %2$d Einsatz', '%1$s: %2$d Einsätze', $count, 'feuer-einsatzberichte'), $day . '.' . $month_number . '.' . $jahr, $count);
                                    $day_tag = $count > 0 ? 'button' : 'div';
                                    ?>
                                    <<?php echo $day_tag; ?> class="feu-einsatz-month-day <?php echo esc_attr($day_classes); ?>" <?php echo $style; ?> data-date="<?php echo esc_attr($date_str); ?>" <?php if ($count > 0) : ?>type="button" aria-expanded="false" aria-controls="feu-einsatz-day-popover" aria-haspopup="dialog" aria-label="<?php echo esc_attr($day_label); ?>"<?php endif; ?> title="<?php echo esc_attr($day_label); ?>">
                                        <span class="feu-einsatz-month-day-number"><?php echo esc_html($day); ?></span>
                                        <span class="feu-einsatz-month-day-count"><?php echo $count > 0 ? esc_html($count) : ''; ?></span>
                                    </<?php echo $day_tag; ?>>
                                <?php endfor; ?>
                            </div>
                        </div>
                    <?php endfor; ?>
                </div>
                <p class="description feu-calendar-legend"><?php esc_html_e('Die Zahl im Feld zeigt die Einsätze an diesem Tag. Dunklere Felder markieren Tage mit mehr Einsätzen. Wählen Sie einen belegten Tag, um seine Berichte zu öffnen.', 'feuer-einsatzberichte'); ?></p>
            </div>
        </div>
    </section>

    <section class="feu-einsatz-stats-panel <?php echo 'activity-map' === $active_tab ? 'is-active' : ''; ?>" data-panel="activity-map" id="feu-einsatz-stats-panel-activity-map" role="tabpanel" aria-labelledby="feu-einsatz-stats-tab-activity-map">
        <div class="feu-einsatz-panel-card">
            <div class="feu-einsatz-panel-header">
                <div>
                    <h2><?php esc_html_e('Aktivitätskarte', 'feuer-einsatzberichte'); ?></h2>
                    <p class="description"><?php esc_html_e('Nahe beieinander liegende Einsätze werden zu Aktivitätszonen zusammengefasst. Größere Kreise bedeuten mehr Einsätze in diesem Bereich.', 'feuer-einsatzberichte'); ?></p>
                    <p class="description" data-feu-map-coverage><?php echo esc_html(sprintf(__('Jahr %1$d · %2$d von %3$d Einsätzen mit gültigen Koordinaten · %4$d ohne gültige Koordinaten', 'feuer-einsatzberichte'), $jahr, $mapped_report_count, $total_calls, $unmapped_report_count)); ?></p>
                </div>
                <?php if (!empty($activity_map_points)) : ?>
                    <button type="button" class="button button-secondary" id="feu-einsatz-activity-map-fullscreen">
                        <?php esc_html_e('Vollbild', 'feuer-einsatzberichte'); ?>
                    </button>
                <?php endif; ?>
            </div>

            <?php if (empty($activity_map_points)): ?>
                <div class="feu-einsatz-loading-card"><?php esc_html_e('Keine Koordinaten für dieses Jahr vorhanden.', 'feuer-einsatzberichte'); ?></div>
            <?php else: ?>
                <div id="feu-einsatz-activity-map" class="feu-einsatz-activity-map"><?php echo $activity_map_svg; ?></div>
                <div class="feu-einsatz-map-legend"><strong><?php esc_html_e('Hinweis:', 'feuer-einsatzberichte'); ?></strong> <?php esc_html_e('Je größer und dunkler der Kreis, desto mehr Einsätze in diesem Gebiet.', 'feuer-einsatzberichte'); ?></div>
            <?php endif; ?>
        </div>
    </section>

    <section class="feu-einsatz-stats-panel <?php echo 'participants' === $active_tab ? 'is-active' : ''; ?>" data-panel="participants" id="feu-einsatz-stats-panel-participants" role="tabpanel" aria-labelledby="feu-einsatz-stats-tab-participants">
        <div class="feu-einsatz-panel-card">
            <div class="feu-einsatz-panel-header">
                <div>
                    <h2><?php esc_html_e('Mannschaft-Ranking', 'feuer-einsatzberichte'); ?> <?php echo esc_html($jahr); ?></h2>
                    <p class="description"><?php esc_html_e('Mitglieder, Einsätze und Beteiligungsquoten im ausgewählten Jahr.', 'feuer-einsatzberichte'); ?></p>
                </div>
            </div>

            <div class="feu-einsatz-ranking-stage">
                <div class="feu-einsatz-panel-header feu-einsatz-participant-tools">
                    <div class="feu-einsatz-participant-jump">
                        <label for="feu-einsatz-participant-jump"><?php esc_html_e('Mannschaftsmitglied:', 'feuer-einsatzberichte'); ?></label>
                        <select id="feu-einsatz-participant-jump">
                            <option value=""><?php esc_html_e('Mitglied auswählen', 'feuer-einsatzberichte'); ?></option>
                            <?php foreach ($participants as $participant): ?>
                                <option value="<?php echo esc_attr($participant->id); ?>"><?php echo esc_html(FEU_Einsatz_Template_Helpers::format_participant_name($participant->vorname, $participant->nachname)); ?></option>
                            <?php endforeach; ?>
                        </select>
                    </div>
                    <div class="feu-einsatz-participation-setting">
                        <?php if (current_user_can('manage_options')): ?>
                            <form method="post" action="" class="feu-einsatz-participation-setting-form">
                                <?php wp_nonce_field('feu_einsatz_statistics_participation_settings', 'feu_einsatz_statistics_participation_nonce'); ?>
                                <input type="hidden" name="jahr" value="<?php echo esc_attr($jahr); ?>">
                                <input type="hidden" name="feu_einsatz_stats_tab" value="participants">
                                <input type="hidden" name="feu_einsatz_stats_action" value="save_minimum_participation">
                                <label for="feu-einsatz-minimum-participation"><?php esc_html_e('Mindestbeteiligung', 'feuer-einsatzberichte'); ?></label>
                                <span class="feu-einsatz-participation-setting-controls">
                                    <input type="number" id="feu-einsatz-minimum-participation" name="feu_einsatz_minimum_participation" min="0" max="100" step="1" value="<?php echo esc_attr((string) $minimum_participation); ?>" required>
                                    <span aria-hidden="true">%</span>
                                    <button type="submit" class="button button-secondary"><?php esc_html_e('Speichern', 'feuer-einsatzberichte'); ?></button>
                                </span>
                            </form>
                        <?php else: ?>
                            <span class="feu-einsatz-participation-setting-label"><?php echo esc_html(sprintf(__('Mindestbeteiligung: %d %%', 'feuer-einsatzberichte'), $minimum_participation)); ?></span>
                        <?php endif; ?>
                    </div>
                </div>

                <?php if (empty($participants)): ?>
                    <p class="description" style="padding:12px 0;"><?php esc_html_e('Keine Mannschaftsdaten für dieses Jahr vorhanden.', 'feuer-einsatzberichte'); ?></p>
                <?php else: ?>
                    <div class="feu-einsatz-participant-overview-head">
                        <div>
                            <span class="feu-einsatz-participant-overview-kicker"><?php echo esc_html(sprintf(__('Rangliste %d', 'feuer-einsatzberichte'), $jahr)); ?></span>
                            <h3><?php esc_html_e('Die aktivsten Mitglieder', 'feuer-einsatzberichte'); ?></h3>
                            <p class="description"><?php echo esc_html(sprintf(__('Anteil an %d veröffentlichten Einsätzen im ausgewählten Jahr. Werte unter %d %% Mindestbeteiligung sind rot markiert.', 'feuer-einsatzberichte'), $total_calls, $minimum_participation)); ?></p>
                        </div>
                        <span class="feu-einsatz-participant-overview-total"><?php echo esc_html(sprintf(_n('%d Mitglied', '%d Mitglieder', count($participants), 'feuer-einsatzberichte'), count($participants))); ?></span>
                    </div>
                    <?php $podium_slots = [1, 0, 2]; ?>
                    <div class="feu-einsatz-ranking-podium feu-einsatz-ranking-podium--count-<?php echo esc_attr((string) min(3, count($participants))); ?>" aria-label="<?php esc_attr_e('Aktivste Mitglieder', 'feuer-einsatzberichte'); ?>">
                        <?php foreach ($podium_slots as $pos): ?>
                            <?php if (!isset($participants[$pos])) continue; ?>
                            <?php $p = $participants[$pos]; ?>
                            <?php $participation_percent = FEU_Einsatz_Template_Helpers::participant_participation_percent($p->gesamt_einsaetze, $total_calls); ?>
                            <?php $below_minimum = FEU_Einsatz_Template_Helpers::participant_below_minimum($p->gesamt_einsaetze, $total_calls, $minimum_participation); ?>
                            <article class="feu-einsatz-podium-card feu-einsatz-podium-rank-<?php echo esc_attr((string) ($pos + 1)); ?>">
                                <div class="feu-einsatz-podium-topline">
                                    <span class="feu-einsatz-podium-place"><?php echo esc_html(sprintf(__('Platz %d', 'feuer-einsatzberichte'), $pos + 1)); ?></span>
                                    <span class="feu-einsatz-podium-number"><?php echo esc_html(sprintf('%02d', $pos + 1)); ?></span>
                                </div>
                                <strong class="feu-einsatz-podium-name"><?php echo esc_html(FEU_Einsatz_Template_Helpers::format_participant_name($p->vorname, $p->nachname)); ?></strong>
                                <div class="feu-einsatz-participation-rate <?php echo $below_minimum ? 'is-below-minimum' : ''; ?>">
                                    <strong><?php echo esc_html(number_format_i18n($participation_percent, 1)); ?> %</strong>
                                    <span><?php echo esc_html(sprintf(__('%1$d von %2$d Einsätzen', 'feuer-einsatzberichte'), (int) $p->gesamt_einsaetze, $total_calls)); ?></span>
                                </div>
                                <div class="feu-einsatz-podium-bottomline">
                                    <div class="feu-einsatz-podium-count">
                                        <strong><?php echo esc_html((string) $p->gesamt_einsaetze); ?></strong>
                                        <span><?php esc_html_e('Einsätze', 'feuer-einsatzberichte'); ?></span>
                                    </div>
                                    <button type="button" class="button button-secondary feu-einsatz-open-participant-details" data-participant-id="<?php echo esc_attr($p->id); ?>" data-participant-name="<?php echo esc_attr(FEU_Einsatz_Template_Helpers::format_participant_name($p->vorname, $p->nachname)); ?>"><?php esc_html_e('Details', 'feuer-einsatzberichte'); ?></button>
                                </div>
                            </article>
                        <?php endforeach; ?>
                    </div>
                    <?php if (count($participants) > 3): ?>
                        <div class="feu-einsatz-ranking-rest">
                            <div class="feu-einsatz-ranking-rest-head">
                                <div>
                                    <h3><?php esc_html_e('Weitere Mitglieder', 'feuer-einsatzberichte'); ?></h3>
                                    <p class="description"><?php esc_html_e('Alle weiteren Platzierungen im Überblick.', 'feuer-einsatzberichte'); ?></p>
                                </div>
                                <span><?php echo esc_html((string) (count($participants) - 3)); ?></span>
                            </div>
                            <div class="feu-einsatz-ranking-compact-list" role="table" aria-label="<?php esc_attr_e('Weitere Mitglieder nach Platzierung', 'feuer-einsatzberichte'); ?>">
                                <div class="feu-einsatz-ranking-compact-head" role="row">
                                    <span role="columnheader"><?php esc_html_e('Platz', 'feuer-einsatzberichte'); ?></span>
                                    <span role="columnheader"><?php esc_html_e('Mitglied', 'feuer-einsatzberichte'); ?></span>
                                    <span role="columnheader"><?php esc_html_e('Einsätze', 'feuer-einsatzberichte'); ?></span>
                                    <span role="columnheader"><?php esc_html_e('Beteiligung', 'feuer-einsatzberichte'); ?></span>
                                    <span role="columnheader"><?php esc_html_e('Details', 'feuer-einsatzberichte'); ?></span>
                                </div>
                                <?php foreach (array_slice($participants, 3) as $idx => $participant): ?>
                                    <?php $participation_percent = FEU_Einsatz_Template_Helpers::participant_participation_percent($participant->gesamt_einsaetze, $total_calls); ?>
                                    <?php $below_minimum = FEU_Einsatz_Template_Helpers::participant_below_minimum($participant->gesamt_einsaetze, $total_calls, $minimum_participation); ?>
                                    <div class="feu-einsatz-ranking-compact-item" role="row">
                                        <span class="feu-einsatz-ranking-compact-rank" role="cell"><?php echo esc_html(sprintf('%02d', $idx + 4)); ?></span>
                                        <span class="feu-einsatz-ranking-compact-name" role="cell"><?php echo esc_html(FEU_Einsatz_Template_Helpers::format_participant_name($participant->vorname, $participant->nachname)); ?></span>
                                        <strong class="feu-einsatz-ranking-compact-count" role="cell"><?php echo esc_html((string) $participant->gesamt_einsaetze . ' / ' . (string) $total_calls); ?></strong>
                                        <span class="feu-einsatz-participation-rate feu-einsatz-participation-rate--compact <?php echo $below_minimum ? 'is-below-minimum' : ''; ?>" role="cell"><strong><?php echo esc_html(number_format_i18n($participation_percent, 1)); ?> %</strong></span>
                                        <span role="cell"><button type="button" class="button button-secondary feu-einsatz-open-participant-details" data-participant-id="<?php echo esc_attr($participant->id); ?>" data-participant-name="<?php echo esc_attr(FEU_Einsatz_Template_Helpers::format_participant_name($participant->vorname, $participant->nachname)); ?>"><?php esc_html_e('Details', 'feuer-einsatzberichte'); ?></button></span>
                                    </div>
                                <?php endforeach; ?>
                            </div>
                        </div>
                    <?php endif; ?>
                <?php endif; ?>

            </div>

            <div id="feu-einsatz-participant-detail-panel" class="feu-einsatz-detail-panel" role="dialog" aria-modal="true" aria-labelledby="feu-einsatz-participant-detail-title" hidden>
                <div class="feu-einsatz-detail-backdrop" data-feu-participant-detail-backdrop></div>
                <div class="feu-einsatz-detail-dialog" tabindex="-1">
                    <div class="feu-einsatz-detail-panel-header">
                        <div>
                            <h3 id="feu-einsatz-participant-detail-title"><?php esc_html_e('Mannschaftsdetails', 'feuer-einsatzberichte'); ?></h3>
                            <p class="description"><?php esc_html_e('Übersicht zu Einsätzen und Funktionen im ausgewählten Jahr.', 'feuer-einsatzberichte'); ?></p>
                        </div>
                        <button type="button" class="button" id="feu-einsatz-close-participant-details"><?php esc_html_e('Schließen', 'feuer-einsatzberichte'); ?></button>
                    </div>
                    <div id="feu-einsatz-participant-detail-content"></div>
                </div>
            </div>
        </div>
    </section>
    <?php
    feu_einsatz_render_statistics_presentation([
        'year' => $jahr,
        'organization_name' => $statistics_organization_name,
        'logo_url' => $statistics_logo_url,
        'total_stats' => $total,
        'category_rows' => $category_visual_rows,
        'top_weekdays' => $top_weekdays,
        'peak_days' => $peak_days,
        'monthly_totals' => $monthly_totals,
        'month_names' => $month_names,
        'participants' => $presentation_participants,
        'minimum_participation' => $minimum_participation,
        'activity_map_svg' => $activity_map_svg,
        'station_feature' => is_array($statistics_station_feature) ? $statistics_station_feature : [],
        'top_category_label' => $top_category_label,
        'busiest_month_label' => $busiest_month_label,
        'presentation_settings' => $presentation_enabled_settings,
        'custom_pages' => $presentation_custom_pages,
        'logo_size' => $presentation_logo_size,
        'background_url' => $presentation_background_url,
        'background_opacity' => $presentation_background_opacity,
        'background_darkness' => $presentation_background_darkness,
        'background_pages' => $presentation_background_pages,
    ]);
    ?>
</div>

<?php
$jspdf_path = FEU_EINSATZ_PLUGIN_DIR . 'assets/vendor/jspdf/jspdf.umd.min.js';
$jspdf_version = file_exists($jspdf_path) ? (string) filemtime($jspdf_path) : FEU_EINSATZ_VERSION;
?>
<script src="<?php echo esc_url(FEU_EINSATZ_PLUGIN_URL . 'assets/vendor/jspdf/jspdf.umd.min.js?ver=' . rawurlencode($jspdf_version)); ?>"></script>
<script>
document.addEventListener('DOMContentLoaded', function() {
    var categories = <?php echo wp_json_encode($categories); ?>;
    var monthNames = <?php echo wp_json_encode($month_names); ?>;
    var monthlyTotals = <?php echo wp_json_encode(array_values($monthly_totals)); ?>;
    var selectedYear = <?php echo wp_json_encode($jahr); ?>;
    var socialReportData = <?php echo wp_json_encode([
        'organization' => $statistics_organization_name,
        'logoUrl' => $statistics_logo_url,
        'period' => $social_report_periods[$social_report_period],
        'dateRange' => $social_report_date_label,
        'dateFrom' => $social_report_from_iso,
        'dateTo' => $social_report_to_iso,
        'total' => $social_report_total,
        'categories' => $social_report_categories,
    ], JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT); ?>;
    var activityMapPoints = <?php echo wp_json_encode($activity_map_points); ?>;
    var presentationStationFeature = <?php echo wp_json_encode(is_array($statistics_station_feature) ? $statistics_station_feature : null); ?>;
    var totalStats = <?php echo wp_json_encode($total); ?>;
    var minimumParticipation = <?php echo wp_json_encode($minimum_participation); ?>;
    var peakDays = <?php echo wp_json_encode($peak_days); ?>;
    var topWeekdays = <?php echo wp_json_encode($top_weekdays); ?>;
    var dailyCountByDate = <?php echo wp_json_encode($count_by_date); ?>;
    var dailyReportsByDate = <?php echo wp_json_encode($daily_reports_by_date); ?>;
    var participantLookup = <?php echo wp_json_encode(array_values(array_map(static function($participant) {
        return ['id' => (int) $participant->id, 'name' => FEU_Einsatz_Template_Helpers::format_participant_name($participant->vorname, $participant->nachname)];
    }, $participants))); ?>;
    var participantStats = <?php echo wp_json_encode(array_values(array_map(static function($participant) use ($total_calls, $minimum_participation) {
        return [
            'name' => FEU_Einsatz_Template_Helpers::format_participant_name($participant->vorname, $participant->nachname),
            'count' => (int) $participant->gesamt_einsaetze,
            'percentage' => FEU_Einsatz_Template_Helpers::participant_participation_percent($participant->gesamt_einsaetze, $total_calls),
            'belowMinimum' => FEU_Einsatz_Template_Helpers::participant_below_minimum($participant->gesamt_einsaetze, $total_calls, $minimum_participation),
        ];
    }, $participants))); ?>;
    var participantDistributionData = <?php echo wp_json_encode($participant_distribution_chart_data); ?>;
    var preselectedParticipantId = <?php echo wp_json_encode($selected_participant_id); ?>;
    var activeTab = <?php echo wp_json_encode($active_tab); ?>;
    var detailPanel = document.getElementById('feu-einsatz-participant-detail-panel');
    var detailTitle = document.getElementById('feu-einsatz-participant-detail-title');
    var detailContent = document.getElementById('feu-einsatz-participant-detail-content');
    var detailReturnFocus = null;
    var detailRequestId = 0;
    if (detailPanel && detailPanel.parentNode !== document.body) {
        document.body.appendChild(detailPanel);
    }
    var activityMapInstance = null;
    var presentationActivityMapInstance = null;
    var activityMapRendered = false;
    var activityClusters = [];
    var weekdayChart = null;
    var participantDistributionChart = null;
    var monthlyChart = null;
    var overviewMonthlyChart = null;
    var dayPopover = document.getElementById('feu-einsatz-day-popover');
    var dayPopoverTitle = document.getElementById('feu-einsatz-day-popover-title');
    var dayPopoverContent = document.getElementById('feu-einsatz-day-popover-content');
    var dayPopoverClose = document.getElementById('feu-einsatz-day-popover-close');
    var dayPopoverTrigger = null;

    if (dayPopover && dayPopover.parentNode !== document.body) {
        document.body.appendChild(dayPopover);
    }

    function animateStatisticVisuals() {
        var reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

        document.querySelectorAll('[data-feu-count-up]').forEach(function(element) {
            var target = parseFloat(element.getAttribute('data-feu-count-up') || '0');
            var decimals = parseInt(element.getAttribute('data-feu-count-decimals') || '0', 10);

            if (!Number.isFinite(target)) {
                return;
            }
            element.textContent = decimals > 0 ? target.toFixed(decimals) : String(Math.round(target));
        });

        document.querySelectorAll('.feu-einsatz-stat-visual-card, .feu-einsatz-command-visual, .feu-einsatz-admindek-card').forEach(function(element, index) {
            window.setTimeout(function() {
                element.classList.add('is-animated');
            }, reduceMotion ? 0 : index * 90);
        });
    }

    function escapeHtml(value) {
        return String(value || '')
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function getIsoDateFromCalendarCell(cell) {
        return cell ? cell.getAttribute('data-date') || '' : '';
    }

    function hideDayPopover(returnFocus) {
        if (dayPopover) {
            dayPopover.hidden = true;
        }
        if (dayPopoverTrigger) {
            dayPopoverTrigger.setAttribute('aria-expanded', 'false');
            if (returnFocus === true) {
                dayPopoverTrigger.focus();
            }
            dayPopoverTrigger = null;
        }
    }

    function showDayPopover(targetCell) {
        var isoDate = getIsoDateFromCalendarCell(targetCell);
        var entries = isoDate && dailyReportsByDate[isoDate] ? dailyReportsByDate[isoDate] : [];
        var count = isoDate && dailyCountByDate[isoDate] ? Number(dailyCountByDate[isoDate]) : 0;
        var dateParts = isoDate ? isoDate.split('-') : [];
        var formattedDate = dateParts.length === 3 ? (dateParts[2] + '.' + dateParts[1] + '.' + dateParts[0]) : '';
        var html = '';
        var rect;

        if (!dayPopover || !dayPopoverContent || !isoDate || !count) {
            hideDayPopover();
            return;
        }

        if (dayPopoverTitle) {
            dayPopoverTitle.textContent = formattedDate + ' · ' + count + ' Einsatz' + (count === 1 ? '' : 'e');
        }

        html += '<div class="feu-einsatz-day-popover-list">';
        entries.forEach(function(entry) {
            var time = entry && entry.time ? String(entry.time).trim() : '';
            var street = entry && entry.street ? String(entry.street).trim() : '';
            var title = entry && entry.title ? String(entry.title).trim() : '';
            var editUrl = entry && entry.edit_url ? String(entry.edit_url) : '';
            var metaLine = [time ? time + ' Uhr' : '', street].filter(Boolean).join(' · ');
            html += '<a class="feu-einsatz-day-popover-item" href="' + escapeHtml(editUrl || '#') + '">';
            html += '  <div class="feu-einsatz-day-popover-copy">';
            html += '    <strong>' + escapeHtml(title || 'Einsatzbericht') + '</strong>';
            if (metaLine) {
                html += '    <span>' + escapeHtml(metaLine) + '</span>';
            }
            html += '  </div>';
            html += '</a>';
        });
        html += '</div>';

        if (!entries.length) {
            html = '<p class="description">Keine einzelnen Einsatzberichte für diesen Tag gefunden.</p>';
        }

        hideDayPopover();
        dayPopoverTrigger = targetCell;
        targetCell.setAttribute('aria-expanded', 'true');
        dayPopoverContent.innerHTML = html;
        dayPopover.hidden = false;
        rect = targetCell.getBoundingClientRect();
        var popoverRect = dayPopover.getBoundingClientRect();
        var left = Math.max(12, Math.min(rect.left, window.innerWidth - popoverRect.width - 12));
        var top = Math.max(58, Math.min(rect.bottom + 10, window.innerHeight - popoverRect.height - 12));
        dayPopover.style.top = String(top) + 'px';
        dayPopover.style.left = String(left) + 'px';
        dayPopoverClose.focus({ preventScroll: true });
    }

    function syncTabInputs(tabName) {
        document.querySelectorAll('.feu-einsatz-stats-tab-input').forEach(function(input) {
            input.value = tabName;
        });
    }

    function setActiveTab(target) {
        hideDayPopover();
        activeTab = target;
        syncTabInputs(target);

        document.querySelectorAll('.feu-einsatz-stats-tab').forEach(function(tab) {
            var isActive = tab.getAttribute('data-target') === target;
            tab.classList.toggle('is-active', isActive);
            tab.setAttribute('aria-selected', isActive ? 'true' : 'false');
            tab.tabIndex = isActive ? 0 : -1;
        });

        document.querySelectorAll('.feu-einsatz-stats-panel').forEach(function(panel) {
            panel.classList.toggle('is-active', panel.getAttribute('data-panel') === target);
        });

        if (target === 'activity-map') {
            ensureActivityMap();
        }

        window.setTimeout(function() {
            if (target === 'overview') {
                if (overviewMonthlyChart) {
                    overviewMonthlyChart.resize();
                }
            }

            if (target === 'calendar' && weekdayChart) {
                weekdayChart.resize();
            }

            if (target === 'calendar' && monthlyChart) {
                monthlyChart.resize();
            }

        }, 80);
    }

    document.querySelectorAll('.feu-einsatz-stats-tab').forEach(function(button) {
        button.addEventListener('click', function() {
            setActiveTab(button.getAttribute('data-target'));
        });

        button.addEventListener('keydown', function(event) {
            if (!['ArrowLeft', 'ArrowRight', 'Home', 'End'].includes(event.key)) {
                return;
            }

            var tabs = Array.from(document.querySelectorAll('.feu-einsatz-stats-tab'));
            var currentIndex = tabs.indexOf(button);
            var nextIndex = event.key === 'Home' ? 0 : event.key === 'End' ? tabs.length - 1 : (currentIndex + (event.key === 'ArrowRight' ? 1 : -1) + tabs.length) % tabs.length;

            event.preventDefault();
            tabs[nextIndex].focus();
            setActiveTab(tabs[nextIndex].getAttribute('data-target'));
        });
    });

    var statisticsToolbar = document.getElementById('feu-einsatz-statistics-toolbar');
    var yearSelect = document.getElementById('jahr-select');
    var addPresentationPageButton = document.querySelector('[data-feu-add-presentation-page]');
    if (addPresentationPageButton) {
        addPresentationPageButton.addEventListener('click', function() {
            var actionInput = document.querySelector('[data-feu-presentation-settings-action]');
            if (actionInput) {
                actionInput.value = 'add_custom_page';
            }
        });
    }

    function refreshPresentationCustomPageNumbers() {
        document.querySelectorAll('.feu-einsatz-presentation-custom-pages .feu-einsatz-presentation-editor-card').forEach(function(card, index) {
            var numberElement = card.querySelector('.feu-einsatz-presentation-page-number');
            if (numberElement) {
                numberElement.textContent = String(index + 7);
            }
        });
    }

    document.querySelectorAll('[data-feu-presentation-page-move]').forEach(function(button) {
        button.addEventListener('click', function() {
            var direction = button.getAttribute('data-feu-presentation-page-move');
            var card = button.closest('.feu-einsatz-presentation-editor-card');
            var sibling;

            if (!card) {
                return;
            }

            if ('up' === direction) {
                sibling = card.previousElementSibling;
                while (sibling && !sibling.classList.contains('feu-einsatz-presentation-editor-card')) {
                    sibling = sibling.previousElementSibling;
                }
                if (sibling) {
                    card.parentNode.insertBefore(card, sibling);
                }
            } else {
                sibling = card.nextElementSibling;
                while (sibling && !sibling.classList.contains('feu-einsatz-presentation-editor-card')) {
                    sibling = sibling.nextElementSibling;
                }
                if (sibling) {
                    card.parentNode.insertBefore(sibling, card);
                }
            }

            refreshPresentationCustomPageNumbers();
        });
    });

    document.querySelectorAll('.feu-einsatz-presentation-design-grid input[type="range"]').forEach(function(rangeInput) {
        rangeInput.addEventListener('input', function() {
            var valueLabel = rangeInput.parentElement ? rangeInput.parentElement.querySelector('strong') : null;
            if (valueLabel) {
                valueLabel.textContent = rangeInput.value + '%';
            }
            if ('feu_einsatz_presentation_logo_size' === rangeInput.name) {
                var deck = document.getElementById('feu-einsatz-statistics-presentation-deck');
                if (deck) {
                    deck.style.setProperty('--feu-presentation-logo-size', rangeInput.value + '%');
                }
            }
        });
    });

    var presentationBackgroundButton = document.querySelector('[data-feu-presentation-background-select]');
    if (presentationBackgroundButton) {
        presentationBackgroundButton.addEventListener('click', function() {
            var idInput = document.querySelector('[data-feu-presentation-background-id]');
            var frame;

            if (!window.wp || !wp.media || !idInput) {
                return;
            }

            frame = wp.media({
                title: '<?php echo esc_js(__('Hintergrundbild wählen', 'feuer-einsatzberichte')); ?>',
                button: { text: '<?php echo esc_js(__('Bild übernehmen', 'feuer-einsatzberichte')); ?>' },
                multiple: false
            });

            frame.on('select', function() {
                var attachment = frame.state().get('selection').first();
                if (attachment) {
                    idInput.value = attachment.get('id') || '';
                }
            });

            frame.open();
        });
    }

    if (statisticsToolbar && yearSelect) {
        yearSelect.addEventListener('change', function() {
            syncTabInputs(activeTab);
            statisticsToolbar.submit();
        });
    }

    if (dayPopover && dayPopoverClose) {
        dayPopoverClose.addEventListener('click', function() {
            hideDayPopover(true);
        });
        document.addEventListener('keydown', function(event) {
            if (event.key === 'Escape' && !dayPopover.hidden) {
                event.preventDefault();
                hideDayPopover(true);
            }
        });
        window.addEventListener('resize', function() {
            hideDayPopover();
        });

        document.addEventListener('click', function(event) {
            if (!dayPopover || dayPopover.hidden) {
                return;
            }

            if (!dayPopover.contains(event.target) && !event.target.closest('.feu-einsatz-month-day.is-active')) {
                hideDayPopover();
            }
        });

        document.querySelectorAll('.feu-einsatz-month-day.is-active').forEach(function(dayCell) {
            dayCell.addEventListener('click', function() {
                showDayPopover(dayCell);
            });
        });
    }

    function buildDailyTimelineSeries() {
        var startDate = new Date(Number(selectedYear), 0, 1);
        var endDate = new Date(Number(selectedYear), 11, 31);
        var cursor = new Date(startDate.getTime());
        var labels = [];
        var values = [];
        var monthMarkers = [];

        while (cursor <= endDate) {
            var month = String(cursor.getMonth() + 1).padStart(2, '0');
            var day = String(cursor.getDate()).padStart(2, '0');
            var key = cursor.getFullYear() + '-' + month + '-' + day;

            labels.push(day + '.' + month + '.');
            values.push(parseInt(dailyCountByDate[key] || 0, 10));

            if (cursor.getDate() === 1) {
                monthMarkers.push(labels.length - 1);
            }

            cursor.setDate(cursor.getDate() + 1);
        }

        return {
            labels: labels,
            values: values,
            monthMarkers: monthMarkers
        };
    }

    function getDailyTimelineChartConfig() {
        var timelineSeries = buildDailyTimelineSeries();

        return {
            type: 'bar',
            data: {
                labels: timelineSeries.labels,
                datasets: [{
                    label: 'Einsätze',
                    data: timelineSeries.values,
                    backgroundColor: timelineSeries.values.map(function(value) {
                        return value > 0 ? '#0a4b78' : 'rgba(148,163,184,0.32)';
                    }),
                    borderRadius: 2,
                    borderSkipped: false,
                    barPercentage: 1,
                    categoryPercentage: 1
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        callbacks: {
                            label: function(context) {
                                return context.raw + (Number(context.raw) === 1 ? ' Einsatz' : ' Einsätze');
                            }
                        }
                    }
                },
                scales: {
                    x: {
                        ticks: {
                            autoSkip: false,
                            maxRotation: 0,
                            callback: function(value, index) {
                                return timelineSeries.monthMarkers.indexOf(index) !== -1 ? timelineSeries.labels[index] : '';
                            }
                        },
                        grid: {
                            display: false
                        }
                    },
                    y: {
                        beginAtZero: true,
                        ticks: {
                            precision: 0
                        }
                    }
                }
            }
        };
    }

    function getDailyTimelineChartConfigForType(chartType) {
        var selectedType = chartType || 'bar';
        var timelineSeries = buildDailyTimelineSeries();
        var isLineChart = selectedType === 'line';

        return {
            type: selectedType,
            data: {
                labels: timelineSeries.labels,
                datasets: [{
                    label: 'Einsätze',
                    data: timelineSeries.values,
                    backgroundColor: isLineChart ? 'rgba(10,75,120,0.14)' : timelineSeries.values.map(function(value) {
                        return value > 0 ? '#0a4b78' : 'rgba(148,163,184,0.32)';
                    }),
                    borderColor: '#0a4b78',
                    fill: isLineChart,
                    tension: 0.28,
                    borderRadius: 2,
                    borderSkipped: false,
                    barPercentage: 1,
                    categoryPercentage: 1,
                    pointRadius: isLineChart ? 0 : 2
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        callbacks: {
                            label: function(context) {
                                return context.raw + (Number(context.raw) === 1 ? ' Einsatz' : ' Einsätze');
                            }
                        }
                    }
                },
                scales: {
                    x: {
                        ticks: {
                            autoSkip: false,
                            maxRotation: 0,
                            callback: function(value, index) {
                                return timelineSeries.monthMarkers.indexOf(index) !== -1 ? timelineSeries.labels[index] : '';
                            }
                        },
                        grid: {
                            display: false
                        }
                    },
                    y: {
                        beginAtZero: true,
                        ticks: {
                            precision: 0
                        }
                    }
                }
            }
        };
    }

    function getMonthlyTotalsChartConfig(chartType) {
        var selectedType = chartType || 'line';
        var totals = new Array(12).fill(0);
        var isLineChart = selectedType === 'line';

        Object.keys(dailyCountByDate).forEach(function(dateKey) {
            var value = parseInt(dailyCountByDate[dateKey] || 0, 10);
            var parsedDate = new Date(dateKey + 'T00:00:00');

            if (!isNaN(parsedDate.getTime())) {
                totals[parsedDate.getMonth()] += value;
            }
        });

        return {
            type: selectedType,
            data: {
                labels: monthNames,
                datasets: [{
                    label: 'Einsätze pro Monat',
                    data: totals,
                    backgroundColor: isLineChart ? 'rgba(10,75,120,0.14)' : '#0a4b78',
                    borderColor: '#0a4b78',
                    fill: isLineChart,
                    tension: 0.28,
                    borderRadius: 10,
                    borderSkipped: false,
                    pointRadius: isLineChart ? 3 : 0
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { display: false }
                },
                scales: {
                    y: {
                        beginAtZero: true,
                        ticks: {
                            precision: 0
                        }
                    }
                }
            }
        };
    }

    function getAdmindekMonthlyChartConfig() {
        return {
            type: 'bar',
            data: {
                labels: monthNames,
                datasets: [{
                    type: 'bar',
                    label: 'Einsätze',
                    data: monthlyTotals,
                    backgroundColor: 'rgba(10, 75, 120, 0.82)',
                    borderRadius: 10,
                    borderSkipped: false,
                    maxBarThickness: 34
                }, {
                    type: 'line',
                    label: 'Trend',
                    data: monthlyTotals,
                    borderColor: '#f59e0b',
                    backgroundColor: 'rgba(245, 158, 11, 0.14)',
                    pointBackgroundColor: '#f59e0b',
                    pointRadius: 4,
                    tension: 0.34,
                    fill: false
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        callbacks: {
                            label: function(context) {
                                return context.dataset.label + ': ' + context.raw + (Number(context.raw) === 1 ? ' Einsatz' : ' Einsätze');
                            }
                        }
                    }
                },
                scales: {
                    x: {
                        grid: { display: false },
                        ticks: { color: '#64748b' }
                    },
                    y: {
                        beginAtZero: true,
                        ticks: { precision: 0, color: '#64748b' }
                    }
                }
            }
        };
    }

    function getLegacyParticipantDistributionChartConfig(periodKey) {
        var dataset = participantDistributionData[periodKey] || { labels: [], percentages: [], counts: [] };
        return {
            type: 'doughnut',
            data: {
                labels: dataset.labels || [],
                datasets: [{
                    data: dataset.percentages || [],
                    counts: dataset.counts || [],
                    backgroundColor: ['#0a4b78', '#206bc4', '#4ea8de', '#8ecae6', '#a7f3d0', '#fde68a', '#fca5a5'],
                    borderWidth: 0
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                cutout: '62%',
                plugins: {
                    legend: {
                        position: 'bottom'
                    },
                    tooltip: {
                        callbacks: {
                            label: function(context) {
                                var percentage = context.raw || 0;
                                var counts = context.dataset.counts || [];
                                var count = counts[context.dataIndex] || 0;
                                return context.label + ': ' + percentage + '% (' + count + ')';
                            }
                        }
                    }
                }
            }
        };
    }

    function renderLegacyParticipantDistributionSummary(periodKey) {
        var root = document.getElementById('feu-einsatz-distribution-summary');
        var dataset = participantDistributionData[periodKey] || { labels: [], counts: [], percentages: [], total_calls: 0, label: '' };
        var html = '';

        if (!root) {
            return;
        }

        html += '<div class="feu-einsatz-distribution-summary-head">';
        html += '<strong>' + (dataset.label || '') + '</strong>';
        var totalCalls = Number(dataset.total_calls || 0);
        html += '<span>' + totalCalls + (totalCalls === 1 ? ' Einsatz' : ' Einsätze') + '</span>';
        html += '</div>';

        if (!dataset.labels || !dataset.labels.length) {
            html += '<p class="description">Keine Daten für diesen Zeitraum vorhanden.</p>';
            root.innerHTML = html;
            return;
        }

        html += '<div class="feu-einsatz-distribution-summary-list">';
        dataset.labels.forEach(function(label, index) {
            var count = dataset.counts[index] || 0;
            var percentage = dataset.percentages[index] || 0;
            html += '<div class="feu-einsatz-distribution-summary-item">';
            html += '<span>' + label + '</span>';
            html += '<strong>' + percentage + '%</strong>';
            html += '<small>' + count + (Number(count) === 1 ? ' Einsatz' : ' Einsätze') + '</small>';
            html += '</div>';
        });
        html += '</div>';

        root.innerHTML = html;
    }

    function createChartModeToggle(options) {
        if (!options || !options.canvas || !options.canvas.parentNode) {
            return;
        }

        var toolbar = document.createElement('div');
        toolbar.className = 'feu-admin-chart-switcher';

        options.modes.forEach(function(mode) {
            var button = document.createElement('button');
            button.type = 'button';
            button.className = 'button feu-admin-chart-switcher-btn' + (mode.key === options.defaultMode ? ' is-active' : '');
            button.textContent = mode.label;
            button.addEventListener('click', function() {
                toolbar.querySelectorAll('.feu-admin-chart-switcher-btn').forEach(function(toggleButton) {
                    toggleButton.classList.remove('is-active');
                });
                button.classList.add('is-active');
                options.onSelect(mode.key);
            });
            toolbar.appendChild(button);
        });

        options.canvas.parentNode.parentNode.insertBefore(toolbar, options.canvas.parentNode);
    }

    function mountMonthlyChartCard() {
        var calendarPanel = document.querySelector('.feu-einsatz-stats-panel[data-panel="calendar"] .feu-einsatz-panel-card');
        var activeDaysCard = calendarPanel ? calendarPanel.querySelector('.feu-einsatz-active-days-card') : null;

        if (!calendarPanel || !activeDaysCard || document.getElementById('feu-einsatz-monthly-totals-chart')) {
            return;
        }

        var card = document.createElement('div');
        card.className = 'feu-einsatz-chart-card feu-einsatz-chart-card--monthly';
        card.innerHTML = ''
            + '<div class="feu-einsatz-chart-card-header">'
            + '  <div>'
            + '    <h3>Monatsverlauf</h3>'
            + '    <p class="description">Wechseln Sie zwischen Verlauf und Vergleich der Monatswerte.</p>'
            + '  </div>'
            + '</div>'
            + '<div class="feu-einsatz-chart-canvas-wrap feu-einsatz-chart-canvas-wrap-monthly">'
            + '  <canvas id="feu-einsatz-monthly-totals-chart" height="72"></canvas>'
            + '</div>';

        calendarPanel.insertBefore(card, activeDaysCard);

        var monthlyCanvas = document.getElementById('feu-einsatz-monthly-totals-chart');
        if (window.Chart && monthlyCanvas) {
            monthlyChart = new Chart(monthlyCanvas.getContext('2d'), getMonthlyTotalsChartConfig('line'));
            createChartModeToggle({
                canvas: monthlyCanvas,
                defaultMode: 'line',
                modes: [
                    { key: 'line', label: 'Linie' },
                    { key: 'bar', label: 'Balken' }
                ],
                onSelect: function(mode) {
                    if (monthlyChart) {
                        monthlyChart.destroy();
                    }
                    monthlyChart = new Chart(monthlyCanvas.getContext('2d'), getMonthlyTotalsChartConfig(mode));
                }
            });
        }
    }

    var admindekMonthlyChartElement = document.getElementById('feu-einsatz-admindek-monthly-chart');
    if (window.Chart && admindekMonthlyChartElement) {
        overviewMonthlyChart = new Chart(admindekMonthlyChartElement.getContext('2d'), getAdmindekMonthlyChartConfig());
    }

    var weekdayChartElement = document.getElementById('dailyTimelineChart');
    if (window.Chart && weekdayChartElement) {
        weekdayChart = new Chart(weekdayChartElement.getContext('2d'), getDailyTimelineChartConfigForType('bar'));
        createChartModeToggle({
            canvas: weekdayChartElement,
            defaultMode: 'bar',
            modes: [
                { key: 'bar', label: 'Balken' },
                { key: 'line', label: 'Linie' }
            ],
            onSelect: function(mode) {
                if (weekdayChart) {
                    weekdayChart.destroy();
                }
                weekdayChart = new Chart(weekdayChartElement.getContext('2d'), getDailyTimelineChartConfigForType(mode));
            }
        });
    }

    function getParticipantShareChartConfig(limit) {
        var chartLimit = limit || 8;
        var labels = participantStats.slice(0, chartLimit).map(function(participant) { return participant.name; });
        var totalAssignments = participantStats.reduce(function(sum, participant) {
            return sum + Number(participant.count || 0);
        }, 0);
        var values = participantStats.slice(0, chartLimit).map(function(participant) {
            var count = Number(participant.count || 0);
            return Number((totalAssignments > 0 ? (count / totalAssignments) * 100 : 0).toFixed(1));
        });

        return {
            type: 'doughnut',
            data: {
                labels: labels,
                datasets: [{
                    data: values,
                    backgroundColor: ['#0a4b78', '#206bc4', '#4ea8de', '#8ecae6', '#a7f3d0', '#fde68a', '#fca5a5', '#cbd5e1'],
                    borderWidth: 0
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                cutout: '60%',
                plugins: {
                    legend: { position: 'bottom' },
                    tooltip: {
                        callbacks: {
                            label: function(context) {
                                return context.label + ': ' + context.raw + '%';
                            }
                        }
                    }
                }
            }
        };
    }

    function getParticipantDistributionChartConfig(periodKey) {
        var dataset = participantDistributionData[periodKey] || { labels: [], percentages: [], counts: [] };
        return {
            type: 'bar',
            data: {
                labels: dataset.labels || [],
                datasets: [{
                    data: dataset.percentages || [],
                    counts: dataset.counts || [],
                    backgroundColor: '#0a4b78',
                    borderRadius: 10,
                    borderSkipped: false,
                    maxBarThickness: 42
                }]
            },
            options: {
                responsive: true,
                maintainAspectRatio: false,
                plugins: {
                    legend: { display: false },
                    tooltip: {
                        callbacks: {
                            label: function(context) {
                                var percentage = context.raw || 0;
                                var counts = context.dataset.counts || [];
                                var count = counts[context.dataIndex] || 0;
                                return context.label + ': ' + percentage + '% (' + count + (Number(count) === 1 ? ' Einsatz)' : ' Einsätze)');
                            }
                        }
                    }
                },
                scales: {
                    y: {
                        beginAtZero: true,
                        ticks: {
                            callback: function(value) {
                                return value + '%';
                            }
                        }
                    }
                }
            }
        };
    }

    function renderParticipantDistributionSummary(periodKey) {
        var root = document.getElementById('feu-einsatz-distribution-summary');
        var dataset = participantDistributionData[periodKey] || { labels: [], counts: [], percentages: [], total_calls: 0, label: '' };
        var html = '';

        if (!root) {
            return;
        }

        html += '<div class="feu-einsatz-distribution-summary-head">';
        html += '<strong>' + (dataset.label || '') + '</strong>';
        var totalCalls = Number(dataset.total_calls || 0);
        html += '<span>' + totalCalls + (totalCalls === 1 ? ' Einsatz' : ' Einsätze') + '</span>';
        html += '</div>';

        if (!dataset.labels || !dataset.labels.length) {
            html += '<p class="description">Keine Daten für diesen Zeitraum vorhanden.</p>';
            root.innerHTML = html;
            return;
        }

        html += '<div class="feu-einsatz-distribution-summary-list">';
        dataset.labels.forEach(function(label, index) {
            var count = dataset.counts[index] || 0;
            var percentage = dataset.percentages[index] || 0;
            html += '<div class="feu-einsatz-distribution-summary-item">';
            html += '<span>' + label + '</span>';
            html += '<strong>' + percentage + '%</strong>';
            html += '<small>' + count + (Number(count) === 1 ? ' Einsatz' : ' Einsätze') + '</small>';
            html += '</div>';
        });
        html += '</div>';
        root.innerHTML = html;
    }

    function mountParticipantShareCard() {
        return;
    }

    function mountParticipantDistributionCard() {
        return;

        rankingTable.insertAdjacentHTML('beforebegin', ''
            + '<div class="feu-einsatz-chart-card feu-einsatz-distribution-chart-card">'
            + '  <div class="feu-einsatz-chart-card-header">'
            + '    <div>'
            + '      <h3>Mannschaftsstärke je Einsatz</h3>'
            + '      <p class="description">Verteilung der Einsatzgroessen nach Anzahl gleichzeitig eingebundener Personen.</p>'
            + '    </div>'
            + '    <div class="feu-einsatz-chart-filter" id="feu-einsatz-distribution-period-filter"></div>'
            + '  </div>'
            + '  <div class="feu-einsatz-chart-canvas-wrap feu-einsatz-chart-canvas-wrap-compact">'
            + '    <canvas id="participantDistributionChart" height="72"></canvas>'
            + '  </div>'
            + '  <div class="feu-einsatz-distribution-summary" id="feu-einsatz-distribution-summary"></div>'
            + '</div>'
        );

        distributionCanvas = document.getElementById('participantDistributionChart');
        var filterRoot = document.getElementById('feu-einsatz-distribution-period-filter');
        if (filterRoot) {
            Object.keys(participantDistributionData).forEach(function(periodKey) {
                var label = participantDistributionData[periodKey] && participantDistributionData[periodKey].label ? participantDistributionData[periodKey].label : periodKey;
                var button = document.createElement('button');
                button.type = 'button';
                button.className = 'button feu-einsatz-chart-filter-button' + (periodKey === activePeriod ? ' is-active' : '');
                button.setAttribute('data-period', periodKey);
                button.textContent = label;
                button.addEventListener('click', function() {
                    activePeriod = periodKey;
                    filterRoot.querySelectorAll('.feu-einsatz-chart-filter-button').forEach(function(toggleButton) {
                        toggleButton.classList.toggle('is-active', toggleButton.getAttribute('data-period') === periodKey);
                    });
                    if (participantDistributionChart) {
                        participantDistributionChart.destroy();
                    }
                    participantDistributionChart = new Chart(distributionCanvas.getContext('2d'), getParticipantDistributionChartConfig(activePeriod));
                    renderParticipantDistributionSummary(activePeriod);
                });
                filterRoot.appendChild(button);
            });
        }

        if (window.Chart && distributionCanvas) {
            participantDistributionChart = new Chart(distributionCanvas.getContext('2d'), getParticipantDistributionChartConfig(activePeriod));
            renderParticipantDistributionSummary(activePeriod);
        }
    }

    mountMonthlyChartCard();

    mountParticipantDistributionCard();

    function getActivityPointLabel(point) {
        return String(point.street || point.street_name || point.city || point.title || 'Einsatzort').trim();
    }

    function getActivityPointKey(point) {
        var label = getActivityPointLabel(point).toLowerCase();
        var city = String(point.city || '').trim().toLowerCase();
        var latitude = parseFloat(point.latitude);
        var longitude = parseFloat(point.longitude);

        if (label || city) {
            return label + '|' + city;
        }

        if (isFinite(latitude) && isFinite(longitude)) {
            return latitude.toFixed(6) + '|' + longitude.toFixed(6);
        }

        return String(point.id || point.title || Math.random());
    }

    function buildActivityClusters(points) {
        var clusterLookup = {};
        var orderedClusters = [];

        points.forEach(function(point) {
            var latitude = parseFloat(point.latitude);
            var longitude = parseFloat(point.longitude);

            if (!isFinite(latitude) || !isFinite(longitude)) {
                return;
            }

            var key = getActivityPointKey(point);

            if (!clusterLookup[key]) {
                clusterLookup[key] = {
                    key: key,
                    center: { latitude: latitude, longitude: longitude },
                    count: 0,
                    points: [],
                    label: getActivityPointLabel(point),
                    city: String(point.city || '').trim()
                };
                orderedClusters.push(clusterLookup[key]);
            }

            clusterLookup[key].points.push(point);
            clusterLookup[key].count += 1;

            var latSum = 0;
            var lngSum = 0;
            clusterLookup[key].points.forEach(function(item) {
                latSum += parseFloat(item.latitude) || 0;
                lngSum += parseFloat(item.longitude) || 0;
            });

            clusterLookup[key].center.latitude = latSum / clusterLookup[key].points.length;
            clusterLookup[key].center.longitude = lngSum / clusterLookup[key].points.length;
        });

        return orderedClusters;
    }

    function getActivityClusters() {
        if (!activityClusters.length && activityMapPoints.length) {
            activityClusters = buildActivityClusters(activityMapPoints);
        }

        return activityClusters;
    }

    function escapeHtml(value) {
        return String(value)
            .replace(/&/g, '&amp;')
            .replace(/</g, '&lt;')
            .replace(/>/g, '&gt;')
            .replace(/"/g, '&quot;')
            .replace(/'/g, '&#039;');
    }

    function getActivityMarkerPalette(cluster, maxClusterCount) {
        var count = parseInt(cluster.count || 0, 10);
        var intensity = maxClusterCount > 0 ? (count / maxClusterCount) : 0;

        return {
            color: intensity > 0.66 ? '#c53030' : (intensity > 0.33 ? '#d69e2e' : '#0a4b78'),
            ring: '#ffffff',
            shadow: intensity > 0.66 ? 'rgba(197,48,48,0.24)' : (intensity > 0.33 ? 'rgba(214,158,46,0.24)' : 'rgba(10,75,120,0.24)')
        };
    }

    function getActivityMarkerSize(cluster, maxClusterCount) {
        var count = parseInt(cluster.count || 0, 10);
        var intensity = maxClusterCount > 0 ? (count / maxClusterCount) : 0;

        return Math.max(18, Math.min(34, 18 + Math.round(intensity * 10) + ((count > 1 ? count - 1 : 0) * 2)));
    }

    function getActivityMarkerIcon(cluster, maxClusterCount) {
        var size = getActivityMarkerSize(cluster, maxClusterCount);
        var palette = getActivityMarkerPalette(cluster, maxClusterCount);
        var badge = '';

        if ((cluster.count || 0) > 1) {
            badge = '<span class="feu-einsatz-activity-address-marker-count">' + escapeHtml(String(cluster.count)) + '</span>';
        }

        return L.divIcon({
            className: 'feu-einsatz-activity-address-marker-wrap',
            html: ''
                + '<span class="feu-einsatz-activity-address-marker"'
                + ' style="--feu-marker-size:' + size + 'px;--feu-marker-color:' + palette.color + ';--feu-marker-ring:' + palette.ring + ';--feu-marker-shadow:' + palette.shadow + ';">'
                + '<span class="feu-einsatz-activity-address-marker-pin"></span>'
                + badge
                + '</span>',
            iconSize: [size, size + 14],
            iconAnchor: [Math.round(size / 2), size + 14],
            popupAnchor: [0, -(size + 8)],
            tooltipAnchor: [0, -(size + 6)]
        });
    }

    function getActivityClusterPopup(cluster) {
        var addressLabel = getClusterPrimaryLabel(cluster);
        var cityLabel = String(cluster.city || '').trim();
        var entryList = cluster.points.slice(0, 6).map(function(point) {
            var dateLabel = String(point.date_label || point.date || '').trim();
            var titleLabel = String(point.title || '').trim();
            var postUrl = String(point.url || point.edit_url || '').trim();
            var line = '';

            if (dateLabel) {
                line += escapeHtml(dateLabel);
            }

            if (titleLabel) {
                line += (line ? ' - ' : '') + escapeHtml(titleLabel);
            }

            if (!line) {
                return '';
            }

            return '<li>'
                + (postUrl
                    ? '<a href="' + escapeHtml(postUrl) + '" target="_blank" rel="noopener noreferrer">' + line + '</a>'
                    : '<span>' + line + '</span>')
                + '</li>';
        }).join('');
        var moreCount = cluster.points.length > 6 ? cluster.points.length - 6 : 0;

        return ''
            + '<div class="feu-einsatz-map-popup">'
            + '<h4>' + escapeHtml(addressLabel) + '</h4>'
            + (cityLabel ? '<p><strong>' + escapeHtml('Ort') + ':</strong> ' + escapeHtml(cityLabel) + '</p>' : '')
            + '<p><strong>' + escapeHtml('Einsätze') + ':</strong> ' + escapeHtml(String(cluster.count || 0)) + '</p>'
            + (entryList ? '<ul>' + entryList + (moreCount > 0 ? '<li>+' + escapeHtml(String(moreCount)) + ' weitere</li>' : '') + '</ul>' : '')
            + '</div>';
    }

    function renderActivityMap() {
        var mapElement = document.getElementById('feu-einsatz-activity-map');
        var fullscreenButton = document.getElementById('feu-einsatz-activity-map-fullscreen');
        if (!mapElement || !activityMapPoints.length) {
            return;
        }

        activityClusters = getActivityClusters();

        if (activityMapInstance && typeof activityMapInstance.invalidateSize === 'function') {
            window.setTimeout(function() {
                activityMapInstance.invalidateSize();
            }, 80);
            return;
        }

        if (!window.L || !activityClusters.length) {
            if (!mapElement.querySelector('.feu-einsatz-activity-map-svg') && !mapElement.querySelector('.feu-einsatz-activity-map-image')) {
                var snapshotCanvas = createActivitySnapshotCanvas();
                var previewImage = document.createElement('img');

                previewImage.src = snapshotCanvas.toDataURL('image/png');
                previewImage.alt = 'Lokale Aktivitätskarte für ' + selectedYear;
                previewImage.className = 'feu-einsatz-activity-map-image';
                mapElement.appendChild(previewImage);
            }

            return;
        }

        mapElement.innerHTML = '';

        activityMapInstance = L.map(mapElement, {
            scrollWheelZoom: false,
            zoomControl: true,
            attributionControl: true
        });

        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
            attribution: '&copy; OpenStreetMap contributors'
        }).addTo(activityMapInstance);

        var maxClusterCount = activityClusters.reduce(function(maxValue, cluster) {
            return Math.max(maxValue, parseInt(cluster.count || 0, 10));
        }, 0);
        var bounds = [];

        activityClusters.forEach(function(cluster) {
            var latitude = parseFloat(cluster.center.latitude);
            var longitude = parseFloat(cluster.center.longitude);

            if (!isFinite(latitude) || !isFinite(longitude)) {
                return;
            }

            var marker = L.marker([latitude, longitude], {
                icon: getActivityMarkerIcon(cluster, maxClusterCount),
                keyboard: true,
                title: 'Einsatzort: ' + getClusterPrimaryLabel(cluster)
            }).addTo(activityMapInstance);
            marker.bindPopup(getActivityClusterPopup(cluster), {
                maxWidth: 320
            });
            marker.bindTooltip(getClusterPrimaryLabel(cluster), {
                direction: 'top',
                offset: [0, -10]
            });

            bounds.push([latitude, longitude]);
        });

        if (bounds.length === 1) {
            activityMapInstance.setView(bounds[0], 15);
        } else if (bounds.length > 1) {
            activityMapInstance.fitBounds(bounds, {
                padding: [36, 36],
                maxZoom: 15
            });
        }

        window.setTimeout(function() {
            if (activityMapInstance) {
                activityMapInstance.invalidateSize();
            }
        }, 80);

        if (fullscreenButton && !fullscreenButton.dataset.feuBound) {
            fullscreenButton.dataset.feuBound = '1';
            fullscreenButton.addEventListener('click', function() {
                if (document.fullscreenElement === mapElement) {
                    if (document.exitFullscreen) {
                        document.exitFullscreen();
                    }
                    return;
                }

                if (mapElement.requestFullscreen) {
                    mapElement.requestFullscreen();
                }
            });

            document.addEventListener('fullscreenchange', function() {
                var isFullscreen = document.fullscreenElement === mapElement;
                fullscreenButton.textContent = isFullscreen ? 'Schließen' : 'Vollbild';

                if (activityMapInstance) {
                    window.setTimeout(function() {
                        activityMapInstance.invalidateSize();

                        if (bounds.length === 1) {
                            activityMapInstance.setView(bounds[0], 15);
                        } else if (bounds.length > 1) {
                            activityMapInstance.fitBounds(bounds, {
                                padding: [36, 36],
                                maxZoom: 15
                            });
                        }
                    }, 80);
                }
            });
        }
    }

    function syncStatisticsPresentationState() {
        var toggleButton = document.getElementById('feu-einsatz-statistics-presentation-toggle');
        var deck = document.getElementById('feu-einsatz-statistics-presentation-deck');
        var isPresentation = !!(deck && !deck.hidden);

        if (toggleButton) {
            toggleButton.textContent = isPresentation ? 'Präsentation schließen' : 'Präsentation';
        }

        if (activityMapInstance && typeof activityMapInstance.invalidateSize === 'function') {
            window.setTimeout(function() {
                activityMapInstance.invalidateSize();
            }, 120);
        }
    }

    function setStatisticsPresentationSlide(index) {
        var deck = document.getElementById('feu-einsatz-statistics-presentation-deck');
        var slides = deck ? Array.prototype.slice.call(deck.querySelectorAll('[data-feu-presentation-slide]')) : [];
        var current = deck ? deck.querySelector('[data-feu-presentation-current]') : null;
        var total = deck ? deck.querySelector('[data-feu-presentation-total]') : null;
        var previousButton = deck ? deck.querySelector('[data-feu-presentation-prev]') : null;
        var nextButton = deck ? deck.querySelector('[data-feu-presentation-next]') : null;

        if (!deck || !slides.length) {
            return;
        }

        index = Math.max(0, Math.min(slides.length - 1, index));
        deck.dataset.currentSlide = String(index);

        slides.forEach(function(slide, slideIndex) {
            slide.classList.toggle('is-active', slideIndex === index);
        });

        if (current) {
            current.textContent = String(index + 1);
        }

        if (total) {
            total.textContent = String(slides.length);
        }

        if (previousButton) {
            previousButton.disabled = index === 0;
            previousButton.setAttribute('aria-disabled', index === 0 ? 'true' : 'false');
        }

        if (nextButton) {
            nextButton.disabled = index === slides.length - 1;
            nextButton.setAttribute('aria-disabled', index === slides.length - 1 ? 'true' : 'false');
        }

        if (slides[index] && slides[index].dataset.feuPresentationKind === 'activity-map') {
            renderStatisticsPresentationMap();
        }
    }

    function renderStatisticsPresentationMap() {
        var mapRoot = document.getElementById('feu-einsatz-presentation-activity-map');
        var liveMapElement = document.getElementById('feu-einsatz-presentation-activity-live-map');
        var fallback = mapRoot ? mapRoot.querySelector('.feu-einsatz-presentation-map-fallback') : null;
        var clusters = getActivityClusters();
        var hasStationFeature = presentationStationFeature
            && typeof presentationStationFeature === 'object'
            && isFinite(parseFloat(presentationStationFeature.latitude))
            && isFinite(parseFloat(presentationStationFeature.longitude));
        var maxClusterCount;
        var bounds = [];

        if (!mapRoot || !liveMapElement || (!activityMapPoints.length && !hasStationFeature)) {
            return;
        }

        if (!window.L || (!clusters.length && !hasStationFeature)) {
            return;
        }

        if (fallback) {
            fallback.hidden = true;
        }

        if (presentationActivityMapInstance && typeof presentationActivityMapInstance.invalidateSize === 'function') {
            window.setTimeout(function() {
                presentationActivityMapInstance.invalidateSize();
            }, 120);
            return;
        }

        presentationActivityMapInstance = L.map(liveMapElement, {
            scrollWheelZoom: false,
            zoomControl: true,
            attributionControl: true
        });

        L.tileLayer('https://{s}.tile.openstreetmap.org/{z}/{x}/{y}.png', {
            maxZoom: 19,
            attribution: '&copy; OpenStreetMap contributors'
        }).addTo(presentationActivityMapInstance);

        maxClusterCount = clusters.reduce(function(maxValue, cluster) {
            return Math.max(maxValue, parseInt(cluster.count || 0, 10));
        }, 0);

        clusters.forEach(function(cluster) {
            var latitude = parseFloat(cluster.center.latitude);
            var longitude = parseFloat(cluster.center.longitude);
            var marker;

            if (!isFinite(latitude) || !isFinite(longitude)) {
                return;
            }

            marker = L.marker([latitude, longitude], {
                icon: getActivityMarkerIcon(cluster, maxClusterCount),
                title: getClusterPrimaryLabel(cluster)
            }).addTo(presentationActivityMapInstance);

            marker.bindPopup(getActivityClusterPopup(cluster));
            marker.bindTooltip(getClusterPrimaryLabel(cluster), {
                direction: 'top',
                offset: [0, -12],
                opacity: 0.92
            });
            bounds.push([latitude, longitude]);
        });

        addPresentationStationMarker(bounds);

        if (bounds.length > 1) {
            presentationActivityMapInstance.fitBounds(bounds, { padding: [36, 36], maxZoom: 15 });
        } else if (bounds.length === 1) {
            presentationActivityMapInstance.setView(bounds[0], 14);
        }

        window.setTimeout(function() {
            presentationActivityMapInstance.invalidateSize();
        }, 160);
    }

    function addPresentationStationMarker(bounds) {
        var station = presentationStationFeature && typeof presentationStationFeature === 'object' ? presentationStationFeature : null;
        var latitude = station ? parseFloat(station.latitude) : NaN;
        var longitude = station ? parseFloat(station.longitude) : NaN;
        var label = station && station.label ? String(station.label) : 'Feuerwehrhaus';
        var logoUrl = station && station.logo_url ? String(station.logo_url) : '';
        var logoSize = station && station.logo_size ? parseInt(station.logo_size, 10) : 40;

        if (!presentationActivityMapInstance || !isFinite(latitude) || !isFinite(longitude)) {
            return;
        }

        logoSize = Math.max(20, Math.min(96, logoSize || 40));

        if (logoUrl) {
            L.marker([latitude, longitude], {
                icon: L.divIcon({
                    className: 'feu-einsatz-area-station-icon-shell',
                    html: '<span class="feu-einsatz-area-station-icon" style="width:' + logoSize + 'px;height:' + logoSize + 'px;"><img src="' + escapeHtml(logoUrl) + '" alt="' + escapeHtml(label) + '" /></span>',
                    iconSize: [logoSize, logoSize],
                    iconAnchor: [logoSize / 2, logoSize / 2]
                }),
                interactive: false,
                keyboard: false
            }).addTo(presentationActivityMapInstance);
        } else {
            L.circleMarker([latitude, longitude], {
                radius: 10,
                color: '#ffffff',
                weight: 3,
                fillColor: '#c53030',
                fillOpacity: 1,
                interactive: false
            }).addTo(presentationActivityMapInstance);
        }

        bounds.push([latitude, longitude]);
    }

    function toggleStatisticsPresentation() {
        var deck = document.getElementById('feu-einsatz-statistics-presentation-deck');

        if (!deck) {
            return;
        }

        if (!deck.hidden) {
            deck.hidden = true;
            document.body.classList.remove('feu-einsatz-statistics-presentation');

            if (document.fullscreenElement && document.exitFullscreen) {
                document.exitFullscreen().catch(function() {});
            }

            syncStatisticsPresentationState();
            return;
        }

        deck.hidden = false;
        setStatisticsPresentationSlide(parseInt(deck.dataset.currentSlide || '0', 10) || 0);
        document.body.classList.add('feu-einsatz-statistics-presentation');

        if (deck.requestFullscreen) {
            deck.requestFullscreen().catch(function() {
                syncStatisticsPresentationState();
            });
        }

        syncStatisticsPresentationState();
    }

    function ensureActivityMap() {
        if (!activityMapPoints.length) {
            return;
        }

        if (!activityMapRendered) {
            renderActivityMap();
            activityMapRendered = true;
            return;
        }

        if (activityMapInstance && typeof activityMapInstance.invalidateSize === 'function') {
            window.setTimeout(function() {
                activityMapInstance.invalidateSize();
            }, 80);
        }
    }

    function sanitizePdfText(value) {
        return String(value || '')
            .replace(/ä/g, 'ae')
            .replace(/ö/g, 'oe')
            .replace(/ü/g, 'ue')
            .replace(/Ä/g, 'Ae')
            .replace(/Ö/g, 'Oe')
            .replace(/Ü/g, 'Ue')
            .replace(/ß/g, 'ss')
            .replace(/[–—]/g, '-');
    }

    function roundRect(ctx, x, y, width, height, radius, fill, stroke) {
        ctx.beginPath();
        ctx.moveTo(x + radius, y);
        ctx.lineTo(x + width - radius, y);
        ctx.quadraticCurveTo(x + width, y, x + width, y + radius);
        ctx.lineTo(x + width, y + height - radius);
        ctx.quadraticCurveTo(x + width, y + height, x + width - radius, y + height);
        ctx.lineTo(x + radius, y + height);
        ctx.quadraticCurveTo(x, y + height, x, y + height - radius);
        ctx.lineTo(x, y + radius);
        ctx.quadraticCurveTo(x, y, x + radius, y);
        ctx.closePath();

        if (fill) {
            ctx.fill();
        }

        if (stroke) {
            ctx.stroke();
        }
    }

    function renderChartToCanvas(config, width, height) {
        if (!window.Chart) {
            return null;
        }

        var canvas = document.createElement('canvas');
        canvas.width = width;
        canvas.height = height;

        var chartConfig = JSON.parse(JSON.stringify(config));
        chartConfig.options = chartConfig.options || {};
        chartConfig.options.animation = false;
        chartConfig.options.responsive = false;
        chartConfig.options.maintainAspectRatio = false;

        var chart = new Chart(canvas.getContext('2d'), chartConfig);
        chart.update('none');
        chart.destroy();

        return canvas;
    }

    function getClusterPrimaryLabel(cluster) {
        if (cluster.label) {
            return cluster.label;
        }

        if (cluster.points && cluster.points.length) {
            return getActivityPointLabel(cluster.points[0]);
        }

        return 'Einsatzort';
    }

    function drawActivityMarkerOnCanvas(ctx, x, y, cluster, maxClusterCount) {
        var size = getActivityMarkerSize(cluster, maxClusterCount);
        var palette = getActivityMarkerPalette(cluster, maxClusterCount);
        var radius = size / 2;
        var centerY = y - Math.max(8, radius * 0.75);
        var pointerWidth = Math.max(6, radius * 0.55);
        var innerRadius = Math.max(4, radius * 0.36);

        ctx.fillStyle = palette.color;
        ctx.strokeStyle = palette.ring;
        ctx.lineWidth = 4;

        ctx.beginPath();
        ctx.arc(x, centerY, radius, 0, Math.PI * 2);
        ctx.fill();
        ctx.stroke();

        ctx.beginPath();
        ctx.moveTo(x, y);
        ctx.lineTo(x - pointerWidth, centerY + radius * 0.42);
        ctx.lineTo(x + pointerWidth, centerY + radius * 0.42);
        ctx.closePath();
        ctx.fill();
        ctx.stroke();

        ctx.fillStyle = '#ffffff';
        ctx.beginPath();
        ctx.arc(x, centerY, innerRadius, 0, Math.PI * 2);
        ctx.fill();

        if ((cluster.count || 0) > 1) {
            var badgeRadius = Math.max(9, Math.min(14, radius * 0.6));
            var badgeX = x + radius * 0.82;
            var badgeY = centerY - radius * 0.72;

            ctx.fillStyle = '#ffffff';
            ctx.strokeStyle = palette.color;
            ctx.lineWidth = 3;
            ctx.beginPath();
            ctx.arc(badgeX, badgeY, badgeRadius, 0, Math.PI * 2);
            ctx.fill();
            ctx.stroke();

            ctx.fillStyle = '#0f172a';
            ctx.font = '700 ' + Math.max(11, badgeRadius) + 'px Arial';
            ctx.textAlign = 'center';
            ctx.textBaseline = 'middle';
            ctx.fillText(String(cluster.count), badgeX, badgeY + 0.5);
            ctx.textAlign = 'left';
            ctx.textBaseline = 'alphabetic';
        }
    }

    function createActivitySnapshotCanvas() {
        var clusters = getActivityClusters();
        var canvas = document.createElement('canvas');
        var width = 1600;
        var height = 920;
        var ctx = canvas.getContext('2d');

        canvas.width = width;
        canvas.height = height;

        var gradient = ctx.createLinearGradient(0, 0, width, height);
        gradient.addColorStop(0, '#f8fbff');
        gradient.addColorStop(1, '#edf4fb');
        ctx.fillStyle = gradient;
        ctx.fillRect(0, 0, width, height);

        ctx.fillStyle = '#0f172a';
        ctx.font = '700 44px Arial';
        ctx.fillText('Aktivitätskarte', 72, 84);
        ctx.fillStyle = '#475569';
        ctx.font = '24px Arial';
        ctx.fillText('Zonen mit hoechster Einsatzdichte im Jahr ' + sanitizePdfText(selectedYear), 72, 122);

        var frameX = 72;
        var frameY = 170;
        var frameWidth = width - 144;
        var frameHeight = 620;

        ctx.fillStyle = '#ffffff';
        ctx.strokeStyle = '#cbd5e1';
        ctx.lineWidth = 3;
        roundRect(ctx, frameX, frameY, frameWidth, frameHeight, 28, true, true);

        if (!clusters.length) {
            ctx.fillStyle = '#64748b';
            ctx.font = '32px Arial';
            ctx.fillText('Keine Koordinaten für dieses Jahr vorhanden.', frameX + 56, frameY + 110);
            return canvas;
        }

        var minLat = Math.min.apply(null, clusters.map(function(cluster) { return cluster.center.latitude; }));
        var maxLat = Math.max.apply(null, clusters.map(function(cluster) { return cluster.center.latitude; }));
        var minLng = Math.min.apply(null, clusters.map(function(cluster) { return cluster.center.longitude; }));
        var maxLng = Math.max.apply(null, clusters.map(function(cluster) { return cluster.center.longitude; }));
        var latRange = Math.max(maxLat - minLat, 0.01);
        var lngRange = Math.max(maxLng - minLng, 0.01);
        var maxClusterCount = clusters.reduce(function(maxValue, cluster) {
            return Math.max(maxValue, cluster.count);
        }, 1);

        for (var gx = 0; gx <= 5; gx++) {
            var x = frameX + ((frameWidth / 5) * gx);
            ctx.strokeStyle = 'rgba(148, 163, 184, 0.22)';
            ctx.lineWidth = 1;
            ctx.beginPath();
            ctx.moveTo(x, frameY);
            ctx.lineTo(x, frameY + frameHeight);
            ctx.stroke();
        }

        for (var gy = 0; gy <= 4; gy++) {
            var y = frameY + ((frameHeight / 4) * gy);
            ctx.strokeStyle = 'rgba(148, 163, 184, 0.22)';
            ctx.lineWidth = 1;
            ctx.beginPath();
            ctx.moveTo(frameX, y);
            ctx.lineTo(frameX + frameWidth, y);
            ctx.stroke();
        }

        clusters.forEach(function(cluster) {
            var relativeX = (cluster.center.longitude - minLng) / lngRange;
            var relativeY = (cluster.center.latitude - minLat) / latRange;
            var x = frameX + 70 + (relativeX * (frameWidth - 140));
            var y = frameY + frameHeight - 70 - (relativeY * (frameHeight - 140));
            var label = getClusterPrimaryLabel(cluster);
            var markerSize = getActivityMarkerSize(cluster, maxClusterCount);

            drawActivityMarkerOnCanvas(ctx, x, y, cluster, maxClusterCount);

            ctx.fillStyle = '#0f172a';
            ctx.font = '600 20px Arial';
            ctx.fillText(sanitizePdfText(label).slice(0, 26), x + markerSize + 18, y - 8);
            ctx.fillStyle = '#64748b';
            ctx.font = '18px Arial';
            ctx.fillText(sanitizePdfText((cluster.points[0].city || '')).slice(0, 22), x + markerSize + 18, y + 18);
        });

        ctx.fillStyle = '#334155';
        ctx.font = '20px Arial';
        ctx.fillText('Quelle: Einsatzkoordinaten aus den gespeicherten Einsatzberichten', frameX, height - 48);

        return canvas;
    }

    function drawPdfHeader(pdf, title, subtitle) {
        pdf.setFillColor(10, 75, 120);
        pdf.rect(0, 0, 210, 26, 'F');
        pdf.setTextColor(255, 255, 255);
        pdf.setFont('helvetica', 'bold');
        pdf.setFontSize(20);
        pdf.text(sanitizePdfText(title), 14, 16);
        pdf.setFont('helvetica', 'normal');
        pdf.setFontSize(9);
        pdf.text(sanitizePdfText(subtitle), 14, 22);
        pdf.setTextColor(23, 23, 23);
    }

    function drawPdfStatCard(pdf, x, y, width, height, label, value, rgb) {
        pdf.setFillColor(rgb[0], rgb[1], rgb[2]);
        pdf.roundedRect(x, y, width, height, 4, 4, 'F');
        pdf.setTextColor(255, 255, 255);
        pdf.setFont('helvetica', 'normal');
        pdf.setFontSize(9);
        pdf.text(sanitizePdfText(label), x + 5, y + 8);
        pdf.setFont('helvetica', 'bold');
        pdf.setFontSize(22);
        pdf.text(sanitizePdfText(value), x + 5, y + 19);
        pdf.setTextColor(23, 23, 23);
    }

    function drawPdfListCard(pdf, x, y, width, height, title, items) {
        pdf.setFillColor(248, 250, 252);
        pdf.setDrawColor(203, 213, 225);
        pdf.roundedRect(x, y, width, height, 4, 4, 'FD');
        pdf.setFont('helvetica', 'bold');
        pdf.setFontSize(12);
        pdf.text(sanitizePdfText(title), x + 5, y + 8);
        pdf.setFont('helvetica', 'normal');
        pdf.setFontSize(9);

        var currentY = y + 16;
        items.slice(0, 7).forEach(function(item) {
            var wrapped = pdf.splitTextToSize(sanitizePdfText(item), width - 10);
            pdf.text(wrapped, x + 5, currentY);
            currentY += (wrapped.length * 4.6) + 2;
        });

        if (!items.length) {
            pdf.text(sanitizePdfText('Keine Daten vorhanden.'), x + 5, currentY);
        }
    }

    function addCanvasBlock(pdf, canvas, x, y, width, height, title, description) {
        pdf.setFillColor(255, 255, 255);
        pdf.setDrawColor(220, 220, 222);
        pdf.roundedRect(x, y, width, height, 4, 4, 'FD');
        pdf.setFont('helvetica', 'bold');
        pdf.setFontSize(12);
        pdf.text(sanitizePdfText(title), x + 5, y + 8);
        pdf.setFont('helvetica', 'normal');
        pdf.setFontSize(9);
        pdf.text(sanitizePdfText(description), x + 5, y + 14);

        if (canvas) {
            pdf.addImage(canvas.toDataURL('image/png'), 'PNG', x + 4, y + 18, width - 8, height - 22, undefined, 'FAST');
        } else {
            pdf.setTextColor(100, 116, 139);
            pdf.text(sanitizePdfText('Keine Grafik verfügbar.'), x + 5, y + 26);
            pdf.setTextColor(23, 23, 23);
        }
    }

    function addPdfFooters(pdf) {
        var pageCount = pdf.getNumberOfPages();

        for (var page = 1; page <= pageCount; page++) {
            pdf.setPage(page);
            pdf.setDrawColor(226, 232, 240);
            pdf.line(14, 288, 196, 288);
            pdf.setFont('helvetica', 'normal');
            pdf.setFontSize(8);
            pdf.setTextColor(100, 116, 139);
            pdf.text('Einsatzberichte Statistik', 14, 293);
            pdf.text('Seite ' + page + ' / ' + pageCount, 196, 293, { align: 'right' });
            pdf.setTextColor(23, 23, 23);
        }
    }

    function drawPdfChartFrame(pdf, x, y, width, height, title, description) {
        pdf.setFillColor(255, 255, 255);
        pdf.setDrawColor(220, 220, 222);
        pdf.roundedRect(x, y, width, height, 4, 4, 'FD');
        pdf.setFont('helvetica', 'bold');
        pdf.setFontSize(12);
        pdf.text(sanitizePdfText(title), x + 5, y + 8);
        pdf.setFont('helvetica', 'normal');
        pdf.setFontSize(9);
        pdf.text(sanitizePdfText(description), x + 5, y + 14);

        return {
            left: x + 8,
            top: y + 22,
            width: width - 16,
            height: height - 28
        };
    }

    function drawPdfHorizontalBarChart(pdf, x, y, width, height, title, description, items, color) {
        var plot = drawPdfChartFrame(pdf, x, y, width, height, title, description);
        var safeItems = (items || []).slice(0, 8);
        var maxValue = safeItems.reduce(function(max, item) {
            return Math.max(max, item.value || 0);
        }, 1);
        var rowHeight = safeItems.length ? Math.max(10, plot.height / safeItems.length) : plot.height;
        var labelWidth = Math.min(54, plot.width * 0.42);
        var barLeft = plot.left + labelWidth + 4;
        var barWidth = Math.max(20, plot.width - labelWidth - 18);

        if (!safeItems.length) {
            pdf.setTextColor(100, 116, 139);
            pdf.text('Keine Daten vorhanden.', plot.left, plot.top + 10);
            pdf.setTextColor(23, 23, 23);
            return;
        }

        safeItems.forEach(function(item, index) {
            var currentY = plot.top + (index * rowHeight) + 2;
            var barHeight = Math.min(7, rowHeight - 3);
            var valueWidth = Math.max(6, (item.value / maxValue) * barWidth);
            var label = pdf.splitTextToSize(sanitizePdfText(item.label), labelWidth - 2).slice(0, 2);

            pdf.setFont('helvetica', 'normal');
            pdf.setFontSize(8);
            pdf.text(label, plot.left, currentY + 4);
            pdf.setFillColor(241, 245, 249);
            pdf.roundedRect(barLeft, currentY, barWidth, barHeight, 1.5, 1.5, 'F');
            pdf.setFillColor(color[0], color[1], color[2]);
            pdf.roundedRect(barLeft, currentY, valueWidth, barHeight, 1.5, 1.5, 'F');
            pdf.setFont('helvetica', 'bold');
            pdf.text(String(item.value), barLeft + valueWidth + 2, currentY + 5);
        });
    }

    function drawPdfDailyTimelineChart(pdf, x, y, width, height, title, description, timelineSeries) {
        var plot = drawPdfChartFrame(pdf, x, y, width, height, title, description);
        var values = timelineSeries.values || [];
        var monthMarkers = timelineSeries.monthMarkers || [];
        var maxValue = values.reduce(function(max, value) {
            return Math.max(max, value || 0);
        }, 1);
        var step = values.length ? plot.width / values.length : plot.width;
        var bottom = plot.top + plot.height - 12;
        var top = plot.top + 8;

        if (!values.length) {
            pdf.setTextColor(100, 116, 139);
            pdf.text('Keine Tagesdaten vorhanden.', plot.left, plot.top + 10);
            pdf.setTextColor(23, 23, 23);
            return;
        }

        pdf.setDrawColor(226, 232, 240);
        pdf.line(plot.left, bottom, plot.left + plot.width, bottom);

        values.forEach(function(value, index) {
            var barHeight = maxValue > 0 ? ((value / maxValue) * (bottom - top)) : 0;
            var barX = plot.left + (index * step);
            var barY = bottom - barHeight;

            pdf.setFillColor(value > 0 ? 10 : 203, value > 0 ? 75 : 213, value > 0 ? 120 : 225);
            pdf.rect(barX, barY, Math.max(0.45, step - 0.1), Math.max(0.6, barHeight), 'F');
        });

        monthMarkers.forEach(function(index) {
            var markerX = plot.left + (index * step);
            pdf.setDrawColor(203, 213, 225);
            pdf.line(markerX, top, markerX, bottom + 2);
        });

        ['Jan', 'Apr', 'Jul', 'Okt'].forEach(function(label, idx) {
            var markerIndex = monthMarkers[idx * 3];
            if (typeof markerIndex === 'number') {
                var labelX = plot.left + (markerIndex * step);
                pdf.setFont('helvetica', 'normal');
                pdf.setFontSize(7);
                pdf.text(label, labelX, bottom + 7);
            }
        });
    }

    function drawPdfActivityMapBlock(pdf, x, y, width, height, title, description, clusters) {
        var plot = drawPdfChartFrame(pdf, x, y, width, height, title, description);
        var safeClusters = (clusters || []).slice(0);

        if (!safeClusters.length) {
            pdf.setTextColor(100, 116, 139);
            pdf.text('Keine Aktivitaetszonen vorhanden.', plot.left, plot.top + 10);
            pdf.setTextColor(23, 23, 23);
            return;
        }

        var minLat = Math.min.apply(null, safeClusters.map(function(cluster) { return cluster.center.latitude; }));
        var maxLat = Math.max.apply(null, safeClusters.map(function(cluster) { return cluster.center.latitude; }));
        var minLng = Math.min.apply(null, safeClusters.map(function(cluster) { return cluster.center.longitude; }));
        var maxLng = Math.max.apply(null, safeClusters.map(function(cluster) { return cluster.center.longitude; }));
        var latRange = Math.max(maxLat - minLat, 0.01);
        var lngRange = Math.max(maxLng - minLng, 0.01);
        var maxClusterCount = safeClusters.reduce(function(max, cluster) {
            return Math.max(max, cluster.count || 0);
        }, 1);

        pdf.setFillColor(248, 250, 252);
        pdf.roundedRect(plot.left, plot.top, plot.width, plot.height, 3, 3, 'F');

        for (var gx = 0; gx <= 4; gx++) {
            var gridX = plot.left + ((plot.width / 4) * gx);
            pdf.setDrawColor(226, 232, 240);
            pdf.line(gridX, plot.top, gridX, plot.top + plot.height);
        }

        for (var gy = 0; gy <= 3; gy++) {
            var gridY = plot.top + ((plot.height / 3) * gy);
            pdf.setDrawColor(226, 232, 240);
            pdf.line(plot.left, gridY, plot.left + plot.width, gridY);
        }

        safeClusters.forEach(function(cluster) {
            var relativeX = (cluster.center.longitude - minLng) / lngRange;
            var relativeY = (cluster.center.latitude - minLat) / latRange;
            var pointX = plot.left + 10 + (relativeX * (plot.width - 20));
            var pointY = plot.top + plot.height - 10 - (relativeY * (plot.height - 20));
            var intensity = cluster.count / maxClusterCount;
            var radius = Math.max(3, Math.min(10, 3 + (cluster.count * 1.2)));
            var stroke = intensity > 0.66 ? [197, 48, 48] : (intensity > 0.33 ? [214, 158, 46] : [10, 75, 120]);
            var fill = intensity > 0.66 ? [252, 226, 226] : (intensity > 0.33 ? [254, 243, 199] : [219, 234, 254]);

            pdf.setFillColor(fill[0], fill[1], fill[2]);
            pdf.setDrawColor(stroke[0], stroke[1], stroke[2]);
            pdf.circle(pointX, pointY, radius, 'FD');
        });

        var legendItems = safeClusters.slice().sort(function(a, b) {
            return b.count - a.count;
        }).slice(0, 4);
        var legendY = plot.top + plot.height + 6;

        pdf.setFont('helvetica', 'normal');
        pdf.setFontSize(8);
        legendItems.forEach(function(cluster, index) {
            var label = getClusterPrimaryLabel(cluster) + ' (' + cluster.count + ')';
            pdf.text(sanitizePdfText(label), plot.left + (index % 2) * (plot.width / 2), legendY + Math.floor(index / 2) * 5);
        });
    }

    async function exportStatisticsPdf() {
        if (!window.jspdf || !window.jspdf.jsPDF) {
            window.print();
            return;
        }

        var exportButton = document.getElementById('feu-einsatz-export-statistics-pdf');
        var originalLabel = exportButton ? exportButton.textContent : '';

        if (exportButton) {
            exportButton.disabled = true;
            exportButton.textContent = 'PDF wird erstellt...';
        }

        try {
            var pdf = new window.jspdf.jsPDF({
                orientation: 'p',
                unit: 'mm',
                format: 'a4'
            });

            var dailyTimelineSeries = buildDailyTimelineSeries();
            var activityClustersForPdf = getActivityClusters();
            var categoryItems = categories.slice(0, 7).map(function(category) {
                var percent = totalStats.total_einsaetze > 0 ? Math.round((parseInt(category.anzahl, 10) / totalStats.total_einsaetze) * 100) : 0;
                return {
                    label: category.kategorie_name + ' (' + percent + '%)',
                    value: parseInt(category.anzahl, 10)
                };
            });
            var weekdayItems = topWeekdays.map(function(entry) {
                return entry.label + ': ' + entry.count;
            });
            var peakDayItems = peakDays.map(function(entry) {
                return entry.date + ': ' + entry.count;
            });
            var rankingItems = participantStats.slice(0, 10).map(function(participant, index) {
                return {
                    label: (index + 1) + '. ' + participant.name,
                    value: participant.count
                };
            });
            var rankingListItems = participantStats.slice(0, 12).map(function(participant, index) {
                return (index + 1) + '. ' + participant.name + ' - ' + participant.count + ' / ' + totalStats.total_einsaetze
                    + ' (' + participant.percentage.toFixed(1).replace('.', ',') + ' %)'
                    + (participant.belowMinimum ? ' - unter Mindestbeteiligung' : '');
            });
            var exportSubtitle = 'Jahr ' + selectedYear + ' - Export ' + new Date().toLocaleDateString('de-DE');

            drawPdfHeader(pdf, 'Einsatzberichte Statistik', exportSubtitle);
            drawPdfStatCard(pdf, 14, 34, 88, 26, 'Einsätze', String(totalStats.total_einsaetze || 0), [10, 75, 120]);
            drawPdfStatCard(pdf, 14, 66, 88, 26, 'Mitglieder gesamt (aktiver Bestand)', String(totalStats.total_teilnehmer_alle || 0), [214, 158, 46]);
            drawPdfStatCard(pdf, 108, 66, 88, 26, 'Durchschnittliche Mannschaftsstärke pro Einsatz', String(totalStats.avg_teilnehmer || 0), [197, 48, 48]);
            drawPdfHorizontalBarChart(pdf, 14, 102, 122, 92, 'Einsatzstichworte', 'Verteilung der Einsatzstichworte', categoryItems, [10, 75, 120]);
            drawPdfListCard(pdf, 142, 102, 54, 92, 'Highlights', categoryItems.map(function(item) { return item.label + ' - ' + item.value; }));

            pdf.addPage();
            drawPdfHeader(pdf, 'Zeitmuster und Aktivitaetszonen', exportSubtitle);
            drawPdfDailyTimelineChart(pdf, 14, 34, 182, 66, 'Einsätze pro Tag', 'Tagesverlauf über das gesamte Jahr', dailyTimelineSeries);
            drawPdfListCard(pdf, 14, 108, 88, 48, 'Einsätze nach Wochentag', weekdayItems);
            drawPdfListCard(pdf, 108, 108, 88, 48, 'Spitzen-Tage', peakDayItems);
            addCanvasBlock(
                pdf,
                createActivitySnapshotCanvas(),
                14,
                164,
                182,
                114,
                'Aktivitätskarte',
                'Snapshot der Aktivitätskarte für den PDF-Export'
            );

            pdf.addPage();
            drawPdfHeader(pdf, 'Mannschaft-Ranking', exportSubtitle);
            drawPdfHorizontalBarChart(pdf, 14, 34, 182, 104, 'Ranking-Grafik', 'Aktivste Mitglieder im ausgewählten Jahr', rankingItems, [10, 75, 120]);
            drawPdfListCard(pdf, 14, 146, 182, 120, 'Top-Mitglieder', rankingListItems);

            addPdfFooters(pdf);
            pdf.save('einsatzberichte-statistik-' + selectedYear + '.pdf');
        } finally {
            if (exportButton) {
                exportButton.disabled = false;
                exportButton.textContent = originalLabel;
            }
        }
    }

    function closeParticipantDetails() {
        if (!detailPanel) {
            return;
        }

        detailRequestId++;
        detailPanel.hidden = true;
        detailContent.innerHTML = '';
        document.body.classList.remove('feu-einsatz-participant-dialog-open');

        if (participantJump) {
            participantJump.value = '';
        }
        if (detailReturnFocus && detailReturnFocus.isConnected) {
            detailReturnFocus.focus();
        }
        detailReturnFocus = null;
    }

    function renderParticipantDetails(response, participantName) {
        var summary = response.data.summary || {};
        var einsaetze = Array.isArray(response.data.einsaetze) ? response.data.einsaetze : [];
        var funktionen = Array.isArray(response.data.funktionen) ? response.data.funktionen : [];
        var html = '';

        if (detailTitle) {
            detailTitle.textContent = participantName;
        }

        html += '<div class="feu-einsatz-detail-shell">';
        html += '<div class="feu-einsatz-detail-summary-grid">';
        var participantCalls = Number(summary.total_einsaetze || einsaetze.length || 0);
        var annualCalls = Number(totalStats.total_einsaetze || 0);
        var participationPercent = annualCalls > 0 ? Math.min(100, Math.floor(participantCalls * 1000 / annualCalls) / 10) : 0;
        var belowMinimum = annualCalls > 0 && participantCalls * 100 < minimumParticipation * annualCalls;
        html += '<div class="feu-einsatz-detail-summary-card"><span>Einsätze</span><strong>' + escapeHtml(participantCalls) + ' / ' + escapeHtml(annualCalls) + '</strong>';
        html += '<div class="feu-einsatz-participation-rate' + (belowMinimum ? ' is-below-minimum' : '') + '"><strong>'
            + escapeHtml(participationPercent.toFixed(1).replace('.', ',')) + ' %</strong></div><small>Mindestbeteiligung ' + escapeHtml(minimumParticipation) + ' %</small></div>';
        html += '<div class="feu-einsatz-detail-summary-card"><span>Häufigste Funktion</span><strong>' + escapeHtml(summary.top_function || 'Keine wiederholte Funktion') + '</strong>';
        if (Number(summary.top_function_count) >= 2) {
            html += '<small>' + escapeHtml(summary.top_function_count) + (Number(summary.top_function_count) === 1 ? ' Einsatz' : ' Einsätze') + '</small>';
        }
        html += '</div>';
        html += '<div class="feu-einsatz-detail-summary-card"><span>Erster Einsatz</span><strong>' + escapeHtml(summary.first_einsatz_date || 'Keine Daten') + '</strong></div>';
        html += '<div class="feu-einsatz-detail-summary-card"><span>Letzter Einsatz</span><strong>' + escapeHtml(summary.last_einsatz_date || 'Keine Daten') + '</strong></div>';
        html += '</div>';

        html += '<section class="feu-einsatz-detail-section">';
        html += '<div class="feu-einsatz-detail-section-head"><h4>Funktionen</h4><span class="description">Wie oft wurde welche Rolle übernommen.</span></div>';
        html += '<div class="feu-einsatz-role-chip-grid">';

        if (funktionen.length) {
            funktionen.forEach(function(item) {
                html += '<div class="feu-einsatz-role-chip"><span>' + escapeHtml(item.funktion || 'Ohne Funktion') + '</span><strong>' + escapeHtml(item.anzahl) + '</strong></div>';
            });
        } else {
            html += '<div class="feu-einsatz-empty-card">Keine Funktionen für dieses Jahr vorhanden.</div>';
        }

        html += '</div></section>';
        html += '<section class="feu-einsatz-detail-section">';
        html += '<div class="feu-einsatz-detail-section-head"><h4>Einsatzverlauf</h4><span class="description">Chronologische Liste aller Teilnahmen im Jahr ' + escapeHtml(selectedYear) + '.</span></div>';
        html += '<div class="feu-einsatz-einsatz-timeline">';

        if (einsaetze.length) {
            einsaetze.forEach(function(item) {
                html += '<article class="feu-einsatz-einsatz-entry">';
                html += '<div class="feu-einsatz-einsatz-entry-top">';
                html += '<span class="feu-einsatz-einsatz-date">' + escapeHtml(item.date_label || '') + '</span>';
                html += '<span class="feu-einsatz-einsatz-role">' + escapeHtml(item.funktion || 'Ohne Funktion') + '</span>';
                html += '</div>';
                html += '<h5>' + escapeHtml(item.post_title || '') + '</h5>';

                if (item.permalink) {
                    html += '<a href="' + escapeHtml(item.permalink) + '" class="button button-small" target="_blank" rel="noopener">Beitrag ansehen</a>';
                }

                html += '</article>';
            });
        } else {
            html += '<div class="feu-einsatz-empty-card">Keine Einsätze für dieses Jahr gefunden.</div>';
        }

        html += '</div></section></div>';

        detailPanel.hidden = false;
        detailContent.innerHTML = html;
    }

    function openParticipantDetails(participantId, participantName) {
        if (!participantId || !detailPanel) {
            return;
        }

        detailRequestId++;
        var requestId = detailRequestId;
        if (detailPanel.hidden) {
            detailReturnFocus = document.activeElement;
        }
        if (participantJump) {
            participantJump.value = String(participantId);
        }

        detailPanel.hidden = false;
        document.body.classList.add('feu-einsatz-participant-dialog-open');
        detailContent.innerHTML = '<div class="feu-einsatz-loading-card">Lade Mannschaftsdetails...</div>';
        document.getElementById('feu-einsatz-close-participant-details').focus();

        jQuery.post(ajaxurl, {
            action: 'feu_einsatz_get_participant_details',
            teilnehmer_id: participantId,
            jahr: selectedYear,
            nonce: '<?php echo esc_js(wp_create_nonce('feu_einsatz_ajax_nonce')); ?>'
        }, function(response) {
            if (requestId !== detailRequestId || detailPanel.hidden) {
                return;
            }
            if (response.success) {
                renderParticipantDetails(response, participantName);
                return;
            }

            var errorMessage = response && response.data && response.data.message
                ? response.data.message
                : 'Fehler beim Laden der Mannschaftsdetails.';

            detailContent.innerHTML = '<div class="feu-einsatz-loading-card">' + escapeHtml(errorMessage) + '</div>';
        }).fail(function() {
            if (requestId !== detailRequestId || detailPanel.hidden) {
                return;
            }
            detailContent.innerHTML = '<div class="feu-einsatz-loading-card">Fehler beim Laden der Mannschaftsdetails.</div>';
        });
    }

    document.querySelectorAll('.feu-einsatz-open-participant-details').forEach(function(button) {
        button.addEventListener('click', function() {
            openParticipantDetails(button.getAttribute('data-participant-id'), button.getAttribute('data-participant-name'));
        });
    });

    var socialReportPeriodSelect = document.getElementById('feu-einsatz-report-period');
    var socialReportCustomFields = document.querySelector('[data-feu-social-report-custom-fields]');
    if (socialReportPeriodSelect && socialReportCustomFields) {
        socialReportPeriodSelect.addEventListener('change', function() {
            socialReportCustomFields.hidden = socialReportPeriodSelect.value !== 'custom';
        });
    }

    function socialReportRoundRect(ctx, x, y, width, height, radius, fill, stroke) {
        var r = Math.min(radius, width / 2, height / 2);
        ctx.beginPath();
        ctx.moveTo(x + r, y);
        ctx.lineTo(x + width - r, y);
        ctx.quadraticCurveTo(x + width, y, x + width, y + r);
        ctx.lineTo(x + width, y + height - r);
        ctx.quadraticCurveTo(x + width, y + height, x + width - r, y + height);
        ctx.lineTo(x + r, y + height);
        ctx.quadraticCurveTo(x, y + height, x, y + height - r);
        ctx.lineTo(x, y + r);
        ctx.quadraticCurveTo(x, y, x + r, y);
        ctx.closePath();
        if (fill) {
            ctx.fill();
        }
        if (stroke) {
            ctx.stroke();
        }
    }

    function fitSocialReportText(ctx, text, maxWidth) {
        var value = String(text || '');
        if (ctx.measureText(value).width <= maxWidth) {
            return value;
        }
        while (value.length > 1 && ctx.measureText(value + '…').width > maxWidth) {
            value = value.slice(0, -1);
        }
        return value + '…';
    }

    function drawSocialReport(canvas, logoImage) {
        var width = 1080;
        var height = 1920;
        var ctx = canvas.getContext('2d');
        var categories = Array.isArray(socialReportData.categories) ? socialReportData.categories : [];
        var rowStart = 690;
        var footerHeight = 112;
        var rowsSpace = height - rowStart - footerHeight - 40;
        var rowHeight = categories.length ? Math.max(30, Math.min(58, rowsSpace / categories.length)) : 58;
        var maxCount = categories.reduce(function(max, item) { return Math.max(max, Number(item.count) || 0); }, 1);

        canvas.width = width;
        canvas.height = height;
        ctx.fillStyle = '#f3f6f9';
        ctx.fillRect(0, 0, width, height);

        var headerGradient = ctx.createLinearGradient(0, 0, width, 600);
        headerGradient.addColorStop(0, '#0b2941');
        headerGradient.addColorStop(1, '#14577f');
        ctx.fillStyle = headerGradient;
        ctx.fillRect(0, 0, width, 590);
        ctx.fillStyle = '#e43c4c';
        ctx.fillRect(64, 64, 148, 12);

        ctx.fillStyle = '#ffffff';
        ctx.textAlign = 'left';
        ctx.textBaseline = 'alphabetic';
        ctx.font = '700 30px Arial, sans-serif';
        ctx.fillText(fitSocialReportText(ctx, socialReportData.organization || 'Freiwillige Feuerwehr', 750), 64, 145);

        if (logoImage && logoImage.complete && logoImage.naturalWidth > 0) {
            var logoSize = 116;
            ctx.save();
            ctx.beginPath();
            ctx.arc(width - 122, 116, logoSize / 2, 0, Math.PI * 2);
            ctx.clip();
            ctx.fillStyle = '#ffffff';
            ctx.fillRect(width - 180, 58, logoSize, logoSize);
            var scale = Math.min(logoSize / logoImage.naturalWidth, logoSize / logoImage.naturalHeight);
            var logoWidth = logoImage.naturalWidth * scale;
            var logoHeight = logoImage.naturalHeight * scale;
            ctx.drawImage(logoImage, width - 122 - logoWidth / 2, 116 - logoHeight / 2, logoWidth, logoHeight);
            ctx.restore();
        }

        ctx.fillStyle = '#c9d9e6';
        ctx.font = '700 24px Arial, sans-serif';
        ctx.letterSpacing = '3px';
        ctx.fillText('EINSATZBERICHT', 64, 255);
        ctx.letterSpacing = '0px';
        ctx.fillStyle = '#ffffff';
        ctx.font = '700 70px Arial, sans-serif';
        ctx.fillText('Einsätze', 64, 345);
        ctx.fillStyle = '#e6eef4';
        ctx.font = '400 32px Arial, sans-serif';
        ctx.fillText(fitSocialReportText(ctx, socialReportData.period || 'Berichtszeitraum', 900), 64, 402);
        ctx.font = '600 27px Arial, sans-serif';
        ctx.fillText(socialReportData.dateRange || '', 64, 450);

        ctx.fillStyle = '#ffffff';
        socialReportRoundRect(ctx, 64, 500, 952, 150, 24, true, false);
        ctx.fillStyle = '#e43c4c';
        socialReportRoundRect(ctx, 64, 500, 14, 150, 7, true, false);
        ctx.fillStyle = '#14577f';
        ctx.font = '700 90px Arial, sans-serif';
        ctx.fillText(new Intl.NumberFormat('de-DE').format(Number(socialReportData.total) || 0), 108, 610);
        ctx.fillStyle = '#526779';
        ctx.font = '700 28px Arial, sans-serif';
        ctx.fillText((Number(socialReportData.total) || 0) === 1 ? 'EINSATZ IN DIESEM ZEITRAUM' : 'EINSÄTZE IN DIESEM ZEITRAUM', 450, 590);

        ctx.fillStyle = '#142c40';
        ctx.font = '700 34px Arial, sans-serif';
        ctx.fillText('Einsätze nach Stichwort', 64, 730);
        ctx.fillStyle = '#647789';
        ctx.font = '400 23px Arial, sans-serif';
        ctx.fillText('Anzahl je Einsatzstichwort', 64, 770);

        if (!categories.length) {
            ctx.fillStyle = '#647789';
            ctx.font = '400 28px Arial, sans-serif';
            ctx.fillText('Keine Einsätze in diesem Zeitraum.', 64, rowStart + 58);
        } else {
            categories.forEach(function(category, index) {
                var y = rowStart + (index * rowHeight);
                var count = Number(category.count) || 0;
                var nameFontSize = rowHeight < 39 ? 19 : 24;
                ctx.fillStyle = '#ffffff';
                socialReportRoundRect(ctx, 64, y, 952, rowHeight - 7, 11, true, false);
                ctx.fillStyle = category.color || '#14577f';
                socialReportRoundRect(ctx, 80, y + 9, 8, Math.max(14, rowHeight - 25), 4, true, false);
                ctx.fillStyle = '#203647';
                ctx.font = '600 ' + nameFontSize + 'px Arial, sans-serif';
                ctx.fillText(fitSocialReportText(ctx, category.name, 450), 108, y + Math.min(rowHeight - 14, 32));
                ctx.fillStyle = '#e8edf1';
                socialReportRoundRect(ctx, 590, y + Math.max(10, (rowHeight - 16) / 2), 300, 13, 7, true, false);
                ctx.fillStyle = category.color || '#14577f';
                socialReportRoundRect(ctx, 590, y + Math.max(10, (rowHeight - 16) / 2), Math.max(count > 0 ? 8 : 0, (count / maxCount) * 300), 13, 7, true, false);
                ctx.fillStyle = '#142c40';
                ctx.font = '700 25px Arial, sans-serif';
                ctx.textAlign = 'right';
                ctx.fillText(new Intl.NumberFormat('de-DE').format(count), 982, y + Math.min(rowHeight - 13, 32));
                ctx.textAlign = 'left';
            });
        }

        ctx.fillStyle = '#e43c4c';
        ctx.fillRect(64, height - footerHeight, width - 128, 2);
        ctx.fillStyle = '#526779';
        ctx.font = '600 23px Arial, sans-serif';
        ctx.fillText(fitSocialReportText(ctx, socialReportData.organization || 'Freiwillige Feuerwehr', 760), 64, height - 58);
        ctx.textAlign = 'right';
        ctx.font = '400 19px Arial, sans-serif';
        ctx.fillText('BERICHT ' + (socialReportData.dateRange || ''), width - 64, height - 58);
        ctx.textAlign = 'left';
    }

    var socialReportDownloadButton = document.getElementById('feu-einsatz-social-report-download');
    if (socialReportDownloadButton) {
        socialReportDownloadButton.addEventListener('click', function() {
            var originalText = socialReportDownloadButton.textContent;
            socialReportDownloadButton.disabled = true;
            socialReportDownloadButton.textContent = 'Bild wird erstellt…';

            var saveCanvas = function(logoImage) {
                try {
                    var canvas = document.createElement('canvas');
                    drawSocialReport(canvas, logoImage);
                    canvas.toBlob(function(blob) {
                        if (!blob) {
                            socialReportDownloadButton.disabled = false;
                            socialReportDownloadButton.textContent = originalText;
                            window.alert('Das Bild konnte nicht erstellt werden.');
                            return;
                        }
                        var link = document.createElement('a');
                        var imageUrl = URL.createObjectURL(blob);
                        link.href = imageUrl;
                        link.download = 'einsatzbericht-' + socialReportData.dateFrom + '-' + socialReportData.dateTo + '.png';
                        document.body.appendChild(link);
                        link.click();
                        link.remove();
                        window.setTimeout(function() { URL.revokeObjectURL(imageUrl); }, 1000);
                        socialReportDownloadButton.disabled = false;
                        socialReportDownloadButton.textContent = originalText;
                    }, 'image/png');
                } catch (error) {
                    socialReportDownloadButton.disabled = false;
                    socialReportDownloadButton.textContent = originalText;
                    window.alert('Das Bild konnte nicht erstellt werden.');
                }
            };

            if (!socialReportData.logoUrl) {
                saveCanvas(null);
                return;
            }
            var logoImage = new Image();
            logoImage.crossOrigin = 'anonymous';
            logoImage.onload = function() { saveCanvas(logoImage); };
            logoImage.onerror = function() { saveCanvas(null); };
            logoImage.src = socialReportData.logoUrl;
        });
    }

    var exportButton = document.getElementById('feu-einsatz-export-statistics-pdf');
    if (exportButton) {
        exportButton.addEventListener('click', exportStatisticsPdf);
    }

    var statisticsPresentationToggle = document.getElementById('feu-einsatz-statistics-presentation-toggle');
    if (statisticsPresentationToggle) {
        statisticsPresentationToggle.addEventListener('click', toggleStatisticsPresentation);
    }

    var statisticsPresentationDeck = document.getElementById('feu-einsatz-statistics-presentation-deck');
    if (statisticsPresentationDeck) {
        var presentationPrev = statisticsPresentationDeck.querySelector('[data-feu-presentation-prev]');
        var presentationNext = statisticsPresentationDeck.querySelector('[data-feu-presentation-next]');
        var presentationClose = statisticsPresentationDeck.querySelector('[data-feu-presentation-close]');

        if (presentationPrev) {
            presentationPrev.addEventListener('click', function() {
                setStatisticsPresentationSlide((parseInt(statisticsPresentationDeck.dataset.currentSlide || '0', 10) || 0) - 1);
            });
        }

        if (presentationNext) {
            presentationNext.addEventListener('click', function() {
                setStatisticsPresentationSlide((parseInt(statisticsPresentationDeck.dataset.currentSlide || '0', 10) || 0) + 1);
            });
        }

        if (presentationClose) {
            presentationClose.addEventListener('click', toggleStatisticsPresentation);
        }
    }

    var participantJump = document.getElementById('feu-einsatz-participant-jump');
    if (participantJump) {
        participantJump.addEventListener('change', function() {
            var participantId = this.value;
            var match = participantLookup.find(function(item) {
                return String(item.id) === String(participantId);
            });

            if (participantId && match) {
                openParticipantDetails(participantId, match.name);
                return;
            }

            closeParticipantDetails();
        });
    }

    var closeParticipantDetailsButton = document.getElementById('feu-einsatz-close-participant-details');
    if (closeParticipantDetailsButton) {
        closeParticipantDetailsButton.addEventListener('click', closeParticipantDetails);
    }
    if (detailPanel) {
        detailPanel.querySelector('[data-feu-participant-detail-backdrop]').addEventListener('click', closeParticipantDetails);
    }

    document.addEventListener('keydown', function(event) {
        if (detailPanel && !detailPanel.hidden && event.key === 'Tab') {
            var focusable = Array.prototype.slice.call(detailPanel.querySelectorAll('button:not([disabled]), a[href], [tabindex="0"]'));
            var first = focusable[0];
            var last = focusable[focusable.length - 1];
            if (first && last && ((event.shiftKey && document.activeElement === first) || (!event.shiftKey && document.activeElement === last))) {
                event.preventDefault();
                (event.shiftKey ? last : first).focus();
            }
            return;
        }
        if (statisticsPresentationDeck && !statisticsPresentationDeck.hidden) {
            if (event.key === 'ArrowRight' || event.key === 'PageDown') {
                event.preventDefault();
                setStatisticsPresentationSlide((parseInt(statisticsPresentationDeck.dataset.currentSlide || '0', 10) || 0) + 1);
                return;
            }

            if (event.key === 'ArrowLeft' || event.key === 'PageUp') {
                event.preventDefault();
                setStatisticsPresentationSlide((parseInt(statisticsPresentationDeck.dataset.currentSlide || '0', 10) || 0) - 1);
                return;
            }

            if (event.key === 'Escape') {
                event.preventDefault();
                toggleStatisticsPresentation();
                return;
            }
        }

        if (event.key === 'Escape' && detailPanel && !detailPanel.hidden) {
            closeParticipantDetails();
        }
    });

    document.addEventListener('fullscreenchange', function() {
        if (!document.fullscreenElement && statisticsPresentationDeck && !statisticsPresentationDeck.hidden) {
            statisticsPresentationDeck.hidden = true;
            document.body.classList.remove('feu-einsatz-statistics-presentation');
        }

        syncStatisticsPresentationState();
    });

    animateStatisticVisuals();

    if (preselectedParticipantId) {
        var selectedParticipant = participantLookup.find(function(item) {
            return item.id === preselectedParticipantId;
        });

        if (selectedParticipant) {
            setActiveTab('participants');
            if (participantJump) {
                participantJump.value = String(preselectedParticipantId);
            }
            openParticipantDetails(preselectedParticipantId, selectedParticipant.name);
            return;
        }
    }

    setActiveTab(activeTab);
});
</script>


