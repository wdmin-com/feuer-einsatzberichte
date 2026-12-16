const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');

const guidance = { textContent: '' };
const location = { checked: false };
const datetime = { checked: false };
const fields = {
	'#feuer-ai-extra': { value: '' },
	'#feuer-einsatz-place-street': { value: '' },
	'#feuer-einsatz-place-city': { value: '' },
	'#feuer-einsatz-event-date': { value: '' },
	'#feuer-einsatz-event-time': { value: '' }
};
const listeners = {};
let categories = 0;
let keywords = 0;
const button = { addEventListener() {} };
const panelElements = { '[data-ai-generate]': button, '[data-ai-insert]': button, '[data-ai-status]': {}, '[data-ai-result]': {}, '#feuer-ai-preview': {}, '[data-ai-guidance]': guidance, '[data-ai-location]': location, '[data-ai-datetime]': datetime };
const panel = { querySelector: (key) => panelElements[key], querySelectorAll: () => Array(keywords).fill({}) };
const document = {
	querySelector: (key) => key === '.feuer-ai-editor' ? panel : fields[key] || null,
	querySelectorAll: () => Array(categories).fill({}),
	addEventListener: (event, fn) => { listeners[event] = fn; }
};
vm.runInNewContext(fs.readFileSync('assets/js/ai-editor.js', 'utf8'), { document });
assert.match(guidance.textContent, /Einsatzkategorie/);
categories = 1; location.checked = true; datetime.checked = true;
listeners.change();
assert.match(guidance.textContent, /beide Felder sind leer/);
assert.match(guidance.textContent, /ergänzen Sie beide Angaben/);
fields['#feuer-einsatz-place-street'].value = 'Teststraße';
fields['#feuer-einsatz-event-date'].value = '2026-01-01';
fields['#feuer-einsatz-event-time'].value = '12:00';
listeners.input();
assert.match(guidance.textContent, /bestätigte Angaben/);
assert.doesNotMatch(guidance.textContent, /leer|ergänzen/);
categories = 0; fields['#feuer-ai-extra'].value = 'Rauch';
listeners.input();
assert.doesNotMatch(guidance.textContent, /mindestens ein zutreffendes Stichwort/);
console.log('AI editor guidance follows the current form values.');
