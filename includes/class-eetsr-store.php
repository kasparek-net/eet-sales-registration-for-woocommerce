<?php
/**
 * Log of sales sent to the tax authority (one row per sale or refund).
 *
 * @package EETSalesRegistration
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class EETSR_Store {

	const DB_VERSION = '1';

	/** Waiting to be sent (first attempt or retry). */
	const PENDING = 'pending';
	/** Accepted, confirmation code received. */
	const SENT = 'sent';
	/** Accepted in verification mode; nothing was registered. */
	const VERIFIED = 'verified';
	/** Rejected by the tax authority or given up; needs attention. */
	const FAILED = 'failed';

	public static function table() {
		global $wpdb;
		return $wpdb->prefix . 'eetsr_sales';
	}

	public static function install() {
		global $wpdb;
		require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		$table   = self::table();
		$charset = $wpdb->get_charset_collate();
		dbDelta(
			"CREATE TABLE $table (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			order_id bigint(20) unsigned NOT NULL DEFAULT 0,
			refund_id bigint(20) unsigned NOT NULL DEFAULT 0,
			amount decimal(12,2) NOT NULL DEFAULT 0,
			number varchar(25) NOT NULL DEFAULT '',
			unit int(10) unsigned NOT NULL DEFAULT 0,
			register varchar(20) NOT NULL DEFAULT '',
			sale_time bigint(20) unsigned NOT NULL DEFAULT 0,
			verify tinyint(1) NOT NULL DEFAULT 0,
			status varchar(20) NOT NULL DEFAULT 'pending',
			attempts int(10) unsigned NOT NULL DEFAULT 0,
			pok varchar(40) NOT NULL DEFAULT '',
			test tinyint(1) NOT NULL DEFAULT 0,
			error_code int(11) DEFAULT NULL,
			message varchar(255) NOT NULL DEFAULT '',
			warnings text,
			trace varchar(64) NOT NULL DEFAULT '',
			created bigint(20) unsigned NOT NULL DEFAULT 0,
			sent_at bigint(20) unsigned NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY order_id (order_id),
			KEY status (status)
			) $charset;"
		);
		update_option( 'eetsr_db_version', self::DB_VERSION, false );
	}

	public static function maybe_upgrade() {
		if ( get_option( 'eetsr_db_version' ) !== self::DB_VERSION ) {
			self::install();
		}
	}

	public static function insert( array $row ) {
		global $wpdb;
		$row = array_merge(
			array(
				'status'  => self::PENDING,
				'created' => time(),
			),
			$row
		);
		$wpdb->insert( self::table(), $row ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		return (int) $wpdb->insert_id;
	}

	public static function update( $id, array $data ) {
		global $wpdb;
		$wpdb->update( self::table(), $data, array( 'id' => (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public static function get( $id ) {
		global $wpdb;
		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', self::table(), $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	public static function for_order( $order_id ) {
		global $wpdb;
		return (array) $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i WHERE order_id = %d ORDER BY id ASC', self::table(), $order_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
	}

	/**
	 * @param array $args status, from, to (Unix), search, limit, offset.
	 * @return array{rows:array,total:int}
	 */
	public static function query( array $args = array() ) {
		global $wpdb;
		$where  = array( '1=1' );
		$params = array( self::table() );
		if ( ! empty( $args['status'] ) ) {
			$where[]  = 'status = %s';
			$params[] = $args['status'];
		}
		if ( ! empty( $args['from'] ) ) {
			$where[]  = 'sale_time >= %d';
			$params[] = (int) $args['from'];
		}
		if ( ! empty( $args['to'] ) ) {
			$where[]  = 'sale_time <= %d';
			$params[] = (int) $args['to'];
		}
		if ( isset( $args['search'] ) && '' !== $args['search'] ) {
			$like     = '%' . $wpdb->esc_like( $args['search'] ) . '%';
			$where[]  = '(number LIKE %s OR pok LIKE %s)';
			$params[] = $like;
			$params[] = $like;
		}
		$sql   = 'FROM %i WHERE ' . implode( ' AND ', $where );
		// $sql is built above from fixed fragments with placeholders only; every value goes through prepare().
		$total = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) $sql", $params ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter
		$sql  .= ' ORDER BY id DESC';
		if ( ! empty( $args['limit'] ) ) {
			$sql     .= ' LIMIT %d OFFSET %d';
			$params[] = (int) $args['limit'];
			$params[] = (int) ( $args['offset'] ?? 0 );
		}
		return array(
			'rows'  => (array) $wpdb->get_results( $wpdb->prepare( "SELECT * $sql", $params ) ), // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter
			'total' => $total,
		);
	}

	/** Sales that still have to reach the tax authority, oldest first. */
	public static function unsent( $older_than = 0 ) {
		global $wpdb;
		return (array) $wpdb->get_results( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare(
				'SELECT * FROM %i WHERE verify = 0 AND status IN (%s, %s) AND sale_time <= %d ORDER BY sale_time ASC',
				self::table(),
				self::PENDING,
				self::FAILED,
				time() - (int) $older_than
			)
		);
	}

	/** Number and sum of sales registered for real since a moment. */
	public static function summary( $since ) {
		global $wpdb;
		$row = $wpdb->get_row( // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$wpdb->prepare( 'SELECT COUNT(*) AS n, COALESCE(SUM(amount), 0) AS total FROM %i WHERE status = %s AND verify = 0 AND sale_time >= %d', self::table(), self::SENT, (int) $since )
		);
		return array(
			'count' => $row ? (int) $row->n : 0,
			'total' => $row ? (float) $row->total : 0.0,
		);
	}

	/**
	 * Rows of several orders in one query, for the orders list.
	 *
	 * @param int[] $order_ids
	 * @return array<int,object[]> Rows keyed by order id.
	 */
	public static function for_orders( array $order_ids ) {
		global $wpdb;
		$order_ids = array_values( array_unique( array_filter( array_map( 'intval', $order_ids ) ) ) );
		$out       = array_fill_keys( $order_ids, array() );
		if ( ! $order_ids ) {
			return $out;
		}
		$marks = implode( ',', array_fill( 0, count( $order_ids ), '%d' ) );
		// Only %d placeholders are interpolated; the ids go through prepare().
		$rows = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM %i WHERE order_id IN ($marks) ORDER BY id ASC", array_merge( array( self::table() ), $order_ids ) ) ); // phpcs:ignore WordPress.DB, PluginCheck.Security.DirectDB.UnescapedDBParameter
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row->order_id ][] = $row;
		}
		return $out;
	}

	public static function counts() {
		global $wpdb;
		$out = array();
		foreach ( (array) $wpdb->get_results( $wpdb->prepare( 'SELECT status, COUNT(*) AS n FROM %i GROUP BY status', self::table() ) ) as $row ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery
			$out[ $row->status ] = (int) $row->n;
		}
		return $out;
	}
}
