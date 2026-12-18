/* EW Contact Form – Vanilla JS, keine Abhängigkeiten. */
(function () {
	'use strict';

	/* ---- Tracking: dataLayer-Event inkl. gehashter Nutzerdaten für erweiterte Conversions ---- */

	// E-Mail: trimmen, Kleinschreibung; bei Gmail Punkte im lokalen Teil entfernen (Vorgabe Google).
	function normEmail(v) {
		v = String(v || '').trim().toLowerCase();
		if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v)) { return ''; }
		var parts = v.split('@');
		if (parts[1] === 'gmail.com' || parts[1] === 'googlemail.com') {
			parts[0] = parts[0].replace(/\./g, '');
		}
		return parts.join('@');
	}

	// Telefon: nach E.164 bringen. Nummern ohne Landesvorwahl und ohne führende 0/00 werden verworfen.
	function normPhone(v) {
		var s = String(v || '').trim().replace(/[\s().\/-]/g, '');
		if (s.indexOf('00') === 0) { s = '+' + s.slice(2); }
		else if (s.charAt(0) === '0') { s = '+43' + s.slice(1); } // Österreich als Standard
		return /^\+[1-9]\d{9,13}$/.test(s) ? s : '';
	}

	function sha256(str) {
		if (!(window.crypto && window.crypto.subtle && window.TextEncoder)) { return Promise.resolve(''); }
		return window.crypto.subtle.digest('SHA-256', new TextEncoder().encode(str)).then(function (buf) {
			return Array.prototype.map.call(new Uint8Array(buf), function (b) {
				return ('0' + b.toString(16)).slice(-2);
			}).join('');
		}).catch(function () { return ''; });
	}

	function uid() {
		if (window.crypto && window.crypto.randomUUID) { return window.crypto.randomUUID(); }
		return Date.now().toString(36) + Math.random().toString(36).slice(2);
	}

	// Nur gehashte Werte gelangen in den dataLayer, nie Klartext.
	function trackSubmit(cfg, info) {
		var email = normEmail(info.email);
		var phone = normPhone(info.phone);
		Promise.all([email ? sha256(email) : '', phone ? sha256(phone) : '']).then(function (h) {
			var payload = {
				event: 'ewcf_form_submit',
				ewcf_form: cfg.formId,
				ewcf_event_id: uid(),
				ewcf_file_count: info.files.length
			};
			// Erstes Auswahlfeld (Checkbox, Radio, Dropdown) bleibt als ewcf_items im dataLayer.
			var choice = null;
			(cfg.fields || []).forEach(function (fd) { if (!choice && fd.type !== 'text') { choice = fd; } });
			if (choice) {
				payload.ewcf_items = info.fieldValues[choice.key] || '';
				payload.ewcf_items_field = choice.key;
			}
			var ud = {};
			if (h[0]) { ud.sha256_email_address = h[0]; }
			if (h[1]) { ud.sha256_phone_number = h[1]; }
			if (ud.sha256_email_address || ud.sha256_phone_number) { payload.user_data = ud; }
			window.dataLayer = window.dataLayer || [];
			window.dataLayer.push(payload);
		});
	}

	function isImage(f) { return /^image\//.test(f.type); }

	function ext(f) {
		var m = /\.([a-z0-9]+)$/i.exec(f.name || '');
		return m ? m[1].toUpperCase() : 'DATEI';
	}

	function init(root) {
		var cfg;
		try { cfg = JSON.parse(root.getAttribute('data-ewcf-config')); } catch (e) { return; }
		if (!cfg) { return; }

		var form = root.querySelector('form');
		var input = root.querySelector('input[type=file]');
		var drop = root.querySelector('[data-ewcf-drop]');
		var list = root.querySelector('[data-ewcf-previews]');
		var status = root.querySelector('[data-ewcf-status]');
		var btn = root.querySelector('[data-ewcf-submit]');
		var done = root.querySelector('[data-ewcf-done]');
		var doneText = root.querySelector('[data-ewcf-done-text]');
		var summary = root.querySelector('[data-ewcf-summary]');
		var thumbs = root.querySelector('[data-ewcf-thumbs]');
		var upload = cfg.upload && cfg.upload.enabled && input && drop && list;
		var files = [];
		var token = '';

		function say(msg, isError) {
			status.textContent = msg || '';
			status.classList.toggle('is-error', !!isError);
		}

		function fetchToken() {
			return fetch(cfg.tokenUrl, { credentials: 'omit', cache: 'no-store' })
				.then(function (r) { return r.json(); })
				.then(function (d) { token = d && d.token ? d.token : ''; })
				.catch(function () { token = ''; });
		}
		fetchToken();

		/* ---- Optionale Radio-Buttons lassen sich per Klick wieder abwählen ---- */
		Array.prototype.forEach.call(root.querySelectorAll('input[type=radio][data-ewcf-deselect]'), function (r) {
			var was = false;
			['mousedown', 'touchstart'].forEach(function (ev) {
				r.addEventListener(ev, function () { was = r.checked; }, { passive: true });
			});
			r.addEventListener('keydown', function (e) { if (e.key === ' ') { was = r.checked; } });
			r.addEventListener('click', function () {
				if (was) { r.checked = false; }
				was = false;
			});
		});

		/* ---- Upload ---- */
		function mb() { return Math.max(1, Math.floor(cfg.upload.maxBytes / 1048576)); }

		function addFiles(incoming) {
			var msgs = [];
			Array.prototype.forEach.call(incoming, function (f) {
				if (cfg.upload.types.indexOf(f.type) === -1) {
					msgs.push('„' + f.name + '“: erlaubt sind nur ' + cfg.upload.formats + '.');
				} else if (f.size > cfg.upload.maxBytes) {
					msgs.push('„' + f.name + '“ ist größer als ' + mb() + ' MB.');
				} else if (files.length >= cfg.upload.maxFiles) {
					msgs.push('Höchstens ' + cfg.upload.maxFiles + ' Dateien möglich.');
				} else {
					files.push(f);
				}
			});
			say(msgs.join(' '), msgs.length > 0);
			input.value = '';
			renderPreviews();
		}

		function renderPreviews() {
			if (!list) { return; }
			list.textContent = '';
			files.forEach(function (f, i) {
				var li = document.createElement('li');
				if (isImage(f)) {
					var img = document.createElement('img');
					var url = URL.createObjectURL(f);
					img.src = url;
					img.alt = '';
					img.onload = function () { URL.revokeObjectURL(url); };
					li.appendChild(img);
				} else {
					var badge = document.createElement('b');
					badge.className = 'ewcf__badge';
					badge.textContent = ext(f);
					li.appendChild(badge);
				}
				var name = document.createElement('span');
				name.textContent = f.name;
				var rm = document.createElement('button');
				rm.type = 'button';
				rm.textContent = '×';
				rm.setAttribute('aria-label', 'Datei entfernen: ' + f.name);
				rm.addEventListener('click', function () {
					files.splice(i, 1);
					renderPreviews();
				});
				li.appendChild(name);
				li.appendChild(rm);
				list.appendChild(li);
			});
		}

		if (upload) {
			input.addEventListener('change', function () { addFiles(input.files); });
			['dragenter', 'dragover'].forEach(function (ev) {
				drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.add('is-over'); });
			});
			['dragleave', 'drop'].forEach(function (ev) {
				drop.addEventListener(ev, function (e) { e.preventDefault(); drop.classList.remove('is-over'); });
			});
			drop.addEventListener('drop', function (e) {
				if (e.dataTransfer && e.dataTransfer.files) { addFiles(e.dataTransfer.files); }
			});
		}

		// Danke-Meldung mit Zusammenfassung; Formular wird geleert und ausgeblendet.
		// Alle Werte werden per textContent eingefügt, nie als HTML.
		function showDone(message, info) {
			doneText.textContent = message || '';
			summary.textContent = '';
			thumbs.textContent = '';
			var rows = [
				['Name', info.name],
				['E-Mail', info.email],
				['Telefon', info.phone]
			];
			(cfg.fields || []).forEach(function (fd) { rows.push([fd.label, info.fieldValues[fd.key]]); });
			rows.push(['Nachricht', info.message]);
			rows.forEach(function (row) {
				if (!row[1]) { return; }
				var dt = document.createElement('dt');
				var dd = document.createElement('dd');
				dt.textContent = row[0];
				dd.textContent = row[1];
				summary.appendChild(dt);
				summary.appendChild(dd);
			});
			info.files.forEach(function (f, i) {
				var li = document.createElement('li');
				if (isImage(f)) {
					var img = document.createElement('img');
					img.src = URL.createObjectURL(f);
					img.alt = 'Gesendete Datei ' + (i + 1);
					li.appendChild(img);
				} else {
					var badge = document.createElement('span');
					badge.className = 'ewcf__badge ewcf__badge--file';
					badge.textContent = f.name;
					li.appendChild(badge);
				}
				thumbs.appendChild(li);
			});
			thumbs.hidden = info.files.length === 0;

			form.reset();
			files = [];
			renderPreviews();
			form.hidden = true;
			done.hidden = false;
			done.focus();
		}

		// Werte der eigenen Felder je Feldname (Mehrfachauswahl mit Komma verbunden).
		function readFields() {
			var out = {};
			(cfg.fields || []).forEach(function (fd) {
				var vals = [];
				Array.prototype.forEach.call(form.querySelectorAll('[data-ewcf-field="' + fd.key + '"]'), function (el) {
					if (el.type === 'checkbox' || el.type === 'radio') {
						if (el.checked) { vals.push(el.value); }
					} else if (el.value.trim() !== '') {
						vals.push(el.value.trim());
					}
				});
				out[fd.key] = vals.join(', ');
			});
			return out;
		}

		function setBusy(b) {
			btn.disabled = b;
			root.classList.toggle('is-busy', b);
		}

		form.addEventListener('submit', function (e) {
			e.preventDefault();
			if (btn.disabled) { return; }
			if (!form.checkValidity()) {
				form.reportValidity();
				return;
			}
			var fieldValues = readFields();
			// Checkboxen kennen kein natives "required".
			var missing = (cfg.fields || []).filter(function (fd) { return fd.type === 'checkbox' && fd.required && !fieldValues[fd.key]; })[0];
			if (missing) {
				say('Bitte wählen Sie bei „' + missing.label + '“ mindestens eine Möglichkeit aus.', true);
				return;
			}
			say('');
			setBusy(true);
			// Werte vor dem Ausblenden des Formulars sichern.
			var tracking = {
				name: form.elements.name.value.trim(),
				message: form.elements.message.value.trim(),
				email: form.elements.email.value,
				phone: form.elements.phone.value,
				files: files.slice(),
				fieldValues: fieldValues
			};

			var ready = token ? Promise.resolve() : fetchToken();
			ready.then(function () {
				var fd = new FormData(form);
				fd.delete('files[]');
				if (upload) {
					files.forEach(function (f) { fd.append('files[]', f, f.name); });
				}
				fd.append('token', token);
				return fetch(cfg.submitUrl, { method: 'POST', body: fd, credentials: 'omit' });
			}).then(function (r) {
				return r.json().then(function (d) { return { ok: r.ok && d.ok, d: d }; });
			}).then(function (res) {
				if (res.ok) {
					showDone(res.d.message, tracking);
					trackSubmit(cfg, tracking);
				} else {
					say((res.d && res.d.message) || 'Das Absenden ist fehlgeschlagen. Bitte versuchen Sie es erneut.', true);
					token = ''; // Token ist einmalig, neuen holen.
					fetchToken();
					if (window.turnstile) { try { window.turnstile.reset(); } catch (err) {} }
				}
			}).catch(function () {
				say('Keine Verbindung. Bitte prüfen Sie Ihre Internetverbindung und versuchen Sie es erneut.', true);
				token = '';
				fetchToken();
			}).then(function () { setBusy(false); });
		});
	}

	document.querySelectorAll('[data-ewcf]').forEach(init);
})();
