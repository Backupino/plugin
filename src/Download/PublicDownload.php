<?php
/**
 * Public download endpoint.
 *
 * @package Backupino
 */

declare( strict_types = 1 );

namespace Backupino\Download;

defined( 'ABSPATH' ) || exit;

use Backupino\Core\Capabilities;
use Backupino\Plugin;
use Backupino\Support\Bytes;
use Backupino\Support\Dates;
use Backupino\Support\Fs;

/**
 * Serves package downloads through authenticated, permanent URLs.
 */
final class PublicDownload {

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( 'init', array( self::class, 'maybe_serve' ), 5 );
	}

	/**
	 * Serve the request when the query flag is present.
	 *
	 * @return void
	 */
	public static function maybe_serve(): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- routing flag, not a state change.
		if ( ! isset( $_GET[ DownloadLink::QUERY ] ) ) {
			return;
		}

		$plugin = Plugin::instance();
		$link   = $plugin->download_link();

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$key = isset( $_GET[ DownloadLink::KEY_QUERY ] ) ? sanitize_text_field( wp_unslash( (string) $_GET[ DownloadLink::KEY_QUERY ] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$transfer_token = isset( $_GET['backupino_transfer'] ) ? sanitize_key( wp_unslash( (string) $_GET['backupino_transfer'] ) ) : '';
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$target = sanitize_file_name( wp_unslash( (string) $_GET[ DownloadLink::QUERY ] ) );
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended
		$file_type = isset( $_GET['file'] ) ? sanitize_key( wp_unslash( (string) $_GET['file'] ) ) : '';

		$packages_dir = $plugin->paths()->packages();
		$archive_path = null;

		$ip_raw     = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['REMOTE_ADDR'] ) ) : '127.0.0.1';
		$rate_key   = 'backupino_dl_fails_' . md5( $ip_raw );
		$fail_count = function_exists( 'get_transient' ) ? (int) get_transient( $rate_key ) : 0;

		if ( $fail_count >= 5 ) {
			wp_die(
				esc_html__( 'Too many failed download attempts. Please try again in 10 minutes.', 'backupino' ),
				esc_html__( 'Too Many Requests', 'backupino' ),
				array( 'response' => 429 )
			);
		}

		if ( 'latest' === $target || '' === $target ) {
			$archive_path = ( new LatestPackage() )->find( $packages_dir );
		} else {
			$clean     = preg_replace( '/\.zip$/i', '', $target );
			$candidate = $packages_dir . '/' . $clean . '.zip';
			if ( is_readable( $candidate ) ) {
				$archive_path = $candidate;
			}
		}

		if ( '' !== $transfer_token ) {
			$transfer_data = function_exists( 'get_transient' ) ? get_transient( 'backupino_transfer_' . $transfer_token ) : false;
			$expected_stem = null !== $archive_path ? preg_replace( '/\.zip$/i', '', basename( (string) $archive_path ) ) : '';

			if (
				! is_array( $transfer_data ) ||
				empty( $transfer_data['package'] ) ||
				'' === $expected_stem ||
				! hash_equals( (string) $transfer_data['package'], (string) $expected_stem )
			) {
				if ( function_exists( 'set_transient' ) ) {
					$window = defined( 'MINUTE_IN_SECONDS' ) ? 10 * MINUTE_IN_SECONDS : 600;
					set_transient( $rate_key, $fail_count + 1, $window );
				}
				wp_die(
					esc_html__( 'This transfer token is invalid or has expired.', 'backupino' ),
					'',
					array( 'response' => 403 )
				);
			}

			if ( function_exists( 'delete_transient' ) && $fail_count > 0 ) {
				delete_transient( $rate_key );
			}

			$archive_path = (string) $archive_path;

			if ( 'meta' === $file_type ) {
				wp_send_json(
					array(
						'ok'           => true,
						'archive_name' => basename( $archive_path ),
						'archive_size' => Fs::size( $archive_path ),
					)
				);
			}
		} else {
			$policy = new AccessPolicy( $link );

			switch ( $policy->evaluate( $key, is_user_logged_in(), Capabilities::user_can_manage(), null !== $archive_path ) ) {
				case AccessPolicy::LOGIN:
					wp_safe_redirect( $link->login_url( $target, $file_type ) );
					exit;

				case AccessPolicy::FORBIDDEN:
					if ( function_exists( 'set_transient' ) ) {
						$window = defined( 'MINUTE_IN_SECONDS' ) ? 10 * MINUTE_IN_SECONDS : 600;
						set_transient( $rate_key, $fail_count + 1, $window );
					}
					wp_die(
						esc_html__( 'This download link is not valid.', 'backupino' ),
						'',
						array( 'response' => 403 )
					);
					break;

				case AccessPolicy::MISSING:
					wp_die(
						esc_html__( 'There is no backup ready to download yet.', 'backupino' ),
						'',
						array( 'response' => 404 )
					);
					break;
			}

			if ( function_exists( 'delete_transient' ) && $fail_count > 0 ) {
				delete_transient( $rate_key );
			}
		}

		$archive_path = (string) $archive_path;
		$installer_path = preg_replace( '/\.zip$/i', '-installer.php', $archive_path );

		// Direct transfer script generation/download (authenticated permanent link only, never via transfer token).
		if ( '' === $transfer_token && 'transfer' === $file_type ) {
			self::handle_transfer_request( $link, $archive_path, $target );
		}

		// Direct streaming requests.
		if ( 'installer' === $file_type ) {
			$builder = new \Backupino\Backup\InstallerBuilder();
			$code    = $builder->build_for_package( $archive_path, $plugin->settings() );
			if ( '' !== $code ) {
				$plugin->logger()->info(
					'Installer dynamically streamed through download link.',
					array(
						'user' => get_current_user_id(),
						'file' => 'installer.php',
					)
				);
				Fs::stream_string_download( $code, 'installer.php' );
			}

			if ( is_readable( $installer_path ) ) {
				$plugin->logger()->info(
					'Installer downloaded through download link.',
					array(
						'user' => get_current_user_id(),
						'file' => basename( $installer_path ),
					)
				);
				Fs::stream_download( $installer_path, 'installer.php' );
			}
			wp_die( esc_html__( 'Installer file not found.', 'backupino' ), '', array( 'response' => 404 ) );
		}

		if ( 'archive' === $file_type ) {
			$plugin->logger()->info(
				'Package archive downloaded through download link.',
				array(
					'user' => get_current_user_id(),
					'file' => basename( $archive_path ),
				)
			);
			Fs::stream_download( $archive_path );
		}

		// CLI agents like curl or wget get the archive directly.
		$user_agent = isset( $_SERVER['HTTP_USER_AGENT'] ) ? sanitize_text_field( wp_unslash( (string) $_SERVER['HTTP_USER_AGENT'] ) ) : '';
		if ( false !== stripos( $user_agent, 'curl' ) || false !== stripos( $user_agent, 'wget' ) ) {
			Fs::stream_download( $archive_path );
		}

		// Browser visit without specific file type: render clean download landing page offering BOTH files.
		self::render_download_page( $link, $archive_path, $installer_path, $target );
		exit;
	}

	/**
	 * Render the authenticated download landing page with options for both Archive and Installer.
	 *
	 * @param DownloadLink $link           Download link generator.
	 * @param string       $archive_path   Absolute path to the archive zip.
	 * @param string       $installer_path Absolute path to the installer php.
	 * @param string       $target         Target package name or 'latest'.
	 * @return void
	 */
	private static function render_download_page( DownloadLink $link, string $archive_path, string $installer_path, string $target ): void {
		$archive_name   = basename( $archive_path );
		$archive_size   = Bytes::format( Fs::size( $archive_path ) );
		$archive_time   = (int) @filemtime( $archive_path );
		$date_formatted = $archive_time > 0 ? Dates::format( $archive_time ) : '&mdash;';

		$archive_url   = $link->url( $target, 'archive' );
		$installer_url = $link->url( $target, 'installer' );
		$transfer_url  = $link->url( $target, 'transfer' );

		$is_rtl    = is_rtl();
		$default_tokens = array(
			'primary_color'   => '#0284c7',
			'primary_hover'   => '#0369a1',
			'secondary_color' => '#0f172a',
			'secondary_hover' => '#1e293b',
			'both_color'      => '#16a34a',
			'both_hover'      => '#15803d',
			'bg_color'        => '#f1f5f9',
			'card_bg'         => '#ffffff',
			'text_color'      => '#1e293b',
			'font_family'     => '-apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, Helvetica, Arial, sans-serif',
		);

		/**
		 * Filter the design tokens for the download landing page.
		 *
		 * @since 1.0.2
		 * @param array<string,string> $tokens Design tokens map.
		 */
		$filtered_tokens = apply_filters( 'backupino_design_tokens', $default_tokens );
		if ( ! is_array( $filtered_tokens ) ) {
			$filtered_tokens = $default_tokens;
		}

		$tokens = array();
		foreach ( $default_tokens as $t_key => $default_val ) {
			$raw_val = isset( $filtered_tokens[ $t_key ] ) ? (string) $filtered_tokens[ $t_key ] : $default_val;
			if ( 'font_family' === $t_key ) {
				$clean = preg_replace( '/[^a-zA-Z0-9\s,\-\'"]/', '', $raw_val );
				$tokens[ $t_key ] = ! empty( $clean ) ? $clean : $default_val;
			} else {
				$hex = sanitize_hex_color( $raw_val );
				$tokens[ $t_key ] = ! empty( $hex ) ? $hex : $default_val;
			}
		}

		$css_vars = sprintf(
			'--bk-primary:%1$s;--bk-primary-hover:%2$s;--bk-secondary:%3$s;--bk-secondary-hover:%4$s;--bk-both:%5$s;--bk-both-hover:%6$s;--bk-bg:%7$s;--bk-card-bg:%8$s;--bk-text:%9$s;--bk-font:%10$s;--primary:%1$s;--primary-hover:%2$s;--secondary:%3$s;--secondary-hover:%4$s;--both:%5$s;--both-hover:%6$s;--bg:%7$s;--card-bg:%8$s;--text:%9$s;--font:%10$s;',
			$tokens['primary_color'],
			$tokens['primary_hover'],
			$tokens['secondary_color'],
			$tokens['secondary_hover'],
			$tokens['both_color'],
			$tokens['both_hover'],
			$tokens['bg_color'],
			$tokens['card_bg'],
			$tokens['text_color'],
			$tokens['font_family']
		);

		/**
		 * Filter additional inline CSS styles for the download landing page.
		 *
		 * @since 1.0.2
		 * @param string $custom_styles Additional CSS code.
		 */
		$custom_styles = (string) apply_filters( 'backupino_download_page_styles', '' );
		$site_name     = get_bloginfo( 'name' );

		$css_url = defined( 'BACKUPINO_URL' )
			? BACKUPINO_URL . 'assets/css/public-download.css'
			: plugins_url( 'assets/css/public-download.css', dirname( dirname( __DIR__ ) ) . '/backupino.php' );
		$js_url  = defined( 'BACKUPINO_URL' )
			? BACKUPINO_URL . 'assets/js/public-download.js'
			: plugins_url( 'assets/js/public-download.js', dirname( dirname( __DIR__ ) ) . '/backupino.php' );

		wp_register_style( 'backupino-public-download', $css_url, array(), defined( 'BACKUPINO_VERSION' ) ? BACKUPINO_VERSION : '1.1.0' );
		$inline_css = ':root { ' . $css_vars . ' } ' . $custom_styles;
		wp_add_inline_style( 'backupino-public-download', $inline_css );
		wp_enqueue_style( 'backupino-public-download' );

		wp_register_script( 'backupino-public-download', $js_url, array(), defined( 'BACKUPINO_VERSION' ) ? BACKUPINO_VERSION : '1.1.0', true );
		wp_localize_script(
			'backupino-public-download',
			'BackupinoDownload',
			array(
				'transferUrl' => add_query_arg( 'format', 'json', $transfer_url ),
				'strings'     => array(
					'copiedShort' => __( 'Copied!', 'backupino' ),
					'generating'  => __( 'Generating…', 'backupino' ),
					'failed'      => __( 'Could not generate transfer script.', 'backupino' ),
				),
			)
		);
		wp_enqueue_script( 'backupino-public-download' );

		nocache_headers();
		header( 'Content-Type: text/html; charset=UTF-8' );
		?>
		<!DOCTYPE html>
		<html dir="<?php echo $is_rtl ? 'rtl' : 'ltr'; ?>" lang="<?php echo esc_attr( get_locale() ); ?>">
		<head>
			<meta charset="UTF-8">
			<meta name="viewport" content="width=device-width, initial-scale=1.0">
			<title><?php esc_html_e( 'Download Backup Package', 'backupino' ); ?> &mdash; <?php echo esc_html( $site_name ); ?></title>
			<?php wp_print_styles( 'backupino-public-download' ); ?>
		</head>
		<body>
			<div class="card">
				<div class="logo-badge">
					<span>✓</span>
					<span><?php esc_html_e( 'Verified Backup Package', 'backupino' ); ?></span>
				</div>
				<h1><?php esc_html_e( 'Download Backup Package', 'backupino' ); ?></h1>
				<p class="subtitle"><?php echo esc_html( $site_name ); ?></p>

				<div class="info-box">
					<div class="info-row">
						<span class="info-label"><?php esc_html_e( 'Package Name', 'backupino' ); ?>:</span>
						<span class="info-value info-value-name" title="<?php echo esc_attr( $archive_name ); ?>"><?php echo esc_html( $archive_name ); ?></span>
					</div>
					<div class="info-row">
						<span class="info-label"><?php esc_html_e( 'File Size', 'backupino' ); ?>:</span>
						<span class="info-value"><?php echo esc_html( $archive_size ); ?></span>
					</div>
					<div class="info-row">
						<span class="info-label"><?php esc_html_e( 'Created Date', 'backupino' ); ?>:</span>
						<span class="info-value"><?php echo esc_html( $date_formatted ); ?></span>
					</div>
				</div>

				<div class="buttons-stack">
					<button type="button" class="btn btn-both" id="backupino-download-both" data-archive-url="<?php echo esc_url( $archive_url ); ?>" data-installer-url="<?php echo esc_url( $installer_url ); ?>">
						<span>📥</span>
						<span><?php esc_html_e( 'Download Archive + Installer (Both)', 'backupino' ); ?></span>
					</button>
					<a href="<?php echo esc_url( $archive_url ); ?>" class="btn btn-primary">
						<span>📦</span>
						<span><?php esc_html_e( 'Download Backup Archive (.zip)', 'backupino' ); ?></span>
					</a>
					<a href="<?php echo esc_url( $installer_url ); ?>" class="btn btn-secondary">
						<span>🛠️</span>
						<span><?php esc_html_e( 'Download Installer (installer.php)', 'backupino' ); ?></span>
					</a>
					<button type="button" class="btn btn-transfer" id="backupino-generate-transfer" data-transfer-url="<?php echo esc_url( add_query_arg( 'format', 'json', $transfer_url ) ); ?>">
						<span>🚀</span>
						<span><?php esc_html_e( 'Download Transfer Script (backupino-transfer.php)', 'backupino' ); ?></span>
					</button>
				</div>

				<div class="transfer-modal" id="backupino-transfer-modal" style="display: none;">
					<div class="transfer-modal-card">
						<div class="transfer-modal-head">
							<strong><?php esc_html_e( 'Direct Server-to-Server Transfer', 'backupino' ); ?></strong>
							<button type="button" class="transfer-close" id="backupino-transfer-close" aria-label="<?php esc_attr_e( 'Close', 'backupino' ); ?>">&times;</button>
						</div>
						<p class="transfer-desc">
							<?php esc_html_e( 'A dedicated, password-protected transfer script (backupino-transfer.php) has been generated for this package. Its source token expires automatically after 24 hours.', 'backupino' ); ?>
						</p>
						<label class="transfer-label" for="backupino-transfer-pass"><?php esc_html_e( 'One-Time Transfer Access Password', 'backupino' ); ?></label>
						<div class="transfer-copy-row">
							<input type="text" id="backupino-transfer-pass" readonly value="">
							<button type="button" class="transfer-copy-btn" id="backupino-transfer-copy"><?php esc_html_e( 'Copy', 'backupino' ); ?></button>
						</div>
						<div class="instructions transfer-instructions">
							<strong><?php esc_html_e( 'Quick Instructions:', 'backupino' ); ?></strong>
							<ol>
								<li><?php esc_html_e( 'Create an empty folder on your destination server and upload backupino-transfer.php into it.', 'backupino' ); ?></li>
								<li><?php esc_html_e( 'Run backupino-transfer.php in your browser from inside that empty folder and enter the access password above.', 'backupino' ); ?></li>
								<li><?php esc_html_e( 'It will pull both the .zip archive and installer.php directly in chunks, then delete itself before launching the installer.', 'backupino' ); ?></li>
							</ol>
						</div>
						<div class="transfer-actions">
							<a href="#" id="backupino-transfer-download" class="btn btn-transfer"><?php esc_html_e( 'Download backupino-transfer.php', 'backupino' ); ?></a>
							<button type="button" id="backupino-transfer-close-btn" class="btn btn-outline"><?php esc_html_e( 'Close', 'backupino' ); ?></button>
						</div>
					</div>
				</div>

				<div class="instructions">
					<strong>💡 <?php esc_html_e( 'How to restore or migrate:', 'backupino' ); ?></strong>
					<ol style="margin-inline-start: 18px; margin-top: 6px;">
						<li><?php esc_html_e( 'Upload both the .zip archive and installer.php into an empty directory on your destination server.', 'backupino' ); ?></li>
						<li><?php esc_html_e( 'Open installer.php in your web browser and follow the on-screen steps.', 'backupino' ); ?></li>
					</ol>
				</div>
			</div>

			<?php wp_print_scripts( 'backupino-public-download' ); ?>
		</body>
		</html>
		<?php
	}

	/**
	 * Handle generation or streaming download of backupino-transfer.php from the permanent download link.
	 *
	 * @param DownloadLink $link         Download link generator.
	 * @param string       $archive_path Absolute path to the archive zip.
	 * @param string       $target       Target package name or 'latest'.
	 * @return void
	 */
	private static function handle_transfer_request( DownloadLink $link, string $archive_path, string $target ): void {
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- guarded by DownloadLink AccessPolicy.
		$dl_id = isset( $_GET['dl'] ) ? sanitize_key( wp_unslash( (string) $_GET['dl'] ) ) : '';
		if ( '' !== $dl_id ) {
			$code = function_exists( 'get_transient' ) ? get_transient( 'backupino_tr_dl_' . $dl_id ) : false;
			if ( ! is_string( $code ) || '' === $code ) {
				wp_die( esc_html__( 'This transfer script has expired or already been downloaded.', 'backupino' ), '', array( 'response' => 404 ) );
			}
			Fs::stream_string_download( $code, 'backupino-transfer.php' );
		}

		$archive_name = basename( $archive_path );
		$stem         = (string) preg_replace( '/\.zip$/i', '', $archive_name );

		try {
			$transfer_token = bin2hex( random_bytes( 16 ) );
			$new_dl_id      = bin2hex( random_bytes( 12 ) );
			$raw_pin        = strtoupper( bin2hex( random_bytes( 6 ) ) );
		} catch ( \Throwable $e ) {
			$transfer_token = md5( uniqid( 'tr', true ) );
			$new_dl_id      = substr( md5( uniqid( 'dl', true ) ), 0, 24 );
			$raw_pin        = strtoupper( substr( md5( uniqid( 'pw', true ) ), 0, 12 ) );
		}

		$password = substr( $raw_pin, 0, 4 ) . '-' . substr( $raw_pin, 4, 4 ) . '-' . substr( $raw_pin, 8, 4 );
		$ttl      = defined( 'DAY_IN_SECONDS' ) ? DAY_IN_SECONDS : 86400;

		if ( function_exists( 'set_transient' ) ) {
			set_transient(
				'backupino_transfer_' . $transfer_token,
				array(
					'package' => $stem,
					'created' => time(),
				),
				$ttl
			);
		}

		$base_url      = home_url( '/' );
		$archive_url   = add_query_arg(
			array(
				DownloadLink::QUERY  => rawurlencode( $stem ),
				'backupino_transfer' => $transfer_token,
				'file'               => 'archive',
			),
			$base_url
		);
		$installer_url = add_query_arg(
			array(
				DownloadLink::QUERY  => rawurlencode( $stem ),
				'backupino_transfer' => $transfer_token,
				'file'               => 'installer',
			),
			$base_url
		);

		$builder = new \Backupino\Backup\TransferBuilder();
		$script  = $builder->build(
			array(
				'archive_url'   => $archive_url,
				'installer_url' => $installer_url,
				'archive_name'  => $archive_name,
				'archive_size'  => Fs::size( $archive_path ),
				'source_site'   => $base_url,
				'locale'        => function_exists( 'get_locale' ) ? (string) get_locale() : 'en_US',
				'password_hash' => password_hash( $password, PASSWORD_DEFAULT ),
			)
		);

		if ( '' === $script ) {
			wp_send_json(
				array(
					'ok'      => false,
					'message' => __( 'Could not generate transfer script.', 'backupino' ),
				),
				500
			);
		}

		$dl_ttl = defined( 'MINUTE_IN_SECONDS' ) ? 5 * MINUTE_IN_SECONDS : 300;
		if ( function_exists( 'set_transient' ) ) {
			set_transient( 'backupino_tr_dl_' . $new_dl_id, $script, $dl_ttl );
		}

		$download_url = add_query_arg( 'dl', $new_dl_id, $link->url( $target, 'transfer' ) );

		wp_send_json(
			array(
				'ok'           => true,
				'password'     => $password,
				'download_url' => $download_url,
				'filename'     => 'backupino-transfer.php',
			)
		);
	}
}
