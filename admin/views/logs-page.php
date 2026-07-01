<?php
defined( 'ABSPATH' ) || exit;

// Verify nonce if an action is performed
if ( isset( $_POST['arcio_clear_logs_nonce'] )
	&& wp_verify_nonce( sanitize_text_field( wp_unslash( $_POST['arcio_clear_logs_nonce'] ) ), 'arcio_clear_logs' )
	&& current_user_can( 'manage_options' )
) {
	Arcio_Logger::clear_logs();
	echo '<div class="notice notice-success is-dismissible"><p>' . esc_html__( 'Logs cleared successfully.', 'arcio' ) . '</p></div>';
}

$arcio_logs = Arcio_Logger::get_logs();
?>

<div class="wrap arcio-dashboard">
	<h1 class="wp-heading-inline"><?php esc_html_e( 'Arcio Debug Logs', 'arcio' ); ?></h1>
	
	<form method="post" action="" style="float: right; margin-bottom: 20px;">
		<?php wp_nonce_field( 'arcio_clear_logs', 'arcio_clear_logs_nonce' ); ?>
		<button type="submit" class="button" onclick="return confirm('<?php esc_attr_e( 'Are you sure you want to clear the logs?', 'arcio' ); ?>');">
			<?php esc_html_e( 'Clear Logs', 'arcio' ); ?>
		</button>
	</form>

	<p><?php esc_html_e( 'This page displays the raw requests, responses, and errors generated during API communication and background tasks.', 'arcio' ); ?></p>
	
	<div style="clear:both;"></div>

	<div style="background: #fff; border: 1px solid #ccd0d4; padding: 15px; box-shadow: 0 1px 1px rgba(0,0,0,.04);">
		<textarea readonly style="width: 100%; height: 600px; font-family: monospace; font-size: 13px; background: #f0f0f1; border: 1px solid #8c8f94; padding: 10px; resize: vertical; white-space: pre; overflow-wrap: normal; overflow-x: scroll;"><?php echo esc_textarea( $arcio_logs ); ?></textarea>
	</div>
</div>
