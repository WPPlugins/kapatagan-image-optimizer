<?php
/**
 * Named locks stored as options, with an owner token, lease renewal and safe takeover of expired locks.
 *
 * A lock's value is "token|expires". Release and renewal only touch the row when it still holds the
 * exact value this request wrote, so a request can never remove or extend a lock another one took over.
 *
 * @package Kapatagan_Image_Optimizer
 */

defined( 'ABSPATH' ) || exit;

class KIMO_Lock {

	/**
	 * Exact stored values of the locks this request holds, keyed by name.
	 *
	 * @var array<string,string>
	 */
	private static $held = array();

	/**
	 * Try to take a lock.
	 *
	 * @param string $name    Lock name.
	 * @param int    $seconds How long the lock is valid before it can be taken over.
	 * @return bool True when the lock was taken.
	 */
	public static function acquire( $name, $seconds ) {
		global $wpdb;
		$option = 'kimo_lock_' . $name;
		$value  = wp_generate_password( 16, false ) . '|' . ( time() + (int) $seconds );
		if ( add_option( $option, $value, '', false ) ) {
			self::$held[ $name ] = $value;
			return true;
		}
		$current = (string) get_option( $option, '' );
		$pos     = strrpos( $current, '|' );
		$expires = false === $pos ? 0 : (int) substr( $current, $pos + 1 );
		if ( $expires >= time() ) {
			return false;
		}
		// Take over an expired lock only if nobody else changed it since we read it.
		$done = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $value, $option, $current ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		wp_cache_delete( $option, 'options' );
		if ( 1 !== (int) $done ) {
			return false;
		}
		self::$held[ $name ] = $value;
		return true;
	}

	/**
	 * Extend a lock this request holds, so a long operation is not taken over while it runs.
	 *
	 * @param string $name    Lock name.
	 * @param int    $seconds New validity from now.
	 * @return bool True when the lock is still ours and was extended.
	 */
	public static function renew( $name, $seconds ) {
		global $wpdb;
		if ( empty( self::$held[ $name ] ) ) {
			return false;
		}
		$option = 'kimo_lock_' . $name;
		$old    = self::$held[ $name ];
		$pos    = strrpos( $old, '|' );
		// The new value must differ from the old one: an UPDATE that changes nothing reports 0 rows,
		// which would look like a lost lock. So the expiry always moves at least one second later.
		$expiry = max( time() + (int) $seconds, (int) substr( $old, $pos + 1 ) + 1 );
		$value  = substr( $old, 0, $pos ) . '|' . $expiry;
		$done   = $wpdb->query( $wpdb->prepare( "UPDATE {$wpdb->options} SET option_value = %s WHERE option_name = %s AND option_value = %s", $value, $option, $old ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery
		wp_cache_delete( $option, 'options' );
		if ( 1 !== (int) $done ) {
			unset( self::$held[ $name ] ); // Lost the lock: stop treating it as ours.
			return false;
		}
		self::$held[ $name ] = $value;
		return true;
	}

	/**
	 * Release a lock this request holds. Deletes only the exact row this request wrote.
	 *
	 * @param string $name Lock name.
	 */
	public static function release( $name ) {
		global $wpdb;
		if ( empty( self::$held[ $name ] ) ) {
			return;
		}
		$option = 'kimo_lock_' . $name;
		$value  = self::$held[ $name ];
		unset( self::$held[ $name ] );
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery -- Conditional delete: removes only our own value.
		$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $option, $value ) );
		wp_cache_delete( $option, 'options' );
	}
}
