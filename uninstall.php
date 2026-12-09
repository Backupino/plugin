<?php
/**
 * Uninstall routine.
 *
 * Runs automatically when the user deletes the plugin from the WordPress admin.
 * Completely cleans up custom database tables, options, scheduled cron events,
 * and storage directories (packages, temporary jobs, logs).
 *
 * @package Backupino
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Recursive uninstall directory removal.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_unlink, WordPress.WP.AlternativeFunctions.unlink_unlink -- Recursive uninstall file removal.
// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_chmod -- Recursive uninstall permissions handling.

if ( ! function_exists( 'backupino_remove_directory' ) ) {
	/**
	 * Recursively remove a directory and all its contents.
	 *
	 * Defensively handles symbolic links: if the target directory itself is a symlink,
	 * only the symlink is removed without traversing, altering permissions, or deleting
	 * the destination target. During traversal, symlinks (to files or directories) are
	 * identified before directory checks and unlinked directly without following them.
	 *
	 * @param string $dir Target directory.
	 * @return void
	 */
	function backupino_remove_directory( string $dir ): void {
		$target = rtrim( $dir, '/\\' );
		if ( '' === $target ) {
			return;
		}

		// 1. If the root target path is a symbolic link, remove only the link itself.
		// Never traverse, chmod, or remove the destination directory.
		if ( is_link( $target ) ) {
			if ( ! @unlink( $target ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				@rmdir( $target );        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
			}
			return;
		}

		if ( ! is_dir( $target ) ) {
			return;
		}

		// Ensure symlinks are never followed during traversal (SKIP_DOTS only, no FOLLOW_SYMLINKS).
		$flags = FilesystemIterator::SKIP_DOTS;

		try {
			$dir_iterator = new RecursiveDirectoryIterator( $target, $flags );
			$items        = new RecursiveIteratorIterator( $dir_iterator, RecursiveIteratorIterator::CHILD_FIRST );

			foreach ( $items as $item ) {
				$path = $item->getPathname();

				// 2. Identify symlinks BEFORE checking if directory.
				// If entry is a symlink (to a file or directory), unlink only the link itself.
				if ( $item->isLink() || is_link( $path ) ) {
					if ( ! @unlink( $path ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
						@rmdir( $path );        // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					}
					continue;
				}

				if ( $item->isDir() ) {
					@chmod( $path, 0777 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					@rmdir( $path );       // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				} else {
					@chmod( $path, 0777 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
					@unlink( $path );      // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
				}
			}
		} catch ( UnexpectedValueException $e ) { // phpcs:ignore Generic.CodeAnalysis.EmptyStatement.DetectedCatch
			// Fail-safe if directory cannot be opened.
		}

		@chmod( $target, 0777 ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		@rmdir( $target );       // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	}
}

if ( ! function_exists( 'backupino_uninstall_site' ) ) {
	/**
	 * Remove every trace of the plugin for the current site.
	 *
	 * @return void
	 */
	function backupino_uninstall_site(): void {
		global $wpdb;

		// Drop custom database tables.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery
		$wpdb->query( 'DROP TABLE IF EXISTS `' . $wpdb->prefix . 'backupino_jobs`' );

		// Delete all stored options.
		delete_option( 'backupino_settings' );
		delete_option( 'backupino_schema_version' );
		delete_option( 'backupino_schedule_state' );
		delete_option( 'backupino_installed_at' );
		delete_option( 'backupino_download_key' );
		delete_option( 'backupino_notify_queue' );
		delete_option( 'backupino_migration_notice' );

		// Clear scheduled cron events (current and legacy hooks).
		$backupino_cron_hooks = array(
			'backupino_run_jobs',
			'backupino_scheduled_backup',
			'backupino_cron_worker',
			'backupino_cron_scheduler',
			'backupino_cron_queue',
			'backupino_cron_retention',
		);
		foreach ( $backupino_cron_hooks as $backupino_hook ) {
			wp_clear_scheduled_hook( $backupino_hook );
		}

		// Remove storage directories in uploads and legacy wp-content/backupino.
		$backupino_uploads = wp_upload_dir( null, false );
		if ( ! empty( $backupino_uploads['basedir'] ) ) {
			$backupino_primary_dir = rtrim( (string) $backupino_uploads['basedir'], '/' ) . '/backupino';
			backupino_remove_directory( $backupino_primary_dir );
		}

		$backupino_content_dir = defined( 'WP_CONTENT_DIR' ) ? (string) WP_CONTENT_DIR : ( (string) ABSPATH . 'wp-content' );
		$backupino_legacy_dir  = rtrim( $backupino_content_dir, '/' ) . '/backupino';
		if ( is_dir( $backupino_legacy_dir ) || is_link( $backupino_legacy_dir ) ) {
			backupino_remove_directory( $backupino_legacy_dir );
		}
	}
}

if ( is_multisite() ) {
	$backupino_sites = get_sites(
		array(
			'fields' => 'ids',
			'number' => 0,
		)
	);

	foreach ( $backupino_sites as $backupino_site_id ) {
		switch_to_blog( (int) $backupino_site_id );
		backupino_uninstall_site();
		restore_current_blog();
	}

	delete_site_option( 'backupino_settings' );
} else {
	backupino_uninstall_site();
}
