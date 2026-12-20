<?php
use Snow_Monkey\Plugin\Forms\App\Model\Directory;
use Snow_Monkey\Plugin\Forms\App\Model\Csrf;
use Snow_Monkey\Plugin\Forms\App\Model\Meta;
use Snow_Monkey\Plugin\Forms\Bootstrap;
use function Snow_Monkey\Plugin\Forms\snow_monkey_forms_uninstall;

class UploadCleanupTest extends WP_UnitTestCase {
	private $uploads;
	private $permissions = array();

	public function set_up() {
		parent::set_up();
		delete_transient( 'snow_monkey_forms_cleanup_throttle' );

		// Keep cleanup and uninstall tests isolated from other uploads.
		$this->uploads = path_join( get_temp_dir(), 'smf-' . wp_generate_uuid4() );
		wp_mkdir_p( $this->uploads );
		add_filter(
			'upload_dir',
			function ( $dirs ) {
				$dirs['basedir'] = $this->uploads;
				return $dirs;
			}
		);
	}

	public function tear_down() {
		foreach ( array_reverse( $this->permissions, true ) as $path => $mode ) {
			if ( ! is_link( $path ) && file_exists( $path ) ) {
				chmod( $path, $mode );
			}
		}

		$this->_remove_tree( $this->uploads );
		parent::tear_down();
	}

	private function _remove_tree( $dir ) {
		$files = new RecursiveIteratorIterator(
			new RecursiveDirectoryIterator( $dir, FilesystemIterator::SKIP_DOTS ),
			RecursiveIteratorIterator::CHILD_FIRST
		);
		foreach ( $files as $file ) {
			if ( ! $file->isLink() && $file->isDir() ) {
				rmdir( $file->getPathname() );
			} else {
				unlink( $file->getPathname() );
			}
		}
		rmdir( $dir );
	}

	private function _directories_in_order( $dir ) {
		$paths = array();
		foreach ( new FilesystemIterator( $dir ) as $entry ) {
			if ( $entry->isDir() && ! $entry->isLink() ) {
				$paths[] = $entry->getPathname();
			}
		}
		return $paths;
	}

	private function _chmod( $path, $mode ) {
		$this->permissions[ $path ] = fileperms( $path ) & 0777;
		chmod( $path, $mode );
		clearstatcache();
		if ( is_dir( $path ) && ( ( 0555 === $mode && is_writable( $path ) ) || ( 0000 === $mode && is_readable( $path ) ) ) ) {
			$this->markTestSkipped( 'Requires a user subject to directory permissions.' );
		}
	}

	private function _symlink( $target, $link ) {
		if ( ! function_exists( 'symlink' ) || ! @symlink( $target, $link ) ) {
			$this->markTestSkipped( 'Symlinks are unavailable.' );
		}
	}

	private function _cleanup_log( $callback ) {
		$log = path_join( $this->uploads, wp_generate_uuid4() . '.log' );
		$old = ini_set( 'error_log', $log );
		try {
			$callback();
			return file_exists( $log ) ? file_get_contents( $log ) : '';
		} finally {
			ini_set( 'error_log', $old );
		}
	}

	private function _create_file( $path, $age ) {
		$file = path_join( Directory::get(), $path );
		wp_mkdir_p( dirname( $file ) );
		touch( $file, time() - $age );
		return $file;
	}

	public function test_cleanup_expires_files_across_tokens_and_forms() {
		$old       = $this->_create_file( 'oldtoken/123/file/old.txt', DAY_IN_SECONDS );
		$expired   = $this->_create_file( 'othertoken/456/file/expired.txt', 940 );
		$recent    = $this->_create_file( 'othertoken/456/file/recent.txt', 60 );
		$htaccess  = path_join( Directory::get(), '.htaccess' );
		$bootstrap = new Bootstrap();
		touch( $htaccess, time() - DAY_IN_SECONDS );

		$bootstrap->_do_empty_save_dir();

		$this->assertFileDoesNotExist( $old );
		$this->assertDirectoryDoesNotExist( path_join( Directory::get(), 'oldtoken' ) );
		$this->assertFileDoesNotExist( $expired );
		$this->assertFileExists( $recent );
		$this->assertFileExists( $htaccess );

		touch( $recent, time() - 940 );
		$bootstrap->_do_empty_save_dir();
		$this->assertFileExists( $recent );
		delete_transient( 'snow_monkey_forms_cleanup_throttle' );
		$bootstrap->_do_empty_save_dir();
		$this->assertFileDoesNotExist( $recent );
		$this->assertDirectoryDoesNotExist( path_join( Directory::get(), 'othertoken' ) );
	}

	public function test_cleanup_respects_filtered_survival_time() {
		$file    = $this->_create_file( 'token/123/file/test.txt', 940 );
		$expired = $this->_create_file( 'token/123/file/expired.txt', HOUR_IN_SECONDS + 60 );
		$calls   = 0;
		add_filter(
			'snow_monkey_forms/saved_files/survival_time',
			function () use ( &$calls ) {
				++$calls;
				return HOUR_IN_SECONDS;
			}
		);

		( new Bootstrap() )->_do_empty_save_dir();
		$this->assertFileExists( $file );
		$this->assertFileDoesNotExist( $expired );
		$this->assertSame( 1, $calls );
	}

	public function test_default_expiry_boundary() {
		$dir = path_join( Directory::get(), 'token/123/file' );
		wp_mkdir_p( $dir );
		$boundary = path_join( $dir, 'boundary.txt' );
		$expired  = path_join( $dir, 'expired.txt' );

		// Repeat if the clock ticks between setting mtimes and computing the cutoff.
		for ( $i = 0; $i < 3; ++$i ) {
			delete_transient( 'snow_monkey_forms_cleanup_throttle' );
			$now = time();
			touch( $boundary, $now - 900 );
			touch( $expired, $now - 901 );
			Directory::cleanup_expired_files();
			if ( time() === $now ) {
				$this->assertFileExists( $boundary );
				$this->assertFileDoesNotExist( $expired );
				return;
			}
			wp_mkdir_p( $dir );
		}
		$this->fail( 'Could not measure the expiry boundary in one second.' );
	}

	public function test_cleanup_preserves_new_empty_directories() {
		$base   = Directory::get();
		$recent = path_join( $base, 'new/123/file' );
		$old    = path_join( $base, 'oldtoken' );
		wp_mkdir_p( $recent );
		wp_mkdir_p( $old );
		touch( $old, time() - DAY_IN_SECONDS );

		Directory::cleanup_expired_files();
		$this->assertDirectoryExists( $recent );
		$this->assertDirectoryDoesNotExist( $old );
	}

	public function test_cleanup_exempts_only_the_root_htaccess_from_expiry() {
		$access  = $this->_create_file( '.htaccess', DAY_IN_SECONDS );
		$mtime   = filemtime( $access );
		$recent  = $this->_create_file( 'recent.txt', 60 );
		$expired = array();
		foreach ( array( 'index.php', 'index.html', 'web.config', 'old.txt', 'token/123/file/.htaccess' ) as $name ) {
			$expired[] = $this->_create_file( $name, DAY_IN_SECONDS );
		}

		Directory::cleanup_expired_files();

		$this->assertFileExists( $access );
		$this->assertSame( $mtime, filemtime( $access ) );
		$this->assertFileExists( $recent );
		foreach ( $expired as $file ) {
			$this->assertFileDoesNotExist( $file );
		}
	}

	public function test_read_only_files_are_removed_from_writable_directories() {
		$file = $this->_create_file( 'token/123/file/test.txt', 940 );
		$this->_chmod( dirname( $file ), 0755 );
		$this->_chmod( $file, 0444 );
		Directory::cleanup_expired_files();
		$this->assertFileDoesNotExist( $file );

		$access = path_join( Directory::get(), '.htaccess' );
		$this->_chmod( $access, 0444 );
		Directory::remove_upload_dir();
		$this->assertDirectoryDoesNotExist( dirname( $access ) );
	}

	public function test_individual_removal_keeps_its_scope_and_failure_contract() {
		Csrf::save_token();
		Meta::init( array( 'formid' => 123 ) );
		$dir  = Directory::generate_user_dirpath( 123 );
		$file = path_join( $dir, 'test.txt' );
		touch( $file );

		$this->assertFalse( Directory::remove( Directory::get() ) );
		$this->assertFalse( Directory::do_empty( Directory::get(), true ) );
		$this->assertFileExists( $file );
		try {
			Directory::remove( $dir );
			$this->fail( 'Removing a non-empty directory should fail.' );
		} catch ( RuntimeException $e ) {
			$this->assertStringContainsString( "Can't remove directory", $e->getMessage() );
		}
		$this->assertTrue( Directory::do_empty( $dir, true ) );
		$this->assertFileDoesNotExist( $file );
		$this->assertTrue( Directory::remove( $dir ) );
	}

	public function test_failed_deletions_do_not_block_other_tokens_or_remove_protection() {
		$base = Directory::get();
		$this->_create_file( 'one/123/file/test.txt', 940 );
		$this->_create_file( 'two/123/file/test.txt', 940 );
		// Make the first token in filesystem order fail.
		$tokens  = array_map( 'basename', $this->_directories_in_order( $base ) );
		$blocked = path_join( $base, $tokens[0] . '/123/file/test.txt' );
		$other   = path_join( $base, $tokens[1] . '/123/file/test.txt' );
		$access  = path_join( $base, '.htaccess' );
		$web     = $this->_create_file( 'web.config', 60 );
		$second  = $this->_create_file( $tokens[0] . '/123/file/second.txt', 940 );
		$this->_chmod( $blocked, 0444 );
		$this->_chmod( dirname( $blocked ), 0555 );

		$log = $this->_cleanup_log( array( Directory::class, 'cleanup_expired_files' ) );
		$this->assertStringContainsString( 'Upload cleanup: 2 ', $log );
		$this->assertSame( 1, substr_count( $log, '[Snow Monkey Forms]' ) );
		$this->assertStringNotContainsString( 'test.txt', $log );
		$this->assertFileExists( $blocked );
		$this->assertFileDoesNotExist( $other );
		$this->assertFileExists( $access );
		$this->assertFileExists( $web );

		$this->_create_file( $tokens[1] . '/123/file/test.txt', 60 );
		$index = $this->_create_file( 'index.php', 60 );
		$html  = $this->_create_file( 'index.html', 60 );
		$log   = $this->_cleanup_log( array( Directory::class, 'remove_upload_dir' ) );
		$this->assertStringContainsString( 'Upload uninstall: 2 ', $log );
		$this->assertSame( 1, substr_count( $log, '[Snow Monkey Forms]' ) );
		$this->assertFileExists( $blocked );
		$this->assertFileExists( $second );
		$this->assertFileDoesNotExist( $other );
		$this->assertFileExists( $access );
		$this->assertFileDoesNotExist( $web );
		$this->assertFileDoesNotExist( $index );
		$this->assertFileDoesNotExist( $html );
	}

	public function test_uninstall_keeps_base_when_htaccess_cannot_be_removed() {
		$base = Directory::get();
		$this->_chmod( $base, 0555 );
		$log = $this->_cleanup_log( array( Directory::class, 'remove_upload_dir' ) );
		$this->assertStringContainsString( 'Upload uninstall: 1 ', $log );
		$this->assertFileExists( path_join( $base, '.htaccess' ) );
	}

	public function test_unreadable_subdirectory_does_not_stop_cleanup() {
		$base = Directory::get();
		$this->_create_file( 'one/123/file/test.txt', 940 );
		$this->_create_file( 'two/123/file/test.txt', 940 );
		list( $first, $second ) = $this->_directories_in_order( $base );
		$other = path_join( $second, '123/file/test.txt' );
		$this->_chmod( path_join( $first, '123/file' ), 0000 );
		$log = $this->_cleanup_log( array( Directory::class, 'cleanup_expired_files' ) );
		$this->assertStringContainsString( 'Upload cleanup: 1 ', $log );
		$this->assertFileDoesNotExist( $other );
		$this->_create_file( basename( $second ) . '/123/file/test.txt', 60 );
		$this->assertFileExists( $other );
		$this->assertSame( array( $first, $second ), $this->_directories_in_order( $base ) );
		$log = $this->_cleanup_log( array( Directory::class, 'remove_upload_dir' ) );
		$this->assertStringContainsString( 'Upload uninstall: 1 ', $log );
		$this->assertFileDoesNotExist( $other );
		$this->assertFileExists( path_join( $this->uploads, 'smf-uploads/.htaccess' ) );
	}

	public function test_cleanup_depth_boundary() {
		$at_limit   = $this->_create_file( str_repeat( 'a/', 16 ) . 'old.txt', 901 );
		$over_limit = $this->_create_file( str_repeat( 'b/', 17 ) . 'old.txt', 901 );
		$access     = path_join( Directory::get(), '.htaccess' );

		$log = $this->_cleanup_log( array( Directory::class, 'cleanup_expired_files' ) );
		$this->assertStringContainsString( 'Upload cleanup: 1 ', $log );
		$this->assertDirectoryDoesNotExist( dirname( $at_limit ) );
		$this->assertFileExists( $over_limit );

		$recent = $this->_create_file( str_repeat( 'a/', 16 ) . 'new.txt', 0 );
		$log    = $this->_cleanup_log( array( Directory::class, 'remove_upload_dir' ) );
		$this->assertStringContainsString( 'Upload uninstall: 1 ', $log );
		$this->assertDirectoryDoesNotExist( dirname( $recent ) );
		$this->assertFileExists( $over_limit );
		$this->assertFileExists( $access );
	}

	public function test_deep_subtree_does_not_block_other_tokens() {
		$base = Directory::get();
		mkdir( path_join( $base, 'one' ) );
		mkdir( path_join( $base, 'two' ) );
		list( $first, $second ) = $this->_directories_in_order( $base );
		$deep = $first . str_repeat( '/d', 260 );
		wp_mkdir_p( $deep );
		$other = $this->_create_file( basename( $second ) . '/123/file/test.txt', 940 );
		$log   = $this->_cleanup_log( array( Directory::class, 'cleanup_expired_files' ) );
		$this->assertFileDoesNotExist( $other );
		$this->assertDirectoryExists( $deep );
		$this->assertStringContainsString( 'Upload cleanup: 1 ', $log );
		$this->_create_file( basename( $second ) . '/123/file/test.txt', 60 );
		$log = $this->_cleanup_log( array( Directory::class, 'remove_upload_dir' ) );
		$this->assertStringContainsString( 'Upload uninstall: 1 ', $log );
		$this->assertFileDoesNotExist( $other );
		$this->assertDirectoryExists( $deep );
		$this->assertFileExists( path_join( $base, '.htaccess' ) );
	}

	public function test_absent_upload_directory_does_not_use_cleanup_transients() {
		$reads  = did_filter( 'pre_transient_snow_monkey_forms_cleanup_throttle' );
		$writes = did_filter( 'pre_set_transient_snow_monkey_forms_cleanup_throttle' );
		( new Bootstrap() )->_do_empty_save_dir();
		$this->assertSame( $reads, did_filter( 'pre_transient_snow_monkey_forms_cleanup_throttle' ) );
		$this->assertSame( $writes, did_filter( 'pre_set_transient_snow_monkey_forms_cleanup_throttle' ) );
		$this->assertDirectoryDoesNotExist( path_join( $this->uploads, 'smf-uploads' ) );
	}

	public function test_cleanup_skips_recent_files_without_spending_the_deletion_budget() {
		$dir = path_join( Directory::get(), 'token/123/file' );
		wp_mkdir_p( $dir );
		for ( $i = 0; $i < 900; ++$i ) {
			touch( path_join( $dir, "$i.txt" ) );
		}
		$flags = FilesystemIterator::CURRENT_AS_PATHNAME | FilesystemIterator::SKIP_DOTS;
		$paths = iterator_to_array( new FilesystemIterator( $dir, $flags ), false );
		$this->assertCount( 900, $paths );
		foreach ( array_slice( $paths, 300 ) as $path ) {
			touch( $path, time() - DAY_IN_SECONDS );
		}

		// Each pass starts at the beginning and removes up to 256 expired files.
		foreach ( array( 644, 388, 300 ) as $remaining ) {
			delete_transient( 'snow_monkey_forms_cleanup_throttle' );
			Directory::cleanup_expired_files();
			$this->assertCount( $remaining, new FilesystemIterator( $dir ) );
		}
		$kept = iterator_to_array( new FilesystemIterator( $dir, $flags ), false );
		$this->assertEqualsCanonicalizing( array_slice( $paths, 0, 300 ), $kept );
	}

	public function test_cleanup_counts_empty_directories_towards_the_same_limit() {
		$dir = path_join( Directory::get(), 'token/123/file' );
		wp_mkdir_p( $dir );
		for ( $i = 0; $i < 255; ++$i ) {
			touch( path_join( $dir, "$i.txt" ), time() - DAY_IN_SECONDS );
		}

		Directory::cleanup_expired_files();

		// The field directory is deletion 256. Do not remove its parent as well.
		$this->assertDirectoryDoesNotExist( $dir );
		$this->assertDirectoryExists( dirname( $dir ) );
	}

	public function test_cleanup_stops_at_the_deadline_even_without_deletions() {
		$file = $this->_create_file( 'token/123/file/old.txt', DAY_IN_SECONDS );
		$slow = function ( $seconds ) {
			sleep( 2 );
			return $seconds;
		};
		add_filter( 'snow_monkey_forms/saved_files/survival_time', $slow );
		Directory::cleanup_expired_files();
		remove_filter( 'snow_monkey_forms/saved_files/survival_time', $slow );
		$this->assertFileExists( $file );

		delete_transient( 'snow_monkey_forms_cleanup_throttle' );
		Directory::cleanup_expired_files();
		$this->assertFileDoesNotExist( $file );
	}

	public function test_concurrent_cleanup_does_not_wait_for_another_scan() {
		$file = $this->_create_file( 'token/123/file/test.txt', 940 );
		$lock = @fopen( Directory::get(), 'r' );
		if ( ! $lock || ! flock( $lock, LOCK_EX | LOCK_NB ) ) {
			$this->markTestSkipped( 'Directory locking is unavailable.' );
		}
		try {
			Directory::cleanup_expired_files();
			$this->assertFileExists( $file );
		} finally {
			fclose( $lock );
		}
		Directory::cleanup_expired_files();
		$this->assertFileDoesNotExist( $file );
	}

	public function test_large_token_backlog_is_bounded_only_during_regular_cleanup() {
		$base = Directory::get();
		for ( $i = 0; $i < 600; ++$i ) {
			$dir = path_join( $base, 'token' . $i );
			mkdir( $dir );
			touch( $dir, time() - DAY_IN_SECONDS );
		}

		Directory::cleanup_expired_files();
		$this->assertCount( 600 - 256, $this->_directories_in_order( $base ) );
		$this->assertFileExists( path_join( $base, '.htaccess' ) );

		$this->_create_file( 'recent/123/file/new.txt', 30 );
		Directory::remove_upload_dir();
		$this->assertDirectoryDoesNotExist( $base );
		$this->assertFalse( get_transient( 'snow_monkey_forms_cleanup_throttle' ) );
	}

	public function test_invalid_upload_settings_fail_closed() {
		$file = $this->_create_file( 'token/123/file/test.txt', 940 );
		foreach ( array( array( 'error' => 'failed' ), array( 'basedir' => '' ), array( 'basedir' => array() ), array( 'basedir' => 'relative' ) ) as $invalid ) {
			$filter = function ( $dirs ) use ( $invalid ) {
				return array_merge( $dirs, $invalid );
			};
			add_filter( 'upload_dir', $filter );
			try {
				Directory::cleanup_expired_files();
				Directory::remove_upload_dir();
				$this->assertFileExists( $file );
				Directory::get();
				$this->fail( 'Expected invalid settings to be rejected.' );
			} catch ( RuntimeException $e ) {
				$this->assertStringContainsString( 'upload base directory', $e->getMessage() );
			} finally {
				remove_filter( 'upload_dir', $filter );
			}
		}
	}

	public function test_uninstall_removes_all_uploads_and_base_directory() {
		$base = Directory::get();
		$this->_create_file( 'oldtoken/123/file/old.txt', DAY_IN_SECONDS );
		$this->_create_file( 'othertoken/456/file/recent.txt', 60 );

		snow_monkey_forms_uninstall();

		$this->assertDirectoryDoesNotExist( $base );

		( new Bootstrap() )->_do_empty_save_dir();
		$this->assertDirectoryDoesNotExist( $base );
	}

	public function test_cleanup_and_uninstall_do_not_follow_links() {
		$base    = Directory::get();
		$outside = path_join( $this->uploads, 'outside' );
		$file    = path_join( $outside, 'keep.txt' );
		wp_mkdir_p( $outside );
		touch( $file, time() - DAY_IN_SECONDS );
		$this->_symlink( $outside, path_join( $base, 'link' ) );
		$this->_symlink( $file, path_join( $base, 'link.txt' ) );
		$this->_symlink( path_join( $outside, 'missing' ), path_join( $base, 'broken' ) );
		$field = path_join( $base, 'token/123/file' );
		wp_mkdir_p( $field );
		$this->_symlink( $outside, path_join( $field, 'link_dir' ) );
		$this->_symlink( $file, path_join( $field, 'link.txt' ) );
		$this->_symlink( path_join( $outside, 'missing' ), path_join( $field, 'broken' ) );
		$htaccess = path_join( $base, '.htaccess' );
		unlink( $htaccess );
		$this->_symlink( $file, $htaccess );

		( new Bootstrap() )->_do_empty_save_dir();
		$this->assertFileExists( $file );
		$this->assertTrue( is_link( path_join( $base, 'link.txt' ) ) );
		$this->assertTrue( is_link( path_join( $base, 'broken' ) ) );
		$this->assertTrue( is_link( $htaccess ) );
		foreach ( array( 'link_dir', 'link.txt', 'broken' ) as $link ) {
			$this->assertTrue( is_link( path_join( $field, $link ) ) );
		}

		snow_monkey_forms_uninstall();
		foreach ( array( 'link_dir', 'link.txt', 'broken' ) as $link ) {
			$this->assertFalse( is_link( path_join( $field, $link ) ) );
		}
		$this->assertFileExists( $file );
		$this->assertDirectoryDoesNotExist( $base );
	}

	public function test_cleanup_and_uninstall_ignore_linked_base_directory() {
		$outside = path_join( $this->uploads, 'outside' );
		$file    = path_join( $outside, 'keep.txt' );
		wp_mkdir_p( $outside );
		touch( $file, time() - DAY_IN_SECONDS );
		$this->_symlink( $outside, path_join( $this->uploads, 'smf-uploads' ) );

		( new Bootstrap() )->_do_empty_save_dir();
		snow_monkey_forms_uninstall();

		$this->assertFileExists( $file );
		$this->assertFileDoesNotExist( path_join( $outside, '.htaccess' ) );
	}
}
