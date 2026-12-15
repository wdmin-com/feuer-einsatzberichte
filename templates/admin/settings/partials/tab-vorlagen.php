<?php
if (!defined('ABSPATH')) {
    exit;
}

$tab_classes = 'feu-einsatz-tab-content';
if (isset($active_tab) && 'vorlagen' !== (string) $active_tab) {
    $tab_classes .= ' feu-einsatz-tab-content-hidden';
}
$template_types = [
    'overview' => __('Einsatzübersicht', 'feuer-einsatzberichte'),
    'sidebar' => __('Sidebar der Übersicht', 'feuer-einsatzberichte'),
    'single' => __('Einzelner Einsatzbericht', 'feuer-einsatzberichte'),
];
$template_origins = [
    'plugin' => __('Plugin', 'feuer-einsatzberichte'),
    'plugin-example' => __('Mitgelieferte Vorlage', 'feuer-einsatzberichte'),
    'child-theme' => __('Aktives Theme', 'feuer-einsatzberichte'),
    'theme' => __('Eltern-Theme', 'feuer-einsatzberichte'),
];
$default_template_paths = [
    'overview' => 'templates/public/overview/page.php',
    'sidebar' => 'templates/public/overview/sidebar.php',
    'single' => 'templates/public/single-render.php',
];
?>
<div id="tab-vorlagen" class="<?php echo esc_attr($tab_classes); ?>">
    <div class="feu-admin-settings-stack">
        <section class="feu-admin-settings-surface">
            <div class="feu-admin-settings-surface-head">
                <div>
                    <h2><?php esc_html_e('Öffentliche Vorlagen', 'feuer-einsatzberichte'); ?></h2>
                    <p class="description"><?php esc_html_e('Wählen Sie für jeden Bereich eine Vorlage. Die gespeicherte Auswahl mit ihrem Dateipfad steht unter dem jeweiligen Feld. Änderungen gelten nach dem Speichern.', 'feuer-einsatzberichte'); ?></p>
                </div>
            </div>
            <div class="feu-admin-settings-form-grid feu-admin-settings-form-grid--2">
                <?php foreach ($template_types as $type => $label) : ?>
                    <?php
                    $templates = FEU_Einsatz_Template_Manager::get_templates($type);
                    $effective_key = FEU_Einsatz_Template_Manager::get_selected($type);
                    $effective_template = $templates[$effective_key];
                    $effective_path = 'default' === $effective_key
                        ? FEU_EINSATZ_PLUGIN_DIR . $default_template_paths[$type]
                        : $effective_template['path'];
                    ?>
                    <label class="feu-admin-settings-field">
                        <span><?php echo esc_html($label); ?></span>
                        <select name="<?php echo esc_attr(FEU_Einsatz_Template_Manager::get_option_key($type)); ?>" class="regular-text">
                            <?php foreach ($templates as $template_key => $template) : ?>
                                <option value="<?php echo esc_attr($template_key); ?>" <?php selected($selected_templates[$type] ?? 'default', $template_key); ?>>
                                    <?php echo esc_html($template['label']); ?><?php echo 'default' !== $template_key ? ' · ' . esc_html($template_origins[$template['origin']] ?? $template['origin']) : ''; ?>
                                </option>
                            <?php endforeach; ?>
                        </select>
                        <small class="feu-template-source">
                            <strong><?php esc_html_e('Gespeicherte Vorlage', 'feuer-einsatzberichte'); ?></strong>
                            <span><?php echo esc_html($effective_template['label'] . ' · ' . ($template_origins[$effective_template['origin']] ?? $effective_template['origin'])); ?></span>
                            <code><?php echo esc_html(wp_normalize_path($effective_path)); ?></code>
                        </small>
                        <?php if ('single' === $type) : ?>
                            <small><?php esc_html_e('Hier wählen Sie den Stil der öffentlichen Detailseite eines Einsatzes. Wählen Sie „Feuerwehr Theme – Karte zuerst“ für den neuen Karten-oben-Stil.', 'feuer-einsatzberichte'); ?></small>
                        <?php endif; ?>
                    </label>
                <?php endforeach; ?>
            </div>
        </section>
        <section class="feu-admin-settings-surface">
            <div class="feu-admin-settings-surface-head"><div>
                <h2><?php esc_html_e('Eigene Datei anlegen', 'feuer-einsatzberichte'); ?></h2>
                <p class="description"><?php esc_html_e('Eigene PHP- und HTML-Vorlagen können im aktiven Theme oder Eltern-Theme liegen. Bei gleichem Dateinamen hat das aktive Theme Vorrang. Nutzen Sie ein Child-Theme, damit Ihre Anpassungen bei Theme-Updates erhalten bleiben.', 'feuer-einsatzberichte'); ?></p>
            </div></div>
            <code><?php echo esc_html(trailingslashit(get_stylesheet_directory()) . 'feuer-einsatzberichte/templates/custom_name.php'); ?></code>
            <p class="description"><?php esc_html_e('Geben Sie im Dateikopf „Template Type: single“, „overview“ oder „sidebar“ an. Alternativ werden Namen wie custom_single_name.php, custom_overview_name.php und custom_sidebar_name.php erkannt. Die mitgelieferten Beispiele zeigen die verfügbaren HTML-Makros. Nach dem Speichern oder Theme-Wechsel wird die Liste automatisch neu eingelesen.', 'feuer-einsatzberichte'); ?></p>
            <p><strong><?php esc_html_e('HTML-Makros:', 'feuer-einsatzberichte'); ?></strong> <code>{{feu:header}}</code>, <code>{{feu:footer}}</code>, <code>{{feu:map}}</code>, <code>{{feu:content}}</code>, <code>{{feu:gallery}}</code>, <code>{{feu:info}}</code>, <code>{{feu:related}}</code>, <code>{{feu:list}}</code>, <code>{{feu:sidebar}}</code>, <code>{{feu:title}}</code>, <code>{{feu:description}}</code>.</p>
        </section>
    </div>
</div>
