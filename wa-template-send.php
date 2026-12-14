<?php
/**
 * Plugin Name: WhatsApp Template Send (manual)
 * Description: Send a pre-approved WhatsApp template message from the WP admin panel via the WhatsApp Cloud API. Reads the approved templates straight from Meta and renders the {{n}} variables as input fields. Sending only — registers no webhook, so 3CX keeps handling inbound replies.
 * Version:     2.7
 * Author:      written for the site owner with DeepSeek (Open WebUI)
 *
 * Changelog
 *   2.0  approved templates read from Meta (GET /{waba_id}/message_templates),
 *        one input field per {{n}} variable, live body preview
 *   2.1  Logs tab: rolling history of the last 50 sends (time, result, phone,
 *        template, language, variable values), Clear history button
 *   2.2  header only: author corrected (was mislabelled), no code change
 *   2.3  Hide-templates list (Settings): names hidden from the Send dropdown
 *        (e.g. Meta's seeded hello_world); nothing is deleted at Meta
 *   2.4  Hidden-templates list accepts a trailing * for prefix matching
 *        (e.g. sample_* hides every sample_* template)
 *   2.5  Pre-flight check: empty {{n}} fields and malformed phone numbers are
 *        refused before calling Meta, with a plain message instead of a JSON error
 *   2.6  Lifetime send counters (sent / failed) shown on the Logs tab; survive
 *        the 50-entry history trim. Clear history does not reset the counters
 *   2.7  Use capability wa_ts_send for Send+Logs so a limited-rights user can
 *        send without seeing Settings; Settings still needs manage_options.
 *        Access token is masked in the Settings form (never rendered in full)
 *
 * Install: wp-content/mu-plugins/ (auto-loads) or wp-content/plugins/ + activate.
 * Configure: WhatsApp -> Settings (Phone Number ID, WABA ID, access token).
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WA_Template_Send {

	const OPT_PHONE_ID  = 'wa_ts_phone_number_id';
	const OPT_WABA_ID   = 'wa_ts_waba_id';
	const OPT_TOKEN     = 'wa_ts_access_token';
	const OPT_LANG      = 'wa_ts_default_lang';
	const OPT_HIDDEN    = 'wa_ts_hidden_templates'; // newline-separated template names hidden from the dropdown
	const OPT_CACHE     = 'wa_ts_template_cache';   // cached template list
	const OPT_CACHE_AT  = 'wa_ts_template_cache_at';
	const OPT_LOG       = 'wa_ts_last_send';        // last send result, kept across redirects
	const OPT_HISTORY   = 'wa_ts_send_history';     // rolling list of the last N sends
	const HISTORY_MAX   = 50;
	const OPT_COUNT_OK  = 'wa_ts_count_sent';       // lifetime counter, success
	const OPT_COUNT_ERR = 'wa_ts_count_failed';     // lifetime counter, failure

	const SLUG      = 'wa-template-send';
	const CAP       = 'manage_options';   // admin — Settings (token, IDs, hidden list)
	const USE_CAP   = 'wa_ts_send';       // grantable — Send + Logs only
	const GRAPH_VER = 'v21.0';
	const CACHE_TTL = 600; // seconds

	public function __construct() {
		add_action( 'admin_menu', array( $this, 'menu' ) );
		add_action( 'admin_post_wa_ts_send', array( $this, 'handle_send' ) );
		add_action( 'admin_post_wa_ts_save', array( $this, 'handle_save' ) );
		add_action( 'admin_post_wa_ts_refresh', array( $this, 'handle_refresh' ) );
		add_action( 'admin_post_wa_ts_clear_history', array( $this, 'handle_clear_history' ) );
	}

	public function menu() {
		// Page is visible to anyone who can send OR administer; admins see both.
		$cap = current_user_can( self::CAP ) ? self::CAP : self::USE_CAP;
		add_menu_page(
			'WhatsApp Template Send',
			'WhatsApp',
			$cap,
			self::SLUG,
			array( $this, 'render' ),
			'dashicons-format-chat',
			26
		);
	}

	/**
	 * Masked representation of the stored token for the Settings form.
	 * Never returns the token itself: bullets plus the last 4 characters.
	 */
	private function masked_token() {
		$token = trim( (string) get_option( self::OPT_TOKEN, '' ) );
		if ( '' === $token ) {
			return '';
		}
		$tail = strlen( $token ) > 4 ? substr( $token, -4 ) : '';
		return '••••••••' . $tail;
	}

	/**
	 * True if a submitted value is one of our masked placeholders, so the
	 * stored token must NOT be overwritten with it.
	 */
	private function is_masked_token( $value ) {
		$value = trim( (string) $value );
		return 0 === strpos( $value, '••••••••' );
	}

	/**
	 * Can this user use the page at all (Send + Logs)?
	 * Admins pass via manage_options; a limited user passes via wa_ts_send.
	 */
	private function can_use() {
		return current_user_can( self::CAP ) || current_user_can( self::USE_CAP );
	}

	/**
	 * Can this user see and change Settings (token, IDs, hidden list)?
	 */
	private function can_admin() {
		return current_user_can( self::CAP );
	}

	/* ---------------------------------------------------------------------
	 * Meta template list
	 * ------------------------------------------------------------------ */

	/**
	 * Fetch approved templates from Meta and cache them.
	 * Returns array of templates, or WP_Error on failure.
	 */
	private function fetch_templates() {
		$waba  = trim( (string) get_option( self::OPT_WABA_ID, '' ) );
		$token = trim( (string) get_option( self::OPT_TOKEN, '' ) );

		if ( '' === $waba || '' === $token ) {
			return new WP_Error( 'config', 'WABA ID and access token must be configured first.' );
		}

		$url = sprintf(
			'https://graph.facebook.com/%s/%s/message_templates?status=APPROVED&limit=100&fields=name,language,status,category,components',
			self::GRAPH_VER,
			rawurlencode( $waba )
		);

		$response = wp_remote_get(
			$url,
			array(
				'timeout' => 20,
				'headers' => array( 'Authorization' => 'Bearer ' . $token ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = wp_remote_retrieve_body( $response );

		if ( $code < 200 || $code >= 300 ) {
			return new WP_Error( 'http', 'HTTP ' . $code . ' — ' . $body );
		}

		$decoded = json_decode( $body, true );
		if ( ! isset( $decoded['data'] ) || ! is_array( $decoded['data'] ) ) {
			return new WP_Error( 'parse', 'Unexpected response from Meta: ' . $body );
		}

		$templates = array();
		foreach ( $decoded['data'] as $row ) {
			$name = isset( $row['name'] ) ? (string) $row['name'] : '';
			if ( '' === $name ) {
				continue;
			}
			$body_text = '';
			$var_count = 0;
			if ( isset( $row['components'] ) && is_array( $row['components'] ) ) {
				foreach ( $row['components'] as $comp ) {
					if ( isset( $comp['type'] ) && 'BODY' === strtoupper( (string) $comp['type'] ) ) {
						$body_text = isset( $comp['text'] ) ? (string) $comp['text'] : '';
						break;
					}
				}
			}
			if ( '' !== $body_text ) {
				// Count the distinct {{n}} placeholders used in the body.
				if ( preg_match_all( '/\{\{\s*(\d+)\s*\}\}/', $body_text, $m ) ) {
					$var_count = count( array_unique( $m[1] ) );
				}
			}

			$templates[] = array(
				'name'       => $name,
				'language'   => isset( $row['language'] ) ? (string) $row['language'] : 'en_US',
				'category'   => isset( $row['category'] ) ? (string) $row['category'] : '',
				'body_text'  => $body_text,
				'var_count'  => $var_count,
			);
		}

		// Stable ordering: name then language.
		usort(
			$templates,
			function ( $a, $b ) {
				$cmp = strcmp( $a['name'], $b['name'] );
				return 0 !== $cmp ? $cmp : strcmp( $a['language'], $b['language'] );
			}
		);

		update_option( self::OPT_CACHE, $templates, false );
		update_option( self::OPT_CACHE_AT, time(), false );

		return $templates;
	}

	/**
	 * Templates for display: from cache if fresh, else fetched (and errors surfaced).
	 */
	private function templates( $force = false ) {
		$cached = get_option( self::OPT_CACHE, null );
		$at     = (int) get_option( self::OPT_CACHE_AT, 0 );

		if ( ! $force && is_array( $cached ) && ( time() - $at ) < self::CACHE_TTL ) {
			return array( 'templates' => $cached, 'error' => null );
		}

		$result = $this->fetch_templates();
		if ( is_wp_error( $result ) ) {
			// Fall back to whatever we had cached, and report the error.
			return array(
				'templates' => is_array( $cached ) ? $cached : array(),
				'error'     => $result->get_error_message(),
			);
		}
		return array( 'templates' => $result, 'error' => null );
	}

	/**
	 * Raw value of the hidden-templates setting (newline-separated names).
	 */
	private function hidden_raw() {
		$raw = get_option( self::OPT_HIDDEN, '' );
		return is_string( $raw ) ? $raw : '';
	}

	/**
	 * Is this template name hidden by the list in Settings?
	 *
	 * Entries are matched exactly (case-sensitive). An entry ending in * is a
	 * prefix match: sample_* hides sample_foo, sample_bar, ... but not my_sample.
	 * A bare * would hide everything, so it is ignored.
	 */
	private function is_hidden( $name ) {
		$name = (string) $name;
		foreach ( preg_split( '/\r\n|\r|\n/', $this->hidden_raw() ) as $line ) {
			$line = trim( $line );
			if ( '' === $line ) {
				continue;
			}
			if ( '*' === $line ) {
				continue; // refuse to hide everything by accident
			}
			if ( '*' === substr( $line, -1 ) ) {
				$prefix = substr( $line, 0, -1 );
				if ( '' !== $prefix && 0 === strpos( $name, $prefix ) ) {
					return true;
				}
				continue;
			}
			if ( $name === $line ) {
				return true;
			}
		}
		return false;
	}

	private function cache_age() {
		$at = (int) get_option( self::OPT_CACHE_AT, 0 );
		if ( ! $at ) {
			return 'never';
		}
		return human_time_diff( $at ) . ' ago';
	}

	/* ---------------------------------------------------------------------
	 * Send
	 * ------------------------------------------------------------------ */

	public function handle_send() {
		if ( ! $this->can_use() ) {
			wp_die( 'Forbidden' );
		}
		check_admin_referer( 'wa_ts_send' );

		$redirect = add_query_arg( 'page', self::SLUG, admin_url( 'admin.php' ) );

		$phone = isset( $_POST['wa_phone'] ) ? preg_replace( '/[^0-9]/', '', (string) $_POST['wa_phone'] ) : '';
		$key   = isset( $_POST['wa_template_key'] ) ? (string) $_POST['wa_template_key'] : ''; // name|lang

		if ( '' === $phone ) {
			$this->flash( $redirect, false, 'No phone number given.' );
		}
		if ( '' === $key || false === strpos( $key, '|' ) ) {
			$this->flash( $redirect, false, 'No template selected.' );
		}

		list( $name, $lang ) = explode( '|', $key, 2 );

		// Find the template in the (cached/fetched) list to know the variable count.
		$list    = $this->templates();
		$var_cnt = 0;
		foreach ( $list['templates'] as $t ) {
			if ( $t['name'] === $name && $t['language'] === $lang ) {
				$var_cnt = (int) $t['var_count'];
				break;
			}
		}

		// Collect the per-field values the form rendered.
		$params = array();
		$empty  = array();
		for ( $i = 1; $i <= $var_cnt; $i++ ) {
			$field = 'wa_var_' . $i;
			$val   = isset( $_POST[ $field ] ) ? trim( (string) $_POST[ $field ] ) : '';
			if ( '' === $val ) {
				$empty[] = '{{' . $i . '}}';
			}
			$params[] = $val;
		}

		// Pre-flight: refuse before calling Meta, so the error is readable.
		if ( ! empty( $empty ) ) {
			$this->flash(
				$redirect,
				false,
				'Fill in ' . implode( ', ', $empty ) . ' — a template variable cannot be empty.',
				array(
					'time'     => time(),
					'phone'    => $phone,
					'template' => $name,
					'lang'     => $lang,
					'params'   => $params,
				)
			);
		}

		// E.164 allows at most 15 digits. Under 10 is almost always a missing
		// country code (Panama numbers are 8 digits without it) — catch it here
		// rather than letting Meta answer with an opaque invalid-parameter error.
		if ( strlen( $phone ) < 10 || strlen( $phone ) > 15 ) {
			$this->flash(
				$redirect,
				false,
				'Phone number looks wrong (' . strlen( $phone ) . ' digits after stripping). Use country code + number, e.g. 50760000000.',
				array(
					'time'     => time(),
					'phone'    => $phone,
					'template' => $name,
					'lang'     => $lang,
					'params'   => $params,
				)
			);
		}

		$result = $this->send( $phone, $name, $lang, $params );

		$entry = array(
			'time'     => time(),
			'phone'    => $phone,
			'template' => $name,
			'lang'     => $lang,
			'params'   => $params,
		);

		$this->flash(
			$redirect,
			$result['ok'],
			$result['ok'] ? 'Sent — message id ' . $result['detail'] : $result['detail'],
			$entry
		);
	}

	private function flash( $redirect, $ok, $detail, $entry = null ) {
		update_option(
			self::OPT_LOG,
			array(
				'ok'     => (bool) $ok,
				'detail' => (string) $detail,
				'time'   => time(),
			),
			false
		);

		if ( is_array( $entry ) ) {
			$entry['ok']     = (bool) $ok;
			$this->add_history( $entry );
		}

		wp_safe_redirect( add_query_arg( array( 'page' => self::SLUG, 'wa_view' => 'send' ), $redirect ) );
		exit;
	}

	/**
	 * Prepend an entry to the rolling send history, trimming to HISTORY_MAX.
	 * Also bumps the lifetime counters, so they outlive the 50-entry window.
	 */
	private function add_history( $entry ) {
		$hist = get_option( self::OPT_HISTORY, array() );
		if ( ! is_array( $hist ) ) {
			$hist = array();
		}
		array_unshift( $hist, $entry );
		if ( count( $hist ) > self::HISTORY_MAX ) {
			$hist = array_slice( $hist, 0, self::HISTORY_MAX );
		}
		update_option( self::OPT_HISTORY, $hist, false );

		$ok = ! empty( $entry['ok'] );
		$key = $ok ? self::OPT_COUNT_OK : self::OPT_COUNT_ERR;
		update_option( $key, ( (int) get_option( $key, 0 ) ) + 1, false );
	}

	public function handle_clear_history() {
		if ( ! $this->can_use() ) {
			wp_die( 'Forbidden' );
		}
		check_admin_referer( 'wa_ts_clear_history' );
		update_option( self::OPT_HISTORY, array(), false );
		wp_safe_redirect( add_query_arg( array( 'page' => self::SLUG, 'wa_view' => 'logs' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	private function send( $phone, $template, $lang, $params ) {
		$phone_id = trim( (string) get_option( self::OPT_PHONE_ID, '' ) );
		$token    = trim( (string) get_option( self::OPT_TOKEN, '' ) );

		if ( '' === $phone_id || '' === $token ) {
			return array( 'ok' => false, 'detail' => 'Phone Number ID / access token not configured (WhatsApp -> Settings).' );
		}

		$body_params = array();
		foreach ( $params as $p ) {
			$body_params[] = array( 'type' => 'text', 'text' => (string) $p );
		}

		$payload = array(
			'messaging_product' => 'whatsapp',
			'to'                => $phone,
			'type'              => 'template',
			'template'          => array(
				'name'     => $template,
				'language' => array( 'code' => $lang ),
				'components' => array(
					array(
						'type'       => 'body',
						'parameters' => $body_params,
					),
				),
			),
		);

		$response = wp_remote_post(
			'https://graph.facebook.com/' . self::GRAPH_VER . '/' . rawurlencode( $phone_id ) . '/messages',
			array(
				'timeout' => 20,
				'headers' => array(
					'Authorization' => 'Bearer ' . $token,
					'Content-Type'  => 'application/json',
				),
				'body'    => wp_json_encode( $payload ),
			)
		);

		if ( is_wp_error( $response ) ) {
			return array( 'ok' => false, 'detail' => $response->get_error_message() );
		}

		$code = (int) wp_remote_retrieve_response_code( $response );
		$body = wp_remote_retrieve_body( $response );

		if ( $code < 200 || $code >= 300 ) {
			return array( 'ok' => false, 'detail' => 'HTTP ' . $code . ' — ' . $body );
		}

		$decoded = json_decode( $body, true );
		$wamid   = isset( $decoded['messages'][0]['id'] ) ? $decoded['messages'][0]['id'] : '';

		return array( 'ok' => true, 'detail' => $wamid ? $wamid : 'accepted' );
	}

	/* ---------------------------------------------------------------------
	 * Settings + refresh
	 * ------------------------------------------------------------------ */

	public function handle_save() {
		if ( ! current_user_can( self::CAP ) ) {
			wp_die( 'Forbidden' );
		}
		check_admin_referer( 'wa_ts_save' );

		update_option( self::OPT_PHONE_ID, sanitize_text_field( isset( $_POST['phone_number_id'] ) ? $_POST['phone_number_id'] : '' ) );
		update_option( self::OPT_WABA_ID, sanitize_text_field( isset( $_POST['waba_id'] ) ? $_POST['waba_id'] : '' ) );
		// Token is masked in the form: keep the stored value unless a new one was typed.
		$posted_token = isset( $_POST['access_token'] ) ? trim( (string) $_POST['access_token'] ) : '';
		if ( '' !== $posted_token && ! $this->is_masked_token( $posted_token ) ) {
			update_option( self::OPT_TOKEN, sanitize_text_field( $posted_token ) );
		}
		update_option( self::OPT_LANG, sanitize_text_field( isset( $_POST['default_lang'] ) ? $_POST['default_lang'] : 'en_US' ) );
		update_option( self::OPT_HIDDEN, sanitize_textarea_field( isset( $_POST['hidden_templates'] ) ? $_POST['hidden_templates'] : '' ) );

		// Force a re-fetch so the template list reflects the new credentials.
		update_option( self::OPT_CACHE_AT, 0, false );
		$list  = $this->templates( true );
		$extra = $list['error'] ? ' (template fetch: ' . $list['error'] . ')' : '';

		wp_safe_redirect(
			add_query_arg(
				array( 'page' => self::SLUG, 'wa_view' => 'settings', 'wa_saved' => rawurlencode( 'Settings saved.' . $extra ) ),
				admin_url( 'admin.php' )
			)
		);
		exit;
	}

	public function handle_refresh() {
		if ( ! $this->can_use() ) {
			wp_die( 'Forbidden' );
		}
		check_admin_referer( 'wa_ts_refresh' );
		update_option( self::OPT_CACHE_AT, 0, false );
		$this->templates( true );
		wp_safe_redirect( add_query_arg( array( 'page' => self::SLUG, 'wa_view' => 'send' ), admin_url( 'admin.php' ) ) );
		exit;
	}

	/* ---------------------------------------------------------------------
	 * UI
	 * ------------------------------------------------------------------ */

	public function render() {
		if ( ! $this->can_use() ) {
			return;
		}

		$view = isset( $_GET['wa_view'] ) ? (string) $_GET['wa_view'] : 'send';

		echo '<div class="wrap">';
		echo '<h1>WhatsApp Template Send</h1>';

		if ( isset( $_GET['wa_saved'] ) ) {
			echo '<div class="notice notice-success"><p>' . esc_html( (string) $_GET['wa_saved'] ) . '</p></div>';
		}

		if ( 'send' === $view ) {
			$log = get_option( self::OPT_LOG, null );
			if ( is_array( $log ) && isset( $log['time'] ) && ( time() - (int) $log['time'] ) < 120 ) {
				$class = $log['ok'] ? 'notice-success' : 'notice-error';
				echo '<div class="notice ' . esc_attr( $class ) . '"><p>' . esc_html( $log['ok'] ? 'Sent — ' . $log['detail'] : 'FAILED: ' . $log['detail'] ) . '</p></div>';
			}
		}

		echo '<p>';
		echo '<a class="button ' . ( 'send' === $view ? 'button-primary' : '' ) . '" href="' . esc_url( add_query_arg( array( 'page' => self::SLUG, 'wa_view' => 'send' ), admin_url( 'admin.php' ) ) ) . '">Send</a>';
		if ( $this->can_admin() ) {
			echo '<a class="button ' . ( 'settings' === $view ? 'button-primary' : '' ) . '" href="' . esc_url( add_query_arg( array( 'page' => self::SLUG, 'wa_view' => 'settings' ), admin_url( 'admin.php' ) ) ) . '">Settings</a>';
		}
		echo '<a class="button ' . ( 'logs' === $view ? 'button-primary' : '' ) . '" href="' . esc_url( add_query_arg( array( 'page' => self::SLUG, 'wa_view' => 'logs' ), admin_url( 'admin.php' ) ) ) . '">Logs</a>';
		echo '</p>';

		if ( 'settings' === $view && $this->can_admin() ) {
			$this->render_settings();
		} elseif ( 'settings' === $view ) {
			echo '<div class="notice notice-error"><p>You do not have permission to view these settings.</p></div>';
		} elseif ( 'logs' === $view ) {
			$this->render_logs();
		} else {
			$this->render_send();
		}

		echo '</div>';
	}

	private function render_settings() {
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'wa_ts_save' ); ?>
			<input type="hidden" name="action" value="wa_ts_save" />
			<table class="form-table">
				<tr>
					<th scope="row"><label for="phone_number_id">Phone Number ID</label></th>
					<td>
						<input type="text" class="regular-text" id="phone_number_id" name="phone_number_id"
							value="<?php echo esc_attr( get_option( self::OPT_PHONE_ID, '' ) ); ?>" />
						<p class="description">The <em>Phone Number ID</em> from Meta's WhatsApp panel — the same one 3CX uses. This is a long numeric ID, not the phone number itself.</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="waba_id">WhatsApp Business Account ID (WABA ID)</label></th>
					<td>
						<input type="text" class="regular-text" id="waba_id" name="waba_id"
							value="<?php echo esc_attr( get_option( self::OPT_WABA_ID, '' ) ); ?>" />
						<p class="description">Used to list your approved templates. In Meta's dashboard: WhatsApp Manager → the account name at the top; the WABA ID is shown there (or in the URL as <code>business_portfolio_id</code> / account ID). Also visible in Business Settings → Accounts → WhatsApp Accounts.</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="access_token">Access token</label></th>
					<td>
						<textarea class="large-text code" rows="3" id="access_token" name="access_token" placeholder="paste a new token to replace the stored one"><?php echo esc_textarea( $this->masked_token() ); ?></textarea>
						<p class="description">The same token 3CX uses. A permanent System User token is better than a 24-hour temporary one.<br>
						The stored token is <strong>masked</strong> and never shown in full. Leave this field unchanged to keep it; paste a new value to replace it.</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="default_lang">Default language code</label></th>
					<td>
						<input type="text" id="default_lang" name="default_lang"
							value="<?php echo esc_attr( get_option( self::OPT_LANG, 'en_US' ) ); ?>" />
						<p class="description">Only used as a fallback. Each template carries its own language from Meta.</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="hidden_templates">Hidden templates</label></th>
					<td>
						<textarea class="large-text code" rows="4" id="hidden_templates" name="hidden_templates"><?php echo esc_textarea( $this->hidden_raw() ); ?></textarea>
						<p class="description">
							One entry per line, hidden from the Send dropdown. Meta's seeded sample is <code>hello_world</code>.
							End a line with <code>*</code> to hide by prefix: <code>sample_*</code> hides every <code>sample_</code> template.
							Exact names are matched case-sensitively. A bare <code>*</code> is ignored (it would hide everything).
							This only hides them in this plugin — nothing is deleted at Meta, and a hidden template can still be sent if you ever need it.
						</p>
					</td>
				</tr>
			</table>
			<?php submit_button( 'Save settings' ); ?>
		</form>
		<?php
	}

	private function render_logs() {
		$hist = get_option( self::OPT_HISTORY, array() );
		if ( ! is_array( $hist ) ) {
			$hist = array();
		}

		echo '<h2>Recent sends</h2>';

		$n_ok  = (int) get_option( self::OPT_COUNT_OK, 0 );
		$n_err = (int) get_option( self::OPT_COUNT_ERR, 0 );

		if ( empty( $hist ) ) {
			echo '<p><strong>Since install: ' . esc_html( (string) $n_ok ) . ' sent, ' . esc_html( (string) $n_err ) . ' failed.</strong></p>';
			echo '<p>No sends recorded in the visible history yet. Send one from the Send tab and it will appear here.</p>';
			return;
		}

		echo '<p><strong>Since install: ' . esc_html( (string) $n_ok ) . ' sent, ' . esc_html( (string) $n_err ) . ' failed.</strong> '
			. 'The table below shows the most recent ' . count( $hist ) . ' of them (newest first) — '
			. 'the counters keep counting after a send falls off this list, and Clear history does not reset them.</p>';

		echo '<table class="widefat striped">';
		echo '<thead><tr>';
		echo '<th style="width:150px">When</th>';
		echo '<th style="width:60px">Result</th>';
		echo '<th style="width:150px">Phone</th>';
		echo '<th>Template</th>';
		echo '<th>Variables</th>';
		echo '</tr></thead><tbody>';

		foreach ( $hist as $row ) {
			$when = isset( $row['time'] ) ? date_i18n( 'Y-m-d H:i', (int) $row['time'] ) : '';
			$ok   = ! empty( $row['ok'] );
			$res  = $ok ? '<span style="color:#46b450">sent</span>' : '<span style="color:#dc3232">failed</span>';
			$ph   = isset( $row['phone'] ) ? (string) $row['phone'] : '';
			$tpl  = isset( $row['template'] ) ? (string) $row['template'] : '';
			if ( ! empty( $row['lang'] ) ) {
				$tpl .= ' <span style="color:#666">(' . $row['lang'] . ')</span>';
			}
			$vars = '';
			if ( ! empty( $row['params'] ) && is_array( $row['params'] ) ) {
				$bits = array();
				foreach ( $row['params'] as $i => $v ) {
					$bits[] = '{{' . ( $i + 1 ) . '}} ' . esc_html( (string) $v );
				}
				$vars = implode( '<br>', $bits );
			}

			echo '<tr>';
			echo '<td>' . esc_html( $when ) . '</td>';
			echo '<td>' . $res . '</td>';
			echo '<td>' . esc_html( $ph ) . '</td>';
			echo '<td>' . wp_kses_post( $tpl ) . '</td>';
			echo '<td>' . wp_kses_post( $vars ) . '</td>';
			echo '</tr>';
		}

		echo '</tbody></table>';

		echo '<form method="post" action="' . esc_url( admin_url( 'admin-post.php' ) ) . '" style="margin-top:12px">';
		wp_nonce_field( 'wa_ts_clear_history' );
		echo '<input type="hidden" name="action" value="wa_ts_clear_history" />';
		submit_button( 'Clear history' );
		echo '</form>';
	}

	private function render_send() {
		$list      = $this->templates();
		$templates = $list['templates'];

		echo '<p>Template list fetched from Meta ' . esc_html( $this->cache_age() ) . '.</p>';

		if ( $list['error'] ) {
			echo '<div class="notice notice-error"><p>' . esc_html( 'Could not fetch templates from Meta: ' . $list['error'] ) . '</p></div>';
		}

		if ( empty( $templates ) ) {
			echo '<div class="notice notice-warning"><p><strong>No approved templates found.</strong> ';
			if ( $this->can_admin() ) {
				echo 'Check the Phone Number ID / WABA ID / token on the Settings tab, then refresh. ';
			}
			echo 'Templates must be <em>Approved</em> in WhatsApp Manager before they appear here.</p></div>';
			if ( $this->can_admin() ) {
				echo '<p><a class="button" href="' . esc_url( add_query_arg( array( 'page' => self::SLUG, 'wa_view' => 'settings' ), admin_url( 'admin.php' ) ) ) . '">Go to Settings</a></p>';
			}
			return;
		}

		// Build the <option> list and a JS map of variable counts, so the inputs can be
		// shown/hidden and re-labelled as the user picks a template.
		$opts = '';
		$vars = array();
		foreach ( $templates as $t ) {
			if ( $this->is_hidden( $t['name'] ) ) {
				continue; // hidden in Settings
			}
			$key   = $t['name'] . '|' . $t['language'];
			$label = $t['name'] . '  —  ' . $t['language'];
			if ( '' !== $t['category'] ) {
				$label .= '  [' . $t['category'] . ']';
			}
			if ( $t['var_count'] > 0 ) {
				$label .= '  (' . $t['var_count'] . ' variable' . ( 1 === $t['var_count'] ? '' : 's' ) . ')';
			}
			$opts .= '<option value="' . esc_attr( $key ) . '">' . esc_html( $label ) . '</option>';
			$vars[ $key ] = array(
				'count' => (int) $t['var_count'],
				'body'  => (string) $t['body_text'],
			);
		}

		if ( count( $vars ) === 0 ) {
			echo '<div class="notice notice-warning"><p><strong>All templates are hidden.</strong> The Hidden templates list on the Settings tab covers every template Meta returned. Remove a name there to show it again.</p></div>';
			return;
		}
		?>
		<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
			<?php wp_nonce_field( 'wa_ts_send' ); ?>
			<input type="hidden" name="action" value="wa_ts_send" />
			<table class="form-table">
				<tr>
					<th scope="row"><label for="wa_phone">To (phone number)</label></th>
					<td>
						<input type="text" class="regular-text" id="wa_phone" name="wa_phone" placeholder="50760000000" />
						<p class="description">Digits only, with country code. A leading <code>+</code> is fine — it gets stripped.</p>
					</td>
				</tr>
				<tr>
					<th scope="row"><label for="wa_template_key">Template</label></th>
					<td>
						<select id="wa_template_key" name="wa_template_key">
							<?php echo $opts; // already escaped above ?>
						</select>
						<p class="description">Approved templates synced from your WhatsApp Business Account.</p>
					</td>
				</tr>
			</table>

			<h2>Message preview</h2>
			<div id="wa_preview" style="border:1px solid #ccd0d4;background:#fff;padding:12px;max-width:640px;white-space:pre-wrap;font-family:inherit"></div>

			<h2>Variables</h2>
			<div id="wa_vars">
				<p class="description" id="wa_novars">This template has no variables — nothing to fill in.</p>
			</div>

			<?php submit_button( 'Send' ); ?>
		</form>

		<script type="text/javascript">
		( function() {
			var TEMPLATES = <?php echo wp_json_encode( $vars ); ?>;
			var select    = document.getElementById( 'wa_template_key' );
			var varsBox   = document.getElementById( 'wa_vars' );
			var noVarsMsg = document.getElementById( 'wa_novars' );
			var preview   = document.getElementById( 'wa_preview' );

			// (Re)build the variable input fields for the currently selected template.
			function rebuild() {
				var key  = select.value;
				var info = TEMPLATES[ key ] || { count: 0, body: '' };
				var n    = info.count;

				// remove any existing var rows (keep the "no variables" note as a node)
				varsBox.querySelectorAll( '.wa-var-row' ).forEach( function( el ) { el.remove(); } );
				noVarsMsg.style.display = n > 0 ? 'none' : '';

				for ( var i = 1; i <= n; i++ ) {
					var row = document.createElement( 'div' );
					row.className = 'wa-var-row';
					row.style.marginBottom = '8px';

					var lab = document.createElement( 'label' );
					lab.setAttribute( 'for', 'wa_var_' + i );
					lab.style.display = 'inline-block';
					lab.style.width = '90px';
					lab.textContent = '{{' + i + '}}';

					var inp = document.createElement( 'input' );
					inp.type = 'text';
					inp.id = 'wa_var_' + i;
					inp.name = 'wa_var_' + i;
					inp.className = 'regular-text';
					inp.placeholder = 'value for {{' + i + '}}';
					inp.addEventListener( 'input', function() { refreshPreview(); } );

					row.appendChild( lab );
					row.appendChild( inp );
					varsBox.appendChild( row );
				}
				refreshPreview();
			}

			// Substitute the entered values into the body text for the preview.
			function refreshPreview() {
				var key  = select.value;
				var info = TEMPLATES[ key ] || { count: 0, body: '' };
				var text = info.body || '(template body not available)';

				for ( var i = 1; i <= info.count; i++ ) {
					var inp = document.getElementById( 'wa_var_' + i );
					var val = inp && inp.value ? inp.value : '{{' + i + '}}';
					text = text.split( '{{' + i + '}}' ).join( val );
					text = text.split( '{{ ' + i + ' }}' ).join( val );
				}
				preview.textContent = text;
			}

			select.addEventListener( 'change', rebuild );
			rebuild();
		} )();
		</script>
		<?php
	}
}

new WA_Template_Send();
