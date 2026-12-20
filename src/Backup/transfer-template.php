<?php
/**
 * Backupino Remote Server Transfer Script.
 *
 * Upload this file to an empty directory on your destination server and open it
 * in your browser to pull the backup archive and installer directly.
 *
 * @package Backupino
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.Security, WordPress.NamingConventions, WordPress.WP.GlobalVariablesOverride, WordPress.Arrays.ArrayDeclarationSpacing, Generic.WhiteSpace, Squiz.Commenting

declare( strict_types = 1 );

defined( 'ABSPATH' ) || exit;

if ( function_exists( 'set_time_limit' ) ) {
	// phpcs:ignore Squiz.PHP.DiscouragedFunctions.Discouraged -- Standalone transfer script runs outside WordPress.
	@set_time_limit( 0 );
}
@ignore_user_abort( true );

$backupino_raw_payload = '__BACKUPINO_TRANSFER_PAYLOAD__';
// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode
$backupino_cfg_json = base64_decode( $backupino_raw_payload, true );
$backupino_cfg      = is_string( $backupino_cfg_json ) ? json_decode( $backupino_cfg_json, true ) : null;

if ( ! is_array( $backupino_cfg ) || empty( $backupino_cfg['archive_url'] ) || empty( $backupino_cfg['installer_url'] ) || empty( $backupino_cfg['password_hash'] ) ) {
	http_response_code( 500 );
	echo 'Invalid transfer package configuration.';
	exit;
}

if ( session_status() === PHP_SESSION_NONE ) {
	$is_https = ( ! empty( $_SERVER['HTTPS'] ) && 'off' !== strtolower( (string) $_SERVER['HTTPS'] ) )
		|| ( isset( $_SERVER['SERVER_PORT'] ) && 443 === (int) $_SERVER['SERVER_PORT'] );
	@session_set_cookie_params(
		array(
			'lifetime' => 0,
			'path'     => '/',
			'secure'   => $is_https,
			'httponly' => true,
			'samesite' => 'Lax',
		)
	);
	@session_start();
}

$session_key = 'backupino_tr_auth_' . substr( hash( 'sha256', (string) $backupino_cfg['password_hash'] ), 0, 12 );
if ( empty( $_SESSION['backupino_tr_csrf'] ) ) {
	try {
		$_SESSION['backupino_tr_csrf'] = bin2hex( random_bytes( 16 ) );
	} catch ( \Throwable $e ) {
		$_SESSION['backupino_tr_csrf'] = sha1( uniqid( '', true ) );
	}
}
$csrf_token = (string) $_SESSION['backupino_tr_csrf'];

$lang = isset( $_GET['lang'] ) && in_array( $_GET['lang'], array( 'fa', 'en' ), true )
	? (string) $_GET['lang']
	: ( ! empty( $backupino_cfg['locale'] ) && 0 === strpos( (string) $backupino_cfg['locale'], 'fa' ) ? 'fa' : 'en' );

$is_fa = ( 'fa' === $lang );

function bk_tr_json( array $data, int $status = 200 ): void {
	http_response_code( $status );
	header( 'Content-Type: application/json; charset=UTF-8' );
	header( 'Cache-Control: no-store, no-cache, must-revalidate' );
	echo json_encode( $data );
	exit;
}

function bk_tr_esc( string $text ): string {
	return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
}

// Handle AJAX API requests.
if ( isset( $_POST['bk_action'] ) ) {
	$action = (string) $_POST['bk_action'];
	$sent_csrf = isset( $_POST['csrf'] ) ? (string) $_POST['csrf'] : '';
	if ( ! hash_equals( $csrf_token, $sent_csrf ) ) {
		bk_tr_json( array( 'ok' => false, 'error' => $is_fa ? 'توکن امنیتی نامعتبر است. صفحه را رفرش کنید.' : 'Invalid security token. Please refresh.' ), 403 );
	}

	if ( 'login' === $action ) {
		$pass = isset( $_POST['password'] ) ? (string) $_POST['password'] : '';
		if ( password_verify( $pass, (string) $backupino_cfg['password_hash'] ) ) {
			$_SESSION[ $session_key ] = true;
			bk_tr_json( array( 'ok' => true ) );
		}
		bk_tr_json( array( 'ok' => false, 'error' => $is_fa ? 'رمز دسترسی نادرست است.' : 'Incorrect access password.' ), 401 );
	}

	if ( empty( $_SESSION[ $session_key ] ) ) {
		bk_tr_json( array( 'ok' => false, 'error' => $is_fa ? 'نیاز به ورود مجدد.' : 'Authentication required.' ), 401 );
	}

	$cwd          = getcwd();
	$target_dir   = is_string( $cwd ) && '' !== $cwd ? $cwd : dirname( (string) ( $_SERVER['SCRIPT_FILENAME'] ?? '' ) );
	$archive_name = basename( (string) $backupino_cfg['archive_name'] );
	$archive_dest = $target_dir . '/' . $archive_name;
	$part_dest    = $target_dir . '/.' . $archive_name . '.part';
	$inst_dest    = $target_dir . '/installer.php';

	if ( 'check' === $action ) {
		$writable = is_writable( $target_dir );
		$fopen_ok = (bool) ini_get( 'allow_url_fopen' );
		$free     = function_exists( 'disk_free_space' ) ? @disk_free_space( $target_dir ) : false;
		$size     = (int) ( $backupino_cfg['archive_size'] ?? 0 );

		if ( ! $writable ) {
			bk_tr_json( array( 'ok' => false, 'error' => $is_fa ? 'پوشه فعلی قابل نوشتن نیست.' : 'Current directory is not writable.' ), 500 );
		}
		if ( ! $fopen_ok ) {
			bk_tr_json( array( 'ok' => false, 'error' => $is_fa ? 'قابلیت allow_url_fopen در PHP این سرور غیرفعال است.' : 'allow_url_fopen is disabled on this PHP host.' ), 500 );
		}
		if ( false !== $free && $size > 0 && $free < ( $size + 10485760 ) ) {
			bk_tr_json( array( 'ok' => false, 'error' => $is_fa ? 'فضای دیسک کافی در سرور مقصد وجود ندارد.' : 'Insufficient free disk space on destination server.' ), 500 );
		}

		// Reset any stale partial transfer if starting fresh.
		if ( ! empty( $_POST['fresh'] ) && is_file( $part_dest ) ) {
			@unlink( $part_dest );
		}

		bk_tr_json(
			array(
				'ok'           => true,
				'archive_name' => $archive_name,
				'archive_size' => $size,
				'offset'       => is_file( $part_dest ) ? (int) @filesize( $part_dest ) : 0,
			)
		);
	}

	if ( 'pull_chunk' === $action ) {
		$offset     = isset( $_POST['offset'] ) ? max( 0, (int) $_POST['offset'] ) : 0;
		$total_size = (int) ( $backupino_cfg['archive_size'] ?? 0 );
		$chunk_len  = 4194304; // 4 MiB chunks.

		if ( is_file( $archive_dest ) && $total_size > 0 && (int) @filesize( $archive_dest ) === $total_size ) {
			bk_tr_json( array( 'ok' => true, 'done' => true, 'offset' => $total_size ) );
		}

		$end     = $total_size > 0 ? min( $total_size - 1, $offset + $chunk_len - 1 ) : ( $offset + $chunk_len - 1 );
		$headers = "User-Agent: Backupino-Transfer/1.1\r\nRange: bytes={$offset}-{$end}\r\n";
		$ctx     = stream_context_create(
			array(
				'http' => array(
					'method'          => 'GET',
					'header'          => $headers,
					'timeout'         => 60,
					'follow_location' => 1,
				),
				'ssl'  => array(
					'verify_peer'      => true,
					'verify_peer_name' => true,
				),
			)
		);

		$remote = @fopen( (string) $backupino_cfg['archive_url'], 'rb', false, $ctx );
		if ( false === $remote ) {
			// Retry once with relaxed SSL verify for self-signed/local migration targets.
			$ctx_relaxed = stream_context_create(
				array(
					'http' => array(
						'method'          => 'GET',
						'header'          => $headers,
						'timeout'         => 60,
						'follow_location' => 1,
					),
					'ssl'  => array(
						'verify_peer'      => false,
						'verify_peer_name' => false,
					),
				)
			);
			$remote = @fopen( (string) $backupino_cfg['archive_url'], 'rb', false, $ctx_relaxed );
		}

		if ( false === $remote ) {
			bk_tr_json( array( 'ok' => false, 'error' => $is_fa ? 'امکان اتصال به سرور مبدا برای دریافت بسته وجود ندارد.' : 'Could not connect to source server to download archive.' ), 502 );
		}

		$meta       = stream_get_meta_data( $remote );
		$resp_heads = isset( $meta['wrapper_data'] ) && is_array( $meta['wrapper_data'] ) ? implode( "\n", $meta['wrapper_data'] ) : '';
		$is_206     = ( false !== stripos( $resp_heads, '206 Partial Content' ) || false !== stripos( $resp_heads, 'Content-Range:' ) );

		if ( ! $is_206 && $offset > 0 ) {
			// Source server ignored Range header and sent full file; restart cleanly at 0.
			$offset = 0;
		}

		$mode  = ( 0 === $offset ) ? 'wb' : 'ab';
		$local = @fopen( $part_dest, $mode );
		if ( false === $local ) {
			fclose( $remote );
			bk_tr_json( array( 'ok' => false, 'error' => $is_fa ? 'امکان ایجاد فایل موقت روی دیسک وجود ندارد.' : 'Unable to write partial archive file on disk.' ), 500 );
		}

		$written = 0;
		while ( ! feof( $remote ) ) {
			$buf = fread( $remote, 65536 );
			if ( false === $buf || '' === $buf ) {
				break;
			}
			$w = fwrite( $local, $buf );
			if ( false === $w ) {
				fclose( $local );
				fclose( $remote );
				bk_tr_json( array( 'ok' => false, 'error' => $is_fa ? 'خطا در نوشتن داده روی دیسک سرور مقصد.' : 'Disk write error on destination server.' ), 500 );
			}
			$written += $w;
		}

		fclose( $local );
		fclose( $remote );

		clearstatcache( true, $part_dest );
		$current_size = (int) @filesize( $part_dest );
		$finished     = ( $total_size > 0 && $current_size >= $total_size ) || ( ! $is_206 && $written > 0 );

		if ( $finished ) {
			@rename( $part_dest, $archive_dest );
			bk_tr_json( array( 'ok' => true, 'done' => true, 'offset' => $current_size ) );
		}

		bk_tr_json( array( 'ok' => true, 'done' => false, 'offset' => $current_size ) );
	}

	if ( 'pull_installer' === $action ) {
		$ctx = stream_context_create(
			array(
				'http' => array(
					'method'          => 'GET',
					'header'          => "User-Agent: Backupino-Transfer/1.1\r\n",
					'timeout'         => 45,
					'follow_location' => 1,
				),
				'ssl'  => array(
					'verify_peer'      => false,
					'verify_peer_name' => false,
				),
			)
		);
		$code = @file_get_contents( (string) $backupino_cfg['installer_url'], false, $ctx );
		if ( false === $code || false === strpos( $code, 'BACKUPINO_INSTALLER' ) ) {
			bk_tr_json( array( 'ok' => false, 'error' => $is_fa ? 'دریافت فایل نصاب (installer.php) ناموفق بود.' : 'Failed to download standalone installer.php.' ), 502 );
		}

		if ( false === @file_put_contents( $inst_dest, $code ) ) {
			bk_tr_json( array( 'ok' => false, 'error' => $is_fa ? 'امکان ذخیره فایل installer.php وجود ندارد.' : 'Failed to write installer.php on disk.' ), 500 );
		}

		bk_tr_json( array( 'ok' => true ) );
	}

	if ( 'cleanup' === $action ) {
		if ( is_file( $part_dest ) ) {
			@unlink( $part_dest );
		}
		@unlink( __FILE__ );
		bk_tr_json( array( 'ok' => true, 'redirect' => 'installer.php' ) );
	}

	bk_tr_json( array( 'ok' => false, 'error' => 'Unknown action.' ), 400 );
}

$is_authed   = ! empty( $_SESSION[ $session_key ] );
$site_origin = (string) ( $backupino_cfg['source_site'] ?? '' );
$pkg_name    = (string) ( $backupino_cfg['archive_name'] ?? '' );
$pkg_size    = (int) ( $backupino_cfg['archive_size'] ?? 0 );
$size_mb     = $pkg_size > 0 ? number_format( $pkg_size / 1048576, 2 ) . ' MB' : '—';
?>
<!DOCTYPE html>
<html lang="<?php echo $is_fa ? 'fa' : 'en'; ?>" dir="<?php echo $is_fa ? 'rtl' : 'ltr'; ?>">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title><?php echo $is_fa ? 'انتقال مستقیم بکاپینو' : 'Backupino Server Transfer'; ?></title>
<style>
	* { box-sizing: border-box; }
	body { margin: 0; font-family: system-ui, -apple-system, "Segoe UI", Tahoma, sans-serif; background: #f1f5f9; color: #0f172a; display: flex; align-items: center; justify-content: center; min-height: 100vh; padding: 16px; }
	.card { width: 100%; max-width: 560px; background: #ffffff; border: 1px solid #e2e8f0; border-radius: 14px; padding: 28px; box-shadow: 0 10px 25px rgba(15, 23, 42, 0.08); }
	.head { display: flex; align-items: center; justify-content: space-between; gap: 12px; margin-bottom: 18px; padding-bottom: 14px; border-bottom: 1px solid #f1f5f9; }
	.brand { display: flex; align-items: center; gap: 10px; font-weight: 800; font-size: 19px; color: #0f172a; }
	.badge { font-size: 11px; font-weight: 700; padding: 2px 9px; border-radius: 999px; background: #dbeafe; color: #1d4ed8; }
	.lang a { font-size: 12px; text-decoration: none; color: #475569; padding: 4px 8px; border-radius: 6px; border: 1px solid #e2e8f0; }
	.lang a.active { background: #2563eb; color: #fff; border-color: #2563eb; }
	.meta { background: #f8fafc; border: 1px solid #e2e8f0; border-radius: 8px; padding: 12px 14px; font-size: 13px; margin-bottom: 18px; line-height: 1.7; }
	.meta code { direction: ltr; unicode-bidi: embed; background: #e2e8f0; padding: 1px 6px; border-radius: 4px; font-size: 12px; word-break: break-all; }
	label { display: block; font-size: 13px; font-weight: 600; margin-bottom: 6px; }
	input[type="password"] { width: 100%; padding: 10px 12px; border: 1px solid #cbd5e1; border-radius: 8px; font-size: 14px; margin-bottom: 14px; }
	.btn { display: inline-flex; align-items: center; justify-content: center; width: 100%; padding: 11px 16px; border: none; border-radius: 8px; background: #2563eb; color: #fff; font-size: 14px; font-weight: 700; cursor: pointer; transition: background 0.15s; text-decoration: none; }
	.btn:hover { background: #1d4ed8; }
	.btn:disabled { opacity: 0.6; cursor: not-allowed; }
	.btn-success { background: #16a34a; }
	.btn-success:hover { background: #15803d; }
	.bar { height: 12px; background: #e2e8f0; border-radius: 999px; overflow: hidden; margin: 14px 0 8px; }
	.fill { height: 100%; width: 0%; background: linear-gradient(90deg, #2563eb, #06b6d4); transition: width 0.25s; }
	.status { font-size: 13px; color: #334155; margin-bottom: 14px; min-height: 20px; }
	.err { padding: 10px 12px; border-radius: 8px; background: #fef2f2; border: 1px solid #fecaca; color: #b91c1c; font-size: 13px; margin-bottom: 14px; display: none; }
</style>
</head>
<body>
<div class="card">
	<div class="head">
		<div class="brand">
			<span>Backupino</span>
			<span class="badge"><?php echo $is_fa ? 'انتقال سرور' : 'Server Transfer'; ?></span>
		</div>
		<div class="lang">
			<a href="?lang=fa" class="<?php echo $is_fa ? 'active' : ''; ?>">فارسی</a>
			<a href="?lang=en" class="<?php echo ! $is_fa ? 'active' : ''; ?>">English</a>
		</div>
	</div>

	<div class="meta">
		<div><strong><?php echo $is_fa ? 'سرور مبدا:' : 'Source Site:'; ?></strong> <code><?php echo bk_tr_esc( $site_origin ); ?></code></div>
		<div><strong><?php echo $is_fa ? 'بسته پشتیبان:' : 'Package:'; ?></strong> <code><?php echo bk_tr_esc( $pkg_name ); ?></code> (<?php echo bk_tr_esc( $size_mb ); ?>)</div>
	</div>

	<div class="err" id="bk-err"></div>

	<?php if ( ! $is_authed ) : ?>
		<form id="bk-login-form">
			<label for="bk-pass"><?php echo $is_fa ? 'رمز امنیتی اسکریپت انتقال را وارد کنید:' : 'Enter Transfer Access Password:'; ?></label>
			<input type="password" id="bk-pass" required autocomplete="current-password" placeholder="••••••••">
			<button type="submit" class="btn" id="bk-login-btn"><?php echo $is_fa ? 'ورود و ادامه' : 'Verify & Continue'; ?></button>
		</form>
	<?php else : ?>
		<div id="bk-transfer-panel">
			<div class="bar"><div class="fill" id="bk-fill"></div></div>
			<div class="status" id="bk-status"><?php echo $is_fa ? 'آماده دریافت مستقیم فایل بکاپ و نصاب از سرور مبدا...' : 'Ready to pull backup archive and installer from source server...'; ?></div>
			<button type="button" class="btn" id="bk-start-btn"><?php echo $is_fa ? 'شروع انتقال مستقیم' : 'Start Direct Transfer'; ?></button>
			<button type="button" class="btn btn-success" id="bk-launch-btn" style="display:none;"><?php echo $is_fa ? 'پاکسازی اسکریپت انتقال و باز کردن نصاب (installer.php)' : 'Delete Transfer Script & Launch installer.php'; ?></button>
		</div>
	<?php endif; ?>
</div>

<script>
(function(){
	var csrf = <?php echo json_encode( $csrf_token ); ?>;
	var isFa = <?php echo $is_fa ? 'true' : 'false'; ?>;
	var errBox = document.getElementById('bk-err');

	function showErr(msg) {
		errBox.textContent = msg;
		errBox.style.display = 'block';
	}
	function clearErr() {
		errBox.style.display = 'none';
	}
	function post(action, params) {
		var body = new URLSearchParams();
		body.set('bk_action', action);
		body.set('csrf', csrf);
		if (params) {
			Object.keys(params).forEach(function(k){ body.set(k, String(params[k])); });
		}
		return fetch(window.location.href, { method: 'POST', body: body, credentials: 'same-origin' })
			.then(function(r){ return r.json(); })
			.then(function(res){
				if (!res || !res.ok) {
					throw new Error((res && res.error) ? res.error : 'Request failed');
				}
				return res;
			});
	}

	var loginForm = document.getElementById('bk-login-form');
	if (loginForm) {
		loginForm.addEventListener('submit', function(e){
			e.preventDefault();
			clearErr();
			var btn = document.getElementById('bk-login-btn');
			btn.disabled = true;
			post('login', { password: document.getElementById('bk-pass').value })
				.then(function(){ window.location.reload(); })
				.catch(function(err){ btn.disabled = false; showErr(err.message); });
		});
		return;
	}

	var startBtn = document.getElementById('bk-start-btn');
	var launchBtn = document.getElementById('bk-launch-btn');
	var fill = document.getElementById('bk-fill');
	var status = document.getElementById('bk-status');

	function pullChunks(offset, total) {
		return post('pull_chunk', { offset: offset }).then(function(res){
			var pct = total > 0 ? Math.min(95, Math.round((res.offset / total) * 95)) : 50;
			fill.style.width = pct + '%';
			var mb = (res.offset / 1048576).toFixed(2);
			var totalMb = total > 0 ? (total / 1048576).toFixed(2) : '?';
			status.textContent = (isFa ? 'در حال دریافت آرشیو: ' : 'Downloading archive: ') + mb + ' / ' + totalMb + ' MB (' + pct + '%)';
			if (res.done) {
				return res;
			}
			return pullChunks(res.offset, total);
		});
	}

	startBtn.addEventListener('click', function(){
		clearErr();
		startBtn.disabled = true;
		status.textContent = isFa ? 'در حال بررسی پیش‌نیازهای سرور مقصد...' : 'Checking destination environment...';
		post('check', { fresh: 1 })
			.then(function(info){
				return pullChunks(0, info.archive_size || 0);
			})
			.then(function(){
				fill.style.width = '96%';
				status.textContent = isFa ? 'در حال دریافت فایل نصاب (installer.php)...' : 'Downloading installer.php...';
				return post('pull_installer');
			})
			.then(function(){
				fill.style.width = '100%';
				status.textContent = isFa ? 'انتقال با موفقیت کامل شد! اکنون می‌توانید اسکریپت انتقال را پاک کرده و نصاب را اجرا کنید.' : 'Transfer complete! You can now remove this transfer script and launch the installer.';
				startBtn.style.display = 'none';
				launchBtn.style.display = 'inline-flex';
			})
			.catch(function(err){
				startBtn.disabled = false;
				showErr(err.message);
			});
	});

	launchBtn.addEventListener('click', function(){
		clearErr();
		launchBtn.disabled = true;
		post('cleanup').then(function(res){
			window.location.href = res.redirect || 'installer.php';
		}).catch(function(){
			window.location.href = 'installer.php';
		});
	});
})();
</script>
</body>
</html>
