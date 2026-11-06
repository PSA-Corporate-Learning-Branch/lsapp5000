<?php

/**
 * Read-only WordPress account/access check, using the probe's authenticated SSO session.
 * Only the WordPress login form is posted. No sync or administration forms are submitted.
 */

const LEARNINGHUB_PROBE_WP_LOGIN = 'https://corporatelearning.gww.gov.bc.ca/learninghub/wp-login.php';
const LEARNINGHUB_PROBE_WP_PROFILE = 'https://corporatelearning.gww.gov.bc.ca/learninghub/wp-admin/profile.php';
const LEARNINGHUB_PROBE_WP_SYNC = 'https://corporatelearning.gww.gov.bc.ca/learninghub/wp-admin/edit.php?post_type=course&page=systems-sync';
const LEARNINGHUB_PROBE_WP_AJAX = 'https://corporatelearning.gww.gov.bc.ca/learninghub/wp-admin/admin-ajax.php';

function learningHubWordPressValidateUrl(string $url, bool $loginOnly = false): void
{
    learningHubProbeValidateUrl($url);
    $parts = parse_url($url);
    $paths = ['/learninghub/wp-login.php', '/wp-login.php'];
    if (!$loginOnly) {
        $paths[] = '/learninghub/wp-admin/profile.php';
        $paths[] = '/learninghub/wp-admin/edit.php';
    }
    if (
        $parts === false || ($parts['host'] ?? '') !== 'corporatelearning.gww.gov.bc.ca'
        || !in_array($parts['path'] ?? '', $paths, true)
    ) {
        throw new RuntimeException('Stopped: unexpected WordPress login or account-check destination.');
    }
    parse_str($parts['query'] ?? '', $query);
    if (isset($query['action']) && $query['action'] !== 'login') {
        throw new RuntimeException('Stopped: WordPress requires an additional interactive account step.');
    }
    if ($parts['path'] === '/learninghub/wp-admin/edit.php' && $url !== LEARNINGHUB_PROBE_WP_SYNC) {
        throw new RuntimeException('Stopped: unexpected WordPress administration destination.');
    }
}

/**
 * @param callable(string, array<string, string>|null): array{status: int, content_type: string, body: string, location?: string} $request
 * @param callable(string): void $log
 * @return array{url: string, response: array{status: int, content_type: string, body: string, location?: string}}
 */
function learningHubWordPressRead(callable $request, callable $log, string $url): array
{
    for ($step = 0; $step < 5; $step++) {
        learningHubWordPressValidateUrl($url);
        $response = $request($url, null);
        $log('GET WordPress account check: HTTP ' . $response['status']);
        if (!in_array($response['status'], [301, 302, 303, 307, 308], true)) {
            return ['url' => $url, 'response' => $response];
        }
        if (($response['location'] ?? '') === '') {
            throw new RuntimeException('Stopped: WordPress redirect has no destination.');
        }
        $url = learningHubProbeResolveUrl($url, $response['location']);
    }
    throw new RuntimeException('Stopped: WordPress account check exceeded its redirect limit.');
}

/** @return array{url: string, fields: array<string, string>}|null */
function learningHubWordPressLoginForm(string $html, string $url): ?array
{
    learningHubWordPressValidateUrl($url, true);
    if ($html === '') {
        return null;
    }
    $previous = libxml_use_internal_errors(true);
    try {
        $document = new DOMDocument();
        $document->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $forms = $xpath->query('//form[@id="loginform"][.//input[@name="log"] and .//input[@name="pwd"]]');
        if ($forms === false || $forms->length !== 1) {
            return null;
        }
        $form = $forms->item(0);
        if (!$form instanceof DOMElement || strtolower($form->getAttribute('method')) !== 'post') {
            return null;
        }
        $action = learningHubProbeResolveUrl($url, $form->getAttribute('action'));
        learningHubWordPressValidateUrl($action, true);
        $fields = [];
        foreach ($form->getElementsByTagName('input') as $input) {
            $name = $input->getAttribute('name');
            if (!in_array($name, ['log', 'pwd', 'wp-submit', 'redirect_to', 'testcookie', '_wpnonce'], true)) {
                continue;
            }
            if ($input->hasAttribute('disabled') || isset($fields[$name])) {
                throw new RuntimeException('Stopped: ambiguous WordPress login form.');
            }
            $fields[$name] = $input->getAttribute('value');
        }
        // A fixed, read-only destination also avoids changing the administration-email setting.
        $fields['redirect_to'] = LEARNINGHUB_PROBE_WP_PROFILE;
        $fields['testcookie'] = '1';
        return ['url' => $action, 'fields' => $fields];
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
}

function learningHubWordPressIsProfile(string $html): bool
{
    if ($html === '') {
        return false;
    }
    $previous = libxml_use_internal_errors(true);
    try {
        $document = new DOMDocument();
        $document->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new DOMXPath($document);
        $forms = $xpath->query('//form[@id="your-profile"][.//input[@name="_wpnonce"]]');
        if ($forms === false || $forms->length !== 1 || !$forms->item(0) instanceof DOMElement) {
            return false;
        }
        foreach ($forms->item(0)->getElementsByTagName('input') as $input) {
            if ($input->getAttribute('name') === 'user_id' && ctype_digit($input->getAttribute('value'))) {
                return (int) $input->getAttribute('value') > 0;
            }
        }
        return false;
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
}

function learningHubWordPressHasSyncAccess(string $html): bool
{
    if ($html === '') {
        return false;
    }
    $previous = libxml_use_internal_errors(true);
    try {
        $document = new DOMDocument();
        $document->loadHTML($html, LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        if ($document->getElementById('learninghub-sync-start') === null) {
            return false;
        }
        foreach ($document->getElementsByTagName('script') as $script) {
            if (!preg_match('/\bvar\s+learninghubSync\s*=\s*(\{[^\r\n]*\})\s*;/', $script->textContent, $match)) {
                continue;
            }
            $config = json_decode($match[1], true);
            return is_array($config)
                && ($config['url'] ?? '') === LEARNINGHUB_PROBE_WP_AJAX
                && is_string($config['nonce'] ?? null)
                && preg_match('/^[a-f0-9]{10}$/', $config['nonce']) === 1
                && is_array($config['status'] ?? null)
                && is_string($config['status']['stage'] ?? null);
        }
        return false;
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($previous);
    }
}

/**
 * @param callable(string, array<string, string>|null): array{status: int, content_type: string, body: string, location?: string} $request
 * @param callable(string): void $log
 * @param array<string, string> $credentials
 */
function learningHubWordPressProbeRun(callable $request, callable $log, array $credentials): int
{
    if (($credentials['LH_USER'] ?? '') === '' || ($credentials['LH_PASS'] ?? '') === '') {
        throw new RuntimeException('Set both LH_USER and LH_PASS before attempting WordPress login.');
    }
    $page = learningHubWordPressRead($request, $log, LEARNINGHUB_PROBE_WP_LOGIN);
    $form = $page['response']['status'] === 200
        ? learningHubWordPressLoginForm($page['response']['body'], $page['url']) : null;
    if ($form === null) {
        $log('STOP: the expected WordPress login form was not found. No WordPress credentials were submitted.');
        return 1;
    }
    $fields = $form['fields'];
    $fields['log'] = $credentials['LH_USER'];
    $fields['pwd'] = $credentials['LH_PASS'];
    $response = $request($form['url'], $fields);
    $log('POST WordPress login: HTTP ' . $response['status']);
    if (!in_array($response['status'], [200, 301, 302, 303], true)) {
        $log('STOP: WordPress login did not complete. No retry was made.');
        return 1;
    }
    // Do not follow arbitrary post-login actions or submit an email-confirmation form.
    // Reading the authenticated profile proves the session independently of HTTP status.
    $profile = learningHubWordPressRead($request, $log, LEARNINGHUB_PROBE_WP_PROFILE);
    if (
        $profile['url'] !== LEARNINGHUB_PROBE_WP_PROFILE || $profile['response']['status'] !== 200
        || !learningHubWordPressIsProfile($profile['response']['body'])
    ) {
        $log('STOP: the authenticated WordPress profile was not reached. Check the account or interactive login requirements.');
        $log('No credentials were retried; response contents have been withheld.');
        return 1;
    }
    $log('PASS: WordPress account login verified through its authenticated profile page.');
    $sync = learningHubWordPressRead($request, $log, LEARNINGHUB_PROBE_WP_SYNC);
    if (
        $sync['url'] !== LEARNINGHUB_PROBE_WP_SYNC || $sync['response']['status'] !== 200
        || !learningHubWordPressHasSyncAccess($sync['response']['body'])
    ) {
        $log('STOP: the account could not access the expected batched sync controls. Check permissions and plugin version.');
        return 1;
    }
    $log('PASS: the account can access the batched sync page, including its nonce and expected AJAX endpoint.');
    $log('No sync commands or account-setting changes were submitted. Scheduled synchronization is not enabled.');
    return 0;
}
