<?php
/**
 * Remote server transfer script builder.
 *
 * @package Backupino
 */

declare( strict_types = 1 );

namespace Backupino\Backup;

defined( 'ABSPATH' ) || exit;

/**
 * Generates a self-contained, password-protected PHP transfer script that pulls
 * a specific backup archive and standalone installer directly onto a target server.
 */
final class TransferBuilder {

	/**
	 * Build the standalone transfer PHP script contents.
	 *
	 * @param array<string, mixed> $config Transfer configuration payload.
	 * @return string
	 */
	public function build( array $config ): string {
		$template_path = __DIR__ . '/transfer-template.php';
		if ( ! is_readable( $template_path ) ) {
			return '';
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
		$template = (string) file_get_contents( $template_path );
		if ( '' === $template ) {
			return '';
		}

		$json = (string) wp_json_encode( $config, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE );
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode
		$encoded = base64_encode( $json );

		$output = str_replace( '__BACKUPINO_TRANSFER_PAYLOAD__', $encoded, $template );

		// Strip the ABSPATH guard comment/line if present so the script runs standalone on an empty host.
		return str_replace(
			"defined( 'ABSPATH' ) || exit;\n",
			'',
			$output
		);
	}
}
