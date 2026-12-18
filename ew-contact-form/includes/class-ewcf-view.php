<?php
/**
 * Public view page per submission (no WordPress login).
 *
 * The notification email contains a link with a random 256-bit token:
 * https://example.com/?ewcf_view=<token>
 * The page shows the form data and photos optimised for mobile (thumbnails, lightbox with swiping).
 * Files are delivered only through this handler, the upload directory stays blocked.
 * The link is valid until the submission is deleted automatically (retention period).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class EWCF_View {

	const QUERY = 'ewcf_view';

	public static function init() {
		// Intercept early so that theme, query and cache plugins do not interfere.
		add_action( 'init', array( __CLASS__, 'maybe_serve' ), 1 );
	}

	/** Language tag for the html element, e.g. "de-DE" for de_DE_formal. */
	private static function html_lang() {
		return preg_replace( '/^([A-Za-z]{2,3})[-_]([A-Za-z]{2}).*$/', '$1-$2', str_replace( '_', '-', get_locale() ) );
	}

	/** mailto link: encode the address so that characters like ? and & cannot inject parameters (cc/bcc/body). */
	public static function mailto( $email ) {
		return 'mailto:' . str_replace( '%40', '@', rawurlencode( (string) $email ) );
	}

	public static function url( $token ) {
		return add_query_arg( self::QUERY, $token, home_url( '/' ) );
	}

	private static function file_url( $token, $index, $size ) {
		return add_query_arg(
			array(
				self::QUERY => $token,
				'f'         => (int) $index,
				's'         => $size,
			),
			home_url( '/' )
		);
	}

	public static function maybe_serve() {
		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- Access via secret token, no form.
		if ( ! isset( $_GET[ self::QUERY ] ) || ! is_string( $_GET[ self::QUERY ] ) ) {
			return;
		}
		$token = sanitize_text_field( wp_unslash( $_GET[ self::QUERY ] ) );
		$row   = EWCF_Storage::get_by_token( $token );
		// Invalid and expired look identical.
		if ( ! $row || EWCF_Storage::expires_at( $row['created_at'] ) < time() ) {
			self::not_found();
		}
		if ( isset( $_GET['f'] ) ) {
			self::serve_file( $row, absint( $_GET['f'] ), isset( $_GET['s'] ) && is_string( $_GET['s'] ) ? sanitize_key( wp_unslash( $_GET['s'] ) ) : 'full' );
		}
		// phpcs:enable
		self::render( $row );
	}

	private static function private_headers() {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		header( 'X-Robots-Tag: noindex, nofollow, noarchive' );
		header( 'Referrer-Policy: no-referrer' );
		header( 'X-Content-Type-Options: nosniff' );
	}

	private static function not_found() {
		status_header( 404 );
		nocache_headers();
		self::private_headers();
		header( 'Content-Type: text/html; charset=UTF-8' );
		header( "Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'none'" );
		echo '<!doctype html><html lang="' . esc_attr( self::html_lang() ) . '"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>' . esc_html__( 'Not available', 'ew-contact-form' ) . '</title></head>';
		echo '<body style="font-family:system-ui,sans-serif;padding:24px;max-width:480px;margin:0 auto"><h1 style="font-size:1.25rem">' . esc_html__( 'Link invalid or expired', 'ew-contact-form' ) . '</h1><p>' . esc_html__( 'This request is no longer available.', 'ew-contact-form' ) . '</p></body></html>';
		exit;
	}

	/* ---------------------------------------------------------------
	 * Files
	 * ------------------------------------------------------------- */

	private static function serve_file( array $row, $index, $size ) {
		$files = EWCF_Storage::decode_files( $row['files'] );
		if ( ! isset( $files[ $index ] ) ) {
			self::not_found();
		}
		$name = $files[ $index ];
		$path = EWCF_Storage::file_path( $name );
		if ( ! $path || ! is_file( $path ) ) {
			self::not_found();
		}
		$ext = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) );

		// Resized variants (created on first request and cached).
		if ( 'pdf' !== $ext && in_array( $size, array( 't', 'thumb', 'v', 'view' ), true ) ) {
			$variant = EWCF_Storage::ensure_variant( $name, ( 't' === $size || 'thumb' === $size ) ? 't' : 'v' );
			if ( $variant ) {
				$path = $variant['path'];
				$ext  = strtolower( pathinfo( $path, PATHINFO_EXTENSION ) ); // 'jpg' for a variant, otherwise the original.
			}
		}

		$types = array(
			'jpg'  => 'image/jpeg',
			'png'  => 'image/png',
			'webp' => 'image/webp',
			'gif'  => 'image/gif',
			'pdf'  => 'application/pdf',
		);
		if ( ! isset( $types[ $ext ] ) ) {
			self::not_found();
		}

		nocache_headers();
		self::private_headers();
		// Images may be cached briefly in the recipient's browser, never in shared caches.
		header( 'Cache-Control: private, max-age=3600' );
		header( 'Content-Type: ' . $types[ $ext ] );
		header( 'Content-Length: ' . filesize( $path ) );
		header( "Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; sandbox" );
		header( 'Content-Disposition: ' . ( 'pdf' === $ext ? 'attachment' : 'inline' ) . '; filename="submission-' . (int) $row['id'] . '-' . ( (int) $index + 1 ) . '.' . $ext . '"' );
		readfile( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_readfile
		exit;
	}

	/* ---------------------------------------------------------------
	 * Page
	 * ------------------------------------------------------------- */

	private static function render( array $row ) {
		$token = $row['view_token'];
		$files = EWCF_Storage::decode_files( $row['files'] );
		$nonce = bin2hex( random_bytes( 16 ) );

		nocache_headers();
		self::private_headers();
		header( 'Content-Type: text/html; charset=UTF-8' );
		header( "Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'nonce-{$nonce}'; script-src 'nonce-{$nonce}'; base-uri 'none'; form-action 'none'; frame-ancestors 'none'" );

		$created = wp_date( get_option( 'date_format' ) . ', ' . get_option( 'time_format' ), strtotime( $row['created_at'] . ' UTC' ) );
		$expires = wp_date( get_option( 'date_format' ), EWCF_Storage::expires_at( $row['created_at'] ) );
		$phone   = preg_replace( '/[^0-9+]/', '', $row['phone'] );
		$images  = 0;
		?>
<!doctype html>
<html lang="<?php echo esc_attr( self::html_lang() ); ?>">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<meta name="robots" content="noindex,nofollow,noarchive">
<meta name="referrer" content="no-referrer">
<title><?php /* translators: %s: name of the sender */ echo esc_html( sprintf( __( 'Submission from %s', 'ew-contact-form' ), $row['name'] ) ); ?></title>
<style nonce="<?php echo esc_attr( $nonce ); ?>">
*{box-sizing:border-box}
body{margin:0;font:16px/1.5 system-ui,-apple-system,"Segoe UI",Roboto,sans-serif;background:#f3f4f6;color:#111827}
body.lock{overflow:hidden}
.wrap{max-width:640px;margin:0 auto;padding:16px}
.card{background:#fff;border-radius:12px;padding:16px;margin-bottom:12px;box-shadow:0 1px 2px rgba(0,0,0,.08)}
h1{font-size:1.25rem;line-height:1.3;margin:0 0 4px}
h2{font-size:1rem;margin:0 0 12px}
.meta{color:#6b7280;font-size:.875rem}
.btns{display:flex;gap:8px;flex-wrap:wrap;margin-top:12px}
.btn{flex:1 1 140px;display:block;text-align:center;padding:12px;border-radius:10px;background:#111827;color:#fff;text-decoration:none;font-weight:600}
dl{margin:0}
dt{font-size:.75rem;text-transform:uppercase;letter-spacing:.04em;color:#6b7280;margin-top:12px}
dt:first-child{margin-top:0}
dd{margin:2px 0 0;word-break:break-word}
.msg{white-space:pre-wrap}
.grid{display:grid;grid-template-columns:repeat(2,1fr);gap:8px}
.th{display:block;aspect-ratio:1/1;border-radius:8px;overflow:hidden;background:#e5e7eb}
.th img{width:100%;height:100%;object-fit:cover;display:block}
.pdf{display:flex;align-items:center;justify-content:center;aspect-ratio:1/1;border-radius:8px;background:#e5e7eb;color:#111827;text-decoration:none;font-weight:600;text-align:center;padding:8px}
#lb{position:fixed;inset:0;background:rgba(0,0,0,.95);display:flex;flex-direction:column;z-index:10}
#lb[hidden]{display:none}
#lb .bar{display:flex;justify-content:space-between;align-items:center;padding:8px 12px;color:#fff}
#lb .stage{flex:1;min-height:0;display:flex;align-items:center;justify-content:center}
#lb img{max-width:100%;max-height:100%;object-fit:contain}
#lb button,#lb a{color:#fff;background:none;border:0;font:inherit;padding:12px 16px;text-decoration:none;cursor:pointer}
</style>
</head>
<body>
<div class="wrap">
	<div class="card">
		<h1><?php echo esc_html( $row['name'] ); ?></h1>
		<div class="meta"><?php /* translators: %s: date and time */ echo esc_html( sprintf( __( 'Received: %s', 'ew-contact-form' ), $created ) ); ?></div>
		<?php if ( '' !== $phone || '' !== $row['email'] ) : ?>
			<div class="btns">
				<?php if ( '' !== $phone ) : ?>
					<a class="btn" href="tel:<?php echo esc_attr( $phone ); ?>"><?php esc_html_e( 'Call', 'ew-contact-form' ); ?></a>
				<?php endif; ?>
				<?php if ( '' !== $row['email'] ) : ?>
					<a class="btn" href="<?php echo esc_url( self::mailto( $row['email'] ) ); ?>"><?php esc_html_e( 'Write email', 'ew-contact-form' ); ?></a>
				<?php endif; ?>
			</div>
		<?php endif; ?>
	</div>

	<div class="card">
		<dl>
			<?php if ( '' !== $row['email'] ) : ?>
				<dt><?php esc_html_e( 'Email', 'ew-contact-form' ); ?></dt><dd><?php echo esc_html( $row['email'] ); ?></dd>
			<?php endif; ?>
			<?php if ( '' !== $row['phone'] ) : ?>
				<dt><?php esc_html_e( 'Phone', 'ew-contact-form' ); ?></dt><dd><?php echo esc_html( $row['phone'] ); ?></dd>
			<?php endif; ?>
			<?php foreach ( EWCF_Storage::fields_of_row( $row ) as $fd ) : ?>
				<?php if ( '' !== $fd['value'] ) : ?>
					<dt><?php echo esc_html( $fd['label'] ); ?></dt><dd><?php echo esc_html( $fd['value'] ); ?></dd>
				<?php endif; ?>
			<?php endforeach; ?>
			<dt><?php esc_html_e( 'Message', 'ew-contact-form' ); ?></dt><dd class="msg"><?php echo esc_html( $row['message'] ); ?></dd>
		</dl>
	</div>

	<?php if ( $files ) : ?>
		<div class="card">
			<h2><?php /* translators: %d: number of files */ echo esc_html( sprintf( __( 'Files (%d)', 'ew-contact-form' ), count( $files ) ) ); ?></h2>
			<div class="grid">
				<?php foreach ( $files as $i => $f ) : ?>
					<?php if ( 'pdf' === strtolower( pathinfo( $f, PATHINFO_EXTENSION ) ) ) : ?>
						<a class="pdf" href="<?php echo esc_url( self::file_url( $token, $i, 'full' ) ); ?>">
								<?php /* translators: %d: position of the file */ echo esc_html( sprintf( __( 'Open PDF %d', 'ew-contact-form' ), (int) $i + 1 ) ); ?>
							</a>
					<?php else : ?>
						<?php ++$images; ?>
						<a class="th" href="<?php echo esc_url( self::file_url( $token, $i, 'full' ) ); ?>" data-view="<?php echo esc_url( self::file_url( $token, $i, 'view' ) ); ?>" data-full="<?php echo esc_url( self::file_url( $token, $i, 'full' ) ); ?>">
							<img src="<?php echo esc_url( self::file_url( $token, $i, 'thumb' ) ); ?>" alt="<?php /* translators: %d: position of the photo */ echo esc_attr( sprintf( __( 'Photo %d', 'ew-contact-form' ), (int) $i + 1 ) ); ?>" loading="lazy">
						</a>
					<?php endif; ?>
				<?php endforeach; ?>
			</div>
		</div>
	<?php endif; ?>

	<p class="meta"><?php /* translators: %s: date */ echo esc_html( sprintf( __( 'This request will be deleted automatically on %s. The link is meant for you only.', 'ew-contact-form' ), $expires ) ); ?></p>
</div>

<?php if ( $images ) : ?>
<div id="lb" hidden>
	<div class="bar"><span class="cnt"></span><span><a class="orig" href="#" target="_blank" rel="noopener"><?php esc_html_e( 'Original', 'ew-contact-form' ); ?></a><button type="button" class="x"><?php esc_html_e( 'Close', 'ew-contact-form' ); ?></button></span></div>
	<div class="stage"><img alt=""></div>
	<div class="bar"><button type="button" class="p">&larr; <?php esc_html_e( 'Back', 'ew-contact-form' ); ?></button><button type="button" class="n"><?php esc_html_e( 'Next', 'ew-contact-form' ); ?> &rarr;</button></div>
</div>
<script nonce="<?php echo esc_attr( $nonce ); ?>">
(function () {
	var links = [].slice.call(document.querySelectorAll('a.th[data-view]'));
	var lb = document.getElementById('lb');
	if (!links.length || !lb) { return; }
	var img = lb.querySelector('img'), cnt = lb.querySelector('.cnt'), orig = lb.querySelector('.orig'), i = 0, x0 = null;
	function show(n) {
		i = (n + links.length) % links.length;
		img.src = links[i].getAttribute('data-view');
		orig.href = links[i].getAttribute('data-full');
		cnt.textContent = (i + 1) + ' / ' + links.length;
	}
	function open(n) { show(n); lb.hidden = false; document.body.classList.add('lock'); }
	function close() { lb.hidden = true; img.removeAttribute('src'); document.body.classList.remove('lock'); }
	links.forEach(function (a, n) { a.addEventListener('click', function (e) { e.preventDefault(); open(n); }); });
	lb.querySelector('.x').addEventListener('click', close);
	lb.querySelector('.p').addEventListener('click', function () { show(i - 1); });
	lb.querySelector('.n').addEventListener('click', function () { show(i + 1); });
	document.addEventListener('keydown', function (e) {
		if (lb.hidden) { return; }
		if (e.key === 'Escape') { close(); }
		if (e.key === 'ArrowLeft') { show(i - 1); }
		if (e.key === 'ArrowRight') { show(i + 1); }
	});
	lb.addEventListener('touchstart', function (e) { x0 = e.touches[0].clientX; }, { passive: true });
	lb.addEventListener('touchend', function (e) {
		if (x0 === null) { return; }
		var d = e.changedTouches[0].clientX - x0;
		x0 = null;
		if (Math.abs(d) > 50) { show(i + (d < 0 ? 1 : -1)); }
	}, { passive: true });
})();
</script>
<?php endif; ?>
</body>
</html>
		<?php
		exit;
	}
}
