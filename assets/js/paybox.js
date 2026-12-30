/**
 * Zorvanx Payment Gateway for USDT — payment box: QR code + copy button.
 * QR rendered locally with the bundled MIT qrcode-generator; no external
 * service generates the QR image. (For TRON the payload itself is a Trust
 * Wallet link, so opening/scanning that one does reach Trust Wallet.)
 */
(function () {
	'use strict';

	// Duplicate inclusion guard (an optimizer/theme including this
	// file twice): each copy used to bind its own click listener,
	// observer and copy queue, so one click fired two writeText
	// calls with no last-click-wins between copies. The first copy
	// owns the page; a later copy only re-exposes the first copy's
	// init and returns. The marker object distinguishes this
	// plugin's guard from a foreign global of the same name. A
	// corrected newer copy cannot take over listeners/observer the
	// first copy already bound, so it does not try: that needs a
	// reload, and double-binding would be worse.
	var existingGuard = window.usdtpayPayboxRegistered;
	if (existingGuard && existingGuard.usdtpayPaybox === true) {
		if (typeof existingGuard.init === 'function') {
			window.usdtpayPayboxInit = existingGuard.init;
		}
		return;
	}
	var payboxGuard = { usdtpayPaybox: true, version: 1, init: null };
	window.usdtpayPayboxRegistered = payboxGuard;
	// init is a hoisted function declaration below; expose it now
	// so a duplicate copy (or a theme) always finds the live one.
	payboxGuard.init = init;
	window.usdtpayPayboxInit = init;

	// The bundled library exposes only window.usdtpayQrcode (see the note
	// in qrcode-generator.js): it never overwrites another plugin's
	// window.qrcode, and we never read that global. The own-name global
	// can still be overwritten by a colliding script between the library
	// and a render, so the factory is not trusted on shape alone: it
	// must pass a real probe render (with the same UTF-8 switch the
	// real render uses) whose SVG matches the bundled library's exact
	// output format and the bounds derived from its declared size
	// (see parseBundledQrSvg), every SVG is validated again before it
	// reaches innerHTML, a factory that fails a real render is dropped
	// from the cache, and a changed global is re-probed instead of
	// serving a stale cached factory forever. This bounds format and
	// size; it cannot prove the modules encode our payload, which
	// only a bundle without a global could guarantee. Whoever can
	// define the global already runs script on the page, so the
	// realistic risk bounded here is a colliding copy/bundle, not XSS.
	// Capture lazily at render time, not when this IIFE runs: an
	// optimizer that makes the scripts async can run paybox.js before
	// the library, and the factory must still be found by init/load or
	// by the bounded retry in init().
	var qrFactory = null;
	// Identity of a candidate that already failed the probe: every
	// init() used to re-probe it. A replacement global (different
	// identity) is probed again, so the real library arriving late
	// is still adopted. A candidate repaired in place under the
	// same identity is re-probed only on an explicit
	// usdtpayPayboxInit() (once per explicit pass, see
	// getQrFactory), never on observer-driven init: re-probing a
	// permanently broken factory on every DOM mutation would be
	// churn the observer exists to avoid.
	var qrFactoryRejected = null;
	var lastForcedProbePass = 0;

	// The bundled createSvgTag({cellSize:4, margin:16, scalable:true})
	// output, and nothing else: fixed svg/rect attributes and a path of
	// M/l/z module commands with numeric coordinates. Anything else
	// (script, event handlers, foreign markup) is rejected, whoever
	// produced it. size = modules*4 + 32 (16px quiet zone each side),
	// modules in [21, 177] (QR versions 1..40), so size in [116, 740].
	// Format alone is not a bound: a mimicking factory could emit
	// coordinates of 99999 inside a 116 viewBox, or 60000 commands
	// (1.4MB of innerHTML). So every command is also checked against
	// the declared size: coordinates on the module grid
	// (16 + 4k, k < modules), no duplicates, and at most modules^2
	// commands. The bound is derived, not a fixed byte cap, so a
	// legitimate long-payload QR is never rejected for its size.
	// Returns {viewBox, path} for a valid SVG, null otherwise.
	function parseBundledQrSvg(svg) {
		if (typeof svg !== 'string') {
			return null;
		}
		var match = /^<svg version="1\.1" xmlns="http:\/\/www\.w3\.org\/2000\/svg" viewBox="0 0 ([0-9]+) \1" +preserveAspectRatio="xMinYMin meet"><rect width="100%" height="100%" fill="white" cx="0" cy="0"\/><path d="((?:M[0-9]+,[0-9]+l4,0 0,4 -4,0 0,-4z )+)" stroke="transparent" fill="black"\/><\/svg>$/.exec(svg);
		if (!match) {
			return null;
		}
		var size = parseInt(match[1], 10);
		if (size < 116 || size > 740 || (size - 32) % 4 !== 0) {
			return null;
		}
		var modules = (size - 32) / 4;
		var maxCoordinate = 16 + (modules - 1) * 4;
		var path = match[2];
		var command = /M([0-9]+),([0-9]+)l4,0 0,4 -4,0 0,-4z /g;
		var seen = {};
		var count = 0;
		var part;
		while ((part = command.exec(path)) !== null) {
			count++;
			if (count > modules * modules) {
				return null;
			}
			var x = parseInt(part[1], 10);
			var y = parseInt(part[2], 10);
			if (x < 16 || x > maxCoordinate || (x - 16) % 4 !== 0 ||
					y < 16 || y > maxCoordinate || (y - 16) % 4 !== 0) {
				return null;
			}
			var cell = x + ',' + y;
			if (seen[cell]) {
				return null;
			}
			seen[cell] = 1;
		}
		if (!count) {
			return null;
		}
		return { viewBox: '0 0 ' + size + ' ' + size, path: path };
	}

	function isAscii(text) {
		return /^[\x00-\x7F]*$/.test(text);
	}

	// Encode non-ASCII payloads as UTF-8 instead of the library
	// default (charCode & 0xff, which corrupts them silently), then
	// restore the previous setting so other users of the library on
	// the page are unaffected. Returns a token for
	// restoreStringToBytes. A frozen factory (Object.freeze by a
	// bundler/hardening script) cannot be switched: for an ASCII
	// payload the default encoding is byte-identical to UTF-8, so
	// rendering proceeds; for a non-ASCII payload it throws instead
	// of silently encoding a corrupted QR. The restore must never
	// throw either: it used to re-throw out of renderQr's finally,
	// killing init() and leaving the copy button unbound.
	function switchToUtf8(factory, payload) {
		var funcs = factory.stringToBytesFuncs;
		var utf8 = funcs && funcs['UTF-8'];
		if (typeof utf8 !== 'function') {
			if (isAscii(payload)) {
				return { switched: false, previous: null };
			}
			throw new Error('QR library has no UTF-8 encoder');
		}
		if (factory.stringToBytes === utf8) {
			return { switched: false, previous: null };
		}
		var previous = factory.stringToBytes;
		try {
			factory.stringToBytes = utf8;
		} catch (e) {
			if (isAscii(payload)) {
				return { switched: false, previous: null };
			}
			throw e;
		}
		if (factory.stringToBytes !== utf8) {
			if (isAscii(payload)) {
				return { switched: false, previous: null };
			}
			throw new Error('QR library encoder cannot be switched to UTF-8');
		}
		return { switched: true, previous: previous };
	}

	function restoreStringToBytes(factory, token) {
		if (token && token.switched) {
			try {
				factory.stringToBytes = token.previous;
			} catch (e) {
				// Never let the restore kill the caller.
			}
		}
	}

	function probeQrFactory(candidate) {
		if (!candidate || !candidate.stringToBytesFuncs || typeof candidate.stringToBytes !== 'function') {
			return false;
		}
		var token = null;
		try {
			// Same UTF-8 switch as the real render: a factory whose
			// UTF-8 encoder throws used to pass this probe (which
			// never switched) and then fail every real render.
			token = switchToUtf8(candidate, 'USDT');
			var probe = candidate(0, 'M');
			if (!probe || typeof probe.addData !== 'function' || typeof probe.make !== 'function' || typeof probe.createSvgTag !== 'function') {
				return false;
			}
			// Shape is not enough: a factory whose make() throws, or
			// whose SVG is not the bundled format, must not be cached
			// and then block the real library when it arrives.
			probe.addData('USDT');
			probe.make();
			return !!parseBundledQrSvg(probe.createSvgTag({ cellSize: 4, margin: 16, scalable: true }));
		} catch (e) {
			return false;
		} finally {
			restoreStringToBytes(candidate, token);
		}
	}

	// forcePass: non-zero only for an explicit usdtpayPayboxInit()
	// pass (see init). It re-probes a same-identity candidate that
	// was rejected before, at most once per pass however many
	// boxes ask, so a factory repaired in place can recover
	// without observer mutations re-probing it forever.
	function getQrFactory(forcePass) {
		var candidate = typeof window.usdtpayQrcode === 'function' ? window.usdtpayQrcode : null;
		if (qrFactory && candidate === qrFactory) {
			return qrFactory;
		}
		if (candidate && candidate === qrFactoryRejected) {
			if (!forcePass || forcePass === lastForcedProbePass) {
				return qrFactory;
			}
			lastForcedProbePass = forcePass;
			if (probeQrFactory(candidate)) {
				qrFactory = candidate;
				qrFactoryRejected = null;
				return qrFactory;
			}
			return qrFactory;
		}
		if (candidate && probeQrFactory(candidate)) {
			qrFactory = candidate;
			qrFactoryRejected = null;
			return qrFactory;
		}
		if (candidate) {
			qrFactoryRejected = candidate;
		}
		// No usable factory under our name right now. Keep a previously
		// probed factory if the global merely vanished or was replaced
		// by something unusable; a usable replacement above wins, so a
		// real library arriving after a broken/foreign one is adopted.
		return qrFactory;
	}

	// Per-box state: the payload last rendered/failed, and the server
	// aria-label to restore after an error (the error itself must not
	// sit inside role="img", where a reader announces the label instead
	// of the message).
	var qrStates = typeof WeakMap === 'function' ? new WeakMap() : null;

	function qrState(box) {
		var state = qrStates ? qrStates.get(box) : box.__usdtpayQrState;
		if (!state) {
			state = {
				renderedPayload: null, renderedViewBox: null, renderedPath: null,
				failedPayload: null, failedFactory: null, label: null,
				forcedRetries: 0
			};
			if (qrStates) {
				qrStates.set(box, state);
			} else {
				box.__usdtpayQrState = state;
			}
		}
		return state;
	}

	function qrStateIfAny(box) {
		return qrStates ? qrStates.get(box) : box.__usdtpayQrState;
	}

	// Is the box already showing exactly what its current payload
	// should show? The done mark plus "some svg exists" was not
	// proof: a theme/widget substituting <svg></svg> (or another
	// QR) without touching payload/mark left the box wrong forever.
	// Compare the live svg's viewBox and path against the ones this
	// payload rendered; attribute values survive browser
	// re-serialization, unlike a whole-outerHTML comparison.
	function isQrSettled(box) {
		var state = qrStateIfAny(box);
		if (!state) {
			return false;
		}
		var payload = box.getAttribute('data-payload') || '';
		if (state.renderedPayload === payload && payload && state.renderedPath) {
			var svg = typeof box.querySelector === 'function' ? box.querySelector('svg') : null;
			if (!svg || svg.getAttribute('viewBox') !== state.renderedViewBox) {
				return false;
			}
			var path = typeof svg.querySelector === 'function' ? svg.querySelector('path') : null;
			return !!path && path.getAttribute('d') === state.renderedPath;
		}
		return state.failedPayload === payload &&
			box.getAttribute('role') === 'alert' &&
			box.textContent === qrFailedMessage(box);
	}

	function qrFailedMessage(box) {
		return box.getAttribute('data-qr-failed') || 'QR code unavailable. Copy the address and amount below instead.';
	}

	function qrFailed(box, state, payload, factory) {
		var message = qrFailedMessage(box);
		// Already showing this exact failure: do not rewrite the text
		// (a MutationObserver-driven re-init would otherwise churn).
		if (state.failedPayload === payload && state.failedFactory === factory && box.textContent === message) {
			return;
		}
		if (state.failedPayload !== payload || state.failedFactory !== factory) {
			state.forcedRetries = 0;
		}
		state.failedPayload = payload;
		state.failedFactory = factory;
		state.renderedPayload = null;
		state.renderedViewBox = null;
		state.renderedPath = null;
		box.removeAttribute('data-usdtpay-qr-done');
		if (box.getAttribute('aria-label')) {
			state.label = box.getAttribute('aria-label');
			// Also park the label in a data attribute: a clone made
			// while the failure shows copies attributes but not the
			// WeakMap state, and used to come back with no
			// aria-label and no role when the library arrived.
			box.setAttribute('data-usdtpay-qr-label', state.label);
			box.removeAttribute('aria-label');
		}
		box.setAttribute('role', 'alert');
		box.textContent = message;
	}

	var QR_MAX_FORCED_RETRIES = 3;

	function renderQr(box, forcePass) {
		var payload = box.getAttribute('data-payload') || '';
		var state = qrState(box);
		// The done mark alone is not proof: a theme/widget may have
		// emptied the box (innerHTML = '') or substituted another
		// svg without touching the mark or the payload, and the QR
		// must come back instead of staying silently blank/wrong.
		if (box.getAttribute('data-usdtpay-qr-done') && isQrSettled(box)) {
			return;
		}
		var factory = getQrFactory(forcePass);
		if (!payload || !factory) {
			// Empty payload is a failure like any other: show the honest
			// message instead of a silently empty box. Not marked done,
			// so a later payload/library arrival can still render.
			qrFailed(box, state, payload, factory);
			return;
		}
		if (state.failedPayload === payload && state.failedFactory === factory && box.getAttribute('role') === 'alert' &&
				box.textContent === qrFailedMessage(box)) {
			// Same identity that failed this payload: normally not
			// retried (a permanently broken factory must not churn
			// on every observer init), but a factory repaired in
			// place under the same identity used to be unrecoverable
			// even via explicit usdtpayPayboxInit(). An explicit
			// pass may retry, bounded per payload+factory.
			if (!forcePass || state.forcedRetries >= QR_MAX_FORCED_RETRIES) {
				return;
			}
			state.forcedRetries++;
		}
		// UTF-8 switch (see switchToUtf8): addData/make are
		// synchronous, and the restore in finally never throws.
		var token = null;
		try {
			token = switchToUtf8(factory, payload);
			var qr = factory(0, 'M');
			if (!qr || typeof qr.addData !== 'function' || typeof qr.make !== 'function' || typeof qr.createSvgTag !== 'function') {
				throw new Error('Unexpected QR library shape');
			}
			qr.addData(payload);
			qr.make();
			// margin 16 = 4 modules of quiet zone at cellSize 4, as the
			// QR standard requires (the library default is cellSize*4).
			// Validate before innerHTML: the bundled library only
			// interpolates numbers derived from the QR matrix, but a
			// colliding factory under our global name must not be able
			// to inject arbitrary markup through this sink.
			var svgTag = qr.createSvgTag({ cellSize: 4, margin: 16, scalable: true });
			var parsed = parseBundledQrSvg(svgTag);
			if (!parsed) {
				throw new Error('Unexpected QR SVG output');
			}
			box.innerHTML = svgTag;
			box.setAttribute('data-usdtpay-qr-done', '1');
			state.renderedPayload = payload;
			state.renderedViewBox = parsed.viewBox;
			state.renderedPath = parsed.path;
			state.failedPayload = null;
			state.failedFactory = null;
			state.forcedRetries = 0;
			// Restore the announceable label an earlier error
			// removed: from state, from the data attribute a clone
			// carries, or the same English fallback the failure
			// message uses. A rendered QR is an image and needs
			// its label and role.
			var label = box.getAttribute('aria-label') || state.label ||
				box.getAttribute('data-usdtpay-qr-label') || 'Payment QR code';
			box.setAttribute('aria-label', label);
			box.setAttribute('role', 'img');
			var svg = box.querySelector('svg');
			if (svg) {
				// Responsive: shrink with a narrow container instead of
				// overflowing it, capped so modules stay scannable.
				svg.style.display = 'block';
				svg.style.width = '100%';
				svg.style.maxWidth = '260px';
				svg.style.maxWidth = 'min(260px, 100%)';
				svg.style.height = 'auto';
				svg.setAttribute('aria-hidden', 'true');
				svg.setAttribute('focusable', 'false');
			}
		} catch (e) {
			// Do not keep a factory that just failed a real render in
			// the cache: the next init re-probes the current global, so
			// the real library arriving later is adopted instead of
			// being blocked by this failure forever.
			if (qrFactory === factory) {
				qrFactory = null;
			}
			// Never leave a silently empty box: the customer still has the
			// address/amount in text and the copy buttons.
			qrFailed(box, state, payload, factory);
		} finally {
			restoreStringToBytes(factory, token);
		}
	}

	// Separate visually-hidden live region for copy feedback: aria-live
	// on the button itself announces unreliably and its changing text
	// also changes the button's accessible name.
	var liveRegion = null;

	function ensureLiveRegion() {
		if (liveRegion && liveRegion.parentNode) {
			return liveRegion;
		}
		liveRegion = document.querySelector('.usdtpay-copy-live');
		if (liveRegion) {
			return liveRegion;
		}
		if (!document.body) {
			return null;
		}
		liveRegion = document.createElement('div');
		liveRegion.className = 'usdtpay-copy-live';
		liveRegion.setAttribute('role', 'status');
		liveRegion.setAttribute('aria-live', 'polite');
		liveRegion.setAttribute('aria-atomic', 'true');
		liveRegion.style.position = 'absolute';
		liveRegion.style.width = '1px';
		liveRegion.style.height = '1px';
		liveRegion.style.margin = '-1px';
		liveRegion.style.padding = '0';
		liveRegion.style.overflow = 'hidden';
		liveRegion.style.clip = 'rect(0, 0, 0, 0)';
		liveRegion.style.whiteSpace = 'nowrap';
		liveRegion.style.border = '0';
		document.body.appendChild(liveRegion);
		return liveRegion;
	}

	// Per-button feedback state, so a second click inside the feedback
	// window cannot capture "Copied" as the label to restore.
	var feedback = typeof WeakMap === 'function' ? new WeakMap() : null;

	// Last click wins: a late Clipboard rejection must not run its
	// fallback copy (or its feedback) after a newer click already
	// copied something else — the customer would paste the wrong value
	// while the newer button says "Copied". The sequence token alone
	// cannot guarantee that for successes (both writeText calls would
	// already be emitted and could settle out of order), so clipboard
	// writes are also serialized through a promise chain and a write
	// that was superseded while queued is never emitted at all.
	// Serialization alone can deadlock the queue behind a writeText
	// that never settles, so each write also has a bounded timeout
	// that releases the queue (and reports honest failure if it is
	// still the latest click). A timed-out write that resolves late
	// may have just overwritten the clipboard with its older value:
	// then the latest click's value is re-emitted through the same
	// queue (bounded repairs per click), so the final clipboard is
	// the last click's, not the hung write's.
	var copySequence = 0;
	var copyWriteQueue = null;
	var latestCopy = null;
	var COPY_WRITE_TIMEOUT_MS = 4000;
	var COPY_MAX_REPAIRS = 2;

	function copiedFeedback(button, sequence) {
		showFeedback(button, button.getAttribute('data-copied') || 'Copied', 2000, sequence);
	}

	function showFeedback(button, message, milliseconds, sequence) {
		if (sequence !== copySequence) {
			return;
		}
		var state = feedback ? feedback.get(button) : button.__usdtpayFeedback;
		if (!state) {
			state = { original: '', originalNodes: [], timer: null, active: false, ownsLabel: false };
			if (feedback) {
				feedback.set(button, state);
			} else {
				button.__usdtpayFeedback = state;
			}
		}
		if (!state.active) {
			var currentText = button.textContent;
			var parkedLabel = button.getAttribute('data-usdtpay-feedback-label');
			var feedbackTexts = [
				button.getAttribute('data-copied') || 'Copied',
				button.getAttribute('data-copy-failed') || 'Copy failed — copy it manually'
			];
			if (parkedLabel && parkedLabel !== currentText &&
					feedbackTexts.indexOf(currentText) !== -1) {
				// A clone made inside the feedback window: it copies
				// attributes (including the parked original label)
				// but not the WeakMap state, and used to capture
				// "Copied" as the label to restore forever. Its
				// inner markup is gone with the clone; the label
				// text is what must come back.
				state.original = parkedLabel;
				state.originalNodes = [document.createTextNode(parkedLabel)];
			} else {
				state.original = currentText;
				// A theme may decorate the button with inner markup
				// (icon span, ...); feedback replaces it only for
				// the window and must give the exact nodes back,
				// not re-parsed innerHTML: re-parsing created new
				// nodes and silently dropped listeners the theme
				// had put inside the button.
				state.originalNodes = [];
				for (var i = 0; i < button.childNodes.length; i++) {
					state.originalNodes.push(button.childNodes[i]);
				}
				if (!state.originalNodes.length && state.original) {
					state.originalNodes = [document.createTextNode(state.original)];
				}
			}
			// Park the original label where a clone can find it.
			button.setAttribute('data-usdtpay-feedback-label', state.original);
			// Keep the accessible name stable while the visible label
			// shows the feedback.
			if (!button.getAttribute('aria-label') || state.ownsLabel) {
				button.setAttribute('aria-label', state.original.replace(/\s+/g, ' ').trim());
				state.ownsLabel = true;
			}
		}
		state.active = true;
		if (state.timer) {
			clearTimeout(state.timer);
		}
		button.textContent = message;
		var region = ensureLiveRegion();
		if (region) {
			// Clear first so repeating the same message re-announces.
			region.textContent = '';
			setTimeout(function () {
				if (sequence === copySequence) {
					region.textContent = message;
				}
			}, 30);
		}
		state.timer = setTimeout(function () {
			state.timer = null;
			state.active = false;
			if (button.getAttribute('data-usdtpay-feedback-label') === state.original) {
				button.removeAttribute('data-usdtpay-feedback-label');
			}
			// Only restore over our own feedback text: if the theme
			// changed the button during the window, its update
			// wins instead of being overwritten by the old label.
			if (button.textContent === message) {
				button.textContent = '';
				var restored = 0;
				for (var i = 0; i < state.originalNodes.length; i++) {
					var node = state.originalNodes[i];
					// Do not steal a node the theme moved elsewhere.
					if (!node.parentNode || node.parentNode === button) {
						button.appendChild(node);
						restored++;
					}
				}
				if (!restored && state.original) {
					button.appendChild(document.createTextNode(state.original));
				}
			}
			// The live region keeps the last copy message until the
			// next copy replaces it: clearing it on expiry erased the
			// only record of what was copied for screen-reader users
			// who navigate back to it after the feedback window.
		}, milliseconds);
	}

	function copyFailed(button, sequence) {
		// Honest failure: claiming "Copied" when nothing was copied can
		// make the customer paste a stale clipboard (another address)
		// into their wallet.
		showFeedback(
			button,
			button.getAttribute('data-copy-failed') || 'Copy failed — copy it manually',
			3000,
			sequence
		);
	}

	function fallbackCopy(text, button, sequence) {
		if (sequence !== copySequence) {
			return;
		}
		// Where focus was before the textarea borrows it. A late
		// Clipboard rejection can land after the customer already
		// moved to another field; that field, not the button, is
		// where focus must go back to.
		var previousFocus = document.activeElement;
		var area = document.createElement('textarea');
		area.value = text;
		area.readOnly = true;
		// On-screen at the top-left with a 16px font: off-screen or
		// small-font textareas make iOS Safari jump/zoom on select
		// and can fail the selection outright.
		area.style.position = 'fixed';
		area.style.top = '0';
		area.style.left = '0';
		area.style.width = '1px';
		area.style.height = '1px';
		area.style.margin = '0';
		area.style.padding = '0';
		area.style.border = '0';
		area.style.fontSize = '16px';
		area.style.opacity = '0';
		document.body.appendChild(area);
		var copied = false;
		try {
			if (typeof area.focus === 'function') {
				try {
					area.focus({ preventScroll: true });
				} catch (e) {
					area.focus();
				}
			}
			area.select();
			// iOS Safari needs an explicit selection range.
			area.setSelectionRange(0, text.length);
			// execCommand returns false on failure; it does not throw.
			copied = document.execCommand('copy');
		} catch (e) {
			copied = false;
		} finally {
			var focusWasBorrowed = !document.activeElement ||
				document.activeElement === area ||
				document.activeElement === document.body;
			if (area.parentNode) {
				area.parentNode.removeChild(area);
			}
			// Removing the textarea drops focus to <body>; put it
			// back where it was (the button, or the field the
			// customer had moved to) so keyboard/reader users keep
			// their place. If focus is somewhere else entirely, it
			// was never borrowed: leave it alone.
			if (focusWasBorrowed) {
				var restoreTo = (previousFocus && previousFocus !== area &&
					previousFocus !== document.body && previousFocus.parentNode &&
					typeof previousFocus.focus === 'function')
					? previousFocus
					: button;
				if (restoreTo.parentNode && typeof restoreTo.focus === 'function') {
					try {
						restoreTo.focus({ preventScroll: true });
					} catch (e) {
						restoreTo.focus();
					}
				}
			}
		}
		if (copied) {
			copiedFeedback(button, sequence);
		} else {
			copyFailed(button, sequence);
		}
	}

	function enqueueCopyWrite(job) {
		if (typeof Promise === 'function') {
			// Serialize: the next write is emitted only after this
			// one settles or times out, so settlement order cannot
			// leave an older value on the clipboard under a
			// "Copied" label for a newer one. The chain itself
			// never rejects: failures are handled in emitCopyWrite.
			copyWriteQueue = (copyWriteQueue || Promise.resolve()).then(job, job);
		} else {
			job();
		}
	}

	// A timed-out write resolved late and may have overwritten the
	// clipboard with a superseded value: re-emit the latest click's
	// value through the queue so it lands last. Bounded per click;
	// past the bound, report honest failure instead of looping
	// repairs behind writes that keep hanging and landing late.
	function scheduleCopyRepair(lateSequence) {
		if (!latestCopy || latestCopy.sequence === lateSequence) {
			return;
		}
		if (!latestCopy.text) {
			// Empty-click sentinel (see copyText): the last thing
			// the customer tried copied nothing and already said
			// so. Repairing it would emit writeText('') and erase
			// the clipboard; a late hung write landing now is
			// left as-is under that honest failure.
			return;
		}
		if (latestCopy.repairs >= COPY_MAX_REPAIRS) {
			if (latestCopy.sequence === copySequence) {
				copyFailed(latestCopy.button, latestCopy.sequence);
			}
			return;
		}
		latestCopy.repairs++;
		var target = latestCopy;
		enqueueCopyWrite(function () {
			return emitCopyWrite(target.text, target.button, target.sequence);
		});
	}

	function emitCopyWrite(text, button, sequence) {
		if (!text) {
			// Never writeText(''): an empty write erases the
			// clipboard, which no copy click here intends.
			return undefined;
		}
		// Superseded while queued behind an earlier write: never
		// emit this writeText, the newer click's write (queued
		// after this one) is the one that must land.
		if (sequence !== copySequence) {
			return undefined;
		}
		var result;
		try {
			result = navigator.clipboard.writeText(text);
		} catch (e) {
			fallbackCopy(text, button, sequence);
			return undefined;
		}
		if (!result || typeof result.then !== 'function') {
			copiedFeedback(button, sequence);
			return undefined;
		}
		if (typeof Promise !== 'function') {
			result.then(function () {
				if (sequence === copySequence) {
					copiedFeedback(button, sequence);
				}
			}, function () {
				fallbackCopy(text, button, sequence);
			});
			return undefined;
		}
		return new Promise(function (resolve) {
			var settled = false;
			var timedOut = false;
			var timer = setTimeout(function () {
				if (settled) {
					return;
				}
				timedOut = true;
				// Bounded wait: release the queue. If this is
				// still the latest click, say so honestly
				// instead of leaving the button silent; a late
				// resolution below can still replace this with
				// "Copied" once it actually lands.
				if (sequence === copySequence) {
					copyFailed(button, sequence);
				}
				resolve();
			}, COPY_WRITE_TIMEOUT_MS);
			result.then(function () {
				if (settled) {
					return;
				}
				settled = true;
				clearTimeout(timer);
				if (timedOut) {
					if (sequence < copySequence) {
						scheduleCopyRepair(sequence);
					} else if (sequence === copySequence) {
						copiedFeedback(button, sequence);
					}
				} else if (sequence === copySequence) {
					copiedFeedback(button, sequence);
				}
				resolve();
			}, function () {
				if (settled) {
					return;
				}
				settled = true;
				clearTimeout(timer);
				// A late rejection overwrote nothing and the
				// timeout already reported failure; running the
				// fallback long after the click would steal
				// focus for a copy the customer may no longer
				// want. An in-time rejection still falls back.
				if (!timedOut) {
					fallbackCopy(text, button, sequence);
				}
				resolve();
			});
		});
	}

	function copyText(text, button) {
		var sequence = ++copySequence;
		if (!text) {
			// Record the empty click as the latest intent (a
			// sentinel with no text) so a hung earlier write
			// landing late does not get "repaired" over it and
			// queued earlier writes stay superseded. The repair
			// path checks the sentinel and never emits
			// writeText(''), which would erase the clipboard.
			latestCopy = { sequence: sequence, text: '', button: button, repairs: 0 };
			copyFailed(button, sequence);
			return;
		}
		latestCopy = { sequence: sequence, text: text, button: button, repairs: 0 };
		if (typeof navigator !== 'undefined' && navigator.clipboard && typeof navigator.clipboard.writeText === 'function') {
			enqueueCopyWrite(function () {
				return emitCopyWrite(text, button, sequence);
			});
		} else {
			fallbackCopy(text, button, sequence);
		}
	}

	// Bound buttons tracked by identity, not by attribute: cloneNode()
	// copies attributes but not listeners, so an attribute guard would
	// leave a cloned button looking bound while its click does nothing.
	// A JS property fallback covers browsers without WeakSet (clones do
	// not inherit expando properties either).
	var boundButtons = typeof WeakSet === 'function' ? new WeakSet() : null;

	function isCopyBound(button) {
		return boundButtons ? boundButtons.has(button) : !!button.__usdtpayCopyBound;
	}

	function bindCopy(button) {
		if (isCopyBound(button)) {
			return;
		}
		if (boundButtons) {
			boundButtons.add(button);
		} else {
			button.__usdtpayCopyBound = true;
		}
		button.setAttribute('data-usdtpay-copy-bound', '1');
		// Feedback goes to the separate live region, not the button.
		if (button.getAttribute('aria-live') === 'polite') {
			button.removeAttribute('aria-live');
		}
		ensureLiveRegion();
		button.addEventListener('click', function () {
			copyText(button.getAttribute('data-copy') || '', button);
		});
	}

	// Bounded retry while a QR box exists but the library has not
	// arrived: an optimizer can defer it past window load, after which
	// neither DOMContentLoaded nor load will fire again and the box
	// would stay in QR-FAILED with the library sitting on the page.
	// 20 tries x 500ms; stops as soon as a factory is usable. A library
	// arriving after the bound still renders on the next DOM mutation
	// or an explicit usdtpayPayboxInit().
	var qrRetryTimer = null;
	var qrRetryAttempts = 0;

	function scheduleQrRetry() {
		if (qrRetryTimer || qrRetryAttempts >= 20) {
			return;
		}
		qrRetryAttempts++;
		qrRetryTimer = setTimeout(function () {
			qrRetryTimer = null;
			init();
		}, 500);
	}


	// Payment-window countdown. The server renders the seconds left
	// at render time, so the customer's clock (skew, timezone) can
	// neither expire a payable box early nor keep an expired one
	// inviting payment: elapsed time is measured from page load.
	// At zero the QR/copy/wallet controls in that box are withdrawn
	// and the server's expired text is announced once; a reload
	// lets the server render the real STOP state. The TXID form
	// stays: a payment already sent must still be submittable.
	function startCountdown(section) {
		if (!section || section.__usdtpayCountdownStarted) {
			return;
		}
		var secondsLeft = parseInt(section.getAttribute('data-usdtpay-seconds-left'), 10);
		if (!isFinite(secondsLeft) || secondsLeft < 0) {
			return;
		}
		section.__usdtpayCountdownStarted = true;
		var startedAt = Date.now();
		var label = section.querySelector('.usdtpay-countdown');
		var template = section.getAttribute('data-usdtpay-countdown-text') || 'Time left to pay: %s';
		var expiredText = section.getAttribute('data-usdtpay-expired-text') || '';
		function render() {
			var remaining = secondsLeft - Math.floor((Date.now() - startedAt) / 1000);
			if (remaining > 0) {
				if (label) {
					var hours = Math.floor(remaining / 3600);
					var minutes = Math.floor((remaining % 3600) / 60);
					var seconds = remaining % 60;
					var text = hours > 0
						? hours + 'h ' + minutes + 'm'
						: minutes + 'm ' + (seconds < 10 ? '0' : '') + seconds + 's';
					label.textContent = template.replace('%s', text);
				}
				return false;
			}
			if (label && expiredText) {
				label.setAttribute('role', 'alert');
				label.textContent = expiredText;
			}
			var controls = section.querySelectorAll('.usdtpay-copy, .usdtpay-qr');
			for (var i = 0; i < controls.length; i++) {
				if (controls[i].tagName === 'BUTTON') {
					controls[i].disabled = true;
				} else {
					controls[i].style.display = 'none';
				}
			}
			var links = section.querySelectorAll('a.button');
			for (var j = 0; j < links.length; j++) {
				links[j].removeAttribute('href');
				links[j].setAttribute('aria-disabled', 'true');
				links[j].style.pointerEvents = 'none';
			}
			return true;
		}
		if (render()) {
			return;
		}
		var timer = setInterval(function () {
			if (render()) {
				clearInterval(timer);
			}
		}, 1000);
	}

	var initPassCounter = 0;

	// explicit === true only when called via usdtpayPayboxInit():
	// that pass may re-probe a same-identity rejected factory and
	// retry a same-identity render failure (both bounded above).
	// Observer/DOMContentLoaded/load/retry passes pass nothing, so
	// a permanently broken factory cannot churn per mutation.
	function init(explicit) {
		var forcePass = explicit === true ? ++initPassCounter : 0;
		// Every QR box on the page, not just the first: a theme/widget can
		// legitimately show the payment box more than once. Idempotent:
		// rendered QRs and bound buttons are skipped, failed QRs retry
		// only when the payload or the factory changed. Each box and
		// button is isolated: one that throws (a hostile/broken node,
		// a setAttribute that blows up) must not abort init() and
		// leave every other box blank and every copy button unbound.
		var qrBoxes = document.querySelectorAll('.usdtpay-qr');
		var copyButtons = document.querySelectorAll('.usdtpay-copy');
		var countdownBoxes = document.querySelectorAll('.usdtpay-box[data-usdtpay-seconds-left]');
		for (var c = 0; c < countdownBoxes.length; c++) {
			try {
				startCountdown(countdownBoxes[c]);
			} catch (e) {
				// A broken countdown must not block QR/copy init.
			}
		}
		var i;
		for (i = 0; i < qrBoxes.length; i++) {
			try {
				renderQr(qrBoxes[i], forcePass);
			} catch (e) {
				if (window.console && typeof window.console.error === 'function') {
					window.console.error('[Zorvanx Payment Gateway for USDT] QR box init failed: ' + (e && e.message ? e.message : String(e)));
				}
			}
		}
		for (i = 0; i < copyButtons.length; i++) {
			try {
				bindCopy(copyButtons[i]);
			} catch (e) {
				if (window.console && typeof window.console.error === 'function') {
					window.console.error('[Zorvanx Payment Gateway for USDT] copy button init failed: ' + (e && e.message ? e.message : String(e)));
				}
			}
		}
		// The live region must exist before the first click to announce
		// reliably, even if binding happened before <body> existed.
		if (copyButtons.length) {
			try {
				ensureLiveRegion();
			} catch (e) {
				// Feedback still shows on the button itself.
			}
		}
		if (qrBoxes.length) {
			if (getQrFactory(forcePass)) {
				qrRetryAttempts = 0;
			} else {
				scheduleQrRetry();
			}
		}
	}

	// Boxes inserted after init (AJAX order-pay refresh, lazy widget,
	// cloned node) must render and bind too. The observer only reacts
	// to nodes that are/contain a payment box or to a payload change,
	// so our own SVG/text/live-region writes cannot retrigger it.
	var initQueued = false;

	function queueInit() {
		if (initQueued) {
			return;
		}
		initQueued = true;
		var run = function () {
			initQueued = false;
			try {
				init();
			} catch (e) {
				if (window.console && typeof window.console.error === 'function') {
					window.console.error('[Zorvanx Payment Gateway for USDT] payment box init failed: ' + (e && e.message ? e.message : String(e)));
				}
			}
		};
		if (typeof queueMicrotask === 'function') {
			queueMicrotask(run);
		} else {
			setTimeout(run, 0);
		}
	}

	function hasClass(node, name) {
		if (!node || node.nodeType !== 1) {
			return false;
		}
		if (node.classList && typeof node.classList.contains === 'function') {
			return node.classList.contains(name);
		}
		return (' ' + (node.className || '') + ' ').indexOf(' ' + name + ' ') !== -1;
	}

	function isOrContainsPaybox(node) {
		if (!node || node.nodeType !== 1) {
			return false;
		}
		if (hasClass(node, 'usdtpay-qr') || hasClass(node, 'usdtpay-copy')) {
			return true;
		}
		// Leaf shortcut: a node with no element children cannot contain
		// a payment box, so the common case (flat nodes added by chat/
		// animation widgets all page-life long) costs no querySelector.
		if ('firstElementChild' in node && !node.firstElementChild) {
			return false;
		}
		return typeof node.querySelector === 'function' &&
			!!node.querySelector('.usdtpay-qr, .usdtpay-copy');
	}

	if (typeof MutationObserver === 'function' && document.documentElement) {
		var observer = new MutationObserver(function (mutations) {
			for (var i = 0; i < mutations.length; i++) {
				var mutation = mutations[i];
				if (mutation.type === 'attributes') {
					// data-payload change on a QR box, or a bare node
					// gaining the usdtpay-qr/usdtpay-copy class late
					// (attributeFilter includes class for exactly
					// this). Bounded cost: a mutation on a box that
					// is already settled for its current payload
					// (or a button already bound) does not enqueue
					// a full-document init scan — themes toggle
					// classes constantly, and each one used to cost
					// a scan. A data-payload change is distinguished
					// by attributeName and is never skipped when it
					// makes the box unsettled.
					var target = mutation.target;
					var isQr = hasClass(target, 'usdtpay-qr');
					var isCopy = hasClass(target, 'usdtpay-copy');
					if (!isQr && !isCopy) {
						continue;
					}
					if (mutation.attributeName === 'data-payload') {
						if (isQr && !isQrSettled(target)) {
							queueInit();
							return;
						}
						continue;
					}
					if ((isQr && !isQrSettled(target)) || (isCopy && !isCopyBound(target))) {
						queueInit();
						return;
					}
					continue;
				}
				// A QR box emptied by a theme/widget (children removed,
				// payload and done-mark untouched) must re-render.
				// Our own writes also land here, but a settled box
				// (its rendered SVG, or the exact failure text) is
				// skipped without a scan, so this cannot loop.
				if (hasClass(mutation.target, 'usdtpay-qr') && mutation.removedNodes && mutation.removedNodes.length &&
						!isQrSettled(mutation.target)) {
					queueInit();
					return;
				}
				var added = mutation.addedNodes || [];
				for (var j = 0; j < added.length; j++) {
					if (isOrContainsPaybox(added[j])) {
						queueInit();
						return;
					}
				}
			}
		});
		observer.observe(document.documentElement, {
			childList: true,
			subtree: true,
			attributes: true,
			attributeFilter: ['data-payload', 'class']
		});
	}

	// Explicit re-init for themes that swap the box in without a DOM
	// mutation we can see (or after loading the QR library late).
	// This is the one pass allowed to re-probe/retry a
	// same-identity factory repaired in place.
	function explicitInit() {
		init(true);
	}
	payboxGuard.init = explicitInit;
	window.usdtpayPayboxInit = explicitInit;

	// An optimizer may defer/move this script past DOMContentLoaded; a
	// listener registered after the event would never fire and there
	// would be no QR and no copy buttons, with no visible error. The
	// load listener also retries boxes that failed only because an
	// async QR library had not arrived yet at DOMContentLoaded.
	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
	if (document.readyState !== 'complete' && typeof window.addEventListener === 'function') {
		window.addEventListener('load', init);
	}
})();
