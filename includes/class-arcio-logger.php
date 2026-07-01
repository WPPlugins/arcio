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

		// Self-heal protective files if they were deleted.
		$htaccess = $arcio_dir . '/.htaccess';
		if ( ! file_exists( $htaccess ) ) {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents
			file_put_contents( $htaccess, 'Deny from all' );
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
		return self::get_log_dir() . '/arcio-debug.log';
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
