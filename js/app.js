(function () {
	'use strict';

	const formatDate = (input, locale, timeStyle) => {
		if (!input) return '—';
		const value = typeof input === 'string' && /^\d{4}-\d{2}-\d{2}$/.test(input)
			? `${input}T00:00:00`
			: input;
		const date = new Date(value);
		const language = locale || (typeof document === 'undefined' ? 'en' : document.documentElement.lang || 'en');
		return Number.isNaN(date.valueOf()) ? String(input) : new Intl.DateTimeFormat(language, {dateStyle: 'medium', timeStyle}).format(date);
	};
	const waitingForSigner = (doc, signerId) => doc.status === 'pending_signature' && doc.is_closed !== true
		&& (doc.assignment?.signers ?? doc.signers ?? []).find((signer) => signer.id === signerId && signer.completed === false);
	const endsSession = (status, code) => status === 401 && (code === 'session_expired' || code === 'not_connected');
	const tabIndexForKey = (current, length, key) => {
		if (current < 0 || length < 1) return null;
		if (key === 'ArrowRight') return (current + 1) % length;
		if (key === 'ArrowLeft') return (current - 1 + length) % length;
		if (key === 'Home') return 0;
		if (key === 'End') return length - 1;
		return null;
	};
	/** Sends only what the editor changed, so a stale editor cannot undo a newer pause or signing change. */
	const endpointChanges = (endpoint, fields) => Object.fromEntries(Object.entries(fields).filter(([key, value]) => (
		key === 'events'
			? [...value].sort().join() !== [...(endpoint.events || [])].sort().join()
			: value !== (endpoint[key] ?? '')
	)));
	/** Assinafy refuses to retry tests, and events their endpoint no longer receives. */
	const canRetry = (delivery, endpoints) => delivery.delivered === false && Boolean(delivery.id) && delivery.event !== 'webhook_test'
		&& endpoints.some((endpoint) => endpoint.id === delivery.endpoint_id && endpoint.is_active === true && (endpoint.events || []).includes(delivery.event));
	if (typeof module !== 'undefined' && module.exports) module.exports = {formatDate, endsSession, tabIndexForKey, waitingForSigner, endpointChanges, canRetry};

	const root = typeof document === 'undefined' ? null : document.getElementById('assinafy-app');
	if (!root) return;

	const $ = (selector, scope = document) => scope.querySelector(selector);
	const $$ = (selector, scope = document) => Array.from(scope.querySelectorAll(selector));
	// Every translation is written through textContent, so escaping here would show entities such as &amp;.
	const tr = (message, vars = {}) => typeof t === 'function' ? t('assinafy', message, vars, undefined, {escape: false, sanitize: false}) : message;
	const state = {
		connected: false,
		folder: '',
		filesRequest: 0,
		fileId: null,
		files: new Map(),
		preparedDocuments: new Map(),
		sendBusy: false,
		documentId: null,
		preparedKey: '',
		quoteId: '',
		quote: null,
		contracts: [],
		pages: {
			documents: {number: 1, request: 0, items: []},
			envelopes: {number: 1, request: 0, items: []},
			contracts: {number: 1, request: 0, items: []},
		},
		webhookEndpoints: [],
		editingEndpoint: null,
	};

	class ApiError extends Error {
		constructor(message, status, code) {
			super(message);
			this.status = status;
			this.code = code;
		}
	}

	async function api(path, options = {}) {
		const method = options.method || 'GET';
		const query = new URLSearchParams();
		Object.entries(options.query || {}).forEach(([key, value]) => {
			if (value !== '' && value !== null && value !== undefined) query.set(key, String(value));
		});
		const suffix = query.size ? `?${query.toString()}` : '';
		const response = await fetch(OC.generateUrl(`/apps/assinafy${path}`) + suffix, {
			method,
			headers: {
				Accept: 'application/json',
				requesttoken: OC.requestToken,
				...(options.body === undefined ? {} : {'Content-Type': 'application/json'}),
			},
			body: options.body === undefined ? undefined : JSON.stringify(options.body),
		});
		let data = {};
		try {
			data = await response.json();
		} catch (_) {
			throw new ApiError(tr('The server returned an unreadable response.'), response.status, 'invalid_response');
		}
		if (!response.ok) {
			// Nextcloud's own rate limit answers with an empty list; Assinafy's carries a message.
			if (response.status === 429 && !data.message) throw new ApiError(tr('Too many requests. Try again later.'), 429, 'rate_limited');
			const code = data.error || 'request_failed';
			// Ask the server for the real state; the administrator may also have removed the OAuth client.
			if (endsSession(response.status, code)) bootstrap().catch(report);
			throw new ApiError(tr(data.message || 'The operation could not be completed.'), response.status, code);
		}
		return data;
	}

	function announce(message, type = 'info') {
		$('#assinafy-live').textContent = message;
		if (OC.Notification && typeof OC.Notification.showTemporary === 'function') {
			OC.Notification.showTemporary(message, {type});
		}
	}

	function report(error) {
		announce(error instanceof Error ? error.message : tr('The operation could not be completed.'), 'error');
	}

	async function withBusy(button, label, operation) {
		const form = button.closest('#assinafy-send-form');
		if (form && state.sendBusy) return;
		if (form) { state.sendBusy = true; form.inert = true; }
		const original = button.textContent;
		button.disabled = true;
		button.textContent = label;
		try {
			return await operation();
		} finally {
			button.disabled = false;
			button.textContent = original;
			if (form) { state.sendBusy = false; form.inert = false; }
		}
	}

	/** Keeps a second click or Enter from repeating a write. */
	async function submitOnce(event, operation) {
		event.preventDefault();
		const button = $('button[type=submit]', event.currentTarget);
		if (button.disabled) return;
		button.disabled = true;
		try {
			await operation();
		} finally {
			button.disabled = false;
		}
	}

	const value = (selector) => $(selector).value.trim();
	const display = (input) => input === null || input === undefined || input === '' ? '—' : String(input);
	const formatNumber = (input) => typeof input === 'number' && Number.isFinite(input)
		? new Intl.NumberFormat(document.documentElement.lang || 'en', {maximumFractionDigits: 4}).format(input)
		: '—';
	const wait = (milliseconds) => new Promise((resolve) => window.setTimeout(resolve, milliseconds));

	function cell(text) {
		const td = document.createElement('td');
		td.textContent = display(text);
		return td;
	}

	function table(headers, rows, emptyMessage) {
		if (!rows.length) {
			const empty = document.createElement('p');
			empty.className = 'assinafy-empty';
			empty.textContent = emptyMessage;
			return empty;
		}
		const element = document.createElement('table');
		const head = document.createElement('thead');
		const headRow = document.createElement('tr');
		headers.forEach((header) => {
			const th = document.createElement('th');
			th.scope = 'col';
			th.textContent = header;
			headRow.append(th);
		});
		head.append(headRow);
		const body = document.createElement('tbody');
		rows.forEach((row) => body.append(row));
		element.append(head, body);
		return element;
	}

	function setConnected(bootstrap) {
		state.connected = bootstrap.connected === true;
		const configured = bootstrap.configured === true;
		const account = bootstrap.account || {};
		$('#assinafy-connect').hidden = state.connected || !configured;
		$('#assinafy-disconnect').hidden = !state.connected;
		$('#assinafy-locked').hidden = state.connected;
		$$('.assinafy-tabs, .assinafy-panel').forEach((node) => {
			if (!state.connected) node.hidden = true;
		});
		if (state.connected) {
			$('.assinafy-tabs').hidden = false;
			changePanel('send').catch(report);
			$('#assinafy-connection-state').textContent = tr('Connected');
			$('#assinafy-connection-state').className = 'assinafy-status is-connected';
			$('#assinafy-connection-copy').textContent = tr('{workspace} · {user}', {
				workspace: account.name || tr('Assinafy workspace'),
				user: account.user || account.email || tr('Connected user'),
			});
			loadFiles('').catch(report);
		} else {
			resetSendForm();
			$('#assinafy-embed-dialog').close();
			$('#assinafy-history-dialog').close();
			state.contracts = [];
			state.webhookEndpoints = [];
			resetWebhookEditor();
			showSecret(null);
			$('#assinafy-connection-state').textContent = configured ? tr('Not connected') : tr('Setup required');
			$('#assinafy-connection-state').className = 'assinafy-status';
			$('#assinafy-connection-copy').textContent = configured
				? tr('Connect your account to send and track documents.')
				: tr('An administrator must add the Assinafy OAuth client ID.');
			$('#assinafy-locked p').textContent = configured
				? tr('Connect your account to send and track documents.')
				: tr('Your administrator must configure the OAuth client before you can connect.');
		}
	}

	async function bootstrap() {
		setConnected(await api('/api/bootstrap'));
	}

	async function loadFiles(path) {
		const request = state.filesRequest += 1;
		const data = await api('/api/files', {query: {path}});
		if (request !== state.filesRequest) return;
		state.folder = path;
		$('#assinafy-folder-path').textContent = `/${path}`;
		$('#assinafy-folder-up').hidden = path === '';
		const list = $('#assinafy-file-list');
		list.replaceChildren();
		if (!data.items.length) {
			const empty = document.createElement('p');
			empty.className = 'assinafy-empty';
			empty.textContent = tr('This folder contains no folders or PDF files.');
			list.append(empty);
			return;
		}
		data.items.forEach((item) => {
			if (item.type === 'folder') {
				const folder = document.createElement('button');
				folder.type = 'button';
				folder.className = 'assinafy-file-row is-folder';
				folder.textContent = item.name;
				folder.addEventListener('click', () => loadFiles(item.path).catch(report));
				list.append(folder);
				return;
			}
			const label = document.createElement('label');
			label.className = 'assinafy-file-row';
			const radio = document.createElement('input');
			radio.type = isEnvelope() ? 'checkbox' : 'radio';
			radio.name = 'assinafy-file';
			radio.value = item.id;
			radio.checked = isEnvelope() ? state.files.has(Number(item.id)) : Number(item.id) === state.fileId;
			radio.addEventListener('change', () => {
				if (!isEnvelope()) { selectFile(item); return; }
				if (radio.checked) state.files.set(Number(item.id), item);
				else {
					state.files.delete(Number(item.id));
					state.preparedDocuments.delete(Number(item.id));
				}
				$('#assinafy-selected-files').textContent = Array.from(state.files.values(), (file) => file.name).join(', ');
				clearQuote();
			});
			const name = document.createElement('span');
			name.textContent = item.name;
			const size = document.createElement('small');
			size.textContent = formatBytes(item.size);
			label.append(radio, name, size);
			list.append(label);
		});
	}

	function formatBytes(bytes) {
		if (!Number.isFinite(Number(bytes))) return '';
		return new Intl.NumberFormat(document.documentElement.lang || 'en', {style: 'unit', unit: 'megabyte', maximumFractionDigits: 1}).format(Number(bytes) / 1048576);
	}

	function selectFile(item) {
		state.fileId = Number(item.id);
		state.documentId = null;
		state.preparedKey = '';
		$('#assinafy-title').value = String(item.name).replace(/\.pdf$/i, '');
		clearQuote();
	}

	function clearQuote() {
		state.quoteId = '';
		state.quote = null;
		$('#assinafy-quote').hidden = true;
		$('#assinafy-quote').replaceChildren();
		$('#assinafy-send').disabled = true;
	}

	function addRecipient() {
		const container = document.createElement('fieldset');
		container.className = 'assinafy-recipient';
		const legend = document.createElement('legend');
		legend.textContent = tr('Recipient {number}', {number: $$('.assinafy-recipient').length + 1});
		container.append(legend);

		const fields = document.createElement('div');
		fields.className = 'assinafy-recipient-grid';
		fields.append(
			labeledInput(tr('Full name'), 'name', 'text', '', true),
			labeledInput(tr('Email'), 'email', 'email', '', true),
		);

		const methodLabel = labeledSelect(tr('Signature method'), 'method', [
			['email', tr('Email')],
			['whatsapp', tr('WhatsApp')],
			['biometric', tr('Biometric identity')],
			['certificate', tr('A1 / A3 digital certificate')],
		], 'email');
		const notificationLabel = labeledSelect(tr('Notification'), 'notification', [
			['email', tr('Email')],
			['whatsapp', tr('WhatsApp')],
		], 'email');
		const method = $('select', methodLabel);
		const notification = $('select', notificationLabel);
		fields.append(methodLabel, notificationLabel);

		const phone = labeledInput(tr('WhatsApp phone'), 'phone', 'tel', '', false);
		phone.classList.add('assinafy-method-field', 'is-phone');
		const taxId = labeledInput(tr('CPF or CNPJ'), 'taxId', 'text', '', false);
		taxId.classList.add('assinafy-method-field', 'is-tax-id');
		const embeddedLabel = document.createElement('label');
		embeddedLabel.className = 'assinafy-check assinafy-embedded';
		const embedded = document.createElement('input');
		embedded.type = 'checkbox';
		embedded.className = 'embedded';
		const embeddedText = document.createElement('span');
		embeddedText.textContent = tr('Sign inside Nextcloud');
		embeddedLabel.append(embedded, embeddedText);
		fields.append(phone, taxId, embeddedLabel);
		container.append(fields);

		const remove = document.createElement('button');
		remove.type = 'button';
		remove.className = 'assinafy-remove-recipient';
		remove.textContent = tr('Remove recipient');
		remove.addEventListener('click', () => {
			if ($$('.assinafy-recipient').length === 1) return;
			container.remove();
			renumberRecipients();
			clearQuote();
		});
		container.append(remove);
		method.addEventListener('change', () => {
			toggleRecipientFields(container);
			clearQuote();
		});
		notification.addEventListener('change', () => {
			toggleRecipientFields(container);
			clearQuote();
		});
		$('#assinafy-recipients').append(container);
		toggleRecipientFields(container);
	}

	function labeledInput(labelText, className, type, initial, required) {
		const label = document.createElement('label');
		label.textContent = labelText;
		const input = document.createElement('input');
		input.type = type;
		input.className = className;
		input.value = initial;
		input.required = required;
		if (type === 'email') input.maxLength = 255;
		if (className === 'name') input.maxLength = 255;
		label.append(input);
		return label;
	}

	function labeledSelect(labelText, className, options, initial) {
		const label = document.createElement('label');
		label.textContent = labelText;
		const select = document.createElement('select');
		select.className = className;
		options.forEach(([key, text]) => {
			const option = document.createElement('option');
			option.value = key;
			option.textContent = text;
			option.selected = key === initial;
			select.append(option);
		});
		label.append(select);
		return label;
	}

	function toggleRecipientFields(container) {
		const method = $('.method', container).value;
		const notification = $('.notification', container);
		const phone = $('.is-phone', container);
		const taxId = $('.is-tax-id', container);
		const embedded = $('.embedded', container);
		if (method === 'email' || method === 'whatsapp') {
			notification.value = method;
			notification.disabled = true;
		} else {
			notification.disabled = false;
		}
		phone.hidden = notification.value !== 'whatsapp';
		taxId.hidden = !['biometric', 'certificate'].includes(method);
		taxId.firstChild.nodeValue = method === 'biometric' ? tr('CPF') : tr('CPF or CNPJ');
		$('input', phone).required = notification.value === 'whatsapp';
		$('input', taxId).required = ['biometric', 'certificate'].includes(method);
		embedded.disabled = !['email', 'whatsapp'].includes(method);
		if (embedded.disabled) embedded.checked = false;
	}

	function renumberRecipients() {
		$$('.assinafy-recipient').forEach((recipient, index) => {
			$('legend', recipient).textContent = tr('Recipient {number}', {number: index + 1});
		});
	}

	function recipients() {
		return $$('.assinafy-recipient').map((recipient) => ({
			name: $('.name', recipient).value.trim(),
			email: $('.email', recipient).value.trim(),
			method: $('.method', recipient).value,
			notification: $('.notification', recipient).value,
			phone: $('.phone', recipient).value.trim(),
			taxId: $('.taxId', recipient).value.trim(),
			embedded: $('.embedded', recipient).checked,
		}));
	}

	function contractInput(prefix) {
		return {
			counterparty_name: value(`#${prefix}-counterparty`),
			counterparty_taxpayer_id: value(`#${prefix}-tax-id`),
			start_date: value(`#${prefix}-start`),
			end_date: value(`#${prefix}-end`),
			value: value(`#${prefix}-value`),
			currency: value(`#${prefix}-currency`),
			renewal_term_months: value(`#${prefix}-renewal`),
			notice_period_days: value(`#${prefix}-notice`),
			auto_renew: $(`#${prefix}-auto-renew`).checked,
		};
	}

	const isEnvelope = () => $('#assinafy-envelope-mode').checked;

	async function estimateWithRetry(path, body) {
		for (let attempt = 0; ; attempt += 1) {
			try {
				return await api(path, {method: 'POST', body});
			} catch (error) {
				if (error.code === 'document_unavailable') forgetPrepared();
				if (error.code !== 'document_not_ready' || attempt === 19) throw error;
				$('#assinafy-live').textContent = tr('Assinafy is preparing the PDF…');
				await wait(2000);
			}
		}
	}

	async function reviewPrice(event) {
		event.preventDefault();
		const form = $('#assinafy-send-form');
		if (!form.reportValidity()) return;
		if (state.sendBusy) return;
		if (isEnvelope() ? state.files.size === 0 : !state.fileId) {
			announce(tr('Choose a PDF file first.'), 'error');
			return;
		}
		const button = $('#assinafy-estimate');
		await withBusy(button, tr('Preparing…'), async () => {
			const title = value('#assinafy-title');
			clearQuote();
			if (isEnvelope()) {
				if (state.files.size > 20 || recipients().length > 20) throw new Error(tr('Envelopes support up to 20 PDFs and 20 recipients.'));
				for (const [id, file] of state.files) {
					if (!state.preparedDocuments.has(id)) {
						const prepared = await api('/api/documents/prepare', {method: 'POST', body: {fileId: id, title: file.name.replace(/\.pdf$/i, '').slice(0, 250)}});
						state.preparedDocuments.set(id, prepared.id);
					}
				}
				const quote = await estimateWithRetry('/api/envelopes/estimate', envelopeInput());
				state.quoteId = quote.quoteId;
				state.quote = quote.estimate;
				renderQuote();
				return;
			}
			const key = `${state.fileId}:${title}`;
			if (!state.documentId || state.preparedKey !== key) {
				const document = await api('/api/documents/prepare', {method: 'POST', body: {fileId: state.fileId, title}});
				state.documentId = document.id;
				state.preparedKey = key;
			}
			const quote = await estimateWithRetry(`/api/documents/${encodeURIComponent(state.documentId)}/estimate`, {
				recipients: recipients(),
				ordered: $('#assinafy-ordered').checked,
			});
			state.quoteId = quote.quoteId;
			state.quote = quote.estimate;
			renderQuote();
		});
	}

	function renderQuote() {
		const quote = state.quote;
		$('#assinafy-live').textContent = '';
		const section = $('#assinafy-quote');
		section.replaceChildren();
		section.hidden = false;
		const heading = document.createElement('h2');
		heading.textContent = tr('Review the Assinafy price');
		const summary = document.createElement('div');
		summary.className = 'assinafy-quote-summary';
		[
			[tr('Estimated credits'), formatNumber(quote.total_credits)],
			[tr('Credit balance'), quote.credit_balance === null ? tr('Unlimited') : formatNumber(quote.credit_balance)],
			[tr('Document balance'), quote.document_balance === null ? tr('Unlimited') : formatNumber(quote.document_balance)],
		].forEach(([label, amount]) => {
			const item = document.createElement('div');
			const strong = document.createElement('strong');
			strong.textContent = amount;
			const span = document.createElement('span');
			span.textContent = label;
			item.append(strong, span);
			summary.append(item);
		});
		section.append(heading, summary);

		if (Array.isArray(quote.breakdown) && quote.breakdown.length) {
			const list = document.createElement('ul');
			quote.breakdown.forEach((line) => {
				const item = document.createElement('li');
				item.textContent = `${line.name || line.code || tr('Charge')}: ${formatNumber(line.cost)}`;
				list.append(item);
			});
			section.append(list);
		}
		if (quote.needs_extra_document === true) {
			const note = document.createElement('p');
			note.textContent = tr('This request also uses an additional document allowance at {credits} credits.', {credits: formatNumber(quote.extra_document_cost)});
			section.append(note);
		}
		const sufficient = quote.has_sufficient_resources === true;
		const status = document.createElement('p');
		status.className = sufficient ? 'assinafy-good' : 'assinafy-warning';
		status.textContent = sufficient
			? tr('Resources are available. Review the recipients, then send.')
			: display(quote.message || quote.blocking_reason || tr('The Assinafy workspace does not have enough resources.'));
		section.append(status);
		$('#assinafy-send').disabled = !sufficient;
	}

	function envelopeInput() {
		return {
			name: value('#assinafy-title'),
			documentIds: Array.from(state.files.keys(), (id) => state.preparedDocuments.get(id)),
			recipients: recipients(),
			expiresInDays: Number($('#assinafy-expiry').value),
		};
	}

	async function sendDocument() {
		if (state.sendBusy || (!isEnvelope() && !state.documentId) || !state.quoteId) return;
		if (!$('#assinafy-send-form').reportValidity()) return;
		const button = $('#assinafy-send');
		try {
			const result = await withBusy(button, tr('Sending…'), async () => {
				if (isEnvelope()) {
					await api('/api/envelopes/send', {method: 'POST', body: {...envelopeInput(), quoteId: state.quoteId, message: value('#assinafy-message')}});
					return {};
				}
				const details = $('.assinafy-contract-details');
				return api(`/api/documents/${encodeURIComponent(state.documentId)}/send`, {
					method: 'POST',
					body: {
						recipients: recipients(),
						ordered: $('#assinafy-ordered').checked,
						quoteId: state.quoteId,
						message: value('#assinafy-message'),
						expiresInDays: Number($('#assinafy-expiry').value),
						contract: details.open ? contractInput('assinafy-contract') : [],
					},
				});
			});
			if (result.contractError) {
				announce(tr('The document was sent, but its contract terms were not saved: {message}', {message: tr(result.contractError)}), 'error');
			} else {
				announce(isEnvelope() ? tr('The envelope was sent for signature.') : tr('The document was sent for signature.'), 'success');
			}
			resetSendForm();
		} catch (error) {
			clearQuote();
			throw error;
		}
	}

	/** The next price review uploads again, because Assinafy no longer accepts the earlier upload. */
	function forgetPrepared() {
		state.preparedDocuments.clear();
		state.documentId = null;
		state.preparedKey = '';
	}

	function clearFileSelection() {
		state.fileId = null;
		state.files.clear();
		$('#assinafy-selected-files').textContent = '';
		forgetPrepared();
	}

	function resetSendForm() {
		clearFileSelection();
		$('#assinafy-send-form').reset();
		$('.assinafy-contract-details').open = false;
		$('#assinafy-ordered').disabled = false;
		$('#assinafy-title').maxLength = 250;
		$('.assinafy-contract-details').hidden = false;
		$('#assinafy-recipients').replaceChildren();
		addRecipient();
		clearQuote();
		if (state.connected) loadFiles(state.folder).catch(report);
	}

	/** Loads one page of a list. A failed or superseded request leaves the shown page and its number alone. */
	async function fetchPage(list, path, page, size, query = {}) {
		const pager = state.pages[list];
		const request = pager.request += 1;
		const {items} = await api(path, {query: {...query, page}});
		if (request !== pager.request) return null;
		// Assinafy answers a page past the end with the last page again.
		const repeated = page > pager.number && JSON.stringify(items) === JSON.stringify(pager.items);
		if (!repeated) pager.number = page;
		pager.items = items;
		$(`#assinafy-${list}-prev`).disabled = pager.number === 1;
		$(`#assinafy-${list}-next`).disabled = repeated || items.length < size;
		$(`#assinafy-${list}-page`).textContent = tr('Page {number}', {number: pager.number});
		return items;
	}

	async function loadDocuments(page = state.pages.documents.number) {
		const items = await fetchPage('documents', '/api/documents', page, 50, {search: value('#assinafy-document-search'), status: value('#assinafy-document-status')});
		if (!items) return;
		const rows = items.map((item) => {
			const row = document.createElement('tr');
			row.append(
				cell(item.name || item.id),
				cell(item.status),
				cell(formatDate(item.updated_at || item.created_at)),
				cell(item.id),
			);
			const actions = document.createElement('td');
			if (item.assignment) {
				const history = document.createElement('button');
				history.type = 'button';
				history.textContent = tr('Notifications');
				history.addEventListener('click', () => withBusy(history, tr('Opening…'), () => showNotifications(item)).catch(report));
				actions.append(history);
			}
			(item.assignment?.signing_urls || []).filter(({embedded}) => embedded === true).forEach(({signer_id: signerId}) => {
				const signer = waitingForSigner(item, signerId);
				if (signer) actions.append(embedButton(item.id, signerId, signer.full_name));
			});
			row.append(actions);
			return row;
		});
		$('#assinafy-documents-list').replaceChildren(table(
			[tr('Document'), tr('Status'), tr('Updated'), tr('ID'), tr('Actions')],
			rows,
			tr('No documents match these filters.'),
		));
	}

	async function showNotifications(doc) {
		const data = await api(`/api/documents/${encodeURIComponent(doc.id)}/notification-history`);
		if (!state.connected || $('#assinafy-panel-documents').hidden) return;
		const labels = {sent: tr('Sent'), delivered: tr('Delivered'), opened: tr('Opened'), failed: tr('Failed')};
		const timestamp = (value) => cell(formatDate(value, undefined, 'short'));
		const rows = data.items.flatMap(({signer_id: id, notification_history: entries}) => {
			const signer = doc.assignment.signers?.find((person) => person.id === id);
			return entries.map((entry) => {
				const row = document.createElement('tr');
				row.append(
					cell(signer?.full_name || id), cell(signer?.notification_methods?.[0]), cell(entry.event),
					cell(labels[entry.status] || entry.status), timestamp(entry.sent_at), timestamp(entry.delivered_at),
					timestamp(entry.opened_at), timestamp(entry.failed_at), cell(entry.error_message || entry.error_code),
				);
				return row;
			});
		});
		$('#assinafy-history-title').textContent = tr('Notifications for {document}', {document: doc.name || doc.id});
		$('#assinafy-history').replaceChildren(table(
			[tr('Full name'), tr('Notification'), tr('Event'), tr('Status'), tr('Sent'), tr('Delivered'), tr('Opened'), tr('Failed'), tr('Reason')],
			rows, tr('No notification attempts yet.'),
		));
		$('#assinafy-history-dialog').showModal();
	}

	async function loadEnvelopes(page = state.pages.envelopes.number) {
		const items = await fetchPage('envelopes', '/api/envelopes', page, 20);
		if (!items) return;
		const rows = items.map((item) => {
			const row = document.createElement('tr');
			row.append(cell(item.name), cell((item.documents || []).map((doc) => `${doc.name}: ${doc.status}`).join(', ')), cell(formatDate(item.created_at)));
			const actions = document.createElement('td');
			(item.signing_urls || []).filter(({embedded}) => embedded === true).forEach(({signer_id: signerId}) => {
				const documentForSigner = (item.documents || []).find((doc) => waitingForSigner(doc, signerId));
				if (documentForSigner) {
					const signer = documentForSigner.signers.find(({id}) => id === signerId);
					actions.append(embedButton(documentForSigner.id, signerId, signer?.full_name));
				}
			});
			const button = document.createElement('button');
			button.type = 'button';
			button.textContent = tr('Cancel envelope');
			button.addEventListener('click', async () => {
				if (!window.confirm(tr('Cancel all unsigned documents in this envelope?'))) return;
				try {
					await withBusy(button, tr('Saving…'), () => api(`/api/envelopes/${encodeURIComponent(item.id)}/cancel`, {method: 'PUT'}));
					await loadEnvelopes();
				} catch (error) { report(error); }
			});
			actions.append(button);
			row.append(actions);
			return row;
		});
		$('#assinafy-envelopes-list').replaceChildren(table([tr('Envelope'), tr('Documents'), tr('Created'), tr('Actions')], rows, tr('No envelopes were returned.')));
	}

	function embedButton(documentId, signerId, name) {
		const button = document.createElement('button');
		button.type = 'button';
		button.textContent = tr('Open signing for {name}', {name: name || tr('recipient')});
		button.addEventListener('click', async () => {
			try {
				await withBusy(button, tr('Opening…'), async () => {
					const session = await api(`/api/documents/${encodeURIComponent(documentId)}/signers/${encodeURIComponent(signerId)}/embed-session`, {method: 'POST', body: {}});
					if (!state.connected || !button.isConnected || button.closest('[hidden]')) return;
					$('#assinafy-embed-frame').src = session.url;
					$('#assinafy-embed-dialog').showModal();
				});
			} catch (error) { report(error); }
		});
		return button;
	}

	function documentIdFor(contract) {
		return contract.document_id || (contract.document && contract.document.id) || '';
	}

	async function loadContracts(page = state.pages.contracts.number) {
		const items = await fetchPage('contracts', '/api/contracts', page, 25, {search: value('#assinafy-contract-search'), status: value('#assinafy-contract-status')});
		if (!items) return;
		state.contracts = items;
		const rows = items.map((contract, index) => {
			const row = document.createElement('tr');
			row.append(
				cell(contract.counterparty_name || (contract.document && contract.document.name) || documentIdFor(contract)),
				cell(contract.status),
				cell(formatDate(contract.end_date)),
			);
			const actions = document.createElement('td');
			[['edit', tr('Edit')], ['renew', tr('Renew')], ['terminate', tr('Terminate')]].forEach(([action, label]) => {
				const button = document.createElement('button');
				button.type = 'button';
				button.dataset.contractAction = action;
				button.dataset.contractIndex = String(index);
				button.textContent = label;
				button.disabled = !documentIdFor(contract) || !contract.updated_at
					|| (action === 'renew' && (!contract.term || !contract.end_date || contract.status === 'terminated'))
					|| (action === 'terminate' && contract.status === 'terminated');
				actions.append(button);
			});
			row.append(actions);
			return row;
		});
		$('#assinafy-contracts-list').replaceChildren(table(
			[tr('Contract'), tr('Status'), tr('End date'), tr('Actions')],
			rows,
			tr('No contracts match these filters.'),
		));
	}

	function editContract(contract) {
		const editor = $('#assinafy-contract-editor');
		$('#assinafy-editor-document-id').value = documentIdFor(contract);
		$('#assinafy-editor-updated-at').value = contract.updated_at || '';
		$('#assinafy-editor-counterparty').value = contract.counterparty_name || '';
		$('#assinafy-editor-tax-id').value = contract.counterparty_taxpayer_id || '';
		$('#assinafy-editor-start').value = contract.start_date || '';
		$('#assinafy-editor-end').value = contract.end_date || '';
		$('#assinafy-editor-value').value = contract.value ?? '';
		$('#assinafy-editor-currency').value = contract.currency || '';
		$('#assinafy-editor-renewal').value = contract.renewal_term_months ?? '';
		$('#assinafy-editor-notice').value = contract.notice_period_days ?? '';
		$('#assinafy-editor-auto-renew').checked = contract.auto_renew === true;
		editor.hidden = false;
		editor.scrollIntoView({behavior: 'smooth', block: 'start'});
	}

	async function contractAction(event) {
		const button = event.target.closest('[data-contract-action]');
		if (!button) return;
		const contract = state.contracts[Number(button.dataset.contractIndex)];
		const documentId = documentIdFor(contract);
		if (button.dataset.contractAction === 'edit') {
			editContract(contract);
			return;
		}
		if (button.dataset.contractAction === 'renew') {
			return withBusy(button, tr('Saving…'), async () => {
				await api(`/api/documents/${encodeURIComponent(documentId)}/contract/renew`, {
					method: 'POST', body: {term: contract.term, updatedAt: contract.updated_at},
				});
				announce(tr('The contract was renewed.'), 'success');
				await loadContracts();
			});
		}
		$('#assinafy-termination-document-id').value = documentId;
		$('#assinafy-termination-updated-at').value = contract.updated_at || '';
		$('#assinafy-termination-reason').value = '';
		$('#assinafy-termination-editor').hidden = false;
		$('#assinafy-termination-editor').scrollIntoView({behavior: 'smooth', block: 'start'});
	}

	async function saveContract() {
		const documentId = value('#assinafy-editor-document-id');
		const terms = contractInput('assinafy-editor');
		terms.updated_at = value('#assinafy-editor-updated-at');
		await api(`/api/documents/${encodeURIComponent(documentId)}/contract`, {method: 'PUT', body: {terms}});
		$('#assinafy-contract-editor').hidden = true;
		announce(tr('The contract terms were saved.'), 'success');
		await loadContracts();
	}

	async function terminateContract() {
		const documentId = value('#assinafy-termination-document-id');
		await api(`/api/documents/${encodeURIComponent(documentId)}/contract/terminate`, {method: 'POST', body: {
			reason: value('#assinafy-termination-reason'),
			updatedAt: value('#assinafy-termination-updated-at'),
		}});
		$('#assinafy-termination-editor').hidden = true;
		announce(tr('The contract termination was recorded.'), 'success');
		await loadContracts();
	}

	async function loadWebhooks() {
		// Members without access to every team may read endpoints but not the delivery history.
		const results = await Promise.allSettled([
			api('/api/webhooks/event-types'),
			api('/api/webhooks/endpoints'),
			api('/api/webhooks/deliveries'),
		]);
		[renderEventTypes, renderEndpoints, renderDeliveries].forEach((render, index) => {
			if (results[index].status === 'fulfilled') render(results[index].value.items);
		});
		// Shown in its own section, so it cannot replace the result of a change that was just saved.
		if (results[2].status === 'rejected') $('#assinafy-webhook-deliveries').replaceChildren(table([], [], results[2].reason.message));
		const failure = results.slice(0, 2).find(({status}) => status === 'rejected');
		if (failure) throw failure.reason;
	}

	function renderEventTypes(items) {
		const target = $('#assinafy-webhook-events');
		const checked = new Set($$('input:checked', target).map((input) => input.value));
		target.replaceChildren();
		items.forEach((item) => {
			const label = document.createElement('label');
			label.className = 'assinafy-check';
			const input = document.createElement('input');
			input.type = 'checkbox';
			input.value = item.id;
			input.checked = checked.has(item.id);
			const text = document.createElement('span');
			text.textContent = item.description || item.id;
			label.append(input, text);
			target.append(label);
		});
	}

	const endpointPaused = (endpoint) => endpoint.is_active === false || endpoint.is_held === true;

	function renderEndpoints(items) {
		state.webhookEndpoints = items;
		const rows = items.map((endpoint, index) => {
			const paused = endpointPaused(endpoint);
			const row = document.createElement('tr');
			row.append(cell(endpoint.name || endpoint.url), cell(endpoint.url), cell(paused ? tr('Paused') : tr('Active')));
			const actions = document.createElement('td');
			[
				['edit', tr('Edit')],
				['test', tr('Send test')],
				['toggle', paused ? tr('Resume') : tr('Pause')],
				['signing', endpoint.signing_enabled === true ? tr('Disable signing') : tr('Enable signing')],
				['rotate', tr('Rotate secret')],
				['delete', tr('Delete')],
			].forEach(([action, label]) => {
				const button = document.createElement('button');
				button.type = 'button';
				button.textContent = label;
				button.dataset.webhookAction = action;
				button.dataset.endpointId = endpoint.id;
				button.dataset.endpointIndex = String(index);
				button.disabled = action === 'rotate' && endpoint.signing_enabled !== true;
				actions.append(button);
			});
			row.append(actions);
			return row;
		});
		$('#assinafy-webhook-endpoints').replaceChildren(table(
			[tr('Endpoint'), tr('URL'), tr('Status'), tr('Actions')], rows, tr('No webhook endpoints are configured.'),
		));
	}

	function renderDeliveries(items) {
		const rows = items.map((delivery) => {
			const row = document.createElement('tr');
			row.append(
				cell(delivery.event),
				cell(delivery.delivered === true ? tr('Delivered') : tr('Failed')),
				cell(formatDate(delivery.created_at || delivery.updated_at)),
			);
			const actions = document.createElement('td');
			if (canRetry(delivery, state.webhookEndpoints)) {
				const retry = document.createElement('button');
				retry.type = 'button';
				retry.textContent = tr('Retry');
				retry.dataset.deliveryId = delivery.id;
				actions.append(retry);
			}
			row.append(actions);
			return row;
		});
		$('#assinafy-webhook-deliveries').replaceChildren(table(
			[tr('Event'), tr('Result'), tr('Created'), tr('Actions')], rows, tr('No webhook deliveries were returned.'),
		));
	}

	function showSecret(secret) {
		const box = $('#assinafy-webhook-secret');
		box.replaceChildren();
		box.hidden = true;
		// A secret that arrives while another tab is open waits here, because Assinafy returns it only once.
		if (typeof secret !== 'string' || !secret || !state.connected) return;
		const text = document.createElement('p');
		text.textContent = tr('Store this signing secret now. Assinafy will not show it again.');
		const code = document.createElement('code');
		code.textContent = secret;
		const copy = document.createElement('button');
		copy.type = 'button';
		copy.textContent = tr('Copy secret');
		copy.addEventListener('click', async () => {
			try {
				await navigator.clipboard.writeText(secret);
				announce(tr('The webhook secret was copied.'), 'success');
			} catch (error) { report(error); }
		});
		box.append(text, code, copy);
		box.hidden = false;
	}

	async function createWebhook() {
		const events = $$('#assinafy-webhook-events input:checked').map((input) => input.value);
		if (!events.length) {
			announce(tr('Choose at least one webhook event.'), 'error');
			return;
		}
		const fields = {
			name: value('#assinafy-webhook-name'),
			url: value('#assinafy-webhook-url'),
			email: value('#assinafy-webhook-email'),
			events,
		};
		const editing = state.editingEndpoint;
		const changes = editing && endpointChanges(editing, {...fields, signing_enabled: $('#assinafy-webhook-signing').checked});
		if (editing && !Object.keys(changes).length) {
			resetWebhookEditor();
			return;
		}
		const data = editing
			? await api(`/api/webhooks/endpoints/${encodeURIComponent(editing.id)}`, {method: 'PUT', body: {changes}})
			: await api('/api/webhooks/endpoints', {method: 'POST', body: {
				...fields,
				isActive: true,
				signingEnabled: $('#assinafy-webhook-signing').checked,
			}});
		showSecret(data.secret);
		announce(editing ? tr('The webhook endpoint was updated.') : tr('The webhook endpoint was created.'), 'success');
		resetWebhookEditor();
		await loadWebhooks();
	}

	function editWebhook(endpoint) {
		state.editingEndpoint = endpoint;
		$('#assinafy-webhook-name').value = endpoint.name || '';
		// A saved name can be changed but not removed.
		$('#assinafy-webhook-name').required = Boolean(endpoint.name);
		$('#assinafy-webhook-url').value = endpoint.url || '';
		$('#assinafy-webhook-email').value = endpoint.email || '';
		$('#assinafy-webhook-signing').checked = endpoint.signing_enabled === true;
		const events = new Set(Array.isArray(endpoint.events) ? endpoint.events : []);
		$$('#assinafy-webhook-events input').forEach((input) => { input.checked = events.has(input.value); });
		$('#assinafy-webhook-submit').textContent = tr('Save endpoint');
		$('#assinafy-webhook-cancel').hidden = false;
		$('#assinafy-webhook-form').scrollIntoView({behavior: 'smooth', block: 'start'});
	}

	function resetWebhookEditor() {
		state.editingEndpoint = null;
		$('#assinafy-webhook-form').reset();
		$('#assinafy-webhook-name').required = false;
		$$('#assinafy-webhook-events input').forEach((input) => { input.checked = false; });
		$('#assinafy-webhook-submit').textContent = tr('Create endpoint');
		$('#assinafy-webhook-cancel').hidden = true;
	}

	async function endpointAction(event) {
		const button = event.target.closest('[data-webhook-action]');
		if (!button) return;
		const id = encodeURIComponent(button.dataset.endpointId);
		const endpoint = state.webhookEndpoints[Number(button.dataset.endpointIndex)];
		if (button.dataset.webhookAction === 'edit') {
			editWebhook(endpoint);
			return;
		}
		if (button.dataset.webhookAction === 'test') {
			return sendWebhook(button, `/api/webhooks/endpoints/${id}/test`);
		}
		if (button.dataset.webhookAction === 'toggle') {
			return withBusy(button, tr('Saving…'), async () => {
				await api(`/api/webhooks/endpoints/${id}`, {method: 'PUT', body: {changes: {is_active: endpointPaused(endpoint)}}});
				await loadWebhooks();
			});
		}
		if (button.dataset.webhookAction === 'signing') {
			// Only the first request returns the secret, so the button stays disabled until the list is current.
			return withBusy(button, tr('Saving…'), async () => {
				const data = await api(`/api/webhooks/endpoints/${id}`, {method: 'PUT', body: {changes: {signing_enabled: endpoint.signing_enabled !== true}}});
				showSecret(data.secret);
				announce(data.signing_enabled === true ? tr('Webhook signing was enabled.') : tr('Webhook signing was disabled.'), 'success');
				await loadWebhooks();
			});
		}
		if (button.dataset.webhookAction === 'rotate') {
			if (!window.confirm(tr('Rotate this webhook secret? Existing verifiers must be updated.'))) return;
			const data = await withBusy(button, tr('Saving…'), () =>
				api(`/api/webhooks/endpoints/${id}/secret/rotate`, {method: 'POST', body: {}}));
			showSecret(data.secret);
			return;
		}
		if (!window.confirm(tr('Delete this webhook endpoint?'))) return;
		await withBusy(button, tr('Saving…'), () => api(`/api/webhooks/endpoints/${id}`, {method: 'DELETE'}));
		showSecret(null);
		if (state.editingEndpoint?.id === endpoint.id) resetWebhookEditor();
		announce(tr('The webhook endpoint was deleted.'), 'success');
		await loadWebhooks();
	}

	async function retryDelivery(event) {
		const button = event.target.closest('[data-delivery-id]');
		if (!button) return;
		return sendWebhook(button, `/api/webhooks/deliveries/${encodeURIComponent(button.dataset.deliveryId)}/retry`);
	}

	async function sendWebhook(button, path) {
		const attempt = await withBusy(button, tr('Sending…'), () => api(path, {method: 'POST', body: {}}));
		if (attempt.delivered === true) announce(tr('The webhook was delivered.'), 'success');
		else announce(tr('The webhook delivery failed.'), 'error');
		await loadWebhooks();
	}

	async function changePanel(panel) {
		$$('.assinafy-tab').forEach((tab) => {
			const active = tab.dataset.panel === panel;
			tab.classList.toggle('is-active', active);
			tab.setAttribute('aria-selected', active ? 'true' : 'false');
			tab.tabIndex = active ? 0 : -1;
		});
		$$('[data-panel-content]').forEach((content) => { content.hidden = content.dataset.panelContent !== panel; });
		if (panel !== 'webhooks') showSecret(null);
		if (panel === 'documents') await loadDocuments();
		if (panel === 'envelopes') await loadEnvelopes();
		if (panel === 'contracts') await loadContracts();
		if (panel === 'webhooks') await loadWebhooks();
	}

	// Nextcloud can cancel the browser's own Escape handling for dialogs.
	$$('dialog', root).forEach((dialog) => dialog.addEventListener('keydown', (event) => {
		if (event.key === 'Escape') dialog.close();
	}));
	$('#assinafy-connect').addEventListener('click', async (event) => {
		try {
			const data = await withBusy(event.currentTarget, tr('Connecting…'), () => api('/oauth/connect', {method: 'POST', body: {}}));
			window.location.assign(data.url);
		} catch (error) { report(error); }
	});
	$('#assinafy-disconnect').addEventListener('click', async () => {
		if (!window.confirm(tr('Disconnect this Nextcloud user from Assinafy?'))) return;
		try {
			await api('/oauth/disconnect', {method: 'POST', body: {}});
			await bootstrap();
		} catch (error) { report(error); }
	});
	$('.assinafy-tabs').addEventListener('click', (event) => {
		const tab = event.target.closest('[data-panel]');
		if (tab) changePanel(tab.dataset.panel).catch(report);
	});
	$('.assinafy-tabs').addEventListener('keydown', (event) => {
		const tabs = $$('.assinafy-tab', event.currentTarget);
		const current = event.target.closest('.assinafy-tab');
		const next = tabIndexForKey(tabs.indexOf(current), tabs.length, event.key);
		if (next === null) return;
		event.preventDefault();
		tabs[next].focus();
		changePanel(tabs[next].dataset.panel).catch(report);
	});
	$('#assinafy-folder-up').addEventListener('click', () => loadFiles(state.folder.split('/').slice(0, -1).join('/')).catch(report));
	$('.assinafy-contract-details').addEventListener('toggle', (event) => {
		const {open} = event.target;
		$$('input', event.target).forEach((input) => { input.disabled = !open; });
		const {currency, auto_renew: autoRenew, ...terms} = contractInput('assinafy-contract');
		if (!open && (autoRenew || Object.values(terms).some(Boolean))) {
			announce(tr('The contract section is closed, so its terms will not be sent.'));
		}
	});
	$('#assinafy-envelope-mode').addEventListener('change', () => {
		clearFileSelection();
		$('#assinafy-title').value = '';
		$('#assinafy-title').maxLength = isEnvelope() ? 255 : 250;
		$('#assinafy-ordered').checked = false;
		$('#assinafy-ordered').disabled = isEnvelope();
		$('.assinafy-contract-details').hidden = isEnvelope();
		$('.assinafy-contract-details').open = false;
		clearQuote();
		loadFiles(state.folder).catch(report);
	});
	$('#assinafy-expiry').addEventListener('input', clearQuote);
	$('#assinafy-refresh-envelopes').addEventListener('click', () => loadEnvelopes().catch(report));
	$('#assinafy-envelopes-prev').addEventListener('click', () => loadEnvelopes(Math.max(1, state.pages.envelopes.number - 1)).catch(report));
	$('#assinafy-envelopes-next').addEventListener('click', () => loadEnvelopes(state.pages.envelopes.number + 1).catch(report));
	$('#assinafy-add-recipient').addEventListener('click', () => {
		addRecipient();
		clearQuote();
	});
	$('#assinafy-send-form').addEventListener('submit', (event) => reviewPrice(event).catch(report));
	$('#assinafy-send').addEventListener('click', () => sendDocument().catch(report));
	$('#assinafy-title').addEventListener('input', () => {
		state.documentId = null;
		state.preparedKey = '';
		clearQuote();
	});
	$('#assinafy-recipients').addEventListener('input', clearQuote);
	$('#assinafy-ordered').addEventListener('change', clearQuote);
	$('#assinafy-refresh-documents').addEventListener('click', () => loadDocuments().catch(report));
	$('#assinafy-document-search').addEventListener('change', () => loadDocuments(1).catch(report));
	$('#assinafy-document-status').addEventListener('change', () => loadDocuments(1).catch(report));
	$('#assinafy-documents-prev').addEventListener('click', () => loadDocuments(Math.max(1, state.pages.documents.number - 1)).catch(report));
	$('#assinafy-documents-next').addEventListener('click', () => loadDocuments(state.pages.documents.number + 1).catch(report));
	$('#assinafy-refresh-contracts').addEventListener('click', () => loadContracts().catch(report));
	$('#assinafy-contract-search').addEventListener('change', () => loadContracts(1).catch(report));
	$('#assinafy-contract-status').addEventListener('change', () => loadContracts(1).catch(report));
	$('#assinafy-contracts-prev').addEventListener('click', () => loadContracts(Math.max(1, state.pages.contracts.number - 1)).catch(report));
	$('#assinafy-contracts-next').addEventListener('click', () => loadContracts(state.pages.contracts.number + 1).catch(report));
	$('#assinafy-contracts-list').addEventListener('click', (event) => contractAction(event).catch(report));
	$('#assinafy-contract-editor').addEventListener('submit', (event) => submitOnce(event, saveContract).catch(report));
	$('#assinafy-editor-cancel').addEventListener('click', () => { $('#assinafy-contract-editor').hidden = true; });
	$('#assinafy-termination-editor').addEventListener('submit', (event) => submitOnce(event, terminateContract).catch(report));
	$('#assinafy-termination-cancel').addEventListener('click', () => { $('#assinafy-termination-editor').hidden = true; });
	$('#assinafy-webhook-form').addEventListener('submit', (event) => submitOnce(event, createWebhook).catch(report));
	$('#assinafy-webhook-cancel').addEventListener('click', resetWebhookEditor);
	$('#assinafy-refresh-webhooks').addEventListener('click', () => loadWebhooks().catch(report));
	$('#assinafy-webhook-endpoints').addEventListener('click', (event) => endpointAction(event).catch(report));
	$('#assinafy-webhook-deliveries').addEventListener('click', (event) => retryDelivery(event).catch(report));
	$('#assinafy-embed-close').addEventListener('click', () => $('#assinafy-embed-dialog').close());
	$('#assinafy-embed-dialog').addEventListener('close', () => { $('#assinafy-embed-frame').removeAttribute('src'); });

	addRecipient();
	const flashError = root.dataset.flashError;
	if (flashError) announce(tr(flashError), 'error');
	bootstrap().catch(report);
}());
