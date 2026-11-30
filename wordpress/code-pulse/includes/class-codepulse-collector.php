<?php
/**
 * Decides what source leaves this site, and enforces the scan limits before anything is sent.
 *
 * Mirrors extensions/npm/src/ignore.js and collect.js. WordPress core (wp-admin,
 * wp-includes) is never collected — it is not the customer's code — and neither is
 * wp-config.php, uploads, or anything that could hold a credential.
 *
 * @package CodePulse
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class CodePulse_Collector {

	const MAX_FILES       = 2000;
	const MAX_TOTAL_BYTES = 20971520; // 20 MB, the server's limit.
	const MAX_FILE_BYTES  = 204800;   // ~200 KB per file.

	/** Directory names we never descend into, at any depth. */
	public static function deny_dirs() {
		return array(
			'node_modules', 'bower_components', 'jspm_packages',
			'vendor', 'Pods',
			'.git', '.hg', '.svn',
			'dist', 'build', 'out', '.next', '.nuxt', '.svelte-kit', '.output',
			'.parcel-cache', '.turbo', '.cache', '.yarn', 'coverage', '.nyc_output',
			'target', '__pycache__', '.venv', 'venv',
			'.idea', '.vscode', 'tmp', 'temp', 'logs',
			// WordPress specific: content, not code, and often very large.
			'uploads', 'upgrade', 'backup', 'backups', 'cache', 'w3tc-config', 'wflogs',
			'wp-admin', 'wp-includes',
		);
	}

	/** Exact filenames we never upload. */
	public static function deny_files() {
		return array(
			'wp-config.php', 'wp-config-sample.php', // database credentials and auth salts
			'package-lock.json', 'yarn.lock', 'pnpm-lock.yaml', 'npm-shrinkwrap.json',
			'composer.lock', 'Gemfile.lock', 'poetry.lock', 'Cargo.lock', 'go.sum',
			'.npmrc', '.yarnrc', '.netrc', '_netrc', '.htpasswd', '.pgpass',
			'credentials', 'credentials.json', 'secrets.json', 'secrets.yml', 'secrets.yaml',
			'id_rsa', 'id_dsa', 'id_ecdsa', 'id_ed25519',
		);
	}

	/** Filename patterns that are, or might hold, a credential. */
	public static function deny_patterns() {
		return array(
			'/^\.env(\..*)?$/i',
			'/^id_rsa.*/i', '/^id_dsa.*/i', '/^id_ecdsa.*/i', '/^id_ed25519.*/i',
			'/\.(pem|key|p12|pfx|jks|keystore|ppk|asc|gpg|kdbx)$/i',
			'/\.(crt|cer|der)$/i',
			'/(^|[._-])credentials?([._-]|$)/i',
			'/service[-_]?account.*\.json$/i',
			'/^\.?secrets?\b/i',
		);
	}

	/** Text source extensions we are willing to upload. An allowlist, not a blocklist. */
	public static function text_extensions() {
		return array(
			'php', 'phtml', 'inc',
			'js', 'jsx', 'mjs', 'cjs', 'ts', 'tsx', 'vue', 'svelte',
			'css', 'scss', 'sass', 'less',
			'html', 'htm', 'twig', 'mustache', 'hbs',
			'json', 'jsonc', 'yml', 'yaml', 'toml', 'ini', 'cfg', 'conf',
			'xml', 'sql', 'graphql', 'csv',
			'md', 'markdown', 'txt', 'po', 'pot',
			'sh', 'bash', 'htaccess',
		);
	}

	/** Extension-less files that are still source. */
	public static function text_filenames() {
		return array( 'Dockerfile', 'Makefile', 'Gemfile', 'Procfile', '.gitignore', '.editorconfig', '.htaccess', 'LICENSE', 'README' );
	}

	// ---------------------------------------------------------------- gitignore

	/**
	 * Compile the lines of a .gitignore into matchable rules.
	 *
	 * @param string $text Contents of the ignore file.
	 * @param string $base Directory it lives in, relative to the scan root ('' for the root).
	 * @return array
	 */
	public static function compile_ignore( $text, $base = '' ) {
		$rules = array();
		foreach ( preg_split( '/\r?\n/', (string) $text ) as $raw ) {
			$line = rtrim( $raw );
			if ( '' === $line || 0 === strpos( $line, '#' ) ) {
				continue;
			}
			$negated = false;
			$dir_only = false;
			$pattern = $line;
			if ( 0 === strpos( $pattern, '!' ) ) {
				$negated = true;
				$pattern = substr( $pattern, 1 );
			}
			if ( '/' === substr( $pattern, -1 ) ) {
				$dir_only = true;
				$pattern  = substr( $pattern, 0, -1 );
			}
			$anchored = false !== strpos( $pattern, '/' );
			if ( 0 === strpos( $pattern, '/' ) ) {
				$pattern = substr( $pattern, 1 );
			}

			$re  = '';
			$len = strlen( $pattern );
			for ( $i = 0; $i < $len; $i++ ) {
				$ch = $pattern[ $i ];
				if ( '*' === $ch ) {
					if ( $i + 1 < $len && '*' === $pattern[ $i + 1 ] ) {
						if ( $i + 2 < $len && '/' === $pattern[ $i + 2 ] ) {
							$re .= '(?:.*\/)?';
							$i  += 2;
						} else {
							$re .= '.*';
							$i  += 1;
						}
					} else {
						$re .= '[^\/]*';
					}
				} elseif ( '?' === $ch ) {
					$re .= '[^\/]';
				} else {
					$re .= preg_quote( $ch, '/' );
				}
			}

			$prefix  = $anchored ? '^' : '^(?:.*\/)?';
			$rules[] = array(
				're'       => '/' . $prefix . $re . '(?:\/.*)?$/',
				'negated'  => $negated,
				'dir_only' => $dir_only,
				'base'     => '' === $base ? '' : rtrim( $base, '/' ) . '/',
			);
		}
		return $rules;
	}

	/**
	 * @param array  $rules    Compiled rules.
	 * @param string $rel_path Path relative to the scan root, posix separators.
	 * @param bool   $is_dir   Whether the path is a directory.
	 * @return bool
	 */
	public static function is_ignored( $rules, $rel_path, $is_dir = false ) {
		$ignored = false;
		foreach ( $rules as $rule ) {
			if ( '' !== $rule['base'] && 0 !== strpos( $rel_path, $rule['base'] ) ) {
				continue;
			}
			if ( $rule['dir_only'] && ! $is_dir ) {
				continue;
			}
			$subject = '' === $rule['base'] ? $rel_path : substr( $rel_path, strlen( $rule['base'] ) );
			if ( preg_match( $rule['re'], $subject ) ) {
				$ignored = ! $rule['negated'];
			}
		}
		return $ignored;
	}

	// ---------------------------------------------------------------- policy

	/**
	 * Is this path denied outright? Not overridable by a `!` line in a .gitignore.
	 *
	 * @param string $rel_path Path relative to the scan root.
	 * @return string|null Reason, or null when allowed.
	 */
	public static function denied_reason( $rel_path ) {
		$parts = explode( '/', $rel_path );
		$name  = array_pop( $parts );
		$deny  = self::deny_dirs();
		foreach ( $parts as $dir ) {
			if ( in_array( $dir, $deny, true ) ) {
				return 'excluded-by-policy';
			}
		}
		if ( in_array( $name, $deny, true ) ) {
			return 'excluded-by-policy';
		}
		if ( in_array( $name, self::deny_files(), true ) ) {
			return 'excluded-by-policy';
		}
		foreach ( self::deny_patterns() as $re ) {
			if ( preg_match( $re, $name ) ) {
				return 'possible-credential-file';
			}
		}
		return null;
	}

	/**
	 * @param string $name Filename.
	 * @return bool
	 */
	public static function looks_like_text_source( $name ) {
		if ( in_array( $name, self::text_filenames(), true ) ) {
			return true;
		}
		$dot = strrpos( $name, '.' );
		if ( false === $dot || $dot === strlen( $name ) - 1 ) {
			return false;
		}
		$ext = strtolower( substr( $name, $dot + 1 ) );
		return in_array( $ext, self::text_extensions(), true );
	}

	/**
	 * A NUL byte means binary whatever the extension claims.
	 *
	 * @param string $bytes File contents.
	 * @return bool
	 */
	public static function looks_binary( $bytes ) {
		return false !== strpos( substr( $bytes, 0, 8000 ), "\0" );
	}

	// ---------------------------------------------------------------- collection

	/**
	 * Collect uploadable source from a set of roots.
	 *
	 * @param array $roots Each: array( 'prefix' => 'themes/my-theme', 'path' => '/abs/path' ).
	 * @param array $opts  'exclude' => string[], 'on_limit' => 'fail'|'truncate'.
	 * @return array|WP_Error
	 */
	public static function collect( $roots, $opts = array() ) {
		$exclude  = isset( $opts['exclude'] ) ? (array) $opts['exclude'] : array();
		$on_limit = isset( $opts['on_limit'] ) ? $opts['on_limit'] : 'truncate';

		$extra      = self::compile_ignore( implode( "\n", $exclude ) );
		$files      = array();
		$skipped    = array();
		$redactions = array();

		foreach ( $roots as $root ) {
			$prefix = rtrim( $root['prefix'], '/' );
			$base   = rtrim( $root['path'], '/' );
			if ( ! is_dir( $base ) ) {
				$skipped[] = array(
					'path'   => $prefix,
					'reason' => 'missing',
				);
				continue;
			}
			self::walk( $base, '', $prefix, $extra, array(), $files, $skipped, $redactions );
		}

		// Stable order, so two runs of an unchanged site upload the same thing.
		usort(
			$files,
			function ( $a, $b ) {
				return strcmp( $a['path'], $b['path'] );
			}
		);

		$total = 0;
		foreach ( $files as $f ) {
			$total += $f['bytes'];
		}

		$truncated = false;
		if ( count( $files ) > self::MAX_FILES || $total > self::MAX_TOTAL_BYTES ) {
			if ( 'truncate' !== $on_limit ) {
				return new WP_Error(
					'codepulse_too_large',
					sprintf(
						/* translators: 1: file count, 2: size in MB, 3: file limit, 4: size limit in MB */
						__( 'This site has more source than one scan can carry: %1$d files, %2$s MB (limit %3$d files, %4$s MB). Narrow the scan scope on this screen.', 'code-pulse' ),
						count( $files ),
						number_format_i18n( $total / 1048576, 1 ),
						self::MAX_FILES,
						number_format_i18n( self::MAX_TOTAL_BYTES / 1048576, 0 )
					)
				);
			}
			$kept  = array();
			$bytes = 0;
			foreach ( $files as $f ) {
				if ( count( $kept ) >= self::MAX_FILES || $bytes + $f['bytes'] > self::MAX_TOTAL_BYTES ) {
					$skipped[] = array(
						'path'   => $f['path'],
						'reason' => 'over-scan-limit',
					);
					continue;
				}
				$kept[]  = $f;
				$bytes  += $f['bytes'];
			}
			$truncated = count( $kept ) < count( $files );
			$files     = $kept;
			$total     = $bytes;
		}

		$payload = array();
		foreach ( $files as $f ) {
			$payload[] = array(
				'path'    => $f['path'],
				'content' => $f['content'],
			);
		}

		return array(
			'files'      => $payload,
			'skipped'    => $skipped,
			'redactions' => $redactions,
			'stats'      => array(
				'file_count'  => count( $payload ),
				'total_bytes' => $total,
				'skipped'     => count( $skipped ),
				'truncated'   => $truncated,
			),
		);
	}

	/**
	 * Recursive directory walk. Everything that decides "does this go up" happens here.
	 *
	 * @param string $dir_abs    Absolute directory.
	 * @param string $dir_rel    Path relative to this root.
	 * @param string $prefix     Prefix for the uploaded path.
	 * @param array  $extra      Compiled extra exclude rules.
	 * @param array  $ignores    Compiled .gitignore rules gathered so far.
	 * @param array  $files      Accumulator, by reference.
	 * @param array  $skipped    Accumulator, by reference.
	 * @param array  $redactions Accumulator, by reference.
	 */
	protected static function walk( $dir_abs, $dir_rel, $prefix, $extra, $ignores, &$files, &$skipped, &$redactions ) {
		foreach ( array( '.gitignore', '.codepulseignore' ) as $ignore_file ) {
			$path = $dir_abs . '/' . $ignore_file;
			if ( is_file( $path ) && is_readable( $path ) ) {
				$ignores = array_merge( $ignores, self::compile_ignore( (string) file_get_contents( $path ), $dir_rel ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			}
		}

		$entries = @scandir( $dir_abs ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
		if ( false === $entries ) {
			$skipped[] = array(
				'path'   => $prefix . ( '' === $dir_rel ? '' : '/' . $dir_rel ),
				'reason' => 'unreadable',
			);
			return;
		}
		sort( $entries );

		foreach ( $entries as $entry ) {
			if ( '.' === $entry || '..' === $entry ) {
				continue;
			}
			$abs = $dir_abs . '/' . $entry;
			$rel = '' === $dir_rel ? $entry : $dir_rel . '/' . $entry;
			$out = $prefix . '/' . $rel;

			// A symlink can point anywhere on the filesystem. We never follow one.
			if ( is_link( $abs ) ) {
				$skipped[] = array(
					'path'   => $out,
					'reason' => 'symlink',
				);
				continue;
			}

			if ( is_dir( $abs ) ) {
				if ( self::denied_reason( $rel ) || in_array( $entry, self::deny_dirs(), true ) ) {
					$skipped[] = array(
						'path'   => $out . '/',
						'reason' => 'excluded-by-policy',
					);
					continue;
				}
				if ( self::is_ignored( $ignores, $rel, true ) ) {
					$skipped[] = array(
						'path'   => $out . '/',
						'reason' => 'gitignored',
					);
					continue;
				}
				if ( self::is_ignored( $extra, $rel, true ) ) {
					$skipped[] = array(
						'path'   => $out . '/',
						'reason' => 'excluded-by-config',
					);
					continue;
				}
				self::walk( $abs, $rel, $prefix, $extra, $ignores, $files, $skipped, $redactions );
				continue;
			}

			if ( ! is_file( $abs ) ) {
				continue;
			}

			$reason = self::denied_reason( $rel );
			if ( $reason ) {
				$skipped[] = array(
					'path'   => $out,
					'reason' => $reason,
				);
				continue;
			}
			if ( ! self::looks_like_text_source( $entry ) ) {
				$skipped[] = array(
					'path'   => $out,
					'reason' => 'not-text',
				);
				continue;
			}
			if ( self::is_ignored( $ignores, $rel, false ) ) {
				$skipped[] = array(
					'path'   => $out,
					'reason' => 'gitignored',
				);
				continue;
			}
			if ( self::is_ignored( $extra, $rel, false ) ) {
				$skipped[] = array(
					'path'   => $out,
					'reason' => 'excluded-by-config',
				);
				continue;
			}
			$size = filesize( $abs );
			if ( false === $size || $size > self::MAX_FILE_BYTES ) {
				$skipped[] = array(
					'path'   => $out,
					'reason' => 'over-file-size-limit',
				);
				continue;
			}
			if ( ! is_readable( $abs ) ) {
				$skipped[] = array(
					'path'   => $out,
					'reason' => 'unreadable',
				);
				continue;
			}

			$bytes = file_get_contents( $abs ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
			if ( false === $bytes ) {
				$skipped[] = array(
					'path'   => $out,
					'reason' => 'unreadable',
				);
				continue;
			}
			if ( self::looks_binary( $bytes ) ) {
				$skipped[] = array(
					'path'   => $out,
					'reason' => 'not-text',
				);
				continue;
			}

			$result = CodePulse_Redactor::redact( $bytes );
			foreach ( $result['redactions'] as $rule => $n ) {
				$redactions[ $rule ] = isset( $redactions[ $rule ] ) ? $redactions[ $rule ] + $n : $n;
			}
			$files[] = array(
				'path'    => $out,
				'content' => $result['content'],
				'bytes'   => strlen( $result['content'] ),
			);
		}
	}

	/**
	 * The directories this site will offer to scan: the active theme (and its parent), the
	 * active plugins, and the must-use plugins. WordPress core is never included.
	 *
	 * @param array $scope Which groups to include: 'theme', 'plugins', 'mu-plugins'.
	 * @return array
	 */
	public static function site_roots( $scope = array( 'theme', 'plugins', 'mu-plugins' ) ) {
		$roots = array();

		if ( in_array( 'theme', $scope, true ) && function_exists( 'wp_get_theme' ) ) {
			$theme = wp_get_theme();
			if ( $theme->exists() ) {
				$roots[] = array(
					'prefix' => 'themes/' . $theme->get_stylesheet(),
					'path'   => $theme->get_stylesheet_directory(),
				);
				$parent  = $theme->parent();
				if ( $parent && $parent->exists() ) {
					$roots[] = array(
						'prefix' => 'themes/' . $parent->get_stylesheet(),
						'path'   => $parent->get_stylesheet_directory(),
					);
				}
			}
		}

		if ( in_array( 'plugins', $scope, true ) && function_exists( 'get_option' ) ) {
			$active = (array) get_option( 'active_plugins', array() );
			$self   = defined( 'CODEPULSE_PLUGIN_BASENAME' ) ? CODEPULSE_PLUGIN_BASENAME : '';
			foreach ( $active as $plugin ) {
				if ( $plugin === $self ) {
					continue; // no point analysing ourselves
				}
				$dir = dirname( $plugin );
				if ( '.' === $dir ) {
					continue; // single-file plugin, handled below
				}
				$roots[] = array(
					'prefix' => 'plugins/' . $dir,
					'path'   => WP_PLUGIN_DIR . '/' . $dir,
				);
			}
		}

		if ( in_array( 'mu-plugins', $scope, true ) && defined( 'WPMU_PLUGIN_DIR' ) && is_dir( WPMU_PLUGIN_DIR ) ) {
			$roots[] = array(
				'prefix' => 'mu-plugins',
				'path'   => WPMU_PLUGIN_DIR,
			);
		}

		return $roots;
	}
}
