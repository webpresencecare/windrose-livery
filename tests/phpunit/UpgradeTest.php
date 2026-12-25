<?php
/**
 * The one-time step of 0.9.10: files that earlier versions stored in the fonts folders under an ending that is
 * neither a font nor .txt are removed, on every site; anything Livery did not store stays; a license text a style
 * still names is kept as a .txt file; the people who manage the shared library are told.
 *
 * @package Windrose\Livery
 */

use Windrose\Livery\Fonts;
use Windrose\Livery\Importer;
use Windrose\Livery\Library;
use Windrose\Livery\Remote_Fonts;
use Windrose\Livery\Upgrade;

/**
 * @covers \Windrose\Livery\Upgrade
 */
class UpgradeTest extends Livery_TestCase {

	public function tear_down(): void {
		$cache = Remote_Fonts::dir()['path'];
		foreach ( (array) glob( $cache . '/*' ) as $file ) {
			if ( is_string( $file ) && is_file( $file ) ) {
				unlink( $file );
			}
		}
		if ( is_dir( $cache ) ) {
			rmdir( $cache );
			if ( array() === array_diff( (array) scandir( dirname( $cache ) ), array( '.', '..' ) ) ) {
				rmdir( dirname( $cache ) );
			}
		}
		delete_site_option( Upgrade::VERSION );
		delete_site_option( Upgrade::REPORT );
		parent::tear_down();
	}

	/**
	 * Writes a file into a folder.
	 */
	private function plant( string $dir, string $name, string $content = '<?php echo 1;' ): string {
		wp_mkdir_p( $dir );
		file_put_contents( $dir . '/' . $name, $content );
		return $dir . '/' . $name;
	}

	/**
	 * A style of a site whose license text was stored under another ending, as versions before 0.9.10 could.
	 *
	 * @return array{id: int, old: string}
	 */
	private function style_with_an_old_license( int $scope, string $ending ): array {
		$saved  = Library::with_scope( $scope, fn() => Importer::import( $this->brand_zip(), 'harbour.zip', array( 'dry_run' => false ) ) );
		$folder = Library::with_scope( $scope, static fn(): string => Fonts::dir()['path'] );
		$old    = '';
		Library::with_scope(
			$scope,
			static function () use ( $saved, $folder, $ending, &$old ): void {
				Library::on_library_site(
					static function () use ( $saved, $folder, $ending, &$old ): void {
						$files = json_decode( (string) get_post_meta( $saved['id'], Library::META_FILES, true ), true );
						foreach ( $files as $i => $file ) {
							if ( 'license' === $file['kind'] && 'anchorage' === $file['family'] ) {
								$old = substr( $file['stored'], 0, -4 ) . $ending;
								rename( $folder . '/' . $file['stored'], $folder . '/' . $old );
								$files[ $i ]['stored'] = $old;
								$files[ $i ]['name']   = 'OFL' . $ending;
							}
						}
						update_post_meta( $saved['id'], Library::META_FILES, wp_slash( (string) wp_json_encode( $files ) ) );
					}
				);
			}
		);
		Library::flush();
		return array(
			'id'  => $saved['id'],
			'old' => $old,
		);
	}

	public function test_files_stored_under_another_ending_are_removed_once_on_every_site_and_nothing_else(): void {
		$shared = Fonts::dir()['path'];
		$site   = Library::with_scope( self::$ipsum_site, static fn(): string => Fonts::dir()['path'] );
		$cache  = Remote_Fonts::dir()['path'];

		$planted    = array(
			$this->plant( $shared, '0123456789abcdef-LICENSE.php' ),
			$this->plant( $shared, '0123456789abcdef-COPYING.html', '<script>alert(1)</script>' ),
			$this->plant( $site, 'fedcba9876543210-LICENSE.phtml' ),
			$this->plant( $cache, '0123456789abcdef-x.php' ),
		);
		$stay       = array(
			$this->plant( $shared, 'notes.php', '<?php // Not stored by Livery.' ),
			$this->plant( $shared, 'another-plugin.html', '<p>Not stored by Livery.</p>' ),
			$this->plant( $shared, '0123456789abcdef-OFL.txt', 'A license text.' ),
			$this->plant( $shared, '0123456789abcdef-font.woff2', $this->woff2( 'kept' ) ),
			$this->plant( $site, 'own.php', '<?php // Not stored by Livery.' ),
		);
		$this->temp = array_merge( $this->temp, $planted, $stay );

		delete_site_option( Upgrade::VERSION );
		Upgrade::run();

		foreach ( $planted as $file ) {
			$this->assertFileDoesNotExist( $file );
		}
		foreach ( $stay as $file ) {
			$this->assertFileExists( $file );
		}
		$this->assertSame( WINDROSE_LIVERY_VERSION, get_site_option( Upgrade::VERSION ) );
		$report = get_site_option( Upgrade::REPORT );
		$this->assertCount( 4, $report['removed'] );
		$this->assertSame( 0, $report['kept'] );
		$this->assertContains( 'fonts/0123456789abcdef-LICENSE.php', $report['removed'] );
		$this->assertContains( 'cache/0123456789abcdef-x.php', $report['removed'] );

		// Once: a file that appears later is not this step's business.
		$late         = $this->plant( $shared, '0123456789abcdef-late.php' );
		$this->temp[] = $late;
		Upgrade::run();
		$this->assertFileExists( $late );
	}

	public function test_a_license_a_style_still_names_is_kept_as_txt_and_the_style_keeps_working(): void {
		$own    = $this->style_with_an_old_license( self::$ipsum_site, '.php' );
		$shared = $this->style_with_an_old_license( 0, '' );
		$folder = Library::with_scope( self::$ipsum_site, static fn(): string => Fonts::dir()['path'] );
		$this->assertFileExists( $folder . '/' . $own['old'] );

		delete_site_option( Upgrade::VERSION );
		Upgrade::run();

		$this->assertFileDoesNotExist( $folder . '/' . $own['old'] );
		$this->assertFileDoesNotExist( Fonts::dir()['path'] . '/' . $shared['old'] );
		foreach ( array(
			self::$ipsum_site => $own['id'],
			0                 => $shared['id'],
		) as $scope => $id ) {
			$item = Library::with_scope( $scope, static fn() => Library::get( $id ) );
			$this->assertCount( 4, $item['files'], 'Two fonts and their two licenses, as before.' );
			foreach ( $item['files'] as $file ) {
				$this->assertMatchesRegularExpression( '/\.(woff2|txt)$/', $file['stored'] );
				$this->assertMatchesRegularExpression( '/\.(woff2|txt)$/', $file['name'] );
				$this->assertTrue( Library::with_scope( $scope, static fn(): bool => Fonts::exists( $file['stored'] ) ), $file['stored'] );
			}
			$zip          = Library::with_scope( $scope, static fn() => \Windrose\Livery\Package::export( $item ) );
			$this->temp[] = $zip;
			$this->assertIsString( $zip, 'The style still exports.' );
		}
		$license = array_values( array_filter( Library::with_scope( self::$ipsum_site, static fn() => Library::get( $own['id'] ) )['files'], static fn( array $file ): bool => 'license' === $file['kind'] && 'anchorage' === $file['family'] ) )[0];
		$this->assertSame( "Copyright Anchorage\nSIL Open Font License 1.1\n", Library::with_scope( self::$ipsum_site, static fn() => Fonts::read( $license['stored'] ) ) );
		$report = get_site_option( Upgrade::REPORT );
		$this->assertSame( 2, $report['kept'] );
		$this->assertCount( 2, $report['removed'] );
	}

	public function test_a_file_a_sites_saved_styles_still_mention_stays(): void {
		$file         = $this->plant( Fonts::dir()['path'], '0123456789abcdef-long-font-name-without-its-ending', $this->woff2( 'in use' ) );
		$this->temp[] = $file;
		switch_to_blog( self::$ipsum_site );
		$post = WP_Theme_JSON_Resolver::get_user_data_from_wp_global_styles( wp_get_theme(), true );
		wp_update_post(
			wp_slash(
				array(
					'ID'           => $post['ID'],
					'post_content' => wp_json_encode(
						array(
							'version'  => 3,
							'settings' => array( 'typography' => array( 'fontFamilies' => array( 'custom' => array( array( 'fontFace' => array( array( 'src' => array( 'https://example.org/wp-content/uploads/fonts/0123456789abcdef-long-font-name-without-its-ending' ) ) ) ) ) ) ) ),
						)
					),
				)
			)
		);
		restore_current_blog();

		delete_site_option( Upgrade::VERSION );
		Upgrade::run();

		$this->assertFileExists( $file );
		$this->assertFalse( get_site_option( Upgrade::REPORT ), 'Nothing removed: nothing to report.' );
	}

	public function test_the_people_who_manage_the_shared_library_see_what_was_removed(): void {
		$this->temp[] = $this->plant( Fonts::dir()['path'], '0123456789abcdef-LICENSE.php' );
		delete_site_option( Upgrade::VERSION );
		Upgrade::run();

		$notice = get_echo( array( Upgrade::class, 'notice' ) );
		$this->assertStringContainsString( 'notice-warning', $notice );
		$this->assertStringContainsString( 'removed 1 file', $notice );
		$this->assertStringContainsString( '<code>fonts/0123456789abcdef-LICENSE.php</code>', $notice );
		$this->assertStringContainsString( 'action=' . Upgrade::DISMISS, $notice );

		revoke_super_admin( self::$admin );
		$this->assertSame( '', get_echo( array( Upgrade::class, 'notice' ) ), 'A site administrator does not manage the shared library.' );
		grant_super_admin( self::$admin );

		delete_site_option( Upgrade::REPORT );
		$this->assertSame( '', get_echo( array( Upgrade::class, 'notice' ) ), 'Dismissed.' );
	}
}
