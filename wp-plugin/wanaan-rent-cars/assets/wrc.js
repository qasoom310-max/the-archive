/* Wanaan Rent Cars — list filters and the car page's live price check.
 * Every text from the server is written with textContent, never as HTML. */
(function () {
	'use strict';
	var C = window.WRC || {};
	var S = C.strings || {};

	function el(tag, cls, text) {
		var n = document.createElement(tag);
		if (cls) { n.className = cls; }
		if (text !== undefined && text !== null) { n.textContent = String(text); }
		return n;
	}

	// ── The list ──
	function initList() {
		var cards = Array.prototype.slice.call(document.querySelectorAll('.wrc-card'));
		if (!cards.length) { return; }
		var chips = Array.prototype.slice.call(document.querySelectorAll('.wrc-chip'));
		var seats = document.querySelector('[data-filter="seats"]');
		var price = document.querySelector('[data-filter="price"]');
		var none = document.querySelector('[data-no-match]');
		var category = '';

		function apply() {
			var minSeats = seats ? parseInt(seats.value, 10) || 0 : 0;
			var maxPrice = price && price.value !== '' ? parseFloat(price.value) : 0;
			var shown = 0;
			cards.forEach(function (card) {
				var ok = (!category || card.getAttribute('data-category') === category)
					&& (parseInt(card.getAttribute('data-seats'), 10) || 0) >= minSeats
					&& (!maxPrice || (parseFloat(card.getAttribute('data-price')) || 0) <= maxPrice);
				card.hidden = !ok;
				if (ok) { shown++; }
			});
			if (none) { none.hidden = shown > 0; }
		}
		chips.forEach(function (chip) {
			chip.addEventListener('click', function () {
				category = chip.getAttribute('data-category') || '';
				chips.forEach(function (c) { c.classList.toggle('is-on', c === chip); c.setAttribute('aria-pressed', c === chip ? 'true' : 'false'); });
				apply();
			});
		});
		if (seats) { seats.addEventListener('change', apply); }
		if (price) { price.addEventListener('input', apply); }
	}

	// ── The car page ──
	function pad(n) { return (n < 10 ? '0' : '') + n; }
	function local(d) { return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()) + 'T' + pad(d.getHours()) + ':' + pad(d.getMinutes()); }
	function shown(v) { return v ? v.replace('T', ' ') : ''; }

	function waLink(pickup, ret) {
		if (!C.whatsapp) { return ''; }
		var msg = pickup && ret
			? (S.wa_message || '').replace('%1$s', C.carName).replace('%2$s', shown(pickup)).replace('%3$s', shown(ret))
			: (S.wa_message_nodate || '').replace('%s', C.carName);
		return 'https://wa.me/' + C.whatsapp + '?text=' + encodeURIComponent(msg);
	}

	function initCar() {
		var form = document.querySelector('[data-quote]');
		if (!form) { return; }
		var result = form.querySelector('[data-result]');
		var button = form.querySelector('button[type="submit"]');
		var wa = document.querySelector('[data-whatsapp]');

		// Sensible start: tomorrow 10:00 for 3 days.
		var start = new Date(); start.setDate(start.getDate() + 1); start.setHours(10, 0, 0, 0);
		var end = new Date(start.getTime()); end.setDate(end.getDate() + 3);
		if (!form.pickup.value) { form.pickup.value = local(start); }
		if (!form['return'].value) { form['return'].value = local(end); }

		function syncWhatsapp() {
			var link = waLink(form.pickup.value, form['return'].value);
			if (wa && link) { wa.href = link; }
		}
		form.pickup.addEventListener('change', syncWhatsapp);
		form['return'].addEventListener('change', syncWhatsapp);
		syncWhatsapp();

		function showError(text) {
			result.textContent = '';
			result.appendChild(el('p', 'wrc-error', text));
		}

		function render(q) {
			result.textContent = '';
			var status = el('p', 'wrc-status wrc-status-' + q.status);
			if (q.status === 'available') { status.textContent = '✅ ' + S.available; }
			else if (q.status === 'unavailable') { status.textContent = S.unavailable + (q.next_free ? ' — ' + q.next_free : ''); }
			else { status.textContent = S.on_request + ' — ' + S.on_request_note; }
			result.appendChild(status);

			var table = el('table', 'wrc-lines');
			var body = el('tbody');
			(q.lines || []).forEach(function (line) {
				var tr = el('tr');
				tr.appendChild(el('th', '', line.label));
				tr.appendChild(el('td', '', line.amount));
				body.appendChild(tr);
			});
			[[S.subtotal, q.subtotal], [q.vat_label, q.vat]].forEach(function (pair) {
				var tr = el('tr', 'wrc-sub');
				tr.appendChild(el('th', '', pair[0]));
				tr.appendChild(el('td', '', pair[1]));
				body.appendChild(tr);
			});
			var total = el('tr', 'wrc-total');
			total.appendChild(el('th', '', S.total));
			total.appendChild(el('td', '', q.total));
			body.appendChild(total);
			table.appendChild(body);
			result.appendChild(table);
			if (q.deposit) { result.appendChild(el('p', 'wrc-muted', q.deposit)); }
		}

		form.addEventListener('submit', function (e) {
			e.preventDefault();
			if (!form.pickup.value || !form['return'].value || form['return'].value <= form.pickup.value) {
				showError(S.error_dates);
				return;
			}
			var extras = Array.prototype.slice.call(form.querySelectorAll('input[name="extra"]:checked')).map(function (box) {
				return { id: parseInt(box.value, 10), qty: 1 };
			});
			var payload = {
				slug: C.slug,
				lang: C.lang,
				pickup: form.pickup.value,
				'return': form['return'].value,
				drop_off_place_id: form.drop_off_place_id ? form.drop_off_place_id.value : '',
				collection_place_id: form.collection_place_id ? form.collection_place_id.value : '',
				extras: extras
			};
			button.disabled = true;
			result.textContent = S.checking;
			function ask() {
				return fetch(C.quoteUrl, {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': C.nonce },
					body: JSON.stringify(payload)
				}).then(function (r) {
					return r.json().then(function (j) { return { ok: r.ok, status: r.status, body: j }; });
				});
			}
			// A cached page may carry an expired nonce: get a fresh one and ask once more.
			ask().then(function (res) {
				if (res.status !== 403 || !C.nonceUrl) { return res; }
				return fetch(C.nonceUrl, { credentials: 'same-origin', cache: 'no-store' })
					.then(function (r) { return r.json(); })
					.then(function (j) { if (j && j.nonce) { C.nonce = j.nonce; } return ask(); });
			}).then(function (res) {
				if (res.ok && res.body && res.body.total) { render(res.body); }
				else { showError((res.body && res.body.error) || S.error_generic); }
			}).catch(function () {
				showError(S.error_generic);
			}).then(function () {
				button.disabled = false;
			});
		});

		// "Request booking": TODO Step 4 — the server answers "coming soon" until the ERP takes requests.
		var open = document.querySelector('[data-open-request]');
		var request = document.querySelector('[data-request]');
		if (open && request) {
			open.addEventListener('click', function () { request.hidden = !request.hidden; });
			request.addEventListener('submit', function (e) {
				e.preventDefault();
				var out = request.querySelector('[data-request-result]');
				fetch(C.requestUrl, {
					method: 'POST',
					credentials: 'same-origin',
					headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': C.nonce },
					body: JSON.stringify({ lang: C.lang, slug: C.slug })
				}).then(function (r) { return r.json(); }).then(function (j) {
					out.textContent = (j && j.message) || S.coming_soon;
				}).catch(function () { out.textContent = S.coming_soon; });
			});
		}
	}

	function boot() {
		if (C.view === 'car') { initCar(); } else { initList(); }
	}
	if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', boot); } else { boot(); }
})();
