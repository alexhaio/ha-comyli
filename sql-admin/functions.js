var COMYLI = COMYLI || {};
COMYLI.isReady = true;

(function (window, document, $) {
	'use strict';

	var LAST_CHANGED_COLS = ['lastChanged', 'lstChanged', 'letzte_aenderung'];
	var LAST_CHANGED_INPUT_SELECTOR = LAST_CHANGED_COLS.map(function (c) { return 'input[name="' + c + '"]'; }).join(', ');

	function escapeHtml(str) {
		if (str === null || str === undefined) return '';
		return String(str)
			.replace(/&/g, '&amp;')
			.replace(/</g, '&lt;')
			.replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;')
			.replace(/'/g, '&#039;');
	}

	function base64url_encode(data) {
		return window.btoa(data)
			.replace(/\+/g, '-')
			.replace(/\//g, '_')
			.replace(/=+$/gm, '');
	}

	function base64url_decode(data) {
		var padLen = (4 - (data.length % 4)) % 4;
		return window.atob(
			data.replace(/_/g, '/')
				.replace(/-/g, '+')
				.padEnd(data.length + padLen, '=')
		);
	}

	function _get(reqKey) {
		var uri = window.location.href.split('?');
		if (uri.length <= 1) return undefined;
		var vars = uri[1].split('&');
		var query_string = {};
		for (var i = 0; i < vars.length; i++) {
			if (!vars[i]) continue;
			var pair = vars[i].split('=');
			var key = decodeURIComponent(pair[0] || '');
			var rawVal = pair.length > 1 ? pair.slice(1).join('=') : '';
			var value = decodeURIComponent(rawVal);
			if (typeof query_string[key] === 'undefined') {
				query_string[key] = value;
			} else if (typeof query_string[key] === 'string') {
				query_string[key] = [query_string[key], value];
			} else {
				query_string[key].push(value);
			}
		}
		return query_string[base64url_encode(reqKey)];
	}

	function getScriptAddr() {
		return window.location.protocol + '//' + window.location.host + window.location.pathname;
	}

	function getActiveTableParam(el) {
		var tableEl = null;
		if (el && typeof el.closest === 'function') {
			if (el.classList && el.classList.contains('comyli')) {
				tableEl = el;
			} else {
				tableEl = el.closest('.table.select.comyli');
				if (!tableEl) {
					var layout = el.closest('.comyli-layout');
					if (layout) tableEl = layout.querySelector('.table.select.comyli');
				}
			}
		}
		if (tableEl && tableEl.dataset && tableEl.dataset.activeTable) {
			return base64url_encode(tableEl.dataset.activeTable);
		}
		var tbl = _get('table');
		return (tbl !== undefined && tbl !== 'undefined') ? tbl : undefined;
	}

	function buildMergedFormUrl(formEl) {
		var params = new URLSearchParams(window.location.search);
		var candidates = Array.prototype.slice.call(formEl.querySelectorAll('input, select, textarea'));
		if (formEl.id) {
			var selector = '[form="' + (typeof CSS !== 'undefined' && typeof CSS.escape === 'function' ? CSS.escape(formEl.id) : formEl.id.replace(/"/g, '\\"')) + '"]';
			candidates = candidates.concat(Array.prototype.slice.call(document.querySelectorAll(selector)));
		}
		var managedNames = new Set();
		candidates.forEach(function (ctrl) {
			if (ctrl.name) {
				managedNames.add(ctrl.name);
			}
		});
		managedNames.forEach(function (name) {
			params.delete(name);
		});
		$.each($(formEl).serializeArray(), function (_, field) {
			params.append(field.name, field.value);
		});
		var qs = params.toString();
		return qs ? ('?' + qs) : window.location.pathname;
	}

	function getComyliEnv(el) {
		if (el && typeof el.closest === 'function') {
			var layout = el.closest('.comyli-layout');
			if (layout) {
				if (layout._comyliEnvParsed) {
					return layout._comyliEnvParsed;
				}
				if (layout.dataset && layout.dataset.comyliEnv) {
					try {
						layout._comyliEnvParsed = JSON.parse(layout.dataset.comyliEnv);
						return layout._comyliEnvParsed;
					} catch (e) {}
				}
			}
		}
		return typeof window.COMYLI_ENV !== 'undefined' ? window.COMYLI_ENV : null;
	}

	function findFormFieldByName(form, name, preferNonHidden) {
		if (!form || !form.elements) return null;
		var fallback = null;
		for (var i = 0; i < form.elements.length; i++) {
			var el = form.elements[i];
			if (el.name === name) {
				if (!preferNonHidden || el.type !== 'hidden') {
					return el;
				}
				if (!fallback) fallback = el;
			}
		}
		return fallback;
	}

	function submitFilterForm(form) {
		if (!form) return;
		if ($ && typeof $ === 'function') {
			$(form).trigger('submit');
		} else {
			form.dispatchEvent(new Event('submit', { bubbles: true, cancelable: true }));
		}
	}

	function parseJsonTextResponse(text) {
		if (typeof text === 'string' && text.startsWith('"') && text.endsWith('"')) {
			try { return JSON.parse(text); } catch (e) {}
		}
		return text;
	}

	function toast(text, timeoutMs) {
		timeoutMs = timeoutMs || 3000;
		var container = document.getElementById('toast-container');
		if (!container) {
			container = document.createElement('div');
			container.id = 'toast-container';
			document.body.appendChild(container);
		}

		var t = document.createElement('div');
		t.className = 'toast';
		t.innerHTML = text;
		container.appendChild(t);

		var closeToast = function () {
			t.classList.add('closing');
			setTimeout(function () {
				if (t.parentElement) t.remove();
			}, 300);
		};

		var tTimeout = setTimeout(closeToast, timeoutMs);

		t.addEventListener('mouseenter', function () {
			clearTimeout(tTimeout);
		});
		t.addEventListener('mouseleave', function () {
			tTimeout = setTimeout(closeToast, timeoutMs);
		});

		return {
			close: closeToast,
			element: t
		};
	}

	function isValidForm(form) {
		if (!form || !form.elements) return true;
		for (var i = 0; i < form.elements.length; i++) {
			var e = form.elements[i];
			var isStrict = (e.dataset && e.dataset.strict === 'true') ||
				(e.list && e.list.dataset && e.list.dataset.strict === 'true');

			if (e.list != null && isStrict && e.list.id.substring(0, 8) !== 'optional') {
				var proof = false;
				for (var j = 0; j < e.list.options.length; j++) {
					if (e.list.options[j].value === e.value || e.value === '') {
						proof = true;
						break;
					}
				}
				if (!proof) {
					toast('"' + escapeHtml(e.value) + '" ist kein Wert aus der vorgegebenen Liste.');
					return false;
				}
			}

			var td = typeof e.closest === 'function' ? e.closest('.td') : null;
			var isVisuallyHidden = td && window.getComputedStyle(td).display === 'none';
			var hiddenHint = isVisuallyHidden ? ' (aktuell ausgeblendet &ndash; &uuml;ber &bdquo;Spalten&ldquo; einblenden)' : '';

			var colLabel = e.name || (e.dataset && e.dataset.label) || '';
			if ((e.tagName === 'INPUT' || e.tagName === 'TEXTAREA') && e.required && e.value === '') {
				toast('Spalte "' + escapeHtml(colLabel) + '" muss gef&uuml;llt sein.' + hiddenHint);
				return false;
			}
			if (e.tagName === 'SELECT' && e.required) {
				var selVal = (e.selectedIndex >= 0 && e.options[e.selectedIndex]) ? e.options[e.selectedIndex].value : '';
				if (selVal === '') {
					toast('Spalte "' + escapeHtml(colLabel) + '" muss gef&uuml;llt sein.' + hiddenHint);
					return false;
				}
			}

			if (e.validity && !e.validity.valid) {
				toast('Spalte "' + escapeHtml(colLabel) + '" entspricht nicht dem vorgegebenen Format: ' + escapeHtml(e.pattern || '') + hiddenHint);
				return false;
			}
		}
		return true;
	}

	function ajaxLoad(form) {
		if (!form || !form.elements) return;
		for (var i = 0; i < form.elements.length; i++) {
			var e = form.elements[i];
			if (e.name && e.name.substr(0, 4) === 'prim') {
				var primNew = findFormFieldByName(form, e.name.substr(4), true);
				if (!primNew) continue;
				if (primNew.type === 'checkbox') {
					e.value = primNew.checked ? (primNew.value || '1') : '0';
				} else if (primNew.tagName === 'INPUT' || primNew.tagName === 'TEXTAREA') {
					e.value = primNew.value;
				} else if (primNew.tagName === 'SELECT' && primNew.selectedIndex >= 0 && primNew.options[primNew.selectedIndex]) {
					e.value = primNew.options[primNew.selectedIndex].value;
				}
			}
		}
	}

	function extractFileName(e) {
		var fullPath = e.value;
		if (!fullPath) return;
		var startIndex = (fullPath.indexOf('\\') >= 0 ? fullPath.lastIndexOf('\\') : fullPath.lastIndexOf('/'));
		var filename = fullPath.substring(startIndex);
		if (filename.indexOf('\\') === 0 || filename.indexOf('/') === 0) {
			filename = filename.substring(1);
		}
		var form = e.form || (typeof e.closest === 'function' ? e.closest('form') : null);
		var nameField = form ? findFormFieldByName(form, e.name + '_name') : null;
		if (nameField) nameField.value = filename;
	}

	function _doAjaxSend(form) {
		form.isSaving = true;
		form.needsSave = false;

		var xhttp = new XMLHttpRequest();
		xhttp.onreadystatechange = function () {
			if (this.readyState === 4 && this.status === 200) {
				var response = String(parseJsonTextResponse(this.responseText) || '');
				var tsParts = response.split('|TS|');
				toast(escapeHtml(tsParts[0]));
				if (tsParts.length > 1 && tsParts[1]) {
					var inputs = form.querySelectorAll(LAST_CHANGED_INPUT_SELECTOR);
					inputs.forEach(function (inp) {
						inp.value = tsParts[1].trim();
					});
				}
				ajaxLoad(form);
				form.isSaving = false;
				if (form.needsSave) {
					_doAjaxSend(form);
				}
			} else if (this.readyState === 4) {
				var errText = parseJsonTextResponse(this.responseText);
				toast('Fehler: ' + escapeHtml(errText));
				form.isSaving = false;
			}
		};

		var env = getComyliEnv(form);
		var tbl = getActiveTableParam(form);
		var tblParam = (tbl !== undefined && tbl !== 'undefined') ? '&' + base64url_encode('table') + '=' + tbl : '';
		var dbgParam = _get('debug');
		var uriStr = '' + getScriptAddr() + '?' + base64url_encode('noInterface') + '=1&' + base64url_encode('debug') + '=' + (dbgParam || '') + tblParam;

		if (isValidForm(form)) {
			var formData = new FormData(form);
			if (env && env.restUrl) {
				var urlObj = new URL(env.restUrl + 'save', window.location.origin);
				if (env.postId) urlObj.searchParams.set('comyli_id', env.postId);
				if (env.ctx) urlObj.searchParams.set('comyli_ctx', env.ctx);
				if (tbl !== undefined && tbl !== 'undefined') {
					urlObj.searchParams.set(base64url_encode('table'), tbl);
				}
				uriStr = urlObj.toString();
			}
			formData.append('TA_btnSubmit', '[S]');
			xhttp.open('POST', uriStr, true);
			if (env && env.nonce) xhttp.setRequestHeader('X-WP-Nonce', env.nonce);
			xhttp.send(formData);
		} else {
			form.isSaving = false;
		}
	}

	function ajaxSend(e) {
		if (e && e.isTrusted === false && (!e.detail || !e.detail.userAction)) {
			return;
		}
		var form = (e && e.target) ? (e.target.form || (typeof e.target.closest === 'function' ? e.target.closest('form') : null)) : null;
		if (!form && e && e.tagName === 'FORM') form = e;
		if (!form) return;
		if (typeof COMYLI !== 'undefined' && typeof COMYLI.triggerActiveSync === 'function') {
			COMYLI.triggerActiveSync(typeof form.closest === 'function' ? form.closest('.table.select.comyli') : null);
		}
		if (form.isSaving) {
			form.needsSave = true;
			return;
		}
		_doAjaxSend(form);
	}

	function activateAjaxSend(e) {
		if (typeof COMYLI !== 'undefined' && typeof COMYLI.triggerActiveSync === 'function') {
			var container = (e && e.target && typeof e.target.closest === 'function') ? e.target.closest('.table.select.comyli') : null;
			COMYLI.triggerActiveSync(container);
		}
	}

	function addAjaxTo(elements) {
		for (var i = 0; i < elements.length; i++) {
			var form = elements[i];
			for (var j = 0; j < form.elements.length; j++) {
				var input = form.elements[j];
				if (input.classList && input.classList.contains('comyli-bulk-check')) {
					continue;
				}
				if (!input._hasComyliListener) {
					input._hasComyliListener = true;
					input.addEventListener('change', ajaxSend);
					input.addEventListener('input', activateAjaxSend, true);
				}
			}
		}
	}

	function updateBulkDelBtn(tableEl) {
		if (!tableEl) return;
		var rowChecks = tableEl.querySelectorAll('.comyli-bulk-check');
		var bulkDelBtn = tableEl.querySelector('.comyli-bulk-delete-btn');
		var anyChecked = Array.from(rowChecks).some(function (cb) { return cb.checked; });
		if (bulkDelBtn) bulkDelBtn.style.display = anyChecked ? 'inline-block' : 'none';
	}

	function colsInit(container) {
		var scope = container || document;
		var colnames = scope.getElementsByClassName('colnames');
		for (var i = 0; i < colnames.length; i++) {
			var parentWidth = colnames[i].parentElement ? colnames[i].parentElement.getBoundingClientRect().width : 0;
			if (parentWidth > 10) {
				colnames[i].style.minWidth = (parentWidth - 10) + 'px';
			}
		}
	}

	function scrollHandler() {
		// Header cells no longer rely on JS left-offset adjustments
	}

	function addResizableHandle(column) {
		if (!column || column.querySelector('.column-resize-handle')) return;
		var handle = document.createElement('div');
		handle.classList.add('column-resize-handle');
		column.appendChild(handle);

		var currentColumn = null;
		var startX = 0;
		var initialWidth = 0;

		var onDrag = function (e) {
			if (!currentColumn) return;
			var diffX = e.clientX - startX;
			var newWidth = initialWidth + diffX;
			if (newWidth > 50) {
				var colTitle = currentColumn.querySelector('.colnames');
				if (colTitle) {
					colTitle.style.minWidth = '0px';
				}
				currentColumn.style.minWidth = '0px';
				currentColumn.style.width = newWidth + 'px';
				currentColumn.style.maxWidth = newWidth + 'px';
			}
		};

		var stopResize = function () {
			document.removeEventListener('mousemove', onDrag);
			document.removeEventListener('mouseup', stopResize);
			document.body.style.userSelect = '';
			document.body.style.cursor = '';
			currentColumn = null;
		};

		handle.addEventListener('mousedown', function (e) {
			e.stopPropagation();
			currentColumn = column;
			startX = e.clientX;
			initialWidth = currentColumn.offsetWidth;
			document.body.style.userSelect = 'none';
			document.body.style.cursor = 'col-resize';
			document.addEventListener('mousemove', onDrag);
			document.addEventListener('mouseup', stopResize);
		});
	}

	COMYLI.filter = {
		cleanFilter: function (scopeEl) {
			var root = scopeEl || document;
			var elements = root.querySelectorAll('.filter:not([type="submit"])');
			for (var i = 0; i < elements.length; i++) {
				elements[i].value = '';
			}
			var searchInput = root.querySelector('.volltextsuche input');
			if (searchInput) {
				searchInput.value = '';
			}
		},

		switchBool: function (e) {
			if (!$) return;
			var a = $(e);
			var input = a.prev('input');
			var inputName = base64url_decode(input.attr('name'));

			if (a.text() === 'or') {
				a.text('and');
				inputName = inputName.substr(0, 5) + 'A' + inputName.substr(6);
			} else {
				a.text('or');
				inputName = inputName.substr(0, 5) + 'O' + inputName.substr(6);
			}
			input.attr('name', base64url_encode(inputName));
		}
	};

	COMYLI.initCodeEditors = function (root) {
		var scope = root || document;
		if (typeof CodeJar === 'undefined' || typeof Prism === 'undefined') return;
		scope.querySelectorAll('textarea.sql-editor').forEach(function (textarea) {
			if (textarea.dataset.codejarInit === '1') return;
			textarea.dataset.codejarInit = '1';
			textarea.style.display = 'none';

			var wrapper = document.createElement('div');
			wrapper.style.display = 'inline-block';
			wrapper.style.verticalAlign = 'top';
			wrapper.style.width = '100%';

			var editorDiv = document.createElement('div');
			editorDiv.className = 'codejar-editor language-sql';
			editorDiv.style.border = '1px solid #ccc';
			editorDiv.style.padding = '8px';
			editorDiv.style.minHeight = '60px';
			editorDiv.style.fontFamily = 'monospace';
			editorDiv.style.borderRadius = '4px';
			editorDiv.style.boxShadow = 'inset 0 1px 1px rgba(0,0,0,0.075)';
			editorDiv.style.width = '100%';
			editorDiv.style.background = 'inherit';
			editorDiv.style.color = 'inherit';

			wrapper.appendChild(editorDiv);
			textarea.parentNode.insertBefore(wrapper, textarea);

			var highlight = function (editor) {
				editor.textContent = editor.textContent;
				Prism.highlightElement(editor);
			};

			var jar = CodeJar(editorDiv, highlight);
			jar.updateCode(textarea.value);

			var saveTimer = null;
			var flushChange = function () {
				if (saveTimer) {
					clearTimeout(saveTimer);
					saveTimer = null;
				}
				var code = jar.toString();
				if (textarea.value !== code || textarea.dataset.comyliDirty === '1') {
					textarea.value = code;
					delete textarea.dataset.comyliDirty;
					textarea.dispatchEvent(new CustomEvent('change', { bubbles: true, detail: { userAction: true } }));
				}
			};

			jar.onUpdate(function (code) {
				if (textarea.value !== code) {
					textarea.value = code;
					textarea.dataset.comyliDirty = '1';
					if (saveTimer) clearTimeout(saveTimer);
					saveTimer = setTimeout(flushChange, 600);
				}
			});

			editorDiv.addEventListener('focus', function () {
				textarea.dispatchEvent(new Event('focus', { bubbles: true }));
			});
			editorDiv.addEventListener('blur', flushChange);
			editorDiv.addEventListener('input', function () {
				textarea.dispatchEvent(new Event('input', { bubbles: true }));
			});
		});
	};

	COMYLI.initSelect2 = function (root) {
		if (!$ || typeof $.fn === 'undefined' || typeof $.fn.select2 !== 'function') return;
		var scope = root || document;
		scope.querySelectorAll('.select2Input').forEach(function (select) {
			if (select.dataset.select2Init === '1') return;
			select.dataset.select2Init = '1';

			var listName = select.dataset.fkList || select.dataset.list || '';
			var datalistEl = listName ? document.getElementById(listName) : null;
			var items = [];
			var seenIds = Object.create(null);
			if (datalistEl) {
				datalistEl.querySelectorAll('option').forEach(function (opt) {
					var idStr = String(opt.value);
					if (!seenIds[idStr]) {
						seenIds[idStr] = true;
						items.push({ id: idStr, text: idStr });
					}
				});
			}

			var hiddenInput = select.previousElementSibling;
			var initialValues = [];
			if (hiddenInput) {
				if (hiddenInput.value === '') {
					hiddenInput.value = '[]';
				}
				try {
					var parsed = JSON.parse(hiddenInput.value || '[]');
					initialValues = Array.isArray(parsed) ? parsed.map(String) : [];
				} catch (e) {
					initialValues = hiddenInput.value ? [String(hiddenInput.value)] : [];
				}
			}

			initialValues.forEach(function (v) {
				if (!seenIds[v]) {
					seenIds[v] = true;
					items.push({ id: v, text: v });
				}
			});

			$(select).select2({
				data: items,
				tags: !datalistEl,
				allowClear: true
			});

			Array.from(select.options).forEach(function (option) {
				option.selected = initialValues.indexOf(String(option.value)) !== -1;
			});
			$(select).trigger('change');

			var syncHiddenInput = function () {
				if (!hiddenInput) return;
				var selectedValues = Array.from(select.selectedOptions).map(function (option) {
					return option.value;
				});
				var newValue = JSON.stringify(selectedValues);
				if (hiddenInput.value !== newValue) {
					hiddenInput.value = newValue;
					hiddenInput.dispatchEvent(new Event('input', { bubbles: true }));
					hiddenInput.dispatchEvent(new CustomEvent('change', { bubbles: true, detail: { userAction: true } }));
				}
			};

			$(select).on('change select2:select select2:unselect select2:clear', syncHiddenInput);
		});

		scope.querySelectorAll('select.comyli-fk-select2').forEach(function (select) {
			if (select.dataset.comyliFkSelect2Init) return;
			select.dataset.comyliFkSelect2Init = '1';
			$(select).select2({
				allowClear: true,
				placeholder: { id: '', text: '— Keine Auswahl —' },
				width: '100%'
			}).on('select2:select select2:clear', function () {
				if (this.closest('.formEdit')) {
					this.dispatchEvent(new CustomEvent('change', { bubbles: true, detail: { userAction: true } }));
				}
			});
		});
	};

	COMYLI.initResizeHandles = function (root) {
		var scope = root || document;
		scope.querySelectorAll('.table.select.comyli').forEach(function (tableContainer) {
			var columns = tableContainer.querySelectorAll('.comyli-colnames-row > .td');
			columns.forEach(function (column, index) {
				if (index < columns.length - 1) {
					addResizableHandle(column);
				}
			});
		});
	};

	COMYLI.bindDelegatedEvents = function () {
		if (COMYLI._delegatedBound) return;
		COMYLI._delegatedBound = true;

		// Stop sort trigger when clicking column info icon
		document.addEventListener('click', function (e) {
			if (e.target && e.target.closest('.comyli-col-info')) {
				e.stopPropagation();
				e.preventDefault();
			}
		}, true);

		// Delegated sortable header click
		document.addEventListener('click', function (e) {
			var sortEl = e.target && typeof e.target.closest === 'function' ? e.target.closest('.comyli-sortable') : null;
			if (!sortEl || e.target.closest('.column-resize-handle')) return;
			var tableEl = sortEl.closest('.table.select.comyli');
			if (!tableEl) return;

			var uid = tableEl.dataset.comyliUid;
			var form = uid ? document.getElementById('fsp_' + uid) : tableEl.querySelector('.comyli-fsp-form');
			if (!form) return;

			var orderKey = tableEl.dataset.orderKey || base64url_encode('order');
			var dirKey = tableEl.dataset.dirKey || base64url_encode('d');
			var sortCol = sortEl.dataset.sortCol || '';
			var sortDir = sortEl.dataset.sortDir || 'ASC';

			var setHidden = function (name, val) {
				var inp = findFormFieldByName(form, name);
				if (!inp) {
					inp = document.createElement('input');
					inp.type = 'hidden';
					inp.name = name;
					form.appendChild(inp);
				}
				inp.value = val;
			};

			setHidden(orderKey, sortCol);
			setHidden(dirKey, sortDir);
			submitFilterForm(form);
		});

		// Delegated cleanFilter link
		document.addEventListener('click', function (e) {
			var cleanBtn = e.target && typeof e.target.closest === 'function' ? e.target.closest('.cleanFilter') : null;
			if (!cleanBtn) return;
			e.preventDefault();
			var tableEl = cleanBtn.closest('.table.select.comyli');
			COMYLI.filter.cleanFilter(tableEl || document);
			var uid = tableEl ? tableEl.dataset.comyliUid : null;
			var form = (uid ? document.getElementById('fsp_' + uid) : null) || cleanBtn.closest('form') || (tableEl ? tableEl.querySelector('.comyli-fsp-form') : null);
			submitFilterForm(form);
		});

		// Delegated filter help popover
		document.addEventListener('click', function (e) {
			var helpBtn = e.target && typeof e.target.closest === 'function' ? e.target.closest('.comyli-filter-help-btn') : null;
			var existingPopover = document.getElementById('comyli-filter-help-popover');

			if (helpBtn) {
				e.preventDefault();
				e.stopPropagation();
				if (existingPopover && existingPopover._triggerBtn === helpBtn && existingPopover.classList.contains('is-open')) {
					COMYLI.closeFilterHelp();
					return;
				}
				COMYLI.openFilterHelp(helpBtn);
				return;
			}

			if (existingPopover && existingPopover.classList.contains('is-open')) {
				if (e.target && typeof e.target.closest === 'function' && e.target.closest('.comyli-filter-help-close')) {
					COMYLI.closeFilterHelp();
					return;
				}
				if (!existingPopover.contains(e.target)) {
					COMYLI.closeFilterHelp();
				}
			}
		});

		document.addEventListener('keydown', function (e) {
			if (e.key === 'Escape') {
				COMYLI.closeFilterHelp();
				COMYLI.closeColsPopover();
			}
		});

		// Delegated column visibility popover
		document.addEventListener('click', function (e) {
			var colsBtn = e.target && typeof e.target.closest === 'function' ? e.target.closest('.comyli-cols-btn') : null;
			var existingPop = document.getElementById('comyli-cols-popover');

			if (colsBtn) {
				e.preventDefault();
				e.stopPropagation();
				var tbl = colsBtn.closest('.table.select.comyli');
				if (!tbl) return;
				if (existingPop && existingPop._triggerBtn === colsBtn && existingPop.classList.contains('is-open')) {
					COMYLI.closeColsPopover();
					return;
				}
				COMYLI.openColsPopover(colsBtn, tbl);
				return;
			}

			if (existingPop && existingPop.classList.contains('is-open')) {
				if (e.target && typeof e.target.closest === 'function' && e.target.closest('.comyli-cols-popover-close')) {
					COMYLI.closeColsPopover();
					return;
				}
				if (!existingPop.contains(e.target)) {
					COMYLI.closeColsPopover();
				}
			}
		});

		// Delegated page/limit change + bulk selection checkboxes
		document.addEventListener('change', function (e) {
			var target = e.target;
			if (!target) return;

			if (target.classList.contains('page') || target.classList.contains('limit')) {
				submitFilterForm(target.form || target.closest('form'));
				return;
			}

			if (target.classList.contains('comyli-bulk-select-all')) {
				var tableEl = target.closest('.table.select.comyli');
				if (!tableEl) return;
				var rowChecks = tableEl.querySelectorAll('.comyli-bulk-check');
				rowChecks.forEach(function (cb) { cb.checked = target.checked; });
				updateBulkDelBtn(tableEl);
			} else if (target.classList.contains('comyli-bulk-check')) {
				var tableEl2 = target.closest('.table.select.comyli');
				if (!tableEl2) return;
				var selectAll = tableEl2.querySelector('.comyli-bulk-select-all');
				var rowChecks2 = tableEl2.querySelectorAll('.comyli-bulk-check');
				if (!target.checked && selectAll) selectAll.checked = false;
				var allChecked = rowChecks2.length > 0 && Array.from(rowChecks2).every(function (c) { return c.checked; });
				if (allChecked && selectAll) selectAll.checked = true;
				updateBulkDelBtn(tableEl2);
			}
		});

		// Delegated bulk delete button
		document.addEventListener('click', function (e) {
			var bulkBtn = e.target && typeof e.target.closest === 'function' ? e.target.closest('.comyli-bulk-delete-btn') : null;
			if (!bulkBtn) return;
			var tableEl = bulkBtn.closest('.table.select.comyli');
			if (!tableEl) return;

			if (!window.confirm('Wirklich alle ausgewählten Zeilen löschen?')) return;
			var rowChecks = tableEl.querySelectorAll('.comyli-bulk-check');
			var selectAll = tableEl.querySelector('.comyli-bulk-select-all');
			rowChecks.forEach(function (cb) {
				if (cb.checked) {
					var tr = cb.closest('.tr');
					if (tr) {
						var btnDel = tr.querySelector('.btnDel');
						if (btnDel) btnDel.click();
					}
				}
			});
			rowChecks.forEach(function (cb) { cb.checked = false; });
			if (selectAll) selectAll.checked = false;
			updateBulkDelBtn(tableEl);
		});

		// Delegated delete button with 10s Undo toast
		document.addEventListener('click', function (e) {
			var btn = e.target && typeof e.target.closest === 'function' ? e.target.closest('.btnDel') : null;
			if (!btn) return;
			e.preventDefault();
			if (btn.dataset.deleting) return;
			btn.dataset.deleting = '1';

			var form = btn.closest('.formEdit');
			if (!form) return;
			form.dataset.comyliDeleting = '1';

			var firstInput = form.querySelector('input:not([type="hidden"]):not([type="submit"]), select, textarea');
			var rowName = firstInput ? firstInput.value : 'Eintrag';
			if (rowName.length > 30) rowName = rowName.substring(0, 30) + '...';
			if (!rowName) rowName = 'Eintrag';
			var safeRowName = escapeHtml(rowName);

			form.style.display = 'none';

			var timerId = Date.now() + '_' + Math.floor(Math.random() * 1000);
			var countdown = 10;
			var toastObj = toast('<b>' + safeRowName + '</b> wird in <span id="cd-' + timerId + '">' + countdown + '</span>s gel&ouml;scht... <a href="#" class="undo-btn" data-timer="' + timerId + '" style="color: #ffaa00; text-decoration: underline; font-weight: bold; margin-left: 10px; cursor: pointer;">R&uuml;ckg&auml;ngig</a>', 10000);

			var cdInterval = setInterval(function () {
				countdown--;
				var cdSpan = document.getElementById('cd-' + timerId);
				if (cdSpan) cdSpan.innerText = String(countdown);
				if (countdown <= 0) clearInterval(cdInterval);
			}, 1000);

			var executeDelete = function () {
				clearInterval(cdInterval);
				var xhttp = new XMLHttpRequest();
				xhttp.onreadystatechange = function () {
					if (this.readyState === 4 && this.status === 200) {
						form.remove();
					} else if (this.readyState === 4) {
						form.style.display = '';
						delete form.dataset.comyliDeleting;
						delete btn.dataset.deleting;
						toast('Fehler beim L&ouml;schen: ' + escapeHtml(parseJsonTextResponse(this.responseText)));
					}
				};
				var env = getComyliEnv(form);
				var tbl = getActiveTableParam(form);
				var tblParam = (tbl !== undefined && tbl !== 'undefined') ? '&' + base64url_encode('table') + '=' + tbl : '';
				var uri = '' + getScriptAddr() + '?' + base64url_encode('noInterface') + '=1' + tblParam;
				if (env && env.restUrl) {
					var urlObj = new URL(env.restUrl + 'save', window.location.origin);
					if (env.postId) urlObj.searchParams.set('comyli_id', env.postId);
					if (env.ctx) urlObj.searchParams.set('comyli_ctx', env.ctx);
					if (tbl !== undefined && tbl !== 'undefined') {
						urlObj.searchParams.set(base64url_encode('table'), tbl);
					}
					uri = urlObj.toString();
				}

				xhttp.open('POST', uri, true);
				if (env && env.nonce) xhttp.setRequestHeader('X-WP-Nonce', env.nonce);
				var formData = new FormData(form);
				formData.append('TA_btnSubmit', '[X]');
				xhttp.send(formData);
			};

			var deleteTimer = setTimeout(executeDelete, 10000);

			var undoBtn = document.querySelector('.undo-btn[data-timer="' + timerId + '"]');
			if (undoBtn) {
				undoBtn.addEventListener('click', function (e2) {
					e2.preventDefault();
					clearTimeout(deleteTimer);
					clearInterval(cdInterval);
					toastObj.close();
					form.style.display = '';
					delete form.dataset.comyliDeleting;
					delete btn.dataset.deleting;
				});
			}
		});

		// Delegated formEdit / formAdd validation & WP REST insert handling
		document.addEventListener('submit', function (e) {
			var form = e.target;
			if (!form || !form.classList) return;

			if (form.classList.contains('formEdit')) {
				if (!isValidForm(form)) {
					e.preventDefault();
					return;
				}
				var envEdit = getComyliEnv(form);
				if (envEdit && envEdit.restUrl) {
					e.preventDefault();
					_doAjaxSend(form);
				}
				return;
			}

			if (form.classList.contains('formAdd')) {
				if (!isValidForm(form)) {
					e.preventDefault();
					return;
				}
				var envAdd = getComyliEnv(form);
				if (envAdd && envAdd.restUrl) {
					e.preventDefault();
					var tableEl = form.closest('.table.select.comyli');
					var tbl = getActiveTableParam(form);
					var urlObj = new URL(envAdd.restUrl + 'save', window.location.origin);
					if (envAdd.postId) urlObj.searchParams.set('comyli_id', envAdd.postId);
					if (envAdd.ctx) urlObj.searchParams.set('comyli_ctx', envAdd.ctx);
					if (tbl !== undefined && tbl !== 'undefined') {
						urlObj.searchParams.set(base64url_encode('table'), tbl);
					}

					var formData = new FormData(form);
					formData.append('TA_btnSubmit', '[Hinzuf]');

					var xhttp = new XMLHttpRequest();
					xhttp.onreadystatechange = function () {
						if (this.readyState === 4 && this.status === 200) {
							var resp = String(parseJsonTextResponse(this.responseText) || '');
							toast(escapeHtml(resp.split('|TS|')[0]));
							var fspForm = tableEl ? tableEl.querySelector('.comyli-fsp-form') : null;
							if (fspForm) {
								submitFilterForm(fspForm);
							} else {
								window.location.reload();
							}
						} else if (this.readyState === 4) {
							toast('Fehler: ' + escapeHtml(parseJsonTextResponse(this.responseText)));
						}
					};
					xhttp.open('POST', urlObj.toString(), true);
					if (envAdd.nonce) xhttp.setRequestHeader('X-WP-Nonce', envAdd.nonce);
					xhttp.send(formData);
				}
			}
		});

		// Delegated AJAX Filter / Sort / Pagination form submission (multi-table safe)
		if ($ && typeof $ === 'function') {
			$(document).on('submit', '.comyli-fsp-form', function (e) {
				var submitter = e.originalEvent ? e.originalEvent.submitter : null;
				if (submitter && submitter.name === base64url_encode('csv')) {
					return; // Let the browser handle CSV download natively
				}

				e.preventDefault();
				var formEl = this;
				var tableEl = formEl.closest('.table.select.comyli');
				var uid = tableEl ? tableEl.dataset.comyliUid : null;
				var allTables = Array.from(document.querySelectorAll('.table.select.comyli'));
				var tableIndex = tableEl ? allTables.indexOf(tableEl) : 0;

				var url = buildMergedFormUrl(formEl);
				var tableWrapper = tableEl ? $(tableEl).parent() : $('.table.select.comyli').parent();
				tableWrapper.css('opacity', '0.5');

				$.ajax({
					url: url,
					type: 'GET',
					success: function (response) {
						var $resp = $('<div>').append($.parseHTML(response));
						var $candidates = $resp.find('.table.select.comyli');
						var $newTable = $();
						if ($candidates.length === 1) {
							$newTable = $candidates.first();
						} else if ($candidates.length > 1) {
							$newTable = $candidates.eq(tableIndex >= 0 ? tableIndex : 0);
						}

						if ($newTable.length && tableEl) {
							COMYLI.stopTimers(tableEl);
							var newTableEl = $newTable.get(0);
							$(tableEl).replaceWith(newTableEl);
							window.history.pushState({ path: url }, '', url);
							COMYLI.initTable(newTableEl);
							COMYLI.initSelect2(newTableEl);
							COMYLI.initResizeHandles(newTableEl);
							COMYLI.initCodeEditors(newTableEl);
							COMYLI.initLiveSyncContainer(newTableEl);
						}
					},
					complete: function () {
						tableWrapper.css('opacity', '1');
					}
				});
			});

			$(window).on('popstate', function () {
				location.reload();
			});
		}

		if (!COMYLI._scrollBound) {
			window.addEventListener('scroll', scrollHandler);
			COMYLI._scrollBound = true;
		}
	};

	COMYLI.closeFilterHelp = function () {
		var pop = document.getElementById('comyli-filter-help-popover');
		if (!pop) return;
		pop.classList.remove('is-open');
		if (pop._triggerBtn) {
			pop._triggerBtn.setAttribute('aria-expanded', 'false');
			pop._triggerBtn = null;
		}
	};

	COMYLI.openFilterHelp = function (btn) {
		if (!btn) return;
		var pop = document.getElementById('comyli-filter-help-popover');
		if (!pop) {
			pop = document.createElement('div');
			pop.id = 'comyli-filter-help-popover';
			pop.className = 'comyli-filter-help-popover comyli-no-print';
			pop.setAttribute('role', 'dialog');
			pop.setAttribute('aria-label', 'Filter-Hilfe');
			pop.innerHTML =
				'<div class="comyli-filter-help-header">' +
					'<strong>Filter-Beispiele &amp; Operatoren</strong>' +
					'<button type="button" class="comyli-filter-help-close" aria-label="Schließen">&times;</button>' +
				'</div>' +
				'<div class="comyli-filter-help-body">' +
					'<div class="comyli-filter-help-group">' +
						'<div class="comyli-filter-help-subtitle">Text- &amp; Mustersuche</div>' +
						'<ul>' +
							'<li><code>Meier</code> <span>enthält „Meier“ (Standard)</span></li>' +
							'<li><code>= Meier</code> <span>exakte Übereinstimmung</span></li>' +
							'<li><code>!= Leer</code> <span>ungleich „Leer“</span></li>' +
							'<li><code>!~ Müller</code> <span>enthält <b>nicht</b> „Müller“</span></li>' +
							'<li><code>M%</code> / <code>_ab%</code> <span>Wildcards (<code>%</code> = beliebig, <code>_</code> = 1 Zeichen)</span></li>' +
						'</ul>' +
					'</div>' +
					'<div class="comyli-filter-help-group">' +
						'<div class="comyli-filter-help-subtitle">Zahlen &amp; Datum</div>' +
						'<ul>' +
							'<li><code>&gt;= 100</code> / <code>&lt; 50</code> <span>Vergleiche (<code>&gt;</code>, <code>&gt;=</code>, <code>&lt;</code>, <code>&lt;=</code>, <code>=</code>, <code>!=</code>)</span></li>' +
							'<li><code>Von</code> / <code>Bis</code> <span>Zeitraum bei Datumsspalten</span></li>' +
						'</ul>' +
					'</div>' +
					'<div class="comyli-filter-help-note">Mehrere Spaltenfilter werden mit <b>UND</b> kombiniert. Die <b>Volltextsuche</b> oben durchsucht alle Spalten gleichzeitig.</div>' +
				'</div>';
			document.body.appendChild(pop);
		}

		if (pop._triggerBtn && pop._triggerBtn !== btn) {
			pop._triggerBtn.setAttribute('aria-expanded', 'false');
		}
		pop._triggerBtn = btn;
		btn.setAttribute('aria-expanded', 'true');
		pop.classList.add('is-open');

		var rect = btn.getBoundingClientRect();
		var vw = window.innerWidth || document.documentElement.clientWidth;
		var vh = window.innerHeight || document.documentElement.clientHeight;
		var popW = pop.offsetWidth || 340;
		var popH = pop.offsetHeight || 260;

		var left = Math.min(Math.max(8, rect.left), Math.max(8, vw - popW - 8));
		var top = rect.bottom + 8;
		if (top + popH > vh - 8 && rect.top - popH - 8 > 8) {
			top = rect.top - popH - 8;
		}
		pop.style.left = Math.round(left) + 'px';
		pop.style.top = Math.round(top) + 'px';
	};

	COMYLI.closeColsPopover = function () {
		var pop = document.getElementById('comyli-cols-popover');
		if (!pop) return;
		pop.classList.remove('is-open');
		if (pop._triggerBtn) {
			pop._triggerBtn.setAttribute('aria-expanded', 'false');
			pop._triggerBtn = null;
		}
		pop._targetTable = null;
	};

	function getTableAllCols(tbl) {
		try {
			return JSON.parse(tbl.dataset.allCols || '[]') || [];
		} catch (e) {
			return [];
		}
	}

	function getTableHiddenCols(tbl) {
		try {
			var arr = JSON.parse(tbl.dataset.hiddenCols || '[]');
			return Array.isArray(arr) ? arr : [];
		} catch (e) {
			return [];
		}
	}

	COMYLI.applyHiddenCols = function (tbl, hiddenCols) {
		if (!tbl) return;
		var uid = tbl.dataset.comyliUid || '';
		var allCols = getTableAllCols(tbl);
		var validSet = {};
		allCols.forEach(function (c) {
			if (c && c.name) validSet[c.name] = true;
		});

		var clean = [];
		(hiddenCols || []).forEach(function (name) {
			if (name && name !== '_actions' && validSet[name] && clean.indexOf(name) === -1) {
				clean.push(name);
			}
		});
		tbl.dataset.hiddenCols = JSON.stringify(clean);

		var styleEl = tbl.querySelector('style.comyli-user-hidden-css');
		if (!styleEl) {
			styleEl = document.createElement('style');
			styleEl.className = 'comyli-user-hidden-css';
			tbl.insertBefore(styleEl, tbl.firstChild);
		}
		var cssRules = clean.map(function (col) {
			var escCol = String(col).replace(/\\/g, '\\\\').replace(/"/g, '\\"');
			return '.table.select.comyli[data-comyli-uid="' + uid + '"] .td[data-col="' + escCol + '"] { display: none !important; }';
		});
		styleEl.textContent = cssRules.join(' ');

		var btn = tbl.querySelector('.comyli-cols-btn');
		if (btn) {
			if (clean.length > 0) {
				btn.classList.add('has-hidden');
				btn.innerHTML = '&#128065; Spalten (' + clean.length + ' ausgeblendet)';
			} else {
				btn.classList.remove('has-hidden');
				btn.innerHTML = '&#128065; Spalten';
			}
		}

		var scrollContainer = tbl.closest('.comyli-main') || tbl.parentElement;
		if (scrollContainer && scrollContainer._comyliFloatingState && typeof scrollContainer._comyliFloatingState.scheduleUpdate === 'function') {
			scrollContainer._comyliFloatingState.scheduleUpdate();
		}
	};

	COMYLI.saveHiddenCols = function (tbl, hiddenCols) {
		if (!tbl) return;
		var ctxKey = tbl.dataset.colContext || '';
		if (ctxKey) {
			try {
				if (hiddenCols && hiddenCols.length) {
					window.localStorage.setItem('comyli_hidden_cols_' + ctxKey, JSON.stringify(hiddenCols));
				} else {
					window.localStorage.removeItem('comyli_hidden_cols_' + ctxKey);
				}
			} catch (e) {}
		}

		var env = getComyliEnv(tbl);
		if (!env || !env.restUrl || !env.ctx || env.isLoggedIn !== true) {
			return;
		}

		if (tbl._comyliSaveColsTimer) {
			clearTimeout(tbl._comyliSaveColsTimer);
		}
		tbl._comyliSaveColsTimer = setTimeout(function () {
			var xhr = new XMLHttpRequest();
			xhr.open('POST', env.restUrl + 'user-columns', true);
			xhr.setRequestHeader('Content-Type', 'application/json; charset=UTF-8');
			if (env.nonce) xhr.setRequestHeader('X-WP-Nonce', env.nonce);
			xhr.send(JSON.stringify({
				comyli_ctx: env.ctx,
				active_table: tbl.dataset.activeTable || '',
				active_qry: tbl.dataset.activeQry || '',
				hidden_cols: hiddenCols || []
			}));
		}, 250);
	};

	COMYLI.openColsPopover = function (btn, tbl) {
		if (!btn || !tbl) return;
		var pop = document.getElementById('comyli-cols-popover');
		if (!pop) {
			pop = document.createElement('div');
			pop.id = 'comyli-cols-popover';
			pop.className = 'comyli-cols-popover comyli-no-print';
			pop.setAttribute('role', 'dialog');
			pop.setAttribute('aria-label', 'Spalten ein- oder ausblenden');
			pop.innerHTML =
				'<div class="comyli-cols-popover-header">' +
					'<strong>Spalten ein-/ausblenden</strong>' +
					'<button type="button" class="comyli-cols-popover-close" aria-label="Schließen">&times;</button>' +
				'</div>' +
				'<div class="comyli-cols-popover-search-wrap">' +
					'<input type="search" class="comyli-cols-popover-search" placeholder="Spalte suchen...">' +
				'</div>' +
				'<div class="comyli-cols-popover-list"></div>' +
				'<div class="comyli-cols-popover-footer">' +
					'<span class="comyli-cols-popover-count"></span>' +
					'<button type="button" class="comyli-cols-reset-btn">Alle einblenden</button>' +
				'</div>';
			document.body.appendChild(pop);

			pop.querySelector('.comyli-cols-popover-search').addEventListener('input', function () {
				var q = (this.value || '').toLowerCase().trim();
				pop.querySelectorAll('.comyli-cols-popover-item').forEach(function (item) {
					var name = (item.dataset.colName || '').toLowerCase();
					item.style.display = (!q || name.indexOf(q) !== -1) ? 'flex' : 'none';
				});
			});

			pop.querySelector('.comyli-cols-reset-btn').addEventListener('click', function () {
				var targetTbl = pop._targetTable;
				if (!targetTbl) return;
				COMYLI.applyHiddenCols(targetTbl, []);
				COMYLI.saveHiddenCols(targetTbl, []);
				pop.querySelectorAll('.comyli-cols-popover-item input[type="checkbox"]').forEach(function (cb) {
					cb.checked = true;
				});
				updateColsFooter();
			});
		}

		function updateColsFooter() {
			var targetTbl = pop._targetTable;
			if (!targetTbl) return;
			var allCols = getTableAllCols(targetTbl);
			var hidden = getTableHiddenCols(targetTbl);
			var visCount = Math.max(0, allCols.length - hidden.length);
			var countEl = pop.querySelector('.comyli-cols-popover-count');
			if (countEl) countEl.textContent = visCount + ' von ' + allCols.length + ' sichtbar';
			var resetBtn = pop.querySelector('.comyli-cols-reset-btn');
			if (resetBtn) resetBtn.disabled = hidden.length === 0;
		}

		if (pop._triggerBtn && pop._triggerBtn !== btn) {
			pop._triggerBtn.setAttribute('aria-expanded', 'false');
		}
		pop._triggerBtn = btn;
		pop._targetTable = tbl;
		btn.setAttribute('aria-expanded', 'true');

		var allCols = getTableAllCols(tbl);
		var hidden = getTableHiddenCols(tbl);
		var searchWrap = pop.querySelector('.comyli-cols-popover-search-wrap');
		var searchInp = pop.querySelector('.comyli-cols-popover-search');
		if (searchWrap) searchWrap.style.display = allCols.length > 6 ? 'block' : 'none';
		if (searchInp) searchInp.value = '';

		var listEl = pop.querySelector('.comyli-cols-popover-list');
		listEl.innerHTML = '';
		allCols.forEach(function (col) {
			var label = document.createElement('label');
			label.className = 'comyli-cols-popover-item';
			label.dataset.colName = col.name;

			var cb = document.createElement('input');
			cb.type = 'checkbox';
			cb.checked = hidden.indexOf(col.name) === -1;
			cb.addEventListener('change', function () {
				var curHidden = getTableHiddenCols(tbl);
				if (this.checked) {
					curHidden = curHidden.filter(function (c) { return c !== col.name; });
				} else {
					if (curHidden.indexOf(col.name) === -1) curHidden.push(col.name);
				}
				COMYLI.applyHiddenCols(tbl, curHidden);
				COMYLI.saveHiddenCols(tbl, curHidden);
				updateColsFooter();
			});

			var span = document.createElement('span');
			span.className = 'comyli-cols-popover-name';
			span.textContent = col.name;
			span.title = col.name;

			label.appendChild(cb);
			label.appendChild(span);

			if (col.required) {
				var req = document.createElement('span');
				req.className = 'comyli-cols-req-badge';
				req.textContent = '*';
				req.title = 'Pflichtfeld (beim Neuanlegen erforderlich)';
				label.appendChild(req);
			}
			listEl.appendChild(label);
		});

		updateColsFooter();
		pop.classList.add('is-open');

		var rect = btn.getBoundingClientRect();
		var vw = window.innerWidth || document.documentElement.clientWidth;
		var vh = window.innerHeight || document.documentElement.clientHeight;
		var popW = pop.offsetWidth || 300;
		var popH = pop.offsetHeight || 300;
		var left = Math.min(Math.max(8, rect.left), Math.max(8, vw - popW - 8));
		var top = rect.bottom + 8;
		if (top + popH > vh - 8 && rect.top - popH - 8 > 8) {
			top = rect.top - popH - 8;
		}
		pop.style.left = Math.round(left) + 'px';
		pop.style.top = Math.round(top) + 'px';
	};

	COMYLI.initColumnVisibility = function (tbl) {
		if (!tbl) return;
		var env = getComyliEnv(tbl);
		if (!env || env.isLoggedIn !== true) {
			var ctxKey = tbl.dataset.colContext || '';
			if (ctxKey) {
				try {
					var stored = window.localStorage.getItem('comyli_hidden_cols_' + ctxKey);
					if (stored) {
						var parsed = JSON.parse(stored);
						if (Array.isArray(parsed)) {
							COMYLI.applyHiddenCols(tbl, parsed);
						}
					}
				} catch (e) {}
			}
		}
	};

	function initRowElements(scope) {
		if (!scope) return;
		scope.querySelectorAll('.mkText').forEach(function (el) {
			if (el._comyliRowInit) return;
			el._comyliRowInit = true;
			el.addEventListener('focusout', function () {
				this.value = this.value.trim();
			});
		});
		scope.querySelectorAll('.mkBlob').forEach(function (el) {
			if (el._comyliRowInit) return;
			el._comyliRowInit = true;
			el.addEventListener('change', function () {
				extractFileName(this);
			});
		});
		scope.querySelectorAll('.textarea').forEach(function (el) {
			var child = el.children[0];
			if (child && !child._comyliRowInit) {
				child._comyliRowInit = true;
				child.addEventListener('focus', function () { this.classList.add('open'); });
				child.addEventListener('focusout', function () { this.classList.remove('open'); });
			}
		});
		scope.querySelectorAll('.timestamp').forEach(function (el) {
			el.size = '19';
		});
		scope.querySelectorAll('form.formEdit, form.formAdd').forEach(function (f) {
			f.noValidate = true;
		});
	}

	function syncToolbarHeight(tbl) {
		if (!tbl) return;
		var cell = tbl.querySelector('.seitenListe');
		var bar = cell ? cell.firstElementChild : null;
		if (!cell || !bar) return;
		var h = bar.offsetHeight;
		cell.style.height = h > 52 ? (h + 'px') : '';
	}

	COMYLI.initTable = function (root) {
		COMYLI.bindDelegatedEvents();

		var scope = root || document;
		var tables = [];
		if (scope !== document && scope.classList && scope.classList.contains('table') && scope.classList.contains('comyli')) {
			tables = [scope];
		} else {
			tables = Array.from(scope.querySelectorAll('.table.select.comyli'));
		}

		if (!tables.length) return;

		tables.forEach(function (tbl) {
			if (tbl.dataset.comyliInit === '1') return;
			tbl.dataset.comyliInit = '1';

			colsInit(tbl);
			initRowElements(tbl);

			addAjaxTo(tbl.getElementsByClassName('formEdit'));
			COMYLI.initSelect2(tbl);
			COMYLI.initResizeHandles(tbl);
			COMYLI.initCodeEditors(tbl);
			COMYLI.initColumnVisibility(tbl);
			COMYLI.initFloatingScrollbar(tbl);
			syncToolbarHeight(tbl);
		});

		if (!COMYLI._toolbarResizeBound) {
			COMYLI._toolbarResizeBound = true;
			var toolbarResizeRaf = false;
			window.addEventListener('resize', function () {
				if (toolbarResizeRaf) return;
				toolbarResizeRaf = true;
				var schedule = window.requestAnimationFrame || function (cb) { return window.setTimeout(cb, 16); };
				schedule(function () {
					toolbarResizeRaf = false;
					document.querySelectorAll('.table.select.comyli').forEach(syncToolbarHeight);
				});
			});
		}

		scrollHandler();
	};

	COMYLI.initFloatingScrollbar = function (tbl) {
		if (!tbl) return;
		var scrollContainer = tbl.closest('.comyli-main') || tbl.parentElement;
		if (!scrollContainer) return;

		var state = scrollContainer._comyliFloatingState;
		if (!state) {
			var bar = document.createElement('div');
			bar.className = 'comyli-floating-scrollbar comyli-no-print';
			bar.setAttribute('aria-hidden', 'true');

			var btnLeft = document.createElement('button');
			btnLeft.type = 'button';
			btnLeft.tabIndex = -1;
			btnLeft.className = 'comyli-floating-scroll-btn comyli-floating-scroll-left';
			btnLeft.title = 'Nach links scrollen';
			btnLeft.innerHTML = '&#9664;';

			var track = document.createElement('div');
			track.className = 'comyli-floating-scroll-track';

			var spacer = document.createElement('div');
			spacer.className = 'comyli-floating-scroll-spacer';
			track.appendChild(spacer);

			var btnRight = document.createElement('button');
			btnRight.type = 'button';
			btnRight.tabIndex = -1;
			btnRight.className = 'comyli-floating-scroll-btn comyli-floating-scroll-right';
			btnRight.title = 'Nach rechts scrollen';
			btnRight.innerHTML = '&#9654;';

			bar.appendChild(btnLeft);
			bar.appendChild(track);
			bar.appendChild(btnRight);
			document.body.appendChild(bar);

			state = {
				bar: bar,
				track: track,
				spacer: spacer,
				btnLeft: btnLeft,
				btnRight: btnRight,
				syncingFromContainer: false,
				syncingFromTrack: false,
				rafPending: false,
				observedTable: null,
				resizeObserver: null
			};
			scrollContainer._comyliFloatingState = state;

			var updateButtonStates = function () {
				var maxScroll = Math.max(0, scrollContainer.scrollWidth - scrollContainer.clientWidth);
				btnLeft.disabled = scrollContainer.scrollLeft <= 1;
				btnRight.disabled = scrollContainer.scrollLeft >= maxScroll - 1;
			};

			var update = function () {
				state.rafPending = false;
				if (!scrollContainer.isConnected) {
					bar.style.display = 'none';
					if (state.resizeObserver) {
						state.resizeObserver.disconnect();
					}
					return;
				}

				var overflow = scrollContainer.scrollWidth - scrollContainer.clientWidth;
				if (overflow <= 2) {
					bar.style.display = 'none';
					return;
				}

				var rect = scrollContainer.getBoundingClientRect();
				var vh = window.innerHeight || document.documentElement.clientHeight;
				var vw = window.innerWidth || document.documentElement.clientWidth;
				var isVisible = rect.width > 40 && rect.top < (vh - 60) && rect.bottom > vh;

				if (!isVisible) {
					bar.style.display = 'none';
					return;
				}

				var visibleLeft = Math.max(0, Math.round(rect.left));
				var visibleRight = Math.min(vw, Math.round(rect.right));
				var visibleWidth = Math.max(0, visibleRight - visibleLeft);
				if (visibleWidth <= 40) {
					bar.style.display = 'none';
					return;
				}

				bar.style.display = 'flex';
				bar.style.left = visibleLeft + 'px';
				bar.style.width = visibleWidth + 'px';

				var trackWidth = track.clientWidth;
				if (trackWidth > 0) {
					spacer.style.width = (trackWidth + overflow) + 'px';
				}

				if (!state.syncingFromTrack && Math.abs(track.scrollLeft - scrollContainer.scrollLeft) >= 1.5) {
					state.syncingFromContainer = true;
					track.scrollLeft = scrollContainer.scrollLeft;
					requestAnimationFrame(function () {
						state.syncingFromContainer = false;
					});
				}
				updateButtonStates();
			};

			var scheduleUpdate = function () {
				if (state.rafPending) return;
				state.rafPending = true;
				requestAnimationFrame(update);
			};

			state.update = update;
			state.scheduleUpdate = scheduleUpdate;

			scrollContainer.addEventListener('scroll', function () {
				if (state.syncingFromTrack) return;
				if (Math.abs(track.scrollLeft - scrollContainer.scrollLeft) >= 1.5) {
					state.syncingFromContainer = true;
					track.scrollLeft = scrollContainer.scrollLeft;
					requestAnimationFrame(function () {
						state.syncingFromContainer = false;
					});
				}
				updateButtonStates();
			}, { passive: true });

			track.addEventListener('scroll', function () {
				if (state.syncingFromContainer) return;
				if (Math.abs(scrollContainer.scrollLeft - track.scrollLeft) >= 1.5) {
					state.syncingFromTrack = true;
					scrollContainer.scrollLeft = track.scrollLeft;
					requestAnimationFrame(function () {
						state.syncingFromTrack = false;
					});
				}
				updateButtonStates();
			}, { passive: true });

			bar.addEventListener('wheel', function (e) {
				if (Math.abs(e.deltaY) > Math.abs(e.deltaX) && e.deltaY !== 0) {
					e.preventDefault();
					scrollContainer.scrollLeft += e.deltaY;
				}
			}, { passive: false });

			btnLeft.addEventListener('click', function () {
				var step = Math.max(180, Math.round(scrollContainer.clientWidth * 0.45));
				scrollContainer.scrollBy({ left: -step, behavior: 'smooth' });
			});

			btnRight.addEventListener('click', function () {
				var step = Math.max(180, Math.round(scrollContainer.clientWidth * 0.45));
				scrollContainer.scrollBy({ left: step, behavior: 'smooth' });
			});

			window.addEventListener('scroll', scheduleUpdate, { passive: true });
			window.addEventListener('resize', scheduleUpdate, { passive: true });

			if (typeof ResizeObserver !== 'undefined') {
				state.resizeObserver = new ResizeObserver(scheduleUpdate);
				state.resizeObserver.observe(scrollContainer);
			}
		}

		if (state.resizeObserver && state.observedTable !== tbl) {
			if (state.observedTable) {
				try { state.resizeObserver.unobserve(state.observedTable); } catch (e) {}
			}
			state.resizeObserver.observe(tbl);
			state.observedTable = tbl;
		}

		state.scheduleUpdate();
	};

	// Expose helpers globally where needed
	window.base64url_encode = base64url_encode;
	window.base64url_decode = base64url_decode;
	window._get = _get;
	window.toast = toast;
	window.ajaxLoad = ajaxLoad;
	window.isValidForm = isValidForm;

	// ---------------------------------------------------------
	// Live-Sync Collaboration Feature (3-State: Auto / An / Aus, per table instance)
	// ---------------------------------------------------------
	COMYLI.syncMode = 'auto';
	COMYLI.liveSyncInterval = null;
	COMYLI.heartbeatInterval = null;
	COMYLI.lastKnownMaxTs = null;
	COMYLI.highPrecisionTimeout = null;
	COMYLI._syncStates = Object.create(null);

	function getSyncContainer(targetOrBtn) {
		if (targetOrBtn && targetOrBtn.classList && targetOrBtn.classList.contains('table') && targetOrBtn.classList.contains('comyli')) {
			return targetOrBtn;
		}
		if (targetOrBtn && typeof targetOrBtn.closest === 'function') {
			var found = targetOrBtn.closest('.table.select.comyli');
			if (found) return found;
		}
		var btn = document.querySelector('.comyli-live-sync-btn');
		return btn ? btn.closest('.table.select.comyli') : document.querySelector('.table.select.comyli');
	}

	function getSyncStateKey(container) {
		if (container && container.dataset && container.dataset.comyliUid) {
			return container.dataset.comyliUid;
		}
		return '__default__';
	}

	function getSyncState(container) {
		var key = getSyncStateKey(container);
		if (!COMYLI._syncStates[key]) {
			COMYLI._syncStates[key] = {
				mode: 'auto',
				liveSyncInterval: null,
				heartbeatInterval: null,
				highPrecisionTimeout: null,
				lastKnownMaxTs: null,
				errorCount: 0,
				inFlight: false
			};
		}
		return COMYLI._syncStates[key];
	}

	function updateSyncBtnUi(btn, mode) {
		if (!btn) return;
		if (mode === 'active') {
			btn.innerHTML = '&#128259; Live-Sync (An)';
			btn.style.backgroundColor = '#22c55e';
			btn.style.color = 'white';
		} else if (mode === 'off') {
			btn.innerHTML = '&#128259; Live-Sync (Aus)';
			btn.style.backgroundColor = '';
			btn.style.color = '';
		} else {
			btn.innerHTML = '&#128259; Live-Sync (Auto)';
			btn.style.backgroundColor = '#3b82f6';
			btn.style.color = 'white';
		}
	}

	function getRowIdentity(row) {
		var pkParts = [];
		var lc = '';
		row.querySelectorAll('input').forEach(function (inp) {
			if (inp.name.startsWith('prim') && LAST_CHANGED_COLS.indexOf(inp.name.slice(4)) === -1) {
				pkParts.push(inp.value);
			}
			if (LAST_CHANGED_COLS.indexOf(inp.name) !== -1) {
				lc = String(inp.value || '').replace(/\.\d+$/, '');
			}
		});
		return { pk: pkParts.join('|'), lc: lc };
	}

	COMYLI.stopTimers = function (targetContainer) {
		var containers = targetContainer
			? [getSyncContainer(targetContainer)]
			: Array.from(document.querySelectorAll('.table.select.comyli'));
		containers.forEach(function (c) {
			if (!c) return;
			var state = getSyncState(c);
			if (state.liveSyncInterval) { clearInterval(state.liveSyncInterval); state.liveSyncInterval = null; }
			if (state.heartbeatInterval) { clearInterval(state.heartbeatInterval); state.heartbeatInterval = null; }
			if (state.highPrecisionTimeout) { clearTimeout(state.highPrecisionTimeout); state.highPrecisionTimeout = null; }
		});
		if (!targetContainer) {
			if (COMYLI.liveSyncInterval) { clearInterval(COMYLI.liveSyncInterval); COMYLI.liveSyncInterval = null; }
			if (COMYLI.heartbeatInterval) { clearInterval(COMYLI.heartbeatInterval); COMYLI.heartbeatInterval = null; }
			if (COMYLI.highPrecisionTimeout) { clearTimeout(COMYLI.highPrecisionTimeout); COMYLI.highPrecisionTimeout = null; }
		}
	};

	COMYLI.startHeartbeat = function (targetContainer) {
		var container = getSyncContainer(targetContainer);
		if (!container || !container.querySelector('.comyli-live-sync-btn')) return;
		var state = getSyncState(container);
		COMYLI.stopTimers(container);
		COMYLI.performHeartbeat(true, container);
		state.heartbeatInterval = setInterval(function () {
			COMYLI.performHeartbeat(false, container);
		}, 15000);
		COMYLI.heartbeatInterval = state.heartbeatInterval;
	};

	function buildSyncUrl(endpoint, container, env) {
		var urlObj;
		if (env && env.restUrl) {
			urlObj = new URL(env.restUrl + endpoint, window.location.origin);
			var currentParams = new URLSearchParams(window.location.search);
			currentParams.forEach(function (value, key) {
				if (key === 'action' || key === 'comyli_id' || key === 'comyli_ctx' || key === 'noInterface' || key === 'Y3N2' || key === 'aW1n') {
					return;
				}
				urlObj.searchParams.append(key, value);
			});
			if (env.postId) urlObj.searchParams.set('comyli_id', env.postId);
			if (env.ctx) urlObj.searchParams.set('comyli_ctx', env.ctx);
		} else {
			var uri = window.location.href;
			var hashIndex = uri.indexOf('#');
			if (hashIndex > -1) uri = uri.substring(0, hashIndex);
			urlObj = new URL(uri);
			urlObj.searchParams.set('action', endpoint);
		}
		var tbl = getActiveTableParam(container);
		if (tbl) urlObj.searchParams.set(base64url_encode('table'), tbl);
		return urlObj;
	}

	COMYLI.performHeartbeat = function (isInit, targetContainer) {
		if (document.hidden) return;
		var containers = targetContainer
			? [getSyncContainer(targetContainer)]
			: Array.from(document.querySelectorAll('.table.select.comyli')).filter(function (c) {
				return !!c.querySelector('.comyli-live-sync-btn') && getSyncState(c).mode === 'auto';
			});

		containers.forEach(function (container) {
			if (!container) return;
			var state = getSyncState(container);
			var env = getComyliEnv(container);
			var urlObj = buildSyncUrl('heartbeat', container, env);

			var xhr = new XMLHttpRequest();
			xhr.open('GET', urlObj.toString(), true);
			if (env && env.nonce) xhr.setRequestHeader('X-WP-Nonce', env.nonce);
			xhr.onreadystatechange = function () {
				if (this.readyState === 4 && this.status === 200) {
					state.errorCount = 0;
					var token = String(parseJsonTextResponse(this.responseText) || '').trim();
					if (token && !token.startsWith('<')) {
						if (isInit === true || state.lastKnownMaxTs === null) {
							state.lastKnownMaxTs = token;
							COMYLI.lastKnownMaxTs = token;
						} else if (token !== state.lastKnownMaxTs) {
							state.lastKnownMaxTs = token;
							COMYLI.lastKnownMaxTs = token;
							COMYLI.performLiveSync(container);
						}
					}
				}
			};
			xhr.send();
		});
	};

	COMYLI.performLiveSync = function (targetContainer) {
		if (!COMYLI.isReady) return;
		var container = getSyncContainer(targetContainer);
		if (!container) return;
		var state = getSyncState(container);
		if (state.inFlight) return;
		state.inFlight = true;

		var clientRows = {};
		container.querySelectorAll('.formEdit, .formView').forEach(function (row) {
			var ident = getRowIdentity(row);
			if (ident.pk !== '') {
				clientRows[ident.pk] = ident.lc;
			}
		});

		var env = getComyliEnv(container);
		var urlObj = buildSyncUrl('syncState', container, env);

		var xhr = new XMLHttpRequest();
		xhr.open('POST', urlObj.toString(), true);
		if (env && env.nonce) xhr.setRequestHeader('X-WP-Nonce', env.nonce);
		xhr.setRequestHeader('Content-Type', 'application/x-www-form-urlencoded');
		xhr.onreadystatechange = function () {
			if (this.readyState === 4) {
				state.inFlight = false;
				if (this.status === 200) {
					try {
						var data = JSON.parse(this.responseText);
						state.errorCount = 0;
						COMYLI.applySyncState(data, container);
					} catch (e) {
						state.errorCount++;
						console.error('Live-Sync Parsing Error', e);
					}
				} else {
					state.errorCount++;
					if (state.errorCount >= 3) {
						state.mode = 'off';
						COMYLI.syncMode = 'off';
						COMYLI.stopTimers(container);
						updateSyncBtnUi(container.querySelector('.comyli-live-sync-btn'), 'off');
						toast('Live-Sync wurde nach Verbindungsfehlern pausiert.');
					}
				}
			}
		};
		xhr.send('clientRows=' + encodeURIComponent(JSON.stringify(clientRows)));
	};

	COMYLI.applySyncState = function (data, targetContainer) {
		if (!data || data.error) return;
		var container = getSyncContainer(targetContainer);
		if (!container) return;

		var didMutate = false;

		if (data.delete && data.delete.length > 0) {
			var deleteIds = data.delete.map(String);
			container.querySelectorAll('.formEdit, .formView').forEach(function (row) {
				var ident = getRowIdentity(row);
				if (ident.pk !== '' && deleteIds.includes(ident.pk)) {
					row.remove();
					didMutate = true;
				}
			});
			updateBulkDelBtn(container);
		}

		if (data.upsert && data.upsert.length > 0) {
			var existingRows = container.querySelectorAll('.formEdit, .formView');
			data.upsert.forEach(function (upsertRow) {
				var targetId = String(upsertRow.id);
				var existingRow = null;
				existingRows.forEach(function (row) {
					var ident = getRowIdentity(row);
					if (ident.pk === targetId) {
						existingRow = row;
					}
				});

				if (existingRow) {
					if (existingRow.isSaving || existingRow.needsSave || existingRow.dataset.comyliDeleting === '1') return;

					var identExisting = getRowIdentity(existingRow);
					var serverTs = String(upsertRow.ts || '').replace(/\.\d+$/, '');
					if (serverTs === identExisting.lc) return;
					if (identExisting.lc && serverTs && serverTs < identExisting.lc) return;

					if (existingRow.contains(document.activeElement)) {
						existingRow.style.boxShadow = 'inset 0 0 0 2px #ef4444';
						existingRow.title = 'Ein Kollege hat diesen Datensatz gerade geändert! Bitte neu laden.';
					} else {
						var temp = document.createElement('div');
						temp.innerHTML = upsertRow.html;
						var newRow = temp.firstElementChild;
						if (newRow) {
							existingRow.replaceWith(newRow);
							newRow.style.backgroundColor = '#dcfce7';
							setTimeout(function () { newRow.style.backgroundColor = ''; }, 2000);
							didMutate = true;
						}
					}
				} else {
					var tempAdd = document.createElement('div');
					tempAdd.innerHTML = upsertRow.html;
					var newRowAdd = tempAdd.firstElementChild;
					if (newRowAdd) {
						var currentDataRows = container.querySelectorAll('.formEdit, .formView');
						var lastDataRow = currentDataRows.length ? currentDataRows[currentDataRows.length - 1] : null;
						if (lastDataRow && lastDataRow.parentNode === container) {
							lastDataRow.parentNode.insertBefore(newRowAdd, lastDataRow.nextSibling);
						} else {
							var addForms = container.querySelectorAll('.formAdd');
							var bottomFormAdd = addForms.length ? addForms[addForms.length - 1] : null;
							if (bottomFormAdd && bottomFormAdd.previousElementSibling && bottomFormAdd.previousElementSibling.classList.contains('comyli-colnames-row')) {
								container.appendChild(newRowAdd);
							} else if (bottomFormAdd) {
								container.insertBefore(newRowAdd, bottomFormAdd);
							} else {
								container.appendChild(newRowAdd);
							}
						}
						newRowAdd.style.backgroundColor = '#dcfce7';
						setTimeout(function () { newRowAdd.style.backgroundColor = ''; }, 2000);
						didMutate = true;
					}
				}
			});

			if (didMutate) {
				initRowElements(container);
				COMYLI.initSelect2(container);
				COMYLI.initCodeEditors(container);
				addAjaxTo(container.getElementsByClassName('formEdit'));
			}
		}
	};

	COMYLI.triggerActiveSync = function (targetContainer) {
		var container = getSyncContainer(targetContainer);
		if (!container || !container.querySelector('.comyli-live-sync-btn')) return;
		var state = getSyncState(container);
		if (state.mode !== 'auto') return;

		COMYLI.stopTimers(container);
		state.liveSyncInterval = setInterval(function () {
			COMYLI.performLiveSync(container);
		}, 10000);
		COMYLI.liveSyncInterval = state.liveSyncInterval;

		state.highPrecisionTimeout = setTimeout(function () {
			if (state.mode === 'auto') {
				updateSyncBtnUi(container.querySelector('.comyli-live-sync-btn'), 'auto');
				COMYLI.startHeartbeat(container);
			}
		}, 60000);
	};

	COMYLI.toggleLiveSync = function (btn) {
		var container = getSyncContainer(btn);
		var state = getSyncState(container);
		state.errorCount = 0;

		if (state.mode === 'auto') {
			state.mode = 'active';
			COMYLI.syncMode = 'active';
			updateSyncBtnUi(btn, 'active');
			COMYLI.stopTimers(container);
			state.liveSyncInterval = setInterval(function () {
				COMYLI.performLiveSync(container);
			}, 10000);
			COMYLI.liveSyncInterval = state.liveSyncInterval;
			COMYLI.performLiveSync(container);
		} else if (state.mode === 'active') {
			state.mode = 'off';
			COMYLI.syncMode = 'off';
			updateSyncBtnUi(btn, 'off');
			COMYLI.stopTimers(container);
		} else {
			state.mode = 'auto';
			COMYLI.syncMode = 'auto';
			updateSyncBtnUi(btn, 'auto');
			COMYLI.startHeartbeat(container);
		}
	};

	COMYLI.initLiveSyncContainer = function (container) {
		if (!container) return;
		var btn = container.querySelector('.comyli-live-sync-btn');
		if (!btn) return;
		var state = getSyncState(container);
		state.errorCount = 0;
		state.lastKnownMaxTs = null;
		COMYLI.stopTimers(container);
		updateSyncBtnUi(btn, state.mode);
		if (state.mode === 'auto') {
			COMYLI.startHeartbeat(container);
		} else if (state.mode === 'active') {
			state.liveSyncInterval = setInterval(function () {
				COMYLI.performLiveSync(container);
			}, 10000);
			COMYLI.performLiveSync(container);
		}
	};

	document.addEventListener('visibilitychange', function () {
		if (!document.hidden) {
			document.querySelectorAll('.table.select.comyli').forEach(function (c) {
				if (c.querySelector('.comyli-live-sync-btn') && getSyncState(c).mode === 'auto') {
					COMYLI.performHeartbeat(false, c);
				}
			});
		}
	});

	function bootstrapFrontend() {
		COMYLI.initTable(document);
		document.querySelectorAll('.table.select.comyli').forEach(function (c) {
			COMYLI.initLiveSyncContainer(c);
		});
	}

	if (document.readyState === 'interactive' || document.readyState === 'complete') {
		bootstrapFrontend();
	} else {
		document.addEventListener('DOMContentLoaded', bootstrapFrontend);
	}
	window.addEventListener('load', function () {
		COMYLI.initTable(document);
	});

})(window, document, typeof jQuery !== 'undefined' ? jQuery : null);