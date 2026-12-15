<?php
if (!defined('ABSPATH')) {
    exit;
}

$tab_media_classes = 'feu-einsatz-tab-content';

if (isset($active_tab) && 'medien' !== (string) $active_tab) {
    $tab_media_classes .= ' feu-einsatz-tab-content-hidden';
}
?>

<div id="tab-medien" class="<?php echo esc_attr($tab_media_classes); ?>">
    <div class="feu-admin-settings-stack">
        <section class="feu-admin-settings-surface">
            <div class="feu-admin-settings-surface-head">
                <div>
                    <h2><?php esc_html_e('Medien und Wasserzeichen', 'feuer-einsatzberichte'); ?></h2>
                    <p class="description"><?php esc_html_e('Wasserzeichen für Galerie-Fotos, Text und Logo zentral pflegen.', 'feuer-einsatzberichte'); ?></p>
                </div>
            </div>

            <div class="feu-admin-settings-check-grid">
                <label class="feu-admin-settings-check-card">
                    <input type="checkbox"
                           id="feu_einsatz_photo_watermark_enabled"
                           name="feu_einsatz_photo_watermark_enabled"
                           value="1"
                           <?php checked($photo_watermark_enabled, 1); ?> />
                    <span class="feu-admin-settings-check-copy">
                        <strong><?php esc_html_e('Wasserzeichen auf Fotos aktivieren', 'feuer-einsatzberichte'); ?></strong>
                        <small><?php esc_html_e('Mit einem ausgewählten Wasserzeichen-Bild werden separate markierte Kopien erzeugt. Ohne Bild erscheint nur der Text im Seitenlayout.', 'feuer-einsatzberichte'); ?></small>
                    </span>
                </label>
            </div>
            <p class="description"><?php esc_html_e('Die Originale bleiben in der WordPress-Mediathek über ihre bestehenden Upload-URLs erreichbar. Für vertrauliche Fotos keine öffentlich zugänglichen Originale hochladen.', 'feuer-einsatzberichte'); ?></p>
        </section>

        <section class="feu-admin-settings-surface">
            <div class="feu-admin-settings-form-grid feu-admin-settings-form-grid--2">
                <label class="feu-admin-settings-field">
                    <span><?php esc_html_e('Wasserzeichen-Text', 'feuer-einsatzberichte'); ?></span>
                    <input type="text"
                           id="feu_einsatz_photo_watermark_text"
                           name="feu_einsatz_photo_watermark_text"
                           value="<?php echo esc_attr($photo_watermark_text); ?>"
                           class="regular-text"
                           maxlength="80" />
                    <small><?php esc_html_e('Dieser Text wird auf den Galerie-Fotos im Einsatzbericht eingeblendet.', 'feuer-einsatzberichte'); ?></small>
                </label>

                <div class="feu-admin-settings-field">
                    <span><?php esc_html_e('Wasserzeichen-Bild', 'feuer-einsatzberichte'); ?></span>
                    <input type="hidden"
                           id="feu_einsatz_photo_watermark_image_id"
                           name="feu_einsatz_photo_watermark_image_id"
                           value="<?php echo esc_attr($photo_watermark_image_id); ?>" />

                    <div class="feu-admin-settings-media-stack">
                        <div id="feu-einsatz-watermark-image-preview" class="feu-einsatz-watermark-image-preview">
                            <?php if ($photo_watermark_image_url) : ?>
                                <img src="<?php echo esc_url($photo_watermark_image_url); ?>"
                                     alt=""
                                     class="feu-einsatz-watermark-preview-image" />
                            <?php else : ?>
                                <div class="feu-einsatz-watermark-placeholder"><?php esc_html_e('Noch kein Wasserzeichen-Bild ausgewählt.', 'feuer-einsatzberichte'); ?></div>
                            <?php endif; ?>
                        </div>

                        <div class="feu-admin-settings-action-stack">
                            <button type="button" class="button" id="feu-einsatz-watermark-image-select">
                                <?php esc_html_e('Wasserzeichen-Bild wählen', 'feuer-einsatzberichte'); ?>
                            </button>
                            <button type="button"
                                    class="button"
                                    id="feu-einsatz-watermark-image-remove"
                                    <?php echo $photo_watermark_image_url ? '' : 'hidden'; ?>>
                                <?php esc_html_e('Bild entfernen', 'feuer-einsatzberichte'); ?>
                            </button>
                        </div>
                    </div>
                </div>
            </div>
        </section>

        <section class="feu-admin-settings-surface">
            <figure class="feu-watermark-sample" data-feu-watermark-sample>
                <div class="feu-watermark-sample-image">
                    <img alt="" hidden data-feu-watermark-sample-logo />
                    <span data-feu-watermark-sample-text></span>
                </div>
                <figcaption><?php esc_html_e('Beispielvorschau des Wasserzeichens', 'feuer-einsatzberichte'); ?></figcaption>
            </figure>
            <div class="feu-admin-settings-range-grid">
                <label class="feu-admin-settings-range-card">
                    <span><?php esc_html_e('Deckkraft des Bild-Wasserzeichens', 'feuer-einsatzberichte'); ?></span>
                    <input type="number"
                           id="feu_einsatz_photo_watermark_opacity"
                           name="feu_einsatz_photo_watermark_opacity"
                           value="<?php echo esc_attr($photo_watermark_opacity); ?>"
                           min="5"
                           max="100"
                           step="1"
                           class="small-text" />
                    <strong><?php esc_html_e('Prozent', 'feuer-einsatzberichte'); ?></strong>
                    <small><?php esc_html_e('Je höher der Wert, desto sichtbarer liegt das Wasserzeichen über dem Foto.', 'feuer-einsatzberichte'); ?></small>
                </label>

                <label class="feu-admin-settings-range-card">
                    <span><?php esc_html_e('Größe des Bild-Wasserzeichens', 'feuer-einsatzberichte'); ?></span>
                    <input type="number"
                           id="feu_einsatz_photo_watermark_scale"
                           name="feu_einsatz_photo_watermark_scale"
                           value="<?php echo esc_attr($photo_watermark_scale); ?>"
                           min="10"
                           max="90"
                           step="1"
                           class="small-text" />
                    <strong><?php esc_html_e('Prozent', 'feuer-einsatzberichte'); ?></strong>
                    <small><?php esc_html_e('Beschreibt, wie viel der Bildbreite bzw. Bildhöhe das Wasserzeichen maximal einnehmen darf.', 'feuer-einsatzberichte'); ?></small>
                </label>
            </div>
        </section>
    </div>
</div>
<script>
(function () {
    var sample = document.querySelector('[data-feu-watermark-sample]');
    var selectedLogo = document.getElementById('feu-einsatz-watermark-image-preview');
    var enabled = document.getElementById('feu_einsatz_photo_watermark_enabled');
    var text = document.getElementById('feu_einsatz_photo_watermark_text');
    var scale = document.getElementById('feu_einsatz_photo_watermark_scale');
    var opacity = document.getElementById('feu_einsatz_photo_watermark_opacity');
    var sampleLogo = sample.querySelector('[data-feu-watermark-sample-logo]');
    var sampleText = sample.querySelector('[data-feu-watermark-sample-text]');

    function updateSample() {
        var image = selectedLogo.querySelector('img');
        sampleLogo.hidden = !enabled.checked || !image;
        if (image && sampleLogo.getAttribute('src') !== image.src) {
            sampleLogo.src = image.src;
        }
        sampleLogo.style.maxWidth = Math.max(10, Math.min(90, Number(scale.value))) + '%';
        sampleLogo.style.maxHeight = sampleLogo.style.maxWidth;
        sampleLogo.style.opacity = Math.max(5, Math.min(100, Number(opacity.value))) / 100;
        sampleText.textContent = enabled.checked ? text.value : <?php echo wp_json_encode(__('Wasserzeichen deaktiviert', 'feuer-einsatzberichte')); ?>;
    }

    [enabled, text, scale, opacity].forEach(function (control) {
        control.addEventListener('input', updateSample);
    });
    new MutationObserver(updateSample).observe(selectedLogo, { childList: true, subtree: true, attributes: true });
    updateSample();
}());
</script>
