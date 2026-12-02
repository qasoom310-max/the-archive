/* Wanaan — Abdullah chat bubble. Talks only to this site's /wp-json/wanaan/v1/abdullah. */
(function () {
	'use strict';
	var cfg = window.WanaanAbdullah || {};
	if (!cfg.endpoint) { return; }

	var ar = (document.documentElement.lang || '').toLowerCase().indexOf('ar') === 0;
	var T = ar ? {
		open: 'تكلم مع عبدالله', title: 'عبدالله — وانان', sub: 'نرد عليك على طول',
		hello: 'هلا والله! أنا عبدالله من وانان 👋 وين حاب تروح؟ أعطيك السعر على طول.',
		ph: 'اكتب رسالتك…', send: 'إرسال', wa: 'كلم الفريق على واتساب', pay: 'ادفع الآن',
		teaser: 'هلا 👋 تبي سعر؟ اسألني',
		busy: 'لحظة…', err: 'صار خطأ بسيط، جرب مرة ثانية أو كلمنا على واتساب.'
	} : {
		open: 'Chat with Abdullah', title: 'Abdullah — Wanaan', sub: 'We reply right away',
		hello: 'Hello! I\'m Abdullah from Wanaan 👋 Where would you like to go? I\'ll give you the price right away.',
		ph: 'Type your message…', send: 'Send', wa: 'Talk to the team on WhatsApp', pay: 'Pay now',
		teaser: 'Hello 👋 Need a price? Ask me',
		busy: 'One moment…', err: 'Something went wrong — please try again or message us on WhatsApp.'
	};

	var store = {
		get: function (k) { try { return window.localStorage.getItem(k) || ''; } catch (e) { return ''; } },
		set: function (k, v) { try { window.localStorage.setItem(k, v); } catch (e) {} }
	};
	var token = store.get('wac_token');
	var after = 0;
	var sending = false;
	var pollTimer = null;

	function el(tag, cls, text) {
		var n = document.createElement(tag);
		if (cls) { n.className = cls; }
		if (text) { n.textContent = text; }
		return n;
	}

	var root = el('div', 'wac' + (ar ? ' wac-rtl' : ''));
	root.setAttribute('dir', ar ? 'rtl' : 'ltr');
	var bubble = el('button', 'wac-bubble');
	bubble.type = 'button';
	bubble.setAttribute('aria-label', T.open);
	bubble.innerHTML = '<svg viewBox="0 0 24 24" width="26" height="26" aria-hidden="true"><path fill="currentColor" d="M4 4h16a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H9l-5 4v-4H4a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2z"/></svg><span>' + T.open + '</span>';

	var panel = el('div', 'wac-panel');
	panel.hidden = true;
	var head = el('div', 'wac-head');
	var titles = el('div');
	titles.appendChild(el('strong', '', T.title));
	titles.appendChild(el('small', '', T.sub));
	var close = el('button', 'wac-close', '×');
	close.type = 'button';
	head.appendChild(titles);
	head.appendChild(close);
	var list = el('div', 'wac-list');
	var form = el('form', 'wac-form');
	var input = el('textarea', 'wac-input');
	input.rows = 1;
	input.placeholder = T.ph;
	input.maxLength = 1500;
	var send = el('button', 'wac-send', T.send);
	send.type = 'submit';
	form.appendChild(input);
	form.appendChild(send);
	panel.appendChild(head);
	panel.appendChild(list);
	panel.appendChild(form);
	root.appendChild(panel);
	root.appendChild(bubble);

	function add(role, text, link) {
		var row = el('div', 'wac-msg wac-' + (role === 'customer' ? 'me' : 'them'));
		var b = el('div', 'wac-text');
		// *word* → bold, like WhatsApp. Built from text nodes, never HTML.
		String(text || '').split(/(\*[^*\n]+\*)/).forEach(function (part) {
			if (/^\*[^*\n]+\*$/.test(part)) {
				b.appendChild(el('strong', '', part.slice(1, -1)));
			} else if (part) {
				b.appendChild(document.createTextNode(part));
			}
		});
		row.appendChild(b);
		if (link && /^https:\/\//.test(link)) {
			var isWa = link.indexOf('wa.me') !== -1;
			var a = el('a', 'wac-link ' + (isWa ? 'wac-wa' : 'wac-pay'), isWa ? T.wa : T.pay);
			a.href = link;
			a.target = '_blank';
			a.rel = 'noopener';
			row.appendChild(a);
		}
		list.appendChild(row);
		list.scrollTop = list.scrollHeight;
		return row;
	}

	function call(message, attempt) {
		return fetch(cfg.endpoint, {
			method: 'POST',
			headers: { 'Content-Type': 'application/json' },
			body: JSON.stringify({ token: token, message: message, after: after })
		}).then(function (r) { return r.json().catch(function () { return {}; }); })
			.then(function (data) {
				if (data && data.busy && message && (attempt || 0) < 6) {
					return new Promise(function (res) { setTimeout(res, 2500); }).then(function () { return call(message, (attempt || 0) + 1); });
				}
				return data || {};
			});
	}

	function take(data) {
		if (data.token) { token = data.token; store.set('wac_token', token); }
		(data.messages || []).forEach(function (m) {
			if (m.id && m.id <= after) { return; }
			if (m.id) { after = m.id; }
			add(m.role, m.text, m.link);
		});
	}

	function poll() {
		if (!token || sending || panel.hidden) { return; }
		call('', 0).then(take).catch(function () {});
	}

	form.addEventListener('submit', function (e) {
		e.preventDefault();
		var text = input.value.trim();
		if (!text || sending) { return; }
		sending = true;
		input.value = '';
		add('customer', text);
		var wait = add('abdullah', T.busy);
		wait.classList.add('wac-wait');
		call(text, 0).then(function (data) {
			wait.remove();
			if (data.status === 'error' || (!data.messages && !data.token)) {
				add('abdullah', T.err, 'https://wa.me/' + cfg.whatsapp);
			}
			take(data);
		}).catch(function () {
			wait.remove();
			add('abdullah', T.err, 'https://wa.me/' + cfg.whatsapp);
		}).then(function () { sending = false; input.focus(); });
	});

	input.addEventListener('keydown', function (e) {
		if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); form.requestSubmit ? form.requestSubmit() : form.dispatchEvent(new Event('submit')); }
	});

	var session = {
		get: function (k) { try { return window.sessionStorage.getItem(k) || ''; } catch (e) { return ''; } },
		set: function (k, v) { try { window.sessionStorage.setItem(k, v); } catch (e) {} }
	};
	var teaser = el('button', 'wac-teaser', T.teaser);
	teaser.type = 'button';
	teaser.hidden = true;
	root.appendChild(teaser);

	var greeted = false;
	function openPanel() {
		teaser.hidden = true;
		if (!panel.hidden) { return; }
		panel.hidden = false;
		root.classList.add('wac-open');
		onOpen();
	}
	teaser.addEventListener('click', openPanel);
	bubble.addEventListener('click', function () {
		session.set('wac_seen', '1');
		teaser.hidden = true;
		if (!panel.hidden) { panel.hidden = true; root.classList.remove('wac-open'); return; }
		openPanel();
	});
	function onOpen() {
		if (!panel.hidden) {
			if (!greeted) {
				greeted = true;
				add('abdullah', T.hello);
				if (token) { call('', 0).then(function (d) { after = 0; take(d); }).catch(function () {}); }
			}
			if (window.matchMedia('(min-width: 768px)').matches) { input.focus(); }
			if (!pollTimer) { pollTimer = setInterval(poll, 8000); }
		}
	}
	close.addEventListener('click', function () { panel.hidden = true; root.classList.remove('wac-open'); session.set('wac_seen', '1'); });

	// Say hello by itself once per visit, 4 seconds in: the chat opens on a
	// computer; on a phone only a small line appears beside the button, so the
	// page is never covered (Google penalises full-screen pop-ups on phones).
	if (!session.get('wac_seen')) {
		setTimeout(function () {
			if (session.get('wac_seen') || !panel.hidden) { return; }
			session.set('wac_seen', '1');
			if (window.matchMedia('(min-width: 768px)').matches) { openPanel(); } else { teaser.hidden = false; }
		}, 4000);
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', function () { document.body.appendChild(root); });
	} else {
		document.body.appendChild(root);
	}
})();
