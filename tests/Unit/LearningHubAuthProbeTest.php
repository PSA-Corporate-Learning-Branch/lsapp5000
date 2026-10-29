<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../includes/learninghub_auth_probe.php';

final class LearningHubAuthProbeTest extends TestCase
{
    private const LOGIN_PAGE = 'https://logon7.gov.bc.ca/clp-cgi/int/logon.cgi?token=hidden';
    private const FORM = <<<'HTML'
        <!doctype html>
        <form method="POST" action="/clp-cgi/preLogon.cgi">
            <input type="hidden" name="instance" value="session-secret&amp;part">
            <input type="text" name="user">
            <input type="password" name="password">
            <input type="submit" name="btnSubmit" value="Continue">
        </form>
        HTML;
    private const HANDOFF = <<<'HTML'
        <form method="POST" action="/clp-cgi/int01/logon.fcc">
            <input type="hidden" name="SMENC" value="UTF-8">
            <input type="hidden" name="SMLOCALE" value="US-EN">
            <input type="hidden" name="target" value="fake-target">
            <input type="hidden" name="smauthreason" value="0">
            <input type="hidden" name="smagentname" value="fake-agent">
            <input type="hidden" name="user" value="fake-user">
            <input type="hidden" name="password" value="fake-password">
        </form>
        HTML;
    private const POST_LOGIN = <<<'HTML'
        <form name="postlogin" method="GET" action="/clp-cgi/int01/private/postLogon.cgi">
            <input type="HIDDEN" name="SAMLRequest" value="fake+request&amp;amp;value">
            <input type="HIDDEN" name="RelayState" value="fake-relay">
            <input type="HIDDEN" name="SAMLTRANSACTIONID" value="fake-transaction">
            <input type="HIDDEN" name="SMPORTALURL" value="fake-portal">
        </form>
        <script>
            var target = he.decode("HTTPS://sfs7.gov.bc.ca/affwebservices/redirectjsp/lsaapp/redirect.jsp");
            document.postlogin.action = target;
            document.postlogin.submit();
        </script>
        HTML;

    private function response(int $status, string $body = '', string $location = '', string $type = 'text/html'): array
    {
        return ['status' => $status, 'body' => $body, 'location' => $location, 'content_type' => $type];
    }

    private function json(): array
    {
        return $this->response(200, '{"namespaces":["wp/v2"],"routes":{"/wp/v2":{}}}', '', 'application/json; charset=UTF-8');
    }

    public function testInspectionNeverSubmitsCredentials(): void
    {
        $calls = [];
        $responses = [$this->response(302, '', self::LOGIN_PAGE), $this->response(200, self::FORM)];
        $result = learningHubProbeRun(static function ($url, $fields) use (&$responses, &$calls) {
            $calls[] = $fields;
            return array_shift($responses);
        }, static function ($message): void {
        });
        self::assertSame(2, $result);
        self::assertSame([null, null], $calls);
    }

    public function testLoginCarriesFreshHiddenFieldsAndProvesJsonWithoutLoggingSecrets(): void
    {
        $calls = [];
        $logs = [];
        $responses = [
            $this->response(302, '', self::LOGIN_PAGE),
            $this->response(200, self::FORM),
            $this->response(302, '', LEARNINGHUB_PROBE_INDEX),
            $this->json(),
        ];
        $result = learningHubProbeRun(static function ($url, $fields) use (&$responses, &$calls) {
            $calls[] = [$url, $fields];
            return array_shift($responses);
        }, static function ($message) use (&$logs): void {
            $logs[] = $message;
        }, ['IDIR_USER' => 'fake-user', 'IDIR_PASS' => 'fake-password']);
        self::assertSame(0, $result);
        self::assertCount(4, $calls);
        self::assertSame(LEARNINGHUB_PROBE_LOGIN, $calls[2][0]);
        self::assertSame([
            'instance' => 'session-secret&part',
            'user' => 'fake-user',
            'password' => 'fake-password',
            'btnSubmit' => 'Continue',
        ], $calls[2][1]);
        self::assertNull($calls[3][1]);
        foreach (['session-secret', 'fake-user', 'fake-password', 'hidden'] as $secret) {
            self::assertStringNotContainsString($secret, implode("\n", $logs));
        }
    }

    public function testReturnedLoginFormDoesNotTriggerSecondSubmission(): void
    {
        $posts = 0;
        $responses = [
            $this->response(302, '', self::LOGIN_PAGE),
            $this->response(200, self::FORM),
            $this->response(200, self::FORM),
        ];
        $result = learningHubProbeRun(static function ($url, $fields) use (&$responses, &$posts) {
            $posts += $fields !== null ? 1 : 0;
            return array_shift($responses);
        }, static function ($message): void {
        }, ['IDIR_USER' => 'fake-user', 'IDIR_PASS' => 'fake-password']);
        self::assertSame(1, $result);
        self::assertSame(1, $posts);
    }

    public function testHtmlWithStatus200IsNotSuccess(): void
    {
        self::assertFalse(learningHubProbeIsWordPress($this->response(200, self::FORM), LEARNINGHUB_PROBE_INDEX));
        self::assertFalse(learningHubProbeIsWordPress($this->response(200, '{}', '', 'application/json'), LEARNINGHUB_PROBE_INDEX));
        self::assertFalse(learningHubProbeIsWordPress($this->json(), self::LOGIN_PAGE));
    }

    public function testUnapprovedCredentialDestinationIsRejected(): void
    {
        $this->expectException(RuntimeException::class);
        learningHubProbeLoginForm(str_replace('/clp-cgi/preLogon.cgi', 'https://example.com/collect', self::FORM), self::LOGIN_PAGE);
    }

    public function testSameHostDifferentFormActionIsRejected(): void
    {
        $this->expectException(RuntimeException::class);
        learningHubProbeLoginForm(str_replace('/clp-cgi/preLogon.cgi', '/other', self::FORM), self::LOGIN_PAGE);
    }

    public function testUnapprovedRedirectIsNotRequested(): void
    {
        $requests = 0;
        try {
            learningHubProbeRun(function ($url, $fields) use (&$requests) {
                $requests++;
                return $this->response(302, '', 'https://example.com/collect?secret=hidden');
            }, static function ($message): void {
            });
            self::fail('Expected refusal.');
        } catch (RuntimeException $exception) {
            self::assertSame(1, $requests);
            self::assertStringNotContainsString('hidden', $exception->getMessage());
        }
    }

    public function testCredentialPostIsNotReplayedFor307Redirect(): void
    {
        $responses = [
            $this->response(302, '', self::LOGIN_PAGE),
            $this->response(200, self::FORM),
            $this->response(307, '', LEARNINGHUB_PROBE_LOGIN),
        ];
        $this->expectExceptionMessage('refusing to replay');
        learningHubProbeRun(static function ($url, $fields) use (&$responses) {
            return array_shift($responses);
        }, static function ($message): void {
        }, ['IDIR_USER' => 'fake-user', 'IDIR_PASS' => 'fake-password']);
    }

    public function testRedirectLoopIsBounded(): void
    {
        $requests = 0;
        $result = learningHubProbeRun(function ($url, $fields) use (&$requests) {
            $requests++;
            return $this->response(302, '', LEARNINGHUB_PROBE_INDEX);
        }, static function ($message): void {
        });
        self::assertSame(1, $result);
        self::assertSame(16, $requests);
    }

    public function testDotenvValuesAreLiteralAndOnlyIdirKeysAreRead(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'lh-probe-test-');
        try {
            file_put_contents($path, <<<'ENV'
                IDIR_USER="fake-user"
                IDIR_PASS='literal$secret#with\slashes'
                LH_PASS='not-used'
                ENV);
            self::assertSame([
                'IDIR_USER' => 'fake-user',
                'IDIR_PASS' => 'literal$secret#with\slashes',
            ], learningHubProbeCredentials($path));
        } finally {
            unlink($path);
        }
    }

    public function testSamlFormOnlyCarriesAssertionToLearningHub(): void
    {
        $html = <<<'HTML'
            <form method="post" action="https://lsaapp.gww.gov.bc.ca/acs">
                <input type="hidden" name="SAMLResponse" value="fake-assertion">
                <input type="hidden" name="RelayState" value="fake-relay">
                <input type="hidden" name="password" value="must-not-send">
            </form>
            HTML;
        $form = learningHubProbeSamlForm($html, 'https://sfs7.gov.bc.ca/affwebservices/public/saml2sso');
        self::assertSame(['SAMLResponse' => 'fake-assertion', 'RelayState' => 'fake-relay'], $form['fields']);
        self::assertNull(learningHubProbeSamlForm($html, self::LOGIN_PAGE));
        $this->expectException(RuntimeException::class);
        learningHubProbeSamlForm(str_replace('lsaapp.gww.gov.bc.ca', 'logon7.gov.bc.ca', $html), 'https://sfs7.gov.bc.ca/');
    }

    public function testCompleteTwoStepLoginAndSamlHandoff(): void
    {
        $saml = <<<'HTML'
            <form method="post" action="https://lsaapp.gww.gov.bc.ca/acs">
                <input type="hidden" name="SAMLResponse" value="fake-assertion">
                <input type="hidden" name="RelayState" value="fake-relay">
            </form>
            HTML;
        $responses = [
            $this->response(302, '', self::LOGIN_PAGE),
            $this->response(200, self::FORM),
            $this->response(200, self::HANDOFF),
            $this->response(302, '', 'https://logon7.gov.bc.ca/clp-cgi/int01/private/postLogon.cgi'),
            $this->response(200, self::POST_LOGIN),
            $this->response(200, $saml),
            $this->response(302, '', LEARNINGHUB_PROBE_INDEX),
            $this->json(),
        ];
        $calls = [];
        $logs = [];
        $result = learningHubProbeRun(static function ($url, $fields) use (&$responses, &$calls) {
            $calls[] = [$url, $fields];
            return array_shift($responses);
        }, static function ($message) use (&$logs): void {
            $logs[] = $message;
        }, ['IDIR_USER' => 'fake-user', 'IDIR_PASS' => 'fake-password']);
        self::assertSame(0, $result);
        self::assertSame(LEARNINGHUB_PROBE_FCC, $calls[3][0]);
        self::assertSame('fake-password', $calls[3][1]['password']);
        self::assertSame(['SAMLResponse' => 'fake-assertion', 'RelayState' => 'fake-relay'], $calls[6][1]);
        self::assertStringNotContainsString('fake-', implode("\n", $logs));
    }

    public function testCredentialCollectorErrorStopsWithoutRetry(): void
    {
        $responses = [
            $this->response(302, '', self::LOGIN_PAGE),
            $this->response(200, self::FORM),
            $this->response(200, self::HANDOFF),
            $this->response(200, '<html>Authentication failed</html>'),
        ];
        $result = learningHubProbeRun(static function ($url, $fields) use (&$responses) {
            return array_shift($responses);
        }, static function ($message): void {
        }, ['IDIR_USER' => 'fake-user', 'IDIR_PASS' => 'fake-password']);
        self::assertSame(1, $result);
        self::assertSame([], $responses);
    }

    public function testHandoffCannotAskForAdditionalInteractiveCredentials(): void
    {
        $this->expectException(RuntimeException::class);
        learningHubProbeCredentialHandoff(str_replace('type="hidden" name="password"', 'type="password" name="password"', self::HANDOFF), LEARNINGHUB_PROBE_LOGIN);
    }

    public function testJavascriptPopulatedHiddenCredentialsAreDecodedWithoutExecution(): void
    {
        $html = str_replace(['value="fake-user"', 'value="fake-password"', 'value="fake-agent"'], 'value=""', self::HANDOFF);
        $html .= <<<'HTML'
            <script>
                var username = he.decode("IDIR&#92;fake-user");
                var password = he.decode("test&#34;&#39;&#38;&#92;&#233;");
                document.forms["login"].elements["user"].value = username;
                document.forms["login"].elements["password"].value = password;
                document.login.submit();
            </script>
            HTML;
        $form = learningHubProbeCredentialHandoff($html, LEARNINGHUB_PROBE_LOGIN);
        self::assertSame('IDIR\\fake-user', $form['fields']['user']);
        self::assertSame("test\"'&\\é", $form['fields']['password']);
        self::assertSame('', $form['fields']['smagentname']);
    }

    public function testUnexpectedCredentialScriptIsNotExecuted(): void
    {
        $html = str_replace('value="fake-password"', 'value=""', self::HANDOFF);
        $html .= '<script>var password = fetch("https://example.com/secret");</script>';
        $this->expectExceptionMessage('unsupported IDIR credential population script');
        learningHubProbeCredentialHandoff($html, LEARNINGHUB_PROBE_LOGIN);
    }

    public function testPostLoginRestoresDecodedSamlRequestWithUppercaseHttpsScheme(): void
    {
        $url = learningHubProbePostLoginUrl(self::POST_LOGIN, 'https://logon7.gov.bc.ca/clp-cgi/int01/private/postLogon.cgi');
        self::assertSame('sfs7.gov.bc.ca', parse_url($url, PHP_URL_HOST));
        parse_str(parse_url($url, PHP_URL_QUERY), $fields);
        self::assertSame('fake+request&value', $fields['SAMLRequest']);
        self::assertSame('fake-relay', $fields['RelayState']);
    }

    public function testPostLoginCannotForwardSamlRequestToAnUnexpectedHost(): void
    {
        $html = str_replace('sfs7.gov.bc.ca', 'example.com', self::POST_LOGIN);
        $this->expectException(RuntimeException::class);
        learningHubProbePostLoginUrl($html, 'https://logon7.gov.bc.ca/clp-cgi/int01/private/postLogon.cgi');
    }
}
