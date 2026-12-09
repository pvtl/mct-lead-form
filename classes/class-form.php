<?php

/**
 * Lead Form actions.
 *
 * @package MCT_Lead_Form
 */

namespace MCT_Lead_Form\Classes;

use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Exception\RequestException;
use GuzzleHttp\RequestOptions;
use WP_Error;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Class Form.
 *
 * @package MCT_Lead_Form\Classes
 */
class Form
{
	/**
	 * The shortcode name.
	 */
	public const SHORTCODE = 'mct_lead_form';

	private static $sql_injection_patterns = array(
		'/\bselect\b\s*\(/i',
		'/\bunion\b[\s(]+\bselect\b/i',
		'/\bsleep\s*\(/i',
		'/\bbenchmark\s*\(/i',
		'/\bwaitfor\b\s+\bdelay\b/i',
		'/\bexec(ute)?\s*\(/i',
		'/\bload_file\s*\(/i',
		'/\binto\s+(outfile|dumpfile)\b/i',
		'/\binformation_schema\b/i',
		'/\bsysdate\s*\(/i',
		'/\bconcat\s*\(/i',
		'/\bchar\s*\(\s*\d+/i',
		'/\bxor\b\s*\(/i',
		'/\bdrop\b\s+\btable\b/i',
		'/\binsert\b\s+\binto\b/i',
		'/\bdelete\b\s+\bfrom\b/i',
		'/\bupdate\b\s+\bset\b/i',
		'/\/\*[\'\"!]/s',
	);

	private static $valid_states = array('ACT', 'NSW', 'NT', 'QLD', 'SA', 'TAS', 'VIC', 'WA');

	/**
	 * The REST API namespace.
	 */
	public const REST_API_ROUTE_NAMESPACE = 'mct';

	/**
	 * Failed Log
	 */
	public const FAILED_SUBMISSIONS_LOG = '/app/mct-lead-form-logs/failed_log';

	/**
	 * Success Log
	 */
	public const SUCCESS_SUBMISSIONS_LOG =  '/app/mct-lead-form-logs/success_log';

	/**
	 * Option name prefix of a lead held while HQ was unavailable.
	 * One wp_options row per held lead, named with its hold id.
	 */
	public const HELD_OPTION_PREFIX = 'mct_lead_form_held_';

	/**
	 * Option name prefix of the step 2 payload of a held lead.
	 */
	public const HELD_STEP2_OPTION_PREFIX = 'mct_lead_form_held_step2_';

	/**
	 * The WP-Cron hook and schedule that re-send the held leads.
	 */
	public const RESEND_HOOK = 'mct_lead_form_resend_held';
	public const RESEND_SCHEDULE = 'mct_lead_form_five_minutes';

	/**
	 * Transient that stops two re-send runs from overlapping, and its expiry.
	 * The expiry is refreshed before each record, and one record takes at
	 * most two requests of 35 seconds.
	 */
	public const RESEND_LOCK = 'mct_lead_form_resend_lock';
	public const RESEND_LOCK_SECONDS = 300;

	/**
	 * A WP-Cron run starts no new record after this many seconds.
	 */
	public const RESEND_RUN_SECONDS = 45;

	/**
	 * Give up on a held lead after 7 days.
	 */
	public const HELD_GIVE_UP_SECONDS = 604800;

	/**
	 * Keep a re-sent step 1 for 24 hours in case its step 2 still arrives.
	 */
	public const HELD_STEP2_WAIT_SECONDS = 86400;

	/**
	 * Array of shortcode attributes.
	 *
	 * @var array
	 */
	protected $attributes = array();

	/**
	 * The API host.
	 *
	 * @var string
	 */
	protected $api_host;

	/**
	 * The API key.
	 *
	 * @var string
	 */
	protected $api_token;

	/**
	 * Constructor.
	 *
	 * @throws \InvalidArgumentException On missing MCT API config.
	 */
	public function __construct()
	{
		add_shortcode(self::SHORTCODE, array($this, 'shortcode'));

		add_action('rest_api_init', array($this, 'register_api_endpoints'));

		add_action('wp_verify_nonce_failed', array($this, 'log_nonce_failed'), 10, 4);

		// Bypass WP's cookie/nonce REST auth for this plugin's routes.
		//
		// WP's `rest_cookie_check_errors` rejects any REST request whose
		// `X-WP-Nonce` header doesn't validate. The form template renders the
		// nonce server-side and inlines it into the HTML, so on sites that
		// use full-page caching (WP Rocket / Cloudflare) the same nonce is
		// served to every anonymous visitor for the lifetime of that cache
		// entry. WP nonces only live for 24h, so once the cached HTML ages
		// past the nonce window every submission from that cached page 403s
		// with `rest_cookie_invalid_nonce` and the user sees a generic
		// "Uh oh!" error.
		//
		// These routes don't need CSRF protection at the WP layer: the
		// browser request body is validated server-side, and the WP→CRM hop
		// is authenticated by a Bearer token (`MCT_API_TOKEN`) that the
		// browser never sees. Skipping cookie/nonce auth here makes the form
		// cache-safe without weakening anything that was actually protected.
		//
		// Priority 5 runs before WP core's `rest_cookie_check_errors` (100).
		add_filter('rest_authentication_errors', array($this, 'bypass_rest_cookie_auth_for_plugin_routes'), 5);

		// Enqueue the attribution cookie bridge on every page — not just pages that
		// render the shortcode — so a visitor's first paid-ad landing (typically a
		// campaign page, not the form page) can capture UTM / click-ID params into
		// mct_* cookies. The form later syncs those cookies into its hidden inputs
		// which keeps attribution correct even when the form page HTML is served
		// from a full-page cache (W3 Total Cache / WP Rocket / CloudFront).
		add_action('wp_enqueue_scripts', array($this, 'enqueue_attribution_script'));

		// Re-send the leads held while HQ was unavailable. The event is
		// scheduled on init, not on activation, because a composer update
		// does not run activation hooks.
		add_filter('cron_schedules', array($this, 'add_resend_schedule'));
		add_action('init', array($this, 'schedule_resend'));
		add_action(self::RESEND_HOOK, array($this, 'resend_held_leads'), 10, 0);

		if (defined('WP_CLI') && WP_CLI) {
			\WP_CLI::add_command('mct-lead-form', new Cli($this));
		}

		if (defined('MCT_API_HOST')) {
			$this->api_host = rtrim(MCT_API_HOST, '/') . '/';
		}

		if (defined('MCT_API_TOKEN')) {
			$this->api_token = trim(MCT_API_TOKEN);
		}

		if (!$this->api_host) {
			throw new \InvalidArgumentException('Missing required MCT API host');
		}

		if (!$this->api_token) {
			throw new \InvalidArgumentException('Missing required MCT API key');
		}
	}

	/**
	 * Initialise the instance.
	 */
	public static function init()
	{
		static $instance = null;

		if (null === $instance) {
			$instance = new static();
		}

		return $instance;
	}

	/**
	 * Get the Guzzle Client with default headers.
	 *
	 * @return \GuzzleHttp\Client
	 */
	protected function get_http_client()
	{
		static $http_client = null;

		if (null === $http_client) {
			$http_client = new GuzzleClient(
				array(
					'base_uri' => $this->api_host,
					'connect_timeout' => 5,
					'timeout' => 30,
					'headers' => array(
						'Accept'        => 'application/json',
						'Content-Type'  => 'application/json',
						'Authorization' => 'Bearer ' . $this->api_token,
					),
				)
			);
		}

		return $http_client;
	}

	/**
	 * Send an API request.
	 *
	 * "HQ unavailable" means the lead can be held and sent again later: no
	 * HTTP response at all (connection error, timeout), a 5xx, a 429, or a
	 * body that is not JSON (a proxy or maintenance page answered, not the
	 * HQ API). Any other answer, a 4xx included, is HQ's own answer.
	 *
	 * @param string $method   The HTTP method.
	 * @param string $endpoint The API endpoint.
	 * @param array  $params   The body parameters.
	 *
	 * @return array {
	 *     @type bool                      $unavailable Whether HQ was unavailable.
	 *     @type int                       $status      The HTTP status, 0 without a response.
	 *     @type mixed                     $data        The decoded JSON body.
	 *     @type string                    $error       Short reason for the logs, empty on a 2xx.
	 *     @type WP_REST_Response|WP_Error $response    The answer for the browser, as it was before leads could be held.
	 * }
	 */
	protected function api_request($method, $endpoint, $params = array())
	{
		try {
			if (!isset($params['business_id'])) {
				$params['business_id'] = MCT_API_BUSINESS_ID;
			}

			$this->log(print_r(array(RequestOptions::JSON => $params), 1), 'success');

			$http_response = $this->get_http_client()
				->request(
					$method,
					ltrim($endpoint, '/'),
					array(RequestOptions::JSON => $params)
				);

			$status   = $http_response->getStatusCode();
			$response = $http_response->getBody()
				->getContents();
		} catch (\Throwable $e) {
			$http_response = $e instanceof RequestException ? $e->getResponse() : null;

			if (null === $http_response) {
				$this->log($e);

				return array(
					'unavailable' => true,
					'status'      => 0,
					'data'        => null,
					'error'       => 'No response: ' . substr($e->getMessage(), 0, 200),
					'response'    => new WP_Error($e->getMessage()),
				);
			}

			$status   = $http_response->getStatusCode();
			$response = $http_response->getBody()
				->getContents();

			$this->log($response);
		}

		$data     = json_decode($response);
		$not_json = null === $data && JSON_ERROR_NONE !== json_last_error();
		$error    = '';

		if ($not_json) {
			$error = 'HTTP ' . $status . ', the body is not JSON';
		} elseif ($status >= 300) {
			$error = 'HTTP ' . $status;

			if (isset($data->message) && is_string($data->message)) {
				$error .= ': ' . substr($data->message, 0, 150);
			}
		}

		return array(
			'unavailable' => $not_json || $status >= 500 || 429 === $status,
			'status'      => $status,
			'data'        => $data,
			'error'       => $error,
			'response'    => new WP_REST_Response($data),
		);
	}

	/**
	 * The form shortcode.
	 *
	 * @param array $attributes The shortcode attributes.
	 *
	 * @return string
	 */
	public function shortcode($attributes)
	{
		$this->attributes = self::parse_attributes($attributes);

		$template_path = MCT_PATH . '/templates/form.php';
		$override_path = locate_template('mct/form.php');

		if ($override_path) {
			$template_path = $override_path;
		}

		$template_path = apply_filters('mct_template_path', $template_path);

		if (!file_exists($template_path)) {
			$this->log(sprintf('MCT template path "%s" could not be found.', $template_path));

			return null;
		}

		wp_enqueue_script('mct-app', MCT_URL . 'assets/dist/js/app.js', array(), MCT_VERSION, true);

		ob_start();

		include $template_path;

		return ob_get_clean();
	}

	/**
	 * Gets tracking data from the current request for seeding the form's
	 * hidden attribution inputs.
	 *
	 * Resolution order per field (best → last resort):
	 *  1. Current request's $_GET (direct landing on a URL with UTMs/click IDs).
	 *  2. Referrer URL's query string (user clicked through from a previous page
	 *     on which the UTMs were set).
	 *  3. For `source` specifically, fall back to:
	 *     a. Referrer-host mapping (google, bing, chatgpt, carsguide, fb, …).
	 *     b. Paid click-ID inference (gclid → google, msclkid → bing, fbclid → fb).
	 *     c. "Organic".
	 *
	 * NOTE: This PHP path is a server-side fallback. On sites with full-page
	 * caching (W3 Total Cache / WP Rocket / CloudFront), the rendered HTML —
	 * including these hidden inputs — can be reused across visitors, so the
	 * values here may be stale. The companion JS (`attribution-cookies.js`)
	 * seeds cookies from `window.location.search` on every page, then overrides
	 * the hidden inputs at DOMContentLoaded. Keep both layers in sync.
	 *
	 * @return array
	 */
	public function get_tracking_data()
	{
		// Current-request attribution (collapse arrays from bracketed query
		// params like ?utm_source[0]=google which PHP would otherwise pass
		// through as arrays and break the CRM's string columns).
		$utmSource    = self::first_scalar($_GET['utm_source'] ?? null);
		$utmCampaign  = self::first_scalar($_GET['utm_campaign'] ?? null);
		$utmTerm      = self::first_scalar($_GET['utm_term'] ?? null);
		$gclid        = self::clean_click_id($_GET['gclid'] ?? null);
		$fbclid       = self::clean_click_id($_GET['fbclid'] ?? null);
		$msclkid      = self::clean_click_id($_GET['msclkid'] ?? null);

		// Referrer fallback — covers the cross-page case where the user
		// arrived on a campaign page with UTMs, then navigated to the form
		// page (which has no UTMs in its own URL).
		$referrerUrl = null;
		if ($_SERVER['HTTP_REFERER'] ?? false) {
			$referrerUrl = $_SERVER['HTTP_REFERER'];

			$parts = parse_url($referrerUrl);
			$query = array();
			parse_str($parts['query'] ?? '', $query);

			$utmSource   = $utmSource   ?: self::first_scalar($query['utm_source'] ?? null);
			$utmCampaign = $utmCampaign ?: self::first_scalar($query['utm_campaign'] ?? null);
			$utmTerm     = $utmTerm     ?: self::first_scalar($query['utm_term'] ?? null);
			$gclid       = $gclid       ?: self::clean_click_id($query['gclid'] ?? null);
			$fbclid      = $fbclid      ?: self::clean_click_id($query['fbclid'] ?? null);
			$msclkid     = $msclkid     ?: self::clean_click_id($query['msclkid'] ?? null);
		}

		// Resolve source in priority order:
		//  1. utm_source
		//  2. referrer host mapping (organic search, AI assistants, marketplaces)
		//  3. paid click-ID fallback
		//  4. Organic
		$source = $utmSource;
		if (!$source) {
			$source = self::detect_source_from_referrer($referrerUrl);
		}
		if (!$source) {
			$source = self::infer_source_from_paid_click_ids($gclid, $msclkid, $fbclid);
		}
		if (!$source) {
			$source = 'Organic';
		}

		$data = array(
			'source'          => $source,
			'campaign'        => $utmCampaign,
			'additional_data' => $utmTerm,
			'referrer_url'    => $referrerUrl,
			'source_url'      => ($_SERVER['APP_URL'] ?? null) . ($_SERVER['REQUEST_URI'] ?? null),
			'gclid'           => $gclid,
			'fbclid'          => $fbclid,
			'msclkid'         => $msclkid,
		);

		return array_filter($data);
	}

	/**
	 * Enqueue the attribution cookie bridge on every page.
	 *
	 * The script lives in assets/dist/js/ as a plain ES5 vanilla-JS file so
	 * it doesn't depend on the Laravel Mix build. It writes mct_* cookies
	 * from window.location.search and, if a lead form is present on the
	 * page, also syncs those cookie values into the form's hidden inputs.
	 */
	public function enqueue_attribution_script()
	{
		wp_enqueue_script(
			'mct-attribution-cookies',
			MCT_URL . 'assets/dist/js/attribution-cookies.js',
			array(),
			MCT_VERSION,
			true
		);
	}

	/**
	 * Coerce a value to a single trimmed string, or null if empty.
	 *
	 * Defends against malformed query params (e.g. ?utm_source[0]=google
	 * &utm_source[1]=google produced by misconfigured ad tracking templates)
	 * which PHP parses into arrays. We take the first non-empty scalar from
	 * a recursively flattened value.
	 *
	 * @param mixed $value The raw input value.
	 * @return string|null
	 */
	private static function first_scalar($value)
	{
		if (is_array($value)) {
			$flat = array();
			array_walk_recursive($value, function ($v) use (&$flat) {
				if ($v !== null && $v !== '') {
					$flat[] = $v;
				}
			});
			$value = !empty($flat) ? $flat[0] : null;
		}

		if ($value === null) {
			return null;
		}

		$value = trim((string) $value);

		return $value === '' ? null : $value;
	}

	/**
	 * Reduce a click ID to its leading run of valid characters.
	 *
	 * gclid and fbclid are URL-safe base64 tokens and msclkid is hex, so any
	 * other character means the value was fused with more URL. Ads sometimes
	 * land with the page fragment percent-encoded into the query
	 * (?gclid=XXX%23free-valuation%3Futm_source%3Dgoogle); PHP decodes that to
	 * "XXX#free-valuation?utm_source=google" and sanitize_text_field() on the
	 * still-encoded form strips the %xx octets into "XXXfree-valuationutm_sourcegoogle".
	 * Google Ads rejects both as an unparseable gclid. Returns null when nothing
	 * valid is left.
	 *
	 * @param mixed $value The raw input value (string or bracketed array).
	 * @return string|null
	 */
	private static function clean_click_id($value)
	{
		$value = self::first_scalar($value);

		if ($value === null) {
			return null;
		}

		return preg_match('/^[A-Za-z0-9_-]+/', $value, $matches) ? $matches[0] : null;
	}

	/**
	 * Infer paid channel from auto-tagged click IDs when utm_source is missing.
	 *
	 * Priority: Google Ads (gclid) → Microsoft Ads (msclkid) → Meta (fbclid).
	 *
	 * Returns null when nothing is present so the caller can fall back to
	 * other detection strategies or the "Organic" default.
	 *
	 * @param string|null $gclid
	 * @param string|null $msclkid
	 * @param string|null $fbclid
	 * @return string|null
	 */
	private static function infer_source_from_paid_click_ids($gclid, $msclkid, $fbclid)
	{
		if ($gclid) {
			return 'google';
		}

		if ($msclkid) {
			return 'bing';
		}

		if ($fbclid) {
			return 'fb';
		}

		return null;
	}

	/**
	 * Map a referrer URL host to a normalised lead source string.
	 *
	 * Checked in priority order so that subdomain-hosted AI assistants
	 * (e.g. gemini.google.com, copilot.microsoft.com) are classified as
	 * the AI tool rather than the parent search engine.
	 *
	 * Returns null when nothing matches so the caller can fall back to
	 * its default.
	 *
	 * @param string|null $referrerUrl
	 * @return string|null
	 */
	private static function detect_source_from_referrer($referrerUrl)
	{
		if (!$referrerUrl) {
			return null;
		}

		$host = parse_url($referrerUrl, PHP_URL_HOST);
		if (!$host) {
			return null;
		}

		$host = strtolower($host);

		$rules = array(
			// AI assistants — must come BEFORE the search engines below
			// because some (e.g. gemini.google.com) live on search-engine domains.
			array('needles' => array('chatgpt.com', 'chat.openai.com', 'openai.com'), 'source' => 'chatgpt'),
			array('needles' => array('perplexity.ai'),                                'source' => 'perplexity'),
			array('needles' => array('claude.ai', 'anthropic.com'),                   'source' => 'claude'),
			array('needles' => array('gemini.google.com', 'bard.google.com'),         'source' => 'gemini'),
			array('needles' => array('copilot.microsoft.com'),                        'source' => 'copilot'),

			// Search engines (organic).
			// Use lowercase 'google' / 'bing' so the values line up with the
			// CRM dashboard's Google Ads / Microsoft Ads tiles.
			array('needles' => array('.google.', 'google.com'),         'source' => 'google'),
			array('needles' => array('.bing.com', 'bing.com'),          'source' => 'bing'),
			array('needles' => array('duckduckgo.com'),                 'source' => 'duckduckgo'),
			array('needles' => array('yahoo.com', 'search.yahoo.com'),  'source' => 'yahoo'),
			array('needles' => array('yandex.com', 'yandex.ru'),        'source' => 'yandex'),

			// Marketplaces / referrers worth keeping out of "Organic".
			array('needles' => array('carsguide.com.au'),  'source' => 'CarsGuide'),
			array('needles' => array('autotrader.com.au'), 'source' => 'Autotrader'),
			array('needles' => array('gumtree.com.au'),    'source' => 'Gumtree'),
			array('needles' => array('drive.com.au'),      'source' => 'Drive'),

			// Social referrers (organic).
			array('needles' => array('facebook.com', 'fb.com', 'm.facebook.com', 'l.facebook.com'), 'source' => 'fb'),
			array('needles' => array('instagram.com', 'l.instagram.com'),                           'source' => 'ig'),
			array('needles' => array('linkedin.com', 'lnkd.in'),                                    'source' => 'linkedin'),
			array('needles' => array('t.co', 'twitter.com', 'x.com'),                               'source' => 'twitter'),
			array('needles' => array('tiktok.com'),                                                 'source' => 'tiktok'),
			array('needles' => array('reddit.com', 'old.reddit.com'),                               'source' => 'reddit'),
			array('needles' => array('youtube.com', 'youtu.be'),                                    'source' => 'youtube'),
		);

		foreach ($rules as $rule) {
			foreach ($rule['needles'] as $needle) {
				if (strpos($host, $needle) !== false) {
					return $rule['source'];
				}
			}
		}

		return null;
	}

	/**
	 * Get an attribute value.
	 *
	 * @param string $name The attribute name.
	 * @param mixed  $default The default value if attribute doesn't exist.
	 *
	 * @return mixed
	 */
	public function attr($name, $default = null)
	{
		return isset($this->attributes[$name])
			? $this->attributes[$name]
			: $default;
	}

	/**
	 * Parse shortcode attribute values.
	 *
	 * @param array $attributes The shortcode attributes.
	 *
	 * @return array
	 */
	protected static function parse_attributes($attributes = array())
	{
		return shortcode_atts(
			array(
				'heading_text' => __('We can buy your car today!', 'mct-lead-form'),
				'intro_text'   => __('Get your free valuation by completing this quick form.', 'mct-lead-form'),
				'button_text'  => __('Get Your Free Valuation', 'mct-lead-form'),
				'input_class'  => 'form-control',
				'button_class' => 'btn btn-primary',
			),
			$attributes,
			self::SHORTCODE
		);
	}

	/**
	 * Register additional REST API endpoints.
	 */
	public function register_api_endpoints()
	{
		register_rest_route(
			static::REST_API_ROUTE_NAMESPACE,
			'leads',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array($this, 'route_create_lead'),
				'permission_callback' => '__return_true',
			)
		);

		register_rest_route(
			static::REST_API_ROUTE_NAMESPACE,
			'leads/(?P<id>\d+)',
			array(
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => array($this, 'route_update_lead'),
				'permission_callback' => '__return_true',
			)
		);
	}

	/**
	 * Short-circuit WP's REST cookie/nonce auth for this plugin's routes.
	 *
	 * Hooked at priority 5 on `rest_authentication_errors` so it runs before
	 * core's `rest_cookie_check_errors` (priority 100). Returning `true`
	 * tells WP "authentication has already succeeded" for this request, which
	 * skips the nonce check entirely.
	 *
	 * We only short-circuit when both the request is non-null (i.e. no other
	 * filter has already produced an auth error) AND the request URI targets
	 * one of our `mct/leads` routes. Everything else falls through to the
	 * default WP behaviour untouched.
	 *
	 * @param WP_Error|null|true $result Current auth result from upstream filters.
	 * @return WP_Error|null|true
	 */
	public function bypass_rest_cookie_auth_for_plugin_routes($result)
	{
		// An earlier filter already returned an explicit auth result;
		// respect it rather than overriding.
		if (!empty($result)) {
			return $result;
		}

		$uri = isset($_SERVER['REQUEST_URI']) ? (string) $_SERVER['REQUEST_URI'] : '';

		if ($uri === '') {
			return $result;
		}

		$namespace = self::REST_API_ROUTE_NAMESPACE;

		// Match both `/wp-json/{ns}/leads` and `/wp-json/{ns}/leads/{id}`,
		// as well as `?rest_route=/{ns}/leads...` for sites that don't have
		// pretty permalinks for the REST API.
		$matches_pretty_url = (bool) preg_match(
			'#/wp-json/' . preg_quote($namespace, '#') . '/leads(/\d+)?(\?|$|/)#',
			$uri
		);

		$matches_query_url = (bool) preg_match(
			'#[?&]rest_route=/' . preg_quote($namespace, '#') . '/leads(/\d+)?(&|$)#',
			$uri
		);

		if ($matches_pretty_url || $matches_query_url) {
			return true;
		}

		return $result;
	}

	/**
	 * Handle submission of lead create form.
	 *
	 * @return \WP_REST_Response|WP_Error
	 */
	public function route_create_lead()
	{
		$raw = json_decode(file_get_contents('php://input'), true);

		if (!is_array($raw)) {
			return new WP_Error('invalid_data', 'Invalid request data.', array('status' => 400));
		}

		if ($this->honeypot_tripped($raw) || $this->referrer_is_foreign()) {
			return $this->reject_request();
		}

		if (self::contains_suspicious_values($raw)) {
			return new WP_Error('invalid_input', 'Your submission contains disallowed content.', array('status' => 422));
		}

		$data = array();

		$data['full_name'] = isset($raw['full_name']) ? sanitize_text_field(substr($raw['full_name'], 0, 100)) : '';
		$data['email'] = isset($raw['email']) ? sanitize_email($raw['email']) : '';
		$data['phone_number'] = isset($raw['phone_number']) ? sanitize_text_field(substr($raw['phone_number'], 0, 20)) : '';
		$data['state'] = isset($raw['state']) && in_array($raw['state'], self::$valid_states, true) ? $raw['state'] : '';

		if (empty($data['full_name']) || !preg_match('/^[\pL\s\'\-\.]+$/u', $data['full_name'])) {
			return new WP_Error('invalid_name', 'Please enter a valid name.', array('status' => 422));
		}

		if (empty($data['email']) || !is_email($data['email'])) {
			return new WP_Error('invalid_email', 'Please enter a valid email address.', array('status' => 422));
		}

		if (empty($data['phone_number']) || !self::is_australian_phone_number($data['phone_number'])) {
			return new WP_Error('invalid_phone', 'Please enter a valid Australian phone number, e.g. 0412 345 678.', array('status' => 422));
		}

		if (empty($data['state'])) {
			return new WP_Error('invalid_state', 'Please select a valid state.', array('status' => 422));
		}

		if (!empty($raw['source_url'])) {
			$data['source_url'] = esc_url_raw(substr($raw['source_url'], 0, 500));
		}
		if (!empty($raw['referrer_url'])) {
			$data['referrer_url'] = esc_url_raw(substr($raw['referrer_url'], 0, 500));
		}
		foreach (array('gclid', 'fbclid', 'msclkid') as $click_id_field) {
			$click_id = self::clean_click_id($raw[$click_id_field] ?? null);
			if ($click_id !== null) {
				$data[$click_id_field] = substr($click_id, 0, 255);
			}
		}
		if (!empty($raw['source'])) {
			$data['source'] = sanitize_text_field(substr($raw['source'], 0, 100));
		}
		if (!empty($raw['campaign'])) {
			$data['campaign'] = sanitize_text_field(substr($raw['campaign'], 0, 255));
		}
		if (!empty($raw['additional_data'])) {
			$data['additional_data'] = sanitize_text_field(substr($raw['additional_data'], 0, 255));
		}

		$result = $this->api_request('POST', 'leads', $data);

		if ($result['unavailable']) {
			return $this->hold_step1($data, $result['error']);
		}

		return $result['response'];
	}

	/**
	 * Handle submission of lead update form.
	 *
	 * @param \WP_REST_Request $request The REST request.
	 *
	 * @return \WP_REST_Response|WP_Error
	 */
	public function route_update_lead($request)
	{
		$id = (int) $request['id'];
		$hold_id = ltrim((string) $request['id'], '0');

		$raw = json_decode(file_get_contents('php://input'), true);

		if (!is_array($raw)) {
			return new WP_Error('invalid_data', 'Invalid request data.', array('status' => 400));
		}

		if ($this->honeypot_tripped($raw) || $this->referrer_is_foreign()) {
			return $this->reject_request();
		}

		if (self::contains_suspicious_values($raw)) {
			return new WP_Error('invalid_input', 'Your submission contains disallowed content.', array('status' => 422));
		}

		$valid_transmissions = array('Automatic', 'Manual');
		$max_year = (int) current_time('Y') + 1;

		$data = array();

		if (isset($raw['vehicle_make'])) {
			$data['vehicle_make'] = sanitize_text_field(substr($raw['vehicle_make'], 0, 100));
		}
		if (isset($raw['vehicle_model'])) {
			$data['vehicle_model'] = sanitize_text_field(substr($raw['vehicle_model'], 0, 100));
		}
		if (isset($raw['vehicle_rego'])) {
			$data['vehicle_rego'] = sanitize_text_field(substr($raw['vehicle_rego'], 0, 20));
		}
		if (isset($raw['vehicle_rego_state']) && in_array($raw['vehicle_rego_state'], self::$valid_states, true)) {
			$data['vehicle_rego_state'] = $raw['vehicle_rego_state'];
		}
		if (isset($raw['vehicle_year'])) {
			$year = (int) $raw['vehicle_year'];
			if ($year >= 1900 && $year <= $max_year) {
				$data['vehicle_year'] = $year;
			}
		}
		if (isset($raw['vehicle_transmission']) && in_array($raw['vehicle_transmission'], $valid_transmissions, true)) {
			$data['vehicle_transmission'] = $raw['vehicle_transmission'];
		}
		if (isset($raw['vehicle_odometer'])) {
			$odometer = (int) $raw['vehicle_odometer'];
			if ($odometer >= 0) {
				$data['vehicle_odometer'] = $odometer;
			}
		}
		if (!empty($raw['other_notes'])) {
			$data['other_notes'] = sanitize_textarea_field(substr($raw['other_notes'], 0, 2000));
		}

		// A hold id is never forwarded to HQ.
		if (self::is_hold_id($hold_id)) {
			return $this->update_held_lead($hold_id, $data);
		}

		$result = $this->api_request('PATCH', "leads/{$id}", $data);

		if ($result['unavailable']) {
			return $this->hold_step2($id, $data, $result['error']);
		}

		return $result['response'];
	}

	/**
	 * Whether an id from the lead update route is a hold id.
	 *
	 * A hold id is 13 digits starting with 9. Real HQ lead ids are far below
	 * that, and the number stays inside JavaScript's safe integer range.
	 *
	 * @param string $id The id, without leading zeros.
	 * @return bool
	 */
	private static function is_hold_id($id)
	{
		return (bool) preg_match('/^9\d{12}$/', $id);
	}

	/**
	 * Make a hold id that is not in use: 9 followed by 12 random digits.
	 *
	 * @return string
	 */
	private static function new_hold_id()
	{
		do {
			$hold_id = '9'
				. str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT)
				. str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
		} while (false !== get_option(self::HELD_OPTION_PREFIX . $hold_id, false));

		return $hold_id;
	}

	/**
	 * Store a new held lead, before the browser is told it worked.
	 *
	 * The record is one wp_options row, written once here and after that
	 * only by the re-send run. The step 2 payload has a row of its own
	 * because the form request writes it: in one shared row, a step 2 that
	 * arrives while a re-send run is busy with the same lead would be
	 * overwritten, or would undo the run's "step 1 sent" mark.
	 *
	 * @param array|null $step1   The step 1 payload, null when HQ already has the lead.
	 * @param int|null   $lead_id The HQ lead id, when HQ already has the lead.
	 * @param array|null $step2   The step 2 payload, when there is one already.
	 * @param string     $error   Why HQ was unavailable.
	 *
	 * @return string|false The hold id, false when the record could not be stored.
	 */
	protected function create_held_lead($step1, $lead_id, $step2, $error)
	{
		try {
			$hold_id = self::new_hold_id();
		} catch (\Throwable $e) {
			return false;
		}

		$now    = time();
		$record = array(
			'hold_id'       => $hold_id,
			'created'       => $now,
			'step1'         => $step1,
			'step1_sent'    => null === $step1,
			'step1_sent_at' => null === $step1 ? $now : null,
			'lead_id'       => $lead_id,
			'attempts'      => 0,
			'last_error'    => $error,
			'failed'        => false,
		);

		// Step 2 first: a re-send run starts from the records, so it never
		// meets this record without its step 2.
		if (null !== $step2 && !$this->save_held_step2($hold_id, $step2)) {
			return false;
		}

		if (!add_option(self::HELD_OPTION_PREFIX . $hold_id, $record, '', 'no')) {
			delete_option(self::HELD_STEP2_OPTION_PREFIX . $hold_id);

			return false;
		}

		return $hold_id;
	}

	/**
	 * Store the step 2 payload of a held lead.
	 *
	 * @param string $hold_id The hold id.
	 * @param array  $data    The step 2 payload.
	 *
	 * @return bool Whether it is stored.
	 */
	protected function save_held_step2($hold_id, $data)
	{
		$name  = self::HELD_STEP2_OPTION_PREFIX . $hold_id;
		$value = array(
			'payload' => $data,
			'created' => time(),
		);

		if (false === get_option($name, false)) {
			return (bool) add_option($name, $value, '', 'no');
		}

		// update_option() also returns false when the value has not changed.
		return update_option($name, $value) || get_option($name, false) === $value;
	}

	/**
	 * Hold step 1 because HQ is unavailable.
	 *
	 * The browser gets the same shape HQ answers with, so the form moves on
	 * to step 2 with the hold id in place of the lead id.
	 *
	 * @param array  $data  The step 1 payload.
	 * @param string $error Why HQ was unavailable.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	protected function hold_step1($data, $error)
	{
		$hold_id = $this->create_held_lead($data, null, null, $error);

		if (false === $hold_id) {
			return $this->hold_failed('step 1', $error);
		}

		$this->log(sprintf('Held lead %s: step 1 stored, HQ unavailable (%s).', $hold_id, $error), 'success');

		return self::held_response($hold_id);
	}

	/**
	 * Hold step 2 of a lead HQ already has, because HQ is unavailable.
	 *
	 * @param int    $lead_id The HQ lead id.
	 * @param array  $data    The step 2 payload.
	 * @param string $error   Why HQ was unavailable.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	protected function hold_step2($lead_id, $data, $error)
	{
		// No step 2 fields, so nothing to send later. The back button
		// re-posts the step 1 form to this route, and re-sending that empty
		// update after the real step 2 would blank the vehicle in HQ.
		if (empty($data)) {
			return self::held_response($lead_id);
		}

		$hold_id = $this->create_held_lead(null, $lead_id, $data, $error);

		if (false === $hold_id) {
			return $this->hold_failed('step 2 of HQ lead ' . $lead_id, $error);
		}

		$this->log(sprintf('Held lead %s: step 2 stored for HQ lead %d, HQ unavailable (%s).', $hold_id, $lead_id, $error), 'success');

		return self::held_response($lead_id);
	}

	/**
	 * Handle step 2 of a lead whose step 1 was held.
	 *
	 * @param string $hold_id The hold id the browser was given at step 1.
	 * @param array  $data    The step 2 payload.
	 *
	 * @return WP_REST_Response|WP_Error
	 */
	protected function update_held_lead($hold_id, $data)
	{
		$record = get_option(self::HELD_OPTION_PREFIX . $hold_id, false);

		if (!is_array($record)) {
			$this->log(sprintf('Step 2 received for held lead %s, which is not stored.', $hold_id));

			return new WP_Error('held_lead_not_found', 'The lead could not be found.', array('status' => 404));
		}

		// No step 2 fields (the back button re-posts the step 1 form to this
		// route): nothing to keep, and the real step 2 is still to come.
		if (empty($data)) {
			return self::held_response($hold_id);
		}

		$waiting = false !== get_option(self::HELD_STEP2_OPTION_PREFIX . $hold_id, false);
		$error   = 'step 1 not re-sent yet';

		if (!empty($record['failed'])) {
			$error = 'the held lead is marked as failed';
		} elseif ($waiting) {
			$error = 'an earlier step 2 is still waiting';
		}

		// Step 1 has been re-sent since, so HQ can take step 2 now. Not when
		// an earlier step 2 still waits: the run sends that one in order.
		if (!$waiting && empty($record['failed']) && !empty($record['step1_sent']) && !empty($record['lead_id'])) {
			$result = $this->api_request('PATCH', 'leads/' . (int) $record['lead_id'], $data);

			if (!$result['unavailable']) {
				return $result['response'];
			}

			$error = $result['error'];
		}

		if (!$this->save_held_step2($hold_id, $data)) {
			return $this->hold_failed('step 2 of held lead ' . $hold_id, $error);
		}

		$this->log(sprintf('Held lead %s: step 2 stored (%s).', $hold_id, $error), 'success');

		return self::held_response($hold_id);
	}

	/**
	 * The answer for a held submission, in the shape of HQ's own answer.
	 *
	 * @param string|int $id The id the browser goes on with.
	 *
	 * @return WP_REST_Response
	 */
	private static function held_response($id)
	{
		return new WP_REST_Response(
			array(
				'data' => array('id' => (int) $id),
				'held' => true,
			)
		);
	}

	/**
	 * The answer when HQ is unavailable and the submission could not be
	 * stored either: an error, so the form does not move on.
	 *
	 * @param string $what  What could not be stored.
	 * @param string $error Why HQ was unavailable.
	 *
	 * @return WP_Error
	 */
	protected function hold_failed($what, $error)
	{
		$this->log(sprintf('HQ unavailable (%s) and %s could not be stored. Nothing was held.', $error, $what));

		return new WP_Error('hq_unavailable', 'The service is unavailable.', array('status' => 503));
	}

	/**
	 * Add the 5 minute WP-Cron schedule.
	 *
	 * @param array $schedules The WP-Cron schedules.
	 *
	 * @return array
	 */
	public function add_resend_schedule($schedules)
	{
		$schedules[self::RESEND_SCHEDULE] = array(
			'interval' => 300,
			'display'  => __('Every 5 minutes (MCT Lead Form)', 'mct-lead-form'),
		);

		return $schedules;
	}

	/**
	 * Schedule the re-send event if it is not scheduled.
	 */
	public function schedule_resend()
	{
		if (!wp_next_scheduled(self::RESEND_HOOK)) {
			wp_schedule_event(time() + 300, self::RESEND_SCHEDULE, self::RESEND_HOOK);
		}
	}

	/**
	 * Get the held leads, oldest first.
	 *
	 * @return array[] The records. They hold personal data.
	 */
	public function get_held_leads()
	{
		global $wpdb;

		$names = $wpdb->get_col(
			$wpdb->prepare(
				"SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s ORDER BY option_id ASC",
				$wpdb->esc_like(self::HELD_OPTION_PREFIX) . '%'
			)
		);

		$records = array();

		foreach ($names as $name) {
			if (!self::is_hold_id(substr($name, strlen(self::HELD_OPTION_PREFIX)))) {
				continue;
			}

			$record = get_option($name, false);

			if (is_array($record) && isset($record['hold_id'])) {
				$records[] = $record;
			}
		}

		return $records;
	}

	/**
	 * Where a held lead is up to.
	 *
	 * @param array $record The held lead.
	 *
	 * @return string failed, step1_waiting, step2_waiting or step2_not_received.
	 */
	public function held_lead_state($record)
	{
		if (!empty($record['failed'])) {
			return 'failed';
		}

		if (empty($record['step1_sent'])) {
			return 'step1_waiting';
		}

		return false !== get_option(self::HELD_STEP2_OPTION_PREFIX . $record['hold_id'], false)
			? 'step2_waiting'
			: 'step2_not_received';
	}

	/**
	 * Re-send the held leads to HQ, oldest first.
	 *
	 * Runs from WP-Cron every 5 minutes and from WP-CLI. The run stops at
	 * the first lead HQ is still unavailable for, so HQ is not hammered.
	 *
	 * @param int  $time_limit   Start no new record after this many seconds, 0 for no limit.
	 * @param bool $retry_failed Also retry the records marked as failed.
	 *
	 * @return array Counts for the run (step1_sent, step2_sent, failed, removed) and stopped, the reason the run ended early.
	 */
	public function resend_held_leads($time_limit = self::RESEND_RUN_SECONDS, $retry_failed = false)
	{
		$summary = array(
			'step1_sent' => 0,
			'step2_sent' => 0,
			'failed'     => 0,
			'removed'    => 0,
			'stopped'    => '',
		);

		if (false !== get_transient(self::RESEND_LOCK)) {
			$summary['stopped'] = 'another run is in progress';

			return $summary;
		}

		set_transient(self::RESEND_LOCK, time(), self::RESEND_LOCK_SECONDS);

		$started = time();

		try {
			foreach ($this->get_held_leads() as $record) {
				if (!empty($record['failed'])) {
					if (!$retry_failed) {
						continue;
					}

					$record['failed']  = false;
					$record['retried'] = time();
				}

				if ($time_limit > 0 && time() - $started >= $time_limit) {
					$summary['stopped'] = 'time limit reached';
					break;
				}

				set_transient(self::RESEND_LOCK, time(), self::RESEND_LOCK_SECONDS);

				$summary['stopped'] = $this->resend_held_lead($record, $summary);

				if ('' !== $summary['stopped']) {
					break;
				}
			}
		} finally {
			delete_transient(self::RESEND_LOCK);
		}

		return $summary;
	}

	/**
	 * Re-send one held lead: step 1 if HQ does not have it yet, then step 2
	 * if there is one. Each part is marked the moment HQ accepts it, so it
	 * is never sent twice.
	 *
	 * @param array $record  The held lead.
	 * @param array $summary The counts for the run, updated in place.
	 *
	 * @return string Empty to go on with the next lead, or the reason to stop the run.
	 */
	protected function resend_held_lead($record, &$summary)
	{
		$hold_id    = $record['hold_id'];
		$step2_name = self::HELD_STEP2_OPTION_PREFIX . $hold_id;
		$held_since = isset($record['retried']) ? $record['retried'] : $record['created'];
		$gave_up    = time() - $held_since > self::HELD_GIVE_UP_SECONDS;

		if (empty($record['step1_sent'])) {
			if ($gave_up) {
				return $this->fail_held_lead($record, 'Step 1 not sent: gave up after 7 days', $summary);
			}

			$result = $this->api_request('POST', 'leads', $record['step1']);

			$record['attempts']++;

			if ($result['unavailable']) {
				return $this->keep_held_lead($record, $result['error']);
			}

			$lead_id = isset($result['data']->data->id) ? (int) $result['data']->data->id : 0;

			if ($result['status'] >= 300 || $lead_id < 1) {
				return $this->fail_held_lead($record, 'Step 1 refused by HQ: ' . ($result['error'] ?: 'HTTP ' . $result['status'] . ' without a lead id'), $summary);
			}

			$record['lead_id']       = $lead_id;
			$record['step1_sent']    = true;
			$record['step1_sent_at'] = time();
			$record['last_error']    = '';

			$this->log(sprintf('Re-sent held lead %s: step 1 accepted, HQ lead %d.', $hold_id, $lead_id), 'success');

			$summary['step1_sent']++;

			if (!$this->save_held_lead($record)) {
				$this->log(sprintf('Held lead %s: step 1 was accepted as HQ lead %d but the record could not be updated. Run stopped.', $hold_id, $lead_id));

				return 'a held record could not be updated';
			}
		}

		$step2 = get_option($step2_name, false);

		if (!is_array($step2)) {
			// The visitor has not sent step 2 (yet). Keep the record for a
			// day so a late step 2 still finds the HQ lead id.
			if (time() - $record['step1_sent_at'] > self::HELD_STEP2_WAIT_SECONDS) {
				delete_option(self::HELD_OPTION_PREFIX . $hold_id);

				$this->log(sprintf('Removed held lead %s: HQ lead %d, no step 2 arrived within 24 hours.', $hold_id, $record['lead_id']), 'success');

				$summary['removed']++;
			}

			return '';
		}

		if ($gave_up) {
			return $this->fail_held_lead($record, 'Step 2 not sent: gave up after 7 days', $summary);
		}

		$result = $this->api_request('PATCH', 'leads/' . (int) $record['lead_id'], $step2['payload']);

		$record['attempts']++;

		if ($result['unavailable']) {
			return $this->keep_held_lead($record, $result['error']);
		}

		if ($result['status'] >= 300) {
			return $this->fail_held_lead($record, 'Step 2 refused by HQ: ' . $result['error'], $summary);
		}

		delete_option($step2_name);
		delete_option(self::HELD_OPTION_PREFIX . $hold_id);

		$this->log(sprintf('Re-sent held lead %s: step 2 accepted for HQ lead %d, record removed.', $hold_id, $record['lead_id']), 'success');

		$summary['step2_sent']++;

		return '';
	}

	/**
	 * Keep a held lead for the next run because HQ is still unavailable.
	 *
	 * @param array  $record The held lead.
	 * @param string $error  Why HQ was unavailable.
	 *
	 * @return string The reason to stop the run.
	 */
	protected function keep_held_lead($record, $error)
	{
		$record['last_error'] = $error;

		$this->save_held_lead($record);

		$this->log(sprintf('Held lead %s: HQ still unavailable (%s), attempt %d. Run stopped.', $record['hold_id'], $error, $record['attempts']));

		return 'HQ is still unavailable';
	}

	/**
	 * Mark a held lead as failed. It is kept, and no run sends it again
	 * unless it is asked to retry the failed records.
	 *
	 * @param array  $record  The held lead.
	 * @param string $error   Why it failed.
	 * @param array  $summary The counts for the run, updated in place.
	 *
	 * @return string Empty: the run goes on with the next lead.
	 */
	protected function fail_held_lead($record, $error, &$summary)
	{
		$record['failed']     = true;
		$record['last_error'] = $error;

		$this->save_held_lead($record);

		$this->log(sprintf('Held lead %s marked as failed and kept: %s.', $record['hold_id'], $error));

		$summary['failed']++;

		return '';
	}

	/**
	 * Save a held lead after a re-send attempt.
	 *
	 * @param array $record The held lead.
	 *
	 * @return bool Whether it is stored.
	 */
	protected function save_held_lead($record)
	{
		$name = self::HELD_OPTION_PREFIX . $record['hold_id'];

		// update_option() also returns false when the value has not changed.
		return update_option($name, $record) || get_option($name, false) === $record;
	}

	/**
	 * Check if a string value contains SQL injection patterns.
	 *
	 * @param string $value The value to check.
	 *
	 * @return bool
	 */
	private static function is_suspicious($value)
	{
		if (!is_string($value)) {
			return false;
		}

		$normalized = preg_replace('/\s+/', ' ', $value);

		foreach (self::$sql_injection_patterns as $pattern) {
			if (preg_match($pattern, $normalized)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Check if any values in an array contain SQL injection patterns.
	 *
	 * @param array $data The data to check.
	 *
	 * @return bool
	 */
	private static function contains_suspicious_values($data)
	{
		foreach ($data as $value) {
			if (is_string($value) && self::is_suspicious($value)) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Detect a tripped honeypot.
	 *
	 * The form template renders a visually-hidden `website` input that real
	 * users (and screen readers) never interact with. Bots that auto-fill
	 * every input populate it, which lets us drop the submission server-side
	 * without ever forwarding it to the CRM.
	 *
	 * Side effect: logs the attempt so volume can be monitored.
	 *
	 * @param array $raw Raw decoded request body.
	 * @return bool
	 */
	protected function honeypot_tripped($raw)
	{
		if (empty($raw['website'])) {
			return false;
		}

		$this->log(
			sprintf(
				'Honeypot tripped — ip: %s, value: %s, ua: %s',
				self::client_ip(),
				is_string($raw['website']) ? substr($raw['website'], 0, 100) : gettype($raw['website']),
				isset($_SERVER['HTTP_USER_AGENT']) ? substr($_SERVER['HTTP_USER_AGENT'], 0, 200) : 'unknown'
			),
			'success'
		);

		return true;
	}

	/**
	 * Detect a lead request whose Referer names another site.
	 *
	 * The form's own fetch() always sends the page it runs on as the Referer,
	 * so a Referer from any other host means the request was not made by a
	 * page on this site. The CarBuyersAus bot of Sep/Oct 2026 forced
	 * "Referer: https://www.bing.com/" on every request, including these
	 * API calls. A missing Referer is allowed because privacy tools strip it.
	 * The www prefix is ignored so apex and www hosts match each other.
	 *
	 * Side effect: logs the attempt so volume can be monitored.
	 *
	 * @return bool
	 */
	protected function referrer_is_foreign()
	{
		$referrer = isset($_SERVER['HTTP_REFERER']) ? trim((string) $_SERVER['HTTP_REFERER']) : '';

		if ($referrer === '') {
			return false;
		}

		$site_hosts = array(
			self::bare_host(wp_parse_url(home_url(), PHP_URL_HOST)),
			self::bare_host(wp_parse_url(site_url(), PHP_URL_HOST)),
		);

		if (in_array(self::bare_host(wp_parse_url($referrer, PHP_URL_HOST)), $site_hosts, true)) {
			return false;
		}

		$this->log(
			sprintf(
				'Foreign referrer dropped: ip: %s, referrer: %s, ua: %s',
				self::client_ip(),
				substr($referrer, 0, 200),
				isset($_SERVER['HTTP_USER_AGENT']) ? substr($_SERVER['HTTP_USER_AGENT'], 0, 200) : 'unknown'
			),
			'success'
		);

		return true;
	}

	/**
	 * Lowercase a host name and drop a leading "www.".
	 *
	 * @param string|null|false $host The host from wp_parse_url().
	 * @return string Empty string when there is no host.
	 */
	private static function bare_host($host)
	{
		$host = strtolower((string) $host);

		return strpos($host, 'www.') === 0 ? substr($host, 4) : $host;
	}

	/**
	 * Check that a phone number is a plausible Australian number.
	 *
	 * Spaces, hyphens, dots and brackets are ignored. Accepted:
	 *  - 02/03/04/07/08 numbers with 8 digits after the code,
	 *    e.g. 0412 345 678 or (02) 9876 5432.
	 *  - The same with +61, 61 or 0061 in front, with or without the 0,
	 *    e.g. +61 412 345 678 or +61 (0)412 345 678.
	 *  - The same with the leading 0 missing, e.g. 412 345 678. People type
	 *    mobiles this way and some of those leads became purchases.
	 *  - 1300/1800 numbers and 13 numbers.
	 *
	 * Tested against a year of real CarBuyersAus and BuyYourCar leads: none
	 * that became a purchase would have been rejected. The ones that are
	 * rejected are mostly mobiles with a digit missing or extra, which the
	 * buying team could not call anyway. Overseas numbers, as used by the
	 * Sep/Oct 2026 bot, are rejected.
	 *
	 * @param string $phone The phone number as typed.
	 * @return bool
	 */
	private static function is_australian_phone_number($phone)
	{
		$digits = preg_replace('/[\s\-\.\(\)]+/', '', (string) $phone);

		return (bool) preg_match('/^(?:(?:\+|00)?610?|0)?[2-478]\d{8}$/', $digits)
			|| (bool) preg_match('/^1[38]00\d{6}$/', $digits)
			|| (bool) preg_match('/^13\d{4}$/', $digits);
	}

	/**
	 * The visitor's IP address, preferring the one Cloudflare passes on.
	 *
	 * @return string
	 */
	private static function client_ip()
	{
		if (isset($_SERVER['HTTP_CF_CONNECTING_IP'])) {
			return $_SERVER['HTTP_CF_CONNECTING_IP'];
		}

		return isset($_SERVER['REMOTE_ADDR']) ? $_SERVER['REMOTE_ADDR'] : 'unknown';
	}

	/**
	 * Reject a request the bot checks have caught.
	 *
	 * A real error (not a fake success) so the form script stops at the
	 * current step and pushes nothing to the dataLayer: GA4 and the ad
	 * platforms then never count the attempt as a form submission. Up to
	 * 1.6.3 the honeypot returned a fake 200 to avoid tipping bots off, but
	 * that let every caught attempt register as a step 1 submission in
	 * analytics, and the bots that matter adapt either way. The message is
	 * deliberately vague; the reason is in the plugin log.
	 *
	 * @return WP_Error
	 */
	protected function reject_request()
	{
		return new WP_Error('request_rejected', 'Your submission could not be processed.', array('status' => 403));
	}

	/**
	 * Fires when nonce verification fails.
	 *
	 * @since 4.4.0
	 *
	 * @param string     $nonce  The invalid nonce.
	 * @param string|int $action The nonce action.
	 * @param WP_User    $user   The current user object.
	 * @param string     $token  The user's session token.
	 */
	public function log_nonce_failed($nonce, $action, $user, $token)
	{
		// only log if wp_rest and request url has mct/leads
		if ('wp_rest' === $action && strpos($_SERVER['REQUEST_URI'], '/mct/leads') !== false) {
			$data = json_decode(file_get_contents('php://input'), true);

			$this->log(print_r(array('Error [403]: Cookie check failed (rest_cookie_invalid_nonce).', $data), 1));

			// Email administrator
			$name = get_bloginfo('name');
			$link = get_bloginfo('url');
			$admin_email = get_bloginfo('admin_email');

			$find = 'http://';
			$replace = '';
			$domain = str_replace($find, $replace, $link);

			$to = $admin_email ?? 'tech@pvtl.io';
			$subject = 'Leads Form submission failed by ' . sanitize_text_field($data['full_name'] ?? 'Unknown');
			$body = '<h3>Failed lead form submission</h3>';
			foreach ($data as $key => $value) {
				if (is_string($value)) {
					$body .= '<p><strong>' . esc_html(ucfirst($key)) . '</strong>: ' . esc_html($value) . '</p>';
				}
			}
			$body .= '<p><i>Error [403]: Cookie check failed (rest_cookie_invalid_nonce).</i></p>';
			$headers = array(
				'Content-Type: text/html; charset=UTF-8',
				'From: ' . $name . ' <noreply@' . $domain . '>',
				'Reply-To: ' . $name . ' <noreply@' . $domain . '>'
			);
			// send email
			wp_mail($to, $subject, $body, $headers);
		}
	}

	/**
	 * Log Submissions
	 */
	public function log($message, $type = 'error')
	{
		$message = "\n" . date('[d-M-Y H:i:s T]') . " " . $message;
		$log_file = ('error' === $type) ? getcwd() . static::FAILED_SUBMISSIONS_LOG : getcwd() . static::SUCCESS_SUBMISSIONS_LOG;

		// WP-Cron and WP-CLI do not run from the web root, so the path above
		// does not exist for the re-send run. Use the same folder through
		// wp-content (web/app) then.
		if (!is_dir(dirname($log_file)) && defined('WP_CONTENT_DIR')) {
			$log_file = WP_CONTENT_DIR . '/mct-lead-form-logs/' . basename($log_file);
		}

		// log error
		error_log($message, 3, $log_file);
	}
}
