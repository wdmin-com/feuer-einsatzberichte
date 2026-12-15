<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Participant admin screen and Mannschaft profile synchronization actions.
 */
trait FEU_Einsatz_Admin_Participants_Trait {
    public function render_participants() {
        $this->enforce_plugin_section_access('participants');
        include FEU_EINSATZ_PLUGIN_DIR . 'templates/admin/participants.php';
    }

    public function handle_mannschaft_source_save(): void {
        if (!self::current_user_can_access_plugin_section('participants') || !current_user_can('manage_options')) {
            wp_die(esc_html__('Keine Berechtigung.', 'feuer-einsatzberichte'));
        }
        check_admin_referer('feu_einsatz_save_mannschaft_source');
        // Legacy requests are deliberately converted to the new local roster.
        // Synchronization has its own explicit and nonce-protected action.
        update_option('feu_einsatz_participant_provider', 'local', false);
        $redirect_url = add_query_arg('feu_mannschaft_saved', '1', admin_url('admin.php?page=feu-einsatz-teilnehmer'));
        if (!headers_sent() && wp_safe_redirect($redirect_url)) {
            exit;
        }

        wp_die(
            esc_html__('Die Datenquelle wurde gespeichert. Bitte öffnen Sie die Mannschaftsverwaltung erneut.', 'feuer-einsatzberichte'),
            esc_html__('Mannschaftsdaten gespeichert', 'feuer-einsatzberichte'),
            ['response' => 200]
        );
    }

    public function handle_mannschaft_participant_sync(): void {
        if (!self::current_user_can_access_plugin_section('participants') || !current_user_can('manage_options')) {
            wp_die(esc_html__('Keine Berechtigung.', 'feuer-einsatzberichte'));
        }
        check_admin_referer('feu_einsatz_sync_mannschaft_participants');

        $result = Feuer_Einsatzberichte_Core::get_instance()
            ->get_mannschaft_integration()
            ->sync_all();
        $redirect_url = add_query_arg(
            [
                'feu_mannschaft_synced' => empty($result['skipped']) ? absint($result['synced'] ?? 0) : 0,
                'feu_mannschaft_review' => absint($result['review'] ?? 0),
            ],
            admin_url('admin.php?page=feu-einsatz-teilnehmer')
        );
        wp_safe_redirect($redirect_url);
        exit;
    }

    public function handle_mannschaft_profile_connection(): void {
        if (!self::current_user_can_access_plugin_section('participants') || !current_user_can('manage_options')) {
            wp_die(esc_html__('Keine Berechtigung.', 'feuer-einsatzberichte'));
        }
        check_admin_referer('feu_einsatz_connect_mannschaft_profile');

        $participant_id = absint($_POST['feu_einsatz_participant_id'] ?? 0);
        $profile_id = absint($_POST['feu_einsatz_mannschaft_profile_id'] ?? 0);
        $connected = FEU_Einsatz_Mannschaft_Integration::is_available()
            && false !== Feuer_Einsatzberichte_Core::get_instance()
                ->get_mannschaft_integration()
                ->connect_existing_participant($participant_id, $profile_id);

        $redirect_url = add_query_arg(
            'feu_mannschaft_connected',
            $connected ? '1' : '0',
            admin_url('admin.php?page=feu-einsatz-teilnehmer')
        );
        wp_safe_redirect($redirect_url);
        exit;
    }

    public function handle_mannschaft_profile_disconnect(): void {
        if (!self::current_user_can_access_plugin_section('participants') || !current_user_can('manage_options')) {
            wp_die(esc_html__('Keine Berechtigung.', 'feuer-einsatzberichte'));
        }

        $participant_id = absint($_POST['feu_einsatz_participant_id'] ?? 0);
        check_admin_referer('feu_einsatz_disconnect_mannschaft_profile_' . $participant_id);
        $disconnected = Feuer_Einsatzberichte_Core::get_instance()
            ->get_mannschaft_integration()
            ->disconnect_participant($participant_id);

        if ($disconnected) {
            FEU_Einsatz_Logger::log(
                'participant_external_profile_disconnected',
                'participant',
                $participant_id,
                __('Feuer-Mannschaft-Verbindung gelöst', 'feuer-einsatzberichte')
            );
        }

        wp_safe_redirect(add_query_arg(
            'feu_mannschaft_disconnected',
            $disconnected ? '1' : '0',
            admin_url('admin.php?page=feu-einsatz-teilnehmer')
        ));
        exit;
    }

    public function handle_mannschaft_profile_allow(): void {
        if (!self::current_user_can_access_plugin_section('participants') || !current_user_can('manage_options')) {
            wp_die(esc_html__('Keine Berechtigung.', 'feuer-einsatzberichte'));
        }

        $profile_id = absint($_POST['feu_einsatz_mannschaft_profile_id'] ?? 0);
        check_admin_referer('feu_einsatz_allow_mannschaft_profile_' . $profile_id);
        $allowed = Feuer_Einsatzberichte_Core::get_instance()
            ->get_mannschaft_integration()
            ->allow_profile_sync($profile_id);

        wp_safe_redirect(add_query_arg(
            'feu_mannschaft_allowed',
            $allowed ? '1' : '0',
            admin_url('admin.php?page=feu-einsatz-teilnehmer')
        ));
        exit;
    }

    public function handle_mannschaft_profile_merge(): void {
        if (!self::current_user_can_access_plugin_section('participants') || !current_user_can('manage_options')) {
            wp_die(esc_html__('Keine Berechtigung.', 'feuer-einsatzberichte'));
        }
        check_admin_referer('feu_einsatz_merge_participant_profiles');

        $primary_id = absint($_POST['feu_einsatz_primary_participant_id'] ?? 0);
        $duplicate_id = absint($_POST['feu_einsatz_duplicate_participant_id'] ?? 0);
        $confirmed = '1' === (string) ($_POST['feu_einsatz_confirm_profile_merge'] ?? '');
        $keep_primary_name = '1' === (string) ($_POST['feu_einsatz_keep_primary_name'] ?? '');

        $result = $confirmed
            ? $this->db->merge_participant_profiles($primary_id, $duplicate_id, $keep_primary_name)
            : new WP_Error('confirmation_missing', __('Die Zusammenführung wurde nicht bestätigt.', 'feuer-einsatzberichte'));

        $redirect_args = ['feu_mannschaft_merged' => is_wp_error($result) ? '0' : '1'];
        if (is_wp_error($result)) {
            $redirect_args['feu_mannschaft_merge_error'] = sanitize_key($result->get_error_code());
        } else {
            $redirect_args['feu_mannschaft_merge_reports'] = absint($result['updated_reports'] ?? 0);
            $redirect_args['feu_mannschaft_merge_assignments'] = absint(($result['moved_assignments'] ?? 0) + ($result['collapsed_assignments'] ?? 0));
            FEU_Einsatz_Logger::log(
                'participant_profiles_merged',
                'participant',
                $primary_id,
                __('Mannschaftsprofile zusammengeführt', 'feuer-einsatzberichte'),
                [
                    'duplicate_id' => $duplicate_id,
                    'updated_reports' => absint($result['updated_reports'] ?? 0),
                    'moved_assignments' => absint($result['moved_assignments'] ?? 0),
                    'collapsed_assignments' => absint($result['collapsed_assignments'] ?? 0),
                    'kept_primary_name' => $keep_primary_name ? 1 : 0,
                ]
            );
        }

        wp_safe_redirect(add_query_arg($redirect_args, admin_url('admin.php?page=feu-einsatz-teilnehmer')));
        exit;
    }
}
