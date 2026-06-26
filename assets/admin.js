(function () {
	'use strict';

	var data = window.SWOData || {};

	var state = {
		busy: false,
		processing: false,
		rollingBack: false,
		session: { count: 0, savedKb: 0, target: 0, within: 0, best: 0, skipped: 0, error: 0 }
	};

	var els = {
		app: document.querySelector('.swo-app'),
		stats: document.getElementById('swo-stats'),
		saved: document.getElementById('swo-saved'),
		log: document.getElementById('swo-log'),
		results: document.getElementById('swo-results'),
		sessionSummary: document.getElementById('swo-session-summary'),
		message: document.getElementById('swo-message'),
		paused: document.getElementById('swo-paused-state'),
		progress: document.getElementById('swo-progress-bar'),
		progressTrack: document.querySelector('.swo-progress'),
		progressLabel: document.getElementById('swo-progress-label'),
		scan: document.getElementById('swo-scan'),
		process: document.getElementById('swo-process'),
		pause: document.getElementById('swo-pause'),
		resume: document.getElementById('swo-resume'),
		rollback: document.getElementById('swo-rollback'),
		refresh: document.getElementById('swo-refresh'),
		filesystemStatus: document.getElementById('swo-filesystem-status'),
		filesystemRefresh: document.getElementById('swo-filesystem-refresh'),
		tabs: Array.prototype.slice.call(document.querySelectorAll('.swo-tab')),
		panels: Array.prototype.slice.call(document.querySelectorAll('.swo-tabpanel'))
	};

	if (!data.restUrl) {
		showLoadError(data.strings && data.strings.loadingFailed ? data.strings.loadingFailed : 'The optimizer UI could not load.');
		return;
	}

	var root = data.restUrl.replace(/\/$/, '');
	var nonce = data.nonce || '';

	/* ---------- helpers ---------- */

	function number(value) {
		return Number(value || 0).toLocaleString();
	}

	function formatKb(kb) {
		kb = Number(kb || 0);
		if (kb >= 1024) {
			return (kb / 1024).toFixed(kb >= 10240 ? 0 : 1) + ' MB';
		}
		return Math.round(kb) + ' KB';
	}

	function escapeHtml(value) {
		return String(value == null ? '' : value)
			.replace(/&/g, '&amp;')
			.replace(/</g, '&lt;')
			.replace(/>/g, '&gt;')
			.replace(/"/g, '&quot;')
			.replace(/'/g, '&#039;');
	}

	function request(path, method, body) {
		var options = {
			method: method || 'GET',
			credentials: 'same-origin',
			headers: { 'X-WP-Nonce': nonce }
		};

		if (body) {
			options.headers['Content-Type'] = 'application/json';
			options.body = JSON.stringify(body);
		}

		return fetch(root + path, options).then(function (response) {
			return response.text().then(function (text) {
				var payload = {};

				if (text) {
					try {
						payload = JSON.parse(text);
					} catch (e) {
						throw new Error('Invalid optimizer response. Check WordPress debug logs for PHP output.');
					}
				}

				if (!response.ok) {
					throw new Error(payload && payload.message ? payload.message : 'Request failed.');
				}

				return payload;
			});
		});
	}

	function setMessage(message, isError) {
		if (!els.message) {
			return;
		}
		els.message.textContent = message || '';
		els.message.classList.toggle('swo-error', Boolean(isError));
	}

	function showLoadError(message) {
		setMessage(message, true);

		if (els.paused) {
			els.paused.textContent = 'UI error';
			els.paused.classList.add('is-paused');
		}
	}

	function setBusy(isBusy) {
		state.busy = isBusy;
		[els.scan, els.process, els.pause, els.resume, els.rollback, els.refresh, els.filesystemRefresh].forEach(function (button) {
			if (button) {
				button.disabled = isBusy;
			}
		});
	}

	function setIndeterminate(on, label) {
		if (els.progress) {
			els.progress.classList.toggle('is-indeterminate', Boolean(on));
			if (on) {
				els.progress.style.width = '';
			}
		}
		if (on && label && els.progressLabel) {
			els.progressLabel.textContent = label;
		}
	}

	/* ---------- tabs ---------- */

	function activateTab(name) {
		els.tabs.forEach(function (tab) {
			var active = tab.getAttribute('data-tab') === name;
			tab.classList.toggle('is-active', active);
			tab.setAttribute('aria-selected', active ? 'true' : 'false');
		});
		els.panels.forEach(function (panel) {
			panel.hidden = panel.getAttribute('data-panel') !== name;
		});
		try {
			window.localStorage.setItem('swoActiveTab', name);
		} catch (e) {}
	}

	els.tabs.forEach(function (tab) {
		tab.addEventListener('click', function () {
			activateTab(tab.getAttribute('data-tab'));
		});
	});

	(function restoreTab() {
		var saved = null;
		try {
			saved = window.localStorage.getItem('swoActiveTab');
		} catch (e) {}
		if (saved && document.getElementById('swo-panel-' + saved)) {
			activateTab(saved);
		}
	}());

	/* ---------- rendering ---------- */

	function setStat(key, value) {
		var node = els.stats && els.stats.querySelector('[data-stat="' + key + '"]');
		if (node) {
			node.textContent = number(value);
		}
	}

	function renderStatus(data) {
		if (!data) {
			return;
		}

		var counts = data.counts || {};
		setStat('supported_total', data.supported_total);
		setStat('queue_count', data.queue_count);
		setStat('optimized', counts.optimized);
		setStat('skipped', counts.skipped);
		setStat('error', counts.error);

		if (els.paused) {
			if (data.paused) {
				els.paused.textContent = 'Paused';
			} else if (state.processing || state.rollingBack) {
				els.paused.textContent = 'Working...';
			} else {
				els.paused.textContent = 'Ready';
			}
			els.paused.classList.toggle('is-paused', Boolean(data.paused));
			els.paused.classList.toggle('is-working', !data.paused && (state.processing || state.rollingBack));
			els.paused.classList.toggle('is-ready', !data.paused && !state.processing && !state.rollingBack);
		}

		if (els.pause && els.resume) {
			els.pause.hidden = Boolean(data.paused);
			els.resume.hidden = !data.paused;
		}

		updateProgress(data);
		renderLog(data.logs || []);
	}

	function updateProgress(data) {
		var counts = data.counts || {};
		var completed = Number(counts.optimized || 0) + Number(counts.skipped || 0) + Number(counts.error || 0);
		var queued = Number(data.queue_count || 0);
		var total = completed + queued;
		var percent = total > 0 ? Math.min(100, Math.round((completed / total) * 100)) : 0;

		if (els.progress && !els.progress.classList.contains('is-indeterminate')) {
			els.progress.style.width = percent + '%';
		}
		if (els.progressTrack) {
			els.progressTrack.setAttribute('aria-valuenow', String(percent));
		}
		if (els.progressLabel && !(els.progress && els.progress.classList.contains('is-indeterminate'))) {
			if (queued > 0) {
				els.progressLabel.textContent = number(completed) + ' / ' + number(total) + ' - ' + percent + '%';
			} else if (completed > 0) {
				els.progressLabel.textContent = 'Complete - ' + percent + '%';
			} else {
				els.progressLabel.textContent = 'Idle';
			}
		}
	}

	function renderLog(logs) {
		if (!els.log) {
			return;
		}
		if (!logs.length) {
			els.log.innerHTML = '<p>No activity yet.</p>';
			return;
		}
		els.log.innerHTML = logs.map(function (item) {
			return '<div class="swo-log-row swo-log-' + escapeHtml(item.level || 'info') + '">' +
				'<time>' + escapeHtml(item.time || '') + '</time>' +
				'<span>' + escapeHtml(item.level || 'info') + '</span>' +
				'<p>' + escapeHtml(item.message || '') + '</p>' +
			'</div>';
		}).join('');
	}

	function renderFilesystemStatus(status) {
		if (!els.filesystemStatus || !status) {
			return;
		}

		var ok = Boolean(status.ok);
		var issues = Array.isArray(status.issues) ? status.issues : [];
		var pluginDir = status.plugin_dir || {};
		var tempDir = status.upload_temp || {};
		var tracked = status.tracked_webp || {};
		var unexpected = Array.isArray(status.unexpected_entries) ? status.unexpected_entries : [];
		var development = Array.isArray(status.development_entries) ? status.development_entries : [];
		var lastReport = status.last_report || {};
		var html = '';

		html += '<div class="swo-fs-box ' + (ok ? 'is-ok' : 'is-warning') + '">';
		html += '<p class="swo-fs-heading"><strong>' + (ok ? 'Ready for WordPress deletion' : 'Needs attention before deletion') + '</strong></p>';

		if (issues.length) {
			html += '<ul class="swo-fs-issues">' + issues.map(function (issue) {
				return '<li>' + escapeHtml(issue) + '</li>';
			}).join('') + '</ul>';
		}

		html += '<dl class="swo-fs-details">';
		html += '<dt>Filesystem method</dt><dd>' + escapeHtml(status.filesystem_method || 'unknown') + '</dd>';
		html += '<dt>Plugin directory</dt><dd>' + escapeHtml(pluginDir.display || 'smart-webp-optimizer') + ' ' + (pluginDir.writable ? '(writable)' : '(not writable)') + '</dd>';
		html += '<dt>Upload temp files</dt><dd>' + number(tempDir.file_count || 0) + ' file(s)</dd>';
		html += '<dt>Tracked WebP files</dt><dd>' + number(tracked.existing || 0) + ' existing / ' + number(tracked.total || 0) + ' tracked</dd>';
		html += '</dl>';

		if (unexpected.length) {
			html += '<p class="description"><strong>Unexpected plugin-directory entries:</strong> ' + escapeHtml(unexpected.slice(0, 8).join(', ')) + '</p>';
		}

		if (development.length) {
			html += '<p class="description"><strong>Development entries present locally:</strong> ' + escapeHtml(development.join(', ')) + '</p>';
		}

		if (lastReport.failure_count) {
			html += '<p class="description"><strong>Last uninstall report:</strong> ' + number(lastReport.failure_count) + ' failure(s) recorded.</p>';
		}

		html += '</div>';
		els.filesystemStatus.innerHTML = html;
	}

	var TIER_LABEL = {
		target: '<= target',
		within_max: 'within max',
		best_effort: 'best effort',
		skipped: 'skipped',
		error: 'error'
	};

	function resultRow(item) {
		var tier = item.status === 'error' ? 'error' : (item.tier || 'target');
		var badge = TIER_LABEL[tier] || tier;
		var sizes;

		if (item.status === 'error') {
			sizes = '<span class="swo-result-sizes">' + escapeHtml(item.message || 'Failed') + '</span>';
		} else if (item.status === 'skipped') {
			sizes = '<span class="swo-result-sizes">' + escapeHtml(item.message || 'Skipped') + '</span>';
		} else {
			var detail = '';
			if (item.orig_kb && item.new_kb) {
				detail = number(item.orig_kb) + ' KB -> <b>' + number(item.new_kb) + ' KB</b>';
			}
			if (item.saved_kb > 0) {
				detail += (detail ? ' - ' : '') + 'saved ' + formatKb(item.saved_kb);
			}
			if (item.width && item.height) {
				detail += (detail ? ' - ' : '') + number(item.width) + 'x' + number(item.height) + ' px';
			}
			if (item.lossless) {
				detail += (detail ? ' - ' : '') + 'lossless';
			}
			if (item.files) {
				detail += (detail ? ' - ' : '') + number(item.files) + ' file' + (item.files === 1 ? '' : 's');
			}
			sizes = '<span class="swo-result-sizes">' + (detail || 'Optimized') + '</span>';
		}

		var row = document.createElement('div');
		row.className = 'swo-result';
		row.setAttribute('data-tier', tier);
		row.innerHTML =
			'<span class="swo-result-dot"></span>' +
			'<div class="swo-result-name">' + escapeHtml(item.name || ('#' + item.id)) + '</div>' +
			sizes +
			'<span class="swo-badge swo-badge-' + tier + '">' + escapeHtml(badge) + '</span>';
		return row;
	}

	function pushResults(processed) {
		if (!els.results || !processed || !processed.length) {
			return;
		}

		var emptyNode = els.results.querySelector('.swo-empty');
		if (emptyNode) {
			emptyNode.remove();
		}

		processed.forEach(function (item) {
			state.session.count += 1;
			state.session.savedKb += Number(item.saved_kb || 0);
			if (item.status === 'error') {
				state.session.error += 1;
			} else if (item.status === 'skipped') {
				state.session.skipped += 1;
			} else if (item.tier === 'within_max') {
				state.session.within += 1;
			} else if (item.tier === 'best_effort') {
				state.session.best += 1;
			} else {
				state.session.target += 1;
			}
			els.results.insertBefore(resultRow(item), els.results.firstChild);
		});

		// Cap the DOM list so long runs stay responsive.
		while (els.results.children.length > 200) {
			els.results.removeChild(els.results.lastChild);
		}

		if (els.saved) {
			els.saved.textContent = formatKb(state.session.savedKb);
		}

		if (els.sessionSummary) {
			var s = state.session;
			els.sessionSummary.hidden = false;
			els.sessionSummary.textContent = s.count + ' processed - ' +
				s.target + ' on target - ' + s.within + ' within max - ' +
				s.skipped + ' skipped - ' + s.error + ' errors';
		}
	}

	function refreshStatus() {
		return request('/status').then(renderStatus);
	}

	function refreshFilesystemStatus() {
		if (!els.filesystemStatus) {
			return Promise.resolve();
		}

		els.filesystemStatus.classList.add('is-loading');

		return request('/filesystem-status')
			.then(function (status) {
				renderFilesystemStatus(status);
				return status;
			})
			.finally(function () {
				els.filesystemStatus.classList.remove('is-loading');
			});
	}

	/* ---------- actions ---------- */

	function scan() {
		setBusy(true);
		setIndeterminate(true, 'Scanning...');
		setMessage('Scanning the Media Library...');

		request('/scan', 'POST', { force: false })
			.then(function (data) {
				setIndeterminate(false);
				renderStatus(data);
				var queued = Number(data.queue_count || 0);
				if (queued > 0) {
					setMessage('Scan complete - ' + number(queued) + ' image(s) queued. Click "Optimize Queue" to start.');
				} else {
					setMessage('Scan complete - nothing new to optimize. Use "Rollback all" first to re-process existing images.');
				}
			})
			.catch(function (error) {
				setIndeterminate(false);
				setMessage(error.message, true);
			})
			.finally(function () {
				setBusy(false);
			});
	}

	function processQueue() {
		if (state.processing) {
			return;
		}

		state.processing = true;
		setBusy(true);
		setMessage('Optimizing queued images...');

		function next() {
			return request('/process', 'POST', { batch_size: 3 }).then(function (data) {
				pushResults(data.processed);
				renderStatus(data);

				if (data.paused) {
					setMessage('Optimization paused.');
					return;
				}
				if (Number(data.queue_count || 0) <= 0) {
					setMessage('Queue complete - saved ' + formatKb(state.session.savedKb) + ' across ' + number(state.session.count) + ' image(s) this run.');
					return;
				}
				return next();
			});
		}

		next()
			.catch(function (error) {
				setMessage(error.message, true);
			})
			.finally(function () {
				state.processing = false;
				setBusy(false);
				refreshStatus();
			});
	}

	function setPaused(paused) {
		setBusy(true);
		setMessage(paused ? 'Pausing...' : 'Resuming...');

		request('/pause', 'POST', { paused: paused })
			.then(function (data) {
				renderStatus(data);
				setMessage(paused ? 'Optimization paused.' : 'Optimization resumed.');
			})
			.catch(function (error) {
				setMessage(error.message, true);
			})
			.finally(function () {
				setBusy(false);
			});
	}

	function rollbackAll() {
		if (state.rollingBack) {
			return;
		}
		if (!window.confirm('Roll back all optimized images to their original files and URLs?')) {
			return;
		}

		state.rollingBack = true;
		setBusy(true);
		setIndeterminate(true, 'Rolling back...');
		setMessage('Rolling back optimized images...');

		var failedTotal = 0;
		var lastError = '';

		function finish() {
			if (failedTotal > 0) {
				setMessage(failedTotal + ' image(s) could not be rolled back' + (lastError ? ': ' + lastError : '.'), true);
			} else {
				setMessage('Rollback complete.');
			}
		}

		function next() {
			return request('/rollback', 'POST', { batch_size: 3 }).then(function (data) {
				renderStatus(data);
				if (data.failed && data.failed.length) {
					failedTotal += data.failed.length;
					lastError = data.last_error || lastError;
				}
				var optimized = data.counts && data.counts.optimized ? Number(data.counts.optimized) : 0;
				var rolledBack = data.rolled_back && data.rolled_back.length ? data.rolled_back.length : 0;
				// Stop when nothing remains, or when a batch made no progress (only failures left).
				if (optimized <= 0 || rolledBack <= 0) {
					finish();
					return;
				}
				return next();
			});
		}

		next()
			.catch(function (error) {
				setMessage(error.message, true);
			})
			.finally(function () {
				state.rollingBack = false;
				setIndeterminate(false);
				setBusy(false);
				refreshStatus();
			});
	}

	/* ---------- wiring ---------- */

	if (els.scan) { els.scan.addEventListener('click', scan); }
	if (els.process) { els.process.addEventListener('click', processQueue); }
	if (els.pause) { els.pause.addEventListener('click', function () { setPaused(true); }); }
	if (els.resume) { els.resume.addEventListener('click', function () { setPaused(false); }); }
	if (els.rollback) { els.rollback.addEventListener('click', rollbackAll); }
	if (els.refresh) {
		els.refresh.addEventListener('click', function () {
			setBusy(true);
			refreshStatus()
				.catch(function (error) { setMessage(error.message, true); })
				.finally(function () { setBusy(false); });
		});
	}
	if (els.filesystemRefresh) {
		els.filesystemRefresh.addEventListener('click', function () {
			setBusy(true);
			refreshFilesystemStatus()
				.then(function (status) {
					if (status && status.ok) {
						setMessage('Deletion readiness check passed.');
					} else {
						setMessage('Deletion readiness needs attention. Review the settings panel details.', true);
					}
				})
				.catch(function (error) { setMessage(error.message, true); })
				.finally(function () { setBusy(false); });
		});
	}

	if (data.webpSupported === false) {
		[els.scan, els.process].forEach(function (button) {
			if (button) { button.disabled = true; }
		});
		setMessage((data.strings && data.strings.webpUnsupported) || 'WebP is not supported on this server.', true);
	} else {
		refreshStatus().catch(function (error) {
			setMessage(error.message, true);
		});
	}
}());
