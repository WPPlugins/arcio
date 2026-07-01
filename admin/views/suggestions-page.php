<?php

// phpcs:disable WordPress.WP.I18n.TextDomainMismatch -- Text domain matches plugin header; folder name on test site differs.

defined( 'ABSPATH' ) || exit;

// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- View file included in class method scope.



if ( ! class_exists( 'WP_List_Table' ) ) {

	require_once ABSPATH . 'wp-admin/includes/class-wp-list-table.php';

}



/**

 * Renders the suggestions management table for the Arcio plugin.

 */

class Arcio_Suggestions_Table extends WP_List_Table {



	/** @var string The full table name including prefix. */

	private string $suggestions_table;



	/** @var array<string,int> Status counts used by the tab nav. */

	private array $status_counts = [];



	/** @var array<string,int> Anchor text usage counts for the current page items. */

	private array $anchor_usage_counts = [];



	public function __construct() {

		parent::__construct(

			[

				'singular' => 'suggestion',

				'plural'   => 'suggestions',

				'ajax'     => false,

			]

		);



		global $wpdb;

		$this->suggestions_table = $wpdb->prefix . 'arcio_suggestions';

	}



	// -------------------------------------------------------------------------

	// Filter input verification

	// -------------------------------------------------------------------------



	/** Nonce action guarding the list-table filter/search/sort parameters. */

	public const FILTER_NONCE_ACTION = 'arcio_suggestions_filter';



	/**
	 * Whether the current request carries a valid filter nonce.
	 *
	 * Every $_GET parameter this screen consumes (status, s, orderby, order)
	 * is ignored unless the request includes a nonce created for
	 * FILTER_NONCE_ACTION, so input origin is always verified before use.
	 */
	public static function filter_input_verified(): bool {

		static $verified = null;

		if ( null === $verified ) {

			$nonce    = isset( $_GET['_wpnonce'] ) ? sanitize_text_field( wp_unslash( $_GET['_wpnonce'] ) ) : '';

			$verified = ( '' !== $nonce && false !== wp_verify_nonce( $nonce, self::FILTER_NONCE_ACTION ) );

		}

		return (bool) $verified;

	}



	/**
	 * Read a $_GET parameter, returning '' unless the filter nonce verifies.
	 */
	public static function get_query_arg( string $key ): string {

		if ( ! self::filter_input_verified() ) {

			return '';

		}

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- request origin verified via wp_verify_nonce() in filter_input_verified().
		return isset( $_GET[ $key ] ) ? sanitize_text_field( wp_unslash( $_GET[ $key ] ) ) : '';

	}



	// -------------------------------------------------------------------------

	// Column definitions

	// -------------------------------------------------------------------------



	public function get_columns(): array {

		return [

			'cb'          => '<input type="checkbox">',

			'source_post' => __( 'Source Post', 'arcio' ),

			'anchor_text' => __( 'Anchor Text', 'arcio' ),

			'target_post' => __( 'Target Post', 'arcio' ),

			'confidence'  => __( 'Confidence', 'arcio' ),

			'status'      => __( 'Status', 'arcio' ),

			'created_at'  => __( 'Date', 'arcio' ),

			'actions'     => __( 'Actions', 'arcio' ),

		];

	}



	public function get_sortable_columns(): array {

		return [

			'source_post' => [ 'source_post_id', false ],

			'confidence'  => [ 'confidence', false ],

			'status'      => [ 'status', false ],

			'created_at'  => [ 'created_at', true ], // default sort direction DESC

		];

	}



	// -------------------------------------------------------------------------

	// Column renderers

	// -------------------------------------------------------------------------



	public function column_cb( $item ): string {

		return sprintf(

			'<input type="checkbox" name="suggestion_ids[]" value="%d">',

			(int) $item->id

		);

	}



	public function column_source_post( $item ): string {

		$post_id    = (int) $item->source_post_id;

		$post_title = get_the_title( $post_id );



		if ( empty( $post_title ) ) {

			// translators: %d: post ID

			$post_title = sprintf( __( '(Post #%d)', 'arcio' ), $post_id );

		}



		$edit_link = get_edit_post_link( $post_id );



		if ( $edit_link ) {

			$output = sprintf(

				'<a href="%s"><strong>%s</strong></a>',

				esc_url( $edit_link ),

				esc_html( $post_title )

			);

		} else {

			$output = '<strong>' . esc_html( $post_title ) . '</strong>';

		}



		$output .= sprintf(

			'<br><small>%s</small>',

			/* translators: %d: post ID */

			sprintf( esc_html__( 'ID: %d', 'arcio' ), $post_id )

		);



		return $output;

	}



	public function column_anchor_text( $item ): string {

		$anchor        = esc_html( $item->anchor_text );

		$before        = esc_html( $item->context_before );

		$after         = esc_html( $item->context_after );

		$anchor_marked = '<mark>' . $anchor . '</mark>';



		$output = sprintf(

			'<code>%s</code>',

			$anchor

		);



		// Anchor overuse warning badge.

		$usage = $this->anchor_usage_counts[ $item->anchor_text ] ?? 0;

		if ( $usage > 2 ) {

			$output .= sprintf(

				' <span class="arcio-anchor-warning" title="%s">%s</span>',

				/* translators: %d: number of times anchor text is used */

				esc_attr( sprintf( __( 'Used %d times', 'arcio' ), $usage ) ),

				/* translators: %d: number of times anchor text is used */

				esc_html( sprintf( __( 'Used %dx', 'arcio' ), $usage ) )

			);

		}



		$output .= sprintf(

			'<br><small class="arcio-context">…%s%s%s…</small>',

			$before,

			$anchor_marked,

			$after

		);



		// Explainability: show the LLM's reason for this suggestion.

		if ( ! empty( $item->reason ) ) {

			$output .= '<details class="arcio-reason">';

			$output .= '<summary>' . esc_html__( 'Why this suggestion?', 'arcio' ) . '</summary>';

			$output .= '<p>' . esc_html( $item->reason ) . '</p>';

			$output .= '</details>';

		}



		return $output;

	}



	public function column_target_post( $item ): string {

		$post_id    = (int) $item->target_post_id;

		$post_title = get_the_title( $post_id );



		if ( empty( $post_title ) ) {

			// translators: %d: post ID

			$post_title = sprintf( __( '(Post #%d)', 'arcio' ), $post_id );

		}



		$permalink = get_permalink( $post_id );



		if ( $permalink ) {

			return sprintf(

				'<a href="%s" target="_blank" rel="noopener noreferrer">%s</a>',

				esc_url( $permalink ),

				esc_html( $post_title )

			);

		}



		return esc_html( $post_title );

	}



	public function column_confidence( $item ): string {

		$value = (float) $item->confidence;



		if ( $value >= 0.8 ) {

			$level = 'high';

		} elseif ( $value >= 0.6 ) {

			$level = 'medium';

		} else {

			$level = 'low';

		}



		return sprintf(

			'<span class="arcio-confidence arcio-confidence-%s">%s</span>',

			esc_attr( $level ),

			esc_html( number_format( $value, 2 ) )

		);

	}



	public function column_status( $item ): string {

		$status = esc_attr( $item->status );

		$status_labels = [

			'pending'  => __( 'Pending', 'arcio' ),

			'approved' => __( 'Approved', 'arcio' ),

			'applied'  => __( 'Applied', 'arcio' ),

			'rejected' => __( 'Rejected', 'arcio' ),

		];

		$label = $status_labels[ $item->status ] ?? ucfirst( $item->status );



		return sprintf(

			'<span class="arcio-status-badge arcio-status-%s">%s</span>',

			$status,

			esc_html( $label )

		);

	}



	public function column_created_at( $item ): string {

		$timestamp = strtotime( $item->created_at );



		if ( ! $timestamp ) {

			return esc_html( $item->created_at );

		}



		return sprintf(

			'<abbr title="%s">%s</abbr>',

			esc_attr( date_i18n( get_option( 'date_format' ) . ' ' . get_option( 'time_format' ), $timestamp ) ),

			/* translators: %s: human-readable time difference */

			sprintf( esc_html__( '%s ago', 'arcio' ), human_time_diff( $timestamp ) )

		);

	}



	public function column_actions( $item ): string {

		$id     = (int) $item->id;

		$status = $item->status;

		$nonce  = wp_create_nonce( 'arcio_suggestion_action_' . $id );

		$html   = '<div class="arcio-suggestion-actions">';



		switch ( $status ) {

			case 'pending':

				$html .= sprintf(

					'<button class="button button-small arcio-suggestion-action" data-id="%d" data-action="approve" data-nonce="%s">%s</button> ',

					$id,

					esc_attr( $nonce ),

					esc_html__( 'Approve', 'arcio' )

				);

				$html .= sprintf(

					'<button class="button button-small arcio-suggestion-action" data-id="%d" data-action="reject" data-nonce="%s">%s</button>',

					$id,

					esc_attr( $nonce ),

					esc_html__( 'Reject', 'arcio' )

				);

				break;



			case 'approved':

				$html .= sprintf(

					'<button class="button button-small button-primary arcio-suggestion-action" data-id="%d" data-action="apply" data-nonce="%s">%s</button> ',

					$id,

					esc_attr( $nonce ),

					esc_html__( 'Apply Link', 'arcio' )

				);

				$html .= sprintf(

					'<button class="button button-small arcio-suggestion-action" data-id="%d" data-action="reject" data-nonce="%s">%s</button>',

					$id,

					esc_attr( $nonce ),

					esc_html__( 'Reject', 'arcio' )

				);

				break;



			case 'applied':

				$html .= sprintf(

					'<button class="button button-small arcio-suggestion-action" data-id="%d" data-action="revert" data-nonce="%s">%s</button>',

					$id,

					esc_attr( $nonce ),

					esc_html__( 'Revert', 'arcio' )

				);

				break;



			case 'rejected':

				$html .= sprintf(

					'<button class="button button-small arcio-suggestion-action" data-id="%d" data-action="approve" data-nonce="%s">%s</button> ',

					$id,

					esc_attr( $nonce ),

					esc_html__( 'Approve', 'arcio' )

				);

				$html .= sprintf(

					'<button class="button button-small arcio-suggestion-action" data-id="%d" data-action="delete" data-nonce="%s" data-confirm="%s">%s</button>',

					$id,

					esc_attr( $nonce ),

					esc_attr__( 'Are you sure you want to permanently delete this suggestion?', 'arcio' ),

					esc_html__( 'Delete', 'arcio' )

				);

				break;



			default:

				break;

		}



		$html .= '</div>';



		return $html;

	}



	public function column_default( $item, $column_name ): string {

		return isset( $item->$column_name ) ? esc_html( $item->$column_name ) : '';

	}



	// -------------------------------------------------------------------------

	// Bulk actions

	// -------------------------------------------------------------------------



	public function get_bulk_actions(): array {

		return [

			'approve' => __( 'Approve', 'arcio' ),

			'reject'  => __( 'Reject', 'arcio' ),

			'apply'   => __( 'Apply Selected', 'arcio' ),

			'delete'  => __( 'Delete', 'arcio' ),

		];

	}



	// -------------------------------------------------------------------------

	// Tab navigation (extra_tablenav)

	// -------------------------------------------------------------------------



	public function extra_tablenav( $which ): void {

		if ( 'top' !== $which ) {

			return;

		}



		global $wpdb;



		// Build status counts (cached after first call).

		if ( empty( $this->status_counts ) ) {

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$rows = $wpdb->get_results(
				"SELECT status, COUNT(*) AS cnt FROM `{$this->suggestions_table}` GROUP BY status", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				ARRAY_A
			);



			$this->status_counts = [

				'all'        => 0,

				'pending'    => 0,

				'approved'   => 0,

				'applied'    => 0,

				'rejected'   => 0,

				'duplicated' => 0,

			];



			foreach ( (array) $rows as $row ) {

				$s = $row['status'];

				if ( isset( $this->status_counts[ $s ] ) ) {

					$this->status_counts[ $s ] = (int) $row['cnt'];

				}

				$this->status_counts['all'] += (int) $row['cnt'];

			}



			// Count suggestions with duplicated anchor text (used > 2 times in applied status).

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$dup_count = (int) $wpdb->get_var(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
				"SELECT COUNT(*) FROM `{$this->suggestions_table}` WHERE anchor_text IN ( SELECT anchor_text FROM `{$this->suggestions_table}` WHERE status = 'applied' GROUP BY anchor_text HAVING COUNT(*) > 2 )"
			);

			$this->status_counts['duplicated'] = $dup_count;

		}



		$current_status = sanitize_key( self::get_query_arg( 'status' ) );

		$base_url       = admin_url( 'admin.php?page=arcio-suggestions' );



		$statuses = [

			''           => __( 'All', 'arcio' ),

			'pending'    => __( 'Pending', 'arcio' ),

			'approved'   => __( 'Approved', 'arcio' ),

			'applied'    => __( 'Applied', 'arcio' ),

			'rejected'   => __( 'Rejected', 'arcio' ),

			'duplicated' => __( 'Duplicated Anchors', 'arcio' ),

		];



		echo '<div class="arcio-status-filter alignleft actions">';



		$links = [];

		foreach ( $statuses as $status_key => $label ) {

			$count_key = '' === $status_key ? 'all' : $status_key;

			$count     = $this->status_counts[ $count_key ] ?? 0;

			$url       = '' === $status_key ? $base_url : add_query_arg( 'status', $status_key, $base_url );

			$url       = wp_nonce_url( $url, self::FILTER_NONCE_ACTION );

			$is_active = ( $status_key === $current_status );



			$links[] = sprintf(

				'<a href="%s" class="%s">%s <span class="count">(%s)</span></a>',

				esc_url( $url ),

				$is_active ? 'current' : '',

				esc_html( $label ),

				esc_html( number_format_i18n( $count ) )

			);

		}



		echo wp_kses(
			implode( ' | ', $links ),
			[
				'a'    => [
					'href'  => true,
					'class' => true,
				],
				'span' => [ 'class' => true ],
			]
		);
		echo '</div>';

	}



	// -------------------------------------------------------------------------

	// Data preparation

	// -------------------------------------------------------------------------



	public function prepare_items(): void {

		global $wpdb;



		$per_page     = 20;

		$current_page = $this->get_pagenum();



		// Filter params are only honoured when the request carries a valid
		// filter nonce (see get_query_arg()); otherwise defaults are used.

		$status_filter = sanitize_key( self::get_query_arg( 'status' ) );

		$search        = self::get_query_arg( 's' );



		// Allowed sort columns mapped to real DB columns.

		$sortable_map = [

			'source_post' => 'source_post_id',

			'confidence'  => 'confidence',

			'status'      => 'status',

			'created_at'  => 'created_at',

		];



		$orderby_input = sanitize_key( self::get_query_arg( 'orderby' ) );

		$orderby_input = '' !== $orderby_input ? $orderby_input : 'created_at';

		$order_input   = 'ASC' === strtoupper( self::get_query_arg( 'order' ) ) ? 'ASC' : 'DESC';



		$orderby = isset( $sortable_map[ $orderby_input ] ) ? $sortable_map[ $orderby_input ] : 'created_at';



		// Build WHERE clauses.

		$where_parts = [];

		$where_args  = [];



		if ( 'duplicated' === $status_filter ) {

			// Show all suggestions whose anchor text appears > 2 times in applied suggestions.

			$where_parts[] = "anchor_text IN (

				SELECT anchor_text FROM `{$this->suggestions_table}`

				WHERE status = 'applied'

				GROUP BY anchor_text HAVING COUNT(*) > 2

			)";

		} elseif ( ! empty( $status_filter ) ) {

			$where_parts[] = 'status = %s';

			$where_args[]  = $status_filter;

		}



		if ( ! empty( $search ) ) {

			$where_parts[] = '(anchor_text LIKE %s OR context_before LIKE %s OR context_after LIKE %s)';

			$like          = '%' . $wpdb->esc_like( $search ) . '%';

			$where_args[]  = $like;

			$where_args[]  = $like;

			$where_args[]  = $like;

		}



		$where_sql = '';

		if ( ! empty( $where_parts ) ) {

			$where_sql = 'WHERE ' . implode( ' AND ', $where_parts );

		}



		// Count query.
		$offset = ( $current_page - 1 ) * $per_page;

		if ( ! empty( $where_args ) ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$total_items = (int) $wpdb->get_var(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared
				$wpdb->prepare( "SELECT COUNT(*) FROM `{$this->suggestions_table}` " . $where_sql, $where_args )
			);
		} else {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$total_items = (int) $wpdb->get_var( "SELECT COUNT(*) FROM `{$this->suggestions_table}`" );
		}

		// Data query.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$this->items = $wpdb->get_results(
			// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.NotPrepared
			$wpdb->prepare( "SELECT * FROM `{$this->suggestions_table}` " . $where_sql . " ORDER BY `{$orderby}` {$order_input} LIMIT %d OFFSET %d", array_merge( $where_args, [ $per_page, $offset ] ) )
		);


		// Batch-load anchor text usage counts for current page items.

		if ( ! empty( $this->items ) ) {

			$anchor_texts = array_unique( array_column( $this->items, 'anchor_text' ) );

			$placeholders = implode( ', ', array_fill( 0, count( $anchor_texts ), '%s' ) );

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter
			$usage_rows = $wpdb->get_results(
				// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, PluginCheck.Security.DirectDB.UnescapedDBParameter
				$wpdb->prepare(
					"SELECT anchor_text, COUNT(*) AS cnt FROM `{$this->suggestions_table}` WHERE status = 'applied' AND anchor_text IN ({$placeholders}) GROUP BY anchor_text", // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
					$anchor_texts
				),

				ARRAY_A

			);

			foreach ( (array) $usage_rows as $row ) {

				$this->anchor_usage_counts[ $row['anchor_text'] ] = (int) $row['cnt'];

			}

		}



		// Set column headers: [ columns, hidden, sortable ].

		$this->_column_headers = [

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$this->get_columns(),
			[],                          // hidden columns

			$this->get_sortable_columns(),

		];



		// Pagination.

		$this->set_pagination_args(

			[

				'total_items' => $total_items,

				'per_page'    => $per_page,

				'total_pages' => ceil( $total_items / $per_page ),

			]

		);

	}

}



// =============================================================================

// Page template

// =============================================================================



if ( ! current_user_can( 'edit_posts' ) ) {

	wp_die( esc_html__( 'You do not have permission to access this page.', 'arcio' ), 403 );

}



$table = new Arcio_Suggestions_Table();

// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
$table->prepare_items();
?>

<div class="wrap arcio-suggestions">

	<h1 class="wp-heading-inline"><?php esc_html_e( 'Arcio — Suggestions', 'arcio' ); ?></h1>



	<!-- JS-driven inline action notices land here -->
	<div id="arcio-notices" aria-live="polite"></div>

	<form method="get" id="arcio-suggestions-form">
		<input type="hidden" name="page" value="arcio-suggestions">

		<?php
		// Nonce validating the filter/search/sort parameters this screen reads.
		wp_nonce_field( Arcio_Suggestions_Table::FILTER_NONCE_ACTION, '_wpnonce', false );

		// Preserve the current status filter across search submissions.
		$status = sanitize_key( Arcio_Suggestions_Table::get_query_arg( 'status' ) );
		if ( ! empty( $status ) ) {
			printf(
				'<input type="hidden" name="status" value="%s">',
				esc_attr( $status )
			);
		}
		?>



		<?php $table->search_box( __( 'Search suggestions', 'arcio' ), 'arcio-search' ); ?>

		<?php
		// WP_List_Table builds its column-sort and pagination links from
		// REQUEST_URI; append the filter nonce so those links pass
		// verification when followed.
		$arcio_request_uri      = isset( $_SERVER['REQUEST_URI'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '';
		$_SERVER['REQUEST_URI'] = add_query_arg( '_wpnonce', wp_create_nonce( Arcio_Suggestions_Table::FILTER_NONCE_ACTION ), $arcio_request_uri );
		$table->display();
		$_SERVER['REQUEST_URI'] = $arcio_request_uri;
		?>

	</form>

</div><!-- .arcio-suggestions -->

