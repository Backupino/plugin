(function () {
	document.addEventListener('DOMContentLoaded', function () {
		var btn = document.getElementById('backupino-download-both');
		if (btn) {
			btn.addEventListener('click', function (e) {
				e.preventDefault();
				var archiveUrl = btn.getAttribute('data-archive-url');
				var installerUrl = btn.getAttribute('data-installer-url');

				if (archiveUrl) {
					var f1 = document.createElement('iframe');
					f1.style.display = 'none';
					document.body.appendChild(f1);
					f1.src = archiveUrl;
				}

				if (installerUrl) {
					setTimeout(function () {
						var f2 = document.createElement('iframe');
						f2.style.display = 'none';
						document.body.appendChild(f2);
						f2.src = installerUrl;
					}, 1200);
				}
			});
		}

		var trBtn = document.getElementById('backupino-generate-transfer');
		var trModal = document.getElementById('backupino-transfer-modal');
		if (!trBtn || !trModal) {
			return;
		}

		var i18n = (window.BackupinoDownload && window.BackupinoDownload.strings) || {};
		var trPass = document.getElementById('backupino-transfer-pass');
		var trLink = document.getElementById('backupino-transfer-download');
		var trCopy = document.getElementById('backupino-transfer-copy');
		var trClose1 = document.getElementById('backupino-transfer-close');
		var trClose2 = document.getElementById('backupino-transfer-close-btn');

		var closeModal = function () {
			trModal.style.display = 'none';
		};
		if (trClose1) {
			trClose1.addEventListener('click', closeModal);
		}
		if (trClose2) {
			trClose2.addEventListener('click', closeModal);
		}
		trModal.addEventListener('click', function (e) {
			if (e.target === trModal) {
				closeModal();
			}
		});

		if (trCopy && trPass) {
			var copyOrig = trCopy.textContent;
			var copyTimer = null;
			trCopy.addEventListener('click', function () {
				if (!trPass.value) {
					return;
				}
				if (navigator.clipboard && navigator.clipboard.writeText) {
					navigator.clipboard.writeText(trPass.value);
				} else {
					trPass.select();
					document.execCommand('copy');
				}
				if (copyTimer) {
					clearTimeout(copyTimer);
				}
				trCopy.textContent = '✓ ' + (i18n.copiedShort || 'Copied!');
				trCopy.classList.add('is-copied');
				copyTimer = setTimeout(function () {
					trCopy.textContent = copyOrig;
					trCopy.classList.remove('is-copied');
				}, 2000);
			});
		}

		var origBtnText = trBtn.innerHTML;
		trBtn.addEventListener('click', function () {
			var url = trBtn.getAttribute('data-transfer-url') || (window.BackupinoDownload && window.BackupinoDownload.transferUrl) || '';
			if (!url) {
				return;
			}
			trBtn.disabled = true;
			trBtn.textContent = i18n.generating || 'Generating…';
			fetch(url, { credentials: 'same-origin' })
				.then(function (r) {
					return r.json();
				})
				.then(function (res) {
					if (!res || !res.ok) {
						throw new Error((res && res.message) || i18n.failed || 'Could not generate transfer script.');
					}
					if (trPass) {
						trPass.value = res.password || '';
					}
					if (trLink) {
						trLink.setAttribute('href', res.download_url || '#');
					}
					trModal.style.display = 'flex';
					if (res.download_url) {
						var f = document.createElement('iframe');
						f.style.display = 'none';
						f.src = res.download_url;
						document.body.appendChild(f);
						setTimeout(function () {
							if (f.parentNode) {
								f.parentNode.removeChild(f);
							}
						}, 8000);
					}
				})
				.catch(function (err) {
					window.alert(err.message || i18n.failed || 'Could not generate transfer script.');
				})
				.then(function () {
					trBtn.disabled = false;
					trBtn.innerHTML = origBtnText;
				});
		});
	});
})();
