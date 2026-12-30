/**
 * Zorvanx Payment Gateway for USDT — Checkout Blocks payment method.
 * No build step: uses wp.element directly.
 */
(function () {
	'use strict';

	// Last network the customer chose in this checkout, kept outside
	// React state: if WooCommerce unmounts the inactive method's
	// content, a remount must preselect the customer's choice again,
	// not silently fall back to the first network (the classic
	// checkout already preserves the choice via post_data). Mirrored
	// to sessionStorage so a reload of the checkout step keeps it too,
	// but bounded: the key is scoped to this checkout path (plus the
	// order id when the URL carries one), the value carries a
	// timestamp (2h) and a user scope, and it is deleted when the
	// payment setup succeeds, when an order-received page loads, and
	// whenever it no longer matches the current user scope. Without
	// those bounds a choice made for one order/user in this tab was
	// silently inherited by the next one.
	//
	// Order-pay (paying an existing order) never reads or writes
	// sessionStorage: that order may already have a snapshot on a
	// specific network, and preselecting anything else only earns a
	// deterministic rejection from the server. The server exposes
	// settings.is_order_pay and, only to an authorized request for
	// that order, settings.snapshot_network; the snapshot network
	// is preselected there. The server flag is authoritative even
	// when the URL shape is not recognized as order-pay here, so a
	// stored checkout choice can never leak into order-pay. With
	// no available snapshot and several networks configured,
	// order-pay preselects none and the customer chooses
	// explicitly; a choice made on that page is kept in module
	// state scoped to that order so a remount there does not lose
	// it. The block editor (/wp-admin/) likewise never touches
	// storage.
	var lastNetworkChoice = null;
	var lastNetworkContext = null;
	var lastNetworkSavedAt = 0;
	var lastNetworkUserScope = null;
	var STORAGE_PREFIX = 'usdtpay_network_choice:';
	var STORAGE_TTL_MS = 2 * 60 * 60 * 1000;

	function checkoutContext() {
		var path = '';
		var search = '';
		try {
			path = (window.location && window.location.pathname) || '';
			search = (window.location && window.location.search) || '';
		} catch (e) {
			path = '';
			search = '';
		}
		var orderMatch = /\/order-pay\/([0-9]+)(?:\/|$)/.exec(path) ||
			/[?&]order-pay=([0-9]+)(?:&|$)/.exec(search);
		var orderId = orderMatch ? orderMatch[1] : '';
		var orderPay = /\/order-pay(?:\/|$)/.test(path) ||
			/[?&]order-pay=/.test(search) ||
			/[?&]pay_for_order=(?:true|1)(?:&|$)/.test(search);
		var orderReceived = /\/order-received(?:\/|$)/.test(path) ||
			/[?&]order-received=/.test(search);
		var admin = /\/wp-admin(?:\/|$)/.test(path);
		// The key carries the context type, not just the path:
		// ?pay_for_order=true on the checkout path itself carries no
		// order id, so a path-only key was identical to the checkout
		// key and a checkout choice leaked into order-pay module
		// state (storage was already closed there, module was not).
		var type = orderReceived ? 'order-received'
			: orderPay ? 'order-pay'
			: admin ? 'admin' : 'checkout';
		return {
			path: path,
			orderId: orderId,
			orderPay: orderPay,
			orderReceived: orderReceived,
			admin: admin,
			type: type,
			key: STORAGE_PREFIX + type + ':' + path + (orderId ? '#order:' + orderId : '')
		};
	}

	// Who the stored choice belongs to, as far as the page lets us
	// tell: the server-exposed settings.user_scope when present — an
	// opaque hashed scope (never a raw user/customer id in the
	// checkout HTML; the server hashes with a site secret), so two
	// different logged-in users sharing one tab no longer inherit
	// each other's choice — else the logged-in/guest distinction
	// from the body class. Without user_scope, two logged-in users
	// in one tab still cannot be told apart here; the TTL and
	// delete-on-complete bounds above limit that case.
	function userScope(settings) {
		var scope = settings && settings.user_scope;
		if (typeof scope === 'string' && /^[A-Za-z0-9._+\/=:-]{1,128}$/.test(scope)) {
			return 's:' + scope;
		}
		try {
			var bodyClass = (document.body && document.body.className) || '';
			return (' ' + bodyClass + ' ').indexOf(' logged-in ') !== -1 ? 'logged-in' : 'guest';
		} catch (e) {
			return 'guest';
		}
	}

	// Effective module-state key: the server is_order_pay flag is
	// authoritative even when the URL shape is not recognized, so a
	// choice made on such a page is filed under order-pay (and a
	// checkout choice can never match it), not under checkout.
	function effectiveContextKey(context, settings) {
		if (settings && settings.is_order_pay === true && context.type !== 'order-pay') {
			return STORAGE_PREFIX + 'order-pay:' + context.path +
				(context.orderId ? '#order:' + context.orderId : '');
		}
		return context.key;
	}

	function clearModuleChoice() {
		lastNetworkChoice = null;
		lastNetworkContext = null;
		lastNetworkSavedAt = 0;
		lastNetworkUserScope = null;
	}

	// Module state carries the same bounds as storage (timestamp +
	// user scope): a checkout page left open past the TTL, or
	// remounted after a user change without a reload, must not
	// preselect a stale choice just because it never hit storage.
	function moduleChoice(context, networks, settings) {
		var age = Date.now() - lastNetworkSavedAt;
		if (lastNetworkContext === effectiveContextKey(context, settings) &&
				lastNetworkChoice && networks.indexOf(lastNetworkChoice) !== -1 &&
				lastNetworkSavedAt > 0 && age >= -5 * 60 * 1000 && age <= STORAGE_TTL_MS &&
				lastNetworkUserScope === userScope(settings)) {
			return lastNetworkChoice;
		}
		return '';
	}

	// Snapshot known (authorized, non-empty) but no longer offered.
	// Only this distinguishes "the order's network was withdrawn"
	// from "no snapshot / not authorized", which must stay
	// indistinguishable: snapshot_network_available === false alone
	// covers all three and must not drive this message.
	function snapshotUnavailable(networks, settings, context) {
		var snapshot = settings && settings.snapshot_network;
		return typeof snapshot === 'string' && '' !== snapshot &&
			networks.indexOf(snapshot) === -1 &&
			(!!(settings && settings.is_order_pay === true) || !!(context && context.orderPay));
	}

	function clearStoredChoice(context) {
		try {
			if (window.sessionStorage) {
				window.sessionStorage.removeItem(context.key);
			}
		} catch (e) {
			// Storage blocked: nothing was stored either.
		}
	}

	function clearAllStoredChoices() {
		try {
			if (!window.sessionStorage) {
				return;
			}
			var keys = [];
			for (var i = 0; i < window.sessionStorage.length; i++) {
				var key = window.sessionStorage.key(i);
				if (key && key.indexOf(STORAGE_PREFIX) === 0) {
					keys.push(key);
				}
			}
			for (var j = 0; j < keys.length; j++) {
				window.sessionStorage.removeItem(keys[j]);
			}
		} catch (e) {
			// As above.
		}
	}

	function rememberNetworkChoice(network, settings) {
		var context = checkoutContext();
		lastNetworkChoice = network;
		lastNetworkContext = effectiveContextKey(context, settings);
		lastNetworkSavedAt = Date.now();
		lastNetworkUserScope = userScope(settings);
		if (context.orderPay || context.admin ||
				(settings && settings.is_order_pay === true)) {
			return;
		}
		try {
			if (window.sessionStorage) {
				window.sessionStorage.setItem(context.key, JSON.stringify({
					v: 1,
					network: network,
					savedAt: lastNetworkSavedAt,
					user: lastNetworkUserScope
				}));
			}
		} catch (e) {
			// Storage blocked (private mode, cookies off): the module
			// variable above still covers remounts within the page.
		}
	}

	function initialNetwork(networks, settings) {
		var context = checkoutContext();
		if (context.orderReceived) {
			clearAllStoredChoices();
			clearModuleChoice();
			return networks[0] || '';
		}
		if (context.orderPay || (settings && settings.is_order_pay === true)) {
			// An explicit choice made on this page for this order
			// wins on remount; the snapshot is only the initial
			// preselection, never an inherited one. sessionStorage
			// is not read here at all.
			var explicit = moduleChoice(context, networks, settings);
			if (explicit) {
				return explicit;
			}
			var snapshot = settings && settings.snapshot_network;
			if (typeof snapshot === 'string' && '' !== snapshot) {
				// Snapshot known: preselect it, or nothing when it
				// is no longer offered — never silently substitute
				// the only other network.
				return networks.indexOf(snapshot) !== -1 ? snapshot : '';
			}
			if (settings && settings.snapshot_network_available === false) {
				return networks.length === 1 ? networks[0] : '';
			}
			return networks.length === 1 ? networks[0] : '';
		}
		if (context.admin) {
			return moduleChoice(context, networks, settings) || networks[0] || '';
		}
		var remembered = moduleChoice(context, networks, settings);
		if (remembered) {
			return remembered;
		}
		try {
			var stored = window.sessionStorage
				? window.sessionStorage.getItem(context.key)
				: null;
			if (stored) {
				var parsed = null;
				try {
					parsed = JSON.parse(stored);
				} catch (e) {
					parsed = null;
				}
				var age = parsed && typeof parsed.savedAt === 'number'
					? Date.now() - parsed.savedAt
					: -1;
				if (parsed && parsed.v === 1 &&
						networks.indexOf(parsed.network) !== -1 &&
						age >= -5 * 60 * 1000 && age <= STORAGE_TTL_MS &&
						parsed.user === userScope(settings)) {
					lastNetworkChoice = parsed.network;
					lastNetworkContext = context.key;
					lastNetworkSavedAt = parsed.savedAt;
					lastNetworkUserScope = parsed.user;
					return parsed.network;
				}
				// Expired, another user's, or a legacy plain value:
				// delete it instead of inheriting it.
				clearStoredChoice(context);
			}
		} catch (e) {
			// As above: fall through to the first configured network.
		}
		return networks[0] || '';
	}

	// Registration is attempted, not assumed: an optimizer that makes
	// scripts async can run this file before its declared dependencies
	// (or include it twice). Bail must not be final, and registering
	// twice must not happen, so attempts retry (DOMContentLoaded/load
	// plus a bounded poll, for scripts arriving after load) behind a
	// window-level guard that also covers duplicate inclusion, where
	// module variables would be fresh again.
	var bailLogged = false;
	var throwLogged = false;
	var flagLogged = false;
	var lastFailure = '';
	var retryTimer = null;
	var retryAttempts = 0;
	var retryListenersAdded = false;
	// Identity of this script copy's registration, mirrored to a
	// window marker: the boolean flag alone cannot tell "I (or
	// another copy of this script) registered" from "a foreign
	// script set the flag", and the load listener used to log a
	// false "another copy may have registered it" error after this
	// script itself registered via the poll.
	var registrationMarker = { usdtpayBlocks: true };

	function logError(message) {
		if (window.console && typeof window.console.error === 'function') {
			window.console.error(message);
		}
	}

	// A throw anywhere in registration (a registry that rejects the
	// method, getSetting/decodeEntities blowing up, ...) must count
	// as a failed attempt, not kill the script: uncaught, it
	// propagated out of the IIFE on first load so no retry was ever
	// scheduled, and inside the poll it skipped the attempt cap, so
	// the poll threw forever. The flag is still only set after
	// registerPaymentMethod returns; if that call registered and
	// then threw, the retry registers the same name again, which
	// the registry keys by name. Setting the flag before the call
	// instead would turn a plain throw into "never registered".
	function tryRegister() {
		try {
			return tryRegisterInner();
		} catch (e) {
			lastFailure = 'registration error: ' + (e && e.message ? e.message : String(e));
			if (!throwLogged) {
				throwLogged = true;
				logError('[Zorvanx Payment Gateway for USDT] Checkout Blocks payment method not registered yet; ' + lastFailure + ' (retrying)');
			}
			return false;
		}
	}

	function tryRegisterInner() {
		if (window.usdtpayBlocksRegistered) {
			var marker = window.usdtpayBlocksRegisteredBy;
			if (marker !== registrationMarker &&
					!(marker && marker.usdtpayBlocks === true) && !flagLogged) {
				// Flag set without this plugin's marker: a foreign
				// script/collision is blocking registration. Our
				// own registration and a legitimate duplicate
				// inclusion both carry the marker and stay silent.
				flagLogged = true;
				logError('[Zorvanx Payment Gateway for USDT] Checkout Blocks payment method not registered by this script: window.usdtpayBlocksRegistered is already set without this plugin\'s marker (another script may have set it)');
			}
			return true;
		}
		// Bail out instead of breaking the whole checkout if a Blocks
		// dependency is missing (editor variants, optimizers, ...), but
		// say which one: a silently absent payment method is
		// undiagnosable. Every function used below is checked, sprintf
		// included — it is only reached in the single-network branch,
		// so an unchecked sprintf would crash late and partially
		// instead of here. Checked fresh on every attempt: the whole
		// point is that these globals may arrive after this script.
		var dependencies = [
			['wc.wcBlocksRegistry.registerPaymentMethod', window.wc && window.wc.wcBlocksRegistry && window.wc.wcBlocksRegistry.registerPaymentMethod],
			['wc.wcSettings.getSetting', window.wc && window.wc.wcSettings && window.wc.wcSettings.getSetting],
			['wp.element.createElement', window.wp && window.wp.element && window.wp.element.createElement],
			['wp.element.useState', window.wp && window.wp.element && window.wp.element.useState],
			['wp.element.useEffect', window.wp && window.wp.element && window.wp.element.useEffect],
			['wp.i18n.__', window.wp && window.wp.i18n && window.wp.i18n.__],
			['wp.i18n.sprintf', window.wp && window.wp.i18n && window.wp.i18n.sprintf],
			// decodeEntities is a declared script dependency
			// (wp-html-entities) and the title/labels are captured
			// once at registration: registering without it froze
			// "A &amp; B" as the literal title forever.
			['wp.htmlEntities.decodeEntities', window.wp && window.wp.htmlEntities && window.wp.htmlEntities.decodeEntities]
		];
		var missing = dependencies.filter(function (dependency) {
			return typeof dependency[1] !== 'function';
		}).map(function (dependency) {
			return dependency[0];
		});
		if (missing.length) {
			lastFailure = 'missing dependency: ' + missing.join(', ');
			if (!bailLogged) {
				logError('[Zorvanx Payment Gateway for USDT] Checkout Blocks payment method not registered yet; ' + lastFailure + ' (retrying)');
			}
			bailLogged = true;
			return false;
		}

		var registerPaymentMethod = window.wc.wcBlocksRegistry.registerPaymentMethod;
		var getSetting = window.wc.wcSettings.getSetting;
		var el = window.wp.element.createElement;
		var useState = window.wp.element.useState;
		var useEffect = window.wp.element.useEffect;
		var __ = window.wp.i18n.__;
		var sprintf = window.wp.i18n.sprintf;
		var decodeEntities = window.wp.htmlEntities.decodeEntities;

		var settings = getSetting('usdtpay_data', {}) || {};
		// Functions present but settings data not loaded yet is a
		// retryable bail, not a registration: settings are captured
		// once in the closure below, so registering now froze an
		// empty network list (canMakePayment false) even after the
		// data arrived. An empty array is handled just below: it
		// registers only with the server's explicit
		// networks_configured === false mark.
		if (!settings || typeof settings !== 'object' || !Array.isArray(settings.networks)) {
			lastFailure = 'settings data not loaded yet (usdtpay_data.networks missing)';
			if (!bailLogged) {
				logError('[Zorvanx Payment Gateway for USDT] Checkout Blocks payment method not registered yet; ' + lastFailure + ' (retrying)');
			}
			bailLogged = true;
			return false;
		}
		// Only networks the store actually configured (server-resolved, the
		// USDTPAY_ADDRESSES constant included). Never invent a default network:
		// sending one the store did not configure would let the order be
		// created on a different network than the customer chose.
		var networks = (Array.isArray(settings.networks) ? settings.networks : []).filter(function (network, index, list) {
			return typeof network === 'string' && '' !== network && list.indexOf(network) === index;
		});
		// An empty list is only a valid final state when the server
		// says so explicitly (networks_configured === false: store
		// with no networks on purpose / method inactive in the
		// editor, which must still register so the editor shows it).
		// Empty without that mark is data that has not arrived yet
		// (placeholder settings): registering would freeze
		// canMakePayment() === false for the life of the page even
		// after the real networks arrive. The server must therefore
		// always expose networks_configured alongside networks.
		if (networks.length === 0 && settings.networks_configured !== false) {
			lastFailure = 'settings data not loaded yet (usdtpay_data.networks empty without networks_configured === false)';
			if (!bailLogged) {
				logError('[Zorvanx Payment Gateway for USDT] Checkout Blocks payment method not registered yet; ' + lastFailure + ' (retrying)');
			}
			bailLogged = true;
			return false;
		}
		var labels = (settings.labels && typeof settings.labels === 'object') ? settings.labels : {};
		var title = (typeof settings.title === 'string' && '' !== settings.title.trim())
			? settings.title
			: __('Pay with USDT (direct to our wallet)', 'zorvanx-payment-gateway-for-usdt-and-woocommerce');
		var description = typeof settings.description === 'string' ? settings.description : '';
		var shortDescription = typeof settings.short_description === 'string' ? settings.short_description.trim() : '';

		function networkLabel(network) {
			return typeof labels[network] === 'string' && '' !== labels[network] ? labels[network] : network;
		}

		function Content(props) {
			var eventRegistration = props && props.eventRegistration;
			var emitResponse = props && props.emitResponse;
			var state = useState(function () { return initialNetwork(networks, settings); });
			var network = state[0];
			var setNetwork = state[1];

			useEffect(function () {
				if (!eventRegistration || !emitResponse || !emitResponse.responseTypes) {
					return undefined;
				}
				// WooCommerce renamed onPaymentProcessing to onPaymentSetup
				// in 7.6 (Blocks 9.7); the declared WC minimum is 8.2
				// (plugin header), so onPaymentSetup is what a supported
				// install provides. The old name stays as a harmless
				// fallback for an older Blocks bundle, not as support
				// for WooCommerce below the declared minimum.
				var onPaymentSetup = eventRegistration.onPaymentSetup || eventRegistration.onPaymentProcessing;
				if (typeof onPaymentSetup !== 'function') {
					return undefined;
				}
				var unsubscribe = onPaymentSetup(function () {
					if (snapshotUnavailable(networks, settings, checkoutContext())) {
						// The order's snapshot network was withdrawn:
						// no choice on this page can pay this order,
						// so say that instead of "choose a network"
						// when there may be nothing to choose. The
						// method stays visible (canMakePayment is
						// not gated on this) so the explanation in
						// the content below is actually seen.
						return {
							type: emitResponse.responseTypes.ERROR,
							message: __('The network this order was placed on is no longer available, so it cannot be paid here. Please contact the store.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce')
						};
					}
					if (networks.indexOf(network) === -1) {
						// Fail the checkout visibly. Never substitute another
						// network in silence: USDT sent on the wrong network
						// cannot be recovered.
						return {
							type: emitResponse.responseTypes.ERROR,
							message: __('Please choose a network to pay on. USDT payment is not available on the selected network.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce')
						};
					}
					// The order is being created on this network:
					// the stored choice has done its job and must
					// not be inherited by the next order in this
					// tab. Module state is kept, so if this submit
					// fails and the content remounts, the choice
					// is still preselected instead of silently
					// falling back to the first network.
					// All prefix keys, not just this context's: a
					// route variant change (/checkout -> /checkout/)
					// must not leave the old key to be inherited.
					clearAllStoredChoices();
					return {
						type: emitResponse.responseTypes.SUCCESS,
						meta: {
							paymentMethodData: {
								usdtpay_network: network,
								usdtpay_config_fingerprint: settings.config_fingerprint || ''
							}
						}
					};
				});
				return unsubscribe;
			}, [eventRegistration, emitResponse, network]);

			var children = [];
			if (description) {
				// Sanitized server-side with wp_kses_post, same as the classic
				// checkout, so links/formatting render identically in both.
				children.push(el('div', {
					key: 'desc',
					dangerouslySetInnerHTML: { __html: description }
				}));
			}
			if (snapshotUnavailable(networks, settings, checkoutContext())) {
				// No radios and no "Network you will pay on: X" for a
				// network this order cannot use: with a single
				// configured network that paragraph plus the generic
				// setup error was a deadlock with no control to fix
				// it. Name the real problem instead.
				children.push(el('p', { key: 'snapshot-unavailable' },
					__('The network this order was placed on is no longer available, so it cannot be paid here. Please contact the store.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce')));
			} else if (networks.length === 0) {
				children.push(el('p', { key: 'none' },
					__('USDT payment is not available right now. Please choose another payment method.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce')));
			} else if (networks.length === 1) {
				// Name the single network before the order is created, so the
				// customer knows which wallet they need up front.
				children.push(el('p', { key: 'single' },
					sprintf(
						/* translators: %s: network label, e.g. USDT on TRON (TRC-20) */
						__('Network you will pay on: %s', 'zorvanx-payment-gateway-for-usdt-and-woocommerce'),
						networkLabel(networks[0])
					)));
			} else {
				// Order-pay with a snapshot: the network is frozen, so
				// other radios are disabled instead of failing on submit.
				var snapshotLocked = settings && settings.is_order_pay === true &&
					typeof settings.snapshot_network === 'string' &&
					networks.indexOf(settings.snapshot_network) !== -1
					? settings.snapshot_network : '';
				var radios = networks.map(function (n) {
					var disabled = '' !== snapshotLocked && n !== snapshotLocked;
					return el('label', {
						key: n,
						className: 'usdtpay-network-option',
						style: {
							display: 'block',
							minHeight: '44px',
							padding: '10px 12px',
							cursor: disabled ? 'default' : 'pointer'
						}
					},
						el('input', {
							type: 'radio',
							name: 'usdtpay_network',
							value: n,
							checked: network === n,
							disabled: disabled,
							required: true,
							onChange: function () {
								rememberNetworkChoice(n, settings);
								setNetwork(n);
							}
						}),
						' ' + networkLabel(n)
					);
				});
				// Minimal reset: themes otherwise give the fieldset a border,
				// margins and min-inline-size that clash with the checkout.
				children.push(el('fieldset', {
					key: 'networks',
					className: 'usdtpay-networks',
					style: { border: 0, margin: 0, padding: 0, minWidth: 0 }
				},
					[el('legend', {
						key: 'legend',
						style: { padding: 0 }
					}, __('Network you will pay on', 'zorvanx-payment-gateway-for-usdt-and-woocommerce'))].concat(radios)
				));
				if ('' !== snapshotLocked) {
					children.push(el('p', { key: 'snapshot-locked' },
						sprintf(
							/* translators: %s: network label frozen in the order snapshot */
							__('This order already has payment instructions on %s, so the network cannot be changed here.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce'),
							networkLabel(snapshotLocked)
						)));
				} else if (networks.indexOf(network) === -1) {
					// Inline anchor for the no-network error instead of
					// only a checkout notice far from the radios.
					children.push(el('p', { key: 'choose-network', role: 'alert' },
						__('Please choose a network to pay on.', 'zorvanx-payment-gateway-for-usdt-and-woocommerce')));
				}
			}
			return el('div', null, children);
		}

		// Plain-text description for the editor/registry. Parsed with
		// DOMParser, not regex: a regex stripper leaves residue when an
		// attribute value contains '>' (allowed by wp_kses_post, e.g.
		// <p title="a>b">) and silently drops link URLs. Block-level
		// elements become a space so paragraphs do not run together
		// ("Pay exactSecond"), link targets are kept in parentheses
		// when they differ from the link text, and script/style text
		// never leaks into the description. Entities are decoded by
		// the parser exactly once, so decodeEntities is only for the
		// no-DOMParser fallback.
		function plainText(html) {
			var blockTags = {
				P: 1, DIV: 1, BR: 1, HR: 1, LI: 1, UL: 1, OL: 1, DL: 1,
				DT: 1, DD: 1, H1: 1, H2: 1, H3: 1, H4: 1, H5: 1, H6: 1,
				BLOCKQUOTE: 1, PRE: 1, TABLE: 1, THEAD: 1, TBODY: 1,
				TR: 1, TD: 1, TH: 1, SECTION: 1, ARTICLE: 1, HEADER: 1,
				FOOTER: 1, FIGURE: 1, FIGCAPTION: 1
			};
			function textOf(node) {
				if (node.nodeType === 3) {
					return node.nodeValue || '';
				}
				if (node.nodeType !== 1) {
					return '';
				}
				var tag = node.tagName;
				if (tag === 'SCRIPT' || tag === 'STYLE' || tag === 'NOSCRIPT' || tag === 'TEMPLATE') {
					return '';
				}
				var text = '';
				for (var i = 0; i < node.childNodes.length; i++) {
					text += textOf(node.childNodes[i]);
				}
				if (tag === 'A') {
					var href = node.getAttribute('href');
					if (href && href.replace(/\s+/g, ' ').trim() !== text.replace(/\s+/g, ' ').trim()) {
						text += ' (' + href + ')';
					}
				}
				return blockTags[tag] ? ' ' + text + ' ' : text;
			}
			if (typeof DOMParser === 'function') {
				try {
					var parsed = new DOMParser().parseFromString(html, 'text/html');
					if (parsed && parsed.body) {
						return textOf(parsed.body).replace(/\s+/g, ' ').trim();
					}
				} catch (e) {
					// Fall through to the regex stripper below.
				}
			}
			return decodeEntities(
				html
					.replace(/<\/?(?:p|div|br|hr|li|ul|ol|dl|dt|dd|h[1-6]|blockquote|pre|table|thead|tbody|tr|td|th|section|article|header|footer|figure|figcaption)[^>]*>/gi, ' ')
					.replace(/<[^>]*>/g, '')
			).replace(/\s+/g, ' ').trim();
		}

		registerPaymentMethod({
			name: 'usdtpay',
			title: decodeEntities(title),
			// Editor/registry text: the server's short description.
			// plainText(long HTML description) is only a fallback
			// for a server that does not expose short_description.
			description: shortDescription ? decodeEntities(shortDescription) : plainText(description),
			gatewayId: 'usdtpay',
			label: decodeEntities(title),
			content: el(Content, null),
			edit: el(Content, null),
			canMakePayment: function () {
				return networks.length > 0;
			},
			ariaLabel: decodeEntities(title),
			supports: {
				features: Array.isArray(settings.supports) && settings.supports.length ? settings.supports : ['products']
			}
		});
		window.usdtpayBlocksRegisteredBy = registrationMarker;
		window.usdtpayBlocksRegistered = true;
		return true;
	}

	function stopRetrying() {
		if (retryTimer) {
			clearInterval(retryTimer);
			retryTimer = null;
		}
		// Retire the lifecycle listeners too: left alive, the load
		// listener re-entered tryRegister after a poll registration
		// and logged a false flag error.
		if (typeof document !== 'undefined' && document.removeEventListener) {
			document.removeEventListener('DOMContentLoaded', retryOnce);
		}
		if (typeof window.removeEventListener === 'function') {
			window.removeEventListener('load', retryOnce);
		}
		retryListenersAdded = false;
	}

	function retryOnce() {
		if (tryRegister()) {
			stopRetrying();
		}
	}

	function scheduleRetry() {
		if (window.usdtpayBlocksRegistered) {
			return;
		}
		if (!retryListenersAdded && typeof document !== 'undefined' && document.addEventListener) {
			retryListenersAdded = true;
			if (document.readyState === 'loading') {
				document.addEventListener('DOMContentLoaded', retryOnce);
			}
			if (document.readyState !== 'complete' && typeof window.addEventListener === 'function') {
				window.addEventListener('load', retryOnce);
			}
		}
		// Bounded poll as well: dependencies deferred past load (or a
		// script first executed after load) get no further lifecycle
		// event. 20 tries x 500ms, then one final error naming the
		// last failure (missing dependency, missing settings data,
		// or the registration error). tryRegister never throws, so
		// the cap is always evaluated.
		if (!retryTimer && typeof setInterval === 'function') {
			retryTimer = setInterval(function () {
				retryAttempts++;
				if (tryRegister()) {
					stopRetrying();
					return;
				}
				if (retryAttempts >= 20) {
					stopRetrying();
					logError('[Zorvanx Payment Gateway for USDT] Checkout Blocks payment method not registered; ' + (lastFailure || 'unknown reason'));
				}
			}, 500);
		}
	}

	// Landing on order-received means a checkout completed in this
	// tab: drop any stored network choice, registered or not.
	if (checkoutContext().orderReceived) {
		clearAllStoredChoices();
		clearModuleChoice();
	}

	if (!tryRegister()) {
		scheduleRetry();
	}
})();
