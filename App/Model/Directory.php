<?php
/**
 * @package snow-monkey-forms
 * @author inc2734
 * @license GPL-2.0+
 */

namespace Snow_Monkey\Plugin\Forms\App\Model;

use SplFileInfo;
use FilesystemIterator;
use Snow_Monkey\Plugin\Forms\App\Model\Csrf;
use Snow_Monkey\Plugin\Forms\App\Model\Meta;
use Snow_Monkey\Plugin\Forms\App\Helper;

class Directory {

	private const CLEANUP_LIMIT      = 256;
	private const CLEANUP_TIME_LIMIT = 2.0;
	private const CLEANUP_MAX_DEPTH  = 16;
	private const CLEANUP_THROTTLE   = 'snow_monkey_forms_cleanup_throttle';

	/**
	 * Return the upload base directory without creating it.
	 *
	 * @return string|false
	 */
	private static function _get_base_dir() {
		$upload_dir = wp_get_upload_dir();
		$basedir    = $upload_dir['basedir'] ?? null;
		if ( ! empty( $upload_dir['error'] ) || ! is_string( $basedir ) || '' === $basedir || false !== strpos( $basedir, "\0" ) ) {
			return false;
		}

		// Only local, absolute paths support the filesystem checks used below.
		$absolute = '/' === DIRECTORY_SEPARATOR
			? '/' === $basedir[0]
			: path_is_absolute( str_replace( '/', '\\', $basedir ) );
		if ( ! $absolute ) {
			return false;
		}

		return path_join( $basedir, 'smf-uploads' );
	}

	/**
	 * Return the path to the directory where the files are saved.
	 *
	 * @return string
	 * @throws \RuntimeException When can't create upload base directory.
	 */
	public static function get() {
		$save_dir = static::_get_base_dir();

		if ( ! $save_dir || ! wp_mkdir_p( $save_dir ) || ! static::_create_htaccess( $save_dir ) ) {
			throw new \RuntimeException( '[Snow Monkey Forms] Can\'t create upload base directory.' );
		}

		return $save_dir;
	}

	/**
	 * Remove expired uploads, including those from previous sessions.
	 */
	public static function cleanup_expired_files() {
		static::_cleanup_upload_dir( false );
	}

	/**
	 * Remove all uploads and the base directory on uninstall.
	 *
	 * @internal
	 */
	public static function remove_upload_dir() {
		static::_cleanup_upload_dir( true );
		delete_transient( self::CLEANUP_THROTTLE );
	}

	/**
	 * Clean only the plugin's fixed directory, independently of the current form.
	 *
	 * @param boolean $force Remove the entire directory on uninstall.
	 */
	private static function _cleanup_upload_dir( $force ) {
		$base_dir = static::_get_base_dir();
		if ( ! $base_dir || is_link( $base_dir ) || ! is_dir( $base_dir ) ) {
			return;
		}

		if ( ! $force && get_transient( self::CLEANUP_THROTTLE ) ) {
			return;
		}

		// Only uninstall waits for a running batch. No lock file is created.
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Opening a directory is platform dependent.
		$lock = @fopen( $base_dir, 'r' );
		if ( $lock && ! flock( $lock, LOCK_EX | ( $force ? 0 : LOCK_NB ), $would_block ) && $would_block ) {
			fclose( $lock );
			return;
		}

		$state = array(
			'deleted'  => 0,
			'paused'   => false,
			'failures' => 0,
			'force'    => $force,
		);

		try {
			if ( ! $force ) {
				$state['deadline'] = microtime( true ) + self::CLEANUP_TIME_LIMIT;
				set_transient( self::CLEANUP_THROTTLE, 1, 30 );
				$state['cutoff'] = time() - apply_filters( 'snow_monkey_forms/saved_files/survival_time', 60 * 15 );
				static::_ensure_protection( $base_dir, $state );
			}

			static::_clean_children( $base_dir, 0, $state );
			if ( $force ) {
				static::_remove_empty_base_dir( $base_dir );
			}
		} catch ( \RuntimeException $e ) {
			if ( is_dir( $base_dir ) ) {
				++$state['failures'];
			}
		} finally {
			// An upload may have arrived between the last check and rmdir().
			if ( $force && ! is_link( $base_dir ) && is_dir( $base_dir ) ) {
				$state['failures'] = max( 1, $state['failures'] );
				static::_ensure_protection( $base_dir, $state );
			}
			if ( $lock ) {
				fclose( $lock );
			}
			if ( $state['failures'] ) {
				error_log( sprintf( '[Snow Monkey Forms] Upload %1$s: %2$d failed operations.', $force ? 'uninstall' : 'cleanup', $state['failures'] ) );
			}
		}
	}

	/**
	 * Keep cleaning other entries even if access protection cannot be created.
	 *
	 * @param string $base_dir Upload base directory.
	 * @param array  $state    Shared cleanup state.
	 */
	private static function _ensure_protection( $base_dir, &$state ) {
		if ( ! is_link( path_join( $base_dir, '.htaccess' ) ) ) {
			try {
				static::_create_htaccess( $base_dir );
			} catch ( \RuntimeException $e ) {
				++$state['failures'];
			}
		}
	}

	/**
	 * Visit children before removing their parent.
	 *
	 * @param string $dir   Current directory.
	 * @param int    $depth Directory depth relative to the upload base.
	 * @param array  $state Shared cleanup budget and failures.
	 * @return boolean Whether this pass removed any immediate children.
	 */
	private static function _clean_children( $dir, $depth, &$state ) {
		$removed = false;

		foreach ( new FilesystemIterator( $dir ) as $entry ) {
			if ( ! $state['force'] && microtime( true ) >= $state['deadline'] ) {
				$state['paused'] = true;
				break;
			}

			try {
				$deleted = static::_clean_entry( $entry, $depth, $state );
			} catch ( \RuntimeException $e ) {
				$path = $entry->getPathname();
				clearstatcache( true, $path );
				$deleted = false;
				if ( file_exists( $path ) || is_link( $path ) ) {
					++$state['failures'];
				}
			}

			// Count successful removals across all levels, including empty directories.
			if ( $deleted ) {
				$removed = true;
				++$state['deleted'];
				// Stop before unwinding the recursion can remove more parents.
				if ( ! $state['force'] && ( self::CLEANUP_LIMIT === $state['deleted'] || microtime( true ) >= $state['deadline'] ) ) {
					$state['paused'] = true;
				}
			}

			if ( $state['paused'] ) {
				break;
			}
		}

		return $removed;
	}

	/**
	 * Clean an entry found by the fixed-root traversal.
	 *
	 * @param SplFileInfo $entry Current entry.
	 * @param int         $depth Depth of the containing directory.
	 * @param array       $state Shared cleanup state.
	 * @return boolean Whether the entry was removed.
	 */
	private static function _clean_entry( SplFileInfo $entry, $depth, &$state ) {
		$path = $entry->getPathname();
		$link = $entry->isLink();
		if ( ! $state['force'] && $link ) {
			return false;
		}

		$removed = false;
		if ( ! $link && $entry->isDir() ) {
			// Do not spend every batch descending the same unexpected subtree.
			if ( $depth >= self::CLEANUP_MAX_DEPTH ) {
				++$state['failures'];
				return false;
			}
			$removed = static::_clean_children( $path, $depth + 1, $state );
			if ( $state['paused'] || ! static::is_empty( $path ) ) {
				return false;
			}
		} elseif ( 0 === $depth && '.htaccess' === $entry->getFilename() ) {
			// Only uninstall may remove the root .htaccess, after all uploads are gone.
			return false;
		}

		// Removing a child refreshes the directory mtime. Spare new, untouched directories.
		if ( ! $state['force'] && ! $removed && $entry->getMTime() >= $state['cutoff'] ) {
			return false;
		}

		return static::_remove_entry( $entry );
	}

	/**
	 * Keep access controls until no uploads remain. Remove .htaccess last.
	 *
	 * @param string $base_dir Upload base directory.
	 */
	private static function _remove_empty_base_dir( $base_dir ) {
		$htaccess = null;
		foreach ( new FilesystemIterator( $base_dir ) as $entry ) {
			if ( '.htaccess' !== $entry->getFilename() || ( ! $entry->isLink() && $entry->isDir() ) ) {
				return;
			}
			$htaccess = $entry;
		}

		if ( $htaccess ) {
			static::_remove_entry( $htaccess );
		}

		if ( static::is_empty( $base_dir ) ) {
			static::_remove_entry( new SplFileInfo( $base_dir ) );
		}
	}

	/**
	 * Return the path to the user directory.
	 *
	 * @param int $form_id Form ID.
	 * @param boolean $do_create_directory Create user directory if true.
	 * @return string
	 * @throws \RuntimeException When directory name is not token value.
	 */
	public static function generate_user_dirpath( $form_id, $do_create_directory = true ) {
		$saved_token = Csrf::saved_token();

		if ( ! Helper::is_valid_token_format( $saved_token ) ) {
			throw new \RuntimeException(
				sprintf(
					'[Snow Monkey Forms] Failed to generate user directory path. The directory name is "%1$s"',
					esc_html( $saved_token )
				)
			);
		}

		$form_id = Helper::sanitize_form_id( $form_id );
		if ( false === $form_id ) {
			throw new \RuntimeException( '[Snow Monkey Forms] Invalid form ID.' );
		}

		$user_dir = path_join( static::get(), $saved_token );
		$user_dir = path_join( $user_dir, (string) $form_id );

		if ( $do_create_directory && ! wp_mkdir_p( $user_dir ) ) {
			throw new \RuntimeException( '[Snow Monkey Forms] Can\'t create user directory.' );
		}

		return $user_dir;
	}

	/**
	 * Return the path to the user directory where the files are saved.
	 *
	 * @param string $name The name attribute value.
	 * @return string
	 * @throws \RuntimeException When directory name is not token value.
	 */
	public static function generate_user_file_dirpath( $name ) {
		$form_id = Meta::get_formid();
		if ( ! static::_is_valid_path_segment( $name ) ) {
			throw new \RuntimeException( '[Snow Monkey Forms] Invalid file reference requested.' );
		}

		$user_dir      = static::generate_user_dirpath( $form_id );
		$user_file_dir = path_join( $user_dir, $name );
		if ( ! static::_is_within_expected_dir_candidate( $user_file_dir ) ) {
			throw new \RuntimeException( '[Snow Monkey Forms] Invalid file reference requested.' );
		}

		if ( ! wp_mkdir_p( $user_file_dir ) ) {
			throw new \RuntimeException(
				sprintf(
					'[Snow Monkey Forms] Can\'t create user directory for %1$s.',
					esc_html( $name )
				)
			);
		}

		return $user_file_dir;
	}

	/**
	 * Returns true if the directory is empty.
	 *
	 * @param string $dir Target directory.
	 * @return boolean
	 */
	public static function is_empty( $dir ) {
		$iterator = new \FilesystemIterator( $dir );
		return ! $iterator->valid();
	}

	/**
	 * Empty the directory.
	 *
	 * @param string $dir Target directory.
	 * @param boolean $force Ignore the survival period.
	 * @return boolean
	 */
	public static function do_empty( $dir, $force = false ) {
		if ( false === $dir ) {
			return false;
		}

		if ( ! static::_is_within_expected_dir( $dir ) ) {
			return false;
		}

		return static::_remove_children( $dir, $force );
	}

	/**
	 * Remove child directories and files.
	 * Callers should ensure the path is within the upload base directory.
	 *
	 * @param string  $dir   Target directory.
	 * @param boolean $force Ignore the survival period.
	 * @return boolean
	 * @throws \Exception If deletion of the directory fails.
	 */
	protected static function _remove_children( $dir, $force = false ) {
		$fileinfo = new SplFileInfo( $dir );
		if ( ! $fileinfo->isDir() ) {
			return false;
		}

		$iterator = new FilesystemIterator( $dir );

		foreach ( $iterator as $fileinfo ) {
			$path = $fileinfo->getPathname();

			if ( $fileinfo->isDir() ) {
				if ( static::_remove_children( $path, $force ) && ( $force || static::_is_removable( $path ) ) ) {
					static::remove( $path );
				}
			} elseif ( $fileinfo->isFile() ) {
				if ( $force || static::_is_removable( $path ) ) {
					static::remove( $path );
				}
			}
		}

		return true;
	}

	/**
	 * Takes a file name and returns the file path.
	 * If the file name is invalid, the file path is not returned.
	 * The presence or absence of files is not determined.
	 *
	 * @param string $name The name attribute value.
	 * @param string $filename The filename.
	 * @return string
	 * @throws \RuntimeException When an invalid file reference is requested.
	 */
	public static function generate_user_filepath( $name, $filename ) {
		if ( ! $filename ) {
			return false;
		}

		if ( ! static::_is_valid_path_segment( $filename ) ) {
			throw new \RuntimeException( '[Snow Monkey Forms] Invalid file reference requested.' );
		}

		$filepath = path_join( static::generate_user_file_dirpath( $name ), $filename );

		if ( ! static::_is_within_expected_dir_candidate( $filepath ) ) {
			throw new \RuntimeException( '[Snow Monkey Forms] Invalid file reference requested.' );
		}

		if ( str_contains( $filepath, '../' ) || str_contains( $filepath, '..' . DIRECTORY_SEPARATOR ) ) {
			throw new \RuntimeException( '[Snow Monkey Forms] Invalid file reference requested.' );
		}

		if ( str_contains( $filepath, './' ) || str_contains( $filepath, '.' . DIRECTORY_SEPARATOR ) ) {
			throw new \RuntimeException( '[Snow Monkey Forms] Invalid file reference requested.' );
		}

		if ( strstr( $filepath, "\0" ) ) {
			throw new \RuntimeException( '[Snow Monkey Forms] Invalid file reference requested.' );
		}

		return $filepath;
	}

	/**
	 * Returns a list of saved file paths.
	 *
	 * @param array $file_names The file control names list.
	 * @return array
	 */
	public static function get_saved_files( $file_names ) {
		$saved_files = array();

		foreach ( $file_names as $name ) {
			$iterator = new FilesystemIterator( static::generate_user_file_dirpath( $name ) );

			foreach ( $iterator as $file ) {
				$saved_files[ $name ] = $file->getPathname();
			}
		}

		return $saved_files;
	}

	/**
	 * Remove the file.
	 *
	 * @param string $file The file path.
	 * @return boolean
	 * @throws \RuntimeException If the deletion of a file fails.
	 */
	public static function remove( $file ) {
		if ( ! static::_is_within_expected_dir( $file ) ) {
			return false;
		}

		return static::_remove_entry( new SplFileInfo( $file ) );
	}

	/**
	 * Remove an entry after its scope has been verified by the caller.
	 *
	 * @param SplFileInfo $fileinfo File or directory to remove.
	 * @return boolean
	 * @throws \RuntimeException If removal fails.
	 */
	private static function _remove_entry( SplFileInfo $fileinfo ) {
		$file = $fileinfo->getPathname();

		// The parent directory controls unlink permissions. Report actual failures once.
		$is_dir = ! $fileinfo->isLink() && $fileinfo->isDir();
		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Handle races and failures below without logging paths.
		$result = $is_dir ? @rmdir( $file ) : @unlink( $file );
		if ( ! $result ) {
			clearstatcache( true, $file );
			if ( ! file_exists( $file ) && ! is_link( $file ) ) {
				return false;
			}

			if ( $is_dir ) {
				throw new \RuntimeException( sprintf( '[Snow Monkey Forms] Can\'t remove directory: %1$s.', esc_html( $file ) ) );
			}
			throw new \RuntimeException( sprintf( '[Snow Monkey Forms] Can\'t remove file: %1$s.', esc_html( $file ) ) );
		}

		return true;
	}

	/**
	 * Return true when file removable.
	 *
	 * @param string $file The file path.
	 * @return boolean
	 */
	protected static function _is_removable( $file ) {
		if ( ! file_exists( $file ) ) {
			return false;
		}

		if ( is_dir( $file ) ) {
			if ( ! static::is_empty( $file ) ) {
				return false;
			}
		}

		$mtime         = filemtime( $file );
		$survival_time = apply_filters( 'snow_monkey_forms/saved_files/survival_time', 60 * 15 );
		return ! $mtime || time() > $mtime + $survival_time;
	}

	/**
	 * Return true when path segment is valid.
	 *
	 * @param string $value Path segment.
	 * @return boolean
	 */
	protected static function _is_valid_path_segment( $value ) {
		if ( ! is_string( $value ) || '' === $value ) {
			return false;
		}

		$value = wp_normalize_path( $value );

		if ( strstr( $value, "\0" ) ) {
			return false;
		}

		if ( '.' === $value || '..' === $value ) {
			return false;
		}

		if ( path_is_absolute( $value ) ) {
			return false;
		}

		if ( wp_basename( $value ) !== $value ) {
			return false;
		}

		return true;
	}

	/**
	 * Return true when path is inside upload base directory.
	 *
	 * @param string $path Target path.
	 * @return boolean
	 */
	protected static function _is_within_expected_dir( $path ) {
		$base_dir = realpath( static::get() );
		$realpath = realpath( $path );

		if ( false === $base_dir || false === $realpath ) {
			return false;
		}

		$realpath = wp_normalize_path( $realpath );
		$user_dir = static::_get_expected_user_dir( $base_dir );
		if ( false === $user_dir ) {
			return false;
		}
		$user_dir       = untrailingslashit( $user_dir );
		$user_dir_slash = trailingslashit( $user_dir );

		return $realpath === $user_dir || 0 === strpos( $realpath, $user_dir_slash );
	}

	/**
	 * Return true when candidate path is inside upload base directory.
	 *
	 * @param string $path Target path.
	 * @return boolean
	 */
	protected static function _is_within_expected_dir_candidate( $path ) {
		$path = wp_normalize_path( $path );

		$user_dir = static::_get_expected_user_dir( static::get() );
		if ( false === $user_dir ) {
			return false;
		}

		$path           = untrailingslashit( $path );
		$user_dir       = untrailingslashit( $user_dir );
		$user_dir_slash = trailingslashit( $user_dir );

		return $path === $user_dir || 0 === strpos( $path, $user_dir_slash );
	}

	/**
	 * Return the expected user directory path.
	 *
	 * @param string $base_dir Base directory path.
	 * @return string|false
	 */
	protected static function _get_expected_user_dir( $base_dir ) {
		$token = Csrf::saved_token();
		if ( ! Helper::is_valid_token_format( $token ) ) {
			return false;
		}

		$form_id = Helper::sanitize_form_id( Meta::get_formid() );
		if ( false === $form_id ) {
			return false;
		}

		$base_dir = wp_normalize_path( $base_dir );

		return wp_normalize_path(
			path_join(
				path_join( $base_dir, $token ),
				(string) $form_id
			)
		);
	}

	/**
	 * Create .htaccess.
	 *
	 * @param string $save_dir The directory where .htaccess is created.
	 * @return true
	 * @throws \RuntimeException If the creation of .htaccess fails.
	 */
	protected static function _create_htaccess( $save_dir ) {
		$htaccess = path_join( $save_dir, '.htaccess' );
		if ( file_exists( $htaccess ) ) {
			return true;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Another request may have created the file.
		$handle = @fopen( $htaccess, 'x' );
		if ( ! $handle ) {
			if ( is_file( $htaccess ) ) {
				return true;
			}
			throw new \RuntimeException( '[Snow Monkey Forms] .htaccess can\'t create.' );
		}

		if ( false === fwrite( $handle, "Deny from all\n" ) ) {
			throw new \RuntimeException( '[Snow Monkey Forms] .htaccess can\'t write.' );
		}

		if ( ! fclose( $handle ) ) {
			throw new \RuntimeException( '[Snow Monkey Forms] .htaccess can\'t close.' );
		}

		return true;
	}
}
