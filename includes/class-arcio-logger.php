<?php
defined( 'ABSPATH' ) || exit;

class Arcio_Logger {

	/**
	 * Return the log directory path, creating it and its protective files if needed.
	 */
	public static function get_log_dir(): string {
		$upload_dir     = wp_upload_dir();
		$arcio_dir = trailingslashit( $upload_dir['basedir'] ) . 'arcio-logs';

		if ( ! file_exists( $arcio_dir ) ) {
			wp_mkdir_p( $arcio_dir );
		}

		// Self-heal protective files if they were deleted. Emit both the Apache 2.4
		// directive and the legacy 2.2 syntax — `Deny from all` alone is inert on
		// Apache 2.4 without mod_access_compat.
		$htaccess         = $arcio_dir . '/.htaccess';
		$htaccess_content = "# Deny direct access to Arcio log files.\n"
			. "<IfModule mod_authz_core.c>\n\tRequire all denied\n</IfModule>\n"
			. "<IfModule !mod_authz_core.c>\n\tOrder deny,allow\n\tDeny from all\n</IfModule>\n";
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_get_contents
		if ( ! file_exists( $htaccess ) || false === strpos( (string) file_get_contents( $htaccess ), 'Require all denied' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			file_put_contents( $htaccess, $htaccess_content );
		}

		$index = $arcio_dir . '/index.php';
		if ( ! file_exists( $index ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			file_put_contents( $index, '<?php // Silence is golden.' );
		}

		$index_html = $arcio_dir . '/index.html';
		if ( ! file_exists( $index_html ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			file_put_contents( $index_html, '' );
		}

		$web_config = $arcio_dir . '/web.config';
		if ( ! file_exists( $web_config ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			file_put_contents( $web_config, '<?xml version="1.0" encoding="UTF-8"?>' . "\n" . '<configuration><system.webServer><authorization><deny users="*" /></authorization></system.webServer></configuration>' );
		}

		return $arcio_dir;
	}

	public static function get_log_file_path(): string {
		$dir = self::get_log_dir();

		// The filename carries a salt-derived suffix so the log is not at a
		// predictable URL on servers that ignore .htaccess (e.g. nginx).
		$suffix = substr( wp_hash( 'arcio-log-file' ), 0, 16 );
		$file   = $dir . '/arcio-debug-' . $suffix . '.log';

		// Migrate logs from the old predictable filename.
		$legacy = $dir . '/arcio-debug.log';
		if ( file_exists( $legacy ) && ! file_exists( $file ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
			rename( $legacy, $file );
		} elseif ( file_exists( $legacy ) ) {
			// Both exist (e.g. salts rotated after a previous migration) — remove
			// the copy sitting at the predictable URL.
			wp_delete_file( $legacy );
		}
		if ( file_exists( $legacy . '.old' ) && ! file_exists( $file . '.old' ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
			rename( $legacy . '.old', $file . '.old' );
		}

		return $file;
	}

	public static function log( string $summary, $data = null ): void {
		$time = current_time( 'mysql' );
		
		$entry = "[{$time}] {$summary}\n";
		
		if ( $data !== null ) {
			if ( is_array( $data ) || is_object( $data ) ) {
				$entry .= wp_json_encode( $data ) . "\n";
			} else {
				$entry .= $data . "\n";
			}
		}
		
		$entry .= str_repeat( '-', 80 ) . "\n";
		
		$file = self::get_log_file_path();
		
		// If file gets too large (e.g. 5MB), rotate it (very basic)
		if ( file_exists( $file ) && filesize( $file ) > 5 * 1024 * 1024 ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.rename_rename
			rename( $file, $file . '.old' );
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
		file_put_contents( $file, $entry, FILE_APPEND );
	}

	public static function get_logs(): string {
		$file = self::get_log_file_path();
		if ( ! file_exists( $file ) ) {
			return __( 'No logs found.', 'arcio' );
		}
		return file_get_contents( $file );
	}

	public static function clear_logs(): void {
		$file = self::get_log_file_path();
		if ( file_exists( $file ) ) {
			wp_delete_file( $file );
		}
		if ( file_exists( $file . '.old' ) ) {
			wp_delete_file( $file . '.old' );
		}
	}
}
