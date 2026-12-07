(function () {
	if (!window.AligeraAdmin) {
		return;
	}

	function post(action, extra) {
		var body = new FormData();
		body.append('action', action);
		body.append('nonce', AligeraAdmin.nonce);
		Object.keys(extra || {}).forEach(function (key) {
			body.append(key, extra[key]);
		});
		return fetch(AligeraAdmin.ajax, {
			method: 'POST',
			credentials: 'same-origin',
			body: body
		}).then(function (response) {
			return response.json();
		});
	}

	function esc(value) {
		return String(value == null ? '' : value).replace(/[&<>"']/g, function (char) {
			return {'&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;'}[char];
		});
	}

	function bytes(value) {
		var size = Number(value) || 0;
		if (size < 1024) {
			return size + ' B';
		}
		if (size < 1048576) {
			return (size / 1024).toFixed(1) + ' KB';
		}
		return (size / 1048576).toFixed(2) + ' MB';
	}

	var stop = false;

	function runBulk(force) {
		var progress = document.getElementById('aligera-progress');
		var bar = document.getElementById('aligera-bar');
		var status = document.getElementById('aligera-status');
		var log = document.getElementById('aligera-log');
		var stopButton = document.getElementById('aligera-stop');
		if (!progress) {
			return;
		}
		stop = false;
		progress.hidden = false;
		stopButton.hidden = false;
		log.innerHTML = '';
		status.textContent = 'Preparando la cola…';
		post('aligera_pending', {force: force ? '1' : '0'}).then(function (response) {
			if (!response || !response.success) {
				status.textContent = 'No se pudo leer la biblioteca.';
				stopButton.hidden = true;
				return;
			}
			var ids = response.data.ids || [];
			var index = 0;
			var errors = 0;
			if (!ids.length) {
				status.textContent = 'No hay fotos pendientes.';
				stopButton.hidden = true;
				return;
			}
			function next() {
				if (stop || index >= ids.length) {
					status.textContent = stop ? 'Detenido.' : 'Listo. ' + (ids.length - errors) + ' fotos revisadas.';
					stopButton.hidden = true;
					bar.style.width = '100%';
					if (!stop && errors === 0) {
						window.setTimeout(function () {
							window.location.reload();
						}, 700);
					}
					return;
				}
				status.textContent = 'Optimizando ' + (index + 1) + ' de ' + ids.length + '…';
				post('aligera_optimize', {id: String(ids[index]), force: force ? '1' : '0'}).then(function (step) {
					var item = document.createElement('li');
					if (step && step.success) {
						item.textContent = step.data.title + ' · −' + step.data.percent + '% · ' + bytes(step.data.before) + ' → ' + bytes(step.data.after);
					} else {
						errors += 1;
						item.textContent = 'No se pudo optimizar la imagen ' + ids[index] + '. ' + ((step && step.data && step.data.message) || '');
					}
					log.appendChild(item);
					index += 1;
					bar.style.width = Math.round((index / ids.length) * 100) + '%';
					next();
				}).catch(function () {
					errors += 1;
					index += 1;
					next();
				});
			}
			next();
		});
	}

	var runButton = document.getElementById('aligera-run');
	var rerunButton = document.getElementById('aligera-rerun');
	var stopControl = document.getElementById('aligera-stop');
	if (runButton) {
		runButton.addEventListener('click', function () {
			runBulk(false);
		});
	}
	if (rerunButton) {
		rerunButton.addEventListener('click', function () {
			if (window.confirm('Se parte de la copia original, si existe, para no comprimir dos veces. Puede tardar.')) {
				runBulk(true);
			}
		});
	}
	if (stopControl) {
		stopControl.addEventListener('click', function () {
			stop = true;
		});
	}

	document.addEventListener('click', function (event) {
		var optimize = event.target.closest('.aligera-one');
		if (optimize) {
			optimize.disabled = true;
			post('aligera_optimize', {id: optimize.getAttribute('data-id'), force: '0'}).then(function () {
				window.location.reload();
			});
		}
		var restore = event.target.closest('.aligera-restore');
		if (restore) {
			if (!window.confirm('Vas a volver a la foto original.')) {
				return;
			}
			restore.disabled = true;
			post('aligera_restore', {id: restore.getAttribute('data-id')}).then(function (response) {
				if (!response || !response.success) {
					window.alert((response && response.data && response.data.message) || 'No se pudo restaurar.');
					restore.disabled = false;
					return;
				}
				window.location.reload();
			});
		}
		var back = event.target.closest('.aligera-back');
		if (back) {
			back.disabled = true;
			post('aligera_quarantine_restore', {id: back.getAttribute('data-id')}).then(function (response) {
				if (!response || !response.success) {
					window.alert((response && response.data && response.data.message) || 'No se pudo devolver.');
					back.disabled = false;
					return;
				}
				window.location.reload();
			});
		}
		var purge = event.target.closest('.aligera-purge');
		if (purge) {
			if (!window.confirm('Esta foto se borra del todo y no se puede recuperar.')) {
				return;
			}
			purge.disabled = true;
			post('aligera_quarantine_purge', {id: purge.getAttribute('data-id')}).then(function () {
				window.location.reload();
			});
		}
	});

	var scanButton = document.getElementById('aligera-scan');
	if (scanButton) {
		scanButton.addEventListener('click', function () {
			var status = document.getElementById('aligera-scan-status');
			scanButton.disabled = true;
			status.textContent = 'Buscando…';
			function tick(cursor) {
				post('aligera_scan', {cursor: cursor}).then(function (response) {
					if (!response || !response.success) {
						status.textContent = (response && response.data && response.data.message) || 'La búsqueda falló.';
						scanButton.disabled = false;
						return;
					}
					status.textContent = response.data.message || '';
					if (!response.data.done) {
						tick('next');
						return;
					}
					renderScan(response.data.result || {unused: [], duplicates: [], total: 0});
					scanButton.disabled = false;
				}).catch(function () {
					status.textContent = 'La búsqueda se cortó. Pulsa otra vez.';
					scanButton.disabled = false;
				});
			}
			tick('');
		});
	}

	function renderScan(result) {
		var unusedPanel = document.getElementById('aligera-unused-panel');
		var duplicatePanel = document.getElementById('aligera-duplicate-panel');
		var unused = document.getElementById('aligera-unused');
		var duplicates = document.getElementById('aligera-duplicates');
		var status = document.getElementById('aligera-scan-status');
		unusedPanel.hidden = false;
		duplicatePanel.hidden = false;
		status.textContent = result.notice ? result.notice : ('Biblioteca: ' + result.total + ' fotos. Sin uso: ' + result.unused.length + '. Grupos repetidos: ' + result.duplicates.length + '.');
		var safe = result.safe !== false;
		var unusedGo = document.getElementById('aligera-unused-go');
		var unusedAll = document.getElementById('aligera-unused-all');
		if (unusedGo) {
			unusedGo.hidden = !safe;
		}
		if (unusedAll) {
			unusedAll.hidden = !safe;
		}
		if (!safe || !result.unused.length) {
			unused.innerHTML = '<p class="aligera-empty">' + (safe ? 'No hay fotos sin uso.' : 'Nada se ofrece para apartar.') + '</p>';
		} else {
			unused.innerHTML = result.unused.map(function (item) {
				return card(item, true, false);
			}).join('');
		}
		if (!result.duplicates.length) {
			duplicates.innerHTML = '<p class="aligera-empty">No hay archivos repetidos.</p>';
		} else {
			duplicates.innerHTML = result.duplicates.map(function (group) {
				var cards = group.items.map(function (item) {
					var marked = safe && !item.used && String(item.id) !== String(group.keep_id);
					return card(item, marked, !safe || !!item.used);
				}).join('');
				var action = safe ? '<button type="button" class="button button-primary aligera-group-go">Mover las marcadas a la papelera</button>' : '';
				return '<article class="aligera-group"><strong>' + group.items.length + ' copias del mismo archivo</strong><div class="aligera-grid">' + cards + '</div>' + action + '</article>';
			}).join('');
		}
	}

	function card(item, checked, disabled) {
		return '<label class="aligera-card"><input type="checkbox" class="aligera-pick" value="' + esc(item.id) + '"' + (checked && !disabled ? ' checked' : '') + (disabled ? ' disabled' : '') + '><img src="' + esc(item.thumb) + '" alt=""><strong>' + esc(item.title) + '</strong><span>' + esc(bytes(item.bytes)) + ' · ' + esc(item.date) + '</span>' + (item.used ? '<em class="aligera-badge is-used">En uso</em>' : '<em class="aligera-badge">Sin uso</em>') + '</label>';
	}

	function selectedIds(root) {
		return Array.prototype.map.call(root.querySelectorAll('.aligera-pick:checked'), function (input) {
			return input.value;
		});
	}

	function discard(ids) {
		if (!ids.length) {
			window.alert('No hay fotos seleccionadas.');
			return;
		}
		if (!window.confirm('Vas a apartar ' + ids.length + ' fotos. Siguen siendo la misma ficha y la misma dirección. Puedes devolverlas desde esta pantalla. No se borran del todo hasta que lo pidas.')) {
			return;
		}
		var pending = ids.slice();
		function chunk() {
			if (!pending.length) {
				window.location.reload();
				return;
			}
			post('aligera_discard', {ids: pending.splice(0, 20).join(',')}).then(function (response) {
				if (!response || !response.success) {
					window.alert((response && response.data && response.data.message) || 'No se pudo apartar.');
					return;
				}
				chunk();
			});
		}
		chunk();
	}

	var unusedGo = document.getElementById('aligera-unused-go');
	if (unusedGo) {
		unusedGo.addEventListener('click', function () {
			discard(selectedIds(document.getElementById('aligera-unused')));
		});
	}
	var unusedAll = document.getElementById('aligera-unused-all');
	if (unusedAll) {
		unusedAll.addEventListener('click', function () {
			document.querySelectorAll('#aligera-unused .aligera-pick').forEach(function (input) {
				input.checked = true;
			});
		});
	}
	document.addEventListener('click', function (event) {
		var button = event.target.closest('.aligera-group-go');
		if (!button) {
			return;
		}
		discard(selectedIds(button.parentNode));
	});

	var deleteBackups = document.getElementById('aligera-delete-backups');
	if (deleteBackups) {
		deleteBackups.addEventListener('click', function () {
			if (!window.confirm('Se borran las copias originales. Ya no podrás restaurar esas fotos.')) {
				return;
			}
			deleteBackups.disabled = true;
			post('aligera_delete_backups', {}).then(function (response) {
				var status = document.getElementById('aligera-backup-status');
				status.textContent = (response && response.success && response.data.message) || 'No se pudieron borrar.';
				deleteBackups.disabled = false;
			});
		});
	}
})();
