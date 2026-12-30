/**
 * Zorvanx Payment Gateway for USDT and WooCommerce — admin refund link.
 *
 * Contract: POST usdtpay_refund_link {order_id, network, address,
 * amount, external_funds_confirm?, _usdtpay_refund_link_nonce}
 * -> {success, data:{uri, warning?, reusable_warning?}}; the server
 * decides. Strings and the AJAX URL arrive via wp_localize_script
 * (window.usdtpayRefundLink). Per-order data (order id, refundable
 * remainder, nonce) travels in the DOM, never inline.
 */
(function () {
	'use strict';
	var cfg = window.usdtpayRefundLink || {};
	var i18n = cfg.i18n || {};

	// Confirmation prompts (data-usdtpay-confirm) replace inline
	// onsubmit handlers. Without JS there is no prompt, exactly as
	// before; the server still gates by capability + nonce.
	document.querySelectorAll('form[data-usdtpay-confirm]').forEach(function (form) {
		form.addEventListener('submit', function (event) {
			var msg = form.getAttribute('data-usdtpay-confirm') || '';
			if (msg && !window.confirm(msg)) {
				event.preventDefault();
			}
		});
	});

	document.querySelectorAll('[data-usdtpay-refund-link]').forEach(function (btn) {
		var form = btn.closest('form');
		if (!form) { return; }
		var out = form.querySelector('[data-usdtpay-refund-uri]');
		var amount = form.querySelector('[name="refund_amount"]');
		var address = form.querySelector('[name="refund_address"]');
		var network = form.querySelector('[name="refund_network"]');
		var external = form.querySelector('[name="refund_external_funds_confirm"]');
		var nonce = form.querySelector('[name="_usdtpay_refund_link_nonce"]');
		if (!out || !amount || !address || !network || !nonce) { return; }
		// Meta box only: client-side cap against the refundable
		// remainder (first barrier only; the server decides). The
		// reconciliation list carries no remainder and does not
		// validate in the client, as before.
		var remaining = btn.getAttribute('data-usdtpay-remaining');
		function clearOut() { while (out.firstChild) { out.removeChild(out.firstChild); } }
		function invalidate() { clearOut(); out.textContent = ''; }
		[amount, address, network, external].forEach(function (field) {
			if (!field) { return; }
			field.addEventListener('input', invalidate);
			field.addEventListener('change', invalidate);
		});
		var requestSeq = 0;
		btn.addEventListener('click', function () {
			var seq = ++requestSeq;
			var captured = {
				amount: amount.value.trim(),
				address: address.value.trim(),
				network: network.value,
				external: !!(external && external.checked)
			};
			clearOut();
			if (null !== remaining) {
				if (!/^\d+(?:\.\d+)?$/.test(captured.amount) || parseFloat(captured.amount) <= 0 ||
					(remaining !== '' && !captured.external && parseFloat(captured.amount) > parseFloat(remaining))) {
					out.textContent = i18n.badAmount || '';
					return;
				}
				if (!captured.address) {
					out.textContent = i18n.badAddress || '';
					return;
				}
			}
			btn.disabled = true;
			var body = new URLSearchParams();
			body.set('action', 'usdtpay_refund_link');
			body.set('order_id', btn.getAttribute('data-order-id') || '');
			body.set('network', captured.network);
			body.set('address', captured.address);
			body.set('amount', captured.amount);
			if (captured.external) { body.set('external_funds_confirm', '1'); }
			body.set('_usdtpay_refund_link_nonce', nonce.value);
			fetch(cfg.ajaxUrl || '', {
				method: 'POST', credentials: 'same-origin',
				headers: { 'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8' },
				body: body.toString()
			}).then(function (r) { return r.json(); }).then(function (json) {
				btn.disabled = false;
				if (seq !== requestSeq || amount.value.trim() !== captured.amount ||
					address.value.trim() !== captured.address || network.value !== captured.network ||
					!!(external && external.checked) !== captured.external) {
					// Meta box discarded silently; the list explained.
					// Keep each screen's behaviour via the remainder flag.
					if (null === remaining) { out.textContent = i18n.stale || ''; }
					return;
				}
				clearOut();
				var uri = json && json.success && json.data ? (json.data.uri || '') : '';
				var allowed = /^(ethereum:|solana:|ton:\/\/|https:\/\/link\.trustwallet\.com\/)/.test(uri);
				if (!uri || !allowed) {
					out.textContent = (json && json.data && json.data.message) ? json.data.message : (i18n.noLink || '');
					return;
				}
				if (json.data.warning) {
					var warn = document.createElement('strong');
					warn.textContent = json.data.warning + ' ';
					out.appendChild(warn);
				}
				var link = document.createElement('a');
				link.href = uri;
				link.textContent = i18n.openWallet || '';
				out.appendChild(link);
				var reusable = document.createElement('strong');
				reusable.textContent = ' ' + ((json.data && json.data.reusable_warning) || i18n.reusable || '');
				out.appendChild(reusable);
			}).catch(function () {
				btn.disabled = false;
				clearOut();
				out.textContent = i18n.failed || '';
			});
		});
	});
})();
