<?php
/**
 * Import of packages, dry run first.
 *
 * @package Windrose\Livery
 */

use Windrose\Livery\Fonts;
use Windrose\Livery\Importer;
use Windrose\Livery\Library;
use Windrose\Livery\Package;

/**
 * @covers \Windrose\Livery\Importer
 * @covers \Windrose\Livery\Package
 * @covers \Windrose\Livery\Library
 * @covers \Windrose\Livery\Themes
 */
class ImportTest extends Livery_TestCase {

	public function test_dry_run_previews_and_writes_nothing(): void {
		$preview = Importer::import( $this->brand_zip(), 'harbour.zip' );

		$this->assertIsArray( $preview );
		$this->assertSame( 'Harbour Brand', $preview['title'] );
		$this->assertSame( 'ipsum', $preview['theme'], 'Guessed from the color names base...' );
		$this->assertSame( array( 'base', 'contrast', 'accent-1' ), array_column( $preview['palette'], 'slug' ) );
		$this->assertSame( array( 'Anchorage', 'Capstan' ), array_column( $preview['fonts'], 'name' ) );
		$this->assertSame( 4, $preview['files'], 'Two fonts and their two licenses.' );
		$this->assertSame( array(), $preview['notes'] );
		$this->assertNull( $preview['replaces'] );
		$this->assertSame( array(), Library::all() );
		$this->assertDirectoryDoesNotExist( Fonts::dir()['path'] );
	}

	public function test_import_stores_the_variation_on_the_main_site_and_its_files_once(): void {
		switch_to_blog( self::$ipsum_site );
		$saved = Importer::import( $this->brand_zip(), 'harbour.zip', array( 'dry_run' => false ) );
		restore_current_blog();

		$this->assertIsArray( $saved );
		$this->assertSame( 1, $saved['version'] );
		$item = Library::get( $saved['id'] );
		$this->assertNotNull( $item );
		$this->assertSame( 'ipsum', $item['theme'] );
		$this->assertSame( 'windrose_livery', get_blog_post( 1, $saved['id'] )->post_type, 'Stored on the main site, not the site of the request.' );
		$this->assertSame( 'private', get_blog_post( 1, $saved['id'] )->post_status );

		$src = $item['data']['settings']['typography']['fontFamilies'][0]['fontFace'][0]['src'][0];
		$this->assertMatchesRegularExpression( '/^windrose-livery:[a-f0-9]{16}-anchorage-400-normal\.woff2$/', $src );
		$this->assertCount( 4, $item['files'] );
		$this->assertSame( array( 'font', 'license', 'font', 'license' ), array_column( $item['files'], 'kind' ) );
		foreach ( $item['files'] as $file ) {
			$this->assertFileExists( Fonts::dir()['path'] . '/' . $file['stored'] );
		}
		$this->assertSame( $this->main_fonts()['path'], Fonts::dir()['path'] );
	}

	public function test_same_title_needs_replace_and_makes_a_new_version(): void {
		$first = Importer::import( $this->brand_zip(), 'harbour.zip', array( 'dry_run' => false ) );

		$again = Importer::import( $this->brand_zip(), 'harbour.zip' );
		$this->assertSame( $first['id'], $again['replaces']['id'] );
		$this->assertSame( 1, $again['replaces']['version'] );

		$refused = Importer::import( $this->brand_zip(), 'harbour.zip', array( 'dry_run' => false ) );
		$this->assertWPError( $refused );
		$this->assertSame( 'windrose_livery_exists', $refused->get_error_code() );

		// Version 2: Capstan replaced by another file; the old Capstan file is no longer used by anything.
		$old_capstan = Library::get( $first['id'] )['files'][2]['stored'];
		$zip         = $this->brand_zip( array(), array( 'harbour/fonts/capstan/capstan-400-normal.woff2' => $this->woff2( 'capstan v2' ) ) );
		$second      = Importer::import(
			$zip,
			'harbour.zip',
			array(
				'dry_run' => false,
				'replace' => true,
			)
		);

		$this->assertSame( $first['id'], $second['id'] );
		$this->assertSame( 2, $second['version'] );
		$this->assertCount( 1, Library::all() );
		$this->assertFalse( Fonts::exists( $old_capstan ), 'The replaced font file is deleted.' );
		$this->assertTrue( Fonts::exists( Library::get( $first['id'] )['files'][0]['stored'] ), 'Anchorage is unchanged and kept.' );
	}

	public function test_same_title_for_another_theme_is_a_separate_variation(): void {
		Importer::import( $this->brand_zip(), 'harbour.zip', array( 'dry_run' => false ) );
		$other = Importer::import(
			$this->brand_zip(),
			'harbour.zip',
			array(
				'dry_run' => false,
				'theme'   => 'twentytwentyfive',
			)
		);
		$this->assertIsArray( $other );
		$this->assertCount( 2, Library::all() );
	}

	public function test_fonts_outside_the_folder_or_with_wrong_content_are_left_out(): void {
		$fonts = $this->brand_fonts();
		$fonts['fontFamilies'][0]['fontFace'][0]['src'] = array( '../../evil.woff2' );
		$fonts['fontFamilies'][1]['fontFace'][0]['src'] = array( 'fonts/capstan/fake.woff2' );
		$zip     = $this->brand_zip(
			array(),
			array(
				'evil.woff2'                       => $this->woff2( 'evil' ),
				'harbour/fonts/capstan/fake.woff2' => '<?php echo "not a font";',
			),
			$fonts
		);
		$preview = Importer::import( $zip, 'harbour.zip' );

		$this->assertSame( 0, $preview['files'] );
		$notes = implode( "\n", $preview['notes'] );
		$this->assertStringContainsString( 'not found in the package', $notes );
		$this->assertStringContainsString( 'fake.woff2 does not contain the font its name says', $notes );
	}

	public function test_entries_with_dot_dot_in_their_name_are_never_read(): void {
		$fonts = $this->brand_fonts();
		$fonts['fontFamilies'][0]['fontFace'][0]['src'] = array( '../outside.woff2' );
		$zip     = $this->brand_zip( array(), array( 'harbour/../outside.woff2' => $this->woff2( 'outside' ) ), $fonts );
		$preview = Importer::import( $zip, 'harbour.zip' );
		$this->assertSame( 2, $preview['files'], 'Only Capstan and its license.' );
		$this->assertStringContainsString( 'not found in the package', implode( "\n", $preview['notes'] ) );
	}

	public function test_packages_that_are_not_one_variation_are_refused(): void {
		$two = $this->zip(
			array(
				'a.json' => (string) wp_json_encode( $this->brand( 'A' ) ),
				'b.json' => (string) wp_json_encode( $this->brand( 'B' ) ),
			)
		);
		$this->assertSame( 'windrose_livery_zip_variation', Importer::import( $two, 'two.zip' )->get_error_code() );

		$none = $this->zip( array( 'readme.txt' => 'hello' ) );
		$this->assertSame( 'windrose_livery_zip_variation', Importer::import( $none, 'none.zip' )->get_error_code() );

		$broken = $this->zip( array( 'a.json' => '{not json' ) );
		$this->assertSame( 'windrose_livery_json', Importer::import( $broken, 'broken.zip' )->get_error_code() );

		$this->assertSame( 'windrose_livery_type', Importer::import( $this->json_file( $this->brand() ), 'brand.css' )->get_error_code() );
	}

	public function test_a_json_file_alone_is_imported_without_fonts(): void {
		$raw = $this->brand();
		$raw['settings']['typography']['fontFamilies'] = $this->brand_fonts()['fontFamilies'];
		$saved = Importer::import( $this->json_file( $raw ), 'harbour.json', array( 'dry_run' => false ) );

		$this->assertIsArray( $saved );
		$this->assertSame( 0, $saved['files'] );
		$item = Library::get( $saved['id'] );
		$this->assertArrayNotHasKey( 'fontFace', $item['data']['settings']['typography']['fontFamilies'][0] );
	}

	public function test_the_theme_is_guessed_from_preset_names(): void {
		// Ipsum and Twenty Twenty-Five share their color names since core r65224: other names tell them apart.
		$tt5                                   = $this->brand();
		$tt5['settings']['color']['palette'][] = array(
			'color' => '#ffd6e0',
			'name'  => 'Accent 2',
			'slug'  => 'accent-2',
		);
		$this->assertSame( 'twentytwentyfive', Importer::import( $this->json_file( $tt5 ), 'tt5.json' )['theme'], 'Only Twenty Twenty-Five has accent-2.' );

		// Font sizes no longer tell them apart (Ipsum's 2-x-large became xx-large in 7.2 RC4); font families do.
		$typed = $this->brand();
		$typed['styles']['elements']['h1']['typography']['fontFamily'] = 'var:preset|font-family|fira-code';
		$this->assertSame( 'twentytwentyfive', Importer::import( $this->json_file( $typed ), 'typed.json' )['theme'], 'Only Twenty Twenty-Five has fira-code.' );

		$typed['styles']['elements']['h1']['typography']['fontFamily'] = 'var(--wp--preset--font-family--jetbrains-mono)';
		$this->assertSame( 'ipsum', Importer::import( $this->json_file( $typed ), 'typed.json' )['theme'], 'Only Ipsum has jetbrains-mono.' );

		// A tie goes to the library site's active theme.
		$this->assertSame( 'ipsum', Importer::import( $this->json_file( $this->brand() ), 'b.json' )['theme'] );
		switch_theme( 'twentytwentyfive' );
		$this->assertSame( 'twentytwentyfive', Importer::import( $this->json_file( $this->brand() ), 'b.json' )['theme'] );
		switch_theme( 'ipsum' );

		$this->assertSame( 'windrose_livery_theme', Importer::import( $this->json_file( $this->brand() ), 'b.json', array( 'theme' => 'twentyeleven' ) )->get_error_code(), 'Only block themes.' );
	}

	public function test_export_writes_a_package_that_imports_to_the_same_variation(): void {
		$saved        = Importer::import( $this->brand_zip(), 'harbour.zip', array( 'dry_run' => false ) );
		$item         = Library::get( $saved['id'] );
		$zip          = Package::export( $item );
		$this->temp[] = $zip;

		$archive = new ZipArchive();
		$archive->open( $zip );
		$names = array();
		for ( $i = 0; $i < $archive->numFiles; $i++ ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase
			$names[] = $archive->getNameIndex( $i );
		}
		sort( $names );
		$this->assertSame(
			array(
				'harbour-brand/fonts.json',
				'harbour-brand/fonts/anchorage/OFL.txt',
				'harbour-brand/fonts/anchorage/anchorage-400-normal.woff2',
				'harbour-brand/fonts/capstan/OFL.txt',
				'harbour-brand/fonts/capstan/capstan-400-normal.woff2',
				'harbour-brand/harbour-brand.json',
			),
			$names
		);
		$variation = json_decode( (string) $archive->getFromName( 'harbour-brand/harbour-brand.json' ), true );
		$this->assertArrayNotHasKey( 'typography', $variation['settings'], 'Fonts are in fonts.json.' );
		$archive->close();

		// Import it as a new version of itself: same data.
		$again = Importer::import(
			$zip,
			'harbour-brand.zip',
			array(
				'dry_run' => false,
				'replace' => true,
			)
		);
		$this->assertSame( 2, $again['version'] );
		$this->assertSame( $saved['hash'], $again['hash'] );
	}

	public function test_only_license_texts_with_known_names_are_stored_and_always_as_txt(): void {
		$zip   = $this->brand_zip(
			array(),
			array(
				'harbour/fonts/anchorage/LICENSE.php'   => '<?php echo "not a license";',
				'harbour/fonts/anchorage/LICENSE.phtml' => '<?php echo "not a license";',
				'harbour/fonts/anchorage/COPYING.html'  => '<script>alert(1)</script>',
				'harbour/fonts/anchorage/COPYRIGHT.svg' => '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"/>',
				'harbour/fonts/anchorage/OFL.txt.php'   => '<?php echo "not a license";',
				'harbour/fonts/anchorage/OFL-1.1.txt'   => 'Another name',
				'harbour/fonts/capstan/LICENSE'         => "Copyright Capstan\nNo extension\n",
				'harbour/fonts/capstan/COPYING.md'      => "# Copying\n\nMarkdown\n",
			)
		);
		$saved = Importer::import( $zip, 'harbour.zip', array( 'dry_run' => false ) );

		$this->assertIsArray( $saved );
		$files = Library::get( $saved['id'] )['files'];
		$names = array_column( $files, 'name' );
		sort( $names );
		$this->assertSame( array( 'COPYING.txt', 'LICENSE.txt', 'OFL.txt', 'OFL.txt', 'anchorage-400-normal.woff2', 'capstan-400-normal.woff2' ), $names, 'A license named .md is a text too, kept as .txt.' );
		foreach ( $files as $file ) {
			$this->assertMatchesRegularExpression( '/\.(woff2|txt)$/', $file['stored'] );
		}
		$written = array_map( 'basename', (array) glob( Fonts::dir()['path'] . '/*' ) );
		$this->assertCount( 6, $written );
		$this->assertSame( array(), preg_grep( '/\.(woff2|txt)$/', $written, PREG_GREP_INVERT ), 'Nothing but fonts and .txt files in the fonts folder.' );
		$this->assertSame( array(), preg_grep( '/php|html|svg/i', $written ) );
	}

	/**
	 * @dataProvider refused_names
	 */
	public function test_nothing_but_fonts_and_txt_files_is_ever_written( string $name ): void {
		$stored = '0123456789abcdef-' . $name;
		$this->assertTrue( Fonts::valid_name( $stored ), 'The name has the stored shape: only its ending is refused.' );

		$result = Fonts::write( $stored, 'content' );

		$this->assertWPError( $result );
		$this->assertSame( 'windrose_livery_file_name', $result->get_error_code() );
		$this->assertFileDoesNotExist( Fonts::dir()['path'] . '/' . $stored );
	}

	/**
	 * @return array<string, array{string}>
	 */
	public static function refused_names(): array {
		return array(
			'php'          => array( 'LICENSE.php' ),
			'PHP'          => array( 'LICENSE.PHP' ),
			'phtml'        => array( 'LICENSE.phtml' ),
			'html'         => array( 'LICENSE.html' ),
			'svg'          => array( 'LICENSE.svg' ),
			'htaccess'     => array( 'x.htaccess' ),
			'no extension' => array( 'LICENSE' ),
			'txt then php' => array( 'OFL.txt.php' ),
			'trailing dot' => array( 'LICENSE.php.' ),
		);
	}

	public function test_fonts_and_txt_files_are_written(): void {
		foreach ( array( 'OFL.txt', 'a.woff2', 'a.woff', 'a.ttf', 'a.OTF' ) as $name ) {
			$this->assertTrue( Fonts::write( '0123456789abcdef-' . $name, 'content' ), $name );
			$this->assertFileExists( Fonts::dir()['path'] . '/0123456789abcdef-' . $name );
		}
		$this->assertWPError( Fonts::write( '0123456789abcdef-.htaccess', 'content' ), 'A name starting with a dot never had the stored shape.' );
	}

	public function test_stored_names_end_in_a_font_or_txt_extension(): void {
		$hash = substr( hash( 'sha256', 'x' ), 0, 16 );
		$this->assertSame( $hash . '-Inter-Regular.woff2', Fonts::stored_name( 'Inter-Regular.woff2', 'x' ), 'Unchanged for fonts.' );
		$this->assertSame( $hash . '-OFL.txt', Fonts::stored_name( 'OFL.txt', 'x' ), 'Unchanged for license texts.' );
		$this->assertSame( $hash . '-LICENSE.txt', Fonts::stored_name( 'LICENSE', 'x' ) );
		$this->assertSame( $hash . '-LICENSE-php.txt', Fonts::stored_name( 'LICENSE.php', 'x' ) );
		$this->assertSame( $hash . '-LICENSE-md.txt', Fonts::stored_name( 'LICENSE.md', 'x' ) );
		$this->assertSame( $hash . '-htaccess.txt', Fonts::stored_name( '.htaccess', 'x' ) );
		$long = Fonts::stored_name( str_repeat( 'a', 200 ) . '.woff2', 'x' );
		$this->assertStringEndsWith( '.woff2', $long, 'A long name keeps its extension.' );
		$this->assertSame( 16 + 1 + 120, strlen( $long ) );
		$dotted = Fonts::stored_name( str_repeat( 'a', 113 ) . '.b.woff2', 'x' );
		$this->assertTrue( Fonts::valid_name( $dotted ), 'Cut just after a dot: no two dots in a row.' );
		$this->assertStringEndsWith( 'a.woff2', $dotted );
		$this->assertTrue( Fonts::write( $dotted, 'content' ) );
		foreach ( array( 'x.php', 'x.phtml', 'x.html', 'x.svg', 'x.htaccess', 'x.txt.php', 'x' ) as $name ) {
			$stored = Fonts::stored_name( $name, 'x' );
			$this->assertTrue( Fonts::valid_name( $stored ) && Fonts::allowed_extension( $stored ), $name );
			$this->assertSame( 1, substr_count( $stored, '.' ), $name );
		}
	}

	public function test_a_license_stored_under_another_ending_is_copied_as_txt(): void {
		// A site's own style whose license was stored without .txt (as versions before 0.9.10 did).
		$saved  = Library::with_scope( self::$ipsum_site, fn() => Importer::import( $this->brand_zip(), 'harbour.zip', array( 'dry_run' => false ) ) );
		$folder = Library::with_scope( self::$ipsum_site, static fn(): string => Fonts::dir()['path'] );
		switch_to_blog( self::$ipsum_site );
		$files = json_decode( (string) get_post_meta( $saved['id'], Library::META_FILES, true ), true );
		foreach ( $files as $i => $file ) {
			if ( 'license' === $file['kind'] && 'anchorage' === $file['family'] ) {
				$old = substr( $file['stored'], 0, -4 ) . '.php';
				rename( $folder . '/' . $file['stored'], $folder . '/' . $old );
				$files[ $i ]['stored'] = $old;
				$files[ $i ]['name']   = 'OFL.php';
			}
		}
		update_post_meta( $saved['id'], Library::META_FILES, wp_slash( (string) wp_json_encode( $files ) ) );
		restore_current_blog();
		Library::flush();

		$copy = Importer::copy_to_shared( self::$ipsum_site, $saved['id'], array( 'dry_run' => false ) );

		$this->assertIsArray( $copy );
		$shared = Library::get( $copy['id'] )['files'];
		$this->assertCount( 4, $shared, 'The license travels with its font.' );
		foreach ( $shared as $file ) {
			$this->assertMatchesRegularExpression( '/\.(woff2|txt)$/', $file['stored'] );
			$this->assertMatchesRegularExpression( '/\.(woff2|txt)$/', $file['name'] );
			$this->assertTrue( Fonts::exists( $file['stored'] ) );
		}
		$this->assertSame( array(), preg_grep( '/\.(woff2|txt)$/', array_map( 'basename', (array) glob( Fonts::dir()['path'] . '/*' ) ), PREG_GREP_INVERT ) );
	}
}
