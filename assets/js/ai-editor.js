/* Feuer Einsatzberichte · Walter Färber · https://wdmin.com/ */
(function () {
	'use strict';
	const panel = document.querySelector('.feuer-ai-editor');
	if (!panel) return;
	const generate = panel.querySelector('[data-ai-generate]');
	const insert = panel.querySelector('[data-ai-insert]');
	const status = panel.querySelector('[data-ai-status]');
	const result = panel.querySelector('[data-ai-result]');
	const preview = panel.querySelector('#feuer-ai-preview');
	const content = document.querySelector('#feuer-einsatz-content');
	const value = (selector) => document.querySelector(selector)?.value || '';
	const guidance = panel.querySelector('[data-ai-guidance]');
	const updateGuidance = () => {
		if (!guidance) return;
		const categories = document.querySelectorAll('input[name="category_ids[]"]:checked').length;
		const keywords = panel.querySelectorAll('[data-ai-keyword]:checked').length;
		const extra = value('#feuer-ai-extra').split(',').some((item) => item.trim());
		const hints = [];
		if (!categories && !keywords && !extra) hints.push('Wählen Sie eine Einsatzkategorie oder mindestens ein zutreffendes Stichwort.');
		if (panel.querySelector('[data-ai-location]').checked && !value('#feuer-einsatz-place-street').trim() && !value('#feuer-einsatz-place-city').trim()) hints.push('Straße und Ort sind für die Übermittlung ausgewählt, aber beide Felder sind leer.');
		if (panel.querySelector('[data-ai-datetime]').checked && (!value('#feuer-einsatz-event-date').trim() || !value('#feuer-einsatz-event-time').trim())) hints.push('Datum und Uhrzeit sind für die Übermittlung ausgewählt; ergänzen Sie beide Angaben.');
		if (!hints.length) hints.push('Verwenden Sie nur bestätigte Angaben und prüfen Sie den Entwurf vor der Übernahme.');
		guidance.textContent = hints.join(' ');
	};
	if (guidance) {
		document.addEventListener('input', updateGuidance);
		document.addEventListener('change', updateGuidance);
		updateGuidance();
	}

	generate.addEventListener('click', async () => {
		if (preview.value.trim() && !window.confirm('Der vorhandene KI-Entwurf wird bei Erfolg ersetzt. Möchten Sie einen neuen Entwurf anfordern?')) return;
		const payload = new FormData();
		payload.append('action', 'feuer_einsatz_ai_generate');
		payload.append('nonce', panel.dataset.nonce);
		payload.append('report_id', panel.dataset.report);
		document.querySelectorAll('input[name="category_ids[]"]:checked').forEach((item) => payload.append('category_ids[]', item.value));
		const keywords = Array.from(panel.querySelectorAll('[data-ai-keyword]:checked'), (item) => item.value);
		value('#feuer-ai-extra').split(',').map((item) => item.trim()).filter(Boolean).forEach((item) => keywords.push(item));
		keywords.forEach((item) => payload.append('keywords[]', item));
		if (panel.querySelector('[data-ai-location]').checked) {
			payload.append('street', value('#feuer-einsatz-place-street'));
			payload.append('city', value('#feuer-einsatz-place-city'));
		}
		if (panel.querySelector('[data-ai-datetime]').checked) {
			payload.append('date', value('#feuer-einsatz-event-date'));
			payload.append('time', value('#feuer-einsatz-event-time'));
		}
		generate.disabled = true;
		insert.disabled = true;
		preview.disabled = true;
		status.textContent = 'Der KI-Entwurf wird angefordert. Bitte warten.';
		try {
			const response = await fetch(panel.dataset.url, { method: 'POST', credentials: 'same-origin', body: payload });
			const body = await response.text();
			let data;
			try {
				data = JSON.parse(body);
			} catch (_) {
				throw new Error('Der Server lieferte HTTP ' + response.status + ' ohne gültige JSON-Antwort. Serverantwort: ' + (body || '(leer)'));
			}
			if (!response.ok || !data || typeof data !== 'object' || !data.success || typeof data.data?.text !== 'string') {
				const messages = Array.isArray(data?.data?.messages) && data.data.messages.length ? data.data.messages.join(' ') : 'Der KI-Dienst hat keine gültige Antwort geliefert. Serverantwort: ' + body;
				throw new Error(messages);
			}
			preview.value = data.data.text;
			result.hidden = false;
			status.textContent = 'Entwurf erstellt. Prüfen Sie Inhalt und öffentliche Ortsangaben vor der Übernahme.';
		} catch (error) {
			status.textContent = 'Der Entwurf konnte nicht erstellt werden: ' + (error.message || String(error));
		} finally {
			generate.disabled = false;
			insert.disabled = false;
			preview.disabled = false;
		}
	});

	insert.addEventListener('click', () => {
		if (!content || !preview.value.trim()) return;
		if (content.value.trim() && !window.confirm('Der vorhandene Berichtstext wird im Formular ersetzt. Möchten Sie den geprüften Entwurf übernehmen?')) return;
		content.value = preview.value;
		content.dispatchEvent(new Event('input', { bubbles: true }));
		content.focus();
		status.textContent = 'Der Entwurf steht im Berichtsformular. Speichern Sie den Bericht nach Ihrer Prüfung.';
	});
}());
