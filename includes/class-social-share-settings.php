<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Defines and normalizes settings used by social sharing cards and links.
 */
final class FEU_Einsatz_Social_Share_Settings {
    public static function get_social_share_network_definitions(): array {
        return [
            'share' => [
                'label' => __('System teilen', 'feuer-einsatzberichte'),
                'description' => __('Verwendet die systemweite Teilen-Funktion des Geräts mit Bild, Text und Link, sofern der Browser dies unterstützt.', 'feuer-einsatzberichte'),
            ],
            'facebook' => [
                'label' => __('Facebook', 'feuer-einsatzberichte'),
                'description' => __('Oeffnet den Facebook-Sharer direkt mit dem Einsatzbericht.', 'feuer-einsatzberichte'),
            ],
            'instagram' => [
                'label' => __('Instagram', 'feuer-einsatzberichte'),
                'description' => __('Verwendet die native Teilen-Funktion des Geräts mit dem vorbereiteten Share-Bild.', 'feuer-einsatzberichte'),
            ],
            'x' => [
                'label' => __('X / Twitter', 'feuer-einsatzberichte'),
                'description' => __('Oeffnet einen Beitrag mit Share-Text und Link.', 'feuer-einsatzberichte'),
            ],
            'whatsapp' => [
                'label' => __('WhatsApp', 'feuer-einsatzberichte'),
                'description' => __('Erstellt eine WhatsApp-Nachricht mit dem Share-Text.', 'feuer-einsatzberichte'),
            ],
            'telegram' => [
                'label' => __('Telegram', 'feuer-einsatzberichte'),
                'description' => __('Oeffnet Telegram mit Link und Begleittext.', 'feuer-einsatzberichte'),
            ],
            'email' => [
                'label' => __('E-Mail', 'feuer-einsatzberichte'),
                'description' => __('Erstellt eine E-Mail mit Betreff, Text und Link.', 'feuer-einsatzberichte'),
            ],
        ];
    }

    public static function get_default_social_share_networks(): array {
        return ['share', 'facebook', 'instagram', 'whatsapp', 'telegram'];
    }

    public static function normalize_social_share_networks(mixed $values): array {
        $allowed = array_keys(self::get_social_share_network_definitions());
        $normalized_values = array_map(
            static function ($value) {
                return sanitize_key((string) $value);
            },
            (array) $values
        );
        $normalized = array_values(array_intersect($allowed, $normalized_values));

        if (in_array('share', $normalized, true) && !in_array('instagram', $normalized, true)) {
            $normalized[] = 'instagram';
        }

        return array_values(array_unique($normalized));
    }

    public static function normalize_social_share_account_handle(mixed $value): string {
        $value = trim((string) $value);

        if ('' === $value) {
            return '';
        }

        $value = ltrim($value, '@');
        $value = preg_replace('/[^A-Za-z0-9_]/', '', $value);

        if ('' === $value) {
            return '';
        }

        return '@' . $value;
    }

    public static function get_public_share_image_signature(mixed $post_id, mixed $expires_at = 0): string {
        $post_id = absint($post_id);
        $expires_at = absint($expires_at);

        if ($post_id < 1) {
            return '';
        }

        $salt = defined('AUTH_KEY') && '' !== AUTH_KEY ? AUTH_KEY : wp_salt('auth');
        $payload = 'feu_einsatz_share_image_public|' . $post_id;

        if ($expires_at > 0) {
            $payload .= '|' . $expires_at;
        }

        return hash_hmac('sha256', $payload, $salt);
    }

    public static function get_social_share_field_definitions(): array {
        return [
            'title' => __('Titel', 'feuer-einsatzberichte'),
            'date' => __('Datum', 'feuer-einsatzberichte'),
            'time' => __('Uhrzeit', 'feuer-einsatzberichte'),
            'number' => __('Nummer / Jahr', 'feuer-einsatzberichte'),
            'category' => __('Einsatzart', 'feuer-einsatzberichte'),
            'street' => __('Straße', 'feuer-einsatzberichte'),
            'location' => __('Ort', 'feuer-einsatzberichte'),
            'description' => __('Beschreibung', 'feuer-einsatzberichte'),
            'url' => __('Link zum Beitrag', 'feuer-einsatzberichte'),
        ];
    }

    public static function get_default_social_share_fields(): array {
        return ['title', 'date', 'time', 'number', 'description', 'url'];
    }

    public static function normalize_social_share_fields(mixed $values): array {
        $allowed = array_keys(self::get_social_share_field_definitions());
        $normalized = array_values(array_intersect(
            $allowed,
            array_map('sanitize_key', (array) $values)
        ));

        if (!in_array('url', $normalized, true)) {
            $normalized[] = 'url';
        }

        return array_values(array_unique($normalized));
    }

    public static function normalize_social_share_image_mode(mixed $value): string {
        $mode = sanitize_key((string) $value);

        if (in_array($mode, ['post_image', 'generated'], true)) {
            return $mode;
        }

        return 'post_image';
    }

    public static function get_social_share_layout_definitions(): array {
        return [
            'wide' => [
                'label' => __('Breit 1200 x 630', 'feuer-einsatzberichte'),
                'description' => __('Für Link-Vorschauen und klassische breite Share-Karten.', 'feuer-einsatzberichte'),
            ],
            'story' => [
                'label' => __('Story 1080 x 1920', 'feuer-einsatzberichte'),
                'description' => __('Für mobile Story-Formate mit schmaler, zentraler Textfläche.', 'feuer-einsatzberichte'),
            ],
            'feed' => [
                'label' => __('Feed 1080 x 1350', 'feuer-einsatzberichte'),
                'description' => __('Für hohe Feed-Posts mit viel Platz für Titel und Beschreibung.', 'feuer-einsatzberichte'),
            ],
        ];
    }

    public static function normalize_social_share_layout(mixed $value): string {
        $layout = sanitize_key((string) $value);
        $allowed = array_keys(self::get_social_share_layout_definitions());

        if (in_array($layout, $allowed, true)) {
            return $layout;
        }

        return 'wide';
    }

    public static function get_social_share_text_align_options(): array {
        return [
            'auto' => __('Automatisch nach Format', 'feuer-einsatzberichte'),
            'left' => __('Links', 'feuer-einsatzberichte'),
            'center' => __('Zentriert', 'feuer-einsatzberichte'),
            'right' => __('Rechts', 'feuer-einsatzberichte'),
        ];
    }

    public static function normalize_social_share_text_align(mixed $value): string {
        $align = sanitize_key((string) $value);

        return in_array($align, array_keys(self::get_social_share_text_align_options()), true) ? $align : 'auto';
    }

    public static function get_social_share_logo_position_options(): array {
        return [
            'bottom-right' => __('Unten rechts', 'feuer-einsatzberichte'),
            'bottom-left' => __('Unten links', 'feuer-einsatzberichte'),
            'top-right' => __('Oben rechts', 'feuer-einsatzberichte'),
            'top-left' => __('Oben links', 'feuer-einsatzberichte'),
            'hidden' => __('Logo ausblenden', 'feuer-einsatzberichte'),
        ];
    }

    public static function normalize_social_share_logo_position(mixed $value): string {
        $position = sanitize_key((string) $value);

        return in_array($position, array_keys(self::get_social_share_logo_position_options()), true) ? $position : 'bottom-right';
    }

    public static function get_social_share_card_dimensions(mixed $layout = 'wide'): array {
        switch (self::normalize_social_share_layout($layout)) {
            case 'story':
                return [
                    'width' => 1080,
                    'height' => 1920,
                    'orientation' => 'portrait',
                ];
            case 'feed':
                return [
                    'width' => 1080,
                    'height' => 1350,
                    'orientation' => 'portrait',
                ];
            case 'wide':
            default:
                return [
                    'width' => 1200,
                    'height' => 630,
                    'orientation' => 'landscape',
                ];
        }
    }

    public static function normalize_social_share_card_text(mixed $value, mixed $fallback = ''): string {
        $value = sanitize_text_field((string) $value);
        $value = trim(preg_replace('/\s+/', ' ', $value));

        if ('' === $value) {
            $value = trim((string) $fallback);
        }

        return $value;
    }
}
