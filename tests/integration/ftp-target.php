<?php
wp_set_current_user(1);
use FeuerEinsatz\Remote\{Remote_Settings, Ftp_Target};
foreach ([[2121,false],[2122,true]] as [$port,$tls]) {
  update_option(Remote_Settings::OPTION, Remote_Settings::sanitize(['ftp_enabled'=>1,'ftp_host'=>'127.0.0.1','ftp_port'=>$port,'ftp_user'=>'wehr','ftp_path'=>'/feuer-einsatz','ftp_tls'=>$tls,'ftp_passive'=>1]));
  Ftp_Target::save_password('geheim');
  $t = new Ftp_Target();
  $r = $t->test(); echo "port $port tls=".(int)$tls." test: ", is_wp_error($r)?$r->get_error_message():'ok', "\n";
  $f = wp_tempnam('x'); file_put_contents($f, str_repeat('A', 300000));
  $p = $t->put($f, 'backups/a.zip'); echo "put: ", json_encode(is_wp_error($p)?$p->get_error_message():$p), "\n";
  echo "list: ", json_encode($t->list('backups')), "\n";
  echo "del: ", json_encode($t->delete('backups/a.zip')), "\n";
}
Ftp_Target::save_password('falsch');
$r = (new Ftp_Target())->test(); echo "wrong pw: ", is_wp_error($r)?$r->get_error_message():'ok', "\n";
Ftp_Target::save_password('geheim');
