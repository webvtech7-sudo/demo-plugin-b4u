/*
 * Build4U Zoho Leads — admin settings helpers:
 * module presets, Zoho field fetcher, connection tester, grant exchanger,
 * shortcode copy. All AJAX calls are nonce + capability checked server-side
 * and only ever receive generic status text (never credentials).
 */
(function () {
	'use strict';

	var cfg = window.b4lzAdmin || {};
	var i18n = cfg.i18n || {};

	function setStatus(el, message, isError) {
		if (!el) {
			return;
		}
		el.textContent = message || '';
		el.classList.toggle('is-error', !!isError);
		el.classList.toggle('is-success', !isError && !!message);
	}

	function postAdmin(action, data) {
		var body = new FormData();
		body.append('action', action);
		body.append('nonce', cfg.nonce || '');
		Object.keys(data || {}).forEach(function (key) {
			body.append(key, data[key]);
		});
		return fetch(cfg.ajaxUrl, {
			method: 'POST',
			body: body,
			credentials: 'same-origin'
		}).then(function (response) {
			return response.json();
		}).then(function (payload) {
			if (payload && payload.success) {
				return payload.data || {};
			}
			var message = (payload && payload.data && payload.data.message) || 'Request failed.';
			var err = new Error(message);
			err.b4lzMessage = message;
			throw err;
		});
	}

	/* ---- Copy shortcode ---- */
	function initCopyButtons() {
		var buttons = document.querySelectorAll('.b4lz-copy-btn');
		Array.prototype.forEach.call(buttons, function (button) {
			button.addEventListener('click', function () {
				var text = button.getAttribute('data-copy-text') || '';
				var status = button.parentElement ? button.parentElement.querySelector('.b4lz-copy-status') : null;
				function done(ok) {
					if (status) {
						status.textContent = ok ? 'Copied: ' + text : text;
					}
				}
				if (navigator.clipboard && navigator.clipboard.writeText) {
					navigator.clipboard.writeText(text).then(function () { done(true); }).catch(function () { done(false); });
				} else {
					var temp = document.createElement('textarea');
					temp.value = text;
					document.body.appendChild(temp);
					temp.select();
					var ok = false;
					try { ok = document.execCommand('copy'); } catch (e) { ok = false; }
					document.body.removeChild(temp);
					done(ok);
				}
			});
		});
	}

	/* ---- Module presets + Zoho field suggestions require settings page ---- */
	var PRESETS = {
		Leads: {
			map_first_name: 'First_Name', map_last_name: 'Last_Name', map_phone: 'Phone',
			map_email: 'Email', map_company: 'Company', map_services: '',
			map_requirements: 'Description', map_source_url: ''
		},
		Contacts: {
			map_first_name: 'First_Name', map_last_name: 'Last_Name', map_phone: 'Phone',
			map_email: 'Email', map_company: '', map_services: '',
			map_requirements: 'Description', map_source_url: ''
		},
		Accounts: {
			map_first_name: '', map_last_name: 'Account_Name', map_phone: 'Phone',
			map_email: 'Email', map_company: '', map_services: '',
			map_requirements: 'Description', map_source_url: ''
		},
		Deals: {
			map_first_name: '', map_last_name: 'Deal_Name', map_phone: '',
			map_email: 'Email', map_company: '', map_services: '',
			map_requirements: 'Description', map_source_url: ''
		},
		Custom: {
			map_first_name: '', map_last_name: '', map_phone: '',
			map_email: '', map_company: '', map_services: '',
			map_requirements: '', map_source_url: ''
		}
	};

	function moduleSelect() {
		return document.getElementById('b4lz-zoho_module');
	}

	function currentModule() {
		var select = moduleSelect();
		if (!select) {
			return '';
		}
		if (select.value === 'Custom') {
			var custom = document.querySelector('[name="b4lz_settings[zoho_custom_module]"]');
			var value = custom ? custom.value.trim() : '';
			return value || 'Custom';
		}
		return select.value;
	}

	function applyPreset(moduleName, announceEl) {
		var preset = PRESETS[moduleName];
		if (!preset) {
			return;
		}
		Object.keys(preset).forEach(function (key) {
			var input = document.querySelector('[name="b4lz_settings[' + key + ']"]');
			if (input) {
				input.value = preset[key];
			}
		});
		if (announceEl) {
			setStatus(announceEl, i18n.presetNote || 'Mapping preset loaded.', false);
		}
	}

	function toggleCustomModuleRow() {
		var select = moduleSelect();
		var row = document.getElementById('b4lz-custom-module-row');
		if (select && row) {
			row.hidden = select.value !== 'Custom';
		}
	}

	function initModuleTools() {
		var select = moduleSelect();
		if (!select) {
			return;
		}
		toggleCustomModuleRow();
		select.addEventListener('change', function () {
			toggleCustomModuleRow();
			applyPreset(select.value, document.getElementById('b4lz-fetch-status'));
		});

		var fetchBtn = document.getElementById('b4lz-fetch-fields-btn');
		var fetchStatus = document.getElementById('b4lz-fetch-status');
		if (fetchBtn) {
			fetchBtn.addEventListener('click', function () {
				fetchBtn.disabled = true;
				setStatus(fetchStatus, i18n.fetching || 'Fetching fields…', false);
				postAdmin('b4lz_fetch_fields', { module: currentModule() }).then(function (data) {
					var list = document.getElementById('b4lz-field-list');
					if (list && data.fields) {
						list.innerHTML = '';
						data.fields.forEach(function (field) {
							var option = document.createElement('option');
							option.value = field.api_name;
							option.textContent = field.api_name + ' — ' + field.label + (field.mandatory ? ' (mandatory)' : '');
							option.label = field.label;
							list.appendChild(option);
						});
					}
					setStatus(fetchStatus, data.message || 'Fields loaded.', false);
				}).catch(function (err) {
					setStatus(fetchStatus, err.b4lzMessage || err.message, true);
				}).then(function () {
					fetchBtn.disabled = false;
				});
			});
		}
	}

	function initTestAndExchange() {
		var testBtn = document.getElementById('b4lz-test-btn');
		var testStatus = document.getElementById('b4lz-test-status');
		if (testBtn) {
			testBtn.addEventListener('click', function () {
				testBtn.disabled = true;
				setStatus(testStatus, i18n.testing || 'Testing…', false);
				postAdmin('b4lz_test_zoho', {}).then(function (data) {
					setStatus(testStatus, data.message || 'Connected.', false);
				}).catch(function (err) {
					setStatus(testStatus, err.b4lzMessage || err.message, true);
				}).then(function () {
					testBtn.disabled = false;
				});
			});
		}

		var exchangeBtn = document.getElementById('b4lz-exchange-btn');
		var exchangeStatus = document.getElementById('b4lz-exchange-status');
		if (exchangeBtn) {
			exchangeBtn.addEventListener('click', function () {
				var codeInput = document.getElementById('b4lz-grant-code');
				var redirectInput = document.getElementById('b4lz-redirect-row');
				var code = codeInput ? codeInput.value.trim() : '';
				var redirect = redirectInput ? redirectInput.value.trim() : '';
				if (!code) {
					setStatus(exchangeStatus, 'Paste the grant code generated in Zoho first.', true);
					return;
				}
				exchangeBtn.disabled = true;
				setStatus(exchangeStatus, i18n.exchanging || 'Exchanging…', false);
				postAdmin('b4lz_exchange_grant', { grant_code: code, redirect_uri: redirect }).then(function (data) {
					setStatus(exchangeStatus, data.message || 'Refresh Token saved.', false);
					if (codeInput) {
						codeInput.value = '';
					}
				}).catch(function (err) {
					setStatus(exchangeStatus, err.b4lzMessage || err.message, true);
				}).then(function () {
					exchangeBtn.disabled = false;
				});
			});
		}
	}

	function init() {
		initCopyButtons();
		initModuleTools();
		initTestAndExchange();
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
