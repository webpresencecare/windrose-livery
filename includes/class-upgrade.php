<?php
/**
 * What an update has to do once: a step per version, run for the whole installation on the first request after the
 * update. The version reached is the network option `windrose_livery_version` (an option on a single site).
 *
 * 0.9.10: versions up to 0.9.9 could store a file under any ending next to a font (a "license" named LICENSE.php).
 * Such files are removed from Livery's folders on every site: each site's fonts folder (the shared library's and the
 * sites' own styles), Style Mermaid's font cache and the folder of versions before 0.4.
 *
 * - Only files Livery itself stored (`<16 hex digits>-<name>`) whose ending is neither a font nor `.txt`
 *   (`Fonts::allowed_extension()`); any other file in these folders is left alone.
 * - A license text a stored style still names is kept, stored again as a `.txt` file, and the style names that file.
 * - A file a stored style uses as a font, or a site's saved styles mention, stays (`Fonts::unused()`).
 *
 * What was removed is kept in the network option `windrose_livery_cleanup` and shown as a notice to the people who
 * manage the shared library, until they dismiss it.
 *
 * @package Windrose\Livery
 */

declare( strict_types=1 );

namespace Windrose\Livery;

use Windrose\Common\Files;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * One-time steps after an update.
 *
 * @phpstan-type Report array{removed: list<string>, kept: int, time: int}
 */
final class Upgrade {

	public const VERSION = 'windrose_livery_version';
	public const REPORT  = 'windrose_livery_cleanup';
	public const DISMISS = 'windrose_livery_dismiss_cleanup';

	/** At most this many file names are kept for the notice. */
	public const MAX_NAMES = 50;

	/**
	 * Hooks the steps, the notice and its dismissal.
	 *
	 * @return void
	 */
	public static function init(): void {
		add_action( 'wp_loaded', array( __CLASS__, 'run' ) );
		add_action( 'admin_notices', array( __CLASS__, 'notice' ) );
		add_action( 'network_admin_notices', array( __CLASS__, 'notice' ) );
		add_action( 'admin_post_' . self::DISMISS, array( __CLASS__, 'dismiss' ) );
	}

	/**
	 * Runs the steps the installed version has not run yet (once: the version is recorded afterwards).
	 *
	 * @return void
	 */
	public static function run(): void {
		$from = get_site_option( self::VERSION, '' );
		$from = is_string( $from ) ? $from : '';
		if ( WINDROSE_LIVERY_VERSION === $from || wp_installing() ) {
			return;
		}
		if ( '' === $from || version_compare( $from, '0.9.10', '<' ) ) {
			$report = self::clean_folders();
			if ( array() !== $report['removed'] || $report['kept'] > 0 ) {
				update_site_option( self::REPORT, $report );
			}
		}
		update_site_option( self::VERSION, WINDROSE_LIVERY_VERSION );
	}

	/**
	 * Removes, from Livery's folders on every site, the files Livery stored under an ending that is neither a font
	 * nor `.txt` (see the file's header for what stays).
	 *
	 * @return Report File names removed (with their folder), license texts kept as .txt, the time.
	 */
	public static function clean_folders(): array {
		$removed = array();
		$kept    = 0;
		$sites   = is_multisite()
			? get_sites(
				array(
					'network_id' => get_current_network_id(),
					'fields'     => 'ids',
					'number'     => 0,
				)
			)
			: array( 0 );
		foreach ( $sites as $site ) {
			$done    = Library::with_scope( (int) $site, array( __CLASS__, 'clean_fonts_folder' ) );
			$removed = array_merge( $removed, $done['removed'] );
			$kept   += $done['kept'];
		}
		// Livery's own folder on the network's library site: Style Mermaid's font cache, the fonts of versions before 0.4.
		foreach ( array( Remote_Fonts::dir()['path'], Fonts::network_dir()['path'] . '/fonts' ) as $dir ) {
			$names = self::refused_in( $dir );
			$names = array() === $names ? array() : Library::with_scope( 0, static fn(): array => Fonts::unused( $names, 0 ) );
			foreach ( $names as $name ) {
				wp_delete_file( $dir . '/' . $name );
				$removed[] = wp_basename( $dir ) . '/' . $name;
			}
		}
		return array(
			'removed' => array_slice( $removed, 0, self::MAX_NAMES ),
			'kept'    => $kept,
			'time'    => time(),
		);
	}

	/**
	 * The fonts folder of the scope in use: license texts its styles still name are stored again as `.txt`, then the
	 * refused files nothing uses any more are deleted.
	 *
	 * @return array{removed: list<string>, kept: int}
	 */
	public static function clean_fonts_folder(): array {
		$dir   = Fonts::dir();
		$names = self::refused_in( $dir['path'] );
		$kept  = array();
		if ( array() === $names ) {
			return array(
				'removed' => array(),
				'kept'    => 0,
			);
		}
		foreach ( Library::all_on_site() as $item ) {
			$files   = $item['files'];
			$changed = false;
			foreach ( $files as $i => $file ) {
				if ( 'license' !== $file['kind'] || ! in_array( $file['stored'], $names, true ) ) {
					continue;
				}
				$text    = Fonts::read( $file['stored'] );
				$stored  = null !== $text && Fonts::check_license( $text ) ? Fonts::stored_name( $file['name'], $text ) : '';
				$changed = true;
				if ( '' !== $stored && null !== $text && true === Fonts::write( $stored, $text ) ) {
					$files[ $i ]['stored'] = $stored;
					$files[ $i ]['name']   = (string) preg_replace( '/^[a-f0-9]{16}-/', '', $stored );
					$kept[ $stored ]       = true;
				} else {
					unset( $files[ $i ] );
				}
			}
			if ( $changed ) {
				$files = array_values( $files );
				Library::on_library_site( static fn() => update_post_meta( $item['id'], Library::META_FILES, wp_slash( (string) wp_json_encode( $files ) ) ) );
			}
		}//end foreach
		Library::flush();
		// Not what a style uses as a font, nor what a site's saved styles mention.
		$gone = Fonts::unused( $names, 0 );
		Fonts::delete( $gone );
		return array(
			'removed' => array_map( static fn( string $name ): string => wp_basename( $dir['path'] ) . '/' . $name, array_values( array_filter( $gone, static fn( string $name ): bool => ! Fonts::exists( $name ) ) ) ),
			'kept'    => count( $kept ),
		);
	}

	/**
	 * Files of a folder that Livery stored (its name shape) under an ending it no longer writes.
	 *
	 * @param string $dir Folder.
	 * @return list<string> File names.
	 */
	private static function refused_in( string $dir ): array {
		$names = array();
		foreach ( is_dir( $dir ) ? (array) Files::direct()->dirlist( $dir, true, false ) : array() as $name => $entry ) {
			$name = (string) $name;
			if ( is_array( $entry ) && 'f' === ( $entry['type'] ?? '' ) && Fonts::valid_name( $name ) && ! Fonts::allowed_extension( $name ) ) {
				$names[] = $name;
			}
		}
		return $names;
	}

	/**
	 * Whether the current user manages the shared library (who sees the notice).
	 *
	 * @return bool
	 */
	private static function may_see(): bool {
		return Library::with_scope( 0, array( Library::class, 'can_manage' ) );
	}

	/**
	 * The notice: what the clean-up removed, until dismissed.
	 *
	 * @return void
	 */
	public static function notice(): void {
		$report = get_site_option( self::REPORT );
		if ( ! is_array( $report ) || ! is_array( $report['removed'] ?? null ) || ! self::may_see() ) {
			return;
		}
		$names = array_map( 'esc_html', array_filter( $report['removed'], 'is_string' ) );
		$kept  = is_int( $report['kept'] ?? null ) ? $report['kept'] : 0;
		$text  = '';
		if ( array() !== $names ) {
			$text .= '<p>' . sprintf(
				/* translators: 1: number of files, 2: list of file names. */
				esc_html( _n( 'Windrose Livery removed %1$d file that an earlier version had stored in a fonts folder under a name that is neither a font nor a .txt file: %2$s', 'Windrose Livery removed %1$d files that an earlier version had stored in a fonts folder under names that are neither fonts nor .txt files: %2$s', count( $names ), 'windrose-livery' ) ),
				count( $names ),
				'<code>' . implode( '</code>, <code>', $names ) . '</code>'
			) . '</p>';
		}
		if ( $kept > 0 ) {
			$text .= '<p>' . sprintf(
				/* translators: %d: number of license texts. */
				esc_html( _n( 'Windrose Livery kept %d license text that a style variation still uses, now as a .txt file.', 'Windrose Livery kept %d license texts that style variations still use, now as .txt files.', $kept, 'windrose-livery' ) ),
				$kept
			) . '</p>';
		}
		$text .= sprintf(
			'<p><a href="%1$s">%2$s</a></p>',
			esc_url( wp_nonce_url( admin_url( 'admin-post.php?action=' . self::DISMISS ), self::DISMISS ) ),
			esc_html__( 'Dismiss this notice', 'windrose-livery' )
		);
		wp_admin_notice(
			$text,
			array(
				'type'           => 'warning',
				'paragraph_wrap' => false,
			)
		);
	}

	/**
	 * Forgets the report (the notice's link) and goes back.
	 *
	 * @return never
	 */
	public static function dismiss(): never {
		check_admin_referer( self::DISMISS );
		if ( self::may_see() ) {
			delete_site_option( self::REPORT );
		}
		$back = wp_get_referer();
		wp_safe_redirect( is_string( $back ) ? $back : admin_url() );
		exit;
	}
}
