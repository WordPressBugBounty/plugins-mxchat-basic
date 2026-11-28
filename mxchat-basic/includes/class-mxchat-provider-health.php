<?php
/**
 * MxChat Provider Health: tells the owner when an AI provider rejects the API
 * key saved in MxChat, or refuses requests because the account has no credit
 * (plan 9fcfb4).
 *
 * Until now only a dead model raised a notice (MxChat_Model_Liveness). A
 * revoked key or an empty balance showed visitors a generic error, and the
 * owner heard about it when someone complained.
 *
 * HOW IT SEES FAILURES. The chat pipeline hands the answers it already has to
 * observe(): no extra request is ever made. The recording points are the one
 * wrapper every non-streamed chat request goes through (plain replies, the AI
 * Tools loop, OpenAI web search and the fallback of every failed stream), the
 * query and index embedding calls, the Pinecone query, and the in-chat image
 * calls. A streamed reply that worked is reported through stream_sent() and
 * stream_answered().
 *
 * WHAT COUNTS. classify() is a pure function of provider, HTTP status and
 * error body. It says 'key' or 'credit' only for answers a provider documents
 * as such, matched on the error code, the error type or the START of the
 * provider's message, so text a visitor typed and a provider echoed back can
 * never raise the notice. Everything else stays quiet: rate limits, missing
 * models, regions, content filters, overload, timeouts, a firewall's own page,
 * a wrong custom address. When in doubt it says nothing; a false alarm teaches
 * owners to ignore the notice.
 *
 * ONLY THE SAVED KEY. A request counts only when it carried the very key saved
 * on the screen the notice sends the owner to. A key swapped in by other code,
 * or a request still running with the key that was just replaced, neither
 * raises nor clears anything.
 *
 * WHAT IS STORED. One option, written only while there is something to say:
 * provider, kind, first and last time, a count, and a mark. The mark is a
 * short keyed fingerprint (HMAC with the site's own salt, cut to 12
 * characters) that cannot be turned back into the key; it only answers "has
 * the key been changed since?" however it was changed, including the Pinecone
 * autosave, which writes the database directly and fires no option hook. Never
 * stored: the key, the provider's message, anything about a visitor.
 *
 * COST. A healthy chat turn does no database work: without a stored problem
 * observe() returns after reading the status code. While there is one, a
 * failure is written at most once per provider per WRITE_INTERVAL, and the
 * first success writes once to clear it.
 */

if (!defined('ABSPATH')) {
    exit;
}

class MxChat_Provider_Health {

    const OPTION          = 'mxchat_provider_health';
    const DISMISS_ACTION  = 'mxchat_dismiss_provider_health';
    const WRITE_INTERVAL  = 300;        // seconds between two failure writes for one provider
    const DISMISS_SECONDS = 86400;      // a dismissed notice returns on a failure after this long
    const UNUSED_SECONDS  = 86400;      // a provider no setting uses any more stops showing after this long
    const STALE_SECONDS   = 2592000;    // nothing failed for 30 days: stop showing it
    const MAX_BODY        = 65536;

    /** Where each provider's key lives in mxchat_options. Pinecone has its own option. */
    private static $key_fields = array(
        'openai'     => 'api_key',
        'claude'     => 'claude_api_key',
        'gemini'     => 'gemini_api_key',
        'xai'        => 'xai_api_key',
        'deepseek'   => 'deepseek_api_key',
        'openrouter' => 'openrouter_api_key',
        'voyage'     => 'voyage_api_key',
        'custom'     => 'custom_provider_api_key',
        'pinecone'   => 'mxchat_pinecone_api_key',
    );

    /** The streamed request in flight, remembered only while a problem is stored. */
    private static $stream = null;

    public static function init() {
        add_filter('site_status_tests', array(__CLASS__, 'add_site_health_test'));

        if (is_admin()) {
            add_action('admin_notices', array(__CLASS__, 'render_notice'));
            add_action('admin_post_' . self::DISMISS_ACTION, array(__CLASS__, 'handle_dismiss'));
        }
    }

    /* ---------------------------------------------------------------------
     * Classification (pure)
     * ------------------------------------------------------------------ */

    /**
     * Does this answer say the key was rejected, or that the account cannot pay?
     *
     * @param string $provider openai, claude, gemini, xai, deepseek, openrouter,
     *                         voyage, pinecone or custom.
     * @param int    $status   HTTP status.
     * @param string $body     Raw response body.
     * @return string 'key', 'credit' or '' (neither, or not certain).
     */
    public static function classify($provider, $status, $body) {
        $status = (int) $status;
        if (!in_array($status, array(400, 401, 402, 403, 429), true)) {
            return '';
        }
        $body = trim(substr((string) $body, 0, self::MAX_BODY));
        if ($body === '' || $body[0] === '<') {
            return ''; // no answer, or a web page: a firewall, a proxy, a wrong address
        }
        $e = self::error_facts($body);
        if ($e === null) {
            // Not JSON. Pinecone answers a bad key with the plain words "Invalid API Key".
            return ($provider === 'pinecone' && $status === 401 && preg_match('/^invalid api key[.!]?$/i', $body)) ? 'key' : '';
        }

        switch ($provider) {
            case 'openai':
                return self::classify_openai($status, $e);
            case 'claude':
                return self::classify_claude($status, $e);
            case 'gemini':
                return self::classify_gemini($status, $e);
            case 'xai':
                return self::classify_xai($status, $e);
            case 'deepseek':
                if ($status === 401 && ($e['type'] === 'authentication_error' || self::starts($e['message'], 'authentication fails'))) {
                    return 'key';
                }
                return ($status === 402 && $e['message'] !== '') ? 'credit' : '';
            case 'openrouter':
                return self::classify_openrouter($status, $e);
            case 'voyage':
                // 403 is a blocked address, and the 429 that asks for a payment
                // method is a rate limit; neither counts.
                if ($e['message'] === '') {
                    return '';
                }
                return ($status === 401) ? 'key' : (($status === 402) ? 'credit' : '');
            case 'pinecone':
                return self::classify_pinecone($status, $e);
            case 'custom':
                return self::classify_custom($status, $e);
        }
        return '';
    }

    private static function classify_openai($status, $e) {
        if (in_array($e['code'], array('rate_limit_exceeded', 'slow_down'), true)) {
            return '';
        }
        $credit = array(
            'insufficient_quota',
            'credit_balance_exhausted',
            'organization_spend_limit_exceeded',
            'project_spend_limit_exceeded',
            'organization_usage_limit_exceeded',
            'billing_hard_limit_reached',
            'billing_not_active',
        );
        // OpenAI: check error.code; error.type can still be insufficient_quota.
        if (in_array($e['code'], $credit, true) || $e['type'] === 'insufficient_quota' || $e['type'] === 'billing_not_active') {
            return 'credit';
        }
        if ($status !== 401 && $status !== 403) {
            return '';
        }
        if (in_array($e['code'], array('invalid_api_key', 'account_deactivated', 'access_terminated'), true)) {
            return 'key';
        }
        if ($status === 401 && (self::starts($e['message'], 'incorrect api key provided') || self::starts($e['message'], 'you must be a member of an organization'))) {
            return 'key';
        }
        return ''; // missing scopes, address allowlist, region, gated model
    }

    private static function classify_claude($status, $e) {
        if ($status === 401) {
            // A CORS refusal is also a 401 authentication_error and not a key problem.
            return ($e['type'] === 'authentication_error' && !self::starts($e['message'], 'cors requests are not allowed')) ? 'key' : '';
        }
        if ($status === 402) {
            return ($e['type'] === 'billing_error') ? 'credit' : '';
        }
        if ($status === 400) {
            if (self::starts($e['message'], 'your credit balance is too low')
                || self::starts($e['message'], 'you have reached your specified api usage limits')
                || self::starts($e['message'], 'you have reached your specified workspace api usage limits')) {
                return 'credit';
            }
        }
        if ($status === 400 || $status === 403) {
            return self::starts($e['message'], 'this organization has been disabled') ? 'key' : '';
        }
        // The monthly spend cap shares 429 rate_limit_error with ordinary rate limits.
        if ($status === 429 && ($e['detail'] === 'enforced_spend_limit_reached' || self::starts($e['message'], 'you have reached your api usage limits'))) {
            return 'credit';
        }
        return '';
    }

    private static function classify_gemini($status, $e) {
        if ($status === 402) {
            return ($e['message'] !== '') ? 'credit' : ''; // documented: the Prepay balance is depleted
        }
        if ($status === 429) {
            // "You exceeded your current quota, please check your plan and billing
            // details" is Google's ordinary per-minute and per-day limit text.
            return (self::has($e['message'], 'prepayment credits are depleted')
                || self::has($e['message'], 'prepay credit balance is depleted')
                || self::has($e['message'], 'monthly spending cap')) ? 'credit' : '';
        }
        if (in_array('API_KEY_INVALID', $e['reasons'], true) || in_array('CONSUMER_SUSPENDED', $e['reasons'], true)) {
            return 'key';
        }
        if (in_array('BILLING_DISABLED', $e['reasons'], true)) {
            return 'credit';
        }
        if (self::starts($e['message'], 'api key not valid')
            || self::starts($e['message'], 'api key expired')
            || self::starts($e['message'], 'api key not found')
            || ($status === 401 && $e['code'] === 'authentication')) {
            return 'key';
        }
        if ($status === 403) {
            if (self::starts($e['message'], 'your api key was reported as leaked')) {
                return 'key';
            }
            if (self::has($e['message'], 'outstanding balance')) {
                return 'credit';
            }
        }
        return '';
    }

    private static function classify_xai($status, $e) {
        if (($status === 400 || $status === 401) && self::starts($e['message'], 'incorrect api key provided')) {
            return 'key';
        }
        if ($status === 401) {
            return preg_match('/\b(api[ -]?key|token|credentials?|unauthenticated)\b/', $e['message'] . ' ' . $e['code']) ? 'key' : '';
        }
        if ($status === 402) {
            return ($e['message'] !== '') ? 'credit' : '';
        }
        if ($status === 403 || $status === 429) {
            if (self::has($e['code'], 'spending-limit')
                || self::has($e['message'], 'used all available credits')
                || self::has($e['message'], 'monthly spending limit')
                || self::has($e['message'], 'run out of credits')
                || self::has($e['message'], 'have any credits')) {
                return 'credit';
            }
            if ($status === 403 && preg_match('/\bapi key is (currently )?(blocked|disabled)\b/', $e['message'])) {
                return 'key';
            }
        }
        return ''; // usage guidelines, access lists, rate limits
    }

    private static function classify_openrouter($status, $e) {
        if ($e['upstream'] || self::starts($e['message'], 'provider returned error')) {
            return ''; // the model's own provider refused, not OpenRouter
        }
        if ($status === 401) {
            return ($e['code'] === '401' && $e['message'] !== '') ? 'key' : '';
        }
        if ($status === 402) {
            if ($e['limit'] === 'openrouter_in_flight_budget' || $e['reason'] === 'in_flight_budget_exhausted') {
                return ''; // passes by itself once running requests finish
            }
            return ($e['message'] !== '') ? 'credit' : '';
        }
        if ($status === 403) {
            $limits = array('openrouter_key_limit', 'openrouter_workspace_budget', 'openrouter_guardrail_budget');
            return (in_array($e['limit'], $limits, true) || self::starts($e['message'], 'key limit exceeded')) ? 'credit' : '';
        }
        return '';
    }

    private static function classify_pinecone($status, $e) {
        if ($status === 401) {
            return ($e['code'] === 'unauthenticated' || self::has($e['message'], 'api key')) ? 'key' : '';
        }
        if ($status === 402) {
            return ($e['message'] !== '' || $e['code'] !== '') ? 'credit' : '';
        }
        // A monthly plan limit; the per-second limits use the same 429.
        if ($status === 403 || $status === 429) {
            return self::has($e['message'], 'limit for the current month') ? 'credit' : '';
        }
        return '';
    }

    /**
     * An OpenAI-compatible server MxChat knows nothing about. Only words that
     * can mean nothing else count: a wrong address also answers 401, 403 and 404.
     */
    private static function classify_custom($status, $e) {
        if ($status === 401) {
            // Azure: "invalid subscription key or wrong API endpoint". A gateway that
            // passes on its own provider's refusal names that provider's exception.
            if (self::has($e['message'], 'endpoint') || self::has($e['message'], 'exception')) {
                return '';
            }
            $codes = array('invalid_api_key', 'expired_key', 'token_not_found_in_db', 'authentication_error');
            if (in_array($e['code'], $codes, true) || in_array($e['type'], $codes, true)) {
                return 'key';
            }
            return (preg_match('/\b(incorrect|invalid|expired|revoked)\b[^.]{0,20}\bapi[ _-]?key\b/', $e['message'])
                || preg_match('/\bapi[ _-]?key\b[^.]{0,30}\b(invalid|incorrect|not valid|expired|revoked|deactivated|disabled)\b/', $e['message'])) ? 'key' : '';
        }
        if ($status === 400 && self::starts($e['message'], 'incorrect api key provided')) {
            return 'key';
        }
        if ($status === 402) {
            return preg_match('/insufficient|credit|balance|quota|billing|payment/', $e['message'] . ' ' . $e['code'] . ' ' . $e['type']) ? 'credit' : '';
        }
        // insufficient_quota is left out on purpose: some compatible services use it
        // for per-minute limits.
        $credit = array('billing_hard_limit_reached', 'billing_not_active', 'credit_balance_exhausted', 'organization_spend_limit_exceeded', 'project_spend_limit_exceeded', 'budget_exceeded', 'insufficient_balance');
        if (in_array($e['code'], $credit, true) || in_array($e['type'], $credit, true)) {
            return 'credit';
        }
        return '';
    }

    /**
     * The fields classify() reads, from any provider's error JSON. Text fields
     * are lower case. Null when the body is not a JSON object.
     */
    private static function error_facts($body) {
        $data = json_decode($body, true);
        if (!is_array($data)) {
            return null;
        }
        if (isset($data[0]) && is_array($data[0])) {
            $data = $data[0]; // Google's OpenAI-compatible endpoint wraps the error in a list
        }
        $err = isset($data['error']) ? $data['error'] : null;
        $src = is_array($err) ? $err : $data;

        // OpenAI, Anthropic, Google, DeepSeek, OpenRouter, Pinecone: error.message.
        // xAI: error is the text itself. Voyage: detail.
        $message = '';
        if (is_array($err)) {
            $message = self::text($err, 'message');
        } elseif (is_scalar($err)) {
            $message = strtolower((string) $err);
        }
        if ($message === '') {
            $message = self::text($data, 'message');
        }
        if ($message === '') {
            $message = self::text($data, 'detail');
        }

        $facts = array(
            'code'     => self::text($src, 'code'),
            'type'     => is_array($err) ? self::text($err, 'type') : '',
            'message'  => trim($message),
            'detail'   => '',
            'reasons'  => array(),
            'limit'    => '',
            'reason'   => '',
            'upstream' => false,
        );
        if (is_array($err) && isset($err['details']) && is_array($err['details'])) {
            $facts['detail'] = self::text($err['details'], 'error_code'); // Anthropic
            foreach ($err['details'] as $item) {                          // Google
                if (is_array($item) && isset($item['reason']) && is_string($item['reason'])) {
                    $facts['reasons'][] = strtoupper($item['reason']);
                }
            }
        }
        if (is_array($err) && isset($err['metadata']) && is_array($err['metadata'])) { // OpenRouter
            $facts['limit']    = self::text($err['metadata'], 'limit_source');
            $facts['reason']   = self::text($err['metadata'], 'reason');
            $facts['upstream'] = !empty($err['metadata']['provider_name']);
        }
        return $facts;
    }

    private static function text($array, $key) {
        return (isset($array[$key]) && is_scalar($array[$key])) ? strtolower((string) $array[$key]) : '';
    }

    private static function starts($text, $prefix) {
        return strpos($text, $prefix) === 0;
    }

    private static function has($text, $needle) {
        return strpos($text, $needle) !== false;
    }

    /* ---------------------------------------------------------------------
     * Recording
     * ------------------------------------------------------------------ */

    /**
     * Look at one provider answer. Returns it unchanged, so a call site can wrap
     * the value it was about to return.
     *
     * @param string         $url      Request URL.
     * @param array|WP_Error $response wp_remote_*() result.
     * @param array          $args     The request's arguments (its headers are read, never kept).
     * @return array|WP_Error $response
     */
    public static function observe($url, $response, $args = array()) {
        if (!is_array($response)) {
            return $response; // no answer: a timeout, DNS or connection error
        }
        $status = (int) wp_remote_retrieve_response_code($response);
        $ok     = ($status >= 200 && $status < 300);
        if ($ok ? !self::has_state() : !in_array($status, array(400, 401, 402, 403, 429), true)) {
            return $response;
        }
        try {
            $headers = (is_array($args) && isset($args['headers']) && is_array($args['headers'])) ? $args['headers'] : array();
            if ($ok) {
                $body = ltrim((string) wp_remote_retrieve_body($response));
                if ($body !== '' && ($body[0] === '{' || $body[0] === '[')) { // a web page is not an answer
                    self::note_success((string) $url, $headers);
                }
            } else {
                self::note_failure((string) $url, $headers, $status, wp_remote_retrieve_body($response));
            }
        } catch (\Throwable $t) {
            unset($t); // never let this get in the way of a reply
        }
        return $response;
    }

    /**
     * Remember where a streamed request is going. Returns the request unchanged.
     *
     * @param array $request [url, headers ('Name: value' lines), body].
     */
    public static function stream_sent($request) {
        self::$stream = (self::has_state() && isset($request[0], $request[1])) ? array((string) $request[0], (array) $request[1]) : null;
        return $request;
    }

    /** The streamed reply arrived with text in it. */
    public static function stream_answered() {
        if (self::$stream === null) {
            return;
        }
        list($url, $headers) = self::$stream;
        self::$stream = null;
        try {
            self::note_success($url, $headers);
        } catch (\Throwable $t) {
            unset($t);
        }
    }

    private static function note_failure($url, $headers, $status, $body) {
        $rules    = '';
        $provider = self::provider_of_request($url, $headers, $rules);
        if ($provider === '') {
            return;
        }
        $kind = self::classify($rules, $status, $body);
        if ($kind === '') {
            return;
        }
        $mark = self::mark($provider);
        $now  = time();
        if (self::with_failure(self::state(), $provider, $kind, $mark, $now) === null) {
            return; // written less than WRITE_INTERVAL ago
        }
        // Another request may have written since this one loaded its options.
        $next = self::with_failure(self::fresh_state(), $provider, $kind, $mark, $now);
        if ($next !== null) {
            self::save($next);
        }
    }

    private static function note_success($url, $headers) {
        $rules    = '';
        $provider = self::provider_of_request($url, $headers, $rules);
        if ($provider === '' || self::with_success(self::state(), $provider) === null) {
            return;
        }
        $next = self::with_success(self::fresh_state(), $provider);
        if ($next !== null) {
            self::save($next);
        }
    }

    /**
     * Whose key did this request carry? '' when it is not a key saved in MxChat.
     *
     * @param string $url
     * @param array  $headers Name => value, or 'Name: value' lines.
     * @param string $rules   Set to the provider whose error format applies: a
     *                        custom address can point at a known provider.
     * @return string Provider slug or ''.
     */
    private static function provider_of_request($url, $headers, &$rules) {
        $sent = self::credential($headers);
        if ($sent === '') {
            return ''; // a server that needs no key cannot reject one
        }
        $rules = self::provider_for_host((string) wp_parse_url($url, PHP_URL_HOST));
        if ($rules !== '' && $sent === self::stored_key($rules)) {
            return $rules;
        }
        $options = self::options();
        $base    = isset($options['custom_provider_base_url']) ? rtrim(trim((string) $options['custom_provider_base_url']), '/') : '';
        if ($base !== '' && strpos($url, $base) === 0 && $sent === self::stored_key('custom')) {
            if ($rules === '') {
                $rules = 'custom';
            }
            return 'custom';
        }
        return '';
    }

    private static function provider_for_host($host) {
        $host = strtolower($host);
        $map  = array(
            'api.openai.com'                    => 'openai',
            'api.anthropic.com'                 => 'claude',
            'generativelanguage.googleapis.com' => 'gemini',
            'api.x.ai'                          => 'xai',
            'api.deepseek.com'                  => 'deepseek',
            'openrouter.ai'                     => 'openrouter',
            'api.voyageai.com'                  => 'voyage',
        );
        if (isset($map[$host])) {
            return $map[$host];
        }
        if (substr($host, -15) === '.api.openai.com') {
            return 'openai'; // regional addresses, reachable through a custom provider
        }
        return (substr($host, -12) === '.pinecone.io') ? 'pinecone' : '';
    }

    private static function credential($headers) {
        foreach ($headers as $name => $value) {
            if (is_int($name)) { // cURL form
                $parts = explode(':', (string) $value, 2);
                if (count($parts) !== 2) {
                    continue;
                }
                list($name, $value) = $parts;
            }
            $name = strtolower(trim((string) $name));
            if (!is_scalar($value) || !in_array($name, array('authorization', 'x-api-key', 'x-goog-api-key', 'api-key'), true)) {
                continue;
            }
            $value = trim((string) $value);
            if ($name === 'authorization') {
                $value = trim(preg_replace('/^Bearer\s+/i', '', $value));
            }
            if ($value !== '') {
                return $value;
            }
        }
        return '';
    }

    private static function options() {
        $options = get_option('mxchat_options', array());
        return is_array($options) ? $options : array();
    }

    private static function pinecone_options() {
        $options = get_option('mxchat_pinecone_addon_options', array());
        return is_array($options) ? $options : array();
    }

    private static function stored_key($provider) {
        if (!isset(self::$key_fields[$provider])) {
            return '';
        }
        $options = ($provider === 'pinecone') ? self::pinecone_options() : self::options();
        $field   = self::$key_fields[$provider];
        return (isset($options[$field]) && is_scalar($options[$field])) ? trim((string) $options[$field]) : '';
    }

    /**
     * Short keyed fingerprint of the saved key (and, for the two providers whose
     * address is typed in by hand, the address). '' when no key is saved.
     */
    private static function mark($provider) {
        $key = self::stored_key($provider);
        if ($key === '') {
            return '';
        }
        if ($provider === 'pinecone') {
            $options = self::pinecone_options();
            $key    .= '|' . (isset($options['mxchat_pinecone_host']) ? (string) $options['mxchat_pinecone_host'] : '');
        } elseif ($provider === 'custom') {
            $options = self::options();
            foreach (array('custom_provider_base_url', 'custom_provider_auth_scheme', 'custom_provider_api_version') as $field) {
                $key .= '|' . ((isset($options[$field]) && is_scalar($options[$field])) ? (string) $options[$field] : '');
            }
        }
        return substr(hash_hmac('sha256', $provider . '|' . $key, wp_salt('auth')), 0, 12);
    }

    /* ---------------------------------------------------------------------
     * State
     * ------------------------------------------------------------------ */

    /** True while anything is stored. Reads the autoloaded options only: no query. */
    private static function has_state() {
        $all = wp_load_alloptions();
        return is_array($all) && isset($all[self::OPTION]);
    }

    private static function state() {
        $state = get_option(self::OPTION, array());
        return is_array($state) ? $state : array();
    }

    /** The stored row as it is now, past this request's option cache. */
    private static function fresh_state() {
        global $wpdb;
        $raw   = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", self::OPTION));
        $state = is_string($raw) ? maybe_unserialize($raw) : array();
        return is_array($state) ? $state : array();
    }

    private static function save($state) {
        if (empty($state)) {
            delete_option(self::OPTION);
            return;
        }
        update_option(self::OPTION, $state, true); // autoloaded: see has_state()
    }

    /**
     * The state after a failure, or null when nothing should be written (pure).
     */
    public static function with_failure($state, $provider, $kind, $mark, $now) {
        $entry    = (isset($state[$provider]) && is_array($state[$provider])) ? $state[$provider] : array();
        $same_key = isset($entry['mark']) && $entry['mark'] === $mark;
        $last     = isset($entry['last']) ? (int) $entry['last'] : 0;
        if ($same_key && $last > 0 && $last <= $now && ($now - $last) < self::WRITE_INTERVAL) {
            return null;
        }
        $same_kind = $same_key && isset($entry['kind']) && $entry['kind'] === $kind;
        $running   = $same_kind && empty($entry['ok']);
        $state[$provider] = array(
            'kind'      => $kind,
            'first'     => ($running && isset($entry['first'])) ? (int) $entry['first'] : $now,
            'last'      => $now,
            'count'     => ($running && isset($entry['count'])) ? (int) $entry['count'] + 1 : 1,
            'mark'      => $mark,
            // A dismissal outlives a short recovery, so a key that works on and off
            // does not nag; a new key or a different problem starts clean.
            'dismissed' => ($same_kind && isset($entry['dismissed'])) ? (int) $entry['dismissed'] : 0,
        );
        return self::pruned($state, $now);
    }

    /**
     * The state after a success, or null when there was nothing to clear (pure).
     * The cleared entry keeps its last time (the write interval still runs) and
     * any dismissal until both are a day old.
     */
    public static function with_success($state, $provider, $now = null) {
        if (!isset($state[$provider]) || !self::is_problem($state[$provider])) {
            return null;
        }
        $entry = $state[$provider];
        $state[$provider] = array(
            'kind'      => $entry['kind'],
            'ok'        => 1,
            'last'      => isset($entry['last']) ? (int) $entry['last'] : 0,
            'mark'      => isset($entry['mark']) ? (string) $entry['mark'] : '',
            'dismissed' => isset($entry['dismissed']) ? (int) $entry['dismissed'] : 0,
        );
        return self::pruned($state, $now === null ? time() : $now);
    }

    /** Drop entries with nothing left to remember (pure). */
    private static function pruned($state, $now) {
        foreach ($state as $provider => $entry) {
            if (!is_array($entry) || !isset(self::$key_fields[$provider])) {
                unset($state[$provider]);
                continue;
            }
            $last      = isset($entry['last']) ? (int) $entry['last'] : 0;
            $dismissed = isset($entry['dismissed']) ? (int) $entry['dismissed'] : 0;
            if (self::is_problem($entry) ? ($now - $last) >= self::STALE_SECONDS : ($now - max($last, $dismissed)) >= self::DISMISS_SECONDS) {
                unset($state[$provider]);
            }
        }
        return $state;
    }

    private static function is_problem($entry) {
        return is_array($entry) && !empty($entry['kind']) && empty($entry['ok']) && isset($entry['first'], $entry['last'], $entry['count']);
    }

    /**
     * Problems that still stand: not cleared, not stale, with the same key still
     * saved, at a provider MxChat still uses.
     *
     * @return array provider => entry plus 'role'.
     */
    public static function active() {
        $state = self::state();
        if (empty($state)) {
            return array();
        }
        $now   = time();
        $roles = null;
        $out   = array();
        foreach (self::pruned($state, $now) as $provider => $entry) {
            if (!self::is_problem($entry) || !isset($entry['mark']) || $entry['mark'] === '' || $entry['mark'] !== self::mark($provider)) {
                continue;
            }
            if ($roles === null) {
                $roles = self::roles();
            }
            $entry['role'] = isset($roles[$provider]) ? $roles[$provider] : '';
            if ($entry['role'] === '' && ($now - (int) $entry['last']) >= self::UNUSED_SECONDS) {
                continue; // the owner moved to another provider
            }
            $out[$provider] = $entry;
        }
        return $out;
    }

    /** active() without what the owner dismissed and that has not failed since the dismissal ran out. */
    public static function visible() {
        $out = array();
        foreach (self::active() as $provider => $entry) {
            $dismissed = isset($entry['dismissed']) ? (int) $entry['dismissed'] : 0;
            if ($dismissed > 0 && (int) $entry['last'] < $dismissed + self::DISMISS_SECONDS) {
                continue;
            }
            $out[$provider] = $entry;
        }
        return $out;
    }

    /**
     * Forget entries that can never show again (called from the notice, at most
     * one write). An entry for a key that has since been changed goes only once
     * it is a day old: a request that sees another key (an option filter, a rig)
     * must not wipe a problem the saved key really has.
     */
    private static function tidy() {
        $state = self::state();
        $now   = time();
        $keep  = self::pruned($state, $now);
        foreach ($keep as $provider => $entry) {
            if ((!isset($entry['mark']) || $entry['mark'] !== self::mark($provider)) && ($now - (isset($entry['last']) ? (int) $entry['last'] : 0)) >= self::DISMISS_SECONDS) {
                unset($keep[$provider]);
            }
        }
        if (count($keep) !== count($state)) {
            self::save($keep);
        }
    }

    /**
     * What each provider does on this site right now, the most important use
     * first: 'chat' (no reply without it), 'bots' (a Multi-Bot bot chats on it),
     * 'search' (knowledge base), 'other'.
     */
    private static function roles() {
        $options = self::options();
        $roles   = array();
        $add     = function ($provider, $role) use (&$roles) {
            if ($provider !== '' && !isset($roles[$provider])) {
                $roles[$provider] = $role;
            }
        };

        $chat = self::provider_for_model(isset($options['model']) ? (string) $options['model'] : '');
        $add($chat, 'chat');

        // The query embedding runs before every reply, except where the OpenAI
        // Vector Store searches by text.
        if (isset($options['custom_provider_for_embeddings']) && $options['custom_provider_for_embeddings'] === 'on') {
            $embeddings = 'custom';
        } else {
            $model      = isset($options['embedding_model']) ? (string) $options['embedding_model'] : '';
            $embeddings = (strpos($model, 'voyage') === 0) ? 'voyage' : ((strpos($model, 'gemini-embedding') === 0) ? 'gemini' : 'openai');
        }
        $store = get_option('mxchat_openai_vectorstore_options', array());
        $text_search = $chat === 'openai' && is_array($store) && isset($store['mxchat_use_openai_vectorstore']) && $store['mxchat_use_openai_vectorstore'] === '1';
        $add($embeddings, $text_search ? 'other' : 'chat');

        $content = isset($options['content_model']) ? trim((string) $options['content_model']) : '';
        $known   = array_filter(array(isset($options['model']) ? trim((string) $options['model']) : '', $content));
        $in_use  = apply_filters('mxchat_models_in_use', array_values($known));
        if (is_array($in_use)) {
            foreach ($in_use as $model) {
                if (is_string($model) && trim($model) !== '' && !in_array(trim($model), $known, true)) {
                    $add(self::provider_for_model(trim($model)), 'bots');
                }
            }
        }

        $pinecone = self::pinecone_options();
        if (isset($pinecone['mxchat_use_pinecone']) && $pinecone['mxchat_use_pinecone'] === '1') {
            $add('pinecone', 'search');
        }
        if ($content !== '') {
            $add(self::provider_for_model($content), 'other');
        }
        if (isset($options['custom_provider_for_images']) && $options['custom_provider_for_images'] === 'on') {
            $add('custom', 'other');
        }
        return $roles;
    }

    /** The provider a saved chat model is sent to, as the chat pipeline routes it. */
    private static function provider_for_model($model) {
        $model = trim($model);
        if ($model === 'openrouter') {
            return 'openrouter';
        }
        if (strpos($model, 'custom') === 0) {
            return 'custom';
        }
        $slug = class_exists('MxChat_Model_Catalog') ? MxChat_Model_Catalog::provider_slug_for_id($model) : '';
        return ($slug !== '') ? $slug : 'openai';
    }

    /* ---------------------------------------------------------------------
     * What the owner reads
     * ------------------------------------------------------------------ */

    /** Provider names as the key fields on the API Keys screen spell them. */
    private static function label($provider) {
        $labels = array(
            'openai'     => 'OpenAI',
            'claude'     => 'Claude',
            'gemini'     => 'Google Gemini',
            'xai'        => 'X.AI',
            'deepseek'   => 'DeepSeek',
            'openrouter' => 'OpenRouter',
            'voyage'     => 'Voyage AI',
            'pinecone'   => 'Pinecone',
            'custom'     => __('Custom Provider', 'mxchat'),
        );
        return isset($labels[$provider]) ? $labels[$provider] : $provider;
    }

    /** The screen that holds this provider's key. */
    private static function key_screen($provider) {
        if ($provider === 'pinecone') {
            return array(
                'url'  => admin_url('admin.php?page=mxchat-prompts&tab=pinecone'),
                'text' => __('Open Pinecone settings', 'mxchat'),
            );
        }
        return array(
            'url'  => admin_url('admin.php?page=mxchat-settings&tab=api-keys'),
            'text' => __('Open API Keys', 'mxchat'),
        );
    }

    /** Time of day today, date and time otherwise, in the site's own format. */
    private static function when($timestamp) {
        $timestamp = (int) $timestamp;
        $local     = function ($format, $ts) {
            return function_exists('wp_date') ? wp_date($format, $ts) : date_i18n($format, $ts + (int) round((float) get_option('gmt_offset') * 3600));
        };
        $time = (string) get_option('time_format');
        $time = ($time !== '') ? $time : 'H:i';
        if ($local('Y-m-d', $timestamp) === $local('Y-m-d', time())) {
            return $local($time, $timestamp);
        }
        $date = (string) get_option('date_format');
        return $local(($date !== '' ? $date : 'Y-m-d') . ' ' . $time, $timestamp);
    }

    /**
     * Title, facts and what it means, as plain text (escape on output).
     *
     * The count is written at most once per WRITE_INTERVAL, so it is a minimum
     * and says so.
     */
    private static function copy_for($provider, $entry) {
        $name  = self::label($provider);
        $first = self::when($entry['first']);
        $last  = self::when($entry['last']);
        $count = max(1, (int) $entry['count']);
        $key   = ($entry['kind'] === 'key');

        if ($key) {
            /* translators: %s: provider name */
            $title = sprintf(__('%s is rejecting your API key', 'mxchat'), $name);
            $facts = ($count === 1)
                /* translators: 1: provider name, 2: time */
                ? sprintf(__('Your %1$s key was rejected (%2$s).', 'mxchat'), $name, $last)
                /* translators: 1: provider name, 2: number of times, 3: time of the first, 4: time of the latest */
                : sprintf(__('Your %1$s key was rejected at least %2$s times since %3$s (most recently %4$s).', 'mxchat'), $name, number_format_i18n($count), $first, $last);
        } elseif ($provider === 'pinecone') {
            /* translators: %s: provider name */
            $title = sprintf(__('%s is refusing requests because of billing', 'mxchat'), $name);
            $facts = ($count === 1)
                /* translators: 1: provider name, 2: time */
                ? sprintf(__('Your %1$s account has an unpaid bill or reached the monthly limit of its plan (%2$s).', 'mxchat'), $name, $last)
                /* translators: 1: provider name, 2: number of times, 3: time of the first, 4: time of the latest */
                : sprintf(__('Your %1$s account has an unpaid bill or reached the monthly limit of its plan: requests were refused at least %2$s times since %3$s (most recently %4$s).', 'mxchat'), $name, number_format_i18n($count), $first, $last);
        } else {
            /* translators: %s: provider name */
            $title = sprintf(__('%s is refusing requests because of billing', 'mxchat'), $name);
            $facts = ($count === 1)
                /* translators: 1: provider name, 2: time */
                ? sprintf(__('Your %1$s account is out of credit or over a spending limit (%2$s).', 'mxchat'), $name, $last)
                /* translators: 1: provider name, 2: number of times, 3: time of the first, 4: time of the latest */
                : sprintf(__('Your %1$s account is out of credit or over a spending limit: requests were refused at least %2$s times since %3$s (most recently %4$s).', 'mxchat'), $name, number_format_i18n($count), $first, $last);
        }

        switch (isset($entry['role']) ? $entry['role'] : '') {
            case 'chat':
                $effect = $key
                    ? __('The chatbot cannot answer until the key is replaced.', 'mxchat')
                    : __('The chatbot cannot answer until you add credit or raise the limit in that account.', 'mxchat');
                break;
            case 'bots':
                $effect = $key
                    ? __('Bots that use it cannot answer until the key is replaced.', 'mxchat')
                    : __('Bots that use it cannot answer until you add credit or raise the limit in that account.', 'mxchat');
                break;
            case 'search':
                $effect = $key
                    ? __('The chatbot cannot search its knowledge base until the key is replaced.', 'mxchat')
                    : __('The chatbot cannot search its knowledge base until you settle the bill or upgrade the plan in that account.', 'mxchat');
                break;
            default:
                $effect = $key
                    ? __('MxChat features that use it will not work until the key is replaced.', 'mxchat')
                    : __('MxChat features that use it will not work until you add credit or raise the limit in that account.', 'mxchat');
        }

        return array('title' => $title, 'facts' => $facts, 'effect' => $effect);
    }

    /**
     * The notice, on the Dashboard and on every MxChat screen, for people who
     * can change the key. On MxChat screens js/admin-sidebar.js moves it into
     * the shell's content column like any other WordPress notice.
     */
    public static function render_notice() {
        if (!current_user_can('manage_options')) {
            return;
        }
        $screen    = function_exists('get_current_screen') ? get_current_screen() : null;
        $screen_id = ($screen && isset($screen->id)) ? (string) $screen->id : '';
        $in_shell  = strpos($screen_id, 'mxchat') !== false; // the test the shell's own assets load on
        if ($screen_id !== 'dashboard' && !$in_shell) {
            return;
        }
        $state = self::state();
        if (empty($state)) {
            return;
        }
        $visible = self::visible();
        self::tidy();

        foreach ($visible as $provider => $entry) {
            $copy    = self::copy_for($provider, $entry);
            $target  = self::key_screen($provider);
            $dismiss = wp_nonce_url(
                admin_url('admin-post.php?action=' . self::DISMISS_ACTION . '&provider=' . rawurlencode($provider)),
                self::DISMISS_ACTION
            );
            ?>
            <div class="notice notice-error mxchat-provider-health-notice" data-provider="<?php echo esc_attr($provider); ?>" data-kind="<?php echo esc_attr($entry['kind']); ?>">
                <p><strong><?php
                    /* translators: %s: what is wrong, for example "OpenAI is rejecting your API key" */
                    echo esc_html(sprintf(__('MxChat: %s', 'mxchat'), $copy['title']));
                ?></strong></p>
                <p><?php echo esc_html($copy['facts'] . ' ' . $copy['effect']); ?></p>
                <p><?php esc_html_e('This notice goes away by itself after the next successful request.', 'mxchat'); ?></p>
                <p>
                    <a class="<?php echo $in_shell ? 'mxch-btn mxch-btn-primary mxch-btn-sm' : 'button button-primary'; ?>" href="<?php echo esc_url($target['url']); ?>"><?php echo esc_html($target['text']); ?></a>
                    <a class="<?php echo $in_shell ? 'mxch-btn mxch-btn-secondary mxch-btn-sm' : 'button'; ?>" href="<?php echo esc_url($dismiss); ?>"><?php esc_html_e('Dismiss', 'mxchat'); ?></a>
                </p>
            </div>
            <?php
        }
    }

    /** Hidden until a request fails at least a day from now. */
    public static function handle_dismiss() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html__('Insufficient permissions.', 'mxchat'), '', array('response' => 403));
        }
        check_admin_referer(self::DISMISS_ACTION);
        $provider = isset($_GET['provider']) ? sanitize_key(wp_unslash($_GET['provider'])) : '';
        $state    = self::fresh_state();
        if (isset($state[$provider]) && self::is_problem($state[$provider])) {
            $state[$provider]['dismissed'] = time();
            self::save($state);
        }
        $referer = wp_get_referer();
        wp_safe_redirect($referer ? $referer : admin_url('admin.php?page=mxchat-settings'));
        exit;
    }

    /* ---------------------------------------------------------------------
     * Site Health
     * ------------------------------------------------------------------ */

    public static function add_site_health_test($tests) {
        if (is_array($tests)) {
            $tests['direct']['mxchat_provider_health'] = array(
                'label' => __('MxChat AI provider keys', 'mxchat'),
                'test'  => array(__CLASS__, 'site_health_test'),
            );
        }
        return $tests;
    }

    /** The same facts as the notice. A dismissed notice still shows here. */
    public static function site_health_test() {
        $result = array(
            'label'       => __('No AI provider has refused the keys saved in MxChat', 'mxchat'),
            'status'      => 'good',
            'badge'       => array('label' => 'MxChat', 'color' => 'blue'),
            'description' => '<p>' . esc_html__('MxChat has no record of a provider rejecting a saved API key or refusing requests because of billing.', 'mxchat') . '</p>',
            'actions'     => '',
            'test'        => 'mxchat_provider_health',
        );
        $active = self::active();
        if (empty($active)) {
            return $result;
        }

        $result['status']      = 'recommended';
        $result['description'] = '';
        $titles                = array();
        $links                 = array();
        foreach ($active as $provider => $entry) {
            $copy     = self::copy_for($provider, $entry);
            $titles[] = $copy['title'];
            if (in_array($entry['role'], array('chat', 'bots', 'search'), true)) {
                $result['status'] = 'critical';
            }
            $result['description'] .= '<p>' . esc_html($copy['facts'] . ' ' . $copy['effect']) . '</p>';
            $target                = self::key_screen($provider);
            $links[$target['url']] = $target['text'];
        }
        $result['label'] = (count($titles) > 1)
            ? __('AI providers are refusing requests from MxChat', 'mxchat')
            /* translators: %s: what is wrong, for example "OpenAI is rejecting your API key" */
            : sprintf(__('MxChat: %s', 'mxchat'), $titles[0]);
        if (current_user_can('manage_options')) {
            foreach ($links as $url => $text) {
                $result['actions'] .= sprintf('<p><a href="%s">%s</a></p>', esc_url($url), esc_html($text));
            }
        }
        return $result;
    }
}
