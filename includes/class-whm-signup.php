<?php
defined( 'ABSPATH' ) || exit;

/**
 * Sign-up form for any page: the [shop_email_signup] shortcode (works in Elementor's Shortcode widget).
 *
 * - Explicit consent: an unticked, required box, with a link to the privacy policy.
 * - Double opt-in (on by default): nothing is stored until the person clicks the link in the
 *   confirmation email. The link is signed (HMAC) and lasts 7 days, so no pending list is kept.
 * - Spam: hidden honeypot field, a minimum fill time when JavaScript runs, and rate limits per IP
 *   and per address. No reCAPTCHA or third-party scripts.
 * - Works with cached pages: no nonce; the form posts to the home page (?whm=signup), by fetch()
 *   when JavaScript runs, or as a normal form post that redirects back. Not admin-post.php,
 *   because some hosts' firewalls refuse logged-out POSTs to /wp-admin/.
 */
class WHM_Signup {

	const ACTION      = 'whm_signup';
	const LINK_DAYS   = 7;
	const IP_LIMIT    = 10; // Sign-ups per IP per hour.
	const RESEND_WAIT = 900; // Seconds before the same address can be sent another confirmation.

	private static $count = 0;

	public static function init() {
		add_shortcode( 'shop_email_signup', array( __CLASS__, 'shortcode' ) );
		add_action( 'wp_loaded', array( __CLASS__, 'maybe_submit' ) );
		add_action( 'template_redirect', array( __CLASS__, 'confirm' ), 1 );
	}

	/* ------------------------------------------------------------------ Form */

	public static function shortcode( $atts ) {
		$s    = WHM_Settings::all();
		$atts = shortcode_atts(
			array(
				'heading' => $s['signup_heading'],
				'text'    => $s['signup_text'],
				'button'  => $s['signup_button'],
				'consent' => $s['signup_consent'],
				'name'    => 'no', // "yes" adds an optional first name field.
				'source'  => '',   // Label stored with the consent record, e.g. "shop".
				'icon'    => 'yes',
			),
			$atts,
			'shop_email_signup'
		);
		++self::$count;
		$id      = 'whm-su-' . self::$count;
		$privacy = $s['signup_privacy_url'] ? $s['signup_privacy_url'] : get_privacy_policy_url();
		$notice  = '';
		if ( isset( $_GET['whm_signup'] ) && 1 === self::$count ) { // phpcs:ignore WordPress.Security.NonceVerification -- display only.
			$notice = self::message( sanitize_key( wp_unslash( $_GET['whm_signup'] ) ) ); // phpcs:ignore WordPress.Security.NonceVerification
		}

		$html  = self::assets();
		$html .= '<section class="whm-su" id="' . esc_attr( $id ) . '" aria-labelledby="' . esc_attr( $id ) . '-h">';
		$html .= '<div class="whm-su__intro">';
		if ( 'no' !== $atts['icon'] ) {
			$html .= '<svg class="whm-su__icon" aria-hidden="true" width="40" height="40" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linecap="round" stroke-linejoin="round"><rect x="2" y="4" width="20" height="16" rx="2"/><path d="m22 7-10 6L2 7"/></svg>';
		}
		$html .= '<div><h2 class="whm-su__h" id="' . esc_attr( $id ) . '-h">' . esc_html( $atts['heading'] ) . '</h2>';
		$html .= $atts['text'] ? '<p class="whm-su__p">' . esc_html( $atts['text'] ) . '</p>' : '';
		$html .= '</div></div>';

		$html .= '<div class="whm-su__body">';
		$html .= '<form class="whm-su__form" method="post" action="' . esc_url( add_query_arg( 'whm', 'signup', home_url( '/' ) ) ) . '"' . ( $notice ? ' hidden' : '' ) . ' novalidate>';
		$html .= '<input type="hidden" name="action" value="' . self::ACTION . '">';
		$html .= '<input type="hidden" name="source" value="' . esc_attr( sanitize_key( $atts['source'] ) ) . '">';
		$html .= '<input type="hidden" name="page" value="' . esc_attr( self::current_url() ) . '">';
		$html .= '<input type="hidden" name="ts" value="">';
		$html .= '<div class="whm-su__hp" aria-hidden="true"><label>Leave this empty<input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>';
		$html .= '<div class="whm-su__row">';
		if ( 'yes' === $atts['name'] ) {
			$html .= '<label class="whm-su__field whm-su__field--name"><span class="whm-su__sr">First name (optional)</span><input type="text" name="first_name" autocomplete="given-name" maxlength="100" placeholder="First name (optional)"></label>';
		}
		$html .= '<label class="whm-su__field"><span class="whm-su__sr">Email address</span><input type="email" name="email" required autocomplete="email" maxlength="190" placeholder="Your email address"></label>';
		$html .= '<button type="submit" class="whm-su__btn">' . esc_html( $atts['button'] ) . '</button>';
		$html .= '</div>';
		$html .= '<label class="whm-su__consent"><input type="checkbox" name="consent" value="1" required> <span>' . esc_html( $atts['consent'] )
			. ( $privacy ? ' <a href="' . esc_url( $privacy ) . '">Privacy policy</a>.' : '' ) . '</span></label>';
		$html .= '<p class="whm-su__err" role="alert" hidden></p>';
		$html .= '</form>';
		$html .= '<div class="whm-su__done" role="status" tabindex="-1"' . ( $notice ? '' : ' hidden' ) . '>' . $notice . '</div>';
		$html .= '</div></section>';
		return $html;
	}

	private static function current_url() {
		$uri = isset( $_SERVER['REQUEST_URI'] ) ? esc_url_raw( wp_unslash( $_SERVER['REQUEST_URI'] ) ) : '/';
		return remove_query_arg( 'whm_signup', home_url( $uri ) );
	}

	/** HTML shown in place of the form after sending. */
	private static function message( $code ) {
		switch ( $code ) {
			case 'sent':
				return '<p class="whm-su__h">Nearly there!</p><p class="whm-su__p">We\'ve sent you an email. Tap the button in it to confirm and you\'re on the list' . ( WHM_Settings::get( 'signup_coupon' ) ? ', and we\'ll send your welcome code' : '' ) . '. Can\'t see it? Check your spam or promotions folder.</p>';
			case 'joined':
				return '<p class="whm-su__h">You\'re on the list</p><p class="whm-su__p">Thanks for signing up. We\'ll be in touch.</p>';
			case 'already':
				return '<p class="whm-su__h">You\'re already on the list</p><p class="whm-su__p">Thanks! You\'ll keep hearing from us.</p>';
		}
		return '';
	}

	/** CSS and script, printed once per page. Themes can restyle with the --whm-su-* variables. */
	private static function assets() {
		if ( self::$count > 1 ) {
			return '';
		}
		$s = WHM_Settings::all();
		// Defaults from Brand settings, at zero specificity so any theme rule on .whm-su overrides them.
		$css = ':where(.whm-su){--whm-su-bg:' . esc_attr( $s['color_page'] ) . ';--whm-su-text:' . esc_attr( $s['color_text'] ) . ';--whm-su-heading:' . esc_attr( $s['color_heading'] ) . ';--whm-su-accent:' . esc_attr( $s['color_accent'] ) . ';--whm-su-muted:' . esc_attr( $s['color_muted'] ) . '}'
			. '.whm-su{box-sizing:border-box;background:var(--whm-su-bg);color:var(--whm-su-text);border-top:2px solid var(--whm-su-accent);border-bottom:1px solid rgba(0,0,0,.08);padding:26px 36px;display:grid;grid-template-columns:minmax(0,1fr) minmax(0,1.25fr);gap:20px 40px;align-items:center;font-family:inherit;text-align:left}'
			. '.whm-su *{box-sizing:border-box}'
			. '.whm-su__intro{display:flex;gap:18px;align-items:center}'
			. '.whm-su__icon{flex:none;color:var(--whm-su-icon,var(--whm-su-accent))}'
			. '.whm-su .whm-su__h{margin:0 0 4px;font-size:26px;line-height:1.15;font-weight:400;color:var(--whm-su-heading);letter-spacing:0}'
			. '.whm-su .whm-su__p{margin:0;font-size:16px;line-height:1.45;color:var(--whm-su-muted)}'
			. '.whm-su__form{display:flex;flex-direction:column;gap:10px;margin:0}'
			. '.whm-su__row{display:flex;gap:10px}'
			. '.whm-su__field{flex:1;display:flex;margin:0}.whm-su__field--name{flex:.6}'
			. '.whm-su input[type=email],.whm-su input[type=text]{width:100%;font:inherit;font-size:17px;line-height:1.3;padding:13px 16px;margin:0;border-radius:4px;border:1px solid var(--whm-su-border,#cbbba6);background:#fff;color:#1d1d1a;min-height:48px}'
			. '.whm-su input[aria-invalid=true]{border:2px solid #b3261e}'
			. '.whm-su .whm-su__btn{font:inherit;font-weight:600;font-size:16px;line-height:1.2;background:var(--whm-su-btn,var(--whm-su-accent));color:var(--whm-su-btn-text,#fff);border:0;border-radius:4px;padding:13px 24px;min-height:48px;cursor:pointer;white-space:nowrap;text-transform:none;letter-spacing:0}'
			. '.whm-su .whm-su__btn:hover,.whm-su .whm-su__btn:focus-visible{filter:brightness(.92)}.whm-su .whm-su__btn[disabled]{opacity:.6;cursor:wait}'
			. '.whm-su__consent{display:flex;gap:10px;align-items:flex-start;font-size:14px;line-height:1.4;color:var(--whm-su-muted);cursor:pointer;margin:0}'
			. '.whm-su__consent input{width:18px;height:18px;margin:1px 0 0;flex:none;accent-color:var(--whm-su-heading)}'
			. '.whm-su__consent a{color:var(--whm-su-heading);text-decoration:underline}'
			. '.whm-su__err{margin:0;font-size:14px;color:#b3261e}'
			. '.whm-su__done:focus{outline:none}'
			. '.whm-su__hp,.whm-su__sr{position:absolute!important;width:1px;height:1px;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap}'
			. '.whm-su [hidden]{display:none!important}'
			. '@media (max-width:820px){.whm-su{grid-template-columns:1fr;padding:24px 20px}.whm-su__intro{align-items:flex-start}.whm-su__icon{width:32px;height:32px}.whm-su .whm-su__h{font-size:24px}}'
			. '@media (max-width:520px){.whm-su__row{flex-direction:column}.whm-su .whm-su__btn{width:100%}}';

		$js = '(function(){var t=Math.floor(Date.now()/1000);document.querySelectorAll(".whm-su__form").forEach(function(f){f.ts.value=t;'
			. 'var err=f.querySelector(".whm-su__err"),done=f.parentNode.querySelector(".whm-su__done"),btn=f.querySelector(".whm-su__btn"),em=f.email,cb=f.consent;'
			. 'function show(m){err.textContent=m;err.hidden=!m;}'
			. 'f.addEventListener("submit",function(e){e.preventDefault();em.removeAttribute("aria-invalid");'
			. 'if(!em.value||!em.checkValidity()){em.setAttribute("aria-invalid","true");show("That email doesn\'t look quite right. Please check it.");em.focus();return;}'
			. 'if(!cb.checked){show("Please tick the box so we know you\'re happy to hear from us.");cb.focus();return;}'
			. 'show("");btn.disabled=true;var d=new FormData(f);d.append("ajax","1");'
			. 'fetch(f.getAttribute("action"),{method:"POST",body:d,credentials:"same-origin"}).then(function(r){return r.json();}).then(function(r){btn.disabled=false;'
			. 'if(r&&r.ok){done.innerHTML=r.html;done.hidden=false;f.hidden=true;done.focus();}else{show(r&&r.message?r.message:"Sorry, something went wrong. Please try again.");}'
			. '}).catch(function(){btn.disabled=false;show("Sorry, something went wrong. Please try again.");});});});})();';

		// Run after the markup exists, wherever on the page the first form is.
		add_action(
			'wp_footer',
			function () use ( $js ) {
				echo '<script>' . $js . '</script>'; // phpcs:ignore WordPress.Security.EscapeOutput -- static string.
			},
			99
		);
		return '<style id="whm-su-css">' . $css . '</style>';
	}

	/* ---------------------------------------------------------------- Submit */

	public static function maybe_submit() {
		// phpcs:ignore WordPress.Security.NonceVerification
		if ( isset( $_GET['whm'] ) && 'signup' === $_GET['whm'] && isset( $_POST['action'] ) && self::ACTION === $_POST['action'] ) {
			self::submit();
		}
	}

	public static function submit() {
		$ajax = ! empty( $_POST['ajax'] ); // phpcs:ignore WordPress.Security.NonceVerification -- public form on cached pages; see class notes.
		$page = isset( $_POST['page'] ) ? esc_url_raw( wp_unslash( $_POST['page'] ) ) : ''; // phpcs:ignore WordPress.Security.NonceVerification
		$page = wp_validate_redirect( $page, home_url( '/' ) );

		$result = self::process( wp_unslash( $_POST ) ); // phpcs:ignore WordPress.Security.NonceVerification
		if ( $ajax ) {
			wp_send_json(
				$result['ok']
					? array(
						'ok'   => true,
						'html' => self::message( $result['code'] ),
					)
					: array(
						'ok'      => false,
						'message' => $result['message'],
					)
			);
		}
		if ( ! $result['ok'] ) {
			wp_die( esc_html( $result['message'] ), 'Sign up', array( 'response' => 400, 'back_link' => true ) );
		}
		wp_safe_redirect( add_query_arg( 'whm_signup', $result['code'], $page ) . '#whm-su-1' );
		exit;
	}

	/**
	 * Validate a submission and act on it. Returns ok, code (sent|joined|already) or message.
	 */
	public static function process( array $in ) {
		$fail = function ( $m ) {
			return array(
				'ok'      => false,
				'message' => $m,
			);
		};
		// Honeypot or too-fast submit: pretend it worked so bots learn nothing.
		$ts = isset( $in['ts'] ) ? absint( $in['ts'] ) : 0;
		if ( ! empty( $in['website'] ) || ( $ts && time() - $ts < 2 ) ) {
			return array(
				'ok'   => true,
				'code' => 'sent',
			);
		}
		$email = strtolower( trim( sanitize_email( (string) ( $in['email'] ?? '' ) ) ) );
		if ( ! $email || ! is_email( $email ) ) {
			return $fail( 'That email doesn\'t look quite right. Please check it.' );
		}
		if ( empty( $in['consent'] ) ) {
			return $fail( 'Please tick the box so we know you\'re happy to hear from us.' );
		}
		$ip_key = 'whm_su_ip_' . md5( WHM_Contacts::ip() );
		$hits   = (int) get_transient( $ip_key );
		if ( $hits >= self::IP_LIMIT ) {
			return $fail( 'Too many sign-ups from here just now. Please try again later.' );
		}
		set_transient( $ip_key, $hits + 1, HOUR_IN_SECONDS );

		$first   = mb_substr( sanitize_text_field( (string) ( $in['first_name'] ?? '' ) ), 0, 100 );
		$source  = sanitize_key( (string) ( $in['source'] ?? '' ) );
		$page    = esc_url_raw( (string) ( $in['page'] ?? '' ) );
		$contact = WHM_Contacts::get_by_email( $email );
		if ( $contact && 'subscribed' === $contact->status ) {
			return array(
				'ok'   => true,
				'code' => 'already',
			);
		}

		if ( ! WHM_Settings::get( 'signup_double_opt_in' ) ) {
			self::subscribe( $email, $first, $source, $page, 'Ticked on the sign-up form' );
			self::welcome_coupon( $email, $first );
			return array(
				'ok'   => true,
				'code' => 'joined',
			);
		}

		$mail_key = 'whm_su_mail_' . md5( $email );
		if ( ! get_transient( $mail_key ) ) {
			set_transient( $mail_key, 1, self::RESEND_WAIT );
			self::send_confirmation( $email, $first, $source, $page );
		}
		return array(
			'ok'   => true,
			'code' => 'sent',
		);
	}

	private static function subscribe( $email, $first, $source, $page, $how ) {
		$wording = (string) WHM_Settings::get( 'signup_consent' );
		return WHM_Contacts::subscribe(
			$email,
			array(
				'first_name'   => $first,
				'source'       => 'form',
				'consent_text' => $how . ' (' . ( $source ? $source . ', ' : '' ) . ( $page ? $page : 'website' ) . '): "' . $wording . '"',
				'consent_ip'   => WHM_Contacts::ip(),
			)
		);
	}

	/* -------------------------------------------------------- Welcome coupon */

	/**
	 * Copies the discount and exclusions of the coupon chosen in Settings into a new coupon that
	 * only this address can use, once, for a set number of days. One per address, ever: someone
	 * who unsubscribes and signs up again gets their old code back (if still valid), not a new one.
	 * Emails the code too. Returns the code, or ''.
	 */
	public static function welcome_coupon( $email, $first = '' ) {
		$s = WHM_Settings::all();
		if ( empty( $s['signup_coupon'] ) || ! class_exists( 'WC_Coupon' ) ) {
			return '';
		}
		$email = strtolower( trim( $email ) );
		if ( self::coupon_post_for( $email ) ) {
			return self::existing_coupon( $email );
		}
		$template = new WC_Coupon( absint( $s['signup_coupon_template'] ) );
		if ( ! $template->get_id() ) {
			return '';
		}
		$days = max( 1, min( 90, absint( $s['signup_coupon_days'] ) ) );
		$code = strtoupper( sanitize_key( $s['signup_coupon_prefix'] ) ) . '-' . strtoupper( wp_generate_password( 6, false, false ) );
		$c    = new WC_Coupon();
		$c->set_code( $code );
		$c->set_description( 'Sign-up welcome coupon for ' . $email . ' (copied from coupon #' . $template->get_id() . ').' );
		$c->set_discount_type( $template->get_discount_type() );
		$c->set_amount( $template->get_amount() );
		$c->set_individual_use( $template->get_individual_use() );
		$c->set_product_ids( $template->get_product_ids() );
		$c->set_excluded_product_ids( $template->get_excluded_product_ids() );
		$c->set_product_categories( $template->get_product_categories() );
		$c->set_excluded_product_categories( $template->get_excluded_product_categories() );
		$c->set_exclude_sale_items( $template->get_exclude_sale_items() );
		$c->set_minimum_amount( $template->get_minimum_amount() );
		$c->set_maximum_amount( $template->get_maximum_amount() );
		$c->set_free_shipping( $template->get_free_shipping() );
		$c->set_email_restrictions( array( $email ) );
		$c->set_usage_limit( 1 );
		$c->set_usage_limit_per_user( 1 );
		$c->set_date_expires( time() + $days * DAY_IN_SECONDS );
		$c->update_meta_data( '_whm_signup_for', $email );
		$id = $c->save();
		if ( ! $id ) {
			return '';
		}
		self::send_coupon_email( $email, $first, $code, $days, $template );
		return $code;
	}

	private static function coupon_post_for( $email ) {
		$ids = get_posts(
			array(
				'post_type'      => 'shop_coupon',
				'post_status'    => 'any',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'meta_key'       => '_whm_signup_for', // phpcs:ignore WordPress.DB.SlowDBQuery
				'meta_value'     => strtolower( trim( $email ) ), // phpcs:ignore WordPress.DB.SlowDBQuery
			)
		);
		return $ids ? (int) $ids[0] : 0;
	}

	/** Code of this address's earlier welcome coupon if it can still be used, else ''. */
	public static function existing_coupon( $email ) {
		$id = self::coupon_post_for( $email );
		if ( ! $id || 'publish' !== get_post_status( $id ) ) {
			return '';
		}
		$c       = new WC_Coupon( $id );
		$expires = $c->get_date_expires();
		if ( $c->get_usage_count() >= max( 1, $c->get_usage_limit() ) || ( $expires && $expires->getTimestamp() < time() ) ) {
			return '';
		}
		return strtoupper( $c->get_code() );
	}

	/** Human text like "10% off" for a coupon. */
	private static function discount_text( WC_Coupon $c ) {
		$amount = wc_format_decimal( $c->get_amount(), wc_get_price_decimals(), true );
		return 'percent' === $c->get_discount_type()
			? $amount . '% off'
			: wp_strip_all_tags( html_entity_decode( wc_price( $c->get_amount() ), ENT_QUOTES, 'UTF-8' ) ) . ' off';
	}

	private static function coupon_html( $code ) {
		$c       = new WC_Coupon( $code );
		$expires = $c->get_date_expires();
		return '<p>Here\'s your welcome code for <strong>' . esc_html( self::discount_text( $c ) ) . '</strong>:</p>'
			. '<p style="font-size:26px;font-weight:600;letter-spacing:3px;border:1px dashed currentColor;border-radius:8px;padding:14px;margin:0 0 12px">' . esc_html( strtoupper( $c->get_code() ) ) . '</p>'
			. '<p>Use it at checkout' . ( $expires ? ' by <strong>' . esc_html( wp_date( 'l j F', $expires->getTimestamp() ) ) . '</strong>' : '' ) . '. We\'ve emailed it to you too.</p>'
			. '<p><a class="b" style="display:inline-block;text-decoration:none" href="' . esc_url( function_exists( 'wc_get_page_permalink' ) ? wc_get_page_permalink( 'shop' ) : home_url( '/' ) ) . '">Start shopping</a></p>';
	}

	private static function send_coupon_email( $email, $first, $code, $days, WC_Coupon $template ) {
		$s       = WHM_Settings::all();
		$off     = self::discount_text( $template );
		$expires = wp_date( 'l j F', time() + $days * DAY_IN_SECONDS );
		$contact = WHM_Contacts::get_by_email( $email );
		$hello   = $first ? 'Hi ' . esc_html( $first ) . ',' : 'Hi there,';
		$blocks  = array(
			array(
				'type'  => 'heading',
				'text'  => 'Welcome! Here\'s ' . $off . ' your next order',
				'size'  => 'large',
				'align' => 'left',
			),
			array(
				'type'  => 'text',
				'html'  => '<p>' . $hello . '</p><p>Thanks for joining our email list. As a welcome, here\'s ' . esc_html( $off ) . ' your next order. Just enter the code at checkout.</p>',
				'align' => 'left',
			),
			array(
				'type'  => 'coupon',
				'title' => 'Your code',
				'code'  => $code,
				'note'  => 'Valid until ' . $expires . '. One use, for this email address.',
			),
			array(
				'type'  => 'button',
				'label' => 'Start shopping',
				'url'   => '{shop_url}',
				'align' => 'left',
				'style' => 'filled',
			),
			array(
				'type' => 'signoff',
				'text' => WHM_Settings::signoff(),
			),
		);
		$blocks  = WHM_Renderer::sanitize_blocks( $blocks );
		$data    = array(
			'subject'   => (string) apply_filters( 'whm_signup_coupon_subject', 'Your ' . $off . ' welcome code' ),
			'preheader' => 'Use it by ' . $expires . '.',
			'blocks'    => $blocks,
		);
		if ( ! $contact ) {
			return false;
		}
		// Through the normal sender, so it carries the unsubscribe link and headers. Not tracked as a campaign.
		return WHM_Sender::send_one( $data, $contact, 0 );
	}

	/* ---------------------------------------------------------- Confirmation */

	private static function sign( array $p ) {
		return hash_hmac( 'sha256', implode( '|', array( $p['e'], $p['n'], $p['src'], $p['pg'], $p['t'] ) ), wp_salt( 'auth' ) . 'whm_signup' );
	}

	public static function confirm_url( $email, $first, $source, $page ) {
		$p      = array(
			'whm' => 'confirm',
			'e'   => $email,
			'n'   => $first,
			'src' => $source,
			'pg'  => $page,
			't'   => time(),
		);
		$p['s'] = self::sign( $p );
		return add_query_arg( array_map( 'rawurlencode', $p ), home_url( '/' ) );
	}

	public static function send_confirmation( $email, $first, $source, $page ) {
		$s     = WHM_Settings::all();
		$url   = self::confirm_url( $email, $first, $source, $page );
		$hello = $first ? 'Hi ' . esc_html( $first ) . ',' : 'Hi there,';
		$blocks = array(
			array(
				'type'  => 'heading',
				'text'  => 'Please confirm your email',
				'size'  => 'large',
				'align' => 'left',
			),
			array(
				'type'  => 'text',
				'html'  => '<p>' . $hello . '</p><p>Thanks for signing up to hear from ' . esc_html( $s['brand_name'] ) . '. Just tap below to confirm it was you.</p>',
				'align' => 'left',
			),
			array(
				'type'  => 'button',
				'label' => (string) apply_filters( 'whm_signup_confirm_button', 'Yes, sign me up' ),
				'url'   => $url,
				'align' => 'left',
				'style' => 'filled',
			),
			array(
				'type'  => 'text',
				'html'  => '<p>Didn\'t ask for this? Just ignore this email and we won\'t add you. The link works for ' . self::LINK_DAYS . ' days.</p>',
				'align' => 'left',
			),
			array(
				'type' => 'signoff',
				'text' => WHM_Settings::signoff(),
			),
		);
		$meta  = array(
			'subject'     => (string) apply_filters( 'whm_signup_confirm_subject', 'Please confirm your email' ),
			'preheader'   => 'One tap and you\'re on the list.',
			'footer_text' => 'You\'re getting this because someone asked to join our email list with this address.',
		);
		$html  = WHM_Renderer::render( $blocks, $meta );
		$text  = "Please confirm your email\n\nThanks for signing up to hear from " . $s['brand_name'] . ". Open this link to confirm it was you:\n" . $url . "\n\nDidn't ask for this? Just ignore this email and we won't add you.";
		$alt   = function ( $phpmailer ) use ( $text ) {
			$phpmailer->AltBody = $text; // phpcs:ignore WordPress.NamingConventions
		};
		$headers = WHM_Sender::headers( null, 0 );
		add_action( 'phpmailer_init', $alt );
		$ok = wp_mail( $email, $meta['subject'], $html, $headers );
		remove_action( 'phpmailer_init', $alt );
		return (bool) $ok;
	}

	/**
	 * ?whm=confirm link. GET shows a page that confirms by POST, submitting itself with JavaScript
	 * (button as a fallback). Plain link scanners in mail systems fetch the link without running
	 * scripts, so they can't sign anyone up.
	 */
	public static function confirm() {
		if ( empty( $_GET['whm'] ) || 'confirm' !== $_GET['whm'] ) { // phpcs:ignore WordPress.Security.NonceVerification
			return;
		}
		nocache_headers();
		$p = array();
		foreach ( array( 'e', 'n', 'src', 'pg', 't', 's' ) as $k ) {
			$p[ $k ] = isset( $_GET[ $k ] ) ? (string) wp_unslash( $_GET[ $k ] ) : ''; // phpcs:ignore WordPress.Security.NonceVerification,WordPress.Security.ValidatedSanitizedInput -- checked against the signature.
		}
		$valid = $p['s'] && hash_equals( self::sign( $p ), $p['s'] ) && is_email( $p['e'] );
		$fresh = $valid && ( time() - (int) $p['t'] ) < self::LINK_DAYS * DAY_IN_SECONDS;
		$back  = $valid && $p['pg'] ? wp_validate_redirect( esc_url_raw( $p['pg'] ), home_url( '/' ) ) : home_url( '/' );
		$method = isset( $_SERVER['REQUEST_METHOD'] ) ? strtoupper( sanitize_text_field( wp_unslash( $_SERVER['REQUEST_METHOD'] ) ) ) : 'GET';

		if ( ! $valid ) {
			WHM_Public::simple_page( 'This link doesn\'t work', '<p>Something\'s missing from this link. Please try signing up again.</p>', 404, $back );
		} elseif ( ! $fresh ) {
			WHM_Public::simple_page( 'This link has expired', '<p>Confirmation links last ' . self::LINK_DAYS . ' days. Please sign up again and we\'ll send a fresh one.</p>', 410, $back );
		} elseif ( 'POST' === $method ) {
			$contact = WHM_Contacts::get_by_email( $p['e'] );
			$code    = '';
			if ( ! $contact || 'subscribed' !== $contact->status ) {
				self::subscribe( $p['e'], sanitize_text_field( $p['n'] ), sanitize_key( $p['src'] ), esc_url_raw( $p['pg'] ), 'Ticked on the sign-up form and confirmed by email link' );
				$code = self::welcome_coupon( $p['e'], sanitize_text_field( $p['n'] ) );
			} else {
				$code = self::existing_coupon( $p['e'] );
			}
			$body = '<p>Thanks for confirming, <strong>' . esc_html( $p['e'] ) . '</strong>. We\'ll be in touch with news and offers. You can unsubscribe from any of our emails.</p>';
			if ( $code ) {
				$body = self::coupon_html( $code ) . $body;
			}
			WHM_Public::simple_page( 'You\'re on the list', $body, 200, $back );
		} else {
			WHM_Public::simple_page(
				'Confirm your sign-up',
				'<form method="post" id="whm-c"><p>Confirming <strong>' . esc_html( $p['e'] ) . '</strong>...</p><noscript><p>Tap below to join our email list.</p></noscript><button type="submit" class="b">Yes, sign me up</button></form>'
				. '<script>setTimeout(function(){document.getElementById("whm-c").submit();},600);</script>',
				200,
				$back
			);
		}
		exit;
	}
}
