/*
 * Build4U Zoho Leads — frontend form behaviour.
 * Progressive enhancement: without JavaScript the form still submits
 * to admin-post.php and redirects back with a status message.
 */
(function () {
	'use strict';

	var localized = window.b4lzForm || {};
	var i18n = localized.i18n || {};
	var sendingText = i18n.sending || 'Sending…';
	var genericError = i18n.genericError || 'Something went wrong. Please try again.';
	var networkError = i18n.networkError || 'We could not send your enquiry. Please try again.';

	function showStatus(wrap, message, isError) {
		var status = wrap.querySelector('.bzldf-status');
		if (!status) {
			return;
		}
		status.textContent = message;
		status.hidden = false;
		status.classList.toggle('bzldf-is-error', !!isError);
		status.classList.toggle('bzldf-is-success', !isError);
	}

	function clearFieldErrors(form) {
		var errors = form.querySelectorAll('.bzldf-field-error');
		Array.prototype.forEach.call(errors, function (el) {
			el.textContent = '';
			el.hidden = true;
		});
		var invalid = form.querySelectorAll('[aria-invalid="true"]');
		Array.prototype.forEach.call(invalid, function (el) {
			el.removeAttribute('aria-invalid');
		});
		var services = form.querySelector('.b4lzsvc-wrap');
		if (services) {
			services.classList.remove('b4lzsvc-is-invalid');
		}
	}

	function showFieldErrors(form, errors) {
		if (!errors || typeof errors !== 'object') {
			return;
		}
		Object.keys(errors).forEach(function (key) {
			var el = form.querySelector('[data-error-for="' + key + '"]');
			if (el) {
				el.textContent = errors[key];
				el.hidden = false;
			}
			var input = form.querySelector('[name="b4lz_' + key + '"], [name="b4lz_' + key + '[]"]');
			if (input) {
				input.setAttribute('aria-invalid', 'true');
			}
			if (key === 'services') {
				var servicesErrors = form.querySelector('.b4lzsvc-wrap');
				if (servicesErrors) {
					servicesErrors.classList.add('b4lzsvc-is-invalid');
				}
			}
		});
	}

	/* Sync premium service cards: selected style, live counter, wrapper state. */
	function setServiceStates(form) {
		var options = form.querySelectorAll('.b4lzsvc-option');
		var checkedCount = 0;
		Array.prototype.forEach.call(options, function (option) {
			var input = option.querySelector('input[type="checkbox"]');
			if (input) {
				option.classList.toggle('b4lzsvc-is-selected', input.checked);
				if (input.checked) {
					checkedCount++;
				}
			}
		});
		var wrapper = form.querySelector('.b4lzsvc-wrap');
		if (wrapper) {
			wrapper.classList.toggle('b4lzsvc-has-selection', checkedCount > 0);
			if (checkedCount > 0) {
				wrapper.classList.remove('b4lzsvc-is-invalid');
			}
		}
		var counter = form.querySelector('[data-b4lzsvc-count]');
		if (counter) {
			counter.textContent = checkedCount + ' selected';
		}
		return checkedCount;
	}

	function resetRecaptcha(form) {
		if (window.grecaptcha && typeof window.grecaptcha.reset === 'function') {
			try {
				window.grecaptcha.reset();
			} catch (e) { /* widget may live in another frame; ignore */ }
		}
		var token = form.querySelector('[name="g-recaptcha-response"]');
		if (token && token.type === 'hidden') {
			token.value = '';
		}
	}

	function getV3Token(form) {
		var sitekey = form.getAttribute('data-bzldf-sitekey') || '';
		if (!sitekey || !window.grecaptcha || typeof window.grecaptcha.execute !== 'function') {
			return Promise.reject(new Error('recaptcha-not-ready'));
		}
		return window.grecaptcha.execute(sitekey, { action: 'b4lz_lead' }).then(function (token) {
			var hidden = form.querySelector('[name="g-recaptcha-response"]');
			if (hidden) {
				hidden.value = token;
			}
			return token;
		});
	}

	function handleForm(form) {
		var wrap = form.closest('.bzldf-wrap') || form;
		var button = form.querySelector('.bzldf-btn[type="submit"], button[type="submit"]');
		var buttonLabel = button ? button.querySelector('.bzldf-btn-label') : null;
		var originalLabel = buttonLabel ? buttonLabel.textContent : '';

		// Premium service cards: keep selected style + counter in sync (CSS :has()
		// also covers the visual state natively). "Not Sure Yet" is exclusive.
		var serviceInputs = form.querySelectorAll('.b4lzsvc-wrap input[type="checkbox"]');
		Array.prototype.forEach.call(serviceInputs, function (input) {
			input.addEventListener('change', function () {
				if (input.checked) {
					Array.prototype.forEach.call(serviceInputs, function (other) {
						if (other !== input && (input.value === 'Not Sure Yet' || other.value === 'Not Sure Yet')) {
							other.checked = false;
						}
					});
				}
				setServiceStates(form);
			});
		});
		setServiceStates(form);

		// Clear a field error as soon as the visitor edits that field.
		form.addEventListener('input', function (event) {
			var target = event.target;
			if (target && target.name) {
				var key = target.name.replace(/^b4lz_/, '').replace(/\[\]$/, '');
				var el = form.querySelector('[data-error-for="' + key + '"]');
				if (el) {
					el.textContent = '';
					el.hidden = true;
				}
				if (target.removeAttribute) {
					target.removeAttribute('aria-invalid');
				}
			}
		});

		form.addEventListener('submit', function (event) {
			event.preventDefault();
			if (button && button.disabled) {
				return;
			}
			clearFieldErrors(form);

			var submit = function () {
				var data = new FormData(form);
				if (button) {
					button.disabled = true;
					button.setAttribute('aria-busy', 'true');
				}
				if (buttonLabel) {
					buttonLabel.textContent = sendingText;
				}
				var controller = ('AbortController' in window) ? new AbortController() : null;
				var timer = controller ? setTimeout(function () { controller.abort(); }, 30000) : null;

				fetch(localized.ajaxUrl, {
					method: 'POST',
					body: data,
					credentials: 'same-origin',
					signal: controller ? controller.signal : undefined
				}).then(function (response) {
					return response.json().then(function (payload) {
						return { ok: response.ok, payload: payload };
					}).catch(function () {
						return { ok: false, payload: null };
					});
				}).then(function (result) {
					if (timer) {
						clearTimeout(timer);
					}
					var dataObj = result.payload && result.payload.data ? result.payload.data : {};
					var message = dataObj.message || (result.ok ? '' : genericError);
					if (result.payload && result.payload.success) {
						showStatus(wrap, message, false);
						form.reset();
						setServiceStates(form);
						resetRecaptcha(form);
						if (button) {
							button.scrollIntoView({ behavior: 'smooth', block: 'center' });
						}
					} else {
						showFieldErrors(form, dataObj.errors || {});
						showStatus(wrap, message || genericError, true);
						resetRecaptcha(form);
					}
				}).catch(function () {
					if (timer) {
						clearTimeout(timer);
					}
					showStatus(wrap, networkError, true);
				}).then(function () {
					if (button) {
						button.disabled = false;
						button.removeAttribute('aria-busy');
					}
					if (buttonLabel) {
						buttonLabel.textContent = originalLabel;
					}
				});
			};

			if (form.getAttribute('data-bzldf-captcha-version') === 'v3') {
				getV3Token(form).then(submit).catch(function () {
					showStatus(wrap, genericError, true);
				});
			} else {
				submit();
			}
		});
	}

	function init() {
		var forms = document.querySelectorAll('.bzldf-form');
		Array.prototype.forEach.call(forms, function (form) {
			handleForm(form);
		});
	}

	if (document.readyState === 'loading') {
		document.addEventListener('DOMContentLoaded', init);
	} else {
		init();
	}
})();
