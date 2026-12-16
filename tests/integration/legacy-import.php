<?php
wp_set_current_user(1);
$i = new FeuerEinsatz\Archives\Legacy_Importer();
$a = $i->analyze(($args[0] ?? '/tmp/legacy2.zip'));
echo json_encode(is_wp_error($a)?$a->get_error_messages():$a, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE),"\n";
$r = (new FeuerEinsatz\Archives\Legacy_Importer())->import(($args[0] ?? '/tmp/legacy2.zip'));
echo json_encode(is_wp_error($r)?$r->get_error_messages():$r, JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE),"\n";
$r2 = (new FeuerEinsatz\Archives\Legacy_Importer())->import(($args[0] ?? '/tmp/legacy2.zip'), ['snapshot'=>false]);
echo json_encode([$r2['created'],$r2['skipped']]),"\n";
