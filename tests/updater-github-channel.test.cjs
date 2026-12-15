const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');

const updater = fs.readFileSync(path.join(__dirname, '../includes/class-updater.php'), 'utf8');
const builder = fs.readFileSync(path.join(__dirname, '../tools/build-release.ps1'), 'utf8');

// Ab 3.3.61: Manifest und Paket liegen direkt unter wdmin.com/projekt/plugins/feuer-einsatzberichte/.
assert.match(updater, /DEFAULT_RELEASE_BASE_URL\s*=\s*'https:\/\/wdmin\.com\/projekt\/plugins\/feuer-einsatzberichte\/'/);
assert.match(updater, /PACKAGE_FILE_NAME\s*=\s*'feuer-einsatzberichte\.zip'/);
assert.doesNotMatch(updater, /'github\.com',/, 'GitHub darf kein Update-Host mehr sein.');
assert.doesNotMatch(updater, /home_url\(/, 'Update-Anfragen dürfen die Website-Adresse nicht senden.');
assert.match(updater, /'Feuer-Einsatzberichte\/' \. FEU_EINSATZ_VERSION;/);
assert.match(updater, /add_filter\('http_request_args', \[\$this, 'anonymize_update_request'\]/);
assert.match(builder, /baseDownloadUrl = "https:\/\/wdmin\.com\/projekt\/plugins\/feuer-einsatzberichte"/);
assert.doesNotMatch(builder, /github\.com\/wdmin-com\/feuer-einsatzberichte\/releases\/download/);

console.log('Updater nutzt wdmin.com/projekt/plugins/feuer-einsatzberichte/ ohne Website-Adresse in den Anfragen.');
