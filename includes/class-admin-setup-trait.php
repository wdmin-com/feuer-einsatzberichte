<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Setup wizard, plugin setup status, settings history, and controlled reset flows.
 *
 * Methods remain part of FEU_Einsatz_Admin while these workflows are moved out
 * of the main admin source file without changing existing hooks.
 */
trait FEU_Einsatz_Admin_Setup_Trait {
    private function is_plugin_setup_status_screen(): bool {
        $screen = function_exists('get_current_screen') ? get_current_screen() : null;
        $screen_id = ($screen && !empty($screen->id)) ? (string) $screen->id : '';

        if ('' !== $screen_id && $this->is_plugin_admin_screen_context($screen_id)) {
            return true;
        }

        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';

        if ('feuer-einsatzberichte' === $page || 0 === strpos($page, 'feu-einsatz-')) {
            return true;
        }

        if ($screen && 'post' === (string) $screen->base) {
            $post_id = isset($_GET['post']) ? absint(wp_unslash($_GET['post'])) : 0;
            $post = $post_id ? get_post($post_id) : null;

            return $post instanceof WP_Post && $this->is_einsatzbericht_post($post);
        }

        return false;
    }

    private function get_plugin_setup_status(): array {
        $settings_url = admin_url('admin.php?page=feu-einsatz-einstellungen');
        $participants_url = admin_url('admin.php?page=feu-einsatz-teilnehmer');
        $new_report_url = admin_url('admin.php?page=feu-einsatz-neuer-bericht');
        $shortcodes_url = add_query_arg('tab', 'shortcodes', $settings_url);
        $items = [];

        $add_item = static function (
            array &$target,
            string $key,
            string $label,
            string $message,
            string $status,
            bool $required,
            string $action_label,
            string $url
        ): void {
            $target[] = [
                'key' => $key,
                'label' => $label,
                'message' => $message,
                'status' => in_array($status, ['ok', 'missing', 'warning'], true) ? $status : 'warning',
                'required' => $required,
                'action_label' => $action_label,
                'url' => $url,
            ];
        };

        $station_street = trim((string) get_option('feu_einsatz_area_station_street', ''));
        $station_postcode = preg_replace('/\D+/', '', (string) get_option('feu_einsatz_area_station_postcode', ''));
        $station_city = trim((string) get_option('feu_einsatz_area_station_city', 'Hamburg'));
        $station_address_complete = '' !== $station_street && preg_match('/^\d{5}$/', $station_postcode) && '' !== $station_city;

        $add_item(
            $items,
            'station_address',
            __('Feuerwehrhaus-Adresse', 'feuer-einsatzberichte'),
            $station_address_complete
                ? sprintf(
                    /* translators: %1$s: street, %2$s: postcode, %3$s: city */
                    __('Gespeichert: %1$s, %2$s %3$s.', 'feuer-einsatzberichte'),
                    $station_street,
                    $station_postcode,
                    $station_city
                )
                : __('Pflicht: Straße, PLZ und Stadt des Feuerwehrhauses eintragen. Diese Daten werden für Karten, Live-Vorschau und Feuerwehrhaus-Markierung genutzt.', 'feuer-einsatzberichte'),
            $station_address_complete ? 'ok' : 'missing',
            true,
            __('Karten-Einstellungen öffnen', 'feuer-einsatzberichte'),
            add_query_arg('tab', 'karten', $settings_url)
        );

        $station_logo_id = absint(get_option('feu_einsatz_area_station_logo_id', 0));
        $station_logo_ok = ($station_logo_id > 0 && (bool) wp_get_attachment_image_url($station_logo_id, 'thumbnail'))
            || (defined('FEU_EINSATZ_PLUGIN_DIR') && file_exists(FEU_EINSATZ_PLUGIN_DIR . 'assets/images/ff-logo.png'));

        $add_item(
            $items,
            'station_logo',
            __('Feuerwehrhaus-Logo', 'feuer-einsatzberichte'),
            $station_logo_ok
                ? __('Logo ist hinterlegt und kann auf Karten/Station-Marker genutzt werden.', 'feuer-einsatzberichte')
                : __('Empfohlen: Logo hinterlegen, damit Feuerwehrhaus-Marker und Admin-Vorschauen eindeutig aussehen.', 'feuer-einsatzberichte'),
            $station_logo_ok ? 'ok' : 'warning',
            false,
            __('Logo hinterlegen', 'feuer-einsatzberichte'),
            add_query_arg('tab', 'karten', $settings_url)
        );

        $selected_categories = FEU_Einsatz_Report_Taxonomy::get_selected_ids();
        $categories_ok = count($selected_categories) > 0;

        $add_item(
            $items,
            'categories',
            __('Einsatzstichworte', 'feuer-einsatzberichte'),
            $categories_ok
                ? sprintf(
                    /* translators: %d: category count */
                    _n('%d Einsatzstichwort ist aktiv.', '%d Einsatzstichworte sind aktiv.', count($selected_categories), 'feuer-einsatzberichte'),
                    count($selected_categories)
                )
                : __('Pflicht: mindestens ein Einsatzstichwort für Einsatzberichte aktivieren.', 'feuer-einsatzberichte'),
            $categories_ok ? 'ok' : 'missing',
            true,
            __('Einsatzstichworte auswählen', 'feuer-einsatzberichte'),
            add_query_arg('tab', 'kategorien', $settings_url)
        );

        $functions = array_values(array_filter(array_map('trim', (array) get_option('feu_einsatz_functions', []))));
        $functions_ok = count($functions) > 0;

        $add_item(
            $items,
            'functions',
            __('Mannschaftsfunktionen', 'feuer-einsatzberichte'),
            $functions_ok
                ? sprintf(
                    /* translators: %d: function count */
                    _n('%d Funktion ist konfiguriert.', '%d Funktionen sind konfiguriert.', count($functions), 'feuer-einsatzberichte'),
                    count($functions)
                )
                : __('Pflicht: Funktionen wie Maschinist, ATF oder Mannschaft anlegen.', 'feuer-einsatzberichte'),
            $functions_ok ? 'ok' : 'missing',
            true,
            __('Funktionen bearbeiten', 'feuer-einsatzberichte'),
            add_query_arg('tab', 'funktionen', $settings_url)
        );

        $participants_count = 0;
        $organizations_count = 0;

        if ($this->db instanceof FEU_Einsatz_Database) {
            $participants = $this->db->get_participants([
                'include_archived' => false,
                'include_deleted' => false,
            ]);
            $organizations = $this->db->get_organizations([
                'include_archived' => false,
            ]);
            $participants_count = is_array($participants) ? count($participants) : 0;
            $organizations_count = is_array($organizations) ? count($organizations) : 0;
        }

        $add_item(
            $items,
            'participants',
            __('Mannschaft', 'feuer-einsatzberichte'),
            $participants_count > 0
                ? sprintf(
                    /* translators: %d: participant count */
                    _n('%d aktives Mannschaftsmitglied ist vorhanden.', '%d aktive Mannschaftsmitglieder sind vorhanden.', $participants_count, 'feuer-einsatzberichte'),
                    $participants_count
                )
                : __('Empfohlen: Mannschaftsmitglieder anlegen, damit sie im ersten Bericht gewählt werden können.', 'feuer-einsatzberichte'),
            $participants_count > 0 ? 'ok' : 'warning',
            false,
            __('Mannschaft verwalten', 'feuer-einsatzberichte'),
            $participants_url
        );

        $add_item(
            $items,
            'organizations',
            __('Kräfte vor Ort', 'feuer-einsatzberichte'),
            $organizations_count > 0
                ? sprintf(
                    /* translators: %d: organization count */
                    _n('%d Organisation ist aktiv.', '%d Organisationen sind aktiv.', $organizations_count, 'feuer-einsatzberichte'),
                    $organizations_count
                )
                : __('Empfohlen: Organisationen/Fahrzeuge für Kräfte vor Ort pflegen.', 'feuer-einsatzberichte'),
            $organizations_count > 0 ? 'ok' : 'warning',
            false,
            __('Organisationen bearbeiten', 'feuer-einsatzberichte'),
            add_query_arg('tab', 'organisationen', $settings_url)
        );

        $auto_map_enabled = 1 === (int) get_option('feu_einsatz_auto_map_image', 1);
        $map_zoom = (int) get_option('feu_einsatz_map_zoom', 16);
        $map_height = (int) get_option('feu_einsatz_map_height', 400);
        $map_settings_ok = $auto_map_enabled && $map_zoom >= 1 && $map_zoom <= 20 && $map_height >= 240;

        $add_item(
            $items,
            'map_generation',
            __('Kartenbild-Erzeugung', 'feuer-einsatzberichte'),
            $map_settings_ok
                ? sprintf(
                    /* translators: %1$d: zoom, %2$d: height */
                    __('Aktiv. Zoom %1$d, Hoehe %2$d px.', 'feuer-einsatzberichte'),
                    $map_zoom,
                    $map_height
                )
                : __('Empfohlen: automatische Kartenbilder aktivieren und Zoom/Hoehe sinnvoll setzen.', 'feuer-einsatzberichte'),
            $map_settings_ok ? 'ok' : 'warning',
            false,
            __('Karten konfigurieren', 'feuer-einsatzberichte'),
            add_query_arg('tab', 'karten', $settings_url)
        );

        $attribution_ok = 1 === (int) get_option('feu_einsatz_map_preview_show_attribution', 1)
            && '' !== trim((string) get_option('feu_einsatz_map_preview_attribution_text', ''));

        $add_item(
            $items,
            'map_attribution',
            __('Karten-Copyright', 'feuer-einsatzberichte'),
            $attribution_ok
                ? __('Copyright/Attribution ist sichtbar konfiguriert.', 'feuer-einsatzberichte')
                : __('Pflicht: Karten-Copyright sichtbar lassen, damit OpenStreetMap/Leaflet korrekt genannt werden.', 'feuer-einsatzberichte'),
            $attribution_ok ? 'ok' : 'missing',
            true,
            __('Copyright prüfen', 'feuer-einsatzberichte'),
            add_query_arg('tab', 'karten', $settings_url)
        );

        $social_networks = FEU_Einsatz_Social_Share_Settings::normalize_social_share_networks(
            get_option('feu_einsatz_social_share_enabled_networks', FEU_Einsatz_Template_Helpers::get_default_social_share_networks())
        );
        $share_logo_id = absint(get_option('feu_einsatz_social_share_logo_id', 0));
        $share_ok = !empty($social_networks);
        $share_logo_ok = $share_logo_id > 0 && (bool) wp_get_attachment_image_url($share_logo_id, 'thumbnail');

        $add_item(
            $items,
            'share',
            __('Teilen / Share-Karte', 'feuer-einsatzberichte'),
            $share_ok && $share_logo_ok
                ? __('Netzwerke und Share-Logo sind konfiguriert.', 'feuer-einsatzberichte')
                : __('Empfohlen: aktive Netzwerke und Logo für Share-Karten prüfen.', 'feuer-einsatzberichte'),
            $share_ok && $share_logo_ok ? 'ok' : 'warning',
            false,
            __('Share-Einstellungen öffnen', 'feuer-einsatzberichte'),
            add_query_arg('tab', 'sozial', $settings_url)
        );

        $watermark_text = trim((string) get_option('feu_einsatz_photo_watermark_text', get_bloginfo('name')));

        $add_item(
            $items,
            'watermark',
            __('Foto-Wasserzeichen', 'feuer-einsatzberichte'),
            '' !== $watermark_text
                ? sprintf(
                    /* translators: %s: watermark text */
                    __('Text gesetzt: %s.', 'feuer-einsatzberichte'),
                    $watermark_text
                )
                : __('Empfohlen: Wasserzeichen-Text setzen, damit Fotos eindeutig zugeordnet bleiben.', 'feuer-einsatzberichte'),
            '' !== $watermark_text ? 'ok' : 'warning',
            false,
            __('Medien-Einstellungen öffnen', 'feuer-einsatzberichte'),
            add_query_arg('tab', 'medien', $settings_url)
        );

        $overview_shortcode = '[feuer_einsatzberichte]';
        $area_shortcode = '[feuer_einsatzgebiet]';

        $add_item(
            $items,
            'shortcodes',
            __('Shortcodes / Seiten', 'feuer-einsatzberichte'),
            sprintf(
                /* translators: %1$s: overview shortcode, %2$s: area shortcode */
                __('Wichtig für Frontend-Seiten: %1$s für Übersicht, %2$s für Einsatzgebiet.', 'feuer-einsatzberichte'),
                $overview_shortcode,
                $area_shortcode
            ),
            'warning',
            false,
            __('Shortcodes ansehen', 'feuer-einsatzberichte'),
            $shortcodes_url
        );

        $critical_missing = 0;
        $warnings = 0;
        $ok = 0;

        foreach ($items as $item) {
            if ('ok' === $item['status']) {
                $ok++;
                continue;
            }

            if (!empty($item['required']) && 'missing' === $item['status']) {
                $critical_missing++;
                continue;
            }

            $warnings++;
        }

        return [
            'complete' => 0 === $critical_missing,
            'critical_missing' => $critical_missing,
            'warnings' => $warnings,
            'ok' => $ok,
            'items' => $items,
            'version' => FEU_EINSATZ_VERSION,
            'settings_url' => $settings_url,
            'new_report_url' => $new_report_url,
        ];
    }

    public function render_setup_required_notice(): void {
        if (!$this->is_plugin_setup_status_screen() || !self::current_user_can_access_plugin_section('settings')) {
            return;
        }

        $current_page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        if (!in_array($current_page, ['feuer-einsatzberichte', 'feu-einsatz-einstellungen'], true)) {
            return;
        }

        $setup_complete = isset($_GET['setup_complete']) && '1' === sanitize_text_field(wp_unslash($_GET['setup_complete']));
        $setup_error = isset($_GET['setup_error']) && '1' === sanitize_text_field(wp_unslash($_GET['setup_error']));
        $setup_postponed = isset($_GET['setup_postponed']) && '1' === sanitize_text_field(wp_unslash($_GET['setup_postponed']));

        if ($setup_complete) {
            echo '<div class="notice notice-success is-dismissible"><p>'
                . esc_html__('Die Ersteinrichtung wurde gespeichert.', 'feuer-einsatzberichte')
                . ' <a href="' . esc_url(admin_url('admin.php?page=feu-einsatz-neuer-bericht')) . '">'
                . esc_html__('Ersten Einsatzbericht erstellen', 'feuer-einsatzberichte') . '</a>'
                . '</p></div>';
        } elseif ($setup_error) {
            echo '<div class="notice notice-error"><p>'
                . esc_html__('Die Ersteinrichtung konnte nicht gespeichert werden. Bitte prüfen Sie Name, Adresse, PLZ, Logo, Einsatzstichworte und gegebenenfalls die Beispieldaten.', 'feuer-einsatzberichte')
                . '</p></div>';
        } elseif ($setup_postponed) {
            echo '<div class="notice notice-info is-dismissible"><p>'
                . esc_html__('Sie können die Ersteinrichtung jederzeit über „Einrichtung öffnen“ fortsetzen.', 'feuer-einsatzberichte')
                . '</p></div>';
        }

        $setup_status = $this->get_plugin_setup_status();

        $wizard_pending = current_user_can('manage_options') && 1 === (int) get_option('feu_einsatz_setup_wizard_pending', 0);
        $fresh_setup = 1 === (int) get_option('feu_einsatz_setup_fresh_install', 0);
        if (!empty($setup_status['complete']) && !($fresh_setup && $wizard_pending)) {
            return;
        }

        $missing_items = array_values(array_filter($setup_status['items'], static function ($item) {
            return !empty($item['required']) && 'missing' === (string) ($item['status'] ?? '');
        }));

        echo '<div class="notice notice-warning feu-einsatz-setup-notice">';
        echo '<p><strong>' . esc_html__('Ersteinrichtung erforderlich', 'feuer-einsatzberichte') . '</strong> ';
        echo esc_html__('Damit Einsatzberichte, Karten und Teilen-Funktionen sauber arbeiten, müssen zuerst die Pflichtdaten gepflegt werden.', 'feuer-einsatzberichte') . '</p>';

        if (!empty($missing_items)) {
            echo '<ul class="feu-einsatz-setup-notice-list">';

            foreach (array_slice($missing_items, 0, 5) as $missing_item) {
                echo '<li>' . esc_html((string) $missing_item['label']) . ': ' . esc_html((string) $missing_item['message']) . '</li>';
            }

            echo '</ul>';
        }

        $setup_url = $wizard_pending ? add_query_arg('setup', '1', (string) $setup_status['settings_url']) : (string) $setup_status['settings_url'];
        echo '<p><a class="button button-primary" href="' . esc_url($setup_url) . '">' . esc_html__('Einrichtung öffnen', 'feuer-einsatzberichte') . '</a></p>';
        echo '</div>';
    }

    public function render_plugin_setup_status_panel(): void {
        if (!$this->is_plugin_setup_status_screen()) {
            return;
        }

        $current_page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        if (!in_array($current_page, ['feuer-einsatzberichte', 'feu-einsatz-einstellungen'], true)) {
            return;
        }

        if (
            !self::current_user_can_access_plugin_section('dashboard')
            && !self::current_user_can_access_plugin_section('settings')
            && !self::current_user_can_access_plugin_section('create_report')
        ) {
            return;
        }

        $setup_status = $this->get_plugin_setup_status();
        $overall_state = !empty($setup_status['complete']) ? 'ok' : 'missing';
        $summary_text = !empty($setup_status['complete'])
            ? __('Pflichtdaten vollständig.', 'feuer-einsatzberichte')
            : sprintf(
                /* translators: %d: missing count */
                _n('%d Pflichtpunkt fehlt.', '%d Pflichtpunkte fehlen.', (int) $setup_status['critical_missing'], 'feuer-einsatzberichte'),
                (int) $setup_status['critical_missing']
            );
        ?>
        <details class="feu-admin-status-disclosure is-<?php echo esc_attr($overall_state); ?>">
            <summary><?php esc_html_e('Plugin-Status', 'feuer-einsatzberichte'); ?> <span><?php echo esc_html($summary_text); ?></span></summary>
            <section id="feu-plugin-status-panel" class="feu-admin-status-content">
                <div class="feu-plugin-status-panel-header">
                    <div>
                        <p><?php echo esc_html(sprintf(__('Version %s', 'feuer-einsatzberichte'), (string) $setup_status['version'])); ?></p>
                    </div>
                </div>

                <div class="feu-plugin-status-legend">
                    <span><i class="feu-plugin-status-dot is-ok"></i><?php esc_html_e('OK', 'feuer-einsatzberichte'); ?></span>
                    <span><i class="feu-plugin-status-dot is-warning"></i><?php esc_html_e('Empfohlen', 'feuer-einsatzberichte'); ?></span>
                    <span><i class="feu-plugin-status-dot is-missing"></i><?php esc_html_e('Fehlt', 'feuer-einsatzberichte'); ?></span>
                </div>

                <div class="feu-plugin-status-list">
                    <?php foreach ($setup_status['items'] as $item) : ?>
                        <?php
                        $item_status = (string) ($item['status'] ?? 'warning');
                        $icon_class = 'ok' === $item_status ? 'ti ti-check' : ('missing' === $item_status ? 'ti ti-x' : 'ti ti-alert-triangle');
                        ?>
                        <article class="feu-plugin-status-item is-<?php echo esc_attr($item_status); ?>">
                            <span class="feu-plugin-status-item-icon"><span class="<?php echo esc_attr($icon_class); ?>" aria-hidden="true"></span></span>
                            <div class="feu-plugin-status-item-body">
                                <h3><?php echo esc_html((string) $item['label']); ?></h3>
                                <p><?php echo esc_html((string) $item['message']); ?></p>
                                <?php if (!empty($item['url'])) : ?>
                                    <a href="<?php echo esc_url((string) $item['url']); ?>"><?php echo esc_html((string) $item['action_label']); ?></a>
                                <?php endif; ?>
                            </div>
                        </article>
                    <?php endforeach; ?>
                </div>

                <div class="feu-plugin-status-recommendations">
                    <strong><?php esc_html_e('Empfohlene Reihenfolge', 'feuer-einsatzberichte'); ?></strong>
                    <ol>
                        <li><?php esc_html_e('Feuerwehrhaus-Adresse und Logo unter Einstellungen > Karten pflegen.', 'feuer-einsatzberichte'); ?></li>
                        <li><?php esc_html_e('Einsatzstichworte und Funktionen festlegen.', 'feuer-einsatzberichte'); ?></li>
                        <li><?php esc_html_e('Mannschaftsmitglieder und Kräfte vor Ort anlegen.', 'feuer-einsatzberichte'); ?></li>
                        <li><?php esc_html_e('Share-Karte, Wasserzeichen und Shortcode-Seiten prüfen.', 'feuer-einsatzberichte'); ?></li>
                    </ol>
                </div>
            </section>
        </details>
        <?php
        $fresh_setup = 1 === (int) get_option('feu_einsatz_setup_fresh_install', 0);
        $setup_requested = '1' === ($_GET['setup'] ?? '') || '1' === ($_GET['setup_error'] ?? '');
        $show_setup_wizard = current_user_can('manage_options')
            && $setup_requested
            && 1 === (int) get_option('feu_einsatz_setup_wizard_pending', 0)
            && ($fresh_setup || empty($setup_status['complete']))
            && in_array($current_page, ['feuer-einsatzberichte', 'feu-einsatz-einstellungen'], true);
        ?>
        <?php if ($show_setup_wizard) : ?>
            <?php
            $wizard_taxonomy = FEU_Einsatz_Report_Taxonomy::enabled() ? FEU_Einsatz_Report_Taxonomy::TAXONOMY : 'category';
            $wizard_root = FEU_Einsatz_Report_Taxonomy::find_root_term($wizard_taxonomy);
            $wizard_categories = $wizard_root && !is_wp_error($wizard_root)
                ? get_terms(['taxonomy' => $wizard_taxonomy, 'hide_empty' => false, 'parent' => (int) $wizard_root->term_id])
                : [];
            $wizard_categories = is_wp_error($wizard_categories) ? [] : $wizard_categories;
            $wizard_defaults = $fresh_setup ? FEU_Einsatz_Installer::get_default_categories() : [];
            $wizard_saved = get_transient('feu_einsatz_setup_input_' . get_current_user_id());
            $wizard_saved = is_array($wizard_saved) ? $wizard_saved : [];
            $wizard_value = static function (string $key, $fallback = '') use ($wizard_saved) {
                return isset($wizard_saved[$key]) ? $wizard_saved[$key] : $fallback;
            };
            $wizard_logo_id = absint($wizard_value('feu_einsatz_area_station_logo_id', get_option('feu_einsatz_area_station_logo_id', 0)));
            $wizard_logo_url = $wizard_logo_id ? wp_get_attachment_image_url($wizard_logo_id, 'medium') : '';
            if (!$wizard_logo_url) {
                $wizard_logo_url = FEU_EINSATZ_PLUGIN_URL . 'assets/images/ff-logo.png';
            }
            ?>
            <div class="feu-einsatz-setup-wizard" role="dialog" aria-modal="true" aria-labelledby="feu-einsatz-setup-wizard-title" data-feu-setup-wizard>
                <div class="feu-einsatz-setup-wizard-card">
                    <form id="feu-einsatz-setup-wizard-form" method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
                        <input type="hidden" name="action" value="feu_einsatz_complete_setup" />
                        <input type="hidden" name="feu_einsatz_setup_step" value="<?php echo esc_attr((int) ($wizard_saved['resume_step'] ?? 0)); ?>" data-feu-setup-current-step />
                        <?php wp_nonce_field('feu_einsatz_complete_setup', 'feu_einsatz_setup_nonce'); ?>
                        <button type="submit" name="feu_einsatz_setup_intent" value="complete" class="screen-reader-text" tabindex="-1" aria-hidden="true"><?php esc_html_e('Einrichtung abschließen', 'feuer-einsatzberichte'); ?></button>
                        <button type="submit" name="feu_einsatz_setup_intent" value="later" class="feu-einsatz-setup-wizard-close" formnovalidate aria-label="<?php esc_attr_e('Ersteinrichtung schließen und später fortsetzen', 'feuer-einsatzberichte'); ?>">
                            <span class="ti ti-x" aria-hidden="true"></span>
                        </button>

                        <header class="feu-einsatz-setup-wizard-head">
                            <h2 id="feu-einsatz-setup-wizard-title"><?php esc_html_e('Ersteinrichtung', 'feuer-einsatzberichte'); ?></h2>
                            <p><?php esc_html_e('In wenigen Schritten ist das Plugin bereit für den ersten Einsatzbericht.', 'feuer-einsatzberichte'); ?></p>
                        </header>

                        <ol class="feu-einsatz-setup-wizard-progress" aria-label="<?php esc_attr_e('Schritte der Ersteinrichtung', 'feuer-einsatzberichte'); ?>">
                            <li data-feu-setup-progress="0"><span>1</span><?php esc_html_e('Feuerwehrhaus', 'feuer-einsatzberichte'); ?></li>
                            <li data-feu-setup-progress="1"><span>2</span><?php esc_html_e('Einsatzstichworte', 'feuer-einsatzberichte'); ?></li>
                            <li data-feu-setup-progress="2"><span>3</span><?php esc_html_e('Erster Bericht', 'feuer-einsatzberichte'); ?></li>
                        </ol>

                        <?php if (isset($_GET['setup_error'])) : ?>
                            <p class="feu-einsatz-setup-wizard-error" role="alert"><?php echo esc_html($wizard_saved['error_message'] ?? __('Bitte prüfen Sie die Pflichtangaben. Die Einrichtung ist noch nicht abgeschlossen.', 'feuer-einsatzberichte')); ?></p>
                        <?php endif; ?>

                        <div class="feu-einsatz-setup-wizard-section" data-feu-setup-step="0">
                            <h3><?php esc_html_e('Feuerwehrhaus-Adresse', 'feuer-einsatzberichte'); ?></h3>
                            <p class="description"><?php esc_html_e('Diese Angaben werden für Karten, Live-Vorschau und die Feuerwehrhaus-Markierung verwendet.', 'feuer-einsatzberichte'); ?></p>
                            <label><span><?php esc_html_e('Name der Feuerwehr', 'feuer-einsatzberichte'); ?></span>
                                <input type="text" name="feu_einsatz_area_station_name" required autocomplete="organization" value="<?php echo esc_attr($wizard_value('feu_einsatz_area_station_name', get_option('feu_einsatz_area_station_name', '') ?: get_bloginfo('name'))); ?>" />
                            </label>
                            <label><span><?php esc_html_e('Straße und Hausnummer', 'feuer-einsatzberichte'); ?></span>
                                <input type="text" name="feu_einsatz_area_station_street" required autocomplete="street-address" placeholder="<?php esc_attr_e('Musterstraße 1', 'feuer-einsatzberichte'); ?>" value="<?php echo esc_attr($wizard_value('feu_einsatz_area_station_street', get_option('feu_einsatz_area_station_street', ''))); ?>" />
                            </label>
                            <div class="feu-einsatz-setup-wizard-grid">
                                <label><span><?php esc_html_e('PLZ', 'feuer-einsatzberichte'); ?></span><input type="text" name="feu_einsatz_area_station_postcode" required pattern="[0-9]{5}" maxlength="5" inputmode="numeric" autocomplete="postal-code" value="<?php echo esc_attr($wizard_value('feu_einsatz_area_station_postcode', get_option('feu_einsatz_area_station_postcode', ''))); ?>" /></label>
                                <label><span><?php esc_html_e('Stadt', 'feuer-einsatzberichte'); ?></span><input type="text" name="feu_einsatz_area_station_city" required autocomplete="address-level2" value="<?php echo esc_attr($wizard_value('feu_einsatz_area_station_city', $fresh_setup ? '' : get_option('feu_einsatz_area_station_city', ''))); ?>" /></label>
                            </div>
                            <div class="feu-einsatz-setup-wizard-logo">
                                <img data-feu-setup-logo-preview src="<?php echo esc_url($wizard_logo_url); ?>" alt="" />
                                <div><strong><?php esc_html_e('Logo des Feuerwehrhauses', 'feuer-einsatzberichte'); ?></strong><p><?php esc_html_e('Optional. Ohne eigenes Logo wird das mitgelieferte Feuerwehr-Logo verwendet.', 'feuer-einsatzberichte'); ?></p>
                                    <input type="hidden" name="feu_einsatz_area_station_logo_id" value="<?php echo esc_attr($wizard_logo_id); ?>" data-feu-setup-logo-id />
                                    <button type="button" class="button" data-feu-setup-logo-select><?php esc_html_e('Logo auswählen', 'feuer-einsatzberichte'); ?></button>
                                    <button type="button" class="button button-link" data-feu-setup-logo-remove><?php esc_html_e('Standardlogo verwenden', 'feuer-einsatzberichte'); ?></button>
                                </div>
                            </div>
                        </div>

                        <fieldset class="feu-einsatz-setup-wizard-section" data-feu-setup-step="1"><legend><?php esc_html_e('Einsatzstichworte', 'feuer-einsatzberichte'); ?></legend>
                            <p class="description"><?php esc_html_e('Wählen Sie mindestens ein Stichwort. Auf einer neuen Installation werden nur die ausgewählten Kategorien angelegt.', 'feuer-einsatzberichte'); ?></p>
                            <div class="feu-einsatz-setup-wizard-category-actions"><button type="button" class="button button-link" data-feu-setup-select-all><?php esc_html_e('Alle auswählen', 'feuer-einsatzberichte'); ?></button><button type="button" class="button button-link" data-feu-setup-select-none><?php esc_html_e('Auswahl aufheben', 'feuer-einsatzberichte'); ?></button><span data-feu-setup-category-count></span></div>
                            <div class="feu-einsatz-setup-wizard-categories">
                                <?php if ($fresh_setup) : foreach ($wizard_defaults as $slug => $description) : ?>
                                    <label class="feu-einsatz-setup-wizard-check"><input type="checkbox" name="feu_einsatz_setup_default_categories[]" value="<?php echo esc_attr(sanitize_title($slug)); ?>" <?php checked(in_array(sanitize_title($slug), (array) $wizard_value('feu_einsatz_setup_default_categories', array_map('sanitize_title', array_keys($wizard_defaults))), true)); ?> /> <span><strong><?php echo esc_html($slug); ?></strong><small><?php echo esc_html($description); ?></small></span></label>
                                <?php endforeach; else : foreach ((array) $wizard_categories as $category) : ?>
                                    <label class="feu-einsatz-setup-wizard-check"><input type="checkbox" name="feu_einsatz_categories[]" value="<?php echo esc_attr((int) $category->term_id); ?>" <?php checked(in_array((int) $category->term_id, (array) $wizard_value('feu_einsatz_categories', FEU_Einsatz_Report_Taxonomy::get_selected_ids()), true)); ?> /> <span><strong><?php echo esc_html($category->name); ?></strong><small><?php echo esc_html($category->description); ?></small></span></label>
                                <?php endforeach; endif; ?>
                            </div>
                        </fieldset>

                        <fieldset class="feu-einsatz-setup-wizard-section feu-einsatz-setup-wizard-examples" data-feu-setup-step="2"><legend><?php esc_html_e('Bereit für den ersten Bericht', 'feuer-einsatzberichte'); ?></legend>
                            <p class="description"><?php esc_html_e('Karten, Einsatzstichworte und Feuerwehrhaus sind danach vorbereitet. Für einen echten Bericht brauchen Sie Einsatzort, Datum, Uhrzeit und ein Einsatzstichwort.', 'feuer-einsatzberichte'); ?></p>
                            <p class="description"><?php esc_html_e('Optional können Sie sichere Testdaten anlegen. Der Einsatzbericht wird nur als Entwurf gespeichert.', 'feuer-einsatzberichte'); ?></p>
                            <label class="feu-einsatz-setup-wizard-check"><input type="checkbox" name="feu_einsatz_create_sample_report" value="1" <?php checked((int) $wizard_value('feu_einsatz_create_sample_report', 0), 1); ?> /> <span><?php esc_html_e('Ersten Einsatzbericht als Beispiel anlegen', 'feuer-einsatzberichte'); ?></span></label>
                            <div class="feu-einsatz-setup-wizard-grid">
                                <label><span><?php esc_html_e('Beispielstraße', 'feuer-einsatzberichte'); ?></span><input type="text" name="feu_einsatz_sample_street" value="<?php echo esc_attr($wizard_value('feu_einsatz_sample_street')); ?>" placeholder="Musterstraße 1" /></label>
                                <label><span><?php esc_html_e('Beispiel-PLZ', 'feuer-einsatzberichte'); ?></span><input type="text" name="feu_einsatz_sample_postcode" value="<?php echo esc_attr($wizard_value('feu_einsatz_sample_postcode')); ?>" pattern="[0-9]{5}" maxlength="5" inputmode="numeric" placeholder="22525" /></label>
                            </div>
                            <label><span><?php esc_html_e('Beispielstadt', 'feuer-einsatzberichte'); ?></span><input type="text" name="feu_einsatz_sample_city" value="<?php echo esc_attr($wizard_value('feu_einsatz_sample_city')); ?>" placeholder="Hamburg" /></label>
                            <label class="feu-einsatz-setup-wizard-check"><input type="checkbox" name="feu_einsatz_create_sample_participant" value="1" <?php checked((int) $wizard_value('feu_einsatz_create_sample_participant', 0), 1); ?> /> <span><?php esc_html_e('Erstes Mannschaftsmitglied als Beispiel anlegen', 'feuer-einsatzberichte'); ?></span></label>
                            <div class="feu-einsatz-setup-wizard-grid">
                                <label><span><?php esc_html_e('Vorname', 'feuer-einsatzberichte'); ?></span><input type="text" name="feu_einsatz_sample_first_name" value="<?php echo esc_attr($wizard_value('feu_einsatz_sample_first_name')); ?>" placeholder="Max" /></label>
                                <label><span><?php esc_html_e('Nachname', 'feuer-einsatzberichte'); ?></span><input type="text" name="feu_einsatz_sample_last_name" value="<?php echo esc_attr($wizard_value('feu_einsatz_sample_last_name')); ?>" placeholder="Mustermann" /></label>
                            </div>
                        </fieldset>

                        <footer class="feu-einsatz-setup-wizard-actions">
                            <p><?php esc_html_e('„Später“ blendet den Assistenten für 24 Stunden aus. Bereits gespeicherte Plugin-Einstellungen bleiben erhalten.', 'feuer-einsatzberichte'); ?></p>
                            <div>
                                <button type="submit" name="feu_einsatz_setup_intent" value="later" class="button button-secondary" formnovalidate><?php esc_html_e('Später einrichten', 'feuer-einsatzberichte'); ?></button>
                                <button type="button" class="button button-secondary" data-feu-setup-prev hidden><?php esc_html_e('Zurück', 'feuer-einsatzberichte'); ?></button>
                                <button type="button" class="button button-primary" data-feu-setup-next><?php esc_html_e('Weiter', 'feuer-einsatzberichte'); ?></button>
                                <button type="submit" name="feu_einsatz_setup_intent" value="complete" class="button button-primary" data-feu-setup-finish><?php esc_html_e('Einrichtung abschließen', 'feuer-einsatzberichte'); ?></button>
                            </div>
                        </footer>
                    </form>
                </div>
            </div>
        <?php endif; ?>
        <?php
    }

    public function handle_setup_wizard(): void {
        if (!current_user_can('manage_options') || !check_admin_referer('feu_einsatz_complete_setup', 'feu_einsatz_setup_nonce')) {
            wp_die(esc_html__('Sicherheitsprüfung fehlgeschlagen.', 'feuer-einsatzberichte'));
        }

        $setup_intent = sanitize_key(wp_unslash($_POST['feu_einsatz_setup_intent'] ?? 'complete'));
        $name = sanitize_text_field(wp_unslash($_POST['feu_einsatz_area_station_name'] ?? ''));
        $street = sanitize_text_field(wp_unslash($_POST['feu_einsatz_area_station_street'] ?? ''));
        $postcode = preg_replace('/\D+/', '', (string) wp_unslash($_POST['feu_einsatz_area_station_postcode'] ?? ''));
        $city = sanitize_text_field(wp_unslash($_POST['feu_einsatz_area_station_city'] ?? ''));
        $logo_id = absint(wp_unslash($_POST['feu_einsatz_area_station_logo_id'] ?? 0));
        $fresh_setup = 1 === (int) get_option('feu_einsatz_setup_fresh_install', 0);
        $raw_default_slugs = wp_unslash($_POST['feu_einsatz_setup_default_categories'] ?? []);
        $default_slugs = [];
        foreach ((array) $raw_default_slugs as $raw_slug) {
            if (is_string($raw_slug)) {
                $default_slugs[] = sanitize_title($raw_slug);
            }
        }
        $default_slugs = array_values(array_unique($default_slugs));
        $existing_ids = array_values(array_unique(array_filter(array_map('absint', (array) wp_unslash($_POST['feu_einsatz_categories'] ?? [])))));
        $sample_report = '1' === (string) ($_POST['feu_einsatz_create_sample_report'] ?? '');
        $sample_participant = '1' === (string) ($_POST['feu_einsatz_create_sample_participant'] ?? '');
        $sample_street = sanitize_text_field(wp_unslash($_POST['feu_einsatz_sample_street'] ?? ''));
        $sample_postcode = preg_replace('/\D+/', '', (string) wp_unslash($_POST['feu_einsatz_sample_postcode'] ?? ''));
        $sample_city = sanitize_text_field(wp_unslash($_POST['feu_einsatz_sample_city'] ?? ''));
        $sample_first_name = sanitize_text_field(wp_unslash($_POST['feu_einsatz_sample_first_name'] ?? ''));
        $sample_last_name = sanitize_text_field(wp_unslash($_POST['feu_einsatz_sample_last_name'] ?? ''));
        $wizard_input = [
            'feu_einsatz_area_station_name' => $name,
            'feu_einsatz_area_station_street' => $street,
            'feu_einsatz_area_station_postcode' => $postcode,
            'feu_einsatz_area_station_city' => $city,
            'feu_einsatz_area_station_logo_id' => $logo_id,
            'feu_einsatz_setup_default_categories' => $default_slugs,
            'feu_einsatz_categories' => $existing_ids,
            'feu_einsatz_create_sample_report' => (int) $sample_report,
            'feu_einsatz_create_sample_participant' => (int) $sample_participant,
            'feu_einsatz_sample_street' => $sample_street,
            'feu_einsatz_sample_postcode' => $sample_postcode,
            'feu_einsatz_sample_city' => $sample_city,
            'feu_einsatz_sample_first_name' => $sample_first_name,
            'feu_einsatz_sample_last_name' => $sample_last_name,
        ];
        if ('later' === $setup_intent) {
            $wizard_input['resume_step'] = min(2, absint($_POST['feu_einsatz_setup_step'] ?? 0));
            set_transient('feu_einsatz_setup_input_' . get_current_user_id(), $wizard_input, DAY_IN_SECONDS);
            delete_option('feu_einsatz_setup_redirect_pending');
            wp_safe_redirect(admin_url('admin.php?page=feuer-einsatzberichte&setup_postponed=1'));
            exit;
        }
        $allowed_slugs = array_map('sanitize_title', array_keys(FEU_Einsatz_Installer::get_default_categories()));
        $category_choice_valid = $fresh_setup
            ? !empty($default_slugs) && !array_diff($default_slugs, $allowed_slugs)
            : !empty($existing_ids);
        $logo_valid = 0 === $logo_id || ('attachment' === get_post_type($logo_id)
            && in_array((string) get_post_mime_type($logo_id), ['image/png', 'image/jpeg', 'image/webp', 'image/gif', 'image/avif'], true));
        if ('' === $name || '' === $street || !preg_match('/^\d{5}$/', $postcode) || '' === $city || !$logo_valid || !$category_choice_valid
            || ($sample_report && ('' === $sample_street || !preg_match('/^\d{5}$/', $sample_postcode) || '' === $sample_city))
            || ($sample_participant && ('' === $sample_first_name || '' === $sample_last_name))) {
            $this->fail_setup_wizard($wizard_input);
        }

        if ($fresh_setup) {
            $installed = FEU_Einsatz_Installer::install_default_categories($default_slugs);
            if (is_wp_error($installed)) {
                $this->fail_setup_wizard($wizard_input, $installed->get_error_message());
            }
            $categories = array_values(array_unique(array_filter(array_map('absint', $installed['selected_ids'] ?? []))));
            if (!$categories) {
                $this->fail_setup_wizard($wizard_input);
            }
            update_option('feu_einsatz_categories', $categories, false);
            $activated = FEU_Einsatz_Installer::activate_fresh_keyword_taxonomy($categories);
            if (is_wp_error($activated)) {
                $this->fail_setup_wizard($wizard_input, $activated->get_error_message());
            }
            if (FEU_Einsatz_Report_Taxonomy::enabled()) {
                $categories = FEU_Einsatz_Report_Taxonomy::get_selected_ids();
            }
        } else {
            $taxonomy = FEU_Einsatz_Report_Taxonomy::enabled() ? FEU_Einsatz_Report_Taxonomy::TAXONOMY : 'category';
            $root_term = FEU_Einsatz_Report_Taxonomy::find_root_term($taxonomy);
            $categories = array_values(array_filter($existing_ids, static function ($term_id) use ($taxonomy, $root_term) {
                $term = get_term((int) $term_id, $taxonomy);
                return $term instanceof WP_Term && $root_term instanceof WP_Term
                    && (int) $term->term_id !== (int) $root_term->term_id
                    && term_is_ancestor_of((int) $root_term->term_id, (int) $term->term_id, $taxonomy);
            }));
            if (!$categories) {
                $this->fail_setup_wizard($wizard_input);
            }
        }
        update_option('feu_einsatz_area_station_name', $name);
        update_option('feu_einsatz_area_station_street', $street);
        update_option('feu_einsatz_area_station_postcode', $postcode);
        update_option('feu_einsatz_area_station_city', $city);
        update_option('feu_einsatz_area_station_logo_id', $logo_id);
        update_option(FEU_Einsatz_Report_Taxonomy::enabled() ? FEU_Einsatz_Report_Taxonomy::SELECTED_OPTION : 'feu_einsatz_categories', $categories);
        $this->create_setup_examples(
            $sample_report,
            $sample_participant,
            $sample_street,
            $sample_postcode,
            $sample_city,
            $sample_first_name,
            $sample_last_name,
            $categories
        );
        update_option('feu_einsatz_setup_wizard_pending', 0, false);
        delete_option('feu_einsatz_setup_fresh_install');
        delete_option('feu_einsatz_setup_redirect_pending');
        delete_option('feu_einsatz_setup_wizard_snoozed_until');
        delete_transient('feu_einsatz_setup_input_' . get_current_user_id());
        wp_safe_redirect(admin_url('admin.php?page=feuer-einsatzberichte&setup_complete=1'));
        exit;
    }

    private function fail_setup_wizard(array $input, string $message = ''): void {
        if ('' !== $message) {
            $input['error_message'] = sanitize_text_field($message);
        }
        set_transient('feu_einsatz_setup_input_' . get_current_user_id(), $input, 10 * MINUTE_IN_SECONDS);
        wp_safe_redirect(admin_url('admin.php?page=feuer-einsatzberichte&setup_error=1'));
        exit;
    }

    public function save_settings_snapshot(array $settings): void {
        if (!current_user_can('manage_options') || empty($settings)) {
            return;
        }

        $history = get_option('feu_einsatz_settings_history', []);
        $history = is_array($history) ? $history : [];
        $latest_settings = is_array($history[0]['settings'] ?? null) ? $history[0]['settings'] : [];
        if (!empty($latest_settings) && wp_json_encode($latest_settings) === wp_json_encode($settings)) {
            return;
        }
        array_unshift($history, [
            'id' => wp_generate_uuid4(),
            'created_at' => current_time('mysql'),
            'user_id' => get_current_user_id(),
            'settings' => $settings,
        ]);

        update_option('feu_einsatz_settings_history', array_slice($history, 0, 10), false);
    }

    public function get_settings_history(): array {
        if (!current_user_can('manage_options')) {
            return [];
        }

        $history = get_option('feu_einsatz_settings_history', []);
        return is_array($history) ? array_values($history) : [];
    }

    public function restore_latest_settings_snapshot(): bool {
        if (!current_user_can('manage_options')) {
            return false;
        }

        $history = $this->get_settings_history();
        $snapshot = array_shift($history);
        $settings = is_array($snapshot) && is_array($snapshot['settings'] ?? null) ? $snapshot['settings'] : [];

        if (empty($settings)) {
            return false;
        }

        $current_settings = [];
        foreach ($settings as $key => $value) {
            $key = sanitize_key((string) $key);
            if (0 !== strpos($key, 'feu_einsatz_') || in_array($key, ['feu_einsatz_version', 'feu_einsatz_schema_version'], true)) {
                continue;
            }
            $current_settings[$key] = get_option($key);
            update_option($key, $value, false);
        }

        if (!empty($current_settings)) {
            array_unshift($history, [
                'id' => wp_generate_uuid4(),
                'created_at' => current_time('mysql'),
                'user_id' => get_current_user_id(),
                'settings' => $current_settings,
            ]);
        }
        update_option('feu_einsatz_settings_history', array_slice($history, 0, 10), false);
        $this->db->invalidate_statistics_dashboard_cache();
        return true;
    }

    public function generate_factory_reset_code(): string {
        if (!current_user_can('manage_options')) {
            return '';
        }

        $user_id = get_current_user_id();
        $last_hash = (string) get_user_meta($user_id, 'feu_einsatz_last_factory_reset_code_hash', true);
        do {
            $code = (string) random_int(1000000, 9999999);
        } while ('' !== $last_hash && wp_check_password($code, $last_hash));

        $code_hash = wp_hash_password($code);
        update_user_meta($user_id, 'feu_einsatz_last_factory_reset_code_hash', $code_hash);
        set_transient(
            'feu_einsatz_factory_reset_' . $user_id,
            $code_hash,
            10 * MINUTE_IN_SECONDS
        );
        return $code;
    }

    public function reset_settings_with_code(string $code): bool {
        return !is_wp_error($this->purge_selected_data_with_code($code, ['settings']));
    }

    private function consume_factory_reset_code(string $code): bool {
        if (!current_user_can('manage_options') || !preg_match('/^\d{7}$/', $code)) {
            return false;
        }

        $transient_key = 'feu_einsatz_factory_reset_' . get_current_user_id();
        $stored_hash = (string) get_transient($transient_key);
        if ('' === $stored_hash || !wp_check_password($code, $stored_hash)) {
            return false;
        }

        delete_transient($transient_key);
        return true;
    }

    /**
     * Permanently removes only the explicitly selected plugin data sections.
     *
     * @param string[] $sections
     * @return array<string,mixed>|WP_Error
     */
    public function purge_selected_data_with_code(string $code, array $sections) {
        $allowed_sections = ['participants', 'reports', 'statistics', 'settings', 'logs', 'archives'];
        $sections = array_values(array_unique(array_intersect(
            $allowed_sections,
            array_map('sanitize_key', $sections)
        )));

        if (empty($sections)) {
            return new WP_Error('no_purge_sections', __('Bitte wählen Sie mindestens einen Datenbereich aus.', 'feuer-einsatzberichte'));
        }

        if (!$this->consume_factory_reset_code($code)) {
            return new WP_Error('invalid_purge_code', __('Der Sicherheitscode ist ungültig oder abgelaufen.', 'feuer-einsatzberichte'));
        }

        global $wpdb;
        $actor = wp_get_current_user();
        $result = [
            'sections' => $sections,
            'counts' => [],
        ];

        if (in_array('reports', $sections, true)) {
            $deleted_reports = 0;
            do {
                $report_ids = get_posts([
                    'post_type' => FEU_Einsatz_Report_Post_Type::readable_post_types(),
                    'post_status' => array_keys(get_post_stati()),
                    'posts_per_page' => 100,
                    'fields' => 'ids',
                    'no_found_rows' => true,
                    'suppress_filters' => true,
                    'orderby' => 'ID',
                    'order' => 'ASC',
                    'meta_query' => [
                        [
                            'key' => '_feu_einsatz_einsatzbericht',
                            'value' => '1',
                            'compare' => '=',
                        ],
                    ],
                ]);

                $batch_deleted = 0;
                foreach (array_map('absint', (array) $report_ids) as $report_id) {
                    $this->db->save_participant_stats($report_id, []);
                    $this->delete_generated_map_assets($report_id);
                    if (wp_delete_post($report_id, true)) {
                        $deleted_reports++;
                        $batch_deleted++;
                    }
                }
            } while (!empty($report_ids) && $batch_deleted > 0);
            $result['counts']['reports'] = $deleted_reports;
        }

        if (in_array('participants', $sections, true)) {
            delete_post_meta_by_key('_feu_einsatz_teilnehmer');
        }

        if (in_array('archives', $sections, true)) {
            $backup_manager = Feuer_Einsatzberichte_Core::get_instance()->get_backup();
            $result['counts']['archive_files'] = $backup_manager instanceof FEU_Einsatz_Backup_Manager
                ? $backup_manager->purge_all_archive_files()
                : 0;
        }

        $database_sections = array_values(array_intersect($sections, ['participants', 'statistics', 'logs', 'archives']));
        $result['counts'] = array_merge($result['counts'], $this->db->purge_data_sections($database_sections));

        if (in_array('settings', $sections, true)) {
            $settings_pattern = $wpdb->esc_like('feu_einsatz_') . '%';
            $result['counts']['settings'] = (int) $wpdb->get_var(
                $wpdb->prepare(
                    "SELECT COUNT(*) FROM {$wpdb->options} WHERE option_name LIKE %s",
                    $settings_pattern
                )
            );
            FEU_Einsatz_Installer::purge_settings_for_fresh_start();
        }

        $this->db->invalidate_statistics_dashboard_cache();

        $section_labels = [
            'participants' => __('Mannschaft', 'feuer-einsatzberichte'),
            'reports' => __('Einsatzberichte', 'feuer-einsatzberichte'),
            'statistics' => __('Statistik', 'feuer-einsatzberichte'),
            'settings' => __('Einstellungen', 'feuer-einsatzberichte'),
            'logs' => __('Protokolle', 'feuer-einsatzberichte'),
            'archives' => __('Archive', 'feuer-einsatzberichte'),
        ];
        $selected_labels = array_map(static function ($section) use ($section_labels) {
            return $section_labels[$section] ?? $section;
        }, $sections);

        FEU_Einsatz_Logger::log(
            'data_purge_completed',
            'plugin_data',
            0,
            sprintf(__('Datenbereiche dauerhaft gelöscht: %s', 'feuer-einsatzberichte'), implode(', ', $selected_labels)),
            [
                'sections' => $sections,
                'counts' => $result['counts'],
                'performed_by_user_id' => (int) $actor->ID,
                'performed_by_user_login' => (string) $actor->user_login,
                'performed_by_display_name' => (string) $actor->display_name,
            ]
        );

        return $result;
    }

    private function create_setup_examples(bool $create_report, bool $create_participant, string $street, string $postcode, string $city, string $first_name, string $last_name, array $categories): void {
        $street = '' !== trim($street) ? trim($street) : 'Musterstraße 1';
        $postcode = preg_match('/^\d{5}$/', $postcode) ? $postcode : '22525';
        $city = '' !== trim($city) ? trim($city) : 'Hamburg';
        if ($create_participant && method_exists($this->db, 'save_participant') && !get_option('feu_einsatz_setup_sample_participant_id', 0)) {
            $participant_id = $this->db->save_participant(0, [
                'vorname' => '' !== $first_name ? $first_name : 'Max',
                'nachname' => '' !== $last_name ? $last_name : 'Mustermann',
                'member_function' => 'Beispiel',
                'description' => 'Beispieldatensatz aus der Ersteinrichtung.',
            ]);
            if ($participant_id) {
                update_option('feu_einsatz_setup_sample_participant_id', (int) $participant_id, false);
            }
        }
        if ($create_report && !get_option('feu_einsatz_setup_sample_report_id', 0)) {
            $primary_category = FEU_Einsatz_Report_Post_Type::resolve_primary_category($categories);
            if (!($primary_category instanceof WP_Term)) {
                return;
            }
            $post_id = wp_insert_post([
                'post_title' => 'Beispiel-Einsatzbericht',
                'post_content' => 'Dies ist ein Beispieldatensatz aus der Ersteinrichtung und kann angepasst oder gelöscht werden.',
                'post_status' => 'draft',
                'post_type' => FEU_Einsatz_Report_Post_Type::POST_TYPE,
                'post_author' => get_current_user_id(),
            ], true);
            if (!is_wp_error($post_id) && $post_id > 0) {
                update_post_meta($post_id, '_feu_einsatz_einsatzbericht', '1');
                FEU_Einsatz_Report_Post_Type::set_category_permalink_meta((int) $post_id, $primary_category);
                update_post_meta($post_id, '_feu_einsatz_setup_sample', '1');
                update_post_meta($post_id, '_feu_einsatz_strasse', $street);
                update_post_meta($post_id, '_feu_einsatz_plz', $postcode);
                update_post_meta($post_id, '_feu_einsatz_stadt', $city);
                update_post_meta($post_id, '_feu_einsatz_datum', current_time('Y-m-d'));
                update_post_meta($post_id, '_feu_einsatz_uhrzeit', current_time('H:i'));
                if (!empty($categories)) {
                    if (FEU_Einsatz_Report_Taxonomy::enabled()) {
                        $assigned = FEU_Einsatz_Report_Taxonomy::set_report_terms((int) $post_id, [absint(reset($categories))]);
                        if (is_wp_error($assigned)) {
                            wp_delete_post((int) $post_id, true);
                            return;
                        }
                    } else {
                        wp_set_post_categories($post_id, [absint(reset($categories))], false);
                    }
                }
                if ('' !== $street && method_exists($this, 'schedule_background_geocode')) {
                    $this->schedule_background_geocode($post_id);
                }
                update_option('feu_einsatz_setup_sample_report_id', (int) $post_id, false);
            }
        }
    }
}
