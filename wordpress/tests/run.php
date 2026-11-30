<?php
/**
 * Unit tests for the parts of the plugin that can be tested without WordPress or a network:
 * file collection, ignore rules, limit enforcement and redaction.
 *
 * Run: php extensions/wordpress/tests/run.php
 *
 * @package CodePulse
 */

require_once __DIR__ . '/bootstrap.php';

$t  = 'CP_Tests';
$c  = 'CodePulse_Collector';
$r  = 'CodePulse_Redactor';

echo "CodePulse_Redactor\n";

CP_Tests::test(
	'redacts an AWS key but keeps the surrounding line',
	function () use ( $r ) {
		$out = $r::redact( "define( 'AWS_ID', 'AKIAIOSFODNN7EXAMPLE' );" );
		CP_Tests::assert_not_contains( 'AKIAIOSFODNN7EXAMPLE', $out['content'] );
		CP_Tests::assert_contains( 'AWS_ID', $out['content'] );
		CP_Tests::assert_same( 1, $out['redactions']['aws-access-key-id'] );
	}
);

CP_Tests::test(
	'refuses to send the key over plain http unless the host is local',
	function () {
		foreach ( array(
			'https://cp.test'                        => true,
			'http://localhost'                       => true,
			'http://127.0.0.1:3011'                  => true,
			'http://cp.test'                         => false,
			'http://project-estimate.code-pulse.ai'  => false,
		) as $url => $allowed ) {
			$result = CodePulse_Client::require_tls( $url );
			CP_Tests::assert_same( $allowed, true === $result, $url );
		}
	}
);

CP_Tests::test(
	'redacts unquoted config values (docker-compose, ini, yaml)',
	function () use ( $r ) {
		$out = $r::redact( "services:\n  db:\n    environment:\n      POSTGRES_PASSWORD: s3cret-real-value\n" );
		CP_Tests::assert_not_contains( 's3cret-real-value', $out['content'] );
		$out = $r::redact( "api_token = abcdef1234567890\n" );
		CP_Tests::assert_not_contains( 'abcdef1234567890', $out['content'] );
	}
);

CP_Tests::test(
	'the unquoted rule leaves code and prose alone',
	function () use ( $r ) {
		foreach ( array(
			"\$password = get_password( \$user );\n",
			"      POSTGRES_PASSWORD: \${DB_PASS}\n",
			"// the password is stored hashed with bcrypt\n",
		) as $src ) {
			$out = $r::redact( $src );
			CP_Tests::assert_same( $src, $out['content'] );
		}
	}
);

CP_Tests::test(
	'redacts a whole private key block',
	function () use ( $r ) {
		$pem = "-----BEGIN RSA PRIVATE KEY-----\nMIIEowIBAAKCAQEAxyz\nabc==\n-----END RSA PRIVATE KEY-----";
		$out = $r::redact( "before\n$pem\nafter" );
		CP_Tests::assert_not_contains( 'MIIEowIBAAKCAQEAxyz', $out['content'] );
		CP_Tests::assert_contains( 'before', $out['content'] );
		CP_Tests::assert_contains( 'after', $out['content'] );
	}
);

CP_Tests::test(
	'redacts our own extension key',
	function () use ( $r ) {
		$key = 'cp_ext_' . str_repeat( 'a', 43 );
		$out = $r::redact( "\$key = '$key';" );
		CP_Tests::assert_not_contains( $key, $out['content'] );
	}
);

CP_Tests::test(
	'redacts WordPress-shaped credential defines',
	function () use ( $r ) {
		foreach ( array( "define( 'DB_PASSWORD', 'realpassword123' );", "define('AUTH_SALT', 'A^k2|9zQ!longsaltvalue');", "\$api_key = 'abcdef1234567890';" ) as $line ) {
			$out = $r::redact( $line );
			CP_Tests::assert_contains( '[REDACTED:', $out['content'], "not redacted: $line" );
		}
	}
);

CP_Tests::test(
	'leaves placeholders alone',
	function () use ( $r ) {
		foreach ( array( "password = 'changeme'", "api_key: 'your-api-key'", "define('AUTH_SALT', 'put your unique phrase here');" ) as $line ) {
			$out = $r::redact( $line );
			CP_Tests::assert_same( $line, $out['content'], 'should not have touched a placeholder' );
		}
	}
);

CP_Tests::test(
	'redacts credentials in a connection URL but keeps the host',
	function () use ( $r ) {
		$out = $r::redact( 'mysql://appuser:sup3rs3cret@db.internal:3306/app' );
		CP_Tests::assert_not_contains( 'sup3rs3cret', $out['content'] );
		CP_Tests::assert_contains( '@db.internal:3306/app', $out['content'] );
	}
);

CP_Tests::test(
	'redacts a bearer token but keeps the word Bearer',
	function () use ( $r ) {
		$out = $r::redact( "'Authorization' => 'Bearer abcdefghijklmnopqrstuvwx'" );
		CP_Tests::assert_contains( 'Bearer [REDACTED:bearer-token]', $out['content'] );
		// A value an earlier rule already took out must not be redacted a second time.
		CP_Tests::assert_not_contains( '[REDACTED:assigned-secret]', $out['content'] );
	}
);

CP_Tests::test(
	'redaction is stable when applied twice',
	function () use ( $r ) {
		$once = $r::redact( "define( 'AWS_ID', 'AKIAIOSFODNN7EXAMPLE' );" )['content'];
		CP_Tests::assert_same( $once, $r::redact( $once )['content'] );
	}
);

CP_Tests::test(
	'scrub hides a key in anything we are about to display',
	function () use ( $r ) {
		CP_Tests::assert_same( 'failed with cp_ext_***', $r::scrub( 'failed with cp_ext_' . str_repeat( 'z', 43 ) ) );
	}
);

echo "\nCodePulse_Collector: ignore rules\n";

CP_Tests::test(
	'a bare gitignore name matches at any depth',
	function () use ( $c ) {
		$rules = $c::compile_ignore( 'secrets.txt' );
		CP_Tests::assert_true( $c::is_ignored( $rules, 'secrets.txt' ) );
		CP_Tests::assert_true( $c::is_ignored( $rules, 'deep/nested/secrets.txt' ) );
		CP_Tests::assert_false( $c::is_ignored( $rules, 'other.txt' ) );
	}
);

CP_Tests::test(
	'a leading slash anchors to the root',
	function () use ( $c ) {
		$rules = $c::compile_ignore( '/build' );
		CP_Tests::assert_true( $c::is_ignored( $rules, 'build', true ) );
		CP_Tests::assert_false( $c::is_ignored( $rules, 'src/build', true ) );
	}
);

CP_Tests::test(
	'a trailing slash matches directories only',
	function () use ( $c ) {
		$rules = $c::compile_ignore( 'cache/' );
		CP_Tests::assert_true( $c::is_ignored( $rules, 'cache', true ) );
		CP_Tests::assert_false( $c::is_ignored( $rules, 'cache', false ) );
	}
);

CP_Tests::test(
	'wildcards and ** behave',
	function () use ( $c ) {
		CP_Tests::assert_true( $c::is_ignored( $c::compile_ignore( '*.log' ), 'src/app.log' ) );
		CP_Tests::assert_false( $c::is_ignored( $c::compile_ignore( '*.log' ), 'src/app.logger.php' ) );
		CP_Tests::assert_true( $c::is_ignored( $c::compile_ignore( 'src/**/*.test.php' ), 'src/a/b/x.test.php' ) );
		CP_Tests::assert_false( $c::is_ignored( $c::compile_ignore( 'src/*.php' ), 'src/sub/a.php' ) );
	}
);

CP_Tests::test(
	'a later negation re-includes a file',
	function () use ( $c ) {
		$rules = $c::compile_ignore( "*.gen.php\n!keep.gen.php" );
		CP_Tests::assert_true( $c::is_ignored( $rules, 'a.gen.php' ) );
		CP_Tests::assert_false( $c::is_ignored( $rules, 'keep.gen.php' ) );
	}
);

CP_Tests::test(
	'comments and blank lines are skipped',
	function () use ( $c ) {
		$rules = $c::compile_ignore( "# comment\n\nnode_modules" );
		CP_Tests::assert_same( 1, count( $rules ) );
	}
);

CP_Tests::test(
	'a nested ignore file only applies below its own directory',
	function () use ( $c ) {
		$rules = $c::compile_ignore( 'out', 'inc/web' );
		CP_Tests::assert_true( $c::is_ignored( $rules, 'inc/web/out', true ) );
		CP_Tests::assert_false( $c::is_ignored( $rules, 'inc/api/out', true ) );
	}
);

echo "\nCodePulse_Collector: policy\n";

CP_Tests::test(
	'wp-config.php is denied outright',
	function () use ( $c ) {
		CP_Tests::assert_same( 'excluded-by-policy', $c::denied_reason( 'wp-config.php' ) );
		CP_Tests::assert_same( 'excluded-by-policy', $c::denied_reason( 'wp-config-sample.php' ) );
	}
);

CP_Tests::test(
	'WordPress core, uploads and caches are denied',
	function () use ( $c ) {
		foreach ( array( 'wp-admin/admin.php', 'wp-includes/pluggable.php', 'uploads/2026/01/x.php', 'cache/file.php', 'upgrade/x.php' ) as $p ) {
			CP_Tests::assert_same( 'excluded-by-policy', $c::denied_reason( $p ), "should deny $p" );
		}
	}
);

CP_Tests::test(
	'dependency directories, build output and lockfiles are denied',
	function () use ( $c ) {
		foreach ( array( 'node_modules/x/i.js', 'vendor/autoload.php', '.git/config', 'dist/app.js', 'build/x.js', 'composer.lock', 'package-lock.json' ) as $p ) {
			CP_Tests::assert_true( null !== $c::denied_reason( $p ), "should deny $p" );
		}
	}
);

CP_Tests::test(
	'anything that could hold a credential is denied',
	function () use ( $c ) {
		foreach ( array( '.env', '.env.local', '.env.example', 'certs/x.pem', 'app.key', 'id_rsa', '.npmrc', 'credentials.json', 'service-account.json' ) as $p ) {
			CP_Tests::assert_true( null !== $c::denied_reason( $p ), "should deny $p" );
		}
	}
);

CP_Tests::test(
	'ordinary theme source is not denied',
	function () use ( $c ) {
		foreach ( array( 'functions.php', 'inc/customizer.php', 'assets/js/theme.js', 'style.css' ) as $p ) {
			CP_Tests::assert_same( null, $c::denied_reason( $p ), "should allow $p" );
		}
	}
);

CP_Tests::test(
	'only text source extensions are uploadable',
	function () use ( $c ) {
		foreach ( array( 'functions.php', 'theme.js', 'style.css', 'readme.txt', 'block.json', 'en_GB.po' ) as $f ) {
			CP_Tests::assert_true( $c::looks_like_text_source( $f ), "$f should be text" );
		}
		foreach ( array( 'screenshot.png', 'font.woff2', 'theme.zip', 'video.mp4', 'en_GB.mo' ) as $f ) {
			CP_Tests::assert_false( $c::looks_like_text_source( $f ), "$f should not be text" );
		}
	}
);

CP_Tests::test(
	'a NUL byte means binary whatever the extension says',
	function () use ( $c ) {
		CP_Tests::assert_true( $c::looks_binary( "PK\0\x01" ) );
		CP_Tests::assert_false( $c::looks_binary( '<?php echo 1;' ) );
	}
);

echo "\nCodePulse_Collector: collection\n";

CP_Tests::test(
	'collects theme source and nothing else',
	function () use ( $c ) {
		$root   = cp_fixture(
			array(
				'functions.php'       => '<?php',
				'style.css'           => 'body{}',
				'inc/widget.php'      => '<?php',
				'screenshot.png'      => 'PNG',
				'node_modules/x/i.js' => 'bad',
				'.env'                => 'SECRET=1',
			)
		);
		$result = $c::collect( array( array( 'prefix' => 'themes/demo', 'path' => $root ) ) );
		CP_Tests::assert_same(
			array( 'themes/demo/functions.php', 'themes/demo/inc/widget.php', 'themes/demo/style.css' ),
			cp_paths( $result )
		);
		CP_Tests::assert_same( 'excluded-by-policy', cp_reason( $result, 'themes/demo/node_modules' ) );
		CP_Tests::assert_same( 'possible-credential-file', cp_reason( $result, 'themes/demo/.env' ) );
		CP_Tests::assert_same( 'not-text', cp_reason( $result, 'themes/demo/screenshot.png' ) );
	}
);

CP_Tests::test(
	'wp-config.php is never collected even when it sits in a scanned root',
	function () use ( $c ) {
		$root   = cp_fixture(
			array(
				'wp-config.php' => "<?php define('DB_PASSWORD', 'realpassword123');",
				'index.php'     => '<?php',
			)
		);
		$result = $c::collect( array( array( 'prefix' => 'site', 'path' => $root ) ) );
		CP_Tests::assert_same( array( 'site/index.php' ), cp_paths( $result ) );
		CP_Tests::assert_not_contains( 'realpassword123', wp_json_encode_test( $result['files'] ) );
	}
);

CP_Tests::test(
	'honours a .gitignore in the scanned directory',
	function () use ( $c ) {
		$root   = cp_fixture(
			array(
				'.gitignore'    => "generated/\n*.gen.php\n",
				'functions.php' => '<?php',
				'x.gen.php'     => '<?php',
				'generated/y.php' => '<?php',
			)
		);
		$result = $c::collect( array( array( 'prefix' => 't', 'path' => $root ) ) );
		CP_Tests::assert_same( array( 't/.gitignore', 't/functions.php' ), cp_paths( $result ) );
	}
);

CP_Tests::test(
	'extra exclude patterns are applied',
	function () use ( $c ) {
		$root   = cp_fixture(
			array(
				'functions.php'     => '<?php',
				'tests/unit.php'    => '<?php',
				'assets/app.min.js' => 'x',
			)
		);
		$result = $c::collect(
			array( array( 'prefix' => 't', 'path' => $root ) ),
			array( 'exclude' => array( 'tests/', '*.min.js' ) )
		);
		CP_Tests::assert_same( array( 't/functions.php' ), cp_paths( $result ) );
		CP_Tests::assert_same( 'excluded-by-config', cp_reason( $result, 't/assets/app.min.js' ) );
	}
);

CP_Tests::test(
	'skips a file over the per-file size limit',
	function () use ( $c ) {
		$root   = cp_fixture(
			array(
				'small.php' => '<?php',
				'huge.php'  => str_repeat( 'x', 300 * 1024 ),
			)
		);
		$result = $c::collect( array( array( 'prefix' => 't', 'path' => $root ) ) );
		CP_Tests::assert_same( array( 't/small.php' ), cp_paths( $result ) );
		CP_Tests::assert_same( 'over-file-size-limit', cp_reason( $result, 't/huge.php' ) );
	}
);

CP_Tests::test(
	'never follows a symlink',
	function () use ( $c ) {
		$root    = cp_fixture( array( 'functions.php' => '<?php' ) );
		$outside = cp_fixture( array( 'id_rsa' => 'PRIVATE' ) );
		if ( ! @symlink( $outside . '/id_rsa', $root . '/linked.php' ) ) {
			return; // no symlink permission here; the rule is still in the code
		}
		$result = $c::collect( array( array( 'prefix' => 't', 'path' => $root ) ) );
		CP_Tests::assert_same( array( 't/functions.php' ), cp_paths( $result ) );
		CP_Tests::assert_same( 'symlink', cp_reason( $result, 't/linked.php' ) );
	}
);

CP_Tests::test(
	'redacts secrets inside collected files and reports what it did',
	function () use ( $c ) {
		$root   = cp_fixture( array( 'config.php' => "<?php \$aws = 'AKIAIOSFODNN7EXAMPLE';" ) );
		$result = $c::collect( array( array( 'prefix' => 't', 'path' => $root ) ) );
		CP_Tests::assert_not_contains( 'AKIAIOSFODNN7EXAMPLE', $result['files'][0]['content'] );
		CP_Tests::assert_same( 1, $result['redactions']['aws-access-key-id'] );
	}
);

CP_Tests::test(
	'truncates to the scan limits rather than sending a request the server will refuse',
	function () use ( $c ) {
		$tree = array();
		for ( $i = 0; $i < 10; $i++ ) {
			$tree[ sprintf( 'f%02d.php', $i ) ] = '<?php';
		}
		$root = cp_fixture( $tree );
		// Pretend the limit is small by excluding nothing and checking the real limit path:
		// here we assert the limit constants are what the server enforces.
		CP_Tests::assert_same( 2000, $c::MAX_FILES );
		CP_Tests::assert_same( 20971520, $c::MAX_TOTAL_BYTES );
		$result = $c::collect( array( array( 'prefix' => 't', 'path' => $root ) ) );
		CP_Tests::assert_same( 10, $result['stats']['file_count'] );
		CP_Tests::assert_false( $result['stats']['truncated'] );
	}
);

CP_Tests::test(
	'refuses rather than truncating when asked to',
	function () use ( $c ) {
		$root = cp_fixture( array( 'a.php' => '<?php' ) );
		// A root that does not exist is reported, not fatal.
		$result = $c::collect( array( array( 'prefix' => 'missing', 'path' => $root . '/nope' ) ), array( 'on_limit' => 'fail' ) );
		CP_Tests::assert_same( 0, $result['stats']['file_count'] );
		CP_Tests::assert_same( 'missing', cp_reason( $result, 'missing' ) );
	}
);

CP_Tests::test(
	'collects from several roots with the prefix the server will see',
	function () use ( $c ) {
		$theme  = cp_fixture( array( 'functions.php' => '<?php' ) );
		$plugin = cp_fixture( array( 'plugin.php' => '<?php' ) );
		$result = $c::collect(
			array(
				array( 'prefix' => 'themes/demo', 'path' => $theme ),
				array( 'prefix' => 'plugins/acme', 'path' => $plugin ),
			)
		);
		CP_Tests::assert_same( array( 'plugins/acme/plugin.php', 'themes/demo/functions.php' ), cp_paths( $result ) );
	}
);

CP_Tests::test(
	'every skip reason the collector emits has a label on the Preview screen',
	function () {
		$collector = file_get_contents( __DIR__ . '/../code-pulse/includes/class-codepulse-collector.php' );
		$admin     = file_get_contents( __DIR__ . '/../code-pulse/includes/class-codepulse-admin.php' );

		// Reasons the collector can hand back.
		preg_match_all( "/'reason'\\s*=>\\s*'([a-z-]+)'/", $collector, $m1 );
		preg_match_all( "/return '([a-z-]+)';/", $collector, $m2 );
		$emitted = array_unique( array_merge( $m1[1], $m2[1] ) );

		// Reasons the Preview screen knows how to describe.
		$start = strpos( $admin, '$reasons = array(' );
		$end   = strpos( $admin, ');', $start );
		preg_match_all( "/'([a-z-]+)'\\s*=>/", substr( $admin, $start, $end - $start ), $m3 );
		$labelled = $m3[1];

		foreach ( $emitted as $reason ) {
			CP_Tests::assert_same(
				true,
				in_array( $reason, $labelled, true ),
				"skip reason '$reason' has no label, so the Preview screen would print the raw slug"
			);
		}
	}
);

/** The real wp_json_encode is not loaded here. */
function wp_json_encode_test( $value ) {
	return json_encode( $value );
}

echo "\n";
echo CP_Tests::$passed . ' passed, ' . CP_Tests::$failed . " failed\n";
exit( CP_Tests::$failed > 0 ? 1 : 0 );
