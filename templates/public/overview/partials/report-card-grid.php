<?php
if (!defined('ABSPATH')) { exit; }
$report = isset($report) && is_array($report) ? $report : [];
?>
<article class="feuer-call-card feuer-call-row">
    <div class="feuer-call-number">
        <span><?php esc_html_e('Einsatz-Nr.', 'feuer-einsatzberichte'); ?></span>
        <strong><?php echo esc_html(!empty($report['number']) ? $report['number'] . '/' . $report['year'] : '—'); ?></strong>
    </div>
    <div class="feuer-call-row-content">
        <?php if (!empty($report['category']['name'])) : ?>
            <span class="feuer-call-category"><?php echo esc_html($report['category']['name']); ?></span>
        <?php endif; ?>
        <h2><a href="<?php echo esc_url($report['permalink']); ?>"><?php echo esc_html($report['title']); ?></a></h2>
        <?php if ('' !== trim((string) ($report['excerpt'] ?? ''))) : ?>
            <p class="feu-einsatz-compact-excerpt"><?php echo esc_html($report['excerpt']); ?></p>
        <?php endif; ?>
        <p class="feuer-call-row-date"><?php echo esc_html($report['event_date']); ?><?php if (!empty($report['event_time'])) : ?> · <?php echo esc_html($report['event_time']); ?><?php endif; ?></p>
    </div>
</article>
