<?php

/**
 * Experimental, read-only HTTP login probe. Does not load LSApp or WordPress state.
 * Cookies and response bodies stay in memory; diagnostics never include their contents.
 */

const LEARNINGHUB_PROBE_INDEX = 'https://corporatelearning.gww.gov.bc.ca/learninghub/wp-json/';
const LEARNINGHUB_PROBE_LOGIN = 'https://logon7.gov.bc.ca/clp-cgi/preLogon.cgi';
const LEARNINGHUB_PROBE_FCC = 'https://logon7.gov.bc.ca/clp-cgi/int01/logon.fcc';

function learningHubProbeValidateUrl(string $url): void
{
    $parts = parse_url($url);
    if (
        $parts === false
        || strtolower($parts['scheme'] ?? '') !== 'https'
        || !in_array(strtolower($parts['host'] ?? ''), [
            'corporatelearning.gww.gov.bc.ca', 'logon7.gov.bc.ca', 'sfs7.gov.bc.ca', 'lsaapp.gww.gov.bc.ca',
        ], true)
        || isset($parts['user']) || isset($parts['pass'])
        || (isset($parts['port']) && $parts['port'] !== 443)
        || preg_match('/[\x00-\x20\\\\]/', $url)
    ) {
        throw new RuntimeException('Stopped: destination is outside the approved HTTPS login flow.');
    }
}

function learningHubProbeResolveUrl(string $base, string $reference): string
{
    $reference = explode('#', $reference, 2)[0];
    $parts = parse_url($base);
    if ($parts === false || !isset($parts['host'])) {
        throw new RuntimeException('Stopped: invalid base URL.');
    }
    $origin = 'https://' . $parts['host'];
    if (preg_match('/^[a-z][a-z0-9+.-]*:/i', $reference)) {
        $url = $reference;
    } elseif (str_starts_with($reference, '//')) {
        $url = 'https:' . $reference;
    } elseif (str_starts_with($reference, '/')) {
        $url = $origin . $reference;
    } elseif (str_starts_with($reference, '?')) {
        $url = $origin . ($parts['path'] ?? '/') . $reference;
    } elseif ($reference === '') {
        $url = explode('#', $base, 2)[0];
    } else {
        $url = $origin . substr($parts['path'] ?? '/', 0, strrpos($parts['path'] ?? '/', '/') + 1) . $reference;
    }
    learningHubProbeValidateUrl($url);
    return $url;
}

/**
 * Read only the requested credential keys; never execute a dotenv file as shell or PHP.
 * @return array<string, string>
 */
function learningHubProbeCredentials(?string $file, bool $wordpress = false): array
{
    $values = [];
    $required = $wordpress ? ['IDIR_USER', 'IDIR_PASS', 'LH_USER', 'LH_PASS'] : ['IDIR_USER', 'IDIR_PASS'];
    if ($file === null) {
        foreach ($required as $name) {
            $values[$name] = getenv($name) ?: '';
        }
    } else {
        $contents = @file_get_contents($file);
        if ($contents === false) {
            throw new RuntimeException('Cannot read the specified credentials file.');
        }
        foreach (preg_split('/\r\n|\n|\r/', $contents) ?: [] as $line) {
            if (!preg_match('/^\s*(?:export\s+)?(IDIR_USER|IDIR_PASS|LH_USER|LH_PASS)\s*=\s*(.*)$/', $line, $match)) {
                continue;
            }
            if (!in_array($match[1], $required, true)) {
                continue;
            }
            if (isset($values[$match[1]])) {
                throw new RuntimeException('Duplicate credential key in credentials file.');
            }
            $value = trim($match[2]);
            if (str_starts_with($value, '"') || str_starts_with($value, "'")) {
                $quote = $value[0];
                if (strlen($value) < 2 || !str_ends_with($value, $quote)) {
                    throw new RuntimeException('Use single-line credentials with matching quotes.');
                }
                $value = substr($value, 1, -1);
            }
            // No interpolation or escape expansion: quoted values are literal.
            $values[$match[1]] = $value;
        }
    }
    if (($values['IDIR_USER'] ?? '') === '' || ($values['IDIR_PASS'] ?? '') === '') {
        throw new RuntimeException('Set both IDIR_USER and IDIR_PASS before attempting login.');
    }
    if ($wordpress && (($values['LH_USER'] ?? '') === '' || ($values['LH_PASS'] ?? '') === '')) {
        throw new RuntimeException('Set both LH_USER and LH_PASS before attempting WordPress login.');
    }
    return $values;
}

/**
 * Return the observed CLP form, or null for an unsupported/interactive page.
 * @return array{url: string, fields: array<string, string>}|null
 */
function learningHubProbeLoginForm(string $html, string $url): ?array
{
    if (parse_url($url, PHP_URL_HOST) !== 'logon7.gov.bc.ca') {
        return null;
    }
    $previous = libxml_use_internal_errors(true);
    try {
        $document = new DOMDocument();
        $document->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $forms = $xpath->query('//form[.//input[@name="user"] and .//input[@name="password"]]');
        if ($forms === false || $forms->length !== 1) {
            return null;
        }
        $form = $forms->item(0);
        if (!$form instanceof DOMElement || strtolower($form->getAttribute('method')) !== 'post') {
            return null;
        }
        $action = learningHubProbeResolveUrl($url, $form->getAttribute('action'));
        if ($action !== LEARNINGHUB_PROBE_LOGIN) {
            throw new RuntimeException('Stopped: IDIR form action differs from the approved login endpoint.');
        }
        $fields = [];
        foreach ($form->getElementsByTagName('input') as $input) {
            $name = $input->getAttribute('name');
            $type = strtolower($input->getAttribute('type'));
            if ($input->hasAttribute('disabled') || $name === '') {
                continue;
            }
            if (in_array($type, ['hidden', 'submit'], true) || in_array($name, ['user', 'password'], true)) {
                if (array_key_exists($name, $fields)) {
                    throw new RuntimeException('Stopped: ambiguous IDIR login fields.');
                }
                $fields[$name] = $input->getAttribute('value');
            }
        }
        if (empty($fields['instance'])) {
            throw new RuntimeException('Stopped: IDIR login form is missing its session field.');
        }
        return ['url' => $action, 'fields' => $fields];
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
}

/** @param array{status: int, content_type: string, body: string, location?: string} $response */
function learningHubProbeIsWordPress(array $response, string $url): bool
{
    if (
        $url !== LEARNINGHUB_PROBE_INDEX || $response['status'] !== 200
        || !str_starts_with(strtolower($response['content_type']), 'application/json')
    ) {
        return false;
    }
    $json = json_decode($response['body'], true);
    return is_array($json)
        && is_array($json['namespaces'] ?? null)
        && in_array('wp/v2', $json['namespaces'], true)
        && is_array($json['routes'] ?? null)
        && isset($json['routes']['/wp/v2']);
}

/** Read one literal he.decode assignment from the observed CLP scripts, without executing code. */
function learningHubProbeDecodeScriptLiteral(DOMDocument $document, string $variable): string
{
    $values = [];
    foreach ($document->getElementsByTagName('script') as $script) {
        $pattern = '/\bvar\s+' . preg_quote($variable, '/') . '\s*=\s*he\.decode\(\s*("(?:[^"\\\\]|\\\\.)*")\s*\)\s*;/s';
        preg_match_all($pattern, $script->textContent, $matches);
        foreach ($matches[1] as $literal) {
            $encoded = json_decode($literal, true);
            if (!is_string($encoded)) {
                throw new RuntimeException('Stopped: unsupported IDIR literal encoding.');
            }
            $values[] = html_entity_decode($encoded, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
    }
    if (count($values) !== 1) {
        throw new RuntimeException('Stopped: unsupported IDIR credential population script or redirect script.');
    }
    return $values[0];
}

/**
 * CLP first prepares a hidden form; this second, distinct endpoint authenticates it.
 * @return array{url: string, fields: array<string, string>}|null
 */
function learningHubProbeCredentialHandoff(string $html, string $url): ?array
{
    if ($url !== LEARNINGHUB_PROBE_LOGIN) {
        return null;
    }
    $previous = libxml_use_internal_errors(true);
    try {
        $document = new DOMDocument();
        $document->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $forms = $xpath->query('//form[.//input[@name="user"] and .//input[@name="password"]]');
        if ($forms === false || $forms->length !== 1) {
            return null;
        }
        $form = $forms->item(0);
        if (!$form instanceof DOMElement || strtolower($form->getAttribute('method')) !== 'post') {
            return null;
        }
        $action = learningHubProbeResolveUrl($url, $form->getAttribute('action'));
        if ($action !== LEARNINGHUB_PROBE_FCC) {
            return null;
        }
        $fields = [];
        foreach ($form->getElementsByTagName('input') as $input) {
            $name = $input->getAttribute('name');
            if ($name === '') {
                continue;
            }
            if (
                !in_array($name, ['SMENC', 'SMLOCALE', 'target', 'smauthreason', 'smagentname', 'user', 'password'], true)
                || strtolower($input->getAttribute('type')) !== 'hidden'
                || $input->hasAttribute('disabled') || isset($fields[$name])
            ) {
                throw new RuntimeException('Stopped: unexpected IDIR credential handoff form.');
            }
            $fields[$name] = $input->getAttribute('value');
        }
        // The observed CLP page populates these hidden fields with he.decode(...)
        // before submitting. Decode only that literal-data pattern; never execute JS.
        foreach (['user' => 'username', 'password' => 'password'] as $field => $variable) {
            if (($fields[$field] ?? '') !== '') {
                continue;
            }
            $fields[$field] = learningHubProbeDecodeScriptLiteral($document, $variable);
        }
        // smagentname is intentionally empty in the live form; preserve it as supplied.
        foreach (['user', 'password', 'target'] as $required) {
            if (empty($fields[$required])) {
                throw new RuntimeException('Stopped: incomplete IDIR credential handoff.');
            }
        }
        return ['url' => $action, 'fields' => $fields];
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
}

/** The post-login page restores the original SAML GET through another literal-data script. */
function learningHubProbePostLoginUrl(string $html, string $url): ?string
{
    if (explode('?', $url, 2)[0] !== 'https://logon7.gov.bc.ca/clp-cgi/int01/private/postLogon.cgi') {
        return null;
    }
    $previous = libxml_use_internal_errors(true);
    try {
        $document = new DOMDocument();
        $document->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $forms = $xpath->query('//form[@name="postlogin"]');
        if ($forms === false || $forms->length !== 1) {
            return null;
        }
        $form = $forms->item(0);
        if (!$form instanceof DOMElement || strtolower($form->getAttribute('method')) !== 'get') {
            return null;
        }
        $target = learningHubProbeDecodeScriptLiteral($document, 'target');
        learningHubProbeValidateUrl($target);
        if (parse_url($target, PHP_URL_HOST) !== 'sfs7.gov.bc.ca') {
            throw new RuntimeException('Stopped: post-login SAML request has an unexpected destination.');
        }
        $fields = [];
        foreach ($form->getElementsByTagName('input') as $input) {
            $name = $input->getAttribute('name');
            if (
                !in_array($name, ['SAMLRequest', 'RelayState', 'SAMLTRANSACTIONID', 'SMPORTALURL'], true)
                || strtolower($input->getAttribute('type')) !== 'hidden'
                || $input->hasAttribute('disabled') || isset($fields[$name])
            ) {
                throw new RuntimeException('Stopped: unexpected post-login SAML request fields.');
            }
            // DOM decoded the HTML attribute once; the browser then calls he.decode on its value.
            $fields[$name] = html_entity_decode($input->getAttribute('value'), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        }
        if (empty($fields['SAMLRequest'])) {
            throw new RuntimeException('Stopped: post-login form has no SAML request.');
        }
        $target = explode('?', explode('#', $target, 2)[0], 2)[0];
        return $target . '?' . http_build_query($fields, '', '&', PHP_QUERY_RFC3986);
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
}

/**
 * Only carry an issued SAML response to the observed Learning Hub SSO assertion consumer.
 * @return array{url: string, fields: array<string, string>}|null
 */
function learningHubProbeSamlForm(string $html, string $url): ?array
{
    if (parse_url($url, PHP_URL_HOST) !== 'sfs7.gov.bc.ca') {
        return null;
    }
    $previous = libxml_use_internal_errors(true);
    try {
        $document = new DOMDocument();
        $document->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $forms = $xpath->query('//form[.//input[@name="SAMLResponse"]]');
        if ($forms === false || $forms->length !== 1) {
            return null;
        }
        $form = $forms->item(0);
        if (!$form instanceof DOMElement || strtolower($form->getAttribute('method')) !== 'post') {
            return null;
        }
        $action = learningHubProbeResolveUrl($url, $form->getAttribute('action'));
        if ($action !== 'https://lsaapp.gww.gov.bc.ca/acs') {
            throw new RuntimeException('Stopped: SAML response is addressed to an unexpected assertion consumer.');
        }
        $fields = [];
        foreach ($form->getElementsByTagName('input') as $input) {
            $name = $input->getAttribute('name');
            if (!in_array($name, ['SAMLResponse', 'RelayState'], true)) {
                continue;
            }
            if (isset($fields[$name]) || strtolower($input->getAttribute('type')) !== 'hidden') {
                throw new RuntimeException('Stopped: ambiguous SAML response fields.');
            }
            $fields[$name] = $input->getAttribute('value');
        }
        return empty($fields['SAMLResponse']) ? null : ['url' => $action, 'fields' => $fields];
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
}

/**
 * The injectable transport permits offline tests without any real credentials.
 * Returns 0 for verified JSON, 2 for inspection-only login form, 1 for no proof.
 * @param callable(string, array<string, string>|null): array{status: int, content_type: string, body: string, location?: string} $request
 * @param callable(string): void $log
 * @param array<string, string>|null $credentials
 */
function learningHubProbeRun(callable $request, callable $log, ?array $credentials = null): int
{
    $url = LEARNINGHUB_PROBE_INDEX;
    $fields = null;
    $submitted = false;
    $handoffSubmitted = false;
    $postLoginSubmitted = false;
    $samlSubmitted = false;
    $rechecked = false;
    $deadline = microtime(true) + 120;
    for ($step = 0; $step < 16 && microtime(true) < $deadline; $step++) {
        learningHubProbeValidateUrl($url);
        if (
            $fields !== null && isset($fields['password'])
            && !in_array($url, [LEARNINGHUB_PROBE_LOGIN, LEARNINGHUB_PROBE_FCC], true)
        ) {
            throw new RuntimeException('Stopped: credentials may only be posted to the approved IDIR endpoint.');
        }
        $response = $request($url, $fields);
        $label = match (parse_url($url, PHP_URL_HOST)) {
            'logon7.gov.bc.ca' => 'IDIR gateway',
            'sfs7.gov.bc.ca' => 'SAML gateway',
            'lsaapp.gww.gov.bc.ca' => 'Learning Hub SSO bridge',
            default => 'Learning Hub',
        };
        $log(($fields === null ? 'GET ' : 'POST ') . $label . ': HTTP ' . (int) $response['status']);
        if (learningHubProbeIsWordPress($response, $url)) {
            $log('PASS: received the WordPress REST index as JSON. No sync was run.');
            return 0;
        }
        if (in_array($response['status'], [301, 302, 303, 307, 308], true)) {
            if ($fields !== null && in_array($response['status'], [307, 308], true)) {
                throw new RuntimeException('Stopped: refusing to replay an authentication POST after a redirect.');
            }
            if (($response['location'] ?? '') === '') {
                throw new RuntimeException('Stopped: redirect has no destination.');
            }
            $url = learningHubProbeResolveUrl($url, $response['location']);
            $fields = null;
            continue;
        }
        if ($response['status'] !== 200) {
            $log('STOP: the server did not return a usable login page or WordPress JSON.');
            return 1;
        }
        $handoff = learningHubProbeCredentialHandoff($response['body'], $url);
        if ($handoff !== null && $submitted && !$handoffSubmitted) {
            $url = $handoff['url'];
            $fields = $handoff['fields'];
            $handoffSubmitted = true;
            continue;
        }
        if ($url === LEARNINGHUB_PROBE_FCC) {
            $log('STOP: the IDIR credential collector returned a page instead of completing the login redirect.');
            $log('No retry was made. This alone does not distinguish rejected credentials from an unsupported login step.');
            return 1;
        }
        $postLoginUrl = learningHubProbePostLoginUrl($response['body'], $url);
        if ($postLoginUrl !== null && $handoffSubmitted && !$postLoginSubmitted) {
            $url = $postLoginUrl;
            $fields = null;
            $postLoginSubmitted = true;
            continue;
        }
        $samlForm = learningHubProbeSamlForm($response['body'], $url);
        if ($samlForm !== null && !$samlSubmitted && $credentials !== null) {
            $url = $samlForm['url'];
            $fields = $samlForm['fields'];
            $samlSubmitted = true;
            continue;
        }
        if ($submitted && !$rechecked && parse_url($url, PHP_URL_HOST) === 'corporatelearning.gww.gov.bc.ca') {
            $url = LEARNINGHUB_PROBE_INDEX;
            $fields = null;
            $rechecked = true;
            continue;
        }
        $form = learningHubProbeLoginForm($response['body'], $url);
        if ($form === null || $submitted) {
            $log('STOP: WordPress JSON was not reached; login may have failed or require an interactive step.');
            $log('No credentials were retried. Response contents have been withheld.');
            return 1;
        }
        if ($credentials === null) {
            $log('INSPECT: recognized the IDIR login form. No credentials were submitted.');
            return 2;
        }
        $fields = $form['fields'];
        $fields['user'] = $credentials['IDIR_USER'];
        $fields['password'] = $credentials['IDIR_PASS'];
        $url = $form['url'];
        $submitted = true;
    }
    $log('STOP: login exceeded the request/time limit. No credentials were retried.');
    return 1;
}

/**
 * One in-memory cookie session, normal TLS verification, no automatic redirects/retries.
 * @return Closure(string, array<string, string>|null): array{status: int, content_type: string, body: string, location: string}
 */
function learningHubProbeTransport(): Closure
{
    $curl = curl_init();
    if ($curl === false) {
        throw new RuntimeException('Cannot initialize cURL.');
    }
    curl_setopt_array($curl, [
        CURLOPT_COOKIEFILE => '',
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_CONNECTTIMEOUT => 10,
        CURLOPT_TIMEOUT => 20,
        CURLOPT_SSL_VERIFYPEER => true,
        CURLOPT_SSL_VERIFYHOST => 2,
        CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
        CURLOPT_USERAGENT => 'LSApp-LearningHub-Auth-Probe/1.0',
        CURLOPT_HTTPHEADER => ['Accept: application/json, text/html;q=0.9'],
    ]);
    $previousUrl = null;
    return static function (string $url, ?array $fields) use ($curl, &$previousUrl): array {
        learningHubProbeValidateUrl($url);
        $body = '';
        $location = '';
        curl_setopt_array($curl, [
            CURLOPT_URL => $url,
            CURLOPT_HEADERFUNCTION => static function ($handle, string $line) use (&$location): int {
                if (stripos($line, 'Location:') === 0) {
                    $location = trim(substr($line, 9));
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (&$body): int {
                if (strlen($body) + strlen($chunk) > 2 * 1024 * 1024) {
                    return 0;
                }
                $body .= $chunk;
                return strlen($chunk);
            },
        ]);
        if ($fields === null) {
            curl_setopt($curl, CURLOPT_HTTPGET, true);
            curl_setopt($curl, CURLOPT_HTTPHEADER, ['Accept: application/json, text/html;q=0.9']);
        } else {
            $origin = 'https://' . parse_url($previousUrl ?? $url, PHP_URL_HOST);
            $sameOrigin = parse_url($previousUrl ?? $url, PHP_URL_HOST) === parse_url($url, PHP_URL_HOST);
            $referer = $sameOrigin ? ($previousUrl ?? $origin . '/') : $origin . '/';
            curl_setopt($curl, CURLOPT_HTTPHEADER, [
                'Accept: application/json, text/html;q=0.9',
                'Origin: ' . $origin,
                'Referer: ' . $referer,
            ]);
            curl_setopt($curl, CURLOPT_POST, true);
            curl_setopt($curl, CURLOPT_POSTFIELDS, http_build_query($fields, '', '&', PHP_QUERY_RFC3986));
        }
        if (curl_exec($curl) === false) {
            // cURL's free-text error may contain a URL/token, so report only the code.
            throw new RuntimeException('HTTP transport failed (cURL code ' . curl_errno($curl) . ').');
        }
        $previousUrl = $url;
        return [
            'status' => (int) curl_getinfo($curl, CURLINFO_RESPONSE_CODE),
            'content_type' => (string) curl_getinfo($curl, CURLINFO_CONTENT_TYPE),
            'location' => $location,
            'body' => $body,
        ];
    };
}
