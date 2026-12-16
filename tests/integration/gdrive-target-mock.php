<?php
// Mocked Google Drive API test for Google_Drive_Target (backups + report files). Run: wp eval-file tests/integration/gdrive-target-mock.php --allow-root
wp_set_current_user(1);
if (!defined('FEUER_EINSATZ_GOOGLE_CLIENT_ID')) define('FEUER_EINSATZ_GOOGLE_CLIENT_ID','g-id.apps.googleusercontent.com');
if (!defined('FEUER_EINSATZ_GOOGLE_CLIENT_SECRET')) define('FEUER_EINSATZ_GOOGLE_CLIENT_SECRET','g-secret');
use FeuerEinsatz\Remote\{Remote_Settings, Remote_Sync, Google_Drive_Target};
$ROOT = 'ROOTFOLDER1'; $MARK = str_repeat('ab', 32);
$GLOBALS['g'] = ['files' => [], 'n' => 0, 'sessions' => [], 'calls' => [], 'drop' => 1];
function gresp($code, $body, $headers = []) { return ['headers'=>$headers,'body'=>is_string($body)?$body:json_encode($body),'response'=>['code'=>$code,'message'=>''],'cookies'=>[],'filename'=>null]; }
add_filter('pre_http_request', function($pre, $args, $url) use ($ROOT, $MARK) {
  $g =& $GLOBALS['g']; $m = $args['method'] ?? 'GET'; $g['calls'][] = "$m ".preg_replace('/\?.*/','',$url);
  if (str_contains($url, 'oauth2.googleapis.com/token')) return gresp(200, ['access_token'=>'AT-'.uniqid(),'token_type'=>'Bearer','expires_in'=>3600]);
  if (str_starts_with($url, "https://www.googleapis.com/drive/v3/files/$ROOT?")) return gresp(200, ['id'=>$ROOT,'name'=>'Feuer Einsatzberichte','mimeType'=>'application/vnd.google-apps.folder','trashed'=>false,'appProperties'=>['feuer_einsatz_source'=>$MARK],'capabilities'=>['canAddChildren'=>true]]);
  if (str_starts_with($url, 'https://www.googleapis.com/drive/v3/files?') && $m === 'GET') {
    parse_str(parse_url($url, PHP_URL_QUERY), $q); $qq = $q['q'];
    preg_match("#'([^']+)' in parents#", $qq, $p); $name = preg_match("#name = '([^']+)'#", $qq, $n) ? $n[1] : null; $folderOnly = str_contains($qq, 'mimeType');
    $out = []; foreach ($g['files'] as $id => $f) if (!$f['trashed'] && $f['parent'] === $p[1] && (null === $name || $f['name'] === $name) && (!$folderOnly || $f['folder'])) $out[] = ['id'=>$id,'name'=>$f['name']];
    return gresp(200, ['files'=>$out]);
  }
  if (str_starts_with($url, 'https://www.googleapis.com/drive/v3/files?') && $m === 'POST') { $b = json_decode($args['body'], true); $id = 'F'.(++$g['n']); $g['files'][$id] = ['name'=>$b['name'],'parent'=>$b['parents'][0],'folder'=>true,'size'=>0,'trashed'=>false]; return gresp(200, ['id'=>$id]); }
  if (preg_match('#drive/v3/files/([A-Za-z0-9]+)$#', $url, $mm) && $m === 'DELETE') { if (!isset($g['files'][$mm[1]])) return gresp(404, ['error'=>['message'=>'nf']]); unset($g['files'][$mm[1]]); return gresp(204, ''); }
  if (str_starts_with($url, 'https://www.googleapis.com/upload/drive/v3/files')) {
    if (empty($args['headers']['Authorization'])) return gresp(401, ['error'=>['message'=>'no auth']]);
    $b = json_decode($args['body'] ?? '', true) ?: []; $sid = 'S'.count($g['sessions']);
    $target = preg_match('#files/([A-Za-z0-9]+)\?#', $url, $mm) ? $mm[1] : null;
    $g['sessions'][$sid] = ['got'=>0,'size'=>(int)$args['headers']['X-Upload-Content-Length'],'name'=>$b['name'] ?? null,'parent'=>$b['parents'][0] ?? null,'target'=>$target];
    return gresp(200, '', ['location'=>"https://upload.example/gd/$sid"]);
  }
  if (preg_match('#^https://upload.example/gd/(S\d+)$#', $url, $mm)) {
    $s =& $g['sessions'][$mm[1]];
    if (!empty($args['headers']['Content-Range']) && str_starts_with($args['headers']['Content-Range'], 'bytes */')) return $s['got'] ? gresp(308, '', ['range'=>'bytes=0-'.($s['got']-1)]) : gresp(308, '');
    preg_match('#bytes (\d+)-(\d+)/(\d+)#', $args['headers']['Content-Range'] ?? '', $r);
    if ($r && (int)$r[1] !== $s['got']) return gresp(400, ['error'=>['message'=>'bad offset']]);
    if ($g['drop'] > 0 && $r && (int)$r[1] > 0) { $g['drop']--; return new WP_Error('http_request_failed', 'connection reset'); }
    $s['got'] = $r ? (int)$r[2] + 1 : 0;
    if ($s['got'] >= $s['size']) {
      if ($s['target']) { $g['files'][$s['target']]['size'] = $s['size']; $id = $s['target']; }
      else { $id = 'F'.(++$g['n']); $g['files'][$id] = ['name'=>$s['name'],'parent'=>$s['parent'],'folder'=>false,'size'=>$s['size'],'trashed'=>false]; }
      return gresp(200, ['id'=>$id,'size'=>(string)$s['size']]);
    }
    return gresp(308, '', ['range'=>'bytes=0-'.($s['got']-1)]);
  }
  return gresp(500, ['error'=>['message'=>"unmocked $m $url"]]);
}, 10, 3);

// Prepare connection state (as after a real "Mit Google Drive verbinden").
$saved = (new FeuerEinsatz\Sync\Google_Drive_Credential_Store())->save('RT-drive-test');
echo "credential saved: ", is_wp_error($saved) ? $saved->get_error_message() : 'yes', "\n";
update_option('feuer_einsatz_drive_folder', ['version'=>1,'id'=>$ROOT,'marker'=>$MARK,'status'=>'ready'], false);
delete_option('feuer_einsatz_gdrive_target_folders'); delete_option('feuer_einsatz_gdrive_target_sessions');
$s = Remote_Settings::all(); $s['ftp_enabled']=false; $s['onedrive_enabled']=false; $s['gdrive_enabled']=true; $s['send_backups']=true; $s['send_reports']=true; $s['remote_keep']=2; update_option(Remote_Settings::OPTION, $s);
$t = new Google_Drive_Target();
echo "ready: ", $t->ready() ? 'yes':'no', "; targets: ", implode(',', array_map(fn($x)=>$x->id(), array_filter(Remote_Sync::targets(), fn($x)=>$x->ready()))), "\n";
echo "test: ", json_encode($t->test()), "; files left: ", count(array_filter($GLOBALS['g']['files'], fn($f)=>!$f['folder'])), "\n";
// 20 MB file: 3 chunks, one dropped connection -> first attempt fails after retries? (drop=1 -> retried inside)
$big = wp_tempnam('gbig'); file_put_contents($big, random_bytes(20*1024*1024));
$r = $t->put($big, 'sicherungen/feuer-einsatz-backup-20260101-000000-manual-aaaaaaaa.zip');
echo "big put: ", is_wp_error($r) ? 'error: '.$r->get_error_message() : json_encode($r), "; chunk PUTs: ", count(array_filter($GLOBALS['g']['calls'], fn($c)=>str_starts_with($c,'PUT https://upload.example'))), "\n";
// Interrupted upload -> resume with the same session
$GLOBALS['g']['drop'] = 5; $r = $t->put($big, 'sicherungen/feuer-einsatz-backup-20260102-000000-manual-bbbbbbbb.zip');
echo "interrupted: ", is_wp_error($r) ? $r->get_error_message() : 'unexpected success', "\n";
$GLOBALS['g']['drop'] = 0; $before = count($GLOBALS['g']['sessions']);
$r = $t->put($big, 'sicherungen/feuer-einsatz-backup-20260102-000000-manual-bbbbbbbb.zip');
echo "resumed: ", is_wp_error($r) ? 'error: '.$r->get_error_message() : json_encode($r), "; new sessions: ", count($GLOBALS['g']['sessions']) - $before, "\n";
// Overwrite existing file -> PATCH, no duplicate
$small = wp_tempnam('gs'); file_put_contents($small, 'v1'); $t->put($small, 'einsaetze/x.txt'); file_put_contents($small, 'version2'); $t->put($small, 'einsaetze/x.txt');
echo "x.txt copies: ", count(array_filter($GLOBALS['g']['files'], fn($f)=>$f['name']==='x.txt')), "; size: ", array_values(array_filter($GLOBALS['g']['files'], fn($f)=>$f['name']==='x.txt'))[0]['size'], "\n";
echo "list sicherungen: ", json_encode($t->list('sicherungen')), "\n";
echo "delete x.txt: ", json_encode($t->delete('einsaetze/x.txt')), "; delete missing: ", json_encode($t->delete('einsaetze/nope.txt')), "\n";
// Full jobs through Remote_Sync
$items = FeuerEinsatz\Backup\Backup_Store::all();
echo "run_backup: ", json_encode(Remote_Sync::run_backup($items[0]['file'])), "\n";
echo "backups after prune (keep=2): ", json_encode($t->list('sicherungen')), "\n";
$rid = 16; // a seeded report with a valid number (see seed.php)
echo "run_report 1: ", json_encode(Remote_Sync::run_report($rid)), "\n";
echo "run_report 2: ", json_encode(Remote_Sync::run_report($rid)), "\n";
echo "einsaetze: ", json_encode($t->list('einsaetze')), "\n";
echo "folders created: ", json_encode(array_values(array_map(fn($f)=>$f['name'], array_filter($GLOBALS['g']['files'], fn($f)=>$f['folder'])))), "\n";
@unlink($big); @unlink($small);
// Cleanup test state
delete_option('feuer_einsatz_google_drive_credentials'); delete_option('feuer_einsatz_drive_folder'); delete_option('feuer_einsatz_gdrive_target_folders'); delete_option('feuer_einsatz_gdrive_target_sessions');
delete_post_meta($rid, '_feuer_einsatz_remote_files');
$s['gdrive_enabled']=false; update_option(Remote_Settings::OPTION, $s);
