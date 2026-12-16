/* Feuer Einsatzberichte · Walter Färber · https://wdmin.com/ */
(function () {
	'use strict';
	const panel = document.querySelector('.feuer-ai-assistant');
	if (!panel) return;
	const button = panel.querySelector('[data-ai-ask]');
	const question = panel.querySelector('#feuer-ai-question');
	const answer = panel.querySelector('[data-ai-answer]');
	button.addEventListener('click', async () => {
		if (!question.value.trim()) { answer.textContent = 'Geben Sie eine Frage zum Plugin ein.'; return; }
		const payload = new FormData();
		payload.append('action', 'feuer_einsatz_ai_question');
		payload.append('nonce', panel.dataset.nonce);
		payload.append('question', question.value);
		button.disabled = true;
		answer.textContent = 'Die Frage wird an den KI-Dienst gesendet. Bitte warten.';
		try {
			const response = await fetch(panel.dataset.url, { method: 'POST', credentials: 'same-origin', body: payload });
			const body = await response.text();
			let data;
			try { data = JSON.parse(body); }
			catch (_) { throw new Error('Der Server lieferte HTTP ' + response.status + ' ohne gültige JSON-Antwort. Serverantwort: ' + (body || '(leer)')); }
			if (!response.ok || !data?.success || typeof data.data?.text !== 'string') {
				const messages = Array.isArray(data?.data?.messages) && data.data.messages.length ? data.data.messages.join(' ') : 'Ungültige Serverantwort: ' + body;
				throw new Error(messages);
			}
			answer.textContent = data.data.text;
		} catch (error) {
			answer.textContent = 'Die Frage konnte nicht beantwortet werden: ' + (error.message || String(error));
		} finally { button.disabled = false; }
	});
}());
